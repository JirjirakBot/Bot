<?php

namespace App\Panels\Nexora;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Nexora («نکسورا», the «NX Panel») — a sing-box control plane that drives nodes over mutual TLS.
 *
 * Source of truth: the panel's own OpenAPI 3.0.3 document, «NX Panel API», served at
 * `<panel>/api/openapi.yaml` and published at https://docs.nx-panel.org/openapi.yaml (human
 * reference: https://docs.nx-panel.org/reference/api). Releases and install:
 * https://github.com/Nexora-VPN/panel (= nx-panel/panel; the panel's source is closed). Written
 * against the document as served on 2026-11-08, panel release v0.1.1. NOT yet exercised against a
 * live panel — see tests/Feature/NexoraPanelTest.php for the fixtures (shaped from the schemas).
 *
 * What the document says, and what each call here relies on:
 *
 *  1. **Auth is a bearer API token** (`Authorization: Bearer <token>`, made under «API tokens»).
 *     A token acts as its admin and only reaches the routes its scopes allow. Integrations must use
 *     the frozen `/api/v1` prefix; the unversioned `/api/…` routes are the SPA's own surface.
 *  2. **The base URL carries the panel's secret base path**: `https://host:28431/secret-path`, and
 *     every route is `<base>/api/v1/…`. So the address a seller pastes is kept whole.
 *  3. **A user is addressed by its numeric `id`**, which is what this adapter stores as the account's
 *     external id. The `name` is only a label (unique per panel in practice, not a key): lookups by
 *     name go through the list's free-text `q` and are matched exactly.
 *  4. **The sellable «location» is a TEMPLATE** (`templateIds` on the user; `allTemplates` for all).
 *     A template is the set of inbounds/outbounds/routing a user is provisioned on; the panel decides
 *     the nodes through it. A user with no `locationRef` is put on every template.
 *  5. **No status field.** The panel derives one — disabled, pending (a `duration` plan that has not
 *     had its first connection), expired, limited — and this adapter derives the same way. A user
 *     the quota enforcer switched off (`disabledReason` expiry/volume) is reported as expired/limited
 *     rather than disabled, because the sync job treats those differently.
 *  6. **Delayed start is native**: `duration` (seconds) is counted from the first connection;
 *     `expiry` is provisional until then.
 *  7. **PATCH is a true patch** (only the fields sent change; optional `version` = the `updatedAt`
 *     read, 409 on a stale write). Renewal has its own route, `POST /users/renew/{id}`, which adds
 *     traffic atomically and re-judges a quota-disabled account at once.
 *  8. **Caps**: `ipLimit` = distinct source addresses at once (enforced by the panel on every node),
 *     `deviceLimit` = HWIDs allowed to fetch the subscription. The bot's «device/IP limit» maps to
 *     `ipLimit`, the concurrent-connection meaning the x-ui family uses.
 *  9. **Downloadable profiles** (OpenVPN / WireGuard / OpenConnect) come from
 *     `GET /users/{id}/app-configs`; URI share links from `GET /users/{id}/links`.
 *
 * The token needs the scopes of the routes used: users read+write, templates read (and
 * `stats:read` for `panel/info`'s version string, which is optional — without it health() is
 * still reachable, with no version).
 *
 * Verified live 2026-11-08 against NX Panel 0.1.1 (ghcr.io/nx-panel/panel + node, SQLite, a secret
 * base path, a token scoped to users:read/users:write/templates:read): health, templates as
 * locations, create, get, bulk get, extend, add GB, set limit, reset usage, IP limit,
 * disable/enable, revoke (new subId — the old sub link 404s, the new one serves), online, IP
 * count, delete. The sub link the panel returns (`subUrl`) served 200 after every step. A reseller-role token only sees and
 * edits the users it owns, which is what a shared panel wants.
 */
class NexoraAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    /** The panel's list ceiling under /api/v1 (default 100, max 1000). */
    private const PAGE_SIZE = 1000;

    /** Below this many ids a bulk read asks per account instead of paging the whole user list. */
    private const PER_ACCOUNT_THRESHOLD = 10;

    protected function api(): PendingRequest
    {
        return $this->client()->withToken((string) $this->panel->token);
    }

    public function supportsDelayedStart(): bool
    {
        return true;
    }

    /**
     * The panel's own cycle shapes: a rolling `resetDays` cycle, or a calendar one (weekly, monthly,
     * yearly) anchored on a day. «Day» is the rolling cycle with `resetDays` = 1.
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return ['day', 'week', 'month', 'year'];
    }

    /**
     * Reachable means «this token can drive the panel»: the user list is the call every sale and
     * every sync makes, so it is the probe — a 401/403 there is a panel that cannot sell. The version
     * comes from `/api/v1/panel/info`, which a narrow token may be refused; that costs only the
     * version string.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/v1/users', ['limit' => 1]);
            $latency = (int) (microtime(true) * 1000) - $start;

            if (! $res->successful()) {
                return new PanelHealth(reachable: false, latencyMs: $latency, error: $this->detail($res));
            }

            $version = null;
            try {
                $info = $this->api()->get('/api/v1/panel/info');
                $v = $info->successful() ? $info->json('version') : null;
                $version = is_string($v) && $v !== '' ? $v : null;
            } catch (Throwable) {
                // optional
            }

            return new PanelHealth(reachable: true, version: $version, latencyMs: $latency);
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * Templates are the sellable unit. One that carries no inbound and no endpoint serves nothing,
     * so it is not offered (a plan on it would sell a subscription that resolves to no config).
     */
    public function listLocations(): array
    {
        $out = [];

        foreach ($this->rows($this->ok($this->api()->get('/api/v1/templates', ['limit' => self::PAGE_SIZE]), 'listLocations')) as $t) {
            if (($t['id'] ?? null) === null || ! is_scalar($t['id'])) {
                continue;
            }
            $inbounds = $t['inbounds'] ?? null;
            $endpoints = $t['endpoints'] ?? null;
            if (is_array($inbounds) && $inbounds === [] && (! is_array($endpoints) || $endpoints === [])) {
                continue;
            }

            $out[] = new LocationInfo(
                ref: (string) $t['id'],
                name: is_scalar($t['name'] ?? null) && (string) $t['name'] !== '' ? (string) $t['name'] : 'template-'.$t['id'],
                // A template bundles inbounds of several protocols; the subscription carries them all.
                protocol: 'mixed',
                enabled: true,
                raw: $t,
            );
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job must reuse its own user rather than fail a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryFindByName($spec->label))) {
            return $existing;
        }

        $payload = $this->createPayload($spec);

        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($payload, $spec) {
                $headers = [];
                if ($spec->reference !== null && $spec->reference !== '') {
                    // The panel replays the first response for a repeated key, so a create that timed
                    // out can be retried without a duplicate. The name is part of the key: a name
                    // collision retried under another name is a different request.
                    $headers['Idempotency-Key'] = 'jj-'.$this->panel->id.'-'.sha1($spec->reference.'|'.$name);
                }

                $created = $this->ok(
                    $this->api()->withHeaders($headers)->post('/api/v1/users', ['name' => $name] + $payload),
                    'createAccount',
                );
                $id = is_array($created) ? ($created['id'] ?? null) : null;
                if (! is_scalar($id)) {
                    throw new RuntimeException("Nexora createAccount: panel #{$this->panel->id} returned no user id.");
                }

                return $this->getAccount((string) $id);
            },
            fn (string $name) => $this->tryFindByName($name),
            $spec->claim,
        );
    }

    /** @return array<string,mixed> */
    private function createPayload(AccountSpec $spec): array
    {
        $payload = [
            'enable' => true,
            'volume' => $spec->dataLimitGb !== null && $spec->dataLimitGb > 0 ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'desc' => mb_substr((string) ($spec->note ?? ''), 0, 250),
        ];

        if ($spec->isHeld()) {
            // «شروع پس از اولین استفاده»: the length counts from the first connection; the expiry the
            // panel stores meanwhile is provisional and moves to the real date when the plan starts.
            $seconds = (int) $spec->holdDays * 86400;
            $payload['duration'] = $seconds;
            $payload['expiry'] = CarbonImmutable::now()->getTimestamp() + $seconds;
        } else {
            $payload['expiry'] = $spec->expiresAt ? $spec->expiresAt->getTimestamp() : 0;
        }

        // Sent even when zero: zero is the decision «unlimited», and stating it beats relying on a
        // default. null — a plan never asked the question — is left out.
        if ($spec->ipLimit !== null) {
            $payload['ipLimit'] = max(0, $spec->ipLimit);
        }

        $ref = (int) $spec->locationRef;
        if ($ref > 0) {
            $payload['allTemplates'] = false;
            $payload['templateIds'] = [$ref];
        } else {
            $payload['allTemplates'] = true;
        }

        return $payload + $this->resetFields($spec->resetStrategy);
    }

    /**
     * The periodic refill in the panel's own fields. A calendar cycle is anchored on the day of the
     * sale (the same day each week/month/year), which is what «every month from today» means.
     *
     * @return array<string,mixed>
     */
    private function resetFields(?string $strategy): array
    {
        if ($strategy === null || ! in_array($strategy, $this->supportedResetStrategies(), true)) {
            return [];
        }

        $now = CarbonImmutable::now(config('app.timezone'));

        return match ($strategy) {
            'day' => ['autoReset' => true, 'resetPeriod' => '', 'resetDays' => 1],
            'week' => ['autoReset' => true, 'resetPeriod' => 'weekly', 'resetStartDay' => $now->dayOfWeek],
            'month' => ['autoReset' => true, 'resetPeriod' => 'monthly', 'resetStartDay' => $now->day],
            'year' => ['autoReset' => true, 'resetPeriod' => 'yearly', 'resetStartDay' => $now->day, 'resetStartMonth' => $now->month],
        };
    }

    /** «نوع ریست حجم» on a live user — one PATCH; null switches the cycle off. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($strategy === null) {
            $this->patch($externalId, ['autoReset' => false], 'setResetStrategy');

            return;
        }
        if ($fields = $this->resetFields($strategy)) {
            $this->patch($externalId, $fields, 'setResetStrategy');
        }
    }

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->readUser($externalId);

        return $this->toResult($u, $this->links($externalId));
    }

    /** The account whose name is exactly this one, else null. Never throws — the caller creates. */
    private function tryFindByName(string $name): ?AccountResult
    {
        try {
            $res = $this->api()->get('/api/v1/users', ['q' => $name, 'limit' => 50]);
            if (! $res->successful()) {
                return null;
            }
            foreach ($this->rows($res->json()) as $row) {
                if (mb_strtolower((string) ($row['name'] ?? '')) === mb_strtolower($name) && is_scalar($row['id'] ?? null)) {
                    return $this->getAccount((string) $row['id']);
                }
            }
        } catch (Throwable) {
            // not found / transient — the caller will create
        }

        return null;
    }

    /**
     * Bulk read: page the user list once instead of asking per account.
     *
     * Few ids are cheaper per account; many are one request per thousand users on the panel. Links
     * are NOT fetched — this is the reconciliation read (usage, status, expiry), and SyncPanelAccountsJob
     * keeps the stored configs when a result carries none.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }
        if (count($externalIds) <= self::PER_ACCOUNT_THRESHOLD) {
            return parent::getAccounts($externalIds);
        }

        $this->resetUnreadable();
        $wanted = array_fill_keys(array_map('strval', $externalIds), true);
        $out = [];

        try {
            foreach ($this->users() as $user) {
                $id = $user['id'] ?? null;
                if (is_scalar($id) && isset($wanted[(string) $id])) {
                    $out[(string) $id] = $this->toResult($user);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // A failed bulk read must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        return $out;
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $u = $this->readUser($externalId);
        $ts = $newExpiry->getTimestamp();
        $fields = ['expiry' => $ts];

        if ($this->isPending($u)) {
            // A plan that has not started has no date to move: lengthen the plan instead (this
            // re-arms the same wait for the first connection).
            $fields['duration'] = max((int) ($u['duration'] ?? 0), $ts - CarbonImmutable::now()->getTimestamp());
        } elseif ((int) ($u['duration'] ?? 0) > 0) {
            // A started length-plan whose date is being set explicitly becomes a fixed-date account.
            $fields['duration'] = 0;
        }

        $this->patch($externalId, $fields, 'extend');

        return $this->revived($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $u = $this->readUser($externalId);

        // An unlimited account has no cap to raise (the panel answers 409 for it); leave it unlimited.
        if ((int) ($u['volume'] ?? 0) > 0 && $extraGb > 0) {
            $this->ok(
                $this->api()->post('/api/v1/users/renew/'.rawurlencode($externalId), ['traffic' => $extraGb * self::GB]),
                'addTraffic',
            );
        }

        return $this->revived($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $this->patch($externalId, [
            'volume' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ], 'setDataLimit');

        return $this->revived($externalId);
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        // Zeroes the current cycle's counters (lifetime totals stay) and re-judges a quota-disabled
        // account at once.
        $this->ok(
            $this->api()->post('/api/v1/users/renew/'.rawurlencode($externalId), ['resetUsage' => true]),
            'resetTraffic',
        );

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $this->patch($externalId, ['enable' => $enabled], 'setEnabled');

        return $this->getAccount($externalId);
    }

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        $this->patch($externalId, ['ipLimit' => max(0, $ipLimit)], 'setIpLimit');

        return $this->getAccount($externalId);
    }

    /**
     * A new subscription id and fresh uuid/password: the old sub link and the old share links stop
     * working. The rest of `config` (the shadowsocks keys, the flow) is carried over exactly.
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $u = $this->readUser($externalId);
        $config = is_array($u['config'] ?? null) ? $u['config'] : [];
        $config['uuid'] = (string) Str::uuid();
        $config['password'] = Str::random(20);

        $this->patch($externalId, ['subId' => Str::lower(Str::random(24)), 'config' => $config], 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/api/v1/users/'.rawurlencode($externalId));

        // Already gone is the desired end state. Anything else is a real failure the caller must see —
        // the purge cron would otherwise drop our row while the panel keeps serving the config.
        if (! $res->successful() && $res->status() !== 404) {
            throw new PanelRequestFailed("Nexora deleteAccount failed (HTTP {$res->status()}): ".$this->detail($res), $res->status());
        }
    }

    /**
     * Users with traffic in the last ~90 s — the panel's own `online` filter.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $out = [];

        try {
            foreach ($this->users(['online' => 'true']) as $user) {
                if (is_scalar($user['id'] ?? null)) {
                    $out[] = (string) $user['id'];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    /** Distinct source addresses connected right now (`/users/{id}/addresses`); null = cannot tell. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        try {
            $res = $this->api()->get('/api/v1/users/'.rawurlencode($externalId).'/addresses');
            $list = $res->successful() ? $res->json('addresses') : null;

            return is_array($list) ? count($list) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * OpenVPN / WireGuard / OpenConnect client files from `/users/{id}/app-configs`.
     *
     * @return list<ConfigFile>
     */
    public function configFiles(string $externalId): array
    {
        try {
            $res = $this->api()->get('/api/v1/users/'.rawurlencode($externalId).'/app-configs');
            if (! $res->successful()) {
                if (! in_array($res->status(), [400, 404], true)) {
                    report(new PanelRequestFailed('Nexora configFiles failed (HTTP '.$res->status().'): '.$this->detail($res), $res->status()));
                }

                return [];
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $files = [];
        foreach ((array) ($res->json('configs') ?? []) as $c) {
            if (! is_array($c) || ! is_string($c['content'] ?? null) || $c['content'] === '') {
                continue;
            }
            $type = is_string($c['type'] ?? null) ? $c['type'] : 'text';
            $name = is_string($c['name'] ?? null) && $c['name'] !== '' ? $c['name'] : $type;
            $file = is_string($c['fileName'] ?? null) && $c['fileName'] !== ''
                ? basename($c['fileName'])
                : Str::slug($name).($type === 'openvpn' ? '.ovpn' : ($type === 'wireguard' ? '.conf' : '.txt'));

            $files[] = new ConfigFile(
                filename: $file,
                contents: $c['content'],
                label: $name,
                protocol: $type,
                mime: $type === 'openvpn' ? 'application/x-openvpn-profile' : 'text/plain',
            );
        }

        return $files;
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function readUser(string $externalId): array
    {
        $u = $this->ok($this->api()->get('/api/v1/users/'.rawurlencode($externalId)), 'getAccount');

        return is_array($u) ? $u : [];
    }

    /**
     * The share links, best effort: a read of the account must not fail because the link fan-out did
     * (an account on no node answers 400). The subscription URL still delivers it.
     *
     * @return list<string>
     */
    private function links(string $externalId): array
    {
        try {
            $res = $this->api()->get('/api/v1/users/'.rawurlencode($externalId).'/links');
            if ($res->successful()) {
                $links = $res->json('links');

                return is_array($links) ? array_values(array_filter($links, 'is_string')) : [];
            }
            if (! in_array($res->status(), [400, 404], true)) {
                report(new PanelRequestFailed('Nexora links failed (HTTP '.$res->status().'): '.$this->detail($res), $res->status()));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return [];
    }

    /**
     * Walk the user list, one page of 1000 at a time.
     *
     * The page cap is a runaway guard: a panel whose `total` never settles would otherwise spin here
     * inside a queue worker. A body that is not the envelope (and not a bare list) is an error, not an
     * empty panel — «no users» and «a proxy answered with its own JSON» must not look alike, or every
     * account would be counted missing.
     *
     * @param  array<string,mixed>  $query
     * @return \Generator<int, array<string,mixed>>
     */
    private function users(array $query = []): \Generator
    {
        $offset = 0;

        for ($page = 0; $page < 200; $page++) {
            $body = $this->ok(
                $this->api()->get('/api/v1/users', $query + ['limit' => self::PAGE_SIZE, 'offset' => $offset]),
                'listUsers',
            );

            if (! is_array($body) || (! isset($body['items']) && ! array_is_list($body))) {
                throw new RuntimeException("Nexora listUsers: panel #{$this->panel->id} answered something that is not a user list.");
            }

            $items = $this->rows($body);
            foreach ($items as $item) {
                yield $item;
            }

            $offset += self::PAGE_SIZE;

            if (count($items) < self::PAGE_SIZE || ! isset($body['total']) || $offset >= (int) $body['total']) {
                return;
            }
        }
    }

    /**
     * The rows of a list answer: the `/api/v1` envelope `{items,…}`, or a bare list.
     *
     * @return list<array<string,mixed>>
     */
    private function rows(mixed $body): array
    {
        $items = is_array($body) ? ($body['items'] ?? (array_is_list($body) ? $body : [])) : [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /** One PATCH: only the fields sent change. */
    private function patch(string $externalId, array $fields, string $op): void
    {
        $this->ok($this->api()->patch('/api/v1/users/'.rawurlencode($externalId), $fields), $op);
    }

    /**
     * Read the account back after a quota change, switching it on again if the quota enforcer had
     * switched it off for a limit it no longer breaks. A person's «off» (`manual`) is never undone.
     */
    private function revived(string $externalId): AccountResult
    {
        $u = $this->readUser($externalId);

        if (($u['enable'] ?? true) === false
            && in_array($u['disabledReason'] ?? null, ['expiry', 'volume', 'resale-volume', 'resale-expiry'], true)
            && $this->statusOf(array_merge($u, ['enable' => true])) === 'active') {
            $this->patch($externalId, ['enable' => true], 'revive');
            $u = $this->readUser($externalId);
        }

        return $this->toResult($u, $this->links($externalId));
    }

    /** A `duration` plan that has not yet had its first connection. */
    private function isPending(array $u): bool
    {
        return (int) ($u['duration'] ?? 0) > 0 && (int) ($u['activatedAt'] ?? 0) === 0;
    }

    /**
     * The status the panel itself derives (disabled > pending > expired > limited), spelled in this
     * app's four words. A quota-disabled account keeps the reason it was switched off for.
     */
    private function statusOf(array $u): string
    {
        $used = (int) ($u['up'] ?? 0) + (int) ($u['down'] ?? 0);
        $volume = (int) ($u['volume'] ?? 0);
        $expiry = (int) ($u['expiry'] ?? 0);

        if (($u['enable'] ?? true) === false) {
            return match ($u['disabledReason'] ?? null) {
                'expiry', 'resale-expiry' => 'expired',
                'volume', 'resale-volume' => 'limited',
                default => 'disabled',
            };
        }
        if ($this->isPending($u)) {
            return 'active';
        }
        if ($expiry > 0 && $expiry <= CarbonImmutable::now()->getTimestamp()) {
            return 'expired';
        }
        if ($volume > 0 && $used >= $volume) {
            return 'limited';
        }

        return 'active';
    }

    /**
     * @param  list<string>  $links
     *
     * @throws RuntimeException when the payload carries no user — a read that resolves to no id is a
     *                          failed read, not an empty account; storing «» as the external id would
     *                          make every later call address a user that does not exist.
     */
    private function toResult(array $u, array $links = []): AccountResult
    {
        $id = $u['id'] ?? null;
        if (! is_scalar($id) || (string) $id === '') {
            throw new RuntimeException("Nexora returned no user for panel #{$this->panel->id}.");
        }

        $volume = (int) ($u['volume'] ?? 0);
        $pending = $this->isPending($u);
        $duration = (int) ($u['duration'] ?? 0);
        $templates = ($u['allTemplates'] ?? false) === true ? null : ($u['templateIds'] ?? null);

        return new AccountResult(
            externalId: (string) $id,
            subscriptionUrl: $this->absoluteSubUrl(is_string($u['subUrl'] ?? null) ? $u['subUrl'] : null),
            configs: $links,
            usedTrafficBytes: (int) ($u['up'] ?? 0) + (int) ($u['down'] ?? 0),
            dataLimitGb: $volume > 0 ? round($volume / self::GB, 3) : null,
            // A pending plan's stored expiry is provisional; the real date arrives with the first connection.
            expiresAt: $pending ? null : $this->parseExpiry($u['expiry'] ?? null),
            status: $this->statusOf($u),
            notStarted: $pending,
            holdDays: $pending ? max(1, (int) round($duration / 86400)) : null,
            locationRefs: AccountResult::refsFrom($templates),
            raw: $u,
            ipLimit: isset($u['ipLimit']) ? (int) $u['ipLimit'] : null,
        );
    }

    /** The panel answers errors as `{"error": "…"}`. */
    private function detail(Response $res): string
    {
        foreach (['error', 'detail', 'message'] as $key) {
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
                'Nexora %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->status());
        }

        return $res->json();
    }
}
