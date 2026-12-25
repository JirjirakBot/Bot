<?php

namespace App\Panels\WgMate;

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
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * WG-Mate — a WireGuard / AmneziaWG panel with users, quotas and subscription links.
 *
 * ── Where this contract comes from, and how far it was checked ─────────────────────────────────
 *
 * WG-Mate publishes no API documentation this adapter could be built from. The reference is the Mirza bot's
 * driver — the flow the owner asked to match — read for WHICH routes and fields it uses, nothing copied.
 * NOT VERIFIED AGAINST A LIVE WG-Mate: tests/Feature/WgMatePanelTest.php drives a simulator shaped from that
 * flow. What each call relies on:
 *
 *  1. **Auth** is an API key in the `X-API-Key` header; every route is under `/api`. Answers are
 *     `{"data": …}`; an error is HTTP ≥ 400 with `{"error": "…"}`.
 *  2. A user is addressed by `id`, found by `GET /users/by-username/{name}`; the external id stored here is the
 *     username (it is unique, and is what the customer sees).
 *  3. **Create** `POST /users` — `username`, `note`, `quotaBytes` (0 = unlimited), `expiresAt` (ISO-8601 UTC, ""
 *     = none), `holdDays` (with an empty `expiresAt`: the clock starts at first use), `connLimit`, and where the
 *     user lives: `serverId` (and `protocols`), or `bindings`. Only `serverId` is driven here — the location ref
 *     is that id, or `auto` to let the panel place the user. `bindings` (a per-protocol placement) are not.
 *  4. **Change** `PATCH /users/{id}` with `quotaBytes` and/or `expiresAt`; a user the panel switched off for its
 *     quota (`status: disabled`, `disableReason: user_quota`) is switched back on with `POST …/enable`.
 *  5. **Actions** `POST /users/{id}/enable|disable|reset|revoke`, `DELETE /users/{id}`.
 *  6. **What the customer gets**: the panel's subscription page `/sub/{subToken}`, plus every share URI from
 *     `GET /users/{id}/subscription` (`data.configs[].shareUri` — `wireguard://` and `amneziawg://`) and the
 *     ready links from `GET /users/{id}/links`.
 *
 * Not available through this API as far as it is known: a list of servers (so locations are added by hand),
 * a list of users or online users (bulk reads go one by one, and online status is not reported), a periodic
 * refill, a per-account IP report, `.conf` downloads.
 */
class WgMateAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    private const DETAIL_MAX = 300;

    private const NAME_UNSAFE = '/[^A-Za-z0-9_.-]/';

    protected function api(): PendingRequest
    {
        $key = (string) ($this->panel->token ?? '');
        if ($key === '') {
            throw new RuntimeException("WG-Mate panel #{$this->panel->id} has no API key stored.");
        }

        return $this->client()->withHeaders(['X-API-Key' => $key])->asJson();
    }

    /** `holdDays` with no expiry: the days start counting when the user first connects. */
    public function supportsDelayedStart(): bool
    {
        return true;
    }

    // ── availability & discovery ────────────────────────────────────────

    /** A lookup of a name nobody has: 404 with the panel's own JSON is «alive»; 401/403/HTML is not. */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/users/by-username/'.rawurlencode('__health__'));
            $latency = (int) (microtime(true) * 1000) - $start;
            $answered = $res->successful() || ($res->status() === 404 && is_array($res->json()));

            return new PanelHealth(reachable: $answered, latencyMs: $latency, error: $answered ? null : $this->detail($res));
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /** The panel exposes no server list to this adapter: «auto» (the panel places the user) is the one discovered location. */
    public function listLocations(): array
    {
        $res = $this->api()->get('/api/users/by-username/'.rawurlencode('__health__'));
        if (! $res->successful() && ! ($res->status() === 404 && is_array($res->json()))) {
            throw new PanelRequestFailed('WG-Mate listLocations failed (HTTP '.$res->status().'): '.$this->detail($res), $res->status());
        }

        return [new LocationInfo(ref: 'auto', name: 'WG-Mate (انتخاب خودکار سرور)', protocol: 'wireguard', enabled: true, network: 'udp')];
    }

    // ── accounts ────────────────────────────────────────────────────────

    public function createAccount(AccountSpec $spec): AccountResult
    {
        $label = $this->safeUsername($spec->label);

        if ($existing = $this->adoptable($spec, $label, $this->tryFind($label))) {
            return $existing;
        }

        $held = $spec->isHeld() && $spec->expiresAt === null;
        $ref = trim((string) $spec->locationRef);

        return $this->createUnderFreeName(
            $label,
            function (string $name) use ($spec, $held, $ref) {
                $body = [
                    'username' => $name,
                    'note' => mb_substr((string) ($spec->note ?? ''), 0, 250),
                    'quotaBytes' => $this->bytes($spec->dataLimitGb),
                    'expiresAt' => $spec->expiresAt !== null && ! $held ? $this->iso($spec->expiresAt) : '',
                ];
                if ($held) {
                    $body['holdDays'] = max(1, (int) $spec->holdDays);
                }
                if ($spec->ipLimit !== null && $spec->ipLimit > 0) {
                    $body['connLimit'] = (int) $spec->ipLimit;
                }
                if ($ref !== '' && strtolower($ref) !== 'auto') {
                    $body['serverId'] = $ref;
                }

                $created = $this->ok($this->api()->post('/api/users', $body), 'createAccount');
                if (! is_array($created['data'] ?? null) || ! isset($created['data']['id'])) {
                    throw new PanelRequestFailed("WG-Mate createAccount: panel #{$this->panel->id} did not return the new user.", 200);
                }

                // Read it back: the create answer names the user, but the limits are what the panel now holds.
                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryFind($name),
            $spec->claim,
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($this->readUser($externalId), withConfigs: true);
    }

    /**
     * Bulk reads (the sync) need the user record only: the share URIs cost two more requests per account and the
     * sync keeps the configs it already stored when a read carries none. A single getAccount() still fetches them
     * (delivery, a resend, the card's refresh).
     */
    protected function readForBulk(string $id): AccountResult
    {
        return $this->toResult($this->readUser($id), withConfigs: false);
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $u = $this->readUser($externalId);
        $this->patch($u, ['expiresAt' => $this->iso($newExpiry)], 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $u = $this->readUser($externalId);
        $quota = (int) ($u['quotaBytes'] ?? 0);

        // An unlimited account has no cap to raise.
        if ($quota > 0 && $extraGb > 0) {
            $this->patch($u, ['quotaBytes' => $quota + $extraGb * self::GB], 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $u = $this->readUser($externalId);
        $this->patch($u, ['quotaBytes' => $this->bytes($dataLimitGb)], 'setDataLimit');

        return $this->getAccount($externalId);
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        $u = $this->readUser($externalId);
        $this->ok($this->api()->post('/api/users/'.rawurlencode((string) $u['id']).'/reset'), 'resetTraffic');
        // The panel zeroes the counter and leaves a user its quota switched off as they were.
        if (($u['status'] ?? '') === 'disabled' && ($u['disableReason'] ?? '') === 'user_quota') {
            $this->ok($this->api()->post('/api/users/'.rawurlencode((string) $u['id']).'/enable'), 'resetTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $u = $this->readUser($externalId);
        $this->ok($this->api()->post('/api/users/'.rawurlencode((string) $u['id']).($enabled ? '/enable' : '/disable')), 'setEnabled');

        return $this->getAccount($externalId);
    }

    /** New keys and a new subscription token: what was handed out before stops working. */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $u = $this->readUser($externalId);
        $this->ok($this->api()->post('/api/users/'.rawurlencode((string) $u['id']).'/revoke'), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        try {
            $u = $this->readUser($externalId);
        } catch (PanelRequestFailed $e) {
            if ($e->isNotFound()) {
                return; // already gone is the desired end state
            }
            throw $e;
        }

        $res = $this->api()->delete('/api/users/'.rawurlencode((string) $u['id']));
        if (! $res->successful() && $res->status() !== 404) {
            throw new PanelRequestFailed("WG-Mate deleteAccount failed (HTTP {$res->status()}): ".$this->detail($res), $res->status());
        }
    }

    /** No online list on this API. */
    public function listOnline(): array
    {
        return [];
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function readUser(string $name): array
    {
        $res = $this->api()->get('/api/users/by-username/'.rawurlencode($name));
        // «Not there» is the PANEL saying so: a 404 with its own JSON. A 404 web page (a proxy, a wrong base path)
        // or a 200 that is not the panel's answer says nothing about this user — status 0, never «absent».
        if ($res->status() === 404 && ! is_array($res->json())) {
            throw new PanelRequestFailed('WG-Mate getAccount answered HTTP 404 with no JSON: '.$this->detail($res), 0);
        }
        $body = $this->ok($res, 'getAccount');
        $u = is_array($body) ? ($body['data'] ?? null) : null;
        if (! is_array($u) || ! isset($u['id'])) {
            throw new PanelRequestFailed("WG-Mate getAccount: panel #{$this->panel->id} did not return user «{$name}».", 0);
        }

        return $u;
    }

    private function tryFind(string $name): ?AccountResult
    {
        try {
            return $this->getAccount($name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * One PATCH; a user the panel had switched off for its QUOTA is switched back on when the change lifts the
     * quota (a person's own disable is never undone).
     *
     * @param  array<string,mixed>  $u
     * @param  array<string,mixed>  $fields
     */
    private function patch(array $u, array $fields, string $op): void
    {
        $id = rawurlencode((string) $u['id']);
        $this->ok($this->api()->patch('/api/users/'.$id, $fields), $op);

        // Only a change to the QUOTA that actually leaves room (unlimited, or above what was used) lifts the
        // quota switch-off; a new expiry alone does not, and the panel would just switch it off again.
        $lifts = array_key_exists('quotaBytes', $fields)
            && ((int) $fields['quotaBytes'] === 0 || (int) $fields['quotaBytes'] > (int) ($u['usedBytes'] ?? 0));
        if ($lifts && ($u['status'] ?? '') === 'disabled' && ($u['disableReason'] ?? '') === 'user_quota') {
            $this->ok($this->api()->post('/api/users/'.$id.'/enable'), $op);
        }
    }

    /**
     * @param  array<string,mixed>  $u
     */
    private function toResult(array $u, bool $withConfigs): AccountResult
    {
        $name = (string) ($u['username'] ?? '');
        if ($name === '' || ! isset($u['id'])) {
            throw new RuntimeException("WG-Mate returned no user for panel #{$this->panel->id}.");
        }

        $quota = (int) ($u['quotaBytes'] ?? 0);
        $used = (int) ($u['usedBytes'] ?? 0);
        $expiry = $this->parseExpiry($u['expiresAt'] ?? null);
        $hold = (int) ($u['holdDays'] ?? 0);
        $notStarted = $hold > 0 && $expiry === null;

        $status = 'active';
        if (($u['status'] ?? '') === 'disabled') {
            $status = ($u['disableReason'] ?? '') === 'user_quota' ? 'limited' : 'disabled';
        } elseif (($u['status'] ?? '') === 'expired' || ($expiry !== null && $expiry->isPast())) {
            $status = 'expired';
        } elseif ($quota > 0 && $used >= $quota) {
            $status = 'limited';
        }

        $configs = $withConfigs ? $this->configsOf((string) $u['id']) : [];
        $token = is_string($u['subToken'] ?? null) ? $u['subToken'] : '';

        return new AccountResult(
            externalId: $name,
            subscriptionUrl: $token !== '' ? rtrim((string) $this->panel->base_url, '/').'/sub/'.$token : null,
            configs: $configs,
            usedTrafficBytes: $used,
            dataLimitGb: $quota > 0 ? round($quota / self::GB, 3) : null,
            expiresAt: $expiry,
            status: $status,
            notStarted: $notStarted,
            holdDays: $notStarted ? $hold : null,
            raw: array_diff_key($u, ['subToken' => 1]),
            ipLimit: is_numeric($u['connLimit'] ?? null) && (int) $u['connLimit'] > 0 ? (int) $u['connLimit'] : null,
        );
    }

    /**
     * The share URIs and ready links. Best effort: a failure here must not hide a user that exists (the sync
     * keeps the configs it already stored when this returns nothing).
     *
     * @return list<string>
     */
    private function configsOf(string $id): array
    {
        $out = [];

        try {
            $links = $this->api()->get('/api/users/'.rawurlencode($id).'/links');
            $data = $links->successful() ? $links->json('data') : null;
            if (is_array($data)) {
                unset($data['subscription']);
                foreach ($data as $link) {
                    if (is_string($link) && $link !== '') {
                        $out[] = $link;
                    }
                }
            }

            $sub = $this->api()->get('/api/users/'.rawurlencode($id).'/subscription');
            $configs = $sub->successful() ? $sub->json('data.configs') : null;
            foreach (is_array($configs) ? $configs : [] as $config) {
                $uri = is_array($config) ? ($config['shareUri'] ?? null) : null;
                if (is_string($uri) && $uri !== '') {
                    $out[] = $uri;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return array_values(array_unique($out));
    }

    private function bytes(?float $gb): int
    {
        return $gb !== null && $gb > 0 ? (int) round($gb * self::GB) : 0;
    }

    private function iso(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function safeUsername(string $label): string
    {
        $name = preg_replace(self::NAME_UNSAFE, '_', $label) ?? $label;

        return str_pad(mb_substr(trim($name, '_.-'), 0, self::MAX_USERNAME), 3, '_');
    }

    /** The panel answers errors as `{"error": "…"}` with HTTP ≥ 400. */
    private function detail(Response $res): string
    {
        $error = $res->json('error');
        if (is_string($error) && $error !== '') {
            return Str::limit($error, self::DETAIL_MAX);
        }

        return Str::limit(self::briefBody($res->body()), self::DETAIL_MAX);
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            // A refused credential holds for the next request too (a bulk read stops at the first), like a failed login.
            throw new PanelRequestFailed(sprintf('WG-Mate %s failed (HTTP %d): %s', $op, $res->status(), $this->detail($res)), $res->status(), $res->status() === 401);
        }

        return $res->json();
    }
}
