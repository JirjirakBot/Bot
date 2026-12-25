<?php

namespace App\Panels\Marzneshin;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Marzneshin — the Marzban fork with a reworked API.
 *
 * Close enough to Marzban to look reusable and different enough that reusing MarzbanAdapter would
 * fail on every call. The four differences that matter, all verified against a live panel:
 *
 *  1. **Auth is `/api/admins/token`**, not `/api/admin/token` (which 404s here).
 *  2. **Every list is PAGINATED** — `{items, total, page, size, pages, links}` rather than a bare
 *     array. Marzban's readers iterate the response directly and would iterate the envelope's keys.
 *  3. **A user attaches to SERVICES, not inbounds.** A service bundles inbounds
 *     (`{id, name, inbound_ids, user_ids}`), so the sellable «location» here is a service id. This is
 *     also why the panel needs a reachable marznode before it can sell anything at all: no node → no
 *     inbounds → no services.
 *  4. **There are no per-config `links`.** The user object carries only a subscription_url, and a
 *     RELATIVE one. So `configs` is always empty and delivery is the subscription link — which
 *     ConfigDelivery already handles by falling back when a panel returns no per-config URIs.
 *
 * Expiry is a strategy rather than a timestamp: `never` | `fixed_date` | `start_on_first_use`, the
 * last of which is how «شروع پس از اولین استفاده» is expressed (with `usage_duration` in seconds).
 */
class MarzneshinAdapter extends AbstractPanelAdapter implements ListsNodes
{
    use ReadsNodes;

    private const GB = 1073741824;

    /**
     * How long a held account may sit unused before the panel starts its clock anyway.
     *
     * Same reasoning as Marzban's: without a deadline a customer who never connects keeps their slot
     * forever, and the seller has sold a service that never expires.
     */
    private const HOLD_TIMEOUT_DAYS = 90;

    /** The largest page Marzneshin will serve; used to bound the paging loops. */
    private const PAGE_SIZE = 100;

    /** A runaway guard, not a size limit: 100 pages stopped at the ten-thousandth user. */
    private const MAX_PAGES = 1000;

    protected function api(): PendingRequest
    {
        $token = Cache::remember(
            $this->panel->authCacheKey('jwt'),
            now()->addMinutes(50),
            fn () => $this->token(),
        );

        return $this->client()->withToken($token);
    }

    protected function token(): string
    {
        if ($this->panel->token) {
            return $this->panel->token;
        }

        $res = $this->client()->asForm()->post('/api/admins/token', [
            'grant_type' => 'password',
            'username' => $this->panel->username,
            'password' => $this->panel->password,
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            throw new RuntimeException("Marzneshin auth failed for panel #{$this->panel->id}: ".$res->body());
        }

        return $res->json('access_token');
    }

    /**
     * «نوع ریست حجم» — this lineage keeps `data_limit_reset_strategy` on the user, with the same four
     * cycles ResetStrategy names, so the keys pass through unchanged.
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return ['day', 'week', 'month', 'year'];
    }

    public function supportsDelayedStart(): bool
    {
        // `expire_strategy: start_on_first_use` — a first-class feature here.
        return true;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            // An AUTHENTICATED probe on purpose: `/` answers 200 from the dashboard even when the
            // credentials are wrong, so an unauthenticated check would call a panel we cannot
            // actually use "healthy" and let the monitor keep provisioning onto it.
            $res = $this->api()->get('/api/system/stats/users');

            return new PanelHealth(
                reachable: $res->successful(),
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : 'HTTP '.$res->status(),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * Services are the sellable unit, so each one is a location.
     *
     * A service with no inbounds cannot carry a user, so it is skipped rather than offered — a seller
     * who put a plan on it would take money for a service the panel cannot build.
     */
    public function listLocations(): array
    {
        $out = [];

        foreach ($this->pages('/api/services') as $service) {
            $id = $service['id'] ?? null;
            if ($id === null || ($service['inbound_ids'] ?? []) === []) {
                continue;
            }

            $out[] = new LocationInfo(
                ref: (string) $id,
                name: (string) ($service['name'] ?? $id),
                // A service can bundle inbounds of several protocols, so there is no single protocol
                // to report; the panel decides per inbound when it builds the subscription.
                protocol: 'mixed',
                enabled: true,
                raw: $service,
            );
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job must reuse the existing user rather than 409 a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        $username = $this->normalizeUsername($spec->label);

        $payload = array_merge([
            'service_ids' => $this->serviceIds($spec),
            'data_limit' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            // «نوع ریست حجم» — the plan's cycle, or the panel's «never».
            'data_limit_reset_strategy' => $this->resetValue($spec, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year']) ?? 'no_reset',
            // Who this is and how they bought it, for an admin reading the panel rather than the bot.
            'note' => (string) ($spec->note ?? ''),
        ], $this->startFields($spec));

        // Normalised FIRST, so the collision suffix is appended to the name the panel will actually
        // store — suffixing the raw label would produce an alternate that normalises straight back
        // onto the name we are trying to get away from.
        return $this->createUnderFreeName(
            $username,
            function (string $name) use ($payload) {
                $this->ok($this->api()->post('/api/users', ['username' => $name] + $payload), 'createAccount');

                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryGetAccount($name),
            $spec->claim,
        );
    }

    /**
     * Bend a label into the username Marzneshin will accept: `^\w{3,32}$`.
     *
     * The panel enforces this and answers anything else with a 422, so a label carrying a hyphen, a
     * dot or an @ — all of which other panels accept, and 3x-ui labels routinely contain — fails a
     * PAID order at the last step. The bot's own `u{id}o{id}` labels pass untouched; this exists
     * for everything else.
     *
     * Deterministic on purpose. createAccount() returns the normalized name as the externalId, the
     * caller stores THAT, and every later call is keyed on the stored value — so the mapping holds
     * even though the panel's idea of the name differs from the label we were handed.
     */
    private function normalizeUsername(string $label): string
    {
        // Anything outside [A-Za-z0-9_] becomes an underscore rather than being dropped, so two
        // labels that differ only in punctuation cannot collapse onto one panel account.
        $clean = preg_replace('/\W+/', '_', $label) ?? '';
        $clean = trim($clean, '_');

        if (strlen($clean) > 32) {
            // Keep a hash of the full label in the tail, so truncation cannot make two long labels
            // collide on the panel.
            $clean = substr($clean, 0, 24).'_'.substr(md5($label), 0, 7);
        }

        // The floor is 3; pad rather than reject, since the caller cannot do anything useful with a
        // rejection at this point.
        return str_pad($clean, 3, '0');
    }

    /**
     * Which services to attach. `all_inbounds` on the panel means «every service», mirroring the
     * same flag on 3x-ui and Marzban.
     *
     * @return list<int>
     */
    private function serviceIds(AccountSpec $spec): array
    {
        if ($spec->meta['all_inbounds'] ?? false) {
            // Only the services the seller sells on — see sellableRefs().
            $all = array_values(array_filter(array_map(
                fn ($ref) => (int) $ref,
                $this->sellableRefs($spec, array_map(fn (LocationInfo $l) => $l->ref, $this->listLocations())),
            )));
            if ($all !== []) {
                return $all;
            }
        }

        $ref = (int) $spec->locationRef;

        if ($ref > 0) {
            return [$ref];
        }

        // No usable location: fail loudly rather than creating a user attached to nothing, which the
        // panel accepts and which then hands the customer a subscription serving no configs.
        throw new RuntimeException(
            "Marzneshin createAccount: panel #{$this->panel->id} has no service to attach [{$spec->label}] to."
        );
    }

    /** `never` / `fixed_date` / `start_on_first_use` — expiry is a strategy, not a timestamp. */
    private function startFields(AccountSpec $spec): array
    {
        if ($spec->isHeld()) {
            return [
                'expire_strategy' => 'start_on_first_use',
                'usage_duration' => $spec->holdDays * 86400,
                // The deadline by which they must connect, or the clock starts anyway.
                'activation_deadline' => CarbonImmutable::now()
                    ->addDays(self::HOLD_TIMEOUT_DAYS)
                    ->toIso8601String(),
            ];
        }

        if ($spec->expiresAt === null) {
            return ['expire_strategy' => 'never'];
        }

        return [
            'expire_strategy' => 'fixed_date',
            'expire_date' => self::panelDate($spec->expiresAt),
        ];
    }

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->ok($this->api()->get('/api/users/'.rawurlencode($externalId)), 'getAccount') ?? [];

        return $this->toResult(is_array($u) ? $u : []);
    }

    /** The account if this username exists, else null (never throws — the caller will create). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            $res = $this->api()->get('/api/users/'.rawurlencode($externalId));
            if ($res->successful() && ! empty($res->json('username'))) {
                return $this->toResult($res->json());
            }
        } catch (Throwable) {
            // not found / transient
        }

        return null;
    }

    /**
     * Bulk read: page the user list once instead of asking per account.
     *
     * `GET /api/users` is paginated and unfiltered here on purpose. Filtering by username would mean
     * one request per account — precisely the cost getAccounts() exists to avoid — whereas paging the
     * whole list is a handful of requests regardless of how many ids were asked for.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $wanted = array_fill_keys($externalIds, true);
        $out = [];

        try {
            foreach ($this->pages('/api/users') as $user) {
                $username = $user['username'] ?? null;
                if ($username !== null && isset($wanted[$username])) {
                    $out[$username] = $this->toResult($user);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // Degrade to per-account reads, the same fallback ThreeXuiAdapter applies — a failed
            // bulk read must cost freshness, not the whole page.
            return parent::getAccounts($externalIds);
        }

        return $out;
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        // Extending necessarily moves the account onto a fixed date: a held account that is being
        // extended has, by definition, already started.
        $this->patch($externalId, [
            'expire_strategy' => 'fixed_date',
            'expire_date' => self::panelDate($newExpiry),
        ], 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $current = $this->getAccount($externalId);

        // An unlimited account has no cap to raise, and setting one would REDUCE what the customer
        // has. Leave it unlimited.
        if ($current->dataLimitGb !== null) {
            $this->patch($externalId, [
                'data_limit' => (int) round(($current->dataLimitGb + $extraGb) * self::GB),
            ], 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $this->patch($externalId, [
            // 0 is Marzneshin's «unlimited», same as Marzban.
            'data_limit' => ($dataLimitGb !== null && $dataLimitGb > 0)
                ? (int) round($dataLimitGb * self::GB)
                : 0,
        ], 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live user — through patch(), which carries every other field forward. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'], 'no_reset')) {
            $this->patch($externalId, ['data_limit_reset_strategy' => $value], 'setResetStrategy');
        }
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/users/'.rawurlencode($externalId).'/reset'), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $action = $enabled ? 'enable' : 'disable';
        $res = $this->api()->post('/api/users/'.rawurlencode($externalId).'/'.$action);

        // «User is already enabled» is the state asked for, not a failure: a renewal switches on a
        // service that never went off.
        if ($res->status() !== 409) {
            $this->ok($res, 'setEnabled');
        }

        return $this->getAccount($externalId);
    }

    /**
     * Marzneshin has no per-account device cap, so this is a deliberate no-op.
     *
     * It must not throw: addUsers() runs off a PAID top-up order, and failing it would break an order
     * the customer has already been charged for over a capability the plan never promised.
     */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        return $this->getAccount($externalId);
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/users/'.rawurlencode($externalId).'/revoke_sub'), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/api/users/'.rawurlencode($externalId));

        // An account already gone is the desired end state, so 404 is success. Anything else is a
        // real failure the caller should see — the purge cron would otherwise drop our row while the
        // panel keeps serving the customer's config.
        if (! $res->successful() && $res->status() !== 404) {
            throw new RuntimeException("Marzneshin deleteAccount failed (HTTP {$res->status()}): ".$res->body());
        }
    }

    /**
     * Usernames the panel has seen connect recently.
     *
     * Marzneshin exposes `online_at` per user rather than an online endpoint, so «online» is defined
     * here as a connection within the last two minutes — matching how markOnline() uses the result
     * (it stamps last_connect_at, so a slightly generous window costs nothing and a mean one loses
     * connections between sync passes).
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = CarbonImmutable::now()->subMinutes(2);
        $out = [];

        try {
            foreach ($this->pages('/api/users') as $user) {
                $onlineAt = $user['online_at'] ?? null;
                if ($onlineAt === null || empty($user['username'])) {
                    continue;
                }
                // Naive UTC on the wire; seenSince() reads it as such (and garbage as «not seen»).
                if ($this->seenSince($onlineAt, $cutoff)) {
                    $out[] = (string) $user['username'];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return []; // best-effort, like every other adapter's online list
        }

        return $out;
    }

    /** Marzneshin does not report per-account connected IPs; null means «cannot tell», never zero. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        return null;
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Walk a paginated collection and yield every item.
     *
     * The page cap is a runaway guard, not a limit anybody should hit: a panel that keeps reporting
     * more pages (a fork with a broken `pages` field) would otherwise spin here forever inside a
     * queue worker.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function pages(string $path): \Generator
    {
        $page = 1;

        do {
            $body = $this->ok(
                $this->api()->get($path, ['page' => $page, 'size' => self::PAGE_SIZE]),
                'list '.$path,
            );

            $items = is_array($body) ? ($body['items'] ?? null) : null;
            if (! is_array($items)) {
                // Not a paginated envelope. A fork that returns a bare list still works; anything
                // else yields nothing rather than raising a TypeError inside a sync pass.
                $items = is_array($body) && array_is_list($body) ? $body : [];
                foreach ($items as $item) {
                    if (is_array($item)) {
                        yield $item;
                    }
                }

                return;
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    yield $item;
                }
            }

            $total = (int) (is_array($body) ? ($body['pages'] ?? 1) : 1);
            $page++;
        } while ($page <= $total && $page <= self::MAX_PAGES);
    }

    /**
     * Apply an edit — as a full replacement, because Marzneshin's PUT is not a PATCH.
     *
     * Sending only the changed keys answers `422 {"username":"Field required"}`: the endpoint
     * validates against the complete user schema. Marzban accepts partial bodies, which is exactly
     * the trap in treating this panel as a Marzban clone — extend(), addTraffic() and setDataLimit()
     * would all have shipped broken.
     *
     * So every edit is read-modify-write: fetch the current user, overlay the change, send the whole
     * writable set. Only the writable fields are echoed back; posting the read-only ones (used_traffic,
     * subscription_url, the derived status booleans) risks a second validation failure for no gain.
     */
    private function patch(string $externalId, array $fields, string $op): void
    {
        $current = $this->ok($this->api()->get('/api/users/'.rawurlencode($externalId)), $op.' (read-before-write)');
        $current = is_array($current) ? $current : [];

        $payload = [
            'username' => $current['username'] ?? $externalId,
            'service_ids' => array_values(array_map('intval', (array) ($current['service_ids'] ?? []))),
            'data_limit' => (int) ($current['data_limit'] ?? 0),
            'data_limit_reset_strategy' => (string) ($current['data_limit_reset_strategy'] ?? 'no_reset'),
            'expire_strategy' => (string) ($current['expire_strategy'] ?? 'never'),
            'note' => $current['note'] ?? null,
        ];

        // Carry the strategy's own companion field, or the panel rejects the combination.
        if ($payload['expire_strategy'] === 'fixed_date' && ! empty($current['expire_date'])) {
            $payload['expire_date'] = $current['expire_date'];
        }
        if ($payload['expire_strategy'] === 'start_on_first_use') {
            $payload['usage_duration'] = (int) ($current['usage_duration'] ?? 0);
            if (! empty($current['activation_deadline'])) {
                $payload['activation_deadline'] = $current['activation_deadline'];
            }
        }

        $payload = array_merge($payload, $fields);

        // Moving TO a fixed date must drop the hold fields, and vice versa — leaving both set is the
        // one combination the panel refuses.
        if (($payload['expire_strategy'] ?? null) === 'fixed_date') {
            unset($payload['usage_duration'], $payload['activation_deadline']);
        }
        if (($payload['expire_strategy'] ?? null) === 'never') {
            unset($payload['expire_date'], $payload['usage_duration'], $payload['activation_deadline']);
        }

        $this->ok($this->api()->put('/api/users/'.rawurlencode($externalId), $payload), $op);
    }

    private function toResult(array $u): AccountResult
    {
        $limit = (int) ($u['data_limit'] ?? 0);
        $held = $this->isHeld($u);

        return new AccountResult(
            externalId: (string) ($u['username'] ?? ''),
            // Relative («/sub/<user>/<key>») unless the panel has an absolute prefix configured.
            subscriptionUrl: $this->absoluteSubUrl($u['subscription_url'] ?? null),
            // Marzneshin returns no per-config URIs at all; delivery is the subscription link, and
            // ConfigDelivery falls back to it when a panel hands back no configs.
            configs: [],
            usedTrafficBytes: (int) ($u['used_traffic'] ?? 0),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            // A held account has no expiry yet — the panel computes it on first connection.
            expiresAt: $held ? null : $this->parseExpiryDate($u['expire_date'] ?? null),
            status: $this->normalizeStatus($u),
            notStarted: $held,
            holdDays: $this->holdDaysFromSeconds($u['usage_duration'] ?? null),
            raw: $u,
        );
    }

    /**
     * Is this account still waiting for its first connection?
     *
     * NOT `empty($u['activated'])`, which is what a reading of the field names suggests and what a
     * live panel disproves: a freshly created start_on_first_use user comes back with
     * `activated: true`, `is_active: true` and `expire_date: null`. `activated` means «usable», not
     * «the clock has started».
     *
     * The real signal is the strategy plus a null expire_date — the panel fills the date in when the
     * customer first connects, which is precisely the transition SyncPanelAccountsJob watches for to
     * announce «your service has started». Reading `activated` instead reported every held account as
     * already running, so that notification would never have fired and the stored expiry would have
     * stayed null forever.
     */
    private function isHeld(array $u): bool
    {
        return ($u['expire_strategy'] ?? null) === 'start_on_first_use'
            && empty($u['expire_date']);
    }

    /**
     * Collapse Marzneshin's several booleans into the one status the bot uses.
     *
     * Order matters: `enabled` is the admin's switch and outranks everything, while an expired
     * account and one that has run out of data are distinguishable here and must not both read as
     * «expired» — the customer is offered a renewal for one and extra volume for the other.
     */
    private function normalizeStatus(array $u): string
    {
        if (($u['enabled'] ?? true) === false) {
            return 'disabled';
        }
        if ($u['expired'] ?? false) {
            return 'expired';
        }
        if ($u['data_limit_reached'] ?? false) {
            return 'limited';
        }
        if ($this->isHeld($u)) {
            return 'on_hold';
        }

        return ($u['is_active'] ?? true) ? 'active' : 'disabled';
    }

    /**
     * A date as Marzneshin stores it. Its column has no zone and its clock is UTC, so an offset is
     * dropped rather than applied: «20:30+03:30» was kept as 20:30 UTC, three and a half hours late.
     */
    private static function panelDate(DateTimeInterface $at): string
    {
        return CarbonImmutable::createFromInterface($at)->utc()->toIso8601String();
    }

    /**
     * Marzneshin's `expire_date`: a zone-less ISO-8601 string («2026-12-31T00:00:00») it means as UTC.
     *
     * This used to parse it as UTC and stop there. Eloquent writes a Carbon's wall-clock without
     * converting it, so a UTC instance of 20:30Z went into `expires_at` as «20:30» and was read back
     * as 20:30 Tehran — every Marzneshin expiry stored 3.5 hours early. parseExpiry() reads the naive
     * string as UTC AND moves it into the app's zone (see parsePanelTime()), and rejects the
     * 1970-shaped non-dates on top.
     */
    private function parseExpiryDate(mixed $value): ?CarbonImmutable
    {
        if ($value === 0) {
            return null;
        }

        return $this->parseExpiry($value);
    }

    private function holdDaysFromSeconds(mixed $seconds): ?int
    {
        $seconds = (int) $seconds;

        return $seconds > 0 ? (int) ceil($seconds / 86400) : null;
    }

    /**
     * Surface the panel's own error text.
     *
     * `detail` is NOT always a string: FastAPI answers a 422 with a LIST of validation objects, and
     * concatenating that into a message yields the literal word "Array" — throwing away the only
     * description of what was actually wrong with the request. Encoding it keeps the field names and
     * reasons, which is the whole value of the message.
     */
    private function detail(Response $res): string
    {
        $detail = $res->json('detail');

        if (is_string($detail) && $detail !== '') {
            return $detail;
        }
        if ($detail !== null && $detail !== []) {
            return (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $res->body();
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            throw new PanelRequestFailed(sprintf(
                'Marzneshin %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->status());
        }

        return $res->json();
    }
}
