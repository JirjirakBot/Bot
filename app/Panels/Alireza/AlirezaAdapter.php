<?php

namespace App\Panels\Alireza;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Concerns\XuiConventions;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Support\SubscriptionLinks;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * x-ui (alireza0/x-ui) — the «پنل علیرضا» fork of vaxilu/x-ui.
 *
 * A sibling of 3x-ui rather than a version of it: same underlying data model (see XuiConventions),
 * an entirely different API surface. Four differences drive every design decision below.
 *
 *  1. NO API TOKEN. The whole API sits behind `checkLogin`, the same cookie session the dashboard
 *     uses, so we log in with the panel's admin username/password and cache the `x-ui` cookie.
 *  2. The routes live under `/xui/API/inbounds`, and they are INBOUND-scoped: a client is added to
 *     one inbound id, and updated/deleted by its per-protocol credential, not by its email.
 *  3. One email may exist ONCE across the entire panel — the fork rejects a duplicate outright
 *     (`checkEmailsExistForClients` scans every inbound). So there is no equivalent of the
 *     `all_inbounds` fan-out that 3x-ui and Marzban support; an account lives on ONE inbound.
 *  4. There is no per-client links endpoint (its dashboard renders the vless://… URIs in the
 *     browser) and no clientIps endpoint. Configs therefore come from the panel's own subscription
 *     output, and getOnlineIpCount() stays the inherited null.
 */
class AlirezaAdapter extends AbstractPanelAdapter
{
    use XuiConventions;

    private const GB = 1073741824; // 1024^3 bytes

    private const API = '/xui/API/inbounds';

    /** Cached panel subscription settings (subEnable/subPort/subPath/subDomain/subURI). */
    private ?array $subSettingsCache = null;

    /** Cached session cookie header for this adapter instance. */
    private ?string $cookie = null;

    // ── authentication ───────────────────────────────────────────────────

    protected function api(): PendingRequest
    {
        return $this->client()->withHeaders([
            'Cookie' => $this->sessionCookie(),
            // Mandatory, not cosmetic. `checkLogin` answers an expired session with a 307 to the
            // login PAGE unless the request looks like AJAX — and Guzzle follows that into a 200
            // of HTML, indistinguishable from a real answer. With this header we get a clean 401
            // that call() can recognise and retry after re-authenticating.
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
    }

    private function sessionKey(): string
    {
        // Shared naming with the other adapters, so Panel can invalidate it when the credentials
        // move without knowing which adapter cached what.
        return $this->panel->authCacheKey('session');
    }

    private function sessionCookie(): string
    {
        return $this->cookie ??= Cache::remember(
            $this->sessionKey(),
            now()->addMinutes(30),
            fn () => $this->login(),
        );
    }

    /**
     * Trade the admin credentials for a session cookie.
     *
     * Cached, because the alternative is a login round-trip in front of every single API call —
     * and each one is also a "successful login" notification to the panel owner's Telegram bot if
     * they have login notifications on.
     */
    private function login(): string
    {
        $res = $this->client()
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->asForm()
            ->post('/login', [
                'username' => (string) $this->panel->username,
                'password' => (string) $this->panel->password,
            ]);

        // The panel answers wrong credentials with HTTP 200 and success:false, so the status
        // alone proves nothing.
        if (! $res->successful() || $res->json('success') !== true) {
            throw new RuntimeException(sprintf(
                'x-ui (alireza) auth failed for panel #%d (HTTP %d): %s',
                $this->panel->id,
                $res->status(),
                $res->json('msg') ?: $res->body(),
            ));
        }

        $cookie = self::cookieHeader($res);
        if ($cookie === '') {
            throw new RuntimeException(
                "x-ui (alireza) login for panel #{$this->panel->id} succeeded but set no session cookie."
            );
        }

        return $cookie;
    }

    /**
     * Turn the login response's Set-Cookie lines into a Cookie request header.
     *
     * Stock builds name the session cookie `x-ui`; we replay every cookie the panel sets rather
     * than matching that name, so a fork that renames it still authenticates. Empty values are
     * dropped — that is how a cookie is DELETED, and replaying one would send a dead session.
     */
    private static function cookieHeader(Response $res): string
    {
        $lines = [];
        foreach ($res->headers() as $name => $values) {
            if (strcasecmp((string) $name, 'Set-Cookie') === 0) {
                $lines = array_merge($lines, (array) $values);
            }
        }

        $pairs = [];
        foreach ($lines as $line) {
            $pair = trim(explode(';', (string) $line)[0]);
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($name !== '' && $value !== '') {
                $pairs[$name] = "{$name}={$value}";
            }
        }

        return implode('; ', $pairs);
    }

    /**
     * One API call, re-authenticating once if the session has expired.
     *
     * `sessionMaxAge` is a panel setting, and a restart or a settings change can invalidate the
     * cookie we cached long before our own 30-minute TTL is up. Without this retry the first call
     * after that happened would fail, and — because the cached cookie stays cached — so would
     * every call for the rest of the TTL.
     */
    private function call(string $method, string $path, array $data = []): Response
    {
        $res = $this->api()->{$method}($path, $data);

        if ($res->status() === 401) {
            $this->cookie = null;
            Cache::forget($this->sessionKey());
            $res = $this->api()->{$method}($path, $data);
        }

        return $res;
    }

    // ── capabilities & health ────────────────────────────────────────────

    /** Yes — encoded as a negative expiryTime, confirmed against this fork's own client form. */
    public function supportsDelayedStart(): bool
    {
        return true;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            // Logging in is part of the probe: a panel we cannot authenticate against is not
            // usable, and login() throws with the panel's own message when it refuses.
            $res = $this->call('get', self::API.'/');

            return new PanelHealth(
                reachable: $res->successful() && $res->json('success') === true,
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : "HTTP {$res->status()}",
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    public function listLocations(): array
    {
        // WireGuard and MASQUE peers are keys and addresses, not a credential this adapter can write: sold
        // as a location, every order on one failed after the customer had paid.
        return $this->mapInbounds(array_values(array_filter(
            $this->inbounds(),
            fn (array $i) => ! in_array(strtolower((string) ($i['protocol'] ?? '')), ['wireguard', 'masque'], true),
        )));
    }

    /** @return array<int,array<string,mixed>> */
    private function inbounds(): array
    {
        // Trailing slash on purpose: the route is registered as `/` inside the inbounds group,
        // and without it gin answers a redirect.
        $obj = $this->ok($this->call('get', self::API.'/'), 'listInbounds');

        return is_array($obj) ? $obj : [];
    }

    // ── provisioning ─────────────────────────────────────────────────────

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: if a client with this label already exists (e.g. a retried job after a
        // partial success), reuse it instead of adding a duplicate — which this panel rejects,
        // permanently failing a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        $locations = $this->listLocations();
        $byRef = [];
        foreach ($locations as $loc) {
            $byRef[(string) $loc->ref] = $loc;
        }

        // One inbound, always: a duplicate email is refused panel-wide, so the `all_inbounds`
        // fan-out the other panels support cannot be expressed here at all.
        $target = $byRef[(string) $spec->locationRef] ?? null;
        // Blank/stale inbound on the plan → the first ENABLED inbound rather than nothing, so an
        // order is never failed over an admin leaving the field empty. A disabled one is a last
        // resort: it provisions, and the admin re-enabling the inbound is all it then needs.
        $target ??= self::firstUsable($locations);
        if (! $target) {
            throw new RuntimeException(
                "x-ui (alireza) createAccount failed: panel #{$this->panel->id} has no inbound to provision into."
            );
        }

        $inboundId = (int) $target->ref;
        $client = array_merge([
            'email' => $spec->label,
            'totalGB' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'expiryTime' => self::expiryTimeFor($spec),
            'limitIp' => max(0, (int) ($spec->ipLimit ?? 0)),
            'enable' => true,
            // A string on this fork, unlike 3x-ui's integer.
            'tgId' => '',
            // Who this is and how they bought it. The fork stores the client settings JSON verbatim,
            // so this survives whether or not its UI has a box to show it in.
            'comment' => (string) ($spec->note ?? ''),
            // The panel does NOT generate one, and without it there is no subscription link to
            // deliver — the sub service resolves a client purely by this id.
            'subId' => Str::random(16),
            'reset' => 0,
        ], self::credentialFor($target));

        // VLESS + Reality/TLS inbounds require the client `flow` (xtls-rprx-vision); without it
        // the delivered config is degraded/broken. A plain VLESS inbound must not get one.
        if ($flow = $this->visionFlow([$inboundId], $byRef)) {
            $client['flow'] = $flow;
        }

        // Same fork family as 3x-ui: a duplicate comes back HTTP 200 with `success: false`, so the
        // conflict lives in the message rather than the status — see isNameConflict().
        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($client, $inboundId) {
                $this->ok($this->call('post', self::API.'/addClient', [
                    'id' => $inboundId,
                    'settings' => json_encode(['clients' => [['email' => $name] + $client]]),
                ]), 'createAccount');

                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryGetAccount($name),
            $spec->claim,
        );
    }

    /** The first enabled inbound, or any inbound at all if none are enabled. */
    private static function firstUsable(array $locations): ?LocationInfo
    {
        foreach ($locations as $loc) {
            if ($loc->enabled) {
                return $loc;
            }
        }

        return $locations[0] ?? null;
    }

    /**
     * The credential field that identifies a client — which one depends on the inbound's protocol.
     *
     * This is not cosmetic: the panel validates exactly one of these on add ("empty client ID")
     * and matches on it for update/delete, so sending the wrong one is a rejected call, not a
     * degraded config. Shadowsocks is the awkward case — its per-client key must match the
     * inbound's cipher width exactly, so it is derived from the inbound's own `method`.
     *
     * @return array<string,string>
     */
    private static function credentialFor(LocationInfo $inbound): array
    {
        return match (strtolower((string) $inbound->protocol)) {
            'trojan' => ['password' => (string) Str::uuid()],
            'shadowsocks' => ['password' => self::shadowsocksKey(self::inboundMethod($inbound))],
            'hysteria' => ['auth' => (string) Str::uuid()],
            default => ['id' => (string) Str::uuid()],   // vless / vmess
        };
    }

    /** The cipher an inbound's `settings.method` declares (empty when it declares none). */
    private static function inboundMethod(LocationInfo $inbound): string
    {
        $settings = $inbound->raw['settings'] ?? null;
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        return strtolower((string) (is_array($settings) ? ($settings['method'] ?? '') : ''));
    }

    /**
     * A Shadowsocks client key of the width the cipher demands.
     *
     * The 2022-blake3 ciphers take a base64 key of an EXACT byte length (16 for aes-128, 32 for
     * the rest) and xray refuses to start on anything else — a wrong-width key does not produce a
     * weak account, it takes the whole inbound down. Pre-2022 AEAD ciphers accept any passphrase.
     */
    private static function shadowsocksKey(string $method): string
    {
        if (! str_contains($method, '2022')) {
            return Str::random(32);
        }

        return base64_encode(random_bytes(str_contains($method, 'aes-128') ? 16 : 32));
    }

    /** How the panel addresses this client in update/delete URLs. */
    private static function clientRef(?string $protocol, array $client): string
    {
        return (string) match (strtolower((string) $protocol)) {
            'trojan' => $client['password'] ?? '',
            'shadowsocks' => $client['email'] ?? '',
            'hysteria' => $client['auth'] ?? '',
            default => $client['id'] ?? '',
        };
    }

    // ── reads ────────────────────────────────────────────────────────────

    public function getAccount(string $externalId): AccountResult
    {
        [, $client, $stat] = $this->locate($externalId);

        return $this->toResult($externalId, $client, $stat);
    }

    /**
     * The inbound, client record and traffic row behind an email.
     *
     * Two requests, deliberately. The traffic row names the OWNING inbound, so we can then ask
     * for that one inbound instead of pulling the full inbound list — which on a busy panel means
     * downloading every other customer's client record to read one of them.
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>, 2: array<string,mixed>}
     */
    private function locate(string $email): array
    {
        // success:true with obj:null is this fork's "no such client" — not an error.
        $stat = $this->ok(
            $this->call('get', self::API.'/getClientTraffics/'.rawurlencode($email)),
            'getClientTraffics',
        );
        if (! is_array($stat) || ($stat['email'] ?? '') === '') {
            throw new RuntimeException(
                "x-ui (alireza) lookup failed: client [{$email}] not found on panel #{$this->panel->id}."
            );
        }

        $inbound = $this->ok($this->call('get', self::API.'/get/'.(int) ($stat['inboundId'] ?? 0)), 'getInbound');
        $inbound = is_array($inbound) ? $inbound : [];
        $client = self::clientIn($inbound, $email);

        if ($client === null) {
            // The traffic row outlived the client record (a hand-edited inbound, or a delete that
            // half-applied). Say so plainly rather than acting on an empty client.
            throw new RuntimeException(
                "x-ui (alireza) lookup failed: [{$email}] has a traffic row but no client record on panel #{$this->panel->id}."
            );
        }

        return [$inbound, $client, $stat];
    }

    /** The client with this email inside an inbound's settings blob, or null. */
    private static function clientIn(array $inbound, string $email): ?array
    {
        $settings = $inbound['settings'] ?? null;
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        foreach ((is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
            if (is_array($client) && ($client['email'] ?? null) === $email) {
                return $client;
            }
        }

        return null;
    }

    /** Return the account if a client with this label already exists, else null (never throws). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            return $this->getAccount($externalId);
        } catch (Throwable) {
            return null; // not found / transient — caller will create
        }
    }

    /**
     * Bulk read for the reconciliation path: ONE request for the whole page.
     *
     * The inbound list already carries everything a sync needs — `clientStats` has each client's
     * up/down/total/expiryTime/enable, and `settings.clients` has the subId behind its
     * subscription link — so asking per account (two requests each) would cost a 500-account page
     * a thousand sequential round-trips.
     *
     * `configs` is deliberately left empty here: they come from a separate fetch of the panel's
     * subscription service, and a reconciliation pass has no reason to re-read links that have not
     * changed — SyncPanelAccountsJob keeps the stored configs when a result carries none.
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

        try {
            $inbounds = $this->inbounds();
        } catch (Throwable $e) {
            report($e);

            return parent::getAccounts($externalIds);
        }

        // The client record (for subId) lives in `settings`, the usage totals in `clientStats`.
        $clients = [];
        foreach ($inbounds as $inbound) {
            $settings = $inbound['settings'] ?? null;
            if (is_string($settings)) {
                $settings = json_decode($settings, true) ?: [];
            }
            foreach ((is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
                $email = is_array($client) ? ($client['email'] ?? null) : null;
                if ($email !== null && isset($wanted[$email])) {
                    $clients[$email] = $client;
                }
            }
        }

        $out = [];
        foreach ($inbounds as $inbound) {
            foreach ((array) ($inbound['clientStats'] ?? []) as $stat) {
                $email = $stat['email'] ?? null;
                if ($email === null || ! isset($wanted[$email]) || isset($out[$email])) {
                    continue;
                }
                $out[$email] = $this->toResult(
                    (string) $email,
                    $clients[$email] ?? [],
                    (array) $stat,
                    withConfigs: false,
                );
            }
        }

        // Anything the list did not describe: ask for it individually rather than guess.
        $missing = array_values(array_diff($externalIds, array_keys($out)));

        return $missing === [] ? $out : $out + parent::getAccounts($missing);
    }

    /**
     * @param  array<string,mixed>  $client  the record from the inbound's settings blob
     * @param  array<string,mixed>  $stat  the ClientTraffic row
     */
    private function toResult(string $email, array $client, array $stat, bool $withConfigs = true): AccountResult
    {
        // The client record is authoritative; the traffic row carries the same caps and is the
        // fallback for a bulk read that could not match a client record to a stats row.
        $limitBytes = (int) ($client['totalGB'] ?? $stat['total'] ?? 0);
        $expiry = $client['expiryTime'] ?? $stat['expiryTime'] ?? null;
        $subUrl = $this->buildSubUrl($client['subId'] ?? null);

        return new AccountResult(
            externalId: $email,
            subscriptionUrl: $subUrl,
            configs: $withConfigs ? $this->configsFromSub($subUrl) : [],
            // Usage is split across two counters and the cap applies to their sum.
            usedTrafficBytes: (int) ($stat['up'] ?? 0) + (int) ($stat['down'] ?? 0),
            dataLimitGb: $limitBytes > 0 ? round($limitBytes / self::GB, 3) : null,
            // Epoch millis, 0 for "never", negative for the start-on-first-use countdown —
            // parseExpiry() rejects the non-dates rather than letting one become a 1970 expiry.
            expiresAt: $this->parseExpiry($expiry, 'ms'),
            status: ($client['enable'] ?? $stat['enable'] ?? true) ? 'active' : 'disabled',
            notStarted: self::isHeldExpiry($expiry),
            holdDays: self::holdDaysFromExpiry($expiry),
            raw: ['client' => $client, 'traffic' => $stat],
        );
    }

    /**
     * Per-config URIs, read from the panel's own subscription output.
     *
     * This fork has no per-client links endpoint — its dashboard assembles the vless://… URIs in
     * the browser — so the subscription service is the only place the PANEL itself renders them.
     * Fetching it is what makes «ارسال کانفیگ» delivery work here rather than silently sending a
     * customer nothing.
     *
     * Best-effort on purpose: the sub service is off by default and listens on its own port, which
     * may not be reachable from this server. An empty list then just means the customer gets the
     * subscription link instead — ConfigDelivery already falls back that way.
     *
     * @return string[]
     */
    private function configsFromSub(?string $subUrl): array
    {
        // subEncrypt is ON by default, which base64-encodes the whole document; SubscriptionLinks
        // reads either shape over this panel's TLS settings and never throws.
        return $subUrl ? SubscriptionLinks::fetch($subUrl, $this->panel)['links'] : [];
    }

    // ── mutations ────────────────────────────────────────────────────────

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        return $this->updateClient($externalId, ['expiryTime' => $newExpiry->getTimestamp() * 1000]);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        // Locate once and hand the result to updateClient, which would otherwise read the very
        // same record again — every volume top-up would pay for two duplicate round-trips.
        $located = $this->locate($externalId);
        $currentBytes = (int) ($located[1]['totalGB'] ?? 0);

        // An unlimited account (totalGB == 0) must stay unlimited — never let a top-up convert it
        // into a capped one.
        if ($currentBytes <= 0) {
            return $this->toResult($externalId, $located[1], $located[2]);
        }

        return $this->updateClient($externalId, ['totalGB' => $currentBytes + $extraGb * self::GB], $located);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow. totalGB = 0 means unlimited.
        return $this->updateClient($externalId, [
            'totalGB' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ]);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        return $this->updateClient($externalId, ['enable' => $enabled]);
    }

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        // Enforced per client via `limitIp` (0 = unlimited), by the fork's own ip-limit job.
        return $this->updateClient($externalId, ['limitIp' => max(0, $ipLimit)]);
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        [$inbound, $client, $stat] = $this->locate($externalId);
        $protocol = $inbound['protocol'] ?? null;

        // Rotate BOTH halves of what a leak exposes: the protocol credential (which kills the
        // installed config) and the subId (which kills the subscription link). For shadowsocks the
        // credential is the password — its `clientRef` is the email, which must not change,
        // because that is this account's external id everywhere in our own database.
        $location = new LocationInfo(ref: (string) ($inbound['id'] ?? ''), name: '', protocol: $protocol, raw: $inbound);

        return $this->updateClient($externalId, array_merge(
            self::credentialFor($location),
            ['subId' => Str::random(16)],
        ), [$inbound, $client, $stat]);
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        // Inbound-scoped route, so the owning inbound has to be resolved first.
        [$inbound] = $this->locate($externalId);

        $this->ok($this->call(
            'post',
            self::API.'/'.(int) ($inbound['id'] ?? 0).'/resetClientTraffic/'.rawurlencode($externalId),
        ), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        [$inbound, $client] = $this->locate($externalId);
        $ref = self::clientRef($inbound['protocol'] ?? null, $client);

        if ($ref === '') {
            throw new RuntimeException(
                "x-ui (alireza) deleteAccount failed: [{$externalId}] has no credential to address it by."
            );
        }

        $res = $this->call('post', self::API.'/'.(int) ($inbound['id'] ?? 0).'/delClient/'.rawurlencode($ref));

        if ($res->successful() && $res->json('success') === true) {
            return;
        }

        // This fork REFUSES to remove the last client of an inbound — `DelInboundClient` bails with
        // "no client remained in Inbound" rather than writing an empty client list, and its own
        // dashboard has the same restriction (the admin's only route is deleting the whole inbound,
        // which we must never do: the inbound is a shared location other plans still sell).
        //
        // Failing here would mean the last customer on an inbound could never be cancelled, so
        // instead the account is revoked in place: disabled, credential and subId rotated so the
        // delivered config and subscription link stop working, and expiry moved into the past. The
        // access is gone, which is what a delete is for; only a disabled leftover row remains in
        // the panel. Its email stays taken, which is harmless — labels are per-order and never reused.
        if (self::refusedAsLastClient($res)) {
            $this->updateClient($externalId, array_merge(
                self::credentialFor(new LocationInfo(
                    ref: (string) ($inbound['id'] ?? ''),
                    name: '',
                    protocol: $inbound['protocol'] ?? null,
                    raw: $inbound,
                )),
                [
                    'enable' => false,
                    'subId' => Str::random(16),
                    'expiryTime' => (time() - 86400) * 1000,
                ],
            ), [$inbound, $client, []]);

            return;
        }

        // Anything else is a real failure and must be reported as one.
        $this->ok($res, 'deleteAccount');
    }

    /**
     * Whether the panel refused a delete specifically because it was the inbound's last client.
     *
     * Matched narrowly on purpose: treating any failed delete as "revoke in place" would report a
     * network error or a permission problem as a completed cancellation.
     */
    private static function refusedAsLastClient(Response $res): bool
    {
        return stripos((string) $res->json('msg'), 'no client remained') !== false;
    }

    /**
     * Apply a change set to a client.
     *
     * The update REPLACES the client record, so the whole existing record is sent back with the
     * change merged on top. That record came straight out of the inbound's own settings blob, so
     * passing it through whole is exactly right — and it is what preserves the credential and the
     * subId, which is what keeps a renewal from silently breaking the config the customer already
     * installed.
     *
     * @param  array{0: array<string,mixed>, 1: array<string,mixed>, 2: array<string,mixed>}|null  $located
     */
    private function updateClient(string $email, array $changes, ?array $located = null): AccountResult
    {
        [$inbound, $client] = $located ?? $this->locate($email);

        // The URL carries the credential the panel matches on, so it must be the OLD one — a
        // rotation (revokeSubscription) puts the new credential in the body only.
        $ref = self::clientRef($inbound['protocol'] ?? null, $client);
        if ($ref === '') {
            throw new RuntimeException(
                "x-ui (alireza) update failed: [{$email}] has no credential to address it by."
            );
        }

        $this->ok($this->call('post', self::API.'/updateClient/'.rawurlencode($ref), [
            'id' => (int) ($inbound['id'] ?? 0),
            'settings' => json_encode(['clients' => [array_merge($client, $changes)]]),
        ]), 'updateClient');

        return $this->getAccount($email);
    }

    public function listOnline(): array
    {
        $obj = $this->call('post', self::API.'/onlines')->json('obj');

        return is_array($obj) ? $obj : [];
    }

    // ── plumbing ─────────────────────────────────────────────────────────

    /** Panel subscription settings (cached per adapter instance). POST, and NOT under /xui/API. */
    protected function subSettings(): array
    {
        if ($this->subSettingsCache !== null) {
            return $this->subSettingsCache;
        }
        try {
            $res = $this->call('post', '/xui/setting/all');
            $obj = $res->successful() ? $res->json('obj') : null;
        } catch (Throwable) {
            $obj = null;
        }

        return $this->subSettingsCache = is_array($obj) ? $obj : [];
    }

    /** Assert a {success,msg,obj} response and return obj. */
    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful() || $res->json('success') !== true) {
            // The status, not just the sentence: getAccounts() has to tell «this client is not on the
            // panel» (404) from «the panel could not answer» (everything else), and only one of those
            // may be counted as a vanished service. See PanelRequestFailed.
            //
            // A `success: false` body on an HTTP 200 is this fork's normal way of saying no, and it
            // carries no status of its own — so it reads as 0, which is «no answer», which is the
            // safe side of the decision.
            throw new PanelRequestFailed(sprintf(
                'x-ui (alireza) %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $res->json('msg') ?: $res->body(),
            ), $res->successful() ? 0 : $res->status());
        }

        return $res->json('obj');
    }
}
