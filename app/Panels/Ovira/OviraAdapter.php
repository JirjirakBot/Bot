<?php

namespace App\Panels\Ovira;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\NodeInfo;
use App\Panels\Data\PanelHealth;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Ovira — a closed-source multi-protocol VPN panel (OpenVPN, WireGuard/AmneziaWG, OpenConnect, IKEv2,
 * L2TP/IPsec, Xray proxies, MTProto, Smart DNS) with groups, nodes and reseller accounts.
 *
 * Source of truth: Ovira's public documentation and its OpenAPI 3.1 document (`openapi.json`, panel
 * version 0.9.9-beta.6; docs «API → A shop bot», «API tokens», «Clients», «Groups», «Inbounds»,
 * «Nodes»). The panel's binaries are proprietary and were NOT run — this adapter has never talked to a
 * live Ovira; tests/Feature/OviraPanelTest.php simulates the documented routes and answers.
 *
 * What the documents say, and what each call here relies on:
 *
 *  1. **Auth is a bearer API token** (`Authorization: Bearer ovk_…`, made on Settings → API). It acts as
 *     the account that made it with only the permissions ticked, never more. A reseller token reaches
 *     only the reseller's own clients. Allowed IPs / expiry are enforced by the panel.
 *  2. **The base address is the panel origin + its SECRET base path**, and the API lives under `…/api`.
 *     Settings → API shows «API base URL» already ending in `/api`; a seller may paste either form, so
 *     apiBase() adds `/api` only when it is missing.
 *  3. **A client is addressed by its numeric `id`**, stored as the account's external id. The `name` is
 *     also the VPN user name: 2-48 ASCII letters/digits/`.-_@`, starting alphanumeric, unique across the
 *     whole panel (so labels are normalised and a clash is resolved the way every adapter does).
 *  4. **Traffic is BYTES, times are Unix seconds, `0` = unlimited / never.** The panel labels
 *     `1024**3` bytes «GB», which is this app's convention too (2^30).
 *  5. **Delayed start is native**: `expireAfterDays` counts from the first connection (`pending` is true
 *     until then); `expireAt` fixes the end now.
 *  6. **The sellable «location» is a GROUP** (`groups`: a group gives its inbounds) **or a single INBOUND**
 *     (`instances`). A reseller must name at least one of them. Refs are `g:<id>` / `i:<id>`; a bare
 *     number is a group.
 *  7. **Actions**: `enable`, `disable`, `reset`, `extend` (relative days/bytes, optional resetUsage),
 *     `rotate-sub`. A change of an ABSOLUTE value (new end date, new data cap, device cap, reset cycle)
 *     is a PUT of the whole client, so it is read, changed, and written back whole.
 *  8. **Status is derived by the panel** (`active|limited|expired|disabled`); there is no auto-disable to
 *     undo, so a renewal that moves the date/cap back inside the limits makes the client active again.
 *  9. **The panel ships no per-client config files for the bot**: the subscription page (`subUrl`) serves
 *     every protocol, so configs stay empty and the customer gets the link (and its QR).
 *
 * Errors are `{error, code?, field?, params?}`; see OviraErrors for the Persian sentence of each.
 */
class OviraAdapter extends AbstractPanelAdapter implements ListsNodes
{
    /** The panel labels 1024^3 bytes «GB» — the same as the bot's own conversion. */
    private const GB = 1073741824;

    /** The most clients the list returns per page (docs: 1-500). */
    private const PAGE_SIZE = 500;

    /** Below this many ids a bulk read asks per account instead of paging the whole client list. */
    private const PER_ACCOUNT_THRESHOLD = 10;

    /** Runaway guard for any paged read inside a queue worker. */
    private const MAX_PAGES = 200;

    private const MAX_NAME = 48;

    private const MAX_DAYS = 3650;

    /**
     * The largest traffic cap ever written: 2^60 bytes (about a billion GB). The panel stores signed 64-bit numbers and
     * `extend` ADDS to the cap without a bounds check — live (2.4.0) a cap of 2^63-1 plus any bytes came back as -2 — so
     * nothing here sends a number whose sum could wrap, and a float too big for an int is never cast.
     */
    private const MAX_BYTES = 1152921504606846976;

    private const MAX_DEVICES = 1000;

    /** `note` is at most 500 UTF-8 BYTES. */
    private const NOTE_BYTES = 500;

    /** The bot's reset keys → Ovira's `resetStrategy` values. */
    private const RESET = ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly'];

    /** Every cycle a client can already be on (the panel has more than the bot has keys for) — a PUT must carry it back. */
    private const KNOWN_CYCLES = ['daily', 'weekly', 'monthly', 'yearly', 'every_n_days', 'jalali_monthly', 'jalali_yearly'];

    /** What a sale cannot happen without — a token missing one of these is refused at the door, not at the first order. */
    private const NEEDED_PERMS = ['clients.view', 'clients.create', 'clients.edit'];

    /** What only part of the shop needs (renewals that refill, locations): reported as a gap, never a refusal. */
    private const WANTED_PERMS = ['clients.reset', 'groups.view', 'inbounds.view'];

    /**
     * How long a refused address (Allowed IPs) is answered from memory (see door()): short, because the seller fixes it
     * in the panel and keeps the same token.
     */
    private const REFUSED_PAUSE = 60;

    /** …and a dead, revoked or expired token: only a NEW token helps, and that is a new key, so the wait can be long. */
    private const DEAD_TOKEN_PAUSE = 300;

    /** The longest the panel's own «try again in N seconds» is believed. */
    private const LOCKOUT_PAUSE_MAX = 900;

    protected function api(): PendingRequest
    {
        return $this->client()->baseUrl($this->apiBase())->withToken((string) $this->panel->token)->withMiddleware($this->door());
    }

    /**
     * The panel locks an address for about ten minutes after a handful of FAILED requests (a dead or revoked
     * token, an address outside Allowed IPs), and then answers 429 to everything, valid token or not. Nothing in
     * this app is allowed to be the one that keeps knocking: the sync asks every ten minutes for up to 500
     * accounts, health every five, and a paid order's job retries — against a token that stopped working, each
     * of those is another failed request.
     *
     * So the first refusal that is about the token or the address (401, 403 token_*, 429) is remembered for this
     * panel+token, and for the pause that follows every call is answered from that memory with the very same
     * refusal — no request leaves the server. A 429 is remembered for the time the panel itself named; the rest
     * for a minute, long enough that a loop never reaches the lockout threshold and short enough that a seller
     * who has just fixed the Allowed IPs is not kept waiting. A NEW token is a new key, so editing the token
     * clears it at once.
     */
    private function door(): callable
    {
        return function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $shut = Cache::get($this->doorKey());
                if (is_array($shut) && (int) ($shut['until'] ?? 0) > time() && isset($shut['status'], $shut['body'])) {
                    $body = json_decode((string) $shut['body'], true);
                    if ((int) $shut['status'] === 429 && is_array($body)) {
                        $body['retryAfter'] = max(1, (int) $shut['until'] - time());
                        $shut['body'] = json_encode($body);
                    }

                    return Create::promiseFor(new Psr7Response((int) $shut['status'], ['Content-Type' => 'application/json'], (string) $shut['body']));
                }

                return $handler($request, $options)->then(function (ResponseInterface $response) {
                    $this->rememberRefusal($response);

                    return $response;
                });
            };
        };
    }

    private function doorKey(): string
    {
        return 'ovira:door:'.(int) $this->panel->id.':'.substr(sha1((string) $this->panel->token.'|'.$this->apiBase()), 0, 20);
    }

    private function rememberRefusal(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if (! in_array($status, [401, 403, 429], true)) {
            return;
        }
        $body = (string) $response->getBody();
        if ($response->getBody()->isSeekable()) {
            $response->getBody()->rewind();
        }
        $json = json_decode($body, true);
        $json = is_array($json) ? $json : [];
        $code = is_string($json['code'] ?? null) ? $json['code'] : null;

        if ($status === 403 && ! in_array($code, ['token_ip', 'token_invalid', 'token_expired'], true)) {
            return;   // a missing permission or a blocked account: about the request, not the door
        }
        $pause = match (true) {
            $status === 429 => min(self::LOCKOUT_PAUSE_MAX, max(30, (int) ($json['retryAfter'] ?? 600))),
            $code === 'token_ip' => self::REFUSED_PAUSE,
            default => self::DEAD_TOKEN_PAUSE,
        };

        Cache::put($this->doorKey(), ['until' => time() + $pause, 'status' => $status, 'body' => $body], $pause);
    }

    /** `<panel>/<secret-path>/api`, whichever of the two forms the seller saved. */
    private function apiBase(): string
    {
        $base = rtrim(trim((string) $this->panel->base_url), '/');

        return preg_match('~/api$~i', $base) === 1 ? $base : $base.'/api';
    }

    public function supportsDelayedStart(): bool
    {
        return true;
    }

    /**
     * Ovira's own cycles (2.4.0, verified live): none, daily, weekly, monthly, yearly (plus every_n_days and the Jalali ones, which the bot has no key for).
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return array_keys(self::RESET);
    }

    /**
     * The subscription link is public and served from the panel's ORIGIN (its own «Subscription path»),
     * never under the secret base path the API lives behind — so a relative one is joined to the origin.
     */
    protected function absoluteSubUrl(?string $sub): ?string
    {
        if ($sub === null || $sub === '') {
            return null;
        }
        if (str_starts_with($sub, 'http')) {
            return $sub;
        }
        $p = parse_url(rtrim((string) $this->panel->base_url, '/'));
        $origin = isset($p['scheme'], $p['host']) ? $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '') : rtrim((string) $this->panel->base_url, '/');

        return $origin.'/'.ltrim($sub, '/');
    }

    /**
     * Reachable means «this token can drive the panel»: `auth/me` answers for any valid token (it needs no
     * permission) and says whether the account behind it may work. A reseller that is switched off, expired
     * or out of traffic cannot create or renew, so the panel is reported as not usable — with the panel's
     * own `account_blocked` key, which the seller reads in Persian. The version comes from the public
     * `meta` route and is optional.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/auth/me');
            $latency = (int) (microtime(true) * 1000) - $start;

            if (! $res->successful()) {
                return new PanelHealth(reachable: false, latencyMs: $latency, error: $this->failure($res, 'health')->getMessage());
            }
            $me = $res->json();
            if (! is_array($me)) {
                return new PanelHealth(reachable: false, latencyMs: $latency, error: 'Ovira health failed: the address did not answer like an Ovira API (add the secret base path, and no page after it).');
            }

            $lacking = $this->lackingPerms($me, self::NEEDED_PERMS);
            if ($lacking !== []) {
                return new PanelHealth(
                    reachable: false,
                    latencyMs: $latency,
                    error: 'Ovira health failed (HTTP 403) [token_perms]: this API token has no '.implode(', ', $lacking).' (missing='.implode(',', $lacking).')',
                );
            }

            $state = is_array($me['account'] ?? null) ? ($me['account']['state'] ?? null) : null;
            if (is_string($state) && $state !== '' && $state !== 'active') {
                return new PanelHealth(
                    reachable: false,
                    latencyMs: $latency,
                    error: "Ovira health failed (HTTP 403) [account_blocked]: the account behind this token cannot create or renew clients (reason={$state})",
                );
            }

            $version = null;
            try {
                $meta = $this->api()->get('/meta');
                $v = $meta->successful() ? $meta->json('version') : null;
                $version = is_string($v) && $v !== '' ? $v : null;
            } catch (Throwable) {
                // optional
            }

            return new PanelHealth(reachable: true, version: $version, latencyMs: $latency);
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /** @var list<string>|null */
    private ?array $gaps = null;

    /**
     * The permissions the token does not carry (`auth/me` lists every key as none|own|all), in the panel's own names.
     * Read once per adapter; an unreadable answer is «no gaps known», never a guess.
     *
     * @return list<string>
     */
    public function permissionGaps(): array
    {
        if ($this->gaps !== null) {
            return $this->gaps;
        }

        try {
            $res = $this->api()->get('/auth/me');

            return $this->gaps = $res->successful() ? $this->lackingPerms($res->json(), array_merge(self::NEEDED_PERMS, self::WANTED_PERMS)) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function lackingPerms(mixed $me, array $keys): array
    {
        $perms = is_array($me) ? ($me['perms'] ?? null) : null;
        if (! is_array($perms)) {
            return [];
        }

        return array_values(array_filter($keys, fn (string $k) => array_key_exists($k, $perms) && in_array($perms[$k], ['none', '', null, false], true)));
    }

    /**
     * Groups first, then single inbounds — both are things a client can be put on.
     *
     * A token may hold `groups.view` and not `inbounds.view` (or the reverse): the refusal of one is
     * only a smaller list. Both refused is «cannot read» — thrown, never an empty panel — so the sync
     * does not conclude that every location is gone.
     *
     * @return list<LocationInfo>
     */
    public function listLocations(): array
    {
        $out = [];
        $refused = [];
        $answered = false;

        try {
            $body = $this->ok($this->api()->get('/groups'), 'listLocations');
            $answered = true;
            foreach ($this->rows($body) as $g) {
                $id = $this->intId($g['id'] ?? null);
                if ($id === null) {
                    continue;
                }
                // A group with no inbound and no «all inbounds» gives its members nothing to connect to.
                $instances = $g['instances'] ?? null;
                if (($g['allServers'] ?? false) !== true && is_array($instances) && $instances === []) {
                    continue;
                }
                $out[] = new LocationInfo(
                    ref: 'g:'.$id,
                    name: $this->label($g['name'] ?? null, 'group-'.$id),
                    // The subscription page carries every protocol the group's inbounds speak.
                    protocol: 'mixed',
                    enabled: ($g['disabled'] ?? false) !== true,
                    raw: ['kind' => 'group'] + $g,
                );
            }
        } catch (OviraRequestFailed $e) {
            if (! in_array($e->status, [401, 403, 404], true) || in_array($e->errorCode, ['token_invalid', 'token_expired', 'token_ip', 'account_blocked', 'wrong_path'], true)) {
                throw $e;
            }
            $refused[] = $e;
        }

        try {
            $body = $this->ok($this->api()->get('/instances/brief'), 'listLocations');
            $answered = true;
            foreach ($this->rows($body) as $i) {
                $id = $this->intId($i['id'] ?? null);
                // A deployment of a multi-node inbound belongs to its parent, which is listed itself.
                if ($id === null || ! empty($i['parentId'])) {
                    continue;
                }
                $kind = is_string($i['kind'] ?? null) ? strtolower($i['kind']) : '';
                $out[] = new LocationInfo(
                    ref: 'i:'.$id,
                    name: $this->label($i['displayName'] ?? $i['name'] ?? null, 'inbound-'.$id).($kind !== '' ? " ({$kind})" : ''),
                    protocol: 'mixed',
                    // An inbound on no node (nodeId -1) serves nobody yet.
                    enabled: ($i['enabled'] ?? true) !== false && (int) ($i['nodeId'] ?? 0) >= 0,
                    raw: ['kind' => 'inbound'] + $i,
                );
            }
        } catch (OviraRequestFailed $e) {
            if (! in_array($e->status, [401, 403, 404], true) || in_array($e->errorCode, ['token_invalid', 'token_expired', 'token_ip', 'account_blocked', 'wrong_path'], true)) {
                throw $e;
            }
            $refused[] = $e;
        }

        if (! $answered && $refused !== []) {
            throw $refused[0];
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: a retried job must reuse its own client rather than fail a paid order.
        $first = $this->safeName($spec->label);
        if ($existing = $this->adopt($spec, $first, $this->tryFindByName($first))) {
            return $existing;
        }

        $payload = $this->createPayload($spec);

        return $this->createUnderFreeName(
            $spec->label,
            function (string $label) use ($payload, $spec) {
                $name = $this->safeName($label);
                $created = $this->postCreate(['name' => $name] + $payload, $spec, $name);
                $id = $this->intId(is_array($created) ? ($created['id'] ?? null) : null);
                if ($id === null) {
                    throw new RuntimeException("Ovira createAccount: panel #{$this->panel->id} returned no client id.");
                }

                return $this->getAccount((string) $id);
            },
            fn (string $label) => $this->tryFindByName($this->safeName($label)),
            fn (string $label, AccountResult $found) => $this->owns($spec, $label, $found),
        );
    }

    /**
     * POST /clients, with the two refusals a retry can resolve.
     *
     *  · A taken name is reported as such (HTTP 409 «already exists») only after the name is actually
     *    found on the panel — Ovira says 400 for it and its wording is not a contract, so the decision is
     *    the field plus a lookup, which createUnderFreeName() then steps over or adopts.
     *  · A device cap the plan never set, refused by a reseller whose account demands one (`field:
     *    maxDevices`): sent again once with the account's own cap. A cap the plan DID set is the seller's
     *    decision and stays a refusal.
     *
     * @param  array<string,mixed>  $payload
     */
    private function postCreate(array $payload, AccountSpec $spec, string $name): mixed
    {
        try {
            return $this->ok($this->api()->post('/clients', $payload), 'createAccount');
        } catch (OviraRequestFailed $e) {
            if ($e->field === 'name' && in_array($e->status, [400, 409], true) && $this->tryFindByName($name) !== null) {
                throw new OviraRequestFailed(
                    "Ovira createAccount failed (HTTP 409) [field_name]: a client named «{$name}» already exists",
                    409,
                    null,
                    'name',
                );
            }
            if ($e->field === 'maxDevices' && $spec->ipLimit === null && ($cap = $this->deviceCap()) > 0) {
                return $this->ok($this->api()->post('/clients', $payload + ['maxDevices' => $cap]), 'createAccount');
            }

            throw $e;
        }
    }

    /** The account's own per-client device cap (`auth/me` → limits.maxDevices); 0 = none or unknown. */
    private function deviceCap(): int
    {
        try {
            $res = $this->api()->get('/auth/me');

            return $res->successful() ? max(0, (int) $res->json('limits.maxDevices')) : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * The client this order already made, or null — the pre-check's answer. `claim` is asked with the
     * panel's own id (what an earlier attempt's account row holds) and with the name (what the order's
     * tracking number sits in, via the client's note).
     */
    private function adopt(AccountSpec $spec, string $name, ?AccountResult $existing): ?AccountResult
    {
        return $existing !== null && $this->owns($spec, $name, $existing) ? $existing : null;
    }

    private function owns(AccountSpec $spec, string $name, AccountResult $found): bool
    {
        $claim = $spec->claim;

        return $claim !== null && ($claim($found->externalId, $found) || $claim($name, $found));
    }

    /** @return array<string,mixed> */
    private function createPayload(AccountSpec $spec): array
    {
        $payload = [
            'enabled' => true,
            'trafficLimit' => $this->bytesOf($spec->dataLimitGb),
            'note' => $this->note($spec->note),
        ];

        if ($spec->isHeld()) {
            // «شروع پس از اولین استفاده»: the length counts from the client's first connection.
            $payload['expireAfterDays'] = min(self::MAX_DAYS, max(1, (int) $spec->holdDays));
        } elseif ($spec->expiresAt !== null) {
            $payload['expireAt'] = $spec->expiresAt->getTimestamp();
        }

        // Zero is a decision («no cap») and stating it beats relying on a default; null — a plan never
        // asked the question — is left out so an account with a mandatory cap can fall back to it.
        if ($spec->ipLimit !== null) {
            $payload['maxDevices'] = max(0, min(self::MAX_DEVICES, $spec->ipLimit));
        }

        if (($cycle = $this->resetValue($spec, self::RESET)) !== null) {
            $payload['resetStrategy'] = $cycle;
        }

        [$groups, $instances] = $this->placement($spec);
        if ($groups !== []) {
            $payload['groups'] = $groups;
        }
        if ($instances !== []) {
            $payload['instances'] = $instances;
        }

        return $payload;
    }

    /**
     * Which groups and inbounds the client is put on.
     *
     * The order's own location always; a plan that fans out («همهٔ لوکیشن‌های پلن / پنل») adds the refs the
     * seller sells on — never for a pinned account (a free test, an emergency config), which stays on
     * its one location. A ref the panel cannot place («auto», an empty one) adds nothing: an owner token
     * then gives the client every inbound it is entitled to, and a reseller is told to name one.
     *
     * @return array{0: list<int>, 1: list<int>} group ids, inbound ids
     */
    private function placement(AccountSpec $spec): array
    {
        $refs = [];
        if (trim((string) $spec->locationRef) !== '') {
            $refs[] = trim((string) $spec->locationRef);
        }
        if (($spec->meta['all_inbounds'] ?? false) && ! ($spec->meta['pin_location'] ?? false)) {
            foreach ((array) ($spec->meta['inbound_refs'] ?? []) as $ref) {
                if (is_scalar($ref) && trim((string) $ref) !== '') {
                    $refs[] = trim((string) $ref);
                }
            }
        }

        $groups = [];
        $instances = [];
        foreach (array_unique($refs) as $ref) {
            $parsed = self::parseRef($ref);
            if ($parsed === null) {
                continue;
            }
            [$kind, $id] = $parsed;
            if ($kind === 'g' && ! in_array($id, $groups, true)) {
                $groups[] = $id;
            }
            if ($kind === 'i' && ! in_array($id, $instances, true)) {
                $instances[] = $id;
            }
        }

        return [$groups, $instances];
    }

    /**
     * «g:3» / «i:12» / «3» → ['g'|'i', id]; anything else (auto, empty) → null.
     *
     * @return array{0:'g'|'i', 1:int}|null
     */
    public static function parseRef(string $ref): ?array
    {
        if (preg_match('/^(?:(g|i)\s*:\s*)?(\d+)$/i', trim($ref), $m) !== 1 || (int) $m[2] < 1) {
            return null;
        }

        return [strtolower($m[1]) === 'i' ? 'i' : 'g', (int) $m[2]];
    }

    /**
     * A label Ovira's name rule takes: 2-48 ASCII letters, digits, `.`, `-`, `_`, `@`, starting with a
     * letter or digit. Anything else is transliterated or turned into `_`; a name that ends up too short
     * or empty gets a stable tail from the label itself, so the same label always maps to the same name
     * (which is what lets a retry find its own client).
     */
    public function safeName(string $label): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9._@-]+/', '_', Str::ascii($label));
        $name = ltrim($name, '._@-');
        $name = substr($name, 0, self::MAX_NAME);

        if ($name === '') {
            return 'c'.substr(md5($label), 0, 8);
        }
        if (strlen($name) < 2) {
            return $name.substr(md5($label), 0, 2);
        }

        return $name;
    }

    /** The note, cut to Ovira's 500 UTF-8 BYTES at a character boundary. */
    private function note(?string $note): string
    {
        return mb_strcut(trim((string) $note), 0, self::NOTE_BYTES, 'UTF-8');
    }

    /** Gigabytes → bytes for the panel: 0 stays «unlimited», anything else is exact and never beyond MAX_BYTES. */
    private function bytesOf(?float $gb): int
    {
        if ($gb === null || is_nan($gb) || $gb <= 0) {
            return 0;
        }
        if ($gb >= self::MAX_BYTES / self::GB) {
            return self::MAX_BYTES;
        }

        return (int) round($gb * self::GB);
    }

    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($this->readClient($externalId));
    }

    /**
     * The path segment for an account: its numeric id. An account that came in through the Mirza / WizWiz importer
     * (or was typed by hand) holds the client's NAME as its external id — the panel answers `invalid id` for that — so a
     * non-numeric id is resolved to the client of that name once per adapter. A name that cannot be found stays as
     * it is and gets the panel's own refusal. (A client whose name is all digits cannot be told from an id.)
     */
    private function cid(string $externalId): string
    {
        if ($externalId === '' || ctype_digit($externalId)) {
            return rawurlencode($externalId);
        }
        if (! array_key_exists($externalId, $this->byName)) {
            $found = $this->tryFindByName($externalId);
            $this->byName[$externalId] = $found?->externalId;
        }

        return rawurlencode($this->byName[$externalId] ?? $externalId);
    }

    /** @var array<string,string|null> */
    private array $byName = [];

    /** The client whose name is exactly this one (any case), else null. Never throws — the caller creates. */
    private function tryFindByName(string $name): ?AccountResult
    {
        try {
            foreach ($this->clientPages(['q' => $name, 'size' => 100], 20) as $row) {
                if (mb_strtolower((string) ($row['name'] ?? '')) === mb_strtolower($name) && $this->intId($row['id'] ?? null) !== null) {
                    return $this->getAccount((string) $row['id']);
                }
            }
        } catch (Throwable) {
            // not found / transient — the caller will create (and a clash is caught on the POST)
        }

        return null;
    }

    /**
     * Bulk read: page the client list once instead of asking per account.
     *
     * Few ids are cheaper per account; many are one request per five hundred clients on the panel.
     * The list rows carry everything an AccountResult needs (usage, limit, end date, status, link).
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
        // Accounts that hold the client's NAME (imported from another bot) are matched by name, answered under what was asked.
        $names = [];
        foreach (array_keys($wanted) as $asked) {
            if (! ctype_digit($asked)) {
                $names[mb_strtolower($asked)] = $asked;
            }
        }
        $out = [];

        try {
            // Oldest first: a client created while the pages are walked lands at the END, so nothing
            // already passed is shifted onto a later page and read twice or skipped.
            foreach ($this->clientPages(['size' => self::PAGE_SIZE, 'sort' => 'created', 'order' => 'asc'], self::MAX_PAGES) as $row) {
                $id = $this->intId($row['id'] ?? null);
                if ($id !== null && isset($wanted[(string) $id])) {
                    $out[(string) $id] = $this->toResult($row);
                } elseif ($id !== null && $names !== [] && isset($names[mb_strtolower((string) ($row['name'] ?? ''))])) {
                    $out[$names[mb_strtolower((string) $row['name'])]] = $this->toResult($row);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // A refused token, a lockout or a dead host holds for every account: asking again one by one would be
            // five hundred more failed requests (and the lockout's own trigger). They are unreadable, not missing.
            if (self::unreachable($e)) {
                $this->markUnreadable(array_values(array_diff(array_map('strval', $externalIds), array_map('strval', array_keys($out)))));

                return $out;
            }

            // Anything else (a proxy's own JSON, one bad page) must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        return $out;
    }

    /**
     * Set the account's end date to an ABSOLUTE moment.
     *
     * Ovira's `extend` action only ADDS days, rounded to whole days, and cannot shorten; an absolute
     * date (a renewal onto a computed expiry, an hour-length trial, a one-day correction) is a PUT of the
     * client. A client still waiting for its first connection has no date to move: its lifetime is
     * lengthened instead, which keeps the wait for the first connection.
     */
    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $c = $this->readClient($externalId);
        $ts = $newExpiry->getTimestamp();
        $body = $this->wholeBody($c);

        if ($this->isPending($c)) {
            $days = (int) ceil(($ts - CarbonImmutable::now()->getTimestamp()) / 86400);
            $body['expireAfterDays'] = min(self::MAX_DAYS, max(1, (int) ($c['expireAfterDays'] ?? 0), $days));
            $body['expireAt'] = 0;
        } else {
            // A fixed date replaces the lifetime that ran the clock until now.
            $body['expireAt'] = $ts;
            $body['expireAfterDays'] = 0;
        }

        $this->put($externalId, $body, 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $c = $this->readClient($externalId);

        // An unlimited client has no cap to raise (the action has no effect on it); leave it unlimited.
        $cap = (int) ($c['trafficLimit'] ?? 0);
        // Never more than the room under MAX_BYTES: the panel adds without checking and wraps a sum past 2^63 to a negative.
        $bytes = min($this->bytesOf((float) $extraGb), max(0, self::MAX_BYTES - $cap));
        if ($cap > 0 && $bytes > 0) {
            $this->ok(
                $this->api()->post('/clients/'.$this->cid($externalId).'/extend', ['bytes' => $bytes]),
                'addTraffic',
            );
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $body = $this->wholeBody($this->readClient($externalId));
        $body['trafficLimit'] = $this->bytesOf($dataLimitGb);
        $this->put($externalId, $body, 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /** Sets used upload and download back to zero (needs the token's `clients.reset`). */
    public function resetTraffic(string $externalId): AccountResult
    {
        $this->ok($this->action($externalId, 'reset'), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $this->ok($this->action($externalId, $enabled ? 'enable' : 'disable'), 'setEnabled');

        return $this->getAccount($externalId);
    }

    /** `maxDevices`: the tunnels a client may hold open at once, counted across every inbound and node. */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        $body = $this->wholeBody($this->readClient($externalId));
        $body['maxDevices'] = max(0, min(self::MAX_DEVICES, $ipLimit));
        $this->put($externalId, $body, 'setIpLimit');

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live client — one PUT; null switches the cycle off. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        $value = $this->resetUpdateValue($strategy, self::RESET, 'none');
        if ($value === null) {
            return;   // a cycle Ovira has no value for: left as it is, like every panel without it
        }

        $body = $this->wholeBody($this->readClient($externalId));
        $body['resetStrategy'] = $value;
        $body['resetEveryDays'] = 0;   // the bot's cycles have no «every N days»; a stale N must not outlive the change
        $this->put($externalId, $body, 'setResetStrategy');
    }

    /** A new subscription token: the old `subUrl` stops working at once. */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $this->ok($this->action($externalId, 'rotate-sub'), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/clients/'.$this->cid($externalId));

        // Already gone is the desired end state. Anything else is a real failure the caller must see —
        // the purge cron would otherwise drop our row while the panel keeps serving the profile.
        if (! $res->successful() && ! ($res->status() === 404 && $this->isClientNotFound($res))) {
            throw $this->failure($res, 'deleteAccount');
        }
    }

    /**
     * Clients with an open session right now — the panel's own `status=online` filter.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $out = [];

        try {
            foreach ($this->clientPages(['status' => 'online', 'size' => self::PAGE_SIZE, 'sort' => 'created', 'order' => 'asc'], self::MAX_PAGES) as $row) {
                if (($id = $this->intId($row['id'] ?? null)) !== null) {
                    $out[] = (string) $id;
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    /** Distinct source addresses with an open session (from the client's live sessions); null = cannot tell. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        try {
            $res = $this->api()->get('/clients/'.$this->cid($externalId));
            $body = $res->successful() ? $res->json() : null;
            if (! is_array($body) || ! is_array($body['live'] ?? null)) {
                return null;
            }

            $addresses = [];
            foreach ($body['live'] as $session) {
                $addr = is_array($session) ? ($session['realAddr'] ?? null) : null;
                $addresses[is_scalar($addr) && (string) $addr !== '' ? (string) $addr : 'session-'.count($addresses)] = true;
            }

            return count($addresses);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The panel's nodes with a health state for each («🛰 نودها»). `nodes.view` is not part of a reseller's
     * token, so a refusal is a 403 the monitor reads as «cannot read», never as «no nodes».
     *
     * @return list<NodeInfo>
     */
    public function listNodes(): array
    {
        $out = [];

        foreach ($this->rows($this->ok($this->api()->get('/nodes'), 'listNodes')) as $n) {
            $id = $n['id'] ?? null;
            if (! is_scalar($id) || (string) $id === '') {
                continue;
            }
            $address = is_scalar($n['address'] ?? null) && (string) $n['address'] !== '' ? (string) $n['address'] : null;
            $out[] = new NodeInfo(
                remoteId: (string) $id,
                name: $this->label($n['name'] ?? null, 'node-'.$id),
                state: ($n['enabled'] ?? true) === false
                    ? NodeInfo::DISABLED
                    : (isset($n['online']) ? (($n['online'] === true) ? NodeInfo::UP : NodeInfo::DOWN) : NodeInfo::UNKNOWN),
                address: $address,
            );
        }

        return $out;
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * One client: `GET clients/{id}` wraps it in `client`; a few routes answer it bare.
     *
     * @return array<string,mixed>
     */
    private function readClient(string $externalId): array
    {
        $body = $this->ok($this->api()->get('/clients/'.$this->cid($externalId)), 'getAccount');
        $client = is_array($body) ? ($body['client'] ?? $body) : null;

        if (! is_array($client) || $this->intId($client['id'] ?? null) === null) {
            throw new RuntimeException("Ovira returned no client for panel #{$this->panel->id}.");
        }

        return $client;
    }

    /** A bodyless action: enable, disable, reset, rotate-sub. `{}` rather than `[]`, which is not an object. */
    private function action(string $externalId, string $action): Response
    {
        return $this->api()->withBody('{}', 'application/json')->post('/clients/'.$this->cid($externalId).'/'.$action);
    }

    /** @param  array<string,mixed>  $body */
    private function put(string $externalId, array $body, string $op): void
    {
        $this->ok($this->api()->put('/clients/'.$this->cid($externalId), $body), $op);
    }

    /**
     * Everything a PUT must carry back so a change of ONE field changes nothing else.
     *
     * Ovira: «every other omitted field takes its zero value». So what the client has now is sent again
     * — except `groups` (omitted leaves them alone), the speed caps (absent keeps them) and `password`
     * (empty keeps it), which are safer left out than echoed.
     *
     * @param  array<string,mixed>  $c
     * @return array<string,mixed>
     */
    private function wholeBody(array $c): array
    {
        $instances = array_values(array_filter(
            is_array($c['instances'] ?? null) ? $c['instances'] : [],
            fn ($i) => $this->intId($i) !== null,
        ));

        return [
            'name' => (string) ($c['name'] ?? ''),
            'note' => (string) ($c['note'] ?? ''),
            'contact' => (string) ($c['contact'] ?? ''),
            'enabled' => (bool) ($c['enabled'] ?? true),
            'trafficLimit' => (int) ($c['trafficLimit'] ?? 0),
            'expireAt' => (int) ($c['expireAt'] ?? 0),
            'expireAfterDays' => (int) ($c['expireAfterDays'] ?? 0),
            'maxDevices' => (int) ($c['maxDevices'] ?? 0),
            // Whatever cycle the client runs — yearly, every N days, the Jalali ones — goes back as it is: an omitted
            // or unknown value is «none» on the panel, and a renewal must not switch the customer's refill off.
            'resetStrategy' => in_array($c['resetStrategy'] ?? '', self::KNOWN_CYCLES, true) ? $c['resetStrategy'] : 'none',
            'resetEveryDays' => (int) ($c['resetEveryDays'] ?? 0),
            'staticIp' => (string) ($c['staticIp'] ?? ''),
            'instances' => array_map('intval', $instances),
        ];
    }

    /**
     * Walk the client list, one page at a time.
     *
     * The page cap is a runaway guard. A body that is not the `{items,total,page,size}` envelope is an
     * error, not an empty panel — «no clients» and «a proxy answered with its own JSON» must not look
     * alike, or every account would be counted missing.
     *
     * @param  array<string,mixed>  $query
     * @return \Generator<int, array<string,mixed>>
     */
    private function clientPages(array $query, int $maxPages): \Generator
    {
        $size = (int) ($query['size'] ?? self::PAGE_SIZE);

        for ($page = 1; $page <= $maxPages; $page++) {
            $body = $this->ok($this->api()->get('/clients', $query + ['page' => $page]), 'listClients');

            if (! is_array($body) || ! isset($body['items']) || ! is_array($body['items'])) {
                throw new RuntimeException("Ovira listClients: panel #{$this->panel->id} answered something that is not a client list.");
            }

            $items = $this->rows($body);
            foreach ($items as $item) {
                yield $item;
            }

            $served = (int) ($body['size'] ?? $size);
            if ($items === [] || count($items) < max(1, $served) || (isset($body['total']) && $page * max(1, $served) >= (int) $body['total'])) {
                return;
            }
        }
    }

    /**
     * The rows of a list answer: the `{items,…}` envelope, or a bare list (`instances/brief`).
     *
     * @return list<array<string,mixed>>
     */
    private function rows(mixed $body): array
    {
        $items = is_array($body) ? ($body['items'] ?? (array_is_list($body) ? $body : [])) : [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /** A positive integer id from whatever type the panel sent, else null. */
    private function intId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function label(mixed $value, string $fallback): string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : $fallback;
    }

    /** A client whose expiry clock has not started (no first connection yet). */
    private function isPending(array $c): bool
    {
        if (array_key_exists('pending', $c)) {
            return (bool) $c['pending'];
        }

        return (int) ($c['expireAfterDays'] ?? 0) > 0 && (int) ($c['expireAt'] ?? 0) === 0 && (int) ($c['firstUsedAt'] ?? 0) === 0;
    }

    /** The status the panel derives, spelled in this app's four words; computed when the panel sent none. */
    private function statusOf(array $c): string
    {
        $status = is_string($c['status'] ?? null) ? strtolower($c['status']) : '';
        if (in_array($status, ['active', 'limited', 'expired', 'disabled'], true)) {
            return $status;
        }

        if (($c['enabled'] ?? true) === false) {
            return 'disabled';
        }
        $expire = (int) ($c['expireAt'] ?? 0);
        if ($expire > 0 && $expire <= CarbonImmutable::now()->getTimestamp() && ! $this->isPending($c)) {
            return 'expired';
        }
        $limit = (int) ($c['trafficLimit'] ?? 0);
        if ($limit > 0 && (int) ($c['usedUp'] ?? 0) + (int) ($c['usedDown'] ?? 0) >= $limit) {
            return 'limited';
        }

        return 'active';
    }

    /**
     * @param  array<string,mixed>  $c
     *
     * @throws RuntimeException when the payload carries no client — a read that resolves to no id is a
     *                          failed read, not an empty account; storing «» as the external id would
     *                          make every later call address a client that does not exist.
     */
    private function toResult(array $c): AccountResult
    {
        $id = $this->intId($c['id'] ?? null);
        if ($id === null) {
            throw new RuntimeException("Ovira returned no client for panel #{$this->panel->id}.");
        }

        $limit = (int) ($c['trafficLimit'] ?? 0);
        $pending = $this->isPending($c);
        $groups = is_array($c['groups'] ?? null) ? array_map(fn ($g) => 'g:'.$g, array_filter($c['groups'], fn ($g) => $this->intId($g) !== null)) : [];
        $instances = is_array($c['instances'] ?? null) ? array_map(fn ($i) => 'i:'.$i, array_filter($c['instances'], fn ($i) => $this->intId($i) !== null)) : [];

        return new AccountResult(
            externalId: (string) $id,
            subscriptionUrl: $this->absoluteSubUrl(is_string($c['subUrl'] ?? null) ? $c['subUrl'] : null),
            configs: [],
            usedTrafficBytes: (int) ($c['usedUp'] ?? 0) + (int) ($c['usedDown'] ?? 0),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            // A pending client's end is not set yet; it arrives with the first connection.
            expiresAt: $pending ? null : $this->parseExpiry($c['expireAt'] ?? null),
            status: $this->statusOf($c),
            notStarted: $pending,
            holdDays: $pending ? max(1, (int) ($c['expireAfterDays'] ?? 0)) : null,
            locationRefs: AccountResult::refsFrom(array_merge(array_values($groups), array_values($instances))),
            raw: array_diff_key($c, array_flip(['password', 'dnsToken', 'certSerial'])),
            ipLimit: isset($c['maxDevices']) ? (int) $c['maxDevices'] : null,
        );
    }

    /** A 404 that is the panel saying «no such client» (JSON with an `error`), not an address that routes nowhere. */
    private function isClientNotFound(Response $res): bool
    {
        $error = $res->json('error');

        return is_string($error) && $error !== '' && stripos($error, 'no such endpoint') === false;
    }

    /** What the panel said went wrong, in its own words (HTML pages cut down to their title). */
    private function detail(Response $res): string
    {
        $error = $res->json('error');
        if (is_string($error) && $error !== '') {
            return $error;
        }

        return self::briefBody($res->body());
    }

    /** The refusal for a failed answer, with Ovira's `code` / `field` / `params` kept as data. */
    private function failure(Response $res, string $op): OviraRequestFailed
    {
        $json = $res->json();
        $json = is_array($json) ? $json : [];
        $code = is_string($json['code'] ?? null) && $json['code'] !== '' ? $json['code'] : null;
        $field = is_string($json['field'] ?? null) && $json['field'] !== '' ? $json['field'] : null;
        $params = is_array($json['params'] ?? null) ? $json['params'] : [];
        // A 404 is «this client is not here» ONLY when the panel says so in its JSON. A wrong or changed secret base path
        // answers a plain «404 page not found» (live, 2.4.0), an unknown route `no such endpoint`: those are about the
        // ADDRESS, and read as «the account is gone» they made every account of the shop look deleted from its panel
        // (the sweep's vanished-service alerts) and a delete «succeed» while the client kept running.
        if ($res->status() === 404 && ! $this->isClientNotFound($res)) {
            $code = 'wrong_path';
        }
        // Live (2.4.0): a 402 from the licence has no code, only «license limit reached: your plan allows N active
        // clients»; and a 429 carries `retryAfter` (seconds) at the TOP level, not in `params`.
        if ($code === null && $res->status() === 402 && preg_match('/licen[sc]e/i', (string) ($json['error'] ?? '')) === 1) {
            $code = 'license_limit';
        }
        if (is_numeric($json['retryAfter'] ?? null)) {
            $params['retryAfter'] = (int) $json['retryAfter'];
        }

        $message = sprintf(
            'Ovira %s failed (HTTP %d) [%s]: %s',
            $op,
            $res->status(),
            OviraErrors::keyFor($code, $field, $res->status()),
            $this->detail($res),
        );
        if ($code === 'token_ip' && is_scalar($params['ip'] ?? null)) {
            $message .= ' (ip='.$params['ip'].')';
        }
        if ($res->status() === 429 && isset($params['retryAfter'])) {
            $message .= ' (retryAfter='.$params['retryAfter'].')';
        }
        if ($code === 'account_blocked' && is_scalar($params['reason'] ?? null)) {
            $message .= ' (reason='.$params['reason'].')';
        }

        // A refused token, a closed Allowed-IPs list, a wrong address and the lockout after them hold for the next request too.
        $doorShut = in_array($res->status(), [401, 429], true) || in_array($code, ['token_invalid', 'token_expired', 'token_ip', 'wrong_path'], true);

        return new OviraRequestFailed($message, $res->status(), $code, $field, $params, $doorShut);
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            throw $this->failure($res, $op);
        }

        return $res->json();
    }
}
