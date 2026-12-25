<?php

namespace App\Panels\Marzban;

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
 * Marzban (Gozargah/Marzban) — REST API + JWT.
 * Auth: POST /api/admin/token (form) → Bearer JWT.
 * A user attaches to inbounds per protocol (`proxies` + `inbounds`), NOT to groups — this is
 * the key difference from PasarGuard. A "location" here maps to a Marzban INBOUND TAG; the
 * response carries one subscription_url spanning the user's inbounds.
 */
class MarzbanAdapter extends AbstractPanelAdapter implements ListsNodes
{
    use KeepsFirstUseHold;
    use ReadsNodes;

    private const GB = 1073741824;

    /** Users per page on the bulk read. Marzban's own default is 25; this is its documented max. */
    private const PAGE_SIZE = 200;

    /**
     * How long a held account may sit unused before the panel starts its clock anyway.
     *
     * Without a deadline a customer who never connects keeps their slot forever, and the seller has
     * sold a service that never expires. Marzban and PasarGuard both offer this; 3x-ui does not, so
     * the same plan behaves slightly differently there — documented in ThreeXuiAdapter.
     */
    private const HOLD_TIMEOUT_DAYS = 90;

    /** Cached protocol → [inbound tags] map (per adapter instance). */
    private ?array $byProtocol = null;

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

        $res = $this->client()->asForm()->post('/api/admin/token', [
            'grant_type' => 'password',
            'username' => $this->panel->username,
            'password' => $this->panel->password,
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            throw new RuntimeException("Marzban auth failed for panel #{$this->panel->id}: ".$res->body());
        }

        return $res->json('access_token');
    }

    /** Native `on_hold` status, confirmed against the panel's own OpenAPI schema. */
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
     * It used to GET /docs unauthenticated and pass on any status below 500, which made «تست اتصال»
     * a DNS check wearing a stethoscope. A panel with its docs disabled answers 404 there and was
     * reported healthy; so was one whose credentials were wrong, or whose admin account had no
     * rights at all — and the admin was then sent to look for a connection problem that did not
     * exist, because the one screen that claimed to check the connection had said it was fine.
     *
     * The endpoint probed is the one the bot cannot work without: the inbound list, which is where a
     * shop's locations come from. Probing something cheaper — /api/system, say — would authenticate
     * fine on an account that is then refused the only call that matters, which is exactly the
     * shape of the panel that prompted this: login accepted, «Permission denied: groups.read», and
     * a health screen still showing green. A health check answers «can this shop sell from this
     * panel», and nothing narrower is worth showing an operator.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/inbounds');

            return new PanelHealth(
                reachable: $res->successful(),
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : $this->detail($res),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    public function listLocations(): array
    {
        // GET /api/inbounds → { "vless": [{tag,...}], "vmess": [...], ... }. Each inbound is one
        // location; its protocol matters when attaching a user, so carry it on the LocationInfo.
        $resp = $this->ok($this->api()->get('/api/inbounds'), 'listLocations') ?? [];
        $out = [];

        foreach ($resp as $protocol => $inbounds) {
            foreach ((is_array($inbounds) ? $inbounds : []) as $inbound) {
                $tag = $inbound['tag'] ?? null;
                if ($tag === null) {
                    continue;
                }
                $security = isset($inbound['tls']) ? strtolower((string) $inbound['tls']) : null;
                $network = isset($inbound['network']) ? strtolower((string) $inbound['network']) : null;
                $out[] = new LocationInfo(
                    ref: (string) $tag,
                    name: (string) $tag,
                    protocol: (string) $protocol,
                    enabled: true,
                    security: $security,
                    network: $network,
                    flow: LocationInfo::visionFlow((string) $protocol, $security),
                    raw: $inbound,
                );
            }
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: reuse an existing user on retry rather than 409-ing a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        [$proxies, $inbounds] = $this->attachment($spec);

        $payload = array_merge([
            'data_limit' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'proxies' => (object) $proxies,
            'inbounds' => (object) $inbounds,
            // Who this is and how they bought it, for an admin reading the panel rather than the bot.
            'note' => (string) ($spec->note ?? ''),
        ], $this->startFields($spec));

        // «نوع ریست حجم»: sent only when the plan has a cycle, so a plain plan's payload is unchanged
        // and the panel's own default (no_reset) stands.
        if ($reset = $this->resetValue($spec, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'])) {
            $payload['data_limit_reset_strategy'] = $reset;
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
     * Build Marzban's proxies + inbounds attachment — mirrors the 3x-ui panel `all_inbounds` flag:
     *  • flag ON  → attach to EVERY inbound of EVERY supported protocol ("select all inbounds", multi-node).
     *  • flag OFF → pin to the location's own inbound tag (the entered inbound id).
     * Falls back to the plan's protocols (Marzban default = all their inbounds) if nothing resolves.
     *
     * @return array{0:array<string,object>,1:array<string,string[]>}
     */
    private function attachment(AccountSpec $spec): array
    {
        $supported = ['vless', 'vmess', 'trojan', 'shadowsocks'];

        // ── ALL inbounds (same panel flag as 3x-ui) ──
        if ($spec->meta['all_inbounds'] ?? false) {
            $proxies = [];
            $inbounds = [];
            $byProtocol = array_filter($this->inboundsByProtocol(), fn ($tags, $protocol) => in_array($protocol, $supported, true) && $tags !== [], ARRAY_FILTER_USE_BOTH);
            // Only the inbound tags the seller sells on — see sellableRefs(). Intersected ONCE across
            // every protocol: per protocol, a vless-only pick left trojan/vmess/shadowsocks with no
            // match, and each of those fell back to ALL its tags — «exactly these» became «all of them».
            $keep = array_map('strval', $this->sellableRefs($spec, array_values(array_unique(array_merge(...array_values($byProtocol ?: [[]]))))));
            foreach ($byProtocol as $protocol => $tags) {
                $tags = array_values(array_filter(array_unique($tags), fn ($t) => in_array((string) $t, $keep, true)));
                if ($tags === []) {
                    continue;
                }
                $settings = (object) [];                        // empty → Marzban generates uuid/password
                // Set Vision flow only when EVERY vless inbound is Reality/TLS (a plain vless
                // inbound in the set can't take the flow, so we skip it there).
                if ($protocol === 'vless' && ($flow = $this->uniformVlessFlow($tags))) {
                    $settings = (object) ['flow' => $flow];
                }
                $proxies[$protocol] = $settings;
                $inbounds[$protocol] = $tags;
            }
            if ($proxies !== []) {
                return [$proxies, $inbounds];
            }
        }

        // ── Single inbound: pin to the location's specific inbound tag (under its protocol) ──
        $tagProtocol = $spec->locationRef ? $this->protocolOf($spec->locationRef) : null;
        if ($tagProtocol && in_array($tagProtocol, $supported, true)) {
            $settings = (object) [];
            // VLESS + Reality/TLS needs the client flow (Vision); otherwise the config is degraded.
            if ($tagProtocol === 'vless') {
                $flow = $spec->flow ?: $this->locationByRef((string) $spec->locationRef)?->flow;
                if ($flow) {
                    $settings = (object) ['flow' => $flow];
                }
            }

            return [[$tagProtocol => $settings], [$tagProtocol => [$spec->locationRef]]];
        }

        // ── Fallback: enable the plan's protocols on their default (all) inbounds ──
        //
        // Marzban reads an empty `inbounds` map as «every inbound of these protocols», which is the
        // right reading of a PLAN whose inbound the seller left blank. It is the wrong reading of a
        // free test: a seller who sells one group as VIP found their trial handing out VIP and the
        // tunnelled group together, because the trial's location had no tag to pin to. A pinned spec
        // fails instead — ProvisioningService sets the flag for trials and emergency configs.
        if ($spec->meta['pin_location'] ?? false) {
            throw new RuntimeException(
                "Marzban createAccount: [{$spec->label}] must be pinned to one inbound, but location "
                .'«'.(string) $spec->locationRef.'» does not match any inbound on panel #'.$this->panel->id.'.'
            );
        }

        $proxies = [];
        foreach ($spec->protocols as $p) {
            $p = strtolower($p);
            if (in_array($p, $supported, true)) {
                $proxies[$p] = (object) [];
            }
        }

        return [$proxies ?: ['vless' => (object) []], []];
    }

    /** protocol → [all inbound tags], from GET /api/inbounds (cached per instance). */
    private function inboundsByProtocol(): array
    {
        if ($this->byProtocol !== null) {
            return $this->byProtocol;
        }
        $map = [];
        foreach ($this->listLocations() as $loc) {
            if ($loc->protocol) {
                $map[$loc->protocol][] = $loc->ref;
            }
        }

        return $this->byProtocol = $map;
    }

    /** The LocationInfo for a given inbound tag (null if unknown). Cached per instance. */
    private ?array $locsByRef = null;

    /** The shared Vision flow if EVERY given vless tag is Reality/TLS; '' otherwise. */
    private function uniformVlessFlow(array $tags): string
    {
        $flow = '';
        foreach ($tags as $tag) {
            $loc = $this->locationByRef((string) $tag);
            if (! $loc || ! $loc->flow) {
                return ''; // a plain vless inbound can't take the flow
            }
            $flow = $loc->flow;
        }

        return $flow;
    }

    private function locationByRef(string $ref): ?LocationInfo
    {
        if ($this->locsByRef === null) {
            $this->locsByRef = [];
            foreach ($this->listLocations() as $loc) {
                $this->locsByRef[(string) $loc->ref] = $loc;
            }
        }

        return $this->locsByRef[$ref] ?? null;
    }

    /** Which protocol owns a given inbound tag (null if unknown). */
    private function protocolOf(string $tag): ?string
    {
        foreach ($this->inboundsByProtocol() as $protocol => $tags) {
            if (in_array($tag, $tags, true)) {
                return $protocol;
            }
        }

        return null;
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

        $wanted = array_fill_keys($externalIds, true);
        $out = [];

        try {
            foreach ($this->allUsers() as $user) {
                $username = $user['username'] ?? null;
                if ($username !== null && isset($wanted[(string) $username])) {
                    $out[(string) $username] = $this->toResult($user);
                }
            }
        } catch (Throwable $e) {
            report($e);

            // Degrade to per-account reads: a failed bulk read must cost freshness, not the page.
            return parent::getAccounts($externalIds);
        }

        // Anything the list did not describe — ask for it individually rather than guess.
        $missing = array_values(array_diff($externalIds, array_keys($out)));

        return $missing === [] ? $out : $out + parent::getAccounts($missing);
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
    private function allUsers(): \Generator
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

    public function getAccount(string $externalId): AccountResult
    {
        $u = $this->ok($this->api()->get('/api/user/'.rawurlencode($externalId)), 'getAccount') ?? [];

        return $this->toResult($u);
    }

    /** @return array<string, mixed> the user as the panel holds it */
    private function rawUser(string $externalId): array
    {
        return (array) $this->ok($this->api()->get('/api/user/'.rawurlencode($externalId)), 'getAccount');
    }

    /** Return the account if this username exists, else null (never throws). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            $res = $this->api()->get('/api/user/'.rawurlencode($externalId));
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
        $this->ok($this->api()->put(
            '/api/user/'.rawurlencode($externalId),
            self::extendFields($this->rawUser($externalId), $newExpiry),
        ), 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $current = $this->getAccount($externalId);

        // Unlimited accounts (data_limit 0 → dataLimitGb null) stay unlimited.
        if ($current->dataLimitGb !== null) {
            $this->ok($this->api()->put('/api/user/'.rawurlencode($externalId), [
                'data_limit' => (int) round(($current->dataLimitGb + $extraGb) * self::GB),
            ]), 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow. Marzban reads data_limit = 0 as unlimited.
        $this->ok($this->api()->put('/api/user/'.rawurlencode($externalId), [
            'data_limit' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ]), 'setDataLimit');

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live user — a partial PUT, like every other write here. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'], 'no_reset')) {
            $this->ok($this->api()->put('/api/user/'.rawurlencode($externalId), [
                'data_limit_reset_strategy' => $value,
            ]), 'setResetStrategy');
        }
    }

    /**
     * Zero the usage, and put back the status Marzban drops while doing it.
     *
     * Its reset means to leave expired and disabled users alone, but the test is written `not in
     * (expired or disabled)` (crud.py, v0.8.4), which is «not expired»: a paused user came back on, and
     * one waiting for its first connection became active with no end date.
     */
    public function resetTraffic(string $externalId): AccountResult
    {
        $before = $this->rawUser($externalId);
        $path = '/api/user/'.rawurlencode($externalId);
        $this->ok($this->api()->post($path.'/reset'), 'resetTraffic');

        $restore = match ($before['status'] ?? null) {
            'disabled' => ['status' => 'disabled'],
            'on_hold' => self::enableFields($before),
            default => null,
        };
        if ($restore !== null) {
            $this->ok($this->api()->put($path, $restore), 'resetTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $fields = $enabled ? self::enableFields($this->rawUser($externalId)) : ['status' => 'disabled'];
        $this->ok($this->api()->put('/api/user/'.rawurlencode($externalId), $fields), 'setEnabled');

        return $this->getAccount($externalId);
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/user/'.rawurlencode($externalId).'/revoke_sub'), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    /**
     * Delete, and believe the PANEL rather than the status code.
     *
     * Two ways this reported a failure that had not happened, both of them expensive: the account is
     * deleted on the panel, the bot is told it was not, and every caller — «🗑 حذف سرویس»,
     * «حذف + بازگشت وجه», the trial purge, the second half of a location change — then acts on a
     * service that no longer exists.
     *
     * 404: already gone is the desired end state. The four sibling adapters (Hiddify, Rebecca,
     * Marzneshin, S-UI) have said so since they were written; this one alone raised it as an error,
     * so deleting a service the panel had already lost failed for ever.
     *
     * 5xx after a successful delete: Marzban removes the user and THEN announces it, and the
     * announcement can throw — `app/routers/user.py:152` validates the deleted user's owning admin
     * and raises a pydantic ValidationError when there is not one, which is a shape the panel's own
     * API produces. The transaction has already committed by then, so the account is gone and the
     * request answers «500 Internal Server Error». Verified against the live panel: the user is a
     * 404 immediately afterwards.
     *
     * So a failure is re-read before it is believed. That is one extra request on a path that has
     * just failed, and it is the difference between «this service is gone» and a shop paying for an
     * account nobody can find.
     */
    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/api/user/'.rawurlencode($externalId));

        if ($res->successful() || $res->status() === 404) {
            return;
        }

        if ($this->isGone($externalId)) {
            return;
        }

        $this->ok($res, 'deleteAccount');
    }

    /** Does the panel still know this account? Any answer but a clear «no» counts as «yes». */
    private function isGone(string $externalId): bool
    {
        try {
            return $this->api()->get('/api/user/'.rawurlencode($externalId))->status() === 404;
        } catch (Throwable) {
            // The panel could not be asked, so nothing has been established — and claiming a
            // deletion on the strength of an unanswered question is the error this exists to avoid.
            return false;
        }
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
            foreach ($this->allUsers() as $user) {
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

    protected function client(): PendingRequest
    {
        // Honour the panel's verify_tls flag (self-signed panels are common).
        return parent::client()->withOptions(self::transportOptions($this->panel));
    }

    private function toResult(array $u): AccountResult
    {
        $limit = (int) ($u['data_limit'] ?? 0);
        // unix seconds on classic Marzban, an ISO-8601 string on newer builds — see parseExpiry().
        $expire = $this->parseExpiry($u['expire'] ?? null);
        $links = $u['links'] ?? [];

        return new AccountResult(
            externalId: $u['username'] ?? '',
            subscriptionUrl: $this->absoluteSubUrl($u['subscription_url'] ?? null),
            configs: is_array($links) ? $links : [],
            usedTrafficBytes: (int) ($u['used_traffic'] ?? 0),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            expiresAt: $expire,
            status: $u['status'] ?? 'active',
            notStarted: self::isHeld($u) || ($u['status'] ?? null) === 'on_hold',
            holdDays: self::holdDaysFromSeconds($u['on_hold_expire_duration'] ?? null),
            // Marzban keeps the attachment as {protocol: [tag, …]}; refsFrom flattens it to the
            // tags themselves, which is what a location's `external_ref` holds.
            locationRefs: AccountResult::refsFrom($u['inbounds'] ?? null),
            raw: $u,
        );
    }

    /**
     * Whether the account starts now or on first use, in Marzban's own vocabulary.
     *
     * `on_hold` is a first-class status here: the panel keeps the account connectable, and on the
     * first connection converts it to `active` and computes `expire` from the duration itself. Sending
     * an `expire` alongside it would be contradictory, so the two shapes are mutually exclusive.
     *
     * `on_hold_timeout` is a deadline, and it matters: without one, a customer who never connects
     * holds their slot forever. It is typed as a STRING here (an ISO datetime), unlike the duration.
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
            'on_hold_timeout' => CarbonImmutable::now()
                ->addDays(self::HOLD_TIMEOUT_DAYS)
                ->toIso8601String(),
        ];
    }

    /** Marzban reports the held duration in seconds; the app thinks in whole days. */
    private static function holdDaysFromSeconds(mixed $seconds): ?int
    {
        if (! is_numeric($seconds) || (int) $seconds <= 0) {
            return null;
        }

        return max(1, (int) round((int) $seconds / 86400));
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
                'Marzban %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->status());
        }

        return $res->json();
    }
}
