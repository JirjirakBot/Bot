<?php

namespace App\Panels\VpnUi;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\SubscriptionLinks;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * vpn-ui (Sir-MmD/vpn-ui) — nineteen protocols behind an ACCOUNTS layer.
 *
 * ── Not an x-ui, despite the ancestry ──────────────────────────────────────────────────
 *
 * Its `go.mod` still declares `module github.com/mhsanaei/3x-ui/v2` and it began as 3X-UI
 * 2.9.3, which is why the route tree under `/panel/api/inbounds` looks familiar and why
 * `totalGB`, `expiryTime` and `clientStats` are spelled the way they are. That is ancestry,
 * and it is the last thing this adapter takes on trust: it shares NO code with
 * ThreeXuiAdapter or AlirezaAdapter, and every convention below was read out of vpn-ui's own
 * Go source rather than inherited from the family.
 *
 * The reason is that the data model diverged, not just the routes. vpn-ui put an ACCOUNTS
 * layer above `settings.clients`:
 *
 *   • One account (`accounts`) has ONE quota, ONE expiry, ONE subscription — and N
 *     memberships (`account_inbounds`) across inbounds of DIFFERENT protocols. So a single
 *     sold service can be vless + wireguard + l2tp at once. `settings.clients` is now a
 *     PROJECTION of that account onto each member inbound.
 *   • Credentials are stored per FIELD, not per inbound: one uuid serves every vmess
 *     membership, one password every trojan membership, and the projection picks whichever
 *     field the member inbound's protocol keys on.
 *   • There are FIVE identity fields across nineteen protocols (see VpnUiProtocols), where
 *     the x-ui family has two or three.
 *
 * Reading that as «a 3x-ui with more protocols» is precisely the mistake that cost this
 * codebase six wrong behaviours on the last fork it met (a Mirza fork read as Mirza), so the
 * three places it would have gone wrong are called out at their methods: the membership trap
 * in updateClient(), the identity field in clientRefFor(), and the vless `flow` this adapter
 * deliberately does NOT set.
 *
 * ── Wire conventions (section 1 of the panel's api-reference.md) ───────────────────────
 *
 *  1. NO API TOKEN. The whole API is behind a gin session cookie named `vpn-ui`, so we log in
 *     with the admin's username/password and cache the cookie.
 *  2. Bodies are form-urlencoded, and anything nested is a JSON STRING inside a form field.
 *     Repeated keys are arrays (`inboundIds=3&inboundIds=7`).
 *  3. A refusal is HTTP 200 with `success:false`. There is no 403. Branching on the status
 *     code treats every rejection as a success, so ok() asserts on `success`.
 *  4. An unauthenticated `/panel/api/...` request gets **404 with an empty body**, not 401 —
 *     `checkAPIAuth` hides the endpoints. That is why call() retries a 404, and why ok()
 *     must NOT report one as «this account is not there»; see both for the consequences.
 */
class VpnUiAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824; // 1024^3 bytes

    /** The inbound + client API. Everything here is form-urlencoded and envelope-wrapped. */
    private const API = '/panel/api/inbounds';

    /** The account-centric READ model — one row per sold service, with its memberships. */
    private const CLIENTS = '/panel/api/clients';

    /**
     * How long a WRITE may take, as against the 15s the other adapters share.
     *
     * A write here is not one write. After `/addClient` or `/updateClient`, the panel
     * reconciles every protocol in the UNION of the new and previous membership sets — each
     * one regenerating a daemon config, rewriting RADIUS, and reallocating tunnel addresses —
     * so the cost is proportional to how many PROTOCOLS the account spans, not to the size of
     * the request. No other panel in this fleet has that property, because no other one puts
     * one account on inbounds of nineteen different kinds.
     *
     * Measured: a fan-out across all 19 protocols on a panel with every core running exceeds
     * 15 seconds and the request is cut off mid-reconcile. That is the worst shape of failure
     * for a PAID order — the panel may well have completed the write, so the order fails while
     * the account exists. (createUnderFreeName then recovers it on the retry via `claim`, but
     * only after the customer has seen a failure.)
     *
     * Reads are deliberately left at the shared timeout: health() runs on every panel every
     * five minutes, and a slow read there must not stall the monitoring sweep.
     */
    private const WRITE_TIMEOUT = 90;

    /** Cached session cookie header for this adapter instance. */
    private ?string $cookie = null;

    /** Cached panel subscription settings (subEnable/subPort/subPath/subDomain/subURI). */
    private ?array $subSettingsCache = null;

    // ── authentication ───────────────────────────────────────────────────

    protected function api(): PendingRequest
    {
        return $this->client()->withHeaders([
            'Cookie' => $this->sessionCookie(),
            // Mandatory, and for a sharper reason than on the other cookie panels.
            //
            // `/panel/api/*` ignores this header. But the subscription settings this adapter
            // needs live on the sibling `/panel/*` group, whose `checkLogin` answers a
            // non-AJAX caller with a 307 to the login PAGE — and a 307 preserves the method.
            // A GET then lands on the login page and returns **200 with HTML**, which a
            // status-code check reads as success before failing to find any JSON; a POST is
            // re-POSTed to the base path, which has no POST route, and returns a 404 from a
            // URL we never called. With this header both become an honest 401.
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
    }

    private function sessionKey(): string
    {
        // Shared naming with the other session adapters, so Panel can invalidate the cached
        // credential when it moves without knowing which adapter cached what.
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
     * Cached, because the alternative is a login round-trip in front of every API call — and
     * on a panel with login notifications enabled, each one is also a Telegram message to the
     * panel's owner.
     */
    private function login(): string
    {
        $payload = [
            'username' => (string) $this->panel->username,
            'password' => (string) $this->panel->password,
        ];

        // Per-admin 2FA is opt-in on this panel. We cannot satisfy it (the code is a moving
        // target by design), but we CAN report it as itself instead of as «wrong password»:
        // the panel answers a missing code with success:false and obj.twoFactorRequired.
        $res = $this->client()
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->asForm()
            ->post('/login', $payload);

        if (! $res->successful() || $res->json('success') !== true) {
            if ($res->json('obj.twoFactorRequired') === true) {
                throw new RuntimeException(sprintf(
                    'vpn-ui panel #%d has two-factor authentication enabled on this admin. The bot '
                    .'cannot log in with a rotating code — turn 2FA off for the admin the bot uses, '
                    .'or give the bot its own admin without it.',
                    $this->panel->id,
                ));
            }

            throw new RuntimeException(sprintf(
                'vpn-ui auth failed for panel #%d (HTTP %d): %s',
                $this->panel->id,
                $res->status(),
                $res->json('msg') ?: $res->body(),
            ));
        }

        $cookie = self::cookieHeader($res);
        if ($cookie === '') {
            throw new RuntimeException(
                "vpn-ui login for panel #{$this->panel->id} succeeded but set no session cookie."
            );
        }

        return $cookie;
    }

    /**
     * Turn the login response's Set-Cookie lines into a Cookie request header.
     *
     * The session cookie is named `vpn-ui`, but every cookie the panel sets is replayed rather
     * than matching that name, so a rename upstream still authenticates. Empty values are
     * dropped: that is how a cookie is DELETED, and replaying one sends a dead session.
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
     * One API call, re-authenticating ONCE if the session has expired.
     *
     * Both statuses are retried, and the 404 is the interesting one. On `/panel/api/*` an
     * unauthenticated request is answered `404` with an empty body by `checkAPIAuth`, which
     * aborts that way deliberately to hide which endpoints exist. So a 404 here means «not
     * logged in» at least as often as it means «wrong URL» — and `sessionMaxAge` is a panel
     * setting a restart or a settings change can invalidate long before our own 30-minute TTL.
     * Without the retry the first call after that fails, and because the dead cookie stays
     * cached, so does every call for the rest of the TTL.
     *
     * Exactly one retry: a panel that answers 404 twice is not expiring our session, and
     * looping would turn a wrong base path into an infinite handshake.
     */
    private function call(string $method, string $path, array $data = []): Response
    {
        $send = fn (): Response => strtolower($method) === 'get'
            ? $this->api()->get($path, $data)
            : $this->api()
                ->timeout(self::WRITE_TIMEOUT)
                ->withBody(self::formBody($data), 'application/x-www-form-urlencoded')
                ->post($path);

        $res = $send();

        if (in_array($res->status(), [401, 404], true)) {
            $this->cookie = null;
            Cache::forget($this->sessionKey());
            $res = $send();
        }

        return $res;
    }

    /**
     * Encode a form body, with a list becoming REPEATED KEYS rather than indexed ones.
     *
     * The body is built by hand because Laravel's `asForm()` cannot express this. It hands the
     * array to Guzzle's `form_params`, which runs it through `http_build_query` and produces
     * `inboundIds[0]=3&inboundIds[1]=7`. Gin reads the membership set with `c.PostFormArray("inboundIds")`,
     * which matches the literal key `inboundIds` and nothing else — so the indexed form arrives
     * as two unrelated keys it has never heard of, and `postedMembershipIds` sees an EMPTY list.
     *
     * The failure is silent and total for a multi-protocol sale: an empty list means «just the
     * target inbound», so a fan-out across vless + wireguard + l2tp creates an account on the
     * vless inbound alone, reports success, and the customer's other two protocols simply do not
     * exist. It was caught here only because a live account came back with one `locationRef`
     * where three were asked for.
     *
     * `arrayFormat: 'repeat'` is the shape the panel's own frontend posts through Qs, which is
     * why the server was written to expect it.
     *
     * @param  array<string, scalar|list<scalar>>  $data
     */
    private static function formBody(array $data): string
    {
        $parts = [];

        foreach ($data as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $parts[] = rawurlencode((string) $key).'='.rawurlencode(
                    is_bool($item) ? ($item ? 'true' : 'false') : (string) $item,
                );
            }
        }

        return implode('&', $parts);
    }

    // ── capabilities & health ────────────────────────────────────────────

    /**
     * Yes — as a NEGATIVE `expiryTime` whose magnitude is the duration in milliseconds.
     *
     * Verified in this panel's own source rather than assumed from the family: the bulk-ops
     * `skipFirstUse` filter tests `expiry < 0` (web/service/inbound.go:3141) and the quota
     * enforcer skips a client whose `ExpiryTime < 0` (:3565). There is no `on_hold` status and
     * no hold TIMEOUT, so an account that is never used waits indefinitely.
     */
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
            $res = $this->call('get', self::API.'/list');

            return new PanelHealth(
                reachable: $res->successful() && $res->json('success') === true,
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : "HTTP {$res->status()}",
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    // ── locations ────────────────────────────────────────────────────────

    /**
     * Every inbound the credential can see, as a sellable location.
     *
     * One LocationInfo per inbound, whatever its protocol — that is what makes all nineteen
     * sellable without the shop knowing any of them by name: a seller ticks «l2tp-main» the
     * same way they tick a vless inbound, and this adapter carries the protocol difference.
     */
    public function listLocations(): array
    {
        $inbounds = $this->inbounds();

        return array_values(array_map(
            fn (array $i) => $this->toLocation($i),
            array_filter($inbounds, 'is_array'),
        ));
    }

    /** @return array<int,array<string,mixed>> */
    private function inbounds(): array
    {
        $obj = $this->ok($this->call('get', self::API.'/list'), 'listInbounds');

        // `success: true` is no promise of shape. A reverse proxy answering with its own JSON,
        // or a fork that reshapes the payload, both produce a truthy `success` and something
        // that is not a list — and walking straight into `foreach` on it raises a TypeError
        // instead of an exception the caller can handle and degrade from.
        if (! is_array($obj)) {
            throw new PanelRequestFailed(sprintf(
                'vpn-ui listInbounds: panel #%d returned a non-list inbound payload (%s).',
                $this->panel->id,
                get_debug_type($obj),
            ));
        }

        return $obj;
    }

    /**
     * One inbound → one location.
     *
     * `security`/`network` are read from `streamSettings`, which is `{}` for every VPN and
     * relay protocol and only meaningful for the Xray-native eight. `flow` is left NULL on
     * purpose — see createAccount() for why this adapter never picks one.
     */
    private function toLocation(array $i): LocationInfo
    {
        $stream = $i['streamSettings'] ?? null;
        if (is_string($stream)) {
            $stream = json_decode($stream, true) ?: [];
        }
        $stream = is_array($stream) ? $stream : [];

        $protocol = isset($i['protocol']) ? VpnUiProtocols::normalise((string) $i['protocol']) : null;

        return new LocationInfo(
            ref: (string) ($i['id'] ?? ''),
            name: (string) ($i['remark'] ?? '') !== ''
                ? (string) $i['remark']
                : 'inbound-'.($i['id'] ?? '?'),
            protocol: $protocol,
            enabled: (bool) ($i['enable'] ?? true),
            security: isset($stream['security']) ? strtolower((string) $stream['security']) : null,
            network: isset($stream['network']) ? strtolower((string) $stream['network']) : null,
            flow: null,
            raw: $i,
        );
    }

    // ── provisioning ─────────────────────────────────────────────────────

    /**
     * Create one account, served on every location the order asks for.
     *
     * ── One account, many protocols ────────────────────────────────────────────────────
     *
     * This is the method the accounts layer changes most. On the x-ui panels a fan-out either
     * means N duplicate clients (3x-ui) or is impossible outright (alireza refuses a duplicate
     * email panel-wide). Here it is ONE account with N memberships, posted as repeated
     * `inboundIds` form keys — so a plan ticking a vless inbound, a wireguard inbound and an
     * l2tp inbound sells ONE service, on one quota and one expiry, that the customer can
     * connect to three different ways.
     *
     * ── The entry carries EVERY credential, not just the target's ─────────────────────
     *
     * The write is addressed at one target inbound, and the panel then projects the account
     * onto all of its memberships, picking whichever credential field each member protocol
     * keys on. Fields the addressed protocol does not itself own are «carried» on the entry
     * and lifted onto the account (`liftCarriedCredentials`): `vpnUsername`, `auth`, `uuid`.
     * Posting only what the target needs would leave the other memberships without a
     * credential — an account listed on an inbound that can authenticate nobody.
     *
     * `secret` (mtproto) and `naiveUsername` are deliberately NOT sent: the panel mints a
     * valid 32-hex secret when the key is absent, and an empty naive username falls back to
     * the email. Sending our own guesses would be worse than both.
     */
    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job after a partial success must reuse its own work rather
        // than POST a duplicate — the panel refuses a duplicate email panel-wide, which would
        // permanently fail an order the customer has already paid for.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        $locations = $this->listLocations();
        $byRef = [];
        foreach ($locations as $loc) {
            $byRef[$loc->ref] = $loc;
        }

        $targets = $this->resolveTargets($spec, $locations, $byRef);

        // The membership set the panel will accept, and the target the write is addressed to.
        // The target is always part of the set whether or not it is repeated in inboundIds.
        $anchor = $targets[0];
        $inboundIds = array_map(fn (LocationInfo $l) => (int) $l->ref, $targets);

        $uuid = (string) Str::uuid();
        $login = VpnUiProtocols::loginName($spec->label);
        $password = VpnUiProtocols::password($this->shadowsocksMethods($targets));

        $entry = self::deviceCapFields($spec->ipLimit) + [
            'email' => $spec->label,
            'enable' => true,
            'totalGB' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'expiryTime' => self::expiryTimeFor($spec),
            'tgId' => 0,
            'reset' => 0,
            // Without a subId there is no subscription link to deliver — the sub service
            // resolves a client purely by this id. Alphanumeric, which keeps it clear of the
            // panel's subId rules (no `/ \ ? # %`, and never the literal `.` or `..`).
            'subId' => Str::random(16),
            // The panel's «Comment» box: whose service this row is and how it was bought, for
            // an admin reading the panel rather than the bot.
            'comment' => (string) ($spec->note ?? ''),
            // Carried credentials, lifted onto the account for the memberships whose protocol
            // owns each one.
            'password' => $password,
            'uuid' => $uuid,
            'auth' => $uuid,
            'vpnUsername' => $login,
            // vmess reads its own cipher from here; «auto» is the panel's own default.
            'security' => 'auto',
        ];

        // `id` is overloaded and must match the ADDRESSED inbound's protocol: a uuid for
        // vmess/vless/tuic, the login name for the seven login protocols, and a copy of the
        // email for wg-c/awg/gre/mtproto. Null means this protocol has no `id` in its entry
        // at all (trojan, anytls, naive, shadowsocks, hysteria) and sending one would be
        // inventing a field the panel does not read.
        if ($id = VpnUiProtocols::idFor($anchor->protocol, $spec->label, $uuid, $login)) {
            $entry['id'] = $id;
        }

        // NOTE: no `flow`. On the x-ui panels this adapter's siblings compute the Vision flow
        // themselves and must get it exactly right — a plain VLESS inbound that receives one
        // hands out a broken config. vpn-ui resolves it server-side from the inbound's own
        // default (`resolveVlessFlow`), and treats a posted flow EQUAL to that default as «no
        // override» while a different one becomes a per-membership override that outlives the
        // inbound's setting. Omitting it is therefore both simpler and strictly more correct:
        // the account inherits whatever the seller configured on the inbound, and keeps
        // inheriting it when they change it.

        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($entry, $anchor, $inboundIds) {
                $entry['email'] = $name;
                // The login name follows the email, or a second attempt would collide on the
                // «Duplicate VPN username» check instead of escaping the first collision.
                if (isset($entry['vpnUsername'])) {
                    $entry['vpnUsername'] = VpnUiProtocols::loginName($name);
                }
                if (isset($entry['id'])) {
                    $entry['id'] = VpnUiProtocols::idFor(
                        $anchor->protocol,
                        $name,
                        (string) $entry['uuid'],
                        (string) $entry['vpnUsername'],
                    ) ?? $entry['id'];
                }

                $this->ok($this->call('post', self::API.'/addClient', [
                    'id' => (int) $anchor->ref,
                    'settings' => json_encode(['clients' => [$entry]]),
                    // Repeated form keys. Laravel's asForm() encodes a list this way, which is
                    // the `arrayFormat: 'repeat'` shape the panel's own frontend posts.
                    'inboundIds' => $inboundIds,
                ]), 'createAccount');

                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryGetAccount($name),
            $spec->claim,
        );
    }

    /**
     * Which inbounds this account should be served on, in the order the panel will accept.
     *
     * @param  LocationInfo[]  $locations
     * @param  array<string,LocationInfo>  $byRef
     * @return list<LocationInfo>
     */
    private function resolveTargets(AccountSpec $spec, array $locations, array $byRef): array
    {
        $pinned = $byRef[(string) $spec->locationRef] ?? null;

        // «📡 اتصال کاربر به همه لوکیشن‌ها» — every location the SELLER sells on, not every
        // inbound the panel happens to expose. sellableRefs() intersects with the plan's own
        // ticks and reports the mismatch when the two have drifted apart.
        if ($spec->meta['all_inbounds'] ?? false) {
            $refs = $this->sellableRefs($spec, array_map(fn (LocationInfo $l) => $l->ref, $locations));
            $set = array_values(array_filter(array_map(fn ($r) => $byRef[(string) $r] ?? null, $refs)));

            // The pinned location leads, so the write is addressed at the inbound the plan
            // actually names and its protocol is the one `id` is shaped for.
            if ($pinned) {
                $set = array_merge([$pinned], array_values(array_filter(
                    $set,
                    fn (LocationInfo $l) => $l->ref !== $pinned->ref,
                )));
            }

            if ($set !== []) {
                return $this->dropRefusedDuplicates($set);
            }
        }

        if ($pinned) {
            return [$pinned];
        }

        // Blank or stale inbound on the plan. A paid order must not die because an admin left
        // the field empty, so fall back to the first ENABLED inbound; a disabled one is a last
        // resort, where re-enabling the inbound is all the account then needs.
        //
        // Deliberately ONE inbound rather than «all of them». A spec that must stay pinned
        // (a free trial, an emergency config) fails instead of quietly handing out the whole
        // catalogue — a seller who kept one inbound back as VIP watched exactly that happen.
        if ($spec->meta['pin_location'] ?? false) {
            throw new RuntimeException(sprintf(
                'vpn-ui createAccount: [%s] must be pinned to one inbound, but no inbound id was '
                .'resolved on panel #%d.',
                $spec->label,
                $this->panel->id,
            ));
        }

        foreach ($locations as $loc) {
            if ($loc->enabled) {
                return [$loc];
            }
        }

        if ($locations !== []) {
            return [$locations[0]];
        }

        throw new RuntimeException(
            "vpn-ui createAccount failed: panel #{$this->panel->id} has no inbound to provision into."
        );
    }

    /**
     * Drop the second membership of any protocol the panel refuses to hold twice.
     *
     * `ValidateMembershipSet` rejects a set naming two l2tp, two pptp or two ikev2 inbounds,
     * and it rejects the WHOLE request — so on a panel with two l2tp inbounds, «all
     * locations» would create nothing at all rather than creating something imperfect. The
     * first of each (in the panel's own order, with the plan's pinned inbound leading) is
     * kept, which is also what the panel would have resolved to anyway: those three protocols
     * authenticate through one shared daemon that reports a bare NAS-Identifier, so RADIUS
     * matches first-wins on the lowest id and the account was only ever going to be served by
     * one of them.
     *
     * @param  list<LocationInfo>  $set
     * @return list<LocationInfo>
     */
    private function dropRefusedDuplicates(array $set): array
    {
        $seen = [];
        $out = [];
        $dropped = [];

        foreach ($set as $loc) {
            $protocol = VpnUiProtocols::normalise($loc->protocol);

            if (! VpnUiProtocols::allowsMultipleInbounds($protocol)) {
                if (isset($seen[$protocol])) {
                    $dropped[] = "{$loc->name} ({$protocol})";

                    continue;
                }
                $seen[$protocol] = true;
            }

            $out[] = $loc;
        }

        // Said out loud, because it narrows what the customer gets. It is the correct
        // narrowing and it is still a difference between what the plan ticks and what the
        // account will hold, and this is the only place that knows both halves.
        if ($dropped !== []) {
            report(new RuntimeException(sprintf(
                'panel #%d: vpn-ui refuses one account on two inbounds of the same shared-daemon '
                .'protocol, so [%s] were left out of this account\'s locations. Give the plan a '
                .'single l2tp/pptp/ikev2 inbound to make the outcome explicit.',
                $this->panel->id,
                implode(', ', array_slice($dropped, 0, 10)),
            )));
        }

        return $out;
    }

    /**
     * The cipher of every shadowsocks inbound in a target set.
     *
     * Needed BEFORE the account exists, which is the one thing the panel cannot answer for us:
     * a 2022-blake3 cipher takes a base64 key of an exact width, and one account spanning a
     * 2022 shadowsocks inbound and a trojan inbound needs a single password that satisfies
     * both. See VpnUiProtocols::password().
     *
     * @param  list<LocationInfo>  $targets
     * @return list<string>
     */
    private function shadowsocksMethods(array $targets): array
    {
        $out = [];

        foreach ($targets as $loc) {
            if (VpnUiProtocols::normalise($loc->protocol) !== 'shadowsocks') {
                continue;
            }
            $settings = $loc->raw['settings'] ?? null;
            if (is_string($settings)) {
                $settings = json_decode($settings, true) ?: [];
            }
            if (is_array($settings) && ($settings['method'] ?? '') !== '') {
                $out[] = (string) $settings['method'];
            }
        }

        return $out;
    }

    /**
     * vpn-ui's encoding of «شروع پس از اولین استفاده»: a NEGATIVE expiryTime in milliseconds.
     *
     * The magnitude is the duration; the panel converts it to a real deadline on the account's
     * first connection. Because the state lives in the same column as the expiry, a held
     * account has no expiry date at all until it starts — which is why AccountResult reports
     * `notStarted` rather than a date.
     */
    private static function expiryTimeFor(AccountSpec $spec): int
    {
        if ($spec->isHeld()) {
            return -1 * $spec->holdDays * 86400 * 1000;
        }

        return $spec->expiresAt ? $spec->expiresAt->getTimestamp() * 1000 : 0;
    }

    private static function isHeldExpiry(mixed $expiryTime): bool
    {
        return is_numeric($expiryTime) && (int) $expiryTime < 0;
    }

    private static function holdDaysFromExpiry(mixed $expiryTime): ?int
    {
        if (! self::isHeldExpiry($expiryTime)) {
            return null;
        }

        return max(1, (int) round(abs((int) $expiryTime) / 86400000));
    }

    // ── reads ────────────────────────────────────────────────────────────

    /**
     * One account, read from the ACCOUNT-centric endpoint rather than by scanning inbounds.
     *
     * `GET /panel/api/clients/list` is vpn-ui's own Clients page backing route, and it answers
     * the question this adapter actually has — «what is this sold service?» — in one request:
     * the quota, the expiry, the subscription id, the usage counters, AND the memberships, each
     * carrying `clientId`, the value THAT protocol addresses the account by.
     *
     * That last field is why this path is preferred over the x-ui-shaped alternative of pulling
     * the inbound list and hunting through `settings.clients`. With nineteen protocols and five
     * identity fields, deriving the client id ourselves means re-implementing the panel's
     * `clientIdentityKey` switch and staying in step with it forever. The panel already computed
     * it; VpnUiProtocols exists only for the case where no account exists yet.
     */
    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($externalId, $this->accountRow($externalId));
    }

    /**
     * The account row for an email, or a definitive «not there».
     *
     * The 404 this throws is OUR contract's, not the panel's. vpn-ui never answers a missing
     * account with a 404 — it answers HTTP 200 with a row that simply is not in the result — so
     * the absence is translated here into the one status `PanelRequestFailed::isNotFound()`
     * recognises. That translation is the whole reason ok() must not do the reverse; see there.
     *
     * @return array<string,mixed>
     */
    private function accountRow(string $email): array
    {
        // `search` is a case-insensitive SUBSTRING match over email, comment, subId and the
        // remark of any inbound the account is on — so it narrows the page but does not
        // identify the row. The exact match below is what identifies it, keyed the way the
        // panel keys accounts (`accountKey`: trimmed, lowercased).
        $obj = $this->ok(
            $this->call('get', self::CLIENTS.'/list', ['search' => $email, 'size' => 500]),
            'getAccount',
        );

        $rows = is_array($obj) ? ($obj['rows'] ?? null) : null;

        if (! is_array($rows)) {
            throw new PanelRequestFailed(sprintf(
                'vpn-ui getAccount: panel #%d returned no account rows for [%s] (%s).',
                $this->panel->id,
                $email,
                get_debug_type($obj),
            ));
        }

        $needle = mb_strtolower(trim($email));

        foreach ($rows as $row) {
            if (is_array($row) && mb_strtolower(trim((string) ($row['email'] ?? ''))) === $needle) {
                return $row;
            }
        }

        throw new PanelRequestFailed(
            "vpn-ui getAccount: [{$email}] is not on panel #{$this->panel->id}.",
            404,
        );
    }

    /** Return the account if one already exists under this label, else null (never throws). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            return $this->getAccount($externalId);
        } catch (Throwable) {
            return null; // absent, or transient — the caller will create
        }
    }

    /**
     * Bulk read for the reconciliation path.
     *
     * Paged through the same account-centric endpoint, because it is the only one that reports
     * MEMBERSHIPS — and on this panel the membership set is part of what a service IS, not a
     * detail. A page of accounts read without it would have to record every multi-protocol
     * service as living on one arbitrary inbound.
     *
     * `size` is capped at 500 by the panel (a larger value silently becomes 50), and `total`
     * says when to stop. The page count is bounded by the accounts on the panel rather than by
     * the ids asked for, which is the right trade here: one request per 500 accounts beats two
     * per account, and the inbound-list alternative would download every customer's credentials
     * to read a handful of usage figures.
     *
     * `configs` is deliberately empty: the per-config URIs come from a separate fetch of the
     * panel's subscription output, and a reconciliation pass has no reason to re-read links
     * that have not changed — SyncPanelAccountsJob keeps the stored configs when a result
     * carries none.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $this->resetUnreadable();

        $wanted = [];
        foreach ($externalIds as $id) {
            $wanted[mb_strtolower(trim((string) $id))] = (string) $id;
        }

        $out = [];

        try {
            $page = 1;
            $seen = 0;

            do {
                $obj = $this->ok(
                    $this->call('get', self::CLIENTS.'/list', ['page' => $page, 'size' => 500]),
                    'getAccounts',
                );

                $rows = is_array($obj) ? ($obj['rows'] ?? null) : null;
                if (! is_array($rows)) {
                    // A truthy `success` with a shape we cannot walk. Degrade to the
                    // per-account path rather than raising a TypeError inside the loop and
                    // taking the whole page of 500 customers with it.
                    report(new RuntimeException(sprintf(
                        'vpn-ui getAccounts: panel #%d returned a non-list rows payload (%s); '
                        .'falling back to per-account reads.',
                        $this->panel->id,
                        get_debug_type($obj),
                    )));

                    return parent::getAccounts($externalIds);
                }

                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $key = mb_strtolower(trim((string) ($row['email'] ?? '')));
                    if ($key !== '' && isset($wanted[$key]) && ! isset($out[$wanted[$key]])) {
                        $out[$wanted[$key]] = $this->toResult($wanted[$key], $row, withConfigs: false);
                    }
                }

                $total = (int) (is_array($obj) ? ($obj['total'] ?? 0) : 0);
                $seen += count($rows);
                $page++;

                // Stop on an empty page as well as on the count, so a `total` that disagrees
                // with the rows cannot spin this loop forever.
            } while ($rows !== [] && $seen < $total && count($out) < count($wanted));
        } catch (Throwable $e) {
            report($e);

            return parent::getAccounts($externalIds);
        }

        // Anything the listing did not describe: ask for it individually rather than guess.
        // A read that FAILS there is recorded as unreadable, which is not the same statement
        // as «absent» — see PanelAdapter::unreadable().
        $missing = array_values(array_diff($externalIds, array_keys($out)));

        return $missing === [] ? $out : $out + parent::getAccounts($missing);
    }

    /**
     * One account row → the bot's normalized view.
     *
     * @param  array<string,mixed>  $row  an AccountRow from /panel/api/clients/list
     */
    private function toResult(string $email, array $row, bool $withConfigs = true): AccountResult
    {
        $expiry = $row['expiryTime'] ?? null;
        // Bytes, despite the name. The panel's own docs flag this as a trap, and it is the one
        // that costs money: a reseller's allowance is in bytes too, and a unit mismatch on that
        // pair is free traffic.
        $limitBytes = (int) ($row['totalGB'] ?? 0);
        $subUrl = $this->buildSubUrl($row['subId'] ?? null);

        return new AccountResult(
            externalId: $email,
            subscriptionUrl: $subUrl,
            configs: $withConfigs ? $this->configsFromSub($subUrl) : [],
            // Split across two counters, with the cap applied to their sum. `allTime` is the
            // monotonic figure that survives a traffic reset, but the quota is enforced on
            // up+down, so that is what the bot's usage bar must show.
            usedTrafficBytes: (int) ($row['up'] ?? 0) + (int) ($row['down'] ?? 0),
            dataLimitGb: $limitBytes > 0 ? round($limitBytes / self::GB, 3) : null,
            expiresAt: $this->parseExpiry($expiry, 'ms'),
            status: ($row['enable'] ?? true) ? 'active' : 'disabled',
            notStarted: self::isHeldExpiry($expiry),
            holdDays: self::holdDaysFromExpiry($expiry),
            // WHERE the panel says this service actually is. On a panel where one account can
            // legitimately span vless + wireguard + l2tp, this is not a nicety: without it the
            // shop could not answer «سرویس روی چه لوکیشن‌هایی ساخته شد؟» for its own sale.
            locationRefs: AccountResult::refsFrom(array_map(
                fn ($m) => is_array($m) ? ($m['inboundId'] ?? null) : null,
                is_array($row['memberships'] ?? null) ? $row['memberships'] : [],
            )),
            raw: $row,
        );
    }

    /**
     * The per-config URIs, read from the panel's OWN subscription output.
     *
     * This is what makes «ارسال کانفیگ» work for all nineteen protocols rather than for the
     * eight Xray-native ones, and the panel does the hard part. Its subscription service emits,
     * per protocol (sub/subService.go getLink):
     *
     *   • the 8 Xray-native protocols → their real URI (vless://, vmess://, ss://, …)
     *   • wg-c / awg                  → an importable `wireguard://` link per device × endpoint
     *   • mtproto                     → `tg://proxy?…` plus a connection card
     *   • ssh                         → its `ssh://` share link plus a card
     *   • openvpn, l2tp, pptp, openconnect, sstp, ikev2 → a CONNECTION CARD, which is a
     *     `trojan://<secret>@host:port#<name> <PROTO> user=<u> pass=<p>` line: URI-shaped so a
     *     client accepts the account and shows its quota, with the credentials in the fragment
     *     where a human can read them. That shape is also exactly what ConfigDelivery's picker
     *     names its buttons from, so these arrive labelled rather than as anonymous QR codes.
     *   • gre                         → NOTHING, deliberately. Its peer is a router, there is no
     *     app to paste a URI into, and the inbound has no real port for one to name. A GRE
     *     account is delivered by the panel's own per-peer config download; the subscription
     *     link still carries it and its usage.
     *
     * Best-effort on purpose: the sub service is off by default and listens on its own port,
     * which may not be reachable from this server. An empty list then means the customer gets
     * the subscription link instead, which ConfigDelivery already falls back to.
     *
     * @return string[]
     */
    private function configsFromSub(?string $subUrl): array
    {
        // subEncrypt is on by default, which base64-encodes the whole document; SubscriptionLinks
        // reads either shape over this panel's TLS settings and never throws.
        return $subUrl
            ? SubscriptionLinks::withoutConnectionCards(SubscriptionLinks::fetch($subUrl, $this->panel)['links'])
            : [];
    }

    /**
     * How many per-device profiles to hand out for one WireGuard-family membership.
     *
     * The panel renders one file per device SLOT times one per external-proxy endpoint, and a
     * slot count of ten is ordinary (an inbound with `userLimit: 0` resolves to 16 on most pool
     * protocols and 64 on wg-c/awg). Delivering all of them means thirty-odd Telegram documents
     * for one purchase, which buries the config the customer actually wanted.
     *
     * Three is enough for a phone, a laptop and a spare, and the rest stay available in the
     * panel. It is a delivery decision, not a limit on what was sold: the account still holds
     * every slot it paid for.
     */
    private const MAX_DEVICE_FILES = 3;

    /** Seconds configFiles() may spend talking to the panel before it returns what it has. */
    private const FILES_BUDGET = 20;

    /**
     * The downloadable profiles for an account — the protocols that have no share URI at all.
     *
     * Five of vpn-ui's protocols cannot be delivered as a link, and pretending otherwise is worse
     * than delivering nothing: an OpenVPN profile carries an embedded CA, certificate and
     * tls-crypt key; WireGuard and AmneziaWG are `[Interface]`/`[Peer]` blocks with a per-device
     * private key; GRE is a recipe for a router. The panel serves each from its own endpoint, and
     * this is where they are collected.
     *
     * The credential VPNs (l2tp, pptp, openconnect, sstp, ikev2) get a different treatment again:
     * they have no file to download either, only a server address and a username/password — so
     * they are rendered into ONE readable card rather than five, and that card is the thing the
     * customer actually needs to type into their operating system's own VPN dialog.
     *
     * Best-effort per protocol: one endpoint failing must not cost the customer the profiles that
     * did come back, so each is wrapped and skipped on error.
     *
     * @return list<ConfigFile>
     */
    public function configFiles(string $externalId): array
    {
        try {
            $row = $this->accountRow($externalId);
        } catch (Throwable) {
            return [];
        }

        $files = [];
        $credentials = [];
        $deadline = microtime(true) + self::FILES_BUDGET;

        foreach ((is_array($row['memberships'] ?? null) ? $row['memberships'] : []) as $m) {
            if (! is_array($m)) {
                continue;
            }
            // A budget, not a per-request timeout, because the cost is the NUMBER of requests:
            // an account on all nineteen protocols asks the panel seven times, and at the shared
            // 15-second timeout that is a minute and three quarters. ConfigDelivery::send() runs
            // inline on the «دریافت کانفیگ» tap, which is a Telegram webhook — the same place
            // SyncPanelNodesJob was moved OUT of, and for the same three reasons: Telegram
            // expires an unanswered callback, re-delivers a webhook it thinks timed out (so the
            // whole delivery runs twice), and a FrankenPHP worker is held the entire time.
            //
            // Past the budget the remaining protocols are skipped rather than the delivery
            // failing: the customer gets the profiles that did arrive plus every URI config, and
            // can tap again for the rest. See the class note on moving this off the webhook.
            if (microtime(true) > $deadline) {
                report(new RuntimeException(sprintf(
                    'vpn-ui configFiles: panel #%d ran past its %ds budget for [%s]; %d file(s) '
                    .'collected, remaining protocols skipped.',
                    $this->panel->id, self::FILES_BUDGET, $externalId, count($files),
                )));
                break;
            }
            $id = (int) ($m['inboundId'] ?? 0);
            $protocol = VpnUiProtocols::normalise($m['protocol'] ?? null);
            $remark = (string) ($m['remark'] ?? $protocol);

            if ($id <= 0) {
                continue;
            }

            try {
                match ($protocol) {
                    // OpenVPN is in BOTH lists on purpose. Its `.ovpn` is a SHARED profile —
                    // `auth-user-pass` with `setenv CLIENT_CERT 0`, carrying the CA, the server
                    // cert and the tls-crypt key but no identity — so the file alone cannot
                    // connect anybody. The customer types their own username and password into
                    // it, and those come from the credentials card. Delivering only the file, as
                    // the first version of this did, hands them something that prompts for a
                    // login they were never told.
                    'openvpn' => (function () use (&$files, &$credentials, $id, $externalId, $remark, $protocol, $m) {
                        $this->collectOvpn($files, $id, $externalId, $remark);
                        $credentials[] = [$protocol, $remark, $m];
                    })(),
                    'wg-c', 'awg' => $this->collectWireguard($files, $id, $externalId, $protocol, $remark),
                    'gre' => $this->collectGre($files, $id, $externalId, $remark),
                    'ssh' => $this->collectSsh($files, $id, $externalId, $remark),
                    'l2tp', 'pptp', 'openconnect', 'sstp', 'ikev2' => $credentials[] = [$protocol, $remark, $m],
                    default => null,   // the Xray-native protocols deliver as URIs
                };
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($credentials !== []) {
            $files[] = $this->credentialCard($externalId, $credentials);
        }

        return $files;
    }

    /** The real `.ovpn`, which the route returns as a raw file rather than in the envelope. */
    private function collectOvpn(array &$files, int $inboundId, string $email, string $remark): void
    {
        foreach (['udp', 'tcp'] as $transport) {
            $res = $this->call('get', self::API.'/'.$inboundId.'/ovpn/'.$transport, ['email' => $email]);
            $body = trim($res->body());

            // The route serves both transports whether or not the inbound enables both, so an
            // empty or envelope-shaped answer means «not this one» rather than a failure.
            if (! $res->successful() || $body === '' || str_starts_with($body, '{')) {
                continue;
            }

            $files[] = new ConfigFile(
                filename: self::safeName($email).'-openvpn-'.$transport.'.ovpn',
                contents: $body,
                label: 'OpenVPN ('.strtoupper($transport).') — '.$remark,
                protocol: 'openvpn',
                mime: 'application/x-openvpn-profile',
            );
        }
    }

    /** One `[Interface]`/`[Peer]` profile per device slot, capped for delivery sanity. */
    private function collectWireguard(array &$files, int $inboundId, string $email, string $protocol, string $remark): void
    {
        $route = $protocol === 'awg' ? 'awg-configs' : 'wgc-configs';
        $entries = $this->ok($this->call('get', self::API.'/'.$inboundId.'/'.$route, ['email' => $email]), 'wgConfigs');

        if (! is_array($entries)) {
            return;
        }

        $name = $protocol === 'awg' ? 'amneziawg' : 'wireguard';
        $label = $protocol === 'awg' ? 'AmneziaWG' : 'WireGuard';
        $n = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry) || trim((string) ($entry['config'] ?? '')) === '') {
                continue;
            }
            if (++$n > self::MAX_DEVICE_FILES) {
                break;
            }

            $device = (int) ($entry['deviceIndex'] ?? ($n - 1)) + 1;

            $files[] = new ConfigFile(
                filename: self::safeName($email).'-'.$name.'-device'.$device.'.conf',
                contents: (string) $entry['config'],
                label: $label.' — دستگاه '.$device.' ('.$remark.')',
                protocol: $protocol,
            );
        }
    }

    /** GRE is a router recipe, not a client profile — the panel renders both platforms. */
    private function collectGre(array &$files, int $inboundId, string $email, string $remark): void
    {
        $entries = $this->ok($this->call('get', self::API.'/'.$inboundId.'/gre-configs', ['email' => $email]), 'greConfigs');

        if (! is_array($entries)) {
            return;
        }

        $n = 0;
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $body = trim((string) ($entry['config'] ?? ''));
            if ($body === '' || ++$n > self::MAX_DEVICE_FILES) {
                continue;
            }

            $peer = (int) ($entry['peerIndex'] ?? ($n - 1)) + 1;

            $files[] = new ConfigFile(
                filename: self::safeName($email).'-gre-peer'.$peer.'.txt',
                contents: $body,
                label: 'GRE — پیکربندی روتر، peer '.$peer.' ('.$remark.')',
                protocol: 'gre',
            );
        }
    }

    /** SSH has a share link AND host/port/credentials worth writing down. */
    private function collectSsh(array &$files, int $inboundId, string $email, string $remark): void
    {
        $entries = $this->ok($this->call('get', self::API.'/'.$inboundId.'/ssh-configs', ['email' => $email]), 'sshConfigs');

        if (! is_array($entries) || $entries === []) {
            return;
        }

        $lines = ['# SSH — '.$remark, ''];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach (['host' => 'Host', 'port' => 'Port', 'link' => 'Link', 'plain' => 'Command'] as $key => $title) {
                if (trim((string) ($entry[$key] ?? '')) !== '') {
                    $lines[] = sprintf('%-8s : %s', $title, $entry[$key]);
                }
            }
            $lines[] = '';
        }

        $files[] = new ConfigFile(
            filename: self::safeName($email).'-ssh.txt',
            contents: implode("\n", $lines),
            label: 'SSH — '.$remark,
            protocol: 'ssh',
        );
    }

    /**
     * One readable card for every username/password VPN on the account.
     *
     * These have no file and no usable URI. The panel's subscription DOES emit a line for them,
     * but it is a `trojan://` «connection card» — a shape chosen so subscription IMPORTERS accept
     * the account and show its quota, with the real credentials hidden in the URI fragment. Handed
     * to a customer as their OpenVPN config that is actively misleading: pasted into a client it
     * becomes a trojan node pointed at a port where no trojan server is listening.
     *
     * So the card is filtered out of `configs` (see SubscriptionLinks::withoutConnectionCards) and the same facts are
     * written here in the form the customer actually needs — the four or five values they type
     * into the VPN dialog their operating system already has.
     *
     * @param  list<array{0:string,1:string,2:array<string,mixed>}>  $memberships
     */
    private function credentialCard(string $email, array $memberships): ConfigFile
    {
        $host = parse_url((string) $this->panel->base_url, PHP_URL_HOST) ?: '';
        $labels = [
            'l2tp' => 'L2TP/IPsec', 'pptp' => 'PPTP', 'openconnect' => 'OpenConnect',
            'sstp' => 'SSTP', 'ikev2' => 'IKEv2', 'openvpn' => 'OpenVPN',
        ];

        $lines = ['# '.$email, '# اطلاعات اتصال VPN — در تنظیمات VPN دستگاه خود وارد کنید', ''];

        foreach ($memberships as [$protocol, $remark, $m]) {
            $lines[] = ($labels[$protocol] ?? strtoupper($protocol)).'  ('.$remark.')';
            $lines[] = sprintf('  %-10s : %s', 'Server', $host);
            if (($port = (int) ($m['port'] ?? 0)) > 0) {
                $lines[] = sprintf('  %-10s : %d', 'Port', $port);
            }
            $lines[] = sprintf('  %-10s : %s', 'Username', $email);
            // The identity the panel addresses this membership by IS the password on all five.
            if (trim((string) ($m['clientId'] ?? '')) !== '') {
                $lines[] = sprintf('  %-10s : %s', 'Password', $m['clientId']);
            }
            $lines[] = '';
        }

        return new ConfigFile(
            filename: self::safeName($email).'-vpn-credentials.txt',
            contents: implode("\n", $lines),
            label: 'اطلاعات اتصال VPN — نام کاربری و رمز عبور',
            protocol: 'credentials',
        );
    }

    /** A filename the customer's phone will accept, derived from the account label. */
    private static function safeName(string $email): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $email) ?? '';

        return trim($safe, '_.') ?: 'config';
    }

    /*
     * The panel's «connection cards» (the `trojan://…#<remark>-OpenVPN user=…` lines its subscription
     * emits for protocols with no importable URI) are dropped by
     * SubscriptionLinks::withoutConnectionCards — shared, because the customer's on-demand «همهٔ
     * لینک‌های ساب» list reads this panel's sub too and must agree with what configsFromSub() keeps.
     * The same accounts are delivered by configFiles() instead.
     */

    // ── mutations ────────────────────────────────────────────────────────

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        return $this->updateClient($externalId, ['expiryTime' => $newExpiry->getTimestamp() * 1000]);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $row = $this->accountRow($externalId);
        $currentBytes = (int) ($row['totalGB'] ?? 0);

        // An unlimited account (totalGB == 0) must stay unlimited — a top-up must never convert
        // one into a capped account.
        if ($currentBytes <= 0) {
            return $this->toResult($externalId, $row);
        }

        return $this->updateClient(
            $externalId,
            ['totalGB' => $currentBytes + $extraGb * self::GB],
            $row,
        );
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow — which is what a renewal needs in
        // order to hand the plan's full quota back after a node change shrank it to the
        // leftover. 0 means unlimited.
        return $this->updateClient($externalId, [
            'totalGB' => ($dataLimitGb !== null && $dataLimitGb > 0)
                ? (int) round($dataLimitGb * self::GB)
                : 0,
        ]);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        return $this->updateClient($externalId, ['enable' => $enabled]);
    }

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        // An explicit clear (0 or less) writes an explicit «no limit» rather than omitting the
        // key, because omitting it would leave a previously-set override in force — the caller
        // asked for the cap to go away, and «inherit the inbound» is not the same answer.
        return $this->updateClient($externalId, self::deviceCapFields($ipLimit, explicitClear: true));
    }

    /** The panel's own ceiling on a per-account device cap (`maxUserLimit`, web/service/vpnrange.go). */
    private const MAX_USER_LIMIT = 64;

    /**
     * The device cap, written to BOTH fields that enforce one — which is not redundancy.
     *
     * This panel caps devices in two unrelated places, and each covers protocols the other does
     * not:
     *
     *   • `limitIp` is the older IP-limit override. It is enforced by CheckClientIpJob, which
     *     counts distinct source addresses out of the XRAY ACCESS LOG — so it reaches the
     *     Xray-native protocols and nothing else.
     *   • `userLimitOverride` is the per-account device cap for the address-pool protocols, and
     *     it is what the four clamp sites actually read: radius.go (l2tp, pptp, ikev2, sstp,
     *     openconnect), openvpn.go's client-config-dir writer, ssh.go and mtproto.go.
     *
     * Writing only `limitIp` — which is what an x-ui-shaped adapter does, because on x-ui it is
     * the only field there is — therefore sells an unenforced number on eleven of the nineteen
     * protocols. A «تک‌کاربره» l2tp or WireGuard plan would simply not be single-device, and
     * «👥 کاربر اضافه» would charge to raise a cap nothing was applying.
     *
     * The bounds differ too: `limitIp` is a plain count, while `userLimitOverride` is 0 (no
     * limit) or 1-64, and the panel rejects anything above `maxUserLimit`.
     *
     * @return array<string,int>
     */
    private static function deviceCapFields(?int $ipLimit, bool $explicitClear = false): array
    {
        $n = max(0, (int) $ipLimit);

        // A positive cap: apply it to both, clamped to what the panel will accept.
        if ($n > 0) {
            return [
                'limitIp' => $n,
                'userLimitOverride' => min(self::MAX_USER_LIMIT, $n),
            ];
        }

        // No cap asked for. `userLimitOverride` is deliberately LEFT OUT rather than sent as 0
        // on the create path: null means «inherit the inbound», and an inbound's own `userLimit`
        // is the seller's setting — writing an explicit 0 over it would quietly turn a
        // one-device inbound into an unlimited one for every account the bot creates on it.
        return $explicitClear
            ? ['limitIp' => 0, 'userLimitOverride' => 0]
            : ['limitIp' => 0];
    }

    /**
     * Rotate everything a leaked config or link exposes.
     *
     * On a single-protocol panel this is one credential and the subId. Here an account can hold
     * a uuid, a password and an auth secret at once — one per credential FIELD, each serving
     * whichever memberships key on it — so all of them are rotated together. Rotating only the
     * one the addressed inbound uses would leave the customer's other protocols connectable
     * with the leaked credential, which is the opposite of what revoking is for.
     *
     * The email is never rotated: it is this account's external id throughout our own database,
     * and on shadowsocks it is also the panel's identity for the account.
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $row = $this->accountRow($externalId);
        [, , $protocol] = $this->addressFor($externalId, $row);

        $uuid = (string) Str::uuid();
        $password = VpnUiProtocols::password($this->methodsFromMemberships($row));

        return $this->updateClient($externalId, array_merge([
            'subId' => Str::random(16),
            // mtproto's own credential, on the accounts that have one.
            ...((string) ($row['secret'] ?? '') !== '' ? ['secret' => bin2hex(random_bytes(16))] : []),
            // Carried, and lifted onto the account for every membership whose protocol keys on
            // them — except the addressed one, which owns its column directly.
            'uuid' => $uuid,
            'auth' => $uuid,
            'password' => $password,
        ], self::rotatedIdentity($protocol, $uuid, $password)), $row);
    }

    /**
     * The identity field of the ADDRESSED protocol, carrying its rotated value.
     *
     * `liftCarriedCredentials` deliberately SKIPS the carried `uuid` for vmess/vless/tuic and
     * the carried `password` for the login VPNs and ssh, «because there the caller's own switch
     * is the authority» — meaning the account's column is taken from the entry's identity field
     * instead. So rotating `uuid` alone on a vless-addressed write updates every OTHER
     * membership's credential and leaves the vless one exactly as it was: the leaked config
     * keeps working, which is the one thing revoking must not allow.
     *
     * The URL still carries the OLD identity, which is how the panel finds the row; the new one
     * comes from the body. Both are used, in that order (inbound.go:2658-2670).
     *
     * @return array<string,string>
     */
    private static function rotatedIdentity(?string $protocol, string $uuid, string $password): array
    {
        return match (VpnUiProtocols::identityField($protocol)) {
            'password' => ['password' => $password],
            'auth' => ['auth' => $uuid],
            // Shadowsocks keys on the EMAIL, which is this account's external id everywhere in
            // our database and must never move. Its password still rotates, carried above.
            'email' => [],
            default => match (VpnUiProtocols::ID_HOLDS[VpnUiProtocols::normalise($protocol)] ?? null) {
                'uuid' => ['id' => $uuid],
                // ssh's login name and wg-c/awg/gre/mtproto's copy of the email are identities,
                // not secrets — rotating them would rename the account rather than revoke it.
                // Their real credentials (the wg keys, the mtproto secret) are panel-minted and
                // rotate with the account's own columns.
                default => [],
            },
        };
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        [$inboundId] = $this->addressFor($externalId, $this->accountRow($externalId));

        $this->ok($this->call(
            'post',
            self::API.'/'.$inboundId.'/resetClientTraffic/'.rawurlencode($externalId),
        ), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    /**
     * Delete the account — from EVERY inbound that serves it.
     *
     * `/:id/delClientByEmail/:email` sidesteps the per-protocol identity question, which is why
     * it is the right route: it needs no `clientId`, so it cannot be wrong about which field a
     * protocol keys on. But it is scoped to ONE inbound —
     * `DelInboundClientByEmail(inboundId, email)` — and on this panel an account routinely has
     * several memberships, so one call is not a delete.
     *
     * Measured against the live panel: an account on inbounds 1, 2 and 3, deleted from inbound
     * 1, comes straight back from `clients/list` still serving 2 and 3. Its credentials still
     * work, the customer keeps connecting on two protocols out of three, and the bot has already
     * dropped its own row — so nothing will ever try again. Cancelling a service, a purge and a
     * trial cleanup would all have left a live account behind.
     *
     * Clearing the LAST membership is what removes the account row itself, so iterating over all
     * of them both revokes access everywhere and leaves nothing orphaned.
     */
    public function deleteAccount(string $externalId): void
    {
        $row = $this->accountRow($externalId);

        $inboundIds = [];
        foreach ((is_array($row['memberships'] ?? null) ? $row['memberships'] : []) as $membership) {
            $id = is_array($membership) ? (int) ($membership['inboundId'] ?? 0) : 0;
            if ($id > 0 && ! in_array($id, $inboundIds, true)) {
                $inboundIds[] = $id;
            }
        }

        if ($inboundIds === []) {
            // Nothing serves it, so there is no per-inbound route that can remove it and the
            // account row can only be dropped by `delAccount`, which is super-admin only.
            // Said plainly rather than reported as a completed delete: the row is inert (no
            // membership means no daemon serves it) but its email stays taken.
            throw new PanelRequestFailed(sprintf(
                'vpn-ui: [%s] on panel #%d is not served on any inbound, so it cannot be deleted '
                .'through the per-inbound route. A super admin can remove it from the panel.',
                $externalId,
                $this->panel->id,
            ));
        }

        $failed = [];

        foreach ($inboundIds as $inboundId) {
            try {
                $this->ok($this->call(
                    'post',
                    self::API.'/'.$inboundId.'/delClientByEmail/'.rawurlencode($externalId),
                ), 'deleteAccount');
            } catch (Throwable $e) {
                // «not found» on one inbound means that membership is already gone — a retry
                // finding its own work, which is the normal shape here because the callers of
                // this method are best-effort and run more than once.
                if (stripos($e->getMessage(), 'not found') !== false) {
                    continue;
                }
                $failed[] = $inboundId.': '.$e->getMessage();
            }
        }

        // Any membership left behind is still a live service, so this must surface rather than
        // report a delete that only partly happened.
        if ($failed !== []) {
            throw new PanelRequestFailed(sprintf(
                'vpn-ui deleteAccount: [%s] could not be removed from every inbound on panel #%d '
                .'(%s). The account is still served where the removal failed.',
                $externalId,
                $this->panel->id,
                implode('; ', $failed),
            ));
        }
    }

    public function listOnline(): array
    {
        $obj = $this->call('post', self::API.'/onlines')->json('obj');

        return is_array($obj) ? $obj : [];
    }

    /**
     * How many distinct addresses this account's credentials are connected from.
     *
     * Feeds the «you are at your connection limit» warning and the device signal behind
     * sharing detection. Null means «the panel cannot tell us» and must never be read as zero,
     * which reads as an idle, well-behaved account.
     */
    public function getOnlineIpCount(string $externalId): ?int
    {
        try {
            $res = $this->call('post', self::API.'/clientIps/'.rawurlencode($externalId));
        } catch (Throwable) {
            return null;
        }

        if (! $res->successful() || $res->json('success') !== true) {
            return null;
        }

        return $this->countClientIps($res->json('obj'));
    }

    /**
     * Count distinct addresses across the shapes this route answers with: a list of rows, a
     * plain list of address strings, or a «no record» sentinel. Null = unreadable.
     */
    private function countClientIps(mixed $obj): ?int
    {
        if (is_array($obj)) {
            $ips = [];
            foreach ($obj as $entry) {
                $ip = is_array($entry) ? ($entry['ip'] ?? null) : $entry;
                if (is_string($ip) && trim($ip) !== '') {
                    $ips[trim($ip)] = true;
                }
            }

            return count($ips);
        }

        if (is_string($obj)) {
            $t = trim($obj);

            return ($t === '' || stripos($t, 'no ip') !== false)
                ? 0
                : count(array_unique(preg_split('/[\s,]+/', $t, -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }

        return null;
    }

    // ── the write path ───────────────────────────────────────────────────

    /**
     * Apply a change set to an account.
     *
     * ── The membership trap, which is this panel's sharpest edge ───────────────────────
     *
     * `inboundIds` is NOT sent, and that is load-bearing rather than an omission.
     *
     * `postedMembershipIds` reads an absent `inboundIds` as «the target inbound, not
     * explicit», and `applyClientMemberships` only computes a REMOVABLE set when the request
     * was explicit (web/controller/inbound.go:2955). So omitting the key leaves every
     * membership alone, while sending a partial set — say, just the inbound we happened to
     * address the write at — would UNPROVISION the account from all the others.
     *
     * The cost of getting that wrong is invisible at the moment it happens and total for the
     * customer: a renewal on a vless + wireguard + l2tp service would silently reduce it to
     * vless, the account would keep working (so nothing alerts), and only the customer's other
     * two protocols would quietly stop. Every mutation on this adapter therefore goes through
     * here, and none of them names an inbound set.
     *
     * ── The posted entry REPLACES the stored one, so it must be whole ─────────────────
     *
     * `UpdateInboundClient` does `interfaceClients[0]` and swaps the stored client for it
     * verbatim (web/service/inbound.go:2615). A partial entry is therefore not «change these
     * fields», it is «this is the client now» — every key left out is gone, credentials
     * included.
     *
     * Worse, it fails before it can even do damage: the panel takes the NEW identity from the
     * posted entry (`newClientId := clientIdentity(oldInbound.Protocol, clients[0])`) and
     * refuses the write with «empty client ID» when that field is absent. So a change set of
     * `['expiryTime' => …]` alone does not renew an account, it errors — which is exactly what
     * the first live run of this adapter did.
     *
     * Hence the read-modify-write: the stored entry is fetched, the change set is merged over
     * it, and the whole thing is posted. That also preserves the keys the bot knows nothing
     * about — a wg-c account's `devices`, a GRE account's `peers`, an operator's per-client
     * speed limit — which merging on our side is the only way to keep, since the settings blob
     * is what the panel replaces.
     *
     * @param  array<string,mixed>  $changes
     * @param  array<string,mixed>|null  $row  a row the caller has already read
     */
    private function updateClient(string $email, array $changes, ?array $row = null): AccountResult
    {
        $row ??= $this->accountRow($email);
        [$inboundId, $clientId, $protocol] = $this->addressFor($email, $row);

        // Read-modify-write: the posted entry replaces the stored one, so start FROM it.
        $entry = array_merge(
            $this->storedClientEntry($inboundId, $email),
            $changes,
            // The email is always the CURRENT one: this adapter never renames, and a rename
            // here would split one customer into two accounts.
            ['email' => $email],
        );

        // The identity field the panel will read the new client id out of. It is normally
        // already in the stored entry; it is set explicitly because a stored entry that somehow
        // lacks it would fail with «empty client ID», and because a rotation (revokeSubscription)
        // legitimately supplies a NEW value here while the URL still carries the old one — which
        // is how the panel matches the row being edited and learns its new identity in one call.
        $identityField = VpnUiProtocols::identityField($protocol);
        if (trim((string) ($entry[$identityField] ?? '')) === '') {
            $entry[$identityField] = $clientId;
        }

        $this->ok($this->call('post', self::API.'/updateClient/'.rawurlencode($clientId), [
            'id' => $inboundId,
            'settings' => json_encode(['clients' => [$entry]]),
        ]), 'updateClient');

        return $this->getAccount($email);
    }

    /**
     * The account's client entry EXACTLY as the inbound stores it.
     *
     * Needed because the update path replaces rather than merges (see updateClient). The
     * settings blob is the only place the full entry lives — `clients/list` reports the
     * account's own columns, not the per-membership projection — so this is a second request
     * on every write, and it is the price of not destroying the keys the bot does not model.
     *
     * An empty result is not fatal: updateClient still supplies the email and the identity
     * field, which is the minimum the panel accepts. It does mean any unmodelled key on that
     * entry is lost, so it is worth knowing about rather than silently degrading.
     *
     * @return array<string,mixed>
     */
    private function storedClientEntry(int $inboundId, string $email): array
    {
        try {
            $inbound = $this->ok($this->call('get', self::API.'/get/'.$inboundId), 'getInbound');
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $settings = is_array($inbound) ? ($inbound['settings'] ?? null) : null;
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }

        $needle = mb_strtolower(trim($email));

        foreach ((is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
            if (is_array($client) && mb_strtolower(trim((string) ($client['email'] ?? ''))) === $needle) {
                return $client;
            }
        }

        return [];
    }

    /**
     * The (inbound id, clientId) pair the panel addresses this account by.
     *
     * Both come from the panel's own membership view, which is the point: `clientId` is «the
     * value THIS protocol addresses the account by» computed by the panel from the stored
     * inbound's protocol, so the adapter never has to decide whether a given inbound keys on a
     * uuid, a password, an auth secret or the email. Getting that wrong is not a degraded
     * write, it is «empty client ID» on every edit and a delete that silently removes nobody —
     * which is the exact bug the panel's own history records from having five copies of the
     * switch.
     *
     * @param  array<string,mixed>  $row
     * @return array{0:int, 1:string, 2:string}
     */
    private function addressFor(string $email, array $row): array
    {
        $memberships = is_array($row['memberships'] ?? null) ? $row['memberships'] : [];

        foreach ($memberships as $membership) {
            if (! is_array($membership)) {
                continue;
            }
            $inboundId = (int) ($membership['inboundId'] ?? 0);
            $clientId = trim((string) ($membership['clientId'] ?? ''));

            if ($inboundId > 0 && $clientId !== '') {
                return [$inboundId, $clientId, VpnUiProtocols::normalise($membership['protocol'] ?? null)];
            }
        }

        // An account no inbound serves. It is a real state on this panel — unticking the last
        // inbound is an edit, not a delete, and the account keeps its credentials and its usage
        // row — but the only routes that can write one are `saveAccount` / `delAccount`, which
        // are SUPER-ADMIN ONLY (`callerMayLeaveAccountUnserved`). A bot credential that is a
        // plain admin or a reseller cannot touch it, so this says so rather than posting a
        // request that would come back as an ownership denial with no explanation.
        throw new PanelRequestFailed(sprintf(
            'vpn-ui: [%s] on panel #%d is not served on any inbound, so there is no client to '
            .'address. Re-tick an inbound for it in the panel (an unserved account can only be '
            .'edited by a super admin).',
            $email,
            $this->panel->id,
        ));
    }

    /**
     * The shadowsocks ciphers among an account's CURRENT memberships.
     *
     * The membership view reports `method` for exactly this reason: a rotated password has to
     * satisfy every protocol the account is served on at once, and a 2022-blake3 shadowsocks
     * membership constrains it to a base64 key of an exact width.
     *
     * @param  array<string,mixed>  $row
     * @return list<string>
     */
    private function methodsFromMemberships(array $row): array
    {
        $out = [];

        foreach ((is_array($row['memberships'] ?? null) ? $row['memberships'] : []) as $membership) {
            if (is_array($membership) && ($membership['method'] ?? '') !== '') {
                $out[] = (string) $membership['method'];
            }
        }

        return $out;
    }

    // ── plumbing ─────────────────────────────────────────────────────────

    /**
     * The panel's subscription settings, cached per adapter instance.
     *
     * On the `/panel` group rather than `/panel/api`, which is why api() sends
     * `X-Requested-With` unconditionally: without it a logged-out call here returns a 200 with
     * an HTML login page, and `json('obj')` would read that as «the panel has no subscription
     * settings» rather than as a failure.
     */
    private function subSettings(): array
    {
        if ($this->subSettingsCache !== null) {
            return $this->subSettingsCache;
        }

        try {
            $res = $this->call('post', '/panel/setting/all');
            $obj = $res->successful() ? $res->json('obj') : null;
            if (! is_array($obj)) {
                // An admin with limited permissions may not read the settings, and every service it built
                // came back without a link. The panel answers the few its own pages need to anybody.
                $res = $this->call('post', '/panel/setting/defaultSettings');
                $obj = $res->successful() ? $res->json('obj') : null;
            }
        } catch (Throwable) {
            $obj = null;
        }

        return $this->subSettingsCache = is_array($obj) ? $obj : [];
    }

    /** Build the panel's own subscription URL for a subId, or null if the sub service is off. */
    private function buildSubUrl(?string $subId): ?string
    {
        $subId = is_string($subId) ? trim($subId) : '';
        if ($subId === '') {
            return null;
        }

        $s = $this->subSettings();
        if (empty($s['subEnable'])) {
            return null;
        }

        // An explicit full base URI wins when the panel defines one — that is the setting a
        // seller uses to put their subscription behind a CDN or a separate hostname.
        if (! empty($s['subURI'])) {
            return rtrim((string) $s['subURI'], '/').'/'.$subId;
        }

        // `?? ''` and not just `?:` — a panel that omits the key from setting/all (an older
        // build, or a fork) must fall back to its own host rather than raise «Undefined array key»
        // in the middle of a read.
        $host = ($s['subDomain'] ?? '') ?: parse_url((string) $this->panel->base_url, PHP_URL_HOST);
        if (! $host) {
            return null;
        }

        $port = (int) ($s['subPort'] ?? 0);
        $scheme = ThreeXuiAdapter::subScheme($s, (string) $this->panel->base_url);
        $portPart = ($port && ! in_array($port, [80, 443], true)) ? ':'.$port : '';
        $path = '/'.trim((string) ($s['subPath'] ?? '/sub/'), '/').'/';

        return $scheme.'://'.$host.$portPart.$path.$subId;
    }

    /**
     * Assert a `{success, msg, obj}` envelope and return `obj`.
     *
     * ── Why a 404 is reported as «no answer» and not as «not found» ────────────────────
     *
     * PanelRequestFailed carries a status so that getAccounts() can tell «this account is not
     * on the panel» (an answer, and a vanished service to record) from «the panel could not
     * answer» (no answer, and nothing may be concluded). On most panels the 404 IS the first
     * of those. On this one it is the second: `checkAPIAuth` aborts EVERY unauthenticated
     * `/panel/api` request with a bare 404 to hide which endpoints exist, so a 404 here means
     * an expired session or a wrong base path at least as often as a missing route — and it
     * never means «no such account», because this panel reports that as HTTP 200 with the row
     * absent.
     *
     * Mapping it to `isNotFound()` would therefore make an auth fault or a mis-typed base path
     * read as «every one of this seller's customers has vanished», which is the precise failure
     * PanelRequestFailed was introduced to prevent. accountRow() raises the honest 404 instead,
     * from an answer the panel actually gave.
     *
     * A `success: false` on an HTTP 200 is this panel's normal «no» and carries no status of
     * its own, so it too reads as 0.
     */
    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful() || $res->json('success') !== true) {
            throw new PanelRequestFailed(sprintf(
                'vpn-ui %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $res->json('msg') ?: ($res->body() ?: '(empty body)'),
            ));
        }

        return $res->json('obj');
    }
}
