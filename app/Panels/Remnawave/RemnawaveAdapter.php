<?php

namespace App\Panels\Remnawave;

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
 * Remnawave («رم‌ناوه») — a Xray control plane whose users reach their inbounds through INTERNAL SQUADS.
 *
 * ── Where this contract comes from, and how far it was checked ─────────────────────────────────
 *
 * Remnawave's own reference lives at https://docs.rw/api (an interactive page, built from the panel's OpenAPI
 * document; the fetch tool available while writing this could not read its contents). The routes below were
 * therefore taken from the generated clients that track that document: the community Rust SDK
 * (https://docs.rs/crate/remnawave/2.2.4/source/src/api/controllers/users.rs — every `/api/users` route used
 * here) and the community Go SDK linked from https://docs.rw/docs/sdk/go-sdk. The response/field names
 * (`response` envelope, `uuid`, `username`, `status`, `trafficLimitBytes`, `trafficLimitStrategy`, `expireAt`,
 * `subscriptionUrl`, `activeInternalSquads`, `hwidDeviceLimit`, `userTraffic`, `internalSquads`) and the two
 * transport quirks in (1) and (2) were taken from the behaviour of the amo-bot driver (read for behaviour only,
 * nothing copied). API generation targeted: Remnawave 2.x (2.1 and later — the first with these routes).
 *
 * ── NOT VERIFIED AGAINST A LIVE PANEL ──────────────────────────────────────────────────────────
 *
 * Nothing here has run against a real Remnawave. tests/Feature/RemnawavePanelTest.php drives a simulator shaped
 * from the above; a live run on a disposable panel is owed before this is sold on.
 *
 * What each call relies on:
 *
 *  1. **Auth is a bearer API token** made under «API Tokens» in the panel's settings (an admin's own login token
 *     is refused for API calls). The base URL is the panel's root; routes are `<base>/api/…`.
 *  2. **A panel reached over plain http drops requests that did not come through an https reverse proxy** — it
 *     wants `X-Forwarded-For` and `X-Forwarded-Proto: https`. Sent when the saved address is http; through an
 *     https address the proxy sets them itself.
 *  3. **Answers are wrapped**: `{"response": …}`. A list is `{"response": {"users": [...], "total": n}}`, squads
 *     `{"response": {"internalSquads": [...]}}`. A body without the envelope is read as it is.
 *  4. **A user is addressed by `uuid`** (`/api/users/{uuid}`), which is what is stored as the external id; the
 *     `username` is unique and read via `/api/users/by-username/{name}`. A user with no uuid (a later generation
 *     that addresses users by numeric id) falls back to that id.
 *  5. **Status** is the panel's own: ACTIVE, DISABLED, LIMITED, EXPIRED — mapped to this app's four words.
 *  6. **Sellable «location» = an internal squad** (its uuid). A squad with no inbound serves nothing and is not
 *     offered. A user with no `locationRef` is put on every squad.
 *  7. **Create** is `POST /api/users`; **update** is `PATCH /api/users` with the user's uuid in the body (a true
 *     patch). Limits: `trafficLimitBytes` (0 = unlimited), `trafficLimitStrategy` (NO_RESET, DAY, WEEK, MONTH),
 *     `expireAt` (ISO-8601; a far date — 2099 — stands for «never», the panel requires one).
 *  8. **Actions** are `POST /api/users/{uuid}/actions/{enable|disable|reset-traffic|revoke}`.
 *  9. **No delayed start** (the length cannot count from the first connection), **no per-account IP cap** (its
 *     `hwidDeviceLimit` counts registered devices and only works with the panel's HWID feature on, which is not
 *     the concurrent-IP meaning this app's «device limit» has) and **no yearly refill** — so this adapter
 *     advertises none of the three.
 *
 * The token needs users read/write, internal-squads read and (optionally) system read.
 */
class RemnawaveAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    private const PAGE_SIZE = 500;

    /** Longest error text kept from a panel answer — see detail(). */
    private const DETAIL_MAX = 300;

    /** «Never» — the panel requires an expiry on every user. */
    private const NEVER = '2099-12-31T00:00:00.000Z';

    private const NEVER_YEAR = 2099;

    /** Traffic seen within this many seconds counts as online (the panel's dashboard uses ~30 s). */
    private const ONLINE_WINDOW = 90;

    /** Below this many ids a bulk read asks per account instead of paging every user. */
    private const PER_ACCOUNT_THRESHOLD = 10;

    private const STATUS = [
        'ACTIVE' => 'active',
        'LIMITED' => 'limited',
        'EXPIRED' => 'expired',
        'DISABLED' => 'disabled',
    ];

    private const STRATEGY = ['day' => 'DAY', 'week' => 'WEEK', 'month' => 'MONTH'];

    protected function api(): PendingRequest
    {
        $request = $this->client()->withToken((string) $this->panel->token);

        if (str_starts_with(strtolower((string) $this->panel->base_url), 'http://')) {
            $request = $request->withHeaders(['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Proto' => 'https']);
        }

        return $request;
    }

    public function supportsDelayedStart(): bool
    {
        return false;
    }

    /** @return list<string> */
    public function supportedResetStrategies(): array
    {
        return array_keys(self::STRATEGY);
    }

    /**
     * Reachable means «this token can drive users»: the user list is what every sale and sync calls, so a
     * 401/403 there is a panel that cannot sell. The system stats (optional scope) only cost nothing extra.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/users', ['start' => 0, 'size' => 1]);
            $latency = (int) (microtime(true) * 1000) - $start;

            if (! $res->successful()) {
                return new PanelHealth(reachable: false, latencyMs: $latency, error: $this->detail($res));
            }

            return new PanelHealth(reachable: true, latencyMs: $latency);
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /** Internal squads are the sellable unit; one with no inbound serves nothing and is not offered. */
    public function listLocations(): array
    {
        $out = [];

        foreach ($this->squads() as $squad) {
            $inbounds = $squad['info']['inboundsCount'] ?? (is_array($squad['inbounds'] ?? null) ? count($squad['inbounds']) : null);
            if (is_numeric($inbounds) && (int) $inbounds === 0) {
                continue;
            }
            $uuid = $squad['uuid'] ?? null;
            if (! is_string($uuid) || $uuid === '') {
                continue;
            }

            $out[] = new LocationInfo(
                ref: $uuid,
                name: is_string($squad['name'] ?? null) && $squad['name'] !== '' ? $squad['name'] : 'squad-'.substr($uuid, 0, 8),
                protocol: 'mixed',
                enabled: true,
                raw: $squad,
            );
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        $label = $this->safeUsername($spec->label);

        if ($existing = $this->adoptable($spec, $label, $this->tryFindByName($label))) {
            return $existing;
        }

        $squads = $spec->locationRef !== null && trim($spec->locationRef) !== ''
            ? [trim($spec->locationRef)]
            : array_values(array_map(fn (LocationInfo $l) => $l->ref, $this->listLocations()));
        if ($squads === []) {
            throw new RuntimeException("Remnawave createAccount: panel #{$this->panel->id} has no internal squad with an inbound to put the user on.");
        }

        return $this->createUnderFreeName(
            $label,
            function (string $name) use ($spec, $squads) {
                $created = $this->ok($this->api()->post('/api/users', [
                    'username' => $name,
                    'status' => 'ACTIVE',
                    'trafficLimitBytes' => $this->bytes($spec->dataLimitGb),
                    'trafficLimitStrategy' => ($spec->resetStrategy !== null ? ($this->resetValue($spec, self::STRATEGY) ?? 'NO_RESET') : 'NO_RESET'),
                    'expireAt' => $spec->expiresAt ? CarbonImmutable::instance($spec->expiresAt)->utc()->format('Y-m-d\TH:i:s.v\Z') : self::NEVER,
                    'activeInternalSquads' => $squads,
                    'description' => mb_substr((string) ($spec->note ?? ''), 0, 250),
                ]), 'createAccount');

                return $this->toResult($this->userOf($created));
            },
            fn (string $name) => $this->tryFindByName($name),
            $spec->claim,
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($this->readUser($externalId));
    }

    /**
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
                $id = $this->idOf($user);
                if ($id !== null && isset($wanted[$id])) {
                    $out[$id] = $this->toResult($user);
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
        // The panel refuses a date that has passed («Expiration date cannot be in the past»), which is what
        // taking days back from a service can ask for: a minute from now ends it all the same.
        $at = CarbonImmutable::instance($newExpiry)->max(CarbonImmutable::now()->addMinute());
        $fields = ['expireAt' => $at->utc()->format('Y-m-d\TH:i:s.v\Z')];
        if (($this->readUser($externalId)['status'] ?? null) === 'EXPIRED' && $newExpiry->getTimestamp() > time()) {
            $fields['status'] = 'ACTIVE';
        }
        $this->patch($externalId, $fields, 'extend');

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $u = $this->readUser($externalId);
        $limit = (int) ($u['trafficLimitBytes'] ?? 0);

        // An unlimited account has no cap to raise; leave it unlimited.
        if ($limit > 0 && $extraGb > 0) {
            $this->patch($externalId, ['trafficLimitBytes' => $limit + $extraGb * self::GB] + $this->reviveFields($u, $limit + $extraGb * self::GB), 'addTraffic');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $u = $this->readUser($externalId);
        $bytes = $this->bytes($dataLimitGb);
        $this->patch($externalId, ['trafficLimitBytes' => $bytes] + $this->reviveFields($u, $bytes), 'setDataLimit');

        return $this->getAccount($externalId);
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        // The panel puts a user it had limited for traffic back to active.
        $this->ok($this->api()->post('/api/users/'.rawurlencode($externalId).'/actions/reset-traffic'), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        $value = $strategy === null ? 'NO_RESET' : (in_array($strategy, $this->supportedResetStrategies(), true) ? self::STRATEGY[$strategy] : null);
        if ($value !== null) {
            $this->patch($externalId, ['trafficLimitStrategy' => $value], 'setResetStrategy');
        }
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $res = $this->api()->post('/api/users/'.rawurlencode($externalId).'/actions/'.($enabled ? 'enable' : 'disable'));

        // «User already enabled/disabled» — A030/A029 — is the state asked for, not a failure.
        if (! ($res->status() === 400 && $res->json('errorCode') === ($enabled ? 'A030' : 'A029'))) {
            $this->ok($res, 'setEnabled');
        }

        return $this->getAccount($externalId);
    }

    /** A new short id — a new link — and credentials: every link handed out before stops working. */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/api/users/'.rawurlencode($externalId).'/actions/revoke', (object) []), 'revokeSubscription');

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $res = $this->api()->delete('/api/users/'.rawurlencode($externalId));

        // Already gone is the desired end state; anything else is a real failure the caller must see.
        if (! $res->successful() && $res->status() !== 404) {
            throw new PanelRequestFailed("Remnawave deleteAccount failed (HTTP {$res->status()}): ".$this->detail($res), $res->status());
        }
    }

    /**
     * Users whose traffic was seen in the last ONLINE_WINDOW seconds. The panel has no online filter on the
     * list, so this pages the users — capped, and empty (not an error) when the panel cannot be read.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = CarbonImmutable::now()->subSeconds(self::ONLINE_WINDOW);
        $out = [];

        try {
            foreach ($this->users() as $user) {
                $seen = $user['userTraffic']['onlineAt'] ?? $user['onlineAt'] ?? null;
                if ($this->seenSince($seen, $cutoff) && ($id = $this->idOf($user)) !== null) {
                    $out[] = $id;
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function readUser(string $externalId): array
    {
        $u = $this->userOf($this->ok($this->api()->get('/api/users/'.rawurlencode($externalId)), 'getAccount'));
        if ($u === []) {
            throw new PanelRequestFailed("Remnawave getAccount: panel #{$this->panel->id} answered with no user.", 404);
        }

        return $u;
    }

    private function tryFindByName(string $name): ?AccountResult
    {
        try {
            $res = $this->api()->get('/api/users/by-username/'.rawurlencode($name));
            if ($res->successful()) {
                $user = $this->userOf($res->json());
                if (mb_strtolower((string) ($user['username'] ?? '')) === mb_strtolower($name) && $this->idOf($user) !== null) {
                    return $this->toResult($user);
                }
            }
        } catch (Throwable) {
            // not found / transient — the caller will create
        }

        return null;
    }

    /**
     * Every user, a page at a time (`start` offset, `size`). The page cap is a runaway guard; a body without
     * a `users` list is an error, not an empty panel — «no users» and «a gateway answered with its own JSON»
     * must not look alike, or every account would be counted missing.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function users(): \Generator
    {
        $seen = 0;
        for ($page = 0; $page < 200; $page++) {
            $body = $this->unwrap($this->ok($this->api()->get('/api/users', ['start' => $seen, 'size' => self::PAGE_SIZE]), 'listUsers'));
            if (! is_array($body) || ! is_array($body['users'] ?? null)) {
                throw new RuntimeException("Remnawave listUsers: panel #{$this->panel->id} answered something that is not a user list.");
            }
            foreach ($body['users'] as $user) {
                if (is_array($user)) {
                    yield $user;
                }
            }
            $count = count($body['users']);
            $seen += $count;
            if ($count < self::PAGE_SIZE || (isset($body['total']) && $seen >= (int) $body['total'])) {
                return;
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private function squads(): array
    {
        $body = $this->unwrap($this->ok($this->api()->get('/api/internal-squads'), 'listLocations'));
        $rows = is_array($body) ? ($body['internalSquads'] ?? (array_is_list($body) ? $body : [])) : [];

        return array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    }

    /**
     * One PATCH: the user's own id rides in the body, only the fields sent change.
     *
     * Remnawave 3 dropped the user's uuid: users answer with a numeric `id`, and the update takes exactly
     * that (or the username) — a `uuid` in the body is ignored and the call refused, which failed every
     * renewal and top-up there. A panel of 2.x still names its users by uuid.
     */
    private function patch(string $externalId, array $fields, string $op): void
    {
        $this->ok($this->api()->patch('/api/users', (ctype_digit($externalId) ? ['id' => (int) $externalId] : ['uuid' => $externalId]) + $fields), $op);
    }

    /**
     * Fields that put a user the panel limited/expired for a limit it no longer breaks back to ACTIVE.
     * A person's DISABLED is never undone by a quota change.
     *
     * @param  array<string,mixed>  $u
     * @return array<string,string>
     */
    private function reviveFields(array $u, int $newLimitBytes): array
    {
        $used = $this->usedBytes($u);

        return ($u['status'] ?? null) === 'LIMITED' && ($newLimitBytes === 0 || $newLimitBytes > $used)
            ? ['status' => 'ACTIVE']
            : [];
    }

    private function bytes(?float $gb): int
    {
        return $gb !== null && $gb > 0 ? (int) round($gb * self::GB) : 0;
    }

    /** Remnawave usernames are 3–36 of `[A-Za-z0-9_-]`. */
    private function safeUsername(string $label): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', $label) ?? $label;
        $name = trim($name, '_');

        return str_pad(mb_substr($name, 0, self::MAX_USERNAME), 3, '_');
    }

    /** @return array<string,mixed> the user inside an answer, enveloped or not */
    private function userOf(mixed $body): array
    {
        $body = $this->unwrap($body);

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    private function unwrap(mixed $body): mixed
    {
        return is_array($body) && array_key_exists('response', $body) ? $body['response'] : $body;
    }

    /** @param  array<string,mixed>  $u */
    private function idOf(array $u): ?string
    {
        foreach (['uuid', 'id'] as $key) {
            if (isset($u[$key]) && is_scalar($u[$key]) && (string) $u[$key] !== '') {
                return (string) $u[$key];
            }
        }

        return null;
    }

    /** @param  array<string,mixed>  $u */
    private function usedBytes(array $u): int
    {
        return (int) ($u['userTraffic']['usedTrafficBytes'] ?? $u['usedTrafficBytes'] ?? 0);
    }

    /**
     * @param  array<string,mixed>  $u
     *
     * @throws RuntimeException when the payload carries no user — storing «» as the external id would make
     *                          every later call address a user that does not exist.
     */
    private function toResult(array $u): AccountResult
    {
        $id = $this->idOf($u);
        if ($id === null) {
            throw new RuntimeException("Remnawave returned no user for panel #{$this->panel->id}.");
        }

        $limit = (int) ($u['trafficLimitBytes'] ?? 0);
        $expiry = $this->parseExpiry($u['expireAt'] ?? null);
        if ($expiry !== null && $expiry->year >= self::NEVER_YEAR) {
            $expiry = null;
        }
        $squads = array_map(fn ($s) => is_array($s) ? ($s['uuid'] ?? null) : $s, (array) ($u['activeInternalSquads'] ?? []));

        return new AccountResult(
            externalId: $id,
            subscriptionUrl: $this->absoluteSubUrl(is_string($u['subscriptionUrl'] ?? null) ? $u['subscriptionUrl'] : null),
            configs: [],
            usedTrafficBytes: $this->usedBytes($u),
            dataLimitGb: $limit > 0 ? round($limit / self::GB, 3) : null,
            expiresAt: $expiry,
            status: self::STATUS[strtoupper((string) ($u['status'] ?? 'ACTIVE'))] ?? 'active',
            locationRefs: AccountResult::refsFrom($squads),
            raw: $u,
        );
    }

    /**
     * The panel answers errors as `{"message": "…", "errorCode": "A0xx"}`.
     *
     * Bounded: this string goes into exceptions and from there into logs and admin messages, and a proxy or a
     * crashed panel answers with a whole HTML error page (or a JSON error carrying a large blob). The first
     * few hundred characters name the problem; the rest is noise and a log-size risk.
     */
    private function detail(Response $res): string
    {
        foreach (['message', 'errorMessage', 'error'] as $key) {
            $value = $res->json($key);
            if (is_string($value) && $value !== '') {
                return Str::limit($value.(is_string($res->json('errorCode')) ? ' ['.$res->json('errorCode').']' : ''), self::DETAIL_MAX);
            }
            if ($value !== null && $value !== []) {
                return Str::limit((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::DETAIL_MAX);
            }
        }

        return Str::limit(trim($res->body()), self::DETAIL_MAX);
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            throw new PanelRequestFailed(sprintf('Remnawave %s failed (HTTP %d): %s', $op, $res->status(), $this->detail($res)), $res->status());
        }

        return $res->json();
    }
}
