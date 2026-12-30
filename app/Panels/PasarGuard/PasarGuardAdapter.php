<?php

namespace App\Panels\PasarGuard;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Concerns\KeepsFirstUseHold;
use App\Panels\Contracts\FindsAccountsByCredential;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Contracts\PlacesAccounts;
use App\Panels\Contracts\ReservesNextPlan;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * PasarGuard (PasarGuard/panel) v5 — Marzban-lineage REST API + JWT.
 * Auth: POST /api/admin/token (form) → Bearer JWT.
 * Verified against the live OpenAPI of v5.3.0 (and diffed against 5.1.0: no endpoint this adapter
 * touches moved between them). v5.4.0/5.4.1 diffed too: hosts' ECH fields became an `ech` object,
 * GET /api/users stopped loading usage logs and gained `lifetime_used_traffic`, a node's timeout
 * lost its ceiling — none of which this adapter reads or writes. Users are addressed by `by-username`, not the deprecated
 * `/api/user/{username}` — see userPath().
 * Users attach to groups (group_ids); the response carries a single subscription_url
 * spanning all nodes. A location's external_ref maps to a PasarGuard group id.
 *
 * `UserResponse` carries no `links` field in any v5 build — only `proxy_settings` and a
 * `subscription_url` — which is why toResult() fetches the per-config URIs from the subscription
 * service instead of reading them off the user, the way the Marzban adapter can.
 */
class PasarGuardAdapter extends AbstractPanelAdapter implements FindsAccountsByCredential, ListsNodes, PlacesAccounts, ReservesNextPlan
{
    use KeepsFirstUseHold;
    use ReadsNodes;

    private const GB = 1073741824;

    /** Users per page on the bulk read. Marzban's own default is 25; this is its documented max. */
    private const PAGE_SIZE = 200;

    /** How long a held account may sit unused before the panel starts its clock anyway. */
    private const HOLD_TIMEOUT_DAYS = 90;

    /**
     * Where one user lives, addressed by name — `by-username` by preference, the legacy path if the
     * install does not route it.
     *
     * PasarGuard's own deprecation notice (PasarGuard/panel discussion #457) says the
     * username-addressed shortcut `/api/user/{username}` «will no longer be the default» and that
     * `/api/user/{id}` is the shape it becomes — and the router already carries
     * `GET /api/user/{user_id}/subscription/{client_type}` and `GET /api/user/{user_id}/hwids` on the
     * same prefix, so the swap is half-done upstream. The day it lands, an adapter still calling the
     * old shape hands a service username to an endpoint expecting an integer id, on every account on
     * every PasarGuard panel at once.
     *
     * ── Why it is a preference and not a switch ─────────────────────────────────────────────
     *
     * `by-username` exists in every v5 build (checked back to v5.0.0's router) and this adapter is
     * written for v5, so moving to it looked like a one-way change with nothing to fall back for.
     * That reasoning was wrong, and the way it is wrong is not about versions: what answers these
     * requests is not always the panel. A reverse proxy in front of it, an nginx location allowlist,
     * a fork with a trimmed router — any of those can serve `/api/user/{name}` and 404 the longer
     * path, and the adapter would then read EVERY account as absent. The sync counts an absence
     * three times and tells the shop the customer's service has vanished from the panel, while the
     * seller is looking straight at it. «این داخل پنل هستش.»
     *
     * So the modern path is tried first and a 404/405 falls back once, after which the answer is
     * remembered per panel — see request(). A missing user 404s on both paths and still reads as
     * missing, which is the honest answer; what can no longer happen is a ROUTING fault being
     * reported as a deleted service.
     */
    private function userPath(string $externalId, string $suffix = '', bool $legacy = false): string
    {
        return ($legacy ? '/api/user/' : '/api/user/by-username/').rawurlencode($externalId).$suffix;
    }

    /** Where this panel's cached «which user path works» answer lives. */
    private function pathCacheKey(): string
    {
        return "panel:{$this->panel->id}:pg-user-path";
    }

    /**
     * One request against a user, on whichever path this panel actually routes.
     *
     * `$send` is handed the path so a caller does not have to know which one was chosen, and the
     * retry re-invokes it — so a PUT body is sent again unchanged rather than being rebuilt.
     *
     * @param  callable(string):Response  $send
     */
    private function request(string $externalId, string $suffix, callable $send): Response
    {
        $legacy = Cache::get($this->pathCacheKey()) === 'legacy';

        $res = $send($this->userPath($externalId, $suffix, $legacy));

        // 404 «no such route» and 404 «no such user» are the same status, so the fallback is tried
        // on both — and only the ROUTE answer is worth remembering. A 405 is unambiguous: the path
        // exists and does not take this verb, which is what a trimmed router looks like.
        if (! $legacy && in_array($res->status(), [404, 405], true)) {
            $fallback = $send($this->userPath($externalId, $suffix, true));

            if ($fallback->successful()) {
                // Remembered for a while, not forever: an install can gain the route back (a proxy
                // rule fixed, a panel upgraded) and should not be pinned to the deprecated path for
                // the life of the process.
                Cache::put($this->pathCacheKey(), 'legacy', now()->addHours(6));

                return $fallback;
            }

            // Both refused: the user is genuinely not there. Answer with the modern attempt, so the
            // error text a caller reports names the path this adapter actually prefers.
            return $res;
        }

        return $res;
    }

    protected function api(): PendingRequest
    {
        $token = $this->cachedToken();

        return self::authenticated($this->client(), $token)
            ->withOptions(self::transportOptions($this->panel))
            // A 401 on a cached credential is usually a STALE one, not a wrong one. PasarGuard 5.5.0
            // binds every admin JWT to the admin's password hash (a `binding` claim) and refuses any
            // token minted before — so the moment a seller upgraded, every token this bot held was
            // dead, and for the rest of the 50-minute cache window every call answered «HTTP 401:
            // Could not validate credentials»: paid orders failed to provision, renewals failed to
            // apply. A password change on the panel does the same on every version. So the cached
            // token is dropped, a fresh one obtained (token() logs in, or demotes a dead key), and
            // the request sent ONCE more with it. A 401 is refused before the panel does anything,
            // so repeating a write is safe. When the fresh credential is the same string — a static
            // key with no login to fall back on — there is nothing new to try and the 401 stands.
            ->retry(2, 0, function (Throwable $e, PendingRequest $request) use ($token): bool {
                if (! $e instanceof RequestException || $e->response->status() !== 401) {
                    return false;
                }
                Cache::forget($this->panel->authCacheKey('jwt'));
                $fresh = $this->cachedToken();
                if ($fresh === $token) {
                    return false;
                }
                self::authenticated($request, $fresh);

                return true;
            }, throw: false);
    }

    /** The credential this panel is driven with, cached for most of a JWT's life. */
    private function cachedToken(): string
    {
        return Cache::remember(
            $this->panel->authCacheKey('jwt'),
            now()->addMinutes(50),
            fn () => $this->token(),
        );
    }

    /**
     * Attach a credential the way PasarGuard reads it.
     *
     * A JWT from /api/admin/token goes as `Authorization: Bearer`. An API key (`pg_key_…`, minted in
     * the panel's «API Keys») does NOT: the panel looks for it in `X-Api-Key` (or `Authorization:
     * ApiKey …`) and answers a Bearer one with 401 «Could not validate credentials». Every key ever
     * pasted into this bot was sent as Bearer — several panels held a `pg_key_`, and each
     * worked only because tokenAccepted() saw the 401 and fell back to the admin login. A seller who
     * gave the bot only a key could not connect at all.
     */
    private static function authenticated(PendingRequest $request, string $token): PendingRequest
    {
        return str_starts_with($token, 'pg_key_')
            ? $request->withHeaders(['X-Api-Key' => $token])
            : $request->withToken($token);
    }

    protected function token(): string
    {
        $static = trim((string) $this->panel->token);
        $canLogin = trim((string) $this->panel->username) !== '' && trim((string) $this->panel->password) !== '';

        // A static token used to win unconditionally, and that is how a shop stayed dark for days
        // with working credentials sitting in the same row.
        //
        // PasarGuard is the one panel the wizard lets a seller configure BOTH ways
        // (PanelType::TOKEN_ALTERNATIVE), and the two are not interchangeable: a key can be
        // revoked, rotated, or pasted from the wrong place, while the admin login goes on working.
        // With `return $this->panel->token` first, a dead key meant every call answered
        // «HTTP 401: Could not validate credentials» forever — the seller was shown a credentials
        // error by a bot that was holding credentials it never tried.
        //
        // So a static token is now VERIFIED once per cache window when a login exists to fall back
        // on, and only a 401 demotes it. A 403 must not: that is the panel saying the credential is
        // real and the ACCOUNT lacks a permission, which switching credentials cannot fix and
        // would only hide behind a second, different failure.
        if ($static !== '') {
            if (! $canLogin || $this->tokenAccepted($static)) {
                return $static;
            }

            // A WARNING, not an error: the line below recovers by logging in, so nothing failed.
            // Reported as an exception it sat in the error log 17 times a day next to real
            // failures, which is how a log stops being read. It is still worth saying once per
            // cache window, because the stale token costs a wasted probe on every refresh.
            Log::warning(sprintf(
                'PasarGuard panel #%d: the stored API token was rejected (401), falling back to the '
                .'admin login. Re-issue the token in the panel or clear it, so this stops costing a '
                .'probe on every refresh.',
                $this->panel->id,
            ));
        }

        return $this->login();
    }

    /**
     * Is this static token still one the panel accepts?
     *
     * Asked against the endpoint the adapter actually needs, not a cheaper one — health()'s note
     * explains why a narrower probe lies. Only the 401 is read: anything else, a 403 included,
     * means the panel recognised the credential.
     *
     * A transport failure answers TRUE. The token is not what is broken then, and demoting it on a
     * timeout would quietly move a shop onto the other credential for the wrong reason.
     */
    private function tokenAccepted(string $token): bool
    {
        try {
            return self::authenticated($this->client(), $token)
                ->withOptions(self::transportOptions($this->panel))
                ->get('/api/groups')
                ->status() !== 401;
        } catch (Throwable) {
            return true;
        }
    }

    /** Trade the admin username and password for a JWT. */
    private function login(): string
    {
        $res = $this->client()
            ->withOptions(self::transportOptions($this->panel))
            ->asForm()
            ->post('/api/admin/token', [
                'grant_type' => 'password',
                'username' => $this->panel->username,
                'password' => $this->panel->password,
            ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            // With the status, and typed: a login answered by a CDN's 502 page is the panel being
            // down, and without the number it read as a wrong password — to the seller
            // (ProvisionErrorText) and to the order, which was then never retried.
            throw new PanelRequestFailed(sprintf(
                'PasarGuard auth failed for panel #%d (HTTP %d): %s',
                $this->panel->id, $res->status(), self::briefBody($res->body()),
            ), $res->status(), login: true);
        }

        return $res->json('access_token');
    }

    /**
     * Reachable means «this account can drive this panel», not «the host answered».
     *
     * It used to GET /docs unauthenticated and pass on any status below 500, which made «تست اتصال»
     * a DNS check wearing a stethoscope. A panel with its docs disabled answers 404 there and was
     * reported healthy; so was one whose credentials were wrong, or whose admin account had no
     * rights at all — and the admin was then sent to look for a connection problem that did not
     * exist, because the one screen that claimed to check the connection had said it was fine.
     *
     * It asks exactly what listLocations() asks — see groups() — so the two can never disagree.
     * Probing something cheaper, /api/system say, would authenticate fine on an account that is then
     * refused the only call that matters, which is the shape of the panel that prompted this: login
     * accepted, «Permission denied: groups.read», and a health screen still showing green. A health
     * check answers «can this shop sell from this panel», and nothing narrower is worth showing an
     * operator.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $this->groups();

            return new PanelHealth(
                reachable: true,
                latencyMs: (int) (microtime(true) * 1000) - $start,
            );
        } catch (Throwable $e) {
            return new PanelHealth(
                reachable: false,
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $e->getMessage(),
            );
        }
    }

    /**
     * The panel's groups, from whichever endpoint THIS admin is allowed to read.
     *
     * PasarGuard grades its permissions, and `groups` has two separate read rights. A full operator
     * holds `groups.read` and gets /api/groups — every field, including whether a group is disabled.
     * A restricted operator is refused that and granted `groups.read_simple` instead, which serves
     * id and name from /api/groups/simple and nothing else.
     *
     * Only the first was ever called, so a shop whose panel account was a restricted operator — the
     * normal way a reseller is given access to somebody else's panel — could not sync a single
     * location, and was told to check an address and a password that were both correct. The refusal
     * was `groups.read`, from an account that had just authenticated successfully.
     *
     * The richer endpoint is still preferred: `is_disabled` is real information, and dropping to the
     * simple list everywhere would lose it for the accounts that can have it. The fallback is keyed
     * to 403 alone, so a genuinely broken panel still fails as itself rather than being retried into
     * a different error.
     *
     * @return list<array<string,mixed>>
     */
    private function groups(): array
    {
        $res = $this->api()->get('/api/groups');

        if ($res->status() === 403) {
            $this->gaps['groups.read'] = true;   // the simple list has no inbound tags: no group can be labelled
            $res = $this->api()->get('/api/groups/simple');
        }

        $resp = $this->ok($res, 'listLocations') ?? [];
        $groups = $resp['groups'] ?? (array_is_list($resp ?: []) ? $resp : []);

        return is_array($groups) ? $groups : [];
    }

    public function listLocations(): array
    {
        // A user's configs come from the GROUPS they belong to (each group bundles
        // inbounds/protocols), so a "location" maps to a PasarGuard group, not a node —
        // the id here must be usable directly as a group_ids entry on create.
        //
        // `is_disabled` is absent from the simple listing, and absent must read as enabled: a
        // restricted operator would otherwise have every one of their groups arrive switched off
        // and taken off sale.
        $wg = $this->wireguardInterfaces();

        return array_map(fn (array $g) => new LocationInfo(
            ref: (string) ($g['id'] ?? ''),
            name: $g['name'] ?? ('group-'.($g['id'] ?? '?')),
            protocol: self::groupIsWireguard($g, $wg) ? 'wireguard' : null,
            enabled: ! ($g['is_disabled'] ?? false),
            raw: $g,
        ), $this->groups());
    }

    /**
     * The inbound tags that are WireGuard interfaces on this panel — a `wg` core's `interface_name`.
     *
     * WireGuard in PasarGuard is not an xray inbound but a CORE of its own (`type: wg`), and its one
     * inbound is tagged with the interface name. A group whose inbounds are all such tags sells
     * WireGuard and nothing else, which is the one thing the seller cannot tell from a group's name.
     *
     * Best-effort: reading cores is a permission a restricted operator may not hold (`cores: null`),
     * and a missing label must not cost the seller their location list.
     *
     * @return list<string>
     */
    private function wireguardInterfaces(): array
    {
        // Remembered for ten minutes: listLocations() is not only the nightly sync, it runs on every
        // purchase in «همهٔ لوکیشن‌ها» mode, and a label is not worth a second request per sale. The
        // refusal is remembered WITH the (empty) list, so a call answered from the cache still knows
        // the labels are missing for want of a permission rather than for want of a wg core.
        $read = Cache::remember("panel:{$this->panel->id}:pg-wg-tags", now()->addMinutes(10), fn (): array => $this->readWireguardInterfaces());
        if ($read['forbidden'] ?? false) {
            $this->gaps['cores.read'] = true;
        }

        return $read['tags'] ?? [];
    }

    /** @return array{tags: list<string>, forbidden: bool} */
    private function readWireguardInterfaces(): array
    {
        try {
            $res = $this->api()->get('/api/cores');
            if (! $res->successful()) {
                return ['tags' => [], 'forbidden' => $res->status() === 403];
            }
            $json = $res->json();
        } catch (Throwable) {
            return ['tags' => [], 'forbidden' => false];
        }

        $cores = is_array($json) ? ($json['cores'] ?? $json['items'] ?? (array_is_list($json) ? $json : [])) : [];

        $tags = [];
        foreach ((array) $cores as $core) {
            if (is_array($core) && strtolower((string) ($core['type'] ?? '')) === 'wg') {
                $name = trim((string) ($core['config']['interface_name'] ?? ''));
                if ($name !== '') {
                    $tags[] = $name;
                }
            }
        }

        return ['tags' => $tags, 'forbidden' => false];
    }

    /**
     * What the panel allows the admin this bot logs in as — read from `/api/admin`, or null when it
     * cannot be read.
     *
     * PasarGuard gives every admin a traffic quota across all the users it makes. Once spent the
     * admin turns «limited»: every write — create, extend, add volume — is refused while reads keep
     * working, and with `disconnect_users_when_limited` its users are cut off too. The bot found out
     * only by trying, which was after a customer had paid (a dozen paid orders in a quarter, and
     * one shop's panel sat limited with over a hundred users on it). The same answer carries the role's
     * caps — `expire_max`, `max_users` — and whether this admin may delete a user at all.
     *
     * An override on the admin wins over its role's limit, as the panel itself applies them. Every
     * field is read defensively: before 5.5 there is no role object and no `is_limited`, and such a
     * panel reads as «not limited», which is what the bot assumed before this existed.
     *
     * @return array{limited: bool, used_bytes: ?int, limit_bytes: ?int, users: ?int, max_users: ?int, expire_max_seconds: ?int, can_delete: ?bool, disconnects: bool}|null
     */
    public function adminLimits(): ?array
    {
        try {
            $res = $this->api()->get('/api/admin');
        } catch (Throwable) {
            return null;
        }
        if (! $res->successful() || ! is_array($res->json())) {
            return null;
        }

        $me = (array) $res->json();
        $role = is_array($me['role'] ?? null) ? $me['role'] : [];
        $overrides = is_array($me['permission_overrides'] ?? null) ? $me['permission_overrides'] : [];
        $roleLimits = is_array($role['limits'] ?? null) ? $role['limits'] : [];
        $limit = fn (string $key): ?int => is_numeric($overrides[$key] ?? null)
            ? (int) $overrides[$key]
            : (is_numeric($roleLimits[$key] ?? null) ? (int) $roleLimits[$key] : null);
        $number = fn ($v): ?int => is_numeric($v) ? (int) $v : null;

        $owner = ($me['is_sudo'] ?? null) === true || ($role['is_owner'] ?? null) === true;
        $delete = $role['permissions']['users']['delete'] ?? null;
        $canDelete = match (true) {
            $owner => true,
            is_array($delete) => (int) ($delete['scope'] ?? 0) > 0,
            is_bool($delete) => $delete,
            default => null,   // a panel that does not say: unknown, never «no»
        };
        $dataLimit = $number($me['data_limit'] ?? null);

        return [
            'limited' => ($me['is_limited'] ?? null) === true || ($me['status'] ?? null) === 'limited',
            'used_bytes' => $number($me['used_traffic'] ?? null),
            'limit_bytes' => $dataLimit !== null && $dataLimit > 0 ? $dataLimit : null,
            'users' => $number($me['total_users'] ?? null),
            'max_users' => $limit('max_users'),
            'expire_max_seconds' => $limit('expire_max'),
            'can_delete' => $canDelete,
            'disconnects' => (bool) ($role['disconnect_users_when_limited'] ?? false),
        ];
    }

    /** The refusals seen so far, in the panel's own permission names — see PanelAdapter. */
    private array $gaps = [];

    public function permissionGaps(): array
    {
        return array_keys($this->gaps);
    }

    /**
     * Only a group whose EVERY inbound is a WireGuard interface is labelled one. A mixed group hands
     * out WireGuard beside its xray protocols, and calling that «WireGuard» would hide the others;
     * its location stays unlabelled, as every PasarGuard group was before.
     *
     * @param  list<string>  $wgTags
     */
    private static function groupIsWireguard(array $group, array $wgTags): bool
    {
        $tags = array_values(array_filter(array_map('strval', (array) ($group['inbound_tags'] ?? []))));

        return $wgTags !== [] && $tags !== [] && array_diff($tags, $wgTags) === [];
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job (after a partial success or a transient read-back error)
        // must not POST a duplicate — PasarGuard 409s on an existing username, which would
        // permanently fail an already-paid order (or fall over and orphan/duplicate the user
        // on another panel). Reuse the existing user instead. Mirrors the 3x-ui adapter.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        // One group by default; when the panel's "all-inbounds" flag is set, attach the user to
        // EVERY group (mirrors the 3x-ui/Marzban all-inbounds mode) so they get all nodes.
        $groupIds = ($spec->meta['all_inbounds'] ?? false)
            ? array_values(array_filter(array_map(
                fn ($ref) => (int) $ref,
                // Only the groups the seller sells on — see sellableRefs().
                $this->sellableRefs($spec, array_map(fn (LocationInfo $l) => $l->ref, $this->listLocations())),
            )))
            : ($spec->locationRef ? [(int) $spec->locationRef] : []);

        // A free account has to name its group. Handing PasarGuard an empty `group_ids` leaves the
        // panel to decide, and «whatever the panel defaults to» is not a decision a giveaway may make
        // on the seller's behalf.
        if ($groupIds === [] && ($spec->meta['pin_location'] ?? false)) {
            throw new RuntimeException(
                "PasarGuard createAccount: [{$spec->label}] must be pinned to one group, but location "
                .'«'.(string) $spec->locationRef.'» resolved to none on panel #'.$this->panel->id.'.'
            );
        }

        $payload = array_merge([
            'data_limit' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'group_ids' => $groupIds,
            'proxy_settings' => (object) $this->proxySettings($spec->protocols),
            // Who this is and how they bought it, for an admin reading the panel rather than the bot.
            'note' => (string) ($spec->note ?? ''),
        ], $this->startFields($spec));

        // «نوع ریست حجم» — the same field and values as the Marzban lineage it forked from.
        if ($reset = $this->resetValue($spec, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'])) {
            $payload['data_limit_reset_strategy'] = $reset;
        }
        // «تک‌کاربره»: the plan's device cap as PasarGuard's HWID limit — see setIpLimit().
        if ((int) $spec->ipLimit > 0) {
            $payload['hwid_limit'] = (int) $spec->ipLimit;
        }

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
     * Build the ProxyTable: one key per requested protocol with an empty settings object,
     * which tells PasarGuard to generate the UUID / password / key itself. Falls back to vless.
     *
     * ── Why the list is six and not four ──────────────────────────────────────────────
     *
     * It was `['vless', 'vmess', 'trojan', 'shadowsocks']`, and the two it left out were not
     * unsupported — they were simply never added. PasarGuard's own OpenAPI (checked against a
     * live 5.3.0: `components.schemas.ProxyTable`) declares exactly six properties:
     *
     *     hysteria, shadowsocks, trojan, vless, vmess, wireguard
     *
     * so a plan asking for WireGuard or Hysteria on a PasarGuard panel had its protocol
     * dropped here and then fell through to the `?: ['vless' => …]` default — the customer
     * silently got a VLESS account instead of the WireGuard one they bought, with nothing
     * anywhere reporting the substitution.
     *
     * Both take an empty object like the rest: `WireGuardSettings` (private_key, public_key,
     * peer_ips) and `HysteriaSettings` (auth) both declare `required: []`, so the panel mints
     * the credential exactly as it does for trojan's password.
     *
     * For WireGuard that is only half the story. The panel mints a keypair (and takes a peer IP from
     * the core's subnet pool) only when the user's GROUP reaches a `wg` core's interface, and it
     * ignores any `peer_ips` we send. So on PasarGuard WireGuard is chosen by the LOCATION the plan
     * is sold on — a group whose inbound is the WireGuard interface, labelled so by listLocations() —
     * not by this list; a WireGuard entry here on a group without one leaves the keys null.
     *
     * AmneziaWG is deliberately NOT here: PasarGuard has no such protocol. Its obfuscated
     * WireGuard lives only on vpn-ui (`awg`) and on 3x-ui 3.7+ (`amneziawg`).
     *
     * @param  string[]  $protocols
     */
    private function proxySettings(array $protocols): array
    {
        $supported = ['vless', 'vmess', 'trojan', 'shadowsocks', 'wireguard', 'hysteria'];
        $out = [];

        foreach ($protocols as $p) {
            $p = strtolower($p);
            if (in_array($p, $supported, true)) {
                $out[$p] = (object) [];
            }
        }

        return $out ?: ['vless' => (object) []];
    }

    /**
     * Bulk read for the reconciliation path — ONE paged request per hundreds of accounts.
     *
     * This class inherited AbstractPanelAdapter's default, which asks `/api/user/{name}` once PER
     * ACCOUNT. A 500-account page was therefore 500 sequential round-trips, and a shop with ten
     * thousand services needed twenty half-hourly runs — ten hours — to complete a single pass. That
     * is the gap between «my usage is wrong» being a bug report and being the truth: quota warnings
     * fire late, the 100% alert lands after the customer has already been cut off, and a metered
     * service is billed for traffic it moved hours ago.
     *
     * Every other Marzban-lineage adapter here (Rebecca, Marzneshin) already reads `/api/users`; this
     * is the same list, with the same envelope, behind the same degrade-to-per-account fallback.
     *
     * `configs` come back empty on purpose: the per-config URIs need their own request per account,
     * and a reconciliation pass has no reason to re-fetch links that have not changed — the sync job
     * keeps whatever it already stored when a result carries none.
     */
    public function getAccounts(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $this->resetUnreadable();
        $wanted = array_fill_keys($externalIds, true);
        $out = [];

        try {
            foreach ($this->userList() as $user) {
                $username = $user['username'] ?? null;
                if ($username !== null && isset($wanted[(string) $username])) {
                    // No per-user `/links` fetch here. toResult() asks the subscription endpoint once
                    // PER USER for the config URIs, which on a 3 500-service panel was 3 500 requests
                    // a pass — the cost that kept a sync run to one 500-account page per half hour.
                    // The only reader of this bulk path is the sync, and it keeps the configs it
                    // already holds when the result carries none.
                    $out[(string) $username] = $this->toResult($user, withLinks: false);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // Degrade to per-account reads: a failed bulk read must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        // Anything the list did not describe is asked for individually — but only when the list may
        // have been cut short. A list read to the end IS the panel's answer: an account absent from it
        // is absent, and asking again costs two requests each (the user path and its legacy
        // fallback) to hear «User not found» twice. Once that was hundreds of accounts the panel
        // no longer had, re-asked one by one on every pass — a hundred seconds of a panel's sync,
        // on a run that had already read every one of its live customers.
        //
        // «The panel's answer» needs one more thing: an admin who SEES every user. A restricted admin's
        // `/api/users` lists only their own users, and asking that admin for somebody else's answers
        // 403 — «could not read», never «deleted». A seller who once swapped the bot to a different
        // admin has every older service in exactly that state, and trusting the list there would
        // strike them all as vanished within half an hour. So only an admin who sees everything is
        // trusted; every other keeps the individual asks.
        $missing = array_values(array_diff($externalIds, array_keys($out)));

        if ($missing === [] || ($this->listedInFull() && $this->seesAllUsers())) {
            return $out;
        }

        return $out + parent::getAccounts($missing);
    }

    /** Did the last user-list read reach the end of what the panel said it has? */
    private function listedInFull(): bool
    {
        return (bool) ($this->userListMemo['complete'] ?? false);
    }

    private ?bool $seesAllUsers = null;

    /**
     * Does this panel's admin see every user? `is_sudo` up to 5.4; from 5.5 the role's `is_owner`,
     * the flag PasarGuard itself uses to skip scoping — never the role's NAME: an API key made with
     * its own permissions reports the role «owner» with `is_owner: false` and lists only its own
     * users (several owner panels all report `is_owner: true`).
     * Anything unreadable or unrecognised is «no» — the old, careful path. Asked once per adapter,
     * so once per sync run.
     */
    private function seesAllUsers(): bool
    {
        if ($this->seesAllUsers !== null) {
            return $this->seesAllUsers;
        }

        try {
            $res = $this->api()->get('/api/admin');
            $me = $res->successful() ? (array) $res->json() : [];
        } catch (Throwable) {
            $me = [];
        }
        $role = $me['role'] ?? null;

        return $this->seesAllUsers = ($me['is_sudo'] ?? null) === true
            || (is_array($role) && ($role['is_owner'] ?? null) === true);
    }

    /**
     * Every user on the panel, a page at a time.
     *
     * The page loop is bounded rather than `while (true)`: a panel that ignores `offset` — or a
     * reverse proxy that answers every page with the first one — would otherwise spin forever inside
     * a queued job. It stops on a short page as well as on `total`, because not every fork fills in
     * the count.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    /** @var array{at: float, users: list<array<string,mixed>>, complete: bool}|null */
    private ?array $userListMemo = null;

    /** Set by allUsers() when it stopped because the panel's list ended — not on a cap or an odd shape. */
    private bool $lastListComplete = false;

    /**
     * Every user on the panel, read once per couple of minutes on this adapter instance.
     *
     * A sync run now pages through a whole panel — several getAccounts() calls on one adapter — and
     * each used to re-read the entire user list to pick its 500 out. One read serves the run, and
     * listOnline() at the start of the run is that read.
     *
     * @param  float  $maxAge  seconds a cached read may be reused for
     * @return list<array<string,mixed>>
     */
    private function userList(float $maxAge = 120): array
    {
        if ($this->userListMemo !== null && microtime(true) - $this->userListMemo['at'] < $maxAge) {
            return $this->userListMemo['users'];
        }

        // The old read goes BEFORE the new one is built, and each user is cut down to the fields a
        // reader of this list uses. Measured on a large PasarGuard server with over ten thousand
        // users: the list as the panel sends it — 22 fields a user, credentials and admin included —
        // held 87 MB in a sync worker, and a run long enough to need a second read held two of them.
        // That is past the 256 MB a worker may use, so the worker died mid-run with nothing to say
        // for itself and the job came back from Redis an hour later as «attempted too many times».
        // Cut down, the same list is 8 MB.
        $this->userListMemo = null;
        $users = [];
        foreach ($this->allUsers() as $user) {
            $users[] = array_intersect_key($user, self::LIST_FIELDS);
        }
        $this->userListMemo = ['at' => microtime(true), 'users' => $users, 'complete' => $this->lastListComplete];

        return $users;
    }

    /**
     * What a reader of the user LIST uses: toResult() without links, listOnline() and usernames().
     * A field added to any of those must be added here, or the list will not carry it.
     */
    private const LIST_FIELDS = [
        'username' => true, 'status' => true, 'used_traffic' => true, 'data_limit' => true,
        'expire' => true, 'on_hold_expire_duration' => true, 'subscription_url' => true,
        'links' => true, 'group_ids' => true, 'hwid_limit' => true, 'online_at' => true,
    ];

    /**
     * The most users accountsWithCredential() reads before giving up. It runs inside the customer's
     * webhook request, 200 users a page at roughly a second each, so the cap keeps the answer within
     * Telegram's patience; a shop past it still adds services by their subscription link.
     */
    private const CREDENTIAL_SCAN_LIMIT = 6000;

    /**
     * The user whose config UUID or password is exactly `$secret`. The user list carries every
     * user's `proxy_settings` (vless/vmess `id`, trojan/shadowsocks `password`), which is where a
     * pasted config's secret lives; the list is streamed, never kept, and stops at the first match.
     *
     * @return list<string>
     */
    public function accountsWithCredential(string $secret): array
    {
        if (strlen($secret) < 8) {
            return [];
        }

        $read = 0;
        foreach ($this->allUsers() as $user) {
            if (++$read > self::CREDENTIAL_SCAN_LIMIT) {
                break;
            }
            $username = $user['username'] ?? null;
            $settings = $user['proxy_settings'] ?? null;
            if (! is_scalar($username) || (string) $username === '' || ! is_array($settings)) {
                continue;
            }
            foreach ($settings as $protocol) {
                foreach (['id', 'password', 'auth'] as $field) {
                    $value = is_array($protocol) ? ($protocol[$field] ?? null) : null;
                    if (is_string($value) && strlen($value) >= 8 && hash_equals($value, $secret)) {
                        return [(string) $username];
                    }
                }
            }
        }

        return [];
    }

    /**
     * Never: PasarGuard does not store a subscription token, it signs a fresh one into every answer,
     * so no user «has» the token a customer pasted. Such a link is resolved by its own answer instead
     * (the username in `Content-Disposition`), see ImportServiceScreen.
     *
     * @return list<string>
     */
    public function accountsWithSubscriptionToken(string $token): array
    {
        return [];
    }

    private function allUsers(): \Generator
    {
        $this->lastListComplete = false;
        $offset = 0;
        // Distinct usernames read, to hold the walk to the panel's own count below.
        $seen = [];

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
                    $seen[(string) ($item['username'] ?? '')] = true;
                    yield $item;
                }
            }

            $offset += self::PAGE_SIZE;

            if (count($items) < self::PAGE_SIZE || $offset >= (int) ($body['total'] ?? 0)) {
                // Complete only on the panel's own count: as many DISTINCT users as `total` says it
                // has. Where the walk merely stopped — no `total` (it ends after one page), a proxy
                // that answers every page with the first, a list that moved under offset paging and
                // skipped someone — the read stays «maybe partial», and getAccounts() asks for the
                // absent ones as it always did. A bare list above, or the page cap, never counts.
                $total = $body['total'] ?? null;
                $this->lastListComplete = is_numeric($total) && count($seen) >= (int) $total;

                return;
            }
        }
    }

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->get($p)), 'getAccount') ?? [];

        return $this->toResult($u);
    }

    /** Return the account if a user with this username already exists, else null (never throws). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            $res = $this->request($externalId, '', fn (string $p) => $this->api()->get($p));
            if ($res->successful() && ! empty($res->json('username'))) {
                return $this->toResult($res->json());
            }
        } catch (Throwable) {
            // not found / transient — caller will create
        }

        return null;
    }

    /** A user waiting for its first connection has its hold lengthened — see KeepsFirstUseHold. */
    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $u = $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->get($p)), 'getAccount') ?? [];

        $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, self::extendFields($u, $newExpiry))), 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $current = $this->getAccount($externalId);

        // Unlimited accounts (data_limit == 0 → dataLimitGb null) stay unlimited.
        if ($current->dataLimitGb !== null) {
            $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, [
                'data_limit' => (int) round(($current->dataLimitGb + $extraGb) * self::GB),
            ])), 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow. PasarGuard reads data_limit = 0 as unlimited.
        $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, [
            'data_limit' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ])), 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /** A location is a group here, so the whole set is one field of the user. */
    public function placeAccount(string $externalId, array $refs): AccountResult
    {
        $groups = array_values(array_unique(array_filter(array_map('intval', $refs), fn (int $id) => $id > 0)));
        if ($groups === []) {
            throw new RuntimeException("PasarGuard placeAccount: no group given for [{$externalId}].");
        }

        $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, [
            'group_ids' => $groups,
        ])), 'placeAccount');

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live user — the same partial PUT as setDataLimit(). */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'], 'no_reset')) {
            $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, [
                'data_limit_reset_strategy' => $value,
            ])), 'setResetStrategy');
        }
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        $this->ok($this->request($externalId, '/reset', fn (string $p) => $this->api()->post($p)), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    /**
     * Through the panel's own switch, `PUT …/disabled`, which puts the user back in the state it
     * belongs in — on hold, limited, expired or active.
     *
     * `status: active` does that only for a user that is `disabled` at that moment. Sent to one that is
     * already back on hold (a retry after a lost answer, a second tap) it drops the hold — see
     * KeepsFirstUseHold. So a build without the switch is told the right status by name instead.
     */
    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $res = $this->request($externalId, '/disabled', fn (string $p) => $this->api()->put($p, ['disabled' => ! $enabled]));

        if (in_array($res->status(), [404, 405], true)) {
            // No such route — or no such user, which this read says in its own words.
            $u = $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->get($p)), 'getAccount') ?? [];
            $fields = $enabled ? self::enableFields($u) : ['status' => 'disabled'];
            $res = $this->request($externalId, '', fn (string $p) => $this->api()->put($p, $fields));
        }

        $this->ok($res, 'setEnabled');

        return $this->getAccount($externalId);
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        // PasarGuard regenerates the subscription token + proxy UUIDs server-side.
        $this->ok($this->request($externalId, '/revoke_sub', fn (string $p) => $this->api()->post($p)), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    /**
     * 404: already gone is the desired end state, as it is for Marzban, Hiddify and Rebecca.
     *
     * request() has already tried both user paths, so a 404 here is «no such user», not «no such
     * route». Raised as an error it was the commonest line in a busy log: a seller's panel auto-deletes expired users, then bot:purge asked to delete the
     * same user every night until it gave up, and «🗑 حذف سرویس» logged an ERROR for a delete that had
     * in fact happened.
     *
     * 403: the panel checks the right before it looks for the user, so a reseller's account without
     * `users.delete` hears «permission denied» for a user that is long gone (the panel's owner removes
     * finished trials there). The user is looked up before that is called a failure.
     */
    public function deleteAccount(string $externalId): void
    {
        $res = $this->request($externalId, '', fn (string $p) => $this->api()->delete($p));

        if ($res->status() === 404) {
            return;
        }
        if ($res->status() === 403 && $this->request($externalId, '', fn (string $p) => $this->api()->get($p))->status() === 404) {
            return;
        }

        $this->ok($res, 'deleteAccount');
    }

    /**
     * Who is connected right now, from the same list the bulk read walks.
     *
     * This returned an empty array with a note saying a bulk endpoint «can be added later». What it
     * actually meant was that `last_connect_at` stayed NULL forever on every account on this panel —
     * so «never connected» was true of every service, including the ones in daily use. The
     * inactive-customer nudge had to be taught to skip these panels entirely to stop it telling
     * happy customers their service looked unused, and the sharing detector lost its cheapest signal.
     *
     * The list has carried `online_at` all along; Rebecca, a fork of this panel, has read it since it
     * was written. Two minutes is the same window every other adapter here uses: long enough to
     * survive a sync landing between two of a client's requests, short enough that «online» means it.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = CarbonImmutable::now()->subMinutes(2);
        $out = [];

        try {
            // Through the run's one read of the list, not a second download of it: the sync asks this
            // first and getAccounts() right after, and on a 4 500-user panel each full read is ~14 s
            // of the seller's panel. Thirty seconds at most, so «online» still means the last minutes.
            foreach ($this->userList(maxAge: 30) as $user) {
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

    /** Native `on_hold` status, confirmed against the panel's own OpenAPI schema. */
    public function supportsDelayedStart(): bool
    {
        return true;
    }

    /**
     * Whether the account starts now or on first use.
     *
     * Same shape as Marzban — PasarGuard carries the `on_hold` status, `on_hold_expire_duration` in
     * seconds and an `on_hold_timeout` deadline. Sending `expire` alongside `on_hold` would be
     * contradictory, so the two shapes are mutually exclusive. The timeout is sent as an ISO string:
     * this panel accepts either that or an integer, and matching Marzban keeps the two adapters
     * reading the same way.
     *
     * @return array<string, mixed>
     */
    private function startFields(AccountSpec $spec): array
    {
        if (! $spec->isHeld()) {
            return [
                'status' => 'active',
                'expire' => $spec->expiresAt ? $spec->expiresAt->getTimestamp() : 0,
            ];
        }

        return [
            'status' => 'on_hold',
            'on_hold_expire_duration' => $spec->holdDays * 86400,
            'on_hold_timeout' => CarbonImmutable::now()->addDays(self::HOLD_TIMEOUT_DAYS)->toIso8601String(),
        ];
    }

    /** The panel reports the held duration in seconds; the app thinks in whole days. */
    private static function holdDaysFromSeconds(mixed $seconds): ?int
    {
        if (! is_numeric($seconds) || (int) $seconds <= 0) {
            return null;
        }

        return max(1, (int) round((int) $seconds / 86400));
    }

    /** More WireGuard profiles than this per account is a panel misconfiguration, not a customer's devices. */
    private const MAX_WIREGUARD_FILES = 20;

    /** Largest single .conf accepted out of the archive — a real one is a few hundred bytes. */
    private const MAX_WIREGUARD_BYTES = 16384;

    /**
     * The WireGuard profiles for an account, as `.conf` files — the one thing the official app opens.
     *
     * PasarGuard does hand out WireGuard as a `wireguard://` link inside `/links`, which toResult()
     * already collects, and v2rayNG, Hiddify and NekoBox import that. The official WireGuard app does
     * not: it takes a `.conf` or a QR of one, and a customer who installed the app WireGuard's own site
     * points to was left with a subscription link and a URI it cannot read.
     *
     * The panel serves the profiles as a ZIP — one `.conf` per host — from
     * `GET /api/user/{id}/subscription/wireguard`, the ADMIN route by numeric id. The admin route and
     * not `/sub/{token}/wireguard`, because the public one is gated by the panel's per-format
     * `manual_sub_request` switch and by HWID registration, either of which turns the bot's own
     * delivery into a 406 or a device the customer never registered.
     *
     * Empty — and no second request — for every account without a WireGuard key, which is every
     * account on a panel with no `wg` core: the panel mints a key only for a user whose group reaches
     * a WireGuard interface.
     *
     * @return list<ConfigFile>
     */
    public function configFiles(string $externalId): array
    {
        try {
            $u = $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->get($p)), 'getAccount') ?? [];
        } catch (Throwable) {
            return [];
        }

        $id = (int) ($u['id'] ?? 0);
        if ($id <= 0 || trim((string) ($u['proxy_settings']['wireguard']['private_key'] ?? '')) === '') {
            return [];
        }

        try {
            $res = $this->api()->timeout(15)->get("/api/user/{$id}/subscription/wireguard");
        } catch (Throwable) {
            return [];
        }

        return $res->successful() ? self::wireguardConfs($res->body()) : [];
    }

    /**
     * The `.conf` entries of the panel's archive, each renamed to something the app accepts.
     *
     * The archive names each file after the host's remark — «آلمان 🇩🇪.conf» — and the official app
     * takes a tunnel's name from the file name, allowing only `[A-Za-z0-9_=+.-]`, at most fifteen
     * characters. A Persian remark is refused outright on import. So the file is renamed to a safe
     * `wg-1.conf`-style name, and the remark the seller wrote goes on the caption instead.
     *
     * @return list<ConfigFile>
     */
    public static function wireguardConfs(string $zipBytes): array
    {
        if ($zipBytes === '' || ! class_exists(\ZipArchive::class)) {
            return [];
        }

        $path = tempnam(sys_get_temp_dir(), 'pgwg');
        if ($path === false) {
            return [];
        }

        $files = [];

        try {
            file_put_contents($path, $zipBytes);
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                return [];
            }

            $used = [];
            for ($i = 0; $i < $zip->numFiles && count($files) < self::MAX_WIREGUARD_FILES; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $stat = $zip->statIndex($i);
                if (! str_ends_with(strtolower($name), '.conf') || ($stat['size'] ?? 0) > self::MAX_WIREGUARD_BYTES) {
                    continue;
                }

                $contents = (string) $zip->getFromIndex($i);
                if (! str_contains($contents, '[Interface]') || ! str_contains($contents, '[Peer]')) {
                    continue;
                }

                $remark = trim(str_replace('_', ' ', pathinfo(basename($name), PATHINFO_FILENAME)));
                $filename = self::wireguardFilename($remark, count($files) + 1, $used);
                $used[$filename] = true;

                $files[] = new ConfigFile(
                    filename: $filename,
                    contents: $contents,
                    label: 'WireGuard'.($remark !== '' ? ' — '.$remark : ''),
                    protocol: 'wireguard',
                );
            }
            $zip->close();
        } catch (Throwable) {
            return $files;
        } finally {
            @unlink($path);
        }

        return $files;
    }

    /**
     * A file name the WireGuard app will import: `[A-Za-z0-9_=+.-]{1,15}` before `.conf`.
     *
     * The ASCII part of the remark when it has one («Germany-1»), else `wg-{n}`; never a name
     * already given to another file in the same delivery.
     *
     * @param  array<string, true>  $used
     */
    private static function wireguardFilename(string $remark, int $n, array $used): string
    {
        $ascii = trim((string) preg_replace('/[^A-Za-z0-9_=+.-]+/', '-', $remark), '-.');
        $base = $ascii !== '' ? substr($ascii, 0, 15) : 'wg-'.$n;

        $candidate = $base.'.conf';
        for ($k = 2; isset($used[$candidate]); $k++) {
            $candidate = substr($base, 0, 15 - strlen('-'.$k)).'-'.$k.'.conf';
        }

        return $candidate;
    }

    /**
     * Where a new user's subscription link will point: the bot's admin's own `sub_domain` when it
     * has one — PasarGuard puts that before the panel-wide `subscription.url_prefix` — else the
     * panel's prefix (readable only with settings access), else null (the panel's own address).
     *
     * @return array{domain: ?string, admin: string, from_admin: bool, overridden: bool, panel_prefix: ?string}
     */
    public function subscriptionOrigin(): array
    {
        $me = (array) $this->ok($this->api()->get('/api/admin'), 'subscriptionOrigin');
        $own = trim((string) ($me['sub_domain'] ?? ''));

        $prefix = null;
        $settings = $this->api()->get('/api/settings');
        if ($settings->successful()) {
            $prefix = trim((string) ($settings->json('subscription.url_prefix') ?? '')) ?: null;
        }

        return [
            'domain' => $own !== '' ? $own : $prefix,
            'admin' => (string) ($me['username'] ?? ''),
            'from_admin' => $own !== '',
            'overridden' => $own !== '' && $prefix !== null && rtrim($own, '/') !== rtrim($prefix, '/'),
            'panel_prefix' => $prefix,
        ];
    }

    /**
     * The device cap, as PasarGuard has one: `hwid_limit`, the number of devices that may use the
     * subscription. A number sets it, null clears it (no limit), and an update that leaves the field
     * out keeps it — all three checked live on 5.4.1.
     *
     * Not a concurrent-connection cap like 3x-ui's `limitIp`: PasarGuard counts the devices that
     * fetch the subscription with an HWID, so it bites when HWID is on in the panel's settings (or
     * the admin's role) and the customer's app sends one. A shop sold «تک‌کاربره» plans on it and the
     * bot sent nothing at all, so every one of them was unlimited.
     */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        // Through request() like every other per-user write: the bare `/api/user/{name}` it used is
        // the deprecated shortcut upstream means to hand to numeric ids (see userPath()).
        $write = fn (): Response => $this->request($externalId, '', fn (string $p) => $this->api()->put($p, [
            'hwid_limit' => $ipLimit > 0 ? $ipLimit : null,
        ]));
        $res = $write();

        // A cap under the number of devices already registered is refused, and with it a renewal the
        // customer paid for. Their devices are forgotten instead: each registers again by itself the
        // next time its app reads the subscription, up to the new cap.
        if ($res->status() === 400 && str_contains($this->detail($res), 'Cannot lower HWID limit')) {
            $id = $this->getAccount($externalId)->raw['id'] ?? null;
            if (is_numeric($id) && $this->api()->post('/api/user/'.(int) $id.'/hwids/reset')->successful()) {
                $res = $write();
            }
        }
        $this->ok($res, 'setIpLimit');

        return $this->getAccount($externalId);
    }

    /**
     * The user's `next_plan` — «رزرو تمدید».
     *
     * Verified upstream (PasarGuard/panel, v5.6.0): `NextPlanModel` is
     * `{user_template_id?, data_limit?: int bytes, expire?: int SECONDS, add_remaining_traffic: bool}`
     * on `UserModify.next_plan`; `PUT /api/user/{u}` with the key present stores it (crud/user.py
     * modify_user: «"next_plan" in modify.model_fields_set» → replace, or delete when null).
     * `review_users.py` activates it when the user becomes `expired` OR `limited` — never before — via
     * `reset_user_by_next`: data_limit = next.data_limit (+ remaining volume when add_remaining_traffic),
     * expire = now + next.expire seconds, usage zeroed, status active. A non-owner admin whose role has
     * `features.can_use_next_plan = false` is refused with 403 («Next plan is not allowed for your role»);
     * PasarGuard has no `fire_on_either` (that is Marzban's) — it always fires on either ending.
     */
    public function reserveNextPlan(string $externalId, ?float $dataLimitGb, int $expireSeconds, bool $addRemaining): void
    {
        $bytes = ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0;
        $plan = [
            'user_template_id' => null,
            'data_limit' => $bytes,
            'expire' => $expireSeconds,
            'add_remaining_traffic' => $addRemaining,
        ];

        $stored = fn (?array $u): bool => is_array($np = $u['next_plan'] ?? null)
            && (int) ($np['data_limit'] ?? -1) === $bytes
            && (int) ($np['expire'] ?? -1) === $expireSeconds
            && (bool) ($np['add_remaining_traffic'] ?? false) === $addRemaining;

        $failure = null;
        try {
            $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, ['next_plan' => $plan])), 'reserveNextPlan');
        } catch (Throwable $e) {
            // A lost answer is not a refusal: the panel may have stored it. Judged by what it holds.
            $failure = $e;
        }

        $u = null;
        try {
            $u = $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->get($p)), 'getAccount');
        } catch (Throwable $e) {
            $failure ??= $e;
        }

        if (! $stored(is_array($u) ? $u : null)) {
            throw $failure ?? new RuntimeException('PasarGuard accepted the update but holds no next_plan for ['.$externalId.'] — this panel version does not support it.');
        }
    }

    public function clearNextPlan(string $externalId): void
    {
        $this->ok($this->request($externalId, '', fn (string $p) => $this->api()->put($p, ['next_plan' => null])), 'clearNextPlan');
    }

    private function toResult(array $u, bool $withLinks = true): AccountResult
    {
        $limit = (int) ($u['data_limit'] ?? 0);
        // Newer PasarGuard builds return `expire` as an ISO-8601 string rather than unix seconds;
        // parseExpiry() handles both and refuses anything that resolves to the epoch.
        $expire = $this->parseExpiry($u['expire'] ?? null);

        // Marzban returns the per-config URIs inline as `links`; PasarGuard v5 does NOT — the user
        // object carries only `proxy_settings` (the credentials) and a `subscription_url`. So the
        // inline value is honoured when present and otherwise fetched from the subscription
        // endpoint. Without this every PasarGuard account was stored with configs = [], which meant
        // no configs delivered in `configs`/`both` mode and an empty list in the mini-app — and,
        // when the panel's own sub service is off, nothing deliverable to the customer at all.
        $links = $u['links'] ?? null;
        $links = (is_array($links) && $links !== []) ? $links : ($withLinks ? $this->configLinks($u) : []);

        return new AccountResult(
            externalId: $u['username'] ?? '',
            subscriptionUrl: $this->absoluteSubUrl($u['subscription_url'] ?? null),
            configs: $links,
            usedTrafficBytes: (int) ($u['used_traffic'] ?? 0),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            expiresAt: $expire,
            status: $u['status'] ?? 'active',
            // Paused before its first connection is still not started: read as started, the row lost
            // its hold and a later renewal took it for a service that never ends.
            notStarted: self::isHeld($u) || ($u['status'] ?? null) === 'on_hold',
            holdDays: self::holdDaysFromSeconds($u['on_hold_expire_duration'] ?? null),
            // The groups this user belongs to — PasarGuard's spelling of «which locations».
            locationRefs: AccountResult::refsFrom($u['group_ids'] ?? null),
            // null when the panel holds none, so a sync keeps the bot's own number rather than
            // reading «no field» as «unlimited».
            ipLimit: isset($u['hwid_limit']) ? (int) $u['hwid_limit'] : null,
            raw: $u,
        );
    }

    /**
     * The per-config URIs: the public subscription first, then the admin's own route.
     *
     * The public one refuses us on a panel whose HWID is forced (403 «HWID header required») or whose
     * manual `links` format is off (406), and may sit on a domain only customers can reach. The admin
     * route, `GET /api/user/{id}/subscription/links`, is gated by none of these — configFiles() already
     * reads WireGuard through it. Asked only when the public one gave nothing.
     *
     * @return list<string>
     */
    private function configLinks(array $u): array
    {
        $links = $this->subLinks($u['subscription_url'] ?? null);
        $id = (int) ($u['id'] ?? 0);
        if ($links !== [] || $id <= 0) {
            return $links;
        }

        try {
            return self::linksFrom($this->api()->timeout(10)->get("/api/user/{$id}/subscription/links"));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The per-config URIs from the panel's own subscription endpoint (`{sub}/links`), which
     * returns them either as a JSON array or as a newline-separated list depending on build.
     *
     * Best-effort by design: this is an ENRICHMENT of an account read that has already succeeded,
     * so a slow or unhappy subscription service must degrade to "no individual configs" (the
     * subscription_url still works) rather than fail a provision or abort a sync pass.
     *
     * An empty result is also the honest answer when the panel has no HOSTS defined — links are
     * generated per host, so a panel with inbounds but no hosts hands out nothing, to us and to
     * its own subscription URL alike.
     *
     * @return list<string>
     */
    private function subLinks(?string $subPath): array
    {
        $url = $this->absoluteSubUrl($subPath);
        if (! $url) {
            return [];
        }

        try {
            return self::linksFrom($this->client()->timeout(10)->get(rtrim($url, '/').'/links'));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private static function linksFrom(Response $res): array
    {
        if (! $res->successful()) {
            return [];
        }

        $json = $res->json();
        $items = is_array($json) ? $json : preg_split('/\R+/', trim($res->body()), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            array_map(fn ($l) => is_string($l) ? trim($l) : '', $items ?: []),
            fn (string $l) => $l !== '' && str_contains($l, '://'),
        ));
    }

    /**
     * What a 403 is asking the seller to change — because PasarGuard sends two very different ones.
     *
     * A 403 is not a credentials problem and must not be read as one. Usually the panel is saying
     * this ADMIN lacks a permission — «Permission denied: groups.read» — and a seller shown only that
     * sentence goes looking at the password.
     *
     * «Admin is limited — write actions blocked» is the other one, and calling it a permission sent
     * a seller looking for a permission that was already granted. It is the admin's OWN traffic
     * quota: PasarGuard gives each admin a data limit across all the users they create, and once it
     * is spent the admin turns `limited` and every write — create, extend, revoke — is refused while
     * reads keep working. Nothing in this bot or its credentials can fix it; the panel's owner raises
     * that admin's limit or resets its usage.
     */
    private static function forbiddenHint(int $status, string $detail): string
    {
        if ($status !== 403) {
            return '';
        }

        if (preg_match('/admin is limited/i', $detail) === 1) {
            return ". This is the panel admin's own TRAFFIC QUOTA (the admin is «limited»), not a password "
                .'or a permission — every write is blocked until the panel owner raises this admin\'s data '
                .'limit or resets its usage.';
        }

        // The role's own switches, not permissions — and each is one checkbox in the panel's role form.
        if (preg_match('/manual user create|reset strategy is not allowed|next plan is not allowed/i', $detail) === 1) {
            return ". This is a restriction on the panel admin's ROLE (template-only, reset strategy or next plan), "
                .'not a password — the panel owner has to lift it in that role, or give the bot another admin.';
        }

        return '. This is a PERMISSION on the panel admin, not a wrong password — grant that '
            .'permission to the admin this panel is configured with, or use one that has it.';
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

        return self::briefBody($res->body());
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            $detail = $this->detail($res);

            throw new PanelRequestFailed(sprintf(
                'PasarGuard %s failed (HTTP %d): %s%s',
                $op,
                $res->status(),
                $detail,
                self::forbiddenHint($res->status(), $detail),
            ), $res->status());
        }

        return $res->json();
    }
}
