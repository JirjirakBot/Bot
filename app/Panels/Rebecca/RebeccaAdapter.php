<?php

namespace App\Panels\Rebecca;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Concerns\KeepsFirstUseHold;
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
 * Rebecca (rebeccapanel/Rebecca) — the Go rewrite of Marzban, with services instead of inbounds.
 *
 * Marzban's URL shapes survived the rewrite, which is exactly what makes this panel dangerous to
 * assume about: `/api/admin/token`, `/api/user`, `/api/user/{u}/reset` and `/api/user/{u}/revoke_sub`
 * are all where MarzbanAdapter would look for them, so a naive reuse would authenticate, read users,
 * and then fail at the only call that earns money. The differences, each verified against the
 * panel's own OpenAPI document and its Go DTOs (`internal/app/user/mutation_dto.go`):
 *
 *  1. **A user attaches to ONE SERVICE, not to inbounds.** `service_id` is required on create, and
 *     the panel explicitly REJECTS a `proxies` or `inbounds` payload — quoting its own API
 *     description: «Manual `inbounds` and `proxies` payloads are rejected». So the sellable location
 *     here is a service id, as on Marzneshin, and there is no all-inbounds fan-out to implement:
 *     `service_id` is singular, so one account belongs to one service and that is the whole model.
 *  2. **Services come from `/api/v2/services`**, under a `{"services": […], "total": N}` envelope —
 *     not a bare list, and not the same version prefix as everything else this adapter calls.
 *  3. **`ip_limit` is a first-class user field**, which no other Marzban-lineage panel has. This is
 *     the only non-x-ui adapter that can honour «خرید کاربر اضافه» for real, so Panel::supportsIpLimit()
 *     names it alongside the x-ui family.
 *  4. **Users are listed with `limit`/`offset`**, filtered by repeated `username` parameters, under a
 *     `{"users": […], "total": N}` envelope. Marzban returns a bare array.
 *
 * Auth is either a personal admin API key (`Authorization: Bearer <key>`, made under My Account →
 * API Keys) or the dashboard JWT from `POST /api/admin/token`. A token entered by the seller is used
 * as-is; a username and password are exchanged for a JWT and cached, exactly as on Marzban.
 */
class RebeccaAdapter extends AbstractPanelAdapter implements ListsNodes
{
    use KeepsFirstUseHold;
    use ReadsNodes;

    private const GB = 1073741824;

    /**
     * How long a held account may sit unused before the panel starts its clock anyway.
     *
     * Same reasoning as Marzban's: without a deadline, a customer who never connects keeps their
     * slot forever and the seller has sold a service that never expires.
     */
    private const HOLD_TIMEOUT_DAYS = 90;

    /** Users per page when walking the list; the panel accepts any limit, this bounds the memory. */
    private const PAGE_SIZE = 200;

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
        // A personal API key needs no handshake and does not expire — prefer it when the seller
        // entered one.
        if ($this->panel->token) {
            return $this->panel->token;
        }

        $res = $this->client()->asForm()->post('/api/admin/token', [
            'grant_type' => 'password',
            'username' => $this->panel->username,
            'password' => $this->panel->password,
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            throw new RuntimeException("Rebecca auth failed for panel #{$this->panel->id}: ".$res->body());
        }

        return $res->json('access_token');
    }

    /** `on_hold` is a first-class status here, with a duration and a deadline, as on Marzban. */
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
        return true;
    }

    /**
     * Reachable means «this account can drive this panel», not «the host answered».
     *
     * It probes the service list — the same call listLocations() makes, so the two can never
     * disagree. A cheaper probe (/api/system) authenticates fine on an admin who is then refused the
     * only read that matters, which is how a panel ends up green on the health screen and unable to
     * sell anything.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/v2/services');

            return new PanelHealth(
                reachable: $res->successful(),
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : $this->detail($res),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * Services are the sellable unit, so each one is a location.
     *
     * A service the panel calls `broken`, or one with no hosts, cannot serve a config — it is skipped
     * rather than offered, because a seller who put a plan on it would take money for a subscription
     * that resolves to nothing. That is the same rule MarzneshinAdapter applies to a service with no
     * inbounds, and it is the failure mode both panels share: no node → no hosts → no sellable service.
     *
     * The limit is named because the panel's default is 20: a shop with more services saw only those.
     */
    public function listLocations(): array
    {
        $body = $this->ok($this->api()->get('/api/v2/services', ['offset' => 0, 'limit' => 1000]), 'listLocations');
        $services = is_array($body) ? ($body['services'] ?? null) : null;

        if (! is_array($services)) {
            // A fork or a proxy that answers with a bare list still works; anything else yields
            // nothing rather than raising a TypeError inside the discovery flow.
            $services = is_array($body) && array_is_list($body) ? $body : [];
        }

        $out = [];

        foreach ($services as $service) {
            if (! is_array($service) || ($service['id'] ?? null) === null) {
                continue;
            }
            if (($service['broken'] ?? false) || ($service['has_hosts'] ?? true) === false) {
                continue;
            }

            $out[] = new LocationInfo(
                ref: (string) $service['id'],
                name: (string) ($service['name'] ?? ('service-'.$service['id'])),
                // A service bundles hosts of several protocols, so there is no single protocol to
                // report; the panel decides per host when it builds the subscription.
                protocol: 'mixed',
                enabled: true,
                raw: $service,
            );
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job — after a partial success, or a transient error on the read-back
        // — must reuse the existing user rather than 409 a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        $payload = array_merge([
            'service_id' => $this->serviceId($spec),
            'data_limit' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            // «نوع ریست حجم» — the plan's cycle, or the panel's «never».
            'data_limit_reset_strategy' => $this->resetValue($spec, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year']) ?? 'no_reset',
            // Who this is and how they bought it, for an admin reading the panel rather than the bot.
            'note' => (string) ($spec->note ?? ''),
        ], $this->startFields($spec));

        // Unlike every other Marzban-lineage panel, this one enforces a device cap itself — so the
        // plan's limit is set at creation instead of being quietly dropped.
        //
        // Sent even when it is ZERO, because zero is a decision: it is what «بدون محدودیت» means on
        // every panel in this family, and stating it beats relying on the panel's default staying
        // what it is today. `null` — a plan that has never been asked the question — is left out.
        if ($spec->ipLimit !== null) {
            $payload['ip_limit'] = max(0, $spec->ipLimit);
        }

        // The pre-check above and this POST are two round trips; see createUnderFreeName() for what
        // happens in between and why a 409 here must not fail an order somebody has already paid for.
        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($payload) {
                $this->ok($this->api()->post('/api/user', ['username' => $name] + $payload), 'createAccount');

                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryGetAccount($name),
            $spec->claim,
        );
    }

    /**
     * The service to attach this account to.
     *
     * Fails loudly with no location rather than creating a user attached to nothing: the panel
     * refuses a missing `service_id` outright, and even if it did not, an account on no service hands
     * the customer a subscription that serves them nothing.
     */
    private function serviceId(AccountSpec $spec): int
    {
        $ref = (int) $spec->locationRef;

        if ($ref > 0) {
            return $ref;
        }

        throw new RuntimeException(
            "Rebecca createAccount: panel #{$this->panel->id} has no service to attach [{$spec->label}] to."
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->ok($this->api()->get('/api/user/'.rawurlencode($externalId)), 'getAccount');

        return $this->toResult(is_array($u) ? $u : []);
    }

    /** @return array<string, mixed> the user as the panel holds it */
    private function rawUser(string $externalId): array
    {
        return (array) $this->ok($this->api()->get('/api/user/'.rawurlencode($externalId)), 'getAccount');
    }

    /** The account if this username exists, else null (never throws — the caller will create). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            $res = $this->api()->get('/api/user/'.rawurlencode($externalId));
            if ($res->successful() && ! empty($res->json('username'))) {
                return $this->toResult($res->json());
            }
        } catch (Throwable) {
            // not found / transient — the caller will create
        }

        return null;
    }

    /**
     * Bulk read: page the user list once instead of asking per account.
     *
     * Unfiltered on purpose. The panel does accept repeated `username` parameters, but a page of 500
     * accounts would put 500 of them in one query string — and asking per name is exactly the cost
     * this method exists to avoid. Paging the list is a handful of requests regardless of how many
     * ids were asked for.
     *
     * `links` is deliberately NOT requested: this is the reconciliation read (usage, status, expiry),
     * and generating every user's config URIs to throw them away would be the expensive half of the
     * response. SyncPanelAccountsJob keeps the stored configs when a result carries none.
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
            foreach ($this->users() as $user) {
                $username = $user['username'] ?? null;
                if ($username !== null && isset($wanted[$username])) {
                    $out[(string) $username] = $this->toResult($user);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // Degrade to per-account reads: a failed bulk read must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        return $out;
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        // No `status` beside the date: the panel wakes an expired user from the date alone, and naming
        // «active» also switched on a user the customer had paused or the seller had stopped. Whether a
        // new period switches a service on is ReEnable's decision. See KeepsFirstUseHold for a held one.
        $this->modify($externalId, self::extendFields($this->rawUser($externalId), $newExpiry), 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $current = $this->getAccount($externalId);

        // An unlimited account has no cap to raise, and setting one would REDUCE what the customer
        // has. Leave it unlimited.
        if ($current->dataLimitGb !== null) {
            $this->modify($externalId, [
                'data_limit' => (int) round(($current->dataLimitGb + $extraGb) * self::GB),
            ], 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow. 0 is «unlimited» here, as on Marzban.
        $this->modify($externalId, [
            'data_limit' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ], 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live user — through modify(), like setDataLimit(). */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'], 'no_reset')) {
            $this->modify($externalId, ['data_limit_reset_strategy' => $value], 'setResetStrategy');
        }
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/user/'.rawurlencode($externalId).'/reset'), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $this->modify($externalId, $enabled ? self::enableFields($this->rawUser($externalId)) : ['status' => 'disabled'], 'setEnabled');

        return $this->getAccount($externalId);
    }

    /**
     * A real device cap, not the no-op the other Marzban-lineage adapters inherit.
     *
     * `ip_limit` is a stored user field here, so «خرید کاربر اضافه» works on this panel the way it
     * works on 3x-ui — which is why Panel::supportsIpLimit() lists it.
     */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        $this->modify($externalId, ['ip_limit' => max(0, $ipLimit)], 'setIpLimit');

        return $this->getAccount($externalId);
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/user/'.rawurlencode($externalId).'/revoke_sub'), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/api/user/'.rawurlencode($externalId));

        // An account already gone is the desired end state, so 404 is success. Anything else is a
        // real failure the caller should see — the purge cron would otherwise drop our row while the
        // panel keeps serving the customer's config.
        if (! $res->successful() && $res->status() !== 404) {
            throw new RuntimeException("Rebecca deleteAccount failed (HTTP {$res->status()}): ".$this->detail($res));
        }
    }

    /**
     * Usernames the panel has seen connect recently.
     *
     * Rebecca reports `online_at` per user rather than exposing an online endpoint, so «online» is a
     * connection within the last two minutes — the same window MarzneshinAdapter uses, and for the
     * same reason: the result only stamps `last_connect_at`, so a generous window costs nothing while
     * a mean one loses connections that happened between sync passes.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = CarbonImmutable::now()->subMinutes(2);
        $out = [];

        try {
            foreach ($this->users() as $user) {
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

    /** The distinct addresses online now, from `GET /api/user/{u}/ips`; null when the panel cannot tell. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        $res = $this->api()->get('/api/user/'.rawurlencode($externalId).'/ips');
        $ips = $res->successful() ? $res->json('ips') : null;   // 404 on a build older than the route
        if (! is_array($ips)) {
            return null;
        }

        return count(array_unique(array_filter(array_map(
            fn ($row) => is_array($row) ? (string) ($row['ip'] ?? '') : '',
            $ips,
        ))));
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Walk `/api/users` and yield every user.
     *
     * The page cap is a runaway guard rather than a limit anybody should reach: a fork whose `total`
     * never settles would otherwise spin here forever inside a queue worker.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function users(): \Generator
    {
        $offset = 0;

        for ($page = 0; $page < 200; $page++) {
            $body = $this->ok(
                $this->api()->get('/api/users', ['offset' => $offset, 'limit' => self::PAGE_SIZE]),
                'listUsers',
            );

            $items = is_array($body) ? ($body['users'] ?? null) : null;

            if (! is_array($items)) {
                // Not the expected envelope. A bare list still works; anything else yields nothing
                // rather than raising a TypeError in the middle of a sync pass.
                foreach ((is_array($body) && array_is_list($body)) ? $body : [] as $item) {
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

            $offset += self::PAGE_SIZE;

            if (count($items) < self::PAGE_SIZE || $offset >= (int) ($body['total'] ?? 0)) {
                return;
            }
        }
    }

    /**
     * Apply a partial edit. The panel's PUT is a true patch — `UserModify` is all-optional — so
     * unlike Marzneshin there is no read-modify-write to do.
     */
    private function modify(string $externalId, array $fields, string $op): void
    {
        $this->ok($this->api()->put('/api/user/'.rawurlencode($externalId), $fields), $op);
    }

    /** Whether the account starts now or on first use, in this panel's vocabulary. */
    private function startFields(AccountSpec $spec): array
    {
        if (! $spec->isHeld()) {
            return [
                'status' => 'active',
                'expire' => $spec->expiresAt ? $spec->expiresAt->getTimestamp() : 0,
            ];
        }

        // `expire` alongside `on_hold` would be contradictory, so the two shapes are exclusive.
        return [
            'status' => 'on_hold',
            'on_hold_expire_duration' => $spec->holdDays * 86400,
            'on_hold_timeout' => CarbonImmutable::now()->addDays(self::HOLD_TIMEOUT_DAYS)->toIso8601String(),
        ];
    }

    /**
     * @throws RuntimeException when the payload carries no user
     *
     * A read that resolves to no username is a failed read, not an empty account. Returning an
     * AccountResult with an empty external id would have callers store «» as the panel's name for a
     * customer's service — and every later call on it would then address a user that does not exist.
     */
    private function toResult(array $u): AccountResult
    {
        $username = (string) ($u['username'] ?? '');

        if ($username === '') {
            throw new RuntimeException("Rebecca returned no user for panel #{$this->panel->id}.");
        }

        $limit = (int) ($u['data_limit'] ?? 0);
        $held = self::isHeld($u) || ($u['status'] ?? null) === 'on_hold';
        $links = $u['links'] ?? [];

        return new AccountResult(
            externalId: $username,
            subscriptionUrl: $this->absoluteSubUrl($u['subscription_url'] ?? null),
            configs: is_array($links) ? array_values(array_filter($links, 'is_string')) : [],
            usedTrafficBytes: (int) ($u['used_traffic'] ?? 0),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            // A held account has no expiry yet — the panel computes it on the first connection.
            expiresAt: $held ? null : $this->parseExpiry($u['expire'] ?? null),
            status: (string) ($u['status'] ?? 'active'),
            notStarted: $held,
            holdDays: self::holdDaysFromSeconds($u['on_hold_expire_duration'] ?? null),
            // WHERE the panel actually put this account. Rebecca's spelling of «which location» is a
            // single `service_id`, and it was not read at all — so `builtRefs()` always fell through
            // to the ref we had ASKED for, which is the same value right up until it is not: a
            // service deleted or swapped panel-side, or a create the panel satisfied differently,
            // left the bot naming a service the account is not on. The panel's own answer is the
            // truth; the request is the fallback. refsFrom() takes a list, hence the wrap.
            locationRefs: AccountResult::refsFrom(
                ($u['service_id'] ?? null) !== null ? [$u['service_id']] : null,
            ),
            raw: $u,
        );
    }

    /** The panel reports the held duration in seconds; the app thinks in whole days. */
    private static function holdDaysFromSeconds(mixed $seconds): ?int
    {
        if (! is_numeric($seconds) || (int) $seconds <= 0) {
            return null;
        }

        return max(1, (int) round((int) $seconds / 86400));
    }

    /** Surface the panel's own error text; it answers errors as `{"detail": …}` or `{"error": …}`. */
    private function detail(Response $res): string
    {
        foreach (['detail', 'error', 'message'] as $key) {
            $value = $res->json($key);
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if ($value !== null && $value !== []) {
                return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $res->body();
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            throw new PanelRequestFailed(sprintf(
                'Rebecca %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->status());
        }

        return $res->json();
    }
}
