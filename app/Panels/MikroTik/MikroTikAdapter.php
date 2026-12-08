<?php

namespace App\Panels\MikroTik;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Support\LoginCredential;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * MikroTik RouterOS v7 — the built-in User Manager (a RADIUS server) driven through the router's REST API.
 *
 * ── Sources ─────────────────────────────────────────────────────────────────────────────────────
 *
 * MikroTik's own manuals: the REST API page (https://help.mikrotik.com/docs/spaces/ROS/pages/47579162/REST+API —
 * `https://<router>/rest`, HTTP Basic auth with a console user, GET=print, PUT=add, PATCH=set, DELETE=remove,
 * POST=any command, every value a string, errors `{"error":…,"message":…,"detail":…}`) and the User Manager
 * reference (https://manual.mikrotik.com/docs/7.25/authentication-authorization-accounting/user-manager —
 * menus `user`, `profile`, `limitation`, `profile-limitation`, `user-profile`, `session`, and the properties
 * used below). The only thing taken from a third-party bot is the fact that `user/monitor` with `once` answers
 * `total-upload`/`total-download` (it is not spelled out in the manual). NOT VERIFIED AGAINST A LIVE ROUTER:
 * tests/Feature/MikroTikPanelTest.php drives a simulator shaped from the documents above.
 *
 * ── The model: two kinds of location ───────────────────────────────────────────────────────────
 *
 * A User Manager user is a name and a password; what it may do is decided by the PROFILE assigned to it
 * (`user-profile`; `validity` counts from the assignment) and by LIMITATIONS linked to that profile
 * (`transfer-limit`, bytes). The customer receives a USERNAME and PASSWORD (LoginCredential) — there is no
 * subscription link and no downloadable profile.
 *
 *  1. **A seller's own profile is a location** (ref = the profile's name) — the flow the Mirza bot runs on real
 *     routers: the seller prepares one profile per plan in User Manager (with its validity and limitation), the
 *     bot creates a user, gives it a random password and assigns that profile. The router enforces whatever the
 *     profile says; the bot records the plan's volume and expiry in the user's comment (what it reports back),
 *     and reads usage from `user/monitor`. Extending assigns the profile once more (a second user-profile
 *     queues behind the running one — the manual: «the switch happens without dropping the session»). A
 *     volume change or a usage reset is then BOT-SIDE only — the shared profile's limitation is the seller's.
 *  2. **«usermanager» — a profile per account** (ref `usermanager`, offered last, named «حجم و زمان اختصاصی»):
 *     for a seller who does not want to prepare profiles, each account owns
 *     `user ──user-profile──▶ profile jjk-<name> ──profile-limitation──▶ limitation jjk-<name>`, built from the
 *     order's own volume and length, so every operation (extend, top-up, reset) is enforced by the router.
 *
 * Consequences, each one handled here rather than hidden:
 *
 *  - **Terms live in the user's comment.** `[jirjirak] exp=<unix> gb=<cap> base=<bytes> start=<unix> [prof=<name>]`.
 *    A router datetime has no timezone and a «used» user-profile no longer says why, so a read reports these.
 *  - **Resetting the meter is a baseline.** The manual documents no per-user counter reset, so resetTraffic()
 *    records the current total as `base`; usage reads as `total − base`. In mode 2 the limitation is re-issued
 *    as `base + cap`, so the router keeps enforcing; in mode 1 it cannot (see 1).
 *  - **No delayed start** (`starts-when=first-auth` stamps an `end-time` in the router's own timezone-less
 *    clock), **no periodic data refill**, **no files**, **no per-account IP report**, no speed shaping.
 *  - `shared-users` (simultaneous sessions) carries the device limit.
 *
 */
class MikroTikAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    private const TAG = '[jirjirak]';

    /** Everything this adapter creates on the router is prefixed, so a seller's own profiles are never touched. */
    private const PREFIX = 'jjk-';

    private const DETAIL_MAX = 300;

    /** RouterOS user names that survive every service (hotspot, ppp, radius): conservative alphabet. */
    /** The location ref of the per-account mode. */
    public const OWN = 'usermanager';

    private const NAME_UNSAFE = '/[^A-Za-z0-9_.-]/';

    protected function api(): PendingRequest
    {
        return $this->client()
            ->withBasicAuth((string) $this->panel->username, (string) ($this->panel->password ?? ''))
            ->asJson();
    }

    public function supportsDelayedStart(): bool
    {
        return false;
    }

    // ── availability & discovery ────────────────────────────────────────

    /** Reachable = the console user can read the router AND the User Manager menu exists on it. */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/rest/system/resource');
            if (! $res->successful()) {
                return new PanelHealth(reachable: false, latencyMs: (int) (microtime(true) * 1000) - $start, error: $this->detail($res));
            }
            $version = is_string($res->json('version')) ? $res->json('version') : null;

            $um = $this->api()->get('/rest/user-manager/profile', ['.proplist' => 'name', 'name' => self::PREFIX.'-probe']);
            if (! $um->successful()) {
                return new PanelHealth(
                    reachable: false,
                    version: $version,
                    latencyMs: (int) (microtime(true) * 1000) - $start,
                    error: 'User Manager: '.$this->detail($um),
                );
            }

            return new PanelHealth(reachable: true, version: $version, latencyMs: (int) (microtime(true) * 1000) - $start);
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * The seller's own profiles (the plans they prepared), then the per-account mode. Profiles this adapter made
     * for a single account (`jjk-…`) are never offered — they belong to that account.
     */
    public function listLocations(): array
    {
        $res = $this->api()->get('/rest/user-manager/profile');
        $rows = $this->ok($res, 'listLocations');
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException("MikroTik listLocations: panel #{$this->panel->id} answered something that is not a profile list.");
        }

        $out = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (! is_string($name) || $name === '' || str_starts_with($name, self::PREFIX)) {
                continue;
            }
            $out[] = new LocationInfo(
                ref: $name,
                name: is_string($row['name-for-users'] ?? null) && $row['name-for-users'] !== '' ? $row['name-for-users'] : $name,
                protocol: 'radius',
                enabled: true,
                raw: array_filter([
                    'validity' => $row['validity'] ?? null,
                    'validity_seconds' => self::durationSeconds($row['validity'] ?? null),
                    'starts_when' => $row['starts-when'] ?? null,
                ], fn ($v) => $v !== null),
            );
        }

        $out[] = new LocationInfo(ref: self::OWN, name: 'حجم و زمان اختصاصی (ساخت پروفایل برای هر سرویس)', protocol: 'radius', enabled: true);

        return $out;
    }

    // ── accounts ────────────────────────────────────────────────────────

    public function createAccount(AccountSpec $spec): AccountResult
    {
        $label = $this->safeUsername($spec->label);

        if ($existing = $this->adoptable($spec, $label, $this->tryFind($label))) {
            return $existing;
        }

        // The clock starts at assignment (no delayed start here): a held spec must not become an account with no end.
        $expiresAt = $spec->isHeld() && $spec->expiresAt === null
            ? CarbonImmutable::now()->addDays((int) $spec->holdDays)
            : ($spec->expiresAt !== null ? CarbonImmutable::instance($spec->expiresAt) : null);

        return $this->createUnderFreeName(
            $label,
            function (string $name) use ($spec, $expiresAt) {
                $password = Str::lower(Str::random(10));
                $ref = trim((string) $spec->locationRef);
                $prof = $ref === '' || $ref === self::OWN ? null : $ref;
                $terms = [
                    'exp' => $expiresAt?->getTimestamp() ?? 0,
                    'gb' => $spec->dataLimitGb !== null && $spec->dataLimitGb > 0 ? $spec->dataLimitGb : 0,
                    'base' => 0,
                    'start' => time(),
                    'prof' => $prof,
                ];

                // The user first: the name collision (the only expected failure) must surface before anything else exists.
                $this->ok($this->api()->put('/rest/user-manager/user', [
                    'name' => $name,
                    'password' => $password,
                    'shared-users' => (string) max(1, (int) ($spec->ipLimit ?? 1)),
                    'comment' => self::commentWith((string) ($spec->note ?? ''), $terms),
                ]), 'createAccount');

                try {
                    if ($prof === null) {
                        $this->buildProfile($name, $terms);
                    }
                    $this->ok($this->api()->put('/rest/user-manager/user-profile', ['user' => $name, 'profile' => $prof ?? self::PREFIX.$name]), 'assignProfile');
                } catch (Throwable $e) {
                    // A user with no profile can authenticate and is never limited: take it all back.
                    try {
                        $this->deleteAccount($name);
                    } catch (Throwable) {
                    }
                    throw $e;
                }

                return LoginCredential::ensure($this->getAccount($name), $name, $password);
            },
            fn (string $name) => $this->tryFind($name),
            $spec->claim,
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        $user = $this->readUser($externalId);

        return $this->toResult($user, $this->usageOf($user), $this->stateOf($externalId));
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $user = $this->readUser($externalId);
        $terms = self::termsOf($user);
        $expiry = CarbonImmutable::instance($newExpiry);

        $state = $this->stateOf($externalId);
        $lapsed = ($state['state'] ?? '') === 'used' || ($terms['exp'] > 0 && $terms['exp'] < time());

        if ($terms['prof'] !== null) {
            // One renewal = one FULL profile period. Anything else (a grace of two days, «+3 days», a custom length)
            // would grant a whole extra period on the router while the bot recorded the difference: refused, before
            // anything is written.
            $validity = $this->profileValidity($terms['prof']);
            $delta = $expiry->getTimestamp() - ($lapsed || $terms['exp'] <= 0 ? time() : $terms['exp']);
            if ($validity === null || abs($delta - $validity) > 86400) {
                throw UnsupportedPanelOperation::for('MikroTik', 'change the length of an account on a seller profile by anything but a whole renewal of that profile',
                    'Renew it with a plan as long as the profile, or change it in User Manager itself.');
            }
            // The seller's own profile: the router's end date is that profile's validity, so a renewal is the
            // profile assigned again — fresh when the old one is spent, queued behind the running one otherwise.
            if ($lapsed) {
                foreach ($this->rows('/rest/user-manager/user-profile', ['user' => $externalId]) as $row) {
                    $this->deleteRow('/rest/user-manager/user-profile/', $row);
                }
            }
            if ($expiry->getTimestamp() > time()) {
                $this->ok($this->api()->put('/rest/user-manager/user-profile', ['user' => $externalId, 'profile' => $terms['prof']]), 'extend');
            }
            if ($lapsed) {
                $terms['start'] = time();
            }
        } else {
            $profile = self::PREFIX.$externalId;
            if ($lapsed && $expiry->getTimestamp() > time()) {
                // An expired user-profile will not run again: drop it and assign the profile afresh, counting from now.
                $terms['start'] = time();
                $this->setValidity($profile, $expiry->getTimestamp() - $terms['start']);
                foreach ($this->rows('/rest/user-manager/user-profile', ['user' => $externalId]) as $row) {
                    $this->deleteRow('/rest/user-manager/user-profile/', $row);
                }
                $this->ok($this->api()->put('/rest/user-manager/user-profile', ['user' => $externalId, 'profile' => $profile]), 'extend');
            } else {
                $this->setValidity($profile, max(60, $expiry->getTimestamp() - $terms['start']));
            }
        }

        $terms['exp'] = $expiry->getTimestamp();
        $this->writeTerms($user, $terms);

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $user = $this->readUser($externalId);
        $terms = self::termsOf($user);

        // An unlimited account has no cap to raise.
        if ($terms['gb'] > 0 && $extraGb > 0) {
            return $this->setDataLimit($externalId, $terms['gb'] + $extraGb);
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $user = $this->readUser($externalId);
        $terms = self::termsOf($user);
        $terms['gb'] = $dataLimitGb !== null && $dataLimitGb > 0 ? $dataLimitGb : 0;

        $this->applyLimit($externalId, $terms);
        $this->writeTerms($user, $terms);

        return $this->getAccount($externalId);
    }

    /** See the class docblock (2): the baseline moves to the current total; the router's counters are untouched. */
    public function resetTraffic(string $externalId): AccountResult
    {
        $user = $this->readUser($externalId);
        $terms = self::termsOf($user);
        $terms['base'] = $this->usageOf($user);

        $this->applyLimit($externalId, $terms);
        $this->writeTerms($user, $terms);

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $user = $this->readUser($externalId);
        $this->ok($this->api()->patch('/rest/user-manager/user/'.rawurlencode((string) $user['.id']), ['disabled' => $enabled ? 'false' : 'true']), 'setEnabled');

        return $this->getAccount($externalId);
    }

    /** `shared-users` — how many sessions the account may hold at once. */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        $user = $this->readUser($externalId);
        $this->ok($this->api()->patch('/rest/user-manager/user/'.rawurlencode((string) $user['.id']), ['shared-users' => (string) max(1, $ipLimit)]), 'setIpLimit');

        return $this->getAccount($externalId);
    }

    /** A new password: whatever was handed out before stops authenticating. */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $user = $this->readUser($externalId);
        $password = Str::lower(Str::random(10));
        $this->ok($this->api()->patch('/rest/user-manager/user/'.rawurlencode((string) $user['.id']), ['password' => $password]), 'revokeSubscription');

        return LoginCredential::ensure($this->getAccount($externalId), (string) $user['name'], $password);
    }

    public function deleteAccount(string $externalId): void
    {
        $profile = self::PREFIX.$externalId;
        $users = $this->rows('/rest/user-manager/user', ['name' => $externalId]);
        $shared = false;
        foreach ($users as $row) {
            $shared = $shared || self::termsOf($row)['prof'] !== null;
        }

        // The user first (the router drops its user-profiles with it); a 404 anywhere is «already gone».
        foreach ($users as $row) {
            $this->deleteRow('/rest/user-manager/user/', $row);
        }
        if ($shared) {
            return; // a seller's profile is theirs; only a per-account profile is ours to remove
        }
        foreach ($this->rows('/rest/user-manager/profile-limitation', ['profile' => $profile]) as $row) {
            $this->deleteRow('/rest/user-manager/profile-limitation/', $row);
        }
        foreach ($this->rows('/rest/user-manager/profile', ['name' => $profile]) as $row) {
            $this->deleteRow('/rest/user-manager/profile/', $row);
        }
        foreach ($this->rows('/rest/user-manager/limitation', ['name' => $profile]) as $row) {
            $this->deleteRow('/rest/user-manager/limitation/', $row);
        }
    }

    /** @return string[] users with a running session */
    public function listOnline(): array
    {
        try {
            $rows = $this->rows('/rest/user-manager/session', ['active' => 'true']);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $names = [];
        foreach ($rows as $row) {
            if (is_string($row['user'] ?? null) && $row['user'] !== '') {
                $names[$row['user']] = true;
            }
        }

        return array_keys($names);
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @param array{exp:int,gb:float|int,base:int,start:int,prof?:?string} $terms */
    private function buildProfile(string $name, array $terms): void
    {
        $profile = self::PREFIX.$name;
        $this->ok($this->api()->put('/rest/user-manager/profile', [
            'name' => $profile,
            'validity' => $terms['exp'] > 0 ? max(60, $terms['exp'] - $terms['start']).'s' : 'unlimited',
            'starts-when' => 'assigned',
        ]), 'createProfile');

        if ($terms['gb'] > 0) {
            $this->ok($this->api()->put('/rest/user-manager/limitation', [
                'name' => $profile,
                'transfer-limit' => (string) self::routerLimit($terms),
            ]), 'createLimitation');
            $this->ok($this->api()->put('/rest/user-manager/profile-limitation', ['profile' => $profile, 'limitation' => $profile]), 'linkLimitation');
        }
    }

    /**
     * Make the router's limitation say base + cap — or remove it when the account became unlimited, or make it
     * when an unlimited account is given a cap.
     *
     * @param  array{exp:int,gb:float|int,base:int,start:int}  $terms
     */
    private function applyLimit(string $name, array $terms): void
    {
        // A seller's own profile carries a limitation shared by every account on it; it is not ours to change.
        if (($terms['prof'] ?? null) !== null) {
            return;
        }
        $profile = self::PREFIX.$name;
        $limitation = $this->rows('/rest/user-manager/limitation', ['name' => $profile])[0] ?? null;

        if ($terms['gb'] <= 0) {
            foreach ($this->rows('/rest/user-manager/profile-limitation', ['profile' => $profile]) as $row) {
                $this->deleteRow('/rest/user-manager/profile-limitation/', $row);
            }
            if ($limitation !== null) {
                $this->deleteRow('/rest/user-manager/limitation/', $limitation);
            }

            return;
        }

        $bytes = (string) self::routerLimit($terms);
        if ($limitation !== null) {
            $this->ok($this->api()->patch('/rest/user-manager/limitation/'.rawurlencode((string) $limitation['.id']), ['transfer-limit' => $bytes]), 'setLimit');

            return;
        }

        $this->ok($this->api()->put('/rest/user-manager/limitation', ['name' => $profile, 'transfer-limit' => $bytes]), 'createLimitation');
        $this->ok($this->api()->put('/rest/user-manager/profile-limitation', ['profile' => $profile, 'limitation' => $profile]), 'linkLimitation');
    }

    /** The profile's validity in seconds, or null when it is unlimited, unreadable or not on the router. */
    private function profileValidity(string $profile): ?int
    {
        $row = $this->rows('/rest/user-manager/profile', ['name' => $profile])[0] ?? null;

        return is_array($row) ? self::durationSeconds($row['validity'] ?? null) : null;
    }

    /** RouterOS durations: «30d», «4w2d», «12h30m», «1d12:00:00», «720:00:00»; unlimited or zero is null. */
    public static function durationSeconds(mixed $text): ?int
    {
        $text = strtolower(trim((string) $text));
        if ($text === '' || $text === 'unlimited') {
            return null;
        }
        $total = 0;
        if (preg_match('/^(?:(\d+)d)?\s*(\d+):(\d{2}):(\d{2})$/', $text, $m) === 1) {
            $total = (int) ($m[1] ?? 0) * 86400 + (int) $m[2] * 3600 + (int) $m[3] * 60 + (int) $m[4];
        } elseif (preg_match('/^(?:(\d+)w)?(?:(\d+)d)?(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $text, $m) === 1) {
            $total = (int) ($m[1] ?? 0) * 604800 + (int) ($m[2] ?? 0) * 86400 + (int) ($m[3] ?? 0) * 3600 + (int) ($m[4] ?? 0) * 60 + (int) ($m[5] ?? 0);
        }

        return $total > 0 ? $total : null;
    }

    private function setValidity(string $profile, int $seconds): void
    {
        $row = $this->rows('/rest/user-manager/profile', ['name' => $profile])[0] ?? null;
        if ($row === null) {
            throw new PanelRequestFailed("MikroTik: profile {$profile} is not on the router.", 404);
        }
        $this->ok($this->api()->patch('/rest/user-manager/profile/'.rawurlencode((string) $row['.id']), ['validity' => max(60, $seconds).'s']), 'setValidity');
    }

    /** @param array{exp:int,gb:float|int,base:int,start:int,prof?:?string} $terms */
    private function writeTerms(array $user, array $terms): void
    {
        $this->ok($this->api()->patch('/rest/user-manager/user/'.rawurlencode((string) $user['.id']), [
            'comment' => self::commentWith(self::noteOf($user), $terms),
        ]), 'writeTerms');
    }

    /** What the router must count to: the baseline plus the plan's cap. */
    private static function routerLimit(array $terms): int
    {
        return (int) $terms['base'] + (int) round($terms['gb'] * self::GB);
    }

    /** @return array<string,mixed> a user row; a missing user is a 404, not an empty answer */
    private function readUser(string $name): array
    {
        $row = $this->rows('/rest/user-manager/user', ['name' => $name])[0] ?? null;
        if (! is_array($row) || ! isset($row['.id']) || ! hash_equals(mb_strtolower($name), mb_strtolower((string) ($row['name'] ?? '')))) {
            throw new PanelRequestFailed("MikroTik getAccount: no user «{$name}» on panel #{$this->panel->id}.", 404);
        }

        return $row;
    }

    private function tryFind(string $name): ?AccountResult
    {
        try {
            return $this->getAccount($name);
        } catch (Throwable) {
            return null;
        }
    }

    /** Total bytes the router counted for this user (upload + download). */
    private function usageOf(array $user): int
    {
        $res = $this->api()->post('/rest/user-manager/user/monitor', ['.id' => (string) $user['.id'], 'once' => true]);
        $rows = $this->ok($res, 'monitor');
        $row = is_array($rows) ? (array_is_list($rows) ? ($rows[0] ?? []) : $rows) : [];

        return (int) ($row['total-upload'] ?? 0) + (int) ($row['total-download'] ?? 0);
    }

    /** @return array<string,mixed> the account's user-profile row, or [] */
    private function stateOf(string $name): array
    {
        $rows = $this->rows('/rest/user-manager/user-profile', ['user' => $name]);
        // Several can exist (a renewal queues one behind the running one): the live one speaks for the account,
        // and «used» is only the answer when every one of them is spent.
        foreach (['running active', 'running'] as $state) {
            foreach ($rows as $row) {
                if (($row['state'] ?? '') === $state) {
                    return $row;
                }
            }
        }

        return $rows[0] ?? [];
    }

    /**
     * A print with a filter. The REST answer to a menu is a LIST; anything else (a gateway's own JSON, an
     * error object with a 200) is refused rather than read as «no rows» — an empty list means «not found».
     *
     * @param  array<string,string>  $filter
     * @return list<array<string,mixed>>
     */
    private function rows(string $path, array $filter = []): array
    {
        $res = $this->api()->get($path, $filter);
        if ($res->status() === 404) {
            // A print of a menu is never «not found» — the REST path or the package is wrong. Status 0: not an
            // answer about this account, so a bulk read counts it unreadable and never «vanished».
            throw new PanelRequestFailed('MikroTik print '.$path.' answered HTTP 404: '.$this->detail($res), 0);
        }
        $body = $this->ok($res, 'print '.$path);
        if (! is_array($body) || ! array_is_list($body)) {
            throw new RuntimeException("MikroTik: panel #{$this->panel->id} answered {$path} with something that is not a list.");
        }

        return array_values(array_filter($body, 'is_array'));
    }

    /** @param array<string,mixed> $row */
    private function deleteRow(string $path, array $row): void
    {
        if (! isset($row['.id'])) {
            return;
        }
        $res = $this->api()->delete($path.rawurlencode((string) $row['.id']));
        if (! $res->successful() && $res->status() !== 404) {
            throw new PanelRequestFailed('MikroTik delete failed (HTTP '.$res->status().'): '.$this->detail($res), $res->status());
        }
    }

    /** @return array{exp:int,gb:float|int,base:int,start:int,prof:?string} */
    private static function termsOf(array $user): array
    {
        $terms = ['exp' => 0, 'gb' => 0, 'base' => 0, 'start' => time(), 'prof' => null];
        $comment = (string) ($user['comment'] ?? '');
        $at = mb_strrpos($comment, self::TAG);
        if ($at !== false) {
            foreach (['exp', 'gb', 'base', 'start'] as $key) {
                if (preg_match('/\b'.$key.'=([0-9.]+)/', mb_substr($comment, $at), $m) === 1) {
                    $terms[$key] = $key === 'gb' ? (float) $m[1] : (int) $m[1];
                }
            }
            if (preg_match('/\bprof=(\S+)/', mb_substr($comment, $at), $m) === 1) {
                $terms['prof'] = rawurldecode($m[1]);
            }
        }

        return $terms;
    }

    private static function noteOf(array $user): string
    {
        $comment = (string) ($user['comment'] ?? '');
        $at = mb_strrpos($comment, self::TAG);

        return trim($at === false ? $comment : mb_substr($comment, 0, $at));
    }

    /** @param array{exp:int,gb:float|int,base:int,start:int,prof?:?string} $terms */
    private static function commentWith(string $note, array $terms): string
    {
        // The note carries customer-controlled text (a Telegram name): it must never be able to spell our own tag, or
        // «[jirjirak] exp=… gb=0» typed as a first name would become the account's terms.
        $note = trim(preg_replace('/\s+/', ' ', str_ireplace('[jirjirak', '[ jirjirak', $note)) ?? '');

        return trim(($note !== '' ? mb_substr($note, 0, 120).' ' : '')
            .sprintf('%s exp=%d gb=%s base=%d start=%d', self::TAG, $terms['exp'], rtrim(rtrim(number_format((float) $terms['gb'], 3, '.', ''), '0'), '.') ?: '0', $terms['base'], $terms['start'])
            .(($terms['prof'] ?? null) !== null ? ' prof='.rawurlencode((string) $terms['prof']) : ''));
    }

    private function safeUsername(string $label): string
    {
        $name = preg_replace(self::NAME_UNSAFE, '_', $label) ?? $label;
        // leave room for nothing: the profile prefix is on OUR objects, not on the user
        return str_pad(mb_substr(trim($name, '_.-'), 0, self::MAX_USERNAME), 3, '_');
    }

    /**
     * @param  array<string,mixed>  $user
     * @param  array<string,mixed>  $profileRow  the user-profile row, [] when it has none
     */
    private function toResult(array $user, int $total, array $profileRow): AccountResult
    {
        $terms = self::termsOf($user);
        $used = max(0, $total - $terms['base']);
        $cap = (float) $terms['gb'];
        $expiry = $terms['exp'] > 0 ? CarbonImmutable::createFromTimestamp($terms['exp'])->setTimezone(config('app.timezone')) : null;

        $disabled = in_array(strtolower((string) ($user['disabled'] ?? 'false')), ['true', 'yes'], true);
        $state = (string) ($profileRow['state'] ?? '');

        $status = 'active';
        if ($disabled) {
            $status = 'disabled';
        } elseif ($state === 'used' || ($expiry !== null && $expiry->isPast())) {
            $status = 'expired';
        } elseif ($cap > 0 && $used >= (int) round($cap * self::GB)) {
            $status = 'limited';
        }

        return new AccountResult(
            externalId: (string) $user['name'],
            subscriptionUrl: null,
            // No password on the read = no credential reported (never «login://name:»): the sync keeps what it stored.
            configs: ($user['password'] ?? '') !== '' ? [LoginCredential::make((string) $user['name'], (string) $user['password'])] : [],
            usedTrafficBytes: $used,
            dataLimitGb: $cap > 0 ? round($cap, 3) : null,
            expiresAt: $expiry,
            status: $status,
            raw: ['id' => $user['.id'] ?? null, 'username' => $user['name'], 'state' => $state],
            ipLimit: is_numeric($user['shared-users'] ?? null) ? (int) $user['shared-users'] : null,
        );
    }

    /** The router answers errors as `{"error":400,"message":"Bad Request","detail":"failure: …"}`. */
    private function detail(Response $res): string
    {
        $detail = $res->json('detail');
        $message = $res->json('message');
        $text = trim(implode(': ', array_filter([is_string($message) ? $message : null, is_string($detail) ? $detail : null])));
        if ($text === '') {
            $text = self::briefBody($res->body());
        }
        // «already have user with such name» is a name collision; say it in the words createUnderFreeName() reads.
        if (stripos($text, 'already have') !== false) {
            $text .= ' (already exists)';
        }

        return Str::limit($text, self::DETAIL_MAX);
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful()) {
            // A refused credential holds for the next request too (a bulk read stops at the first), like a failed login.
            throw new PanelRequestFailed(sprintf('MikroTik %s failed (HTTP %d): %s', $op, $res->status(), $this->detail($res)), $res->status(), $res->status() === 401);
        }

        return $res->json();
    }
}
