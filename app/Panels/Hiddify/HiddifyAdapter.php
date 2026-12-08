<?php

namespace App\Panels\Hiddify;

use App\Panels\AbstractPanelAdapter;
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
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Hiddify Manager — the panel that thinks in DAYS and GIGABYTES, and starts the clock itself.
 *
 * Nothing in this adapter maps one-to-one onto the Marzban-lineage ones, and each difference is a
 * place where copying them would have produced a plausible, wrong result. All four were read out of
 * the panel's own source (`hiddifypanel/models/user.py`, `restapi/v2/admin/schema.py`):
 *
 *  1. **A user is a UUID, not a username.** The uuid IS the identity, the credential and the
 *     subscription link (`{base}/{proxy_path}/{uuid}/`) all at once. There is no lookup by name, so
 *     the uuid cannot be left to the panel to invent: a provisioning job that died after creating a
 *     user would have no way to find it again and would create a second one on retry, orphaning a
 *     paid account. So we DERIVE it — see uuidFor() — which is what makes createAccount() idempotent.
 *  2. **There is no expiry date.** The panel stores `package_days` and a `start_date`, and computes
 *     `remaining_days = package_days - (today - start_date)`. `start_date` is NULL until the customer
 *     first connects — so «شروع پس از اولین استفاده» is not a feature here, it is the DEFAULT, and
 *     selling a service that starts immediately is what needs an extra field (`start_date` = today).
 *  3. **Traffic is float gigabytes, not bytes** — `usage_limit_GB` / `current_usage_GB`. And there is
 *     no «0 means unlimited»: 0 GB is a user who cannot pass a byte, and an unset limit defaults to
 *     1000 GB in the panel itself. Unlimited is therefore a very large number; see UNLIMITED_GB.
 *  4. **A user is not attached to anything.** Hiddify hands every user every domain and protocol it
 *     has configured, so there is no inbound, group or service to choose — see listLocations().
 *
 * Auth is a header, `Hiddify-API-Key: <admin uuid>`, and every admin path is prefixed with the
 * panel's secret proxy path — both of which the seller pastes in one go as their admin link (see
 * PanelScreen::saveUrl).
 *
 * ── The limitation worth knowing before selling on it ───────────────────────────────────────
 *
 * `package_days` is a whole number of days counted from a DATE. An hourly plan — a 5-hour trial, an
 * emergency config — cannot be expressed: it is rounded up to one day, so on this panel those last
 * until the end of tomorrow. That is a property of the panel, not of this adapter, and it is called
 * out in the add-panel wizard so a seller meets it before a customer does.
 */
class HiddifyAdapter extends AbstractPanelAdapter
{
    /**
     * What «unlimited» is spelled as, in a field that has no such value.
     *
     * A petabyte. Any real cap is far below it, so a limit at or above this reads back as unlimited,
     * and no customer will ever be throttled by it.
     */
    private const UNLIMITED_GB = 1000000;

    /** Namespace for the derived, stable per-account uuid. Changing it re-names every future account. */
    // Legacy literal kept on purpose: changing it would change every UUID generated from it.
    private const UUID_NAMESPACE = 'v2ray-sales-bot:hiddify';

    /**
     * The ADMIN secret path, without slashes.
     *
     * Everything admin-facing lives under it, so an empty one is not a default to fall back on — it
     * would send every request to a path the panel does not serve and report the panel as broken for
     * a reason nobody could see. Fail with the reason instead.
     */
    private function proxyPath(): string
    {
        $path = trim((string) ($this->panel->meta['proxy_path'] ?? ''), '/ ');

        if ($path === '') {
            throw new RuntimeException(
                "Hiddify panel #{$this->panel->id} has no proxy path stored; re-add it with its admin link."
            );
        }

        return $path;
    }

    /**
     * The CLIENT secret path — a DIFFERENT path, and the distinction is not cosmetic.
     *
     * Hiddify keeps three: `proxy_path` (general), `proxy_path_admin` and `proxy_path_client`. The
     * admin API answers only under the admin one, and the customer's subscription is served under the
     * client one. A live panel refuses the crossover outright — an admin call on the client path is a
     * 400 — which is how this was found.
     *
     * Building the subscription link from the admin path instead would mostly WORK, which is the
     * dangerous part: the panel happens to serve a subscription there too. It would also hand every
     * customer the secret path that administers the panel. That is not a link to give out.
     *
     * Discovered rather than asked for, because the seller pastes an admin link and nothing in it
     * names the client path. It used to FALL BACK to the admin path whenever discovery came back
     * empty, under a comment saying a broken link beats a leaked one — and then doing the opposite.
     * The two cases it could not tell apart are the whole problem:
     *
     *  · The panel ANSWERED and names no separate client path. It serves everything under the one
     *    path, that path is the client path, and building the link on it is correct.
     *  · The panel could not be ASKED — an outage, an expired cache, a moment's timeout. Nothing is
     *    known, and the admin path is a guess that «mostly works» while permanently publishing the
     *    shop's own administration path to every customer provisioned meanwhile, in a link they keep.
     *
     * So the answer is kept distinct from the absence of one: an empty answer is used, an unanswered
     * question raises with a sentence naming the fix. Discovery is cached against the panel's auth
     * bucket and persisted to `panels.meta` the moment it finds a path — including from
     * listLocations, which every panel runs when it is added.
     */
    private function clientPath(): string
    {
        if ($this->clientPath !== null) {
            return $this->clientPath;
        }

        $stored = trim((string) ($this->panel->meta['proxy_path_client'] ?? ''), '/ ');

        if ($stored !== '') {
            return $this->clientPath = $stored;
        }

        $found = $this->discoverClientPath();

        if ($found === null) {
            throw new RuntimeException(
                "Hiddify panel #{$this->panel->id} has no client proxy path stored and could not be asked for one; "
                .'re-scan the panel while it is reachable.'
            );
        }

        // '' — the panel answered and has no separate client path. One path for both, which is not a
        // leak but the panel's own configuration.
        return $this->clientPath = ($found !== '' ? $found : $this->proxyPath());
    }

    /**
     * Resolved once per adapter instance.
     *
     * Every account read builds a subscription URL, so without this a page of 500 accounts asks the
     * same question 500 times — cheap each time, and still 500 round-trips through the cache on the
     * one code path that exists to avoid exactly that.
     */
    private ?string $clientPath = null;

    /**
     * Ask the panel for its own configuration and read the client path out of it.
     *
     * Cached against the panel's auth cache — the same bucket the JWT panels use — so it is dropped
     * the moment the panel's address or credentials move, which is also when its paths change.
     */
    private function discoverClientPath(): ?string
    {
        $key = $this->panel->authCacheKey('hiddify');
        $cached = Cache::get($key);

        // Only an ANSWER is cached, never a failure: a six-hour cache of «the panel was down once»
        // would keep a recovered panel unusable long after it came back.
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $res = $this->api()->get($this->adminPath('/all-configs/'));

            // A refusal is not an answer. `->json()` on a 500 is null, which would otherwise read
            // exactly like «the panel has no separate client path» — the one confusion this whole
            // tri-state exists to prevent.
            if (! $res->successful()) {
                return null;
            }

            $found = self::clientPathIn($res->json()) ?? '';
        } catch (Throwable) {
            return null;   // could not ask — see clientPath()
        }

        Cache::put($key, $found, now()->addHours(6));

        // Persisted the moment it is learnt, not only when listLocations happens to run. The cache
        // entry is dropped whenever the panel's address or credentials move; `panels.meta` is what
        // keeps a link buildable through a later outage.
        if ($found !== '' && $found !== ($this->panel->meta['proxy_path_client'] ?? null)) {
            $this->panel->update([
                'meta' => array_merge($this->panel->meta ?? [], ['proxy_path_client' => $found]),
            ]);
        }

        return $found;
    }

    /** `chconfigs[].proxy_path_client` out of the panel's own config dump. */
    private static function clientPathIn(mixed $body): ?string
    {
        foreach ((is_array($body) ? ($body['chconfigs'] ?? []) : []) as $child) {
            $path = is_array($child) ? trim((string) ($child['proxy_path_client'] ?? ''), '/ ') : '';
            if ($path !== '') {
                return $path;
            }
        }

        return null;
    }

    /** `/{proxy_path}/api/v2/admin{$path}` — every admin call goes through here. */
    private function adminPath(string $path): string
    {
        return '/'.$this->proxyPath().'/api/v2/admin'.$path;
    }

    /**
     * The API key is the admin's own uuid, sent as a header.
     *
     * There is no handshake and nothing to cache: unlike the JWT panels, this credential does not
     * expire, so `authCacheKey('jwt')` has no use here.
     */
    protected function api(): PendingRequest
    {
        $key = (string) ($this->panel->token ?? '');

        if ($key === '') {
            throw new RuntimeException("Hiddify panel #{$this->panel->id} has no admin API key stored.");
        }

        return $this->client()->withHeaders(['Hiddify-API-Key' => $key]);
    }

    /** Every Hiddify account waits for its first connection unless it is told otherwise. */
    /**
     * «نوع ریست حجم» — Hiddify's user `mode`: daily, weekly or monthly. It has no yearly cycle.
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return ['day', 'week', 'month'];
    }

    public function supportsDelayedStart(): bool
    {
        return true;
    }

    /**
     * Reachable means «this key can drive this panel», not «the host answered».
     *
     * `/me/` is the cheapest call that proves both halves of what the seller entered: the proxy path
     * (a wrong one 404s, because the whole blueprint is mounted under it) and the API key (a wrong one
     * 401s). A probe of `/` would pass on either being wrong.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get($this->adminPath('/me/'));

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
     * One location, because Hiddify has no unit smaller than the panel.
     *
     * Every other adapter maps a location onto something a user is ATTACHED to — an inbound, a tag, a
     * group, a service. Hiddify has no such thing: a user is not attached to anything, and the
     * subscription it hands them spans every domain and protocol the panel has configured. Its
     * domains look like candidates and are not: adding one to a shop would sell a choice that changes
     * nothing about what the customer receives.
     *
     * So the honest answer is a single sellable location standing for the panel. The call to `/me/`
     * is not ceremony — discovery is where a mistyped admin link has to fail, and a synthetic
     * location returned without asking the panel anything would have a broken panel look installed.
     */
    public function listLocations(): array
    {
        // `/all-configs/` rather than `/me/`: it proves the same two things (path + key) and it is
        // the only place the CLIENT path appears, which every subscription link needs. Discovery is
        // the right moment to learn it — it runs when a panel is added and when it is re-scanned.
        $config = $this->ok($this->api()->get($this->adminPath('/all-configs/')), 'listLocations');

        if ($client = self::clientPathIn($config)) {
            if ($client !== ($this->panel->meta['proxy_path_client'] ?? null)) {
                $this->panel->update([
                    'meta' => array_merge($this->panel->meta ?? [], ['proxy_path_client' => $client]),
                ]);
            }
        }

        return [new LocationInfo(
            ref: 'all',
            name: $this->panel->name ?: 'Hiddify',
            // The panel serves whatever protocols its own domains are configured for, per config, and
            // the user gets all of them — there is no single protocol to name.
            protocol: 'mixed',
            enabled: true,
            raw: ['synthetic' => true],
        )];
    }

    /**
     * Create — with a uuid we choose, so a retry finds the account instead of making another.
     *
     * The panel would happily generate a uuid, and that is the trap: the response is the only place
     * it appears, so a job that fails between the POST and storing the result has permanently lost
     * the account it just paid for. Deriving the uuid from the panel and the label makes the create
     * idempotent — the retry computes the same uuid, finds the user, and returns it.
     */
    public function createAccount(AccountSpec $spec): AccountResult
    {
        $uuid = $this->uuidFor($spec->label);

        // Keyed on the uuid because that is this panel's identity, but claimed on the LABEL — the
        // caller reasons about names, and the uuid is only a function of one. See adoptable().
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($uuid))) {
            return $existing;
        }

        $payload = array_merge([
            'usage_limit_GB' => $spec->dataLimitGb !== null && $spec->dataLimitGb > 0
                ? round($spec->dataLimitGb, 3)
                : self::UNLIMITED_GB,
            'mode' => $this->resetValue($spec, ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly']) ?? 'no_reset',
            'enable' => true,
            // Who this is and how they bought it, for an admin reading the panel rather than the bot.
            'comment' => (string) ($spec->note ?? ''),
        ], $this->startFields($spec));

        // The uuid is DERIVED from the name — see uuidFor() — so two orders that reduce to the same
        // label ask this panel for the same uuid, and the second is refused as a duplicate. That
        // makes the name the right thing to vary: a different name is a different uuid, which is the
        // only way out of the collision here.
        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($payload) {
                $uuid = $this->uuidFor($name);
                $this->ok($this->api()->post(
                    $this->adminPath('/user/'),
                    ['uuid' => $uuid, 'name' => $name] + $payload,
                ), 'createAccount');

                return $this->getAccount($uuid);
            },
            fn (string $name) => $this->tryGetAccount($this->uuidFor($name)),
            $spec->claim,
        );
    }

    /**
     * A stable uuid for this label on this panel.
     *
     * A hash wearing **version 4's** bits, and the version is not a detail: the panel validates with
     * `UUID(value, version=4)` and then compares the string back, which rewrites the version nibble —
     * so anything not already a 4 fails the comparison, is thrown away, and the panel invents a random
     * uuid instead. The create then succeeds and the read-back 404s, because the account exists under
     * a name only the panel knows. A live panel is where that was found; a v5-shaped uuid looks
     * perfectly valid until it meets that check.
     *
     * The variant nibble is forced into 8–b for the same reason.
     *
     * The panel id is in the hash so the same customer's label on two panels — which is what a node
     * migration is — cannot resolve to one account.
     */
    private function uuidFor(string $label): string
    {
        $hash = sha1(self::UUID_NAMESPACE.':'.$this->panel->id.':'.$label);

        return sprintf(
            '%s-%s-%04x-%04x-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            (hexdec(substr($hash, 12, 4)) & 0x0FFF) | 0x4000,
            (hexdec(substr($hash, 16, 4)) & 0x3FFF) | 0x8000,
            substr($hash, 20, 12),
        );
    }

    /**
     * Whether the clock starts now or on the first connection.
     *
     * The panel's default is «on first connection» — a null `start_date` — so a held account is the
     * one that sends nothing, and an ordinary sale is the one that has to say «today». Note that
     * `start_date` is only read when `package_days` is sent with it (see User::add_or_update), which
     * is why both always travel together.
     */
    private function startFields(AccountSpec $spec): array
    {
        if ($spec->isHeld()) {
            return [
                'package_days' => max(1, (int) $spec->holdDays),
                'start_date' => null,
            ];
        }

        return [
            'package_days' => self::daysUntil($spec->expiresAt),
            'start_date' => CarbonImmutable::now()->toDateString(),
        ];
    }

    /**
     * Whole days from today until an expiry, rounded UP and never below one.
     *
     * Rounding up because the alternative shortchanges the customer: a 30-day plan sold at noon is
     * 29.5 days of calendar difference, and 29 days is not what they bought. One is the floor because
     * the panel has no shorter unit — an hourly trial becomes a day here, which is the limitation
     * named in the class docblock.
     */
    private static function daysUntil(?DateTimeInterface $expiry): int
    {
        if ($expiry === null) {
            return 10000; // the panel's own ceiling on remaining_days: «no meaningful end»
        }

        $seconds = $expiry->getTimestamp() - CarbonImmutable::now()->getTimestamp();

        return max(1, (int) ceil($seconds / 86400));
    }

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->ok($this->api()->get($this->adminPath('/user/'.rawurlencode($externalId).'/')), 'getAccount');

        return $this->toResult(is_array($u) ? $u : []);
    }

    /** The account if this uuid exists, else null (never throws — the caller will create). */
    private function tryGetAccount(string $uuid): ?AccountResult
    {
        try {
            $res = $this->api()->get($this->adminPath('/user/'.rawurlencode($uuid).'/'));
            if ($res->successful() && ! empty($res->json('uuid'))) {
                return $this->toResult($res->json());
            }
        } catch (Throwable) {
            // not found / transient — the caller will create
        }

        return null;
    }

    /**
     * Bulk read: one request for every user this admin owns.
     *
     * `GET /user/` returns the whole list unpaginated, which makes this the cheapest reconciliation
     * of any panel here — a page of 500 accounts costs one HTTP call rather than 500.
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
            foreach ($this->allUsers() as $user) {
                $uuid = $user['uuid'] ?? null;
                if ($uuid !== null && isset($wanted[(string) $uuid])) {
                    // No per-config fetch here: that is one extra HTTP call per ACCOUNT, which would
                    // turn the cheapest bulk read of any panel into the most expensive. The sync job
                    // keeps the configs it already stored when a result carries none.
                    $out[(string) $uuid] = $this->toResult($user, withConfigs: false);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // Degrade to per-account reads: a failed bulk read must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        return $out;
    }

    /**
     * Extend by moving the finish line, which here means re-counting the package from its start.
     *
     * `package_days` is relative to `start_date`, so «expires on the 30th» has to be expressed as a
     * number of days since the account began — not since today, which would silently add the days the
     * customer has already used.
     */
    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $current = $this->read($externalId);
        $start = self::parseDate($current['start_date'] ?? null);

        // Whole days between two DATES, because that is what package_days counts: an expiry of
        // «today + 50» on an account that started 10 days ago is a 60-day package. Rounding the raw
        // span up instead would add a day on every extension, for nothing but the time of day.
        $days = $start !== null
            ? max(1, (int) floor((
                CarbonImmutable::createFromInterface($newExpiry)->startOfDay()->getTimestamp()
                - $start->startOfDay()->getTimestamp()
            ) / 86400))
            : self::daysUntil($newExpiry);

        $fields = ['package_days' => $days];

        // A never-started account being extended stays unstarted: its clock is still the customer's
        // to begin, and stamping a start date here would spend days they have not used.
        if ($start !== null) {
            $fields['start_date'] = $start->toDateString();
        } else {
            $fields['start_date'] = null;
        }

        $this->patch($externalId, $fields, 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $current = $this->getAccount($externalId);

        // An unlimited account has no cap to raise, and setting one would REDUCE what the customer
        // has. Leave it unlimited.
        if ($current->dataLimitGb !== null) {
            $this->patch($externalId, [
                'usage_limit_GB' => round($current->dataLimitGb + $extraGb, 3),
            ], 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live user — its `mode`, patched like every other field. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'], 'no_reset')) {
            $this->patch($externalId, ['mode' => $value], 'setResetStrategy');
        }
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $this->patch($externalId, [
            'usage_limit_GB' => ($dataLimitGb !== null && $dataLimitGb > 0)
                ? round($dataLimitGb, 3)
                : self::UNLIMITED_GB,
        ], 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /**
     * Reset usage by writing it back to zero, because there is no reset endpoint.
     *
     * `current_usage_GB` is a writable field on the user (the admin dashboard's own reset does the
     * same thing), and `last_reset_time` is what the panel shows an operator afterwards — writing one
     * without the other leaves the panel claiming a reset that never happened.
     */
    public function resetTraffic(string $externalId): AccountResult
    {
        $this->patch($externalId, [
            'current_usage_GB' => 0,
            'last_reset_time' => CarbonImmutable::now()->toDateTimeString(),
        ], 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $this->patch($externalId, ['enable' => $enabled], 'setEnabled');

        return $this->getAccount($externalId);
    }

    /**
     * Rotating the link means rotating the ACCOUNT's uuid — they are the same thing here.
     *
     * The panel supports it directly: a PATCH to the old uuid carrying a new one renames the row in
     * place (`add_or_update` looks the user up by `old_uuid` and then assigns `uuid`), so the
     * customer's usage, expiry and cap all survive while every previously handed-out link dies.
     *
     * The returned AccountResult therefore carries a DIFFERENT external id than the one passed in,
     * which is why the three callers of this method persist `externalId` from the result.
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $fresh = (string) Str::uuid();

        $this->patch($externalId, ['uuid' => $fresh], 'revokeSubscription');

        return $this->getAccount($fresh);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete($this->adminPath('/user/'.rawurlencode($externalId).'/'));

        // An account already gone is the desired end state, so 404 is success. Anything else is a
        // real failure the caller should see — the purge cron would otherwise drop our row while the
        // panel keeps serving the customer's config.
        if (! $res->successful() && $res->status() !== 404) {
            throw new RuntimeException("Hiddify deleteAccount failed (HTTP {$res->status()}): ".$this->detail($res));
        }
    }

    /**
     * Uuids the panel has seen connect in the last two minutes.
     *
     * `last_online` is a timestamp on each user rather than an endpoint, so the window matches the
     * one MarzneshinAdapter and RebeccaAdapter use — the result only stamps `last_connect_at`, so a
     * generous window costs nothing while a mean one loses connections between sync passes.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = CarbonImmutable::now()->subMinutes(2);
        $out = [];

        try {
            foreach ($this->allUsers() as $user) {
                $seen = $user['last_online'] ?? null;
                if ($seen === null || empty($user['uuid'])) {
                    continue;
                }
                try {
                    // The panel writes datetime.min for «never», which parses to year 1 and is
                    // rightly older than any cutoff.
                    if (CarbonImmutable::parse((string) $seen)->gte($cutoff)) {
                        $out[] = (string) $user['uuid'];
                    }
                } catch (Throwable) {
                    // an unparseable timestamp is not a connection
                }
            }
        } catch (Throwable $e) {
            report($e);

            return []; // best-effort, like every other adapter's online list
        }

        return $out;
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Every user this admin owns, in one call.
     *
     * @return list<array<string,mixed>>
     */
    private function allUsers(): array
    {
        $body = $this->ok($this->api()->get($this->adminPath('/user/')), 'listUsers');

        if (! is_array($body)) {
            return [];
        }

        // A bare list is what the panel sends; an envelope is what a proxy in front of it might.
        $items = array_is_list($body) ? $body : ($body['users'] ?? $body['data'] ?? null);

        if (! is_array($items) || ! array_is_list($items)) {
            return [];
        }

        return array_values(array_filter($items, 'is_array'));
    }

    /** The raw user payload, for the edits that have to read before they write. */
    private function read(string $externalId): array
    {
        $u = $this->ok($this->api()->get($this->adminPath('/user/'.rawurlencode($externalId).'/')), 'read');

        return is_array($u) ? $u : [];
    }

    private function patch(string $externalId, array $fields, string $op): void
    {
        $this->ok(
            $this->api()->patch($this->adminPath('/user/'.rawurlencode($externalId).'/'), $fields),
            $op,
        );
    }

    /**
     * @throws RuntimeException when the payload carries no user
     *
     * A read that resolves to no uuid is a failed read, not an empty account — and here the uuid is
     * also the subscription link, so storing an empty one would hand a customer a link to the panel's
     * own front page.
     */
    private function toResult(array $u, bool $withConfigs = true): AccountResult
    {
        $uuid = (string) ($u['uuid'] ?? '');

        if ($uuid === '') {
            throw new RuntimeException("Hiddify returned no user for panel #{$this->panel->id}.");
        }

        $limitGb = isset($u['usage_limit_GB']) ? (float) $u['usage_limit_GB'] : null;
        $usedGb = (float) ($u['current_usage_GB'] ?? 0);
        $days = isset($u['package_days']) ? (int) $u['package_days'] : null;
        $start = self::parseDate($u['start_date'] ?? null);

        // No start date means the customer has never connected, so the clock has not begun — the same
        // state Marzban calls `on_hold`, except that here it is where every account begins.
        $held = $start === null;

        $expiresAt = ($start !== null && $days !== null)
            ? $start->startOfDay()->addDays($days)->endOfDay()
            : null;

        return new AccountResult(
            externalId: $uuid,
            subscriptionUrl: $this->absoluteSubUrl('/'.$this->clientPath().'/'.$uuid.'/'),
            configs: $withConfigs ? $this->configs($uuid) : [],
            usedTrafficBytes: (int) round($usedGb * 1073741824),
            dataLimitGb: ($limitGb !== null && $limitGb > 0 && $limitGb < self::UNLIMITED_GB)
                ? round($limitGb, 3)
                : null,
            expiresAt: $expiresAt,
            status: self::normalizeStatus($u, $limitGb, $usedGb, $days, $start),
            notStarted: $held,
            holdDays: $held ? $days : null,
            raw: $u,
        );
    }

    /**
     * The per-config URIs, from the panel's own user-side API.
     *
     * Authenticated by the uuid IN THE PATH — that blueprint is mounted at
     * `/{proxy_path}/{uuid}/api/v2/user/`, so it needs no admin key, which is also why it is safe to
     * call for one account at a time.
     *
     * Best-effort by design: this enriches an account read that has already succeeded, so a slow or
     * unhappy panel must degrade to «subscription link only» rather than fail a provision or abort a
     * sync pass. ConfigDelivery already falls back to the subscription URL when configs are empty.
     *
     * @return list<string>
     */
    private function configs(string $uuid): array
    {
        try {
            $res = $this->client()->timeout(10)->get('/'.$this->clientPath().'/'.$uuid.'/api/v2/user/all-configs/');

            if (! $res->successful()) {
                return [];
            }

            $items = $res->json();
        } catch (Throwable) {
            return [];
        }

        if (! is_array($items)) {
            return [];
        }

        $out = [];

        foreach ($items as $item) {
            $link = is_array($item) ? ($item['link'] ?? null) : null;
            if (is_string($link) && str_contains($link, '://')) {
                $out[] = $link;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Collapse the panel's several fields into the one status the bot uses.
     *
     * Order matters, and mirrors the panel's own `is_active`: the admin's switch outranks everything,
     * and «out of traffic» and «out of days» are distinguishable here and must stay so — the customer
     * is offered extra volume for one and a renewal for the other.
     */
    private static function normalizeStatus(
        array $u,
        ?float $limitGb,
        float $usedGb,
        ?int $days,
        ?CarbonImmutable $start,
    ): string {
        if (($u['enable'] ?? true) === false) {
            return 'disabled';
        }
        if ($limitGb !== null && $limitGb > 0 && $usedGb >= $limitGb) {
            return 'limited';
        }
        if ($start === null) {
            return 'on_hold';
        }
        // Whole days elapsed, computed from timestamps rather than diffInDays() — whose sign
        // convention differs between Carbon majors, and «expired» is not a thing to get backwards.
        $elapsed = (int) floor(
            (CarbonImmutable::now()->startOfDay()->getTimestamp() - $start->startOfDay()->getTimestamp()) / 86400
        );

        if ($days !== null && ($days - $elapsed) < 0) {
            return 'expired';
        }

        return 'active';
    }

    /** `2026-08-22`, or null for «never started» / anything unparseable. */
    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** Surface the panel's own error text; apiflask answers as `{"message": …}` or `{"detail": …}`. */
    private function detail(Response $res): string
    {
        foreach (['message', 'detail', 'msg'] as $key) {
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
                'Hiddify %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->status());
        }

        return $res->json();
    }
}
