<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\FindsAccountsByCredential;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Contracts\SetsResetStrategy;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/** In-memory panel adapter for tests (no network). */
class FakePanelAdapter implements FindsAccountsByCredential, PanelAdapter, SetsResetStrategy
{
    /**
     * The panel this instance stands for, when the factory knows it.
     *
     * Optional so the dozens of `new FakePanelAdapter` in the suite keep working. It exists so a
     * test can make ONE panel of several refuse a create — which is the only way to exercise the
     * failover loop and the partial outcome it now records.
     */
    public function __construct(public readonly ?Panel $panel = null) {}

    /** @var array<int, LocationInfo>|null Per-test discovery result; null keeps the legacy default. */
    /**
     * Every static knob back to its declared default — called before each test (TestCase).
     *
     * These are process-wide, so a test that sets `$failPanelIds` and forgets to clear it poisons
     * every later test in the same worker: a filtered parallel run once failed twenty unrelated tests
     * with «fake panel #1 refused createAccount» because two files left it set. Resetting here, not
     * in each test's tearDown, is the only version that cannot be forgotten.
     */
    public static function resetState(): void
    {
        $class = new \ReflectionClass(self::class);
        $defaults = $class->getDefaultProperties();
        foreach ($class->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            if ($property->getDeclaringClass()->getName() === self::class && array_key_exists($property->getName(), $defaults)) {
                $property->setValue(null, $defaults[$property->getName()]);
            }
        }
    }

    public static ?array $locations = null;

    /** Steerable, so a test can model a panel that cannot honour «start after first use». */
    public static bool $delayedStart = true;

    public function supportsDelayedStart(): bool
    {
        return self::$delayedStart;
    }

    /** «نوع ریست حجم» the fake claims to run — every cycle, so the catalog offers them all. */
    public function supportedResetStrategies(): array
    {
        return ['day', 'week', 'month', 'year'];
    }

    /**
     * Every setResetStrategy() call as [externalId, strategy], so a renewal test can see whether the
     * panel was re-told the cycle.
     *
     * @var list<array{0:string,1:?string}>
     */
    public static array $resetStrategyWrites = [];

    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        self::$resetStrategyWrites[] = [$externalId, $strategy];
    }

    public function health(): PanelHealth
    {
        return new PanelHealth(reachable: true, latencyMs: 1);
    }

    /**
     * A panel that refuses to hand over its inbound list, so the sync's failure path is testable.
     *
     * A failing discovery is not the same as an empty one, and the two must not be confused: an
     * empty answer is REFUSED (nothing is marked missing) while a failure is recorded and re-thrown
     * without touching a single row. Both leave the last-known list alone; only the failure tells
     * the admin their credentials stopped working.
     */
    public static ?string $throwOnListLocations = null;

    public function listLocations(): array
    {
        if (self::$throwOnListLocations !== null) {
            throw new \RuntimeException(self::$throwOnListLocations);
        }

        return self::$locations ?? [new LocationInfo(ref: '1', name: 'Fake-DE', enabled: true)];
    }

    public function permissionGaps(): array
    {
        return [];
    }

    /**
     * Every spec createAccount() was handed, so a test can assert what the app ASKED the panel for.
     *
     * @var list<AccountSpec>
     */
    public static array $createdSpecs = [];

    /**
     * What the panel reports back as the client's attachment, or null for a panel that says nothing.
     *
     * Null is the default because most panel families do not echo it, and that is the fallback path
     * ProvisioningService::builtRefs() has to get right. A test that needs to model a panel which
     * attached the client to FEWER inbounds than it was handed — the partial outcome — sets this.
     *
     * @var list<string>|null
     */
    public static ?array $reportRefs = null;

    /**
     * Panel ids whose createAccount() throws, so a test can drive the failover loop.
     *
     * @var list<int>
     */
    public static array $failPanelIds = [];

    /** The message those failures carry (a cURL timeout, a refused connection, …); null for a plain refusal. */
    public static ?string $failMessage = null;

    /**
     * A panel whose own subscription service is switched off: no sub URL comes back, so delivery
     * falls to the individual configs (ConfigDelivery). Opt-in; reset it in the test that sets it.
     */
    public static bool $noSubscription = false;

    /**
     * One config URI per inbound the spec fans out to, the way a real multi-inbound panel answers —
     * instead of the single legacy fake config. Opt-in; reset it in the test that sets it.
     */
    public static bool $configPerRef = false;

    public function createAccount(AccountSpec $spec): AccountResult
    {
        self::$createdSpecs[] = $spec;

        $configs = ['vless://fake@host:443'];
        if (self::$configPerRef) {
            $refs = ($spec->meta['all_inbounds'] ?? false) ? (array) ($spec->meta['inbound_refs'] ?? []) : [];
            $refs = $refs !== [] ? $refs : [(string) $spec->locationRef];
            $configs = array_values(array_map(fn ($r) => 'vless://fake@host:443#in-'.$r, $refs));
        }

        if ($this->panel !== null && in_array((int) $this->panel->id, self::$failPanelIds, true)) {
            throw new \RuntimeException(self::$failMessage ?? "fake panel #{$this->panel->id} refused createAccount");
        }

        // Honour a held spec the way a real panel does: no expiry yet, and the duration handed back.
        // A fake that quietly ignored holdDays would let an end-to-end test pass whether or not the
        // feature worked.
        return new AccountResult(
            externalId: $spec->label,
            subscriptionUrl: self::$noSubscription ? null : 'https://sub.test/'.$spec->label,
            configs: $configs,
            usedTrafficBytes: 0,
            dataLimitGb: $spec->dataLimitGb,
            expiresAt: $spec->isHeld() ? null : $spec->expiresAt,
            status: 'active',
            notStarted: $spec->isHeld(),
            holdDays: $spec->holdDays,
            locationRefs: self::$reportRefs,
        );
    }

    /**
     * Ids a SINGLE read throws on — the real adapters' answer for «this client is not here».
     *
     * Its own list rather than reusing `$goneIds`, which describes the BULK read, where absence is
     * reported by leaving the id out of the result instead of raising. The probe in
     * ImportServiceScreen depends on the throwing shape: it walks the shop's panels asking each one
     * for the pasted identifier, and «not on this panel» IS the exception it catches to move on.
     *
     * @var list<string>
     */
    public static array $notOnPanel = [];

    /** Ids whose read fails like a slow or broken panel (HTTP 503) — not «no such client». */
    public static array $unreachableIds = [];

    public function getAccount(string $externalId): AccountResult
    {
        self::$getAccountCalls[] = $externalId;

        if (in_array($externalId, self::$unreachableIds, true)) {
            throw new PanelRequestFailed("fake panel: timed out reading [{$externalId}]", 503);
        }
        if (in_array($externalId, self::$notOnPanel, true)) {
            // As the real adapters say it: a 404 PanelRequestFailed (isNotFound()).
            throw new PanelRequestFailed("fake panel: no client [{$externalId}]", 404);
        }

        return new AccountResult($externalId, self::$subOf[$externalId] ?? null, self::$configsOf[$externalId] ?? [], 0, 10, Carbon::now()->addDays(30), 'active',
            locationRefs: self::$refsOf[$externalId] ?? null);
    }

    /**
     * The locations getAccount() reports per external id — a «👤 کاربر الگو» on the panel, say.
     *
     * @var array<string, list<string>>
     */
    public static array $refsOf = [];

    /** The config links getAccount() reports per external id — what an adoption proves ownership against. @var array<string, list<string>> */
    public static array $configsOf = [];

    /** The subscription URL getAccount() reports per external id (null by default). @var array<string, string> */
    public static array $subOf = [];

    /** The clients a config secret (UUID / password) belongs to on the fake panel. @var array<string, list<string>> */
    public static array $credentialOf = [];

    /** The clients a fixed subscription token (3x-ui subId) belongs to on the fake panel. @var array<string, list<string>> */
    public static array $subTokenOf = [];

    /** Make the secret search fail like a panel that is down. */
    public static bool $searchFails = false;

    /** Every secret or token searched for, in order. @var list<string> */
    public static array $searches = [];

    public function accountsWithCredential(string $secret): array
    {
        self::$searches[] = $secret;
        if (self::$searchFails) {
            throw new PanelRequestFailed('fake panel: search timed out', 503);
        }

        return self::$credentialOf[$secret] ?? [];
    }

    public function accountsWithSubscriptionToken(string $token): array
    {
        self::$searches[] = $token;
        if (self::$searchFails) {
            throw new PanelRequestFailed('fake panel: search timed out', 503);
        }

        return self::$subTokenOf[$token] ?? [];
    }

    /** A config link for `$id` that proves ownership of it (and registers it on the fake panel). */
    public static function linkFor(string $id): string
    {
        $link = 'vless://secret-'.$id.'-0123456789@host.test:443?type=tcp#'.$id;
        self::$configsOf[$id] = [$link];

        return $link;
    }

    /** Every external id passed to getAccount(), so a test can prove a bulk path avoided it. */
    public static array $getAccountCalls = [];

    /** Each getAccounts() batch, so a test can assert the page was read in ONE call. */
    public static array $getAccountsBatches = [];

    /**
     * Bulk read. Recorded rather than delegated per id, so the sync path's promise — one request
     * for the page instead of one (or two) per account — is actually testable.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        self::$getAccountsBatches[] = $externalIds;
        self::$lastAsked = $externalIds;

        $out = [];
        foreach ($externalIds as $id) {
            if (in_array($id, self::$unreadableIds, true)) {
                continue;   // read failed: absent from the result, and reported by unreadable()
            }
            if (in_array($id, self::$goneIds, true)) {
                continue;   // read fine, genuinely not on the panel
            }
            $out[$id] = new AccountResult($id, null, [], self::$usedBytes[$id] ?? 0, 10, self::$expiries[$id] ?? Carbon::now()->addDays(30), self::$statuses[$id] ?? 'active');
        }

        return $out;
    }

    /**
     * Ids whose read FAILS, as opposed to ids that are genuinely gone.
     *
     * The two produce an identical `getAccounts()` result — both are simply absent from it — which
     * is exactly why the distinction has to come from somewhere else, and why a test needs to be
     * able to model each one separately.
     *
     * @var list<string>
     */
    public static array $unreadableIds = [];

    /** Ids the panel answers about truthfully and does not have. @var list<string> */
    public static array $goneIds = [];

    /** @return list<string> */
    public function unreadable(): array
    {
        return array_values(array_intersect(self::$unreadableIds, self::$lastAsked));
    }

    /** @var list<string> */
    private static array $lastAsked = [];

    /**
     * Used-traffic the panel reports, keyed by external id.
     *
     * Steerable so the traffic-velocity signal is testable: it is computed from the DELTA between
     * two sync passes, which a fixed 0 can never produce.
     */
    public static array $usedBytes = [];

    /** The expiry the panel reports per id, for a test that needs one other than «30 days out». */
    public static array $expiries = [];

    /** The status the panel reports per id — `active` otherwise. */
    public static array $statuses = [];

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        return new AccountResult($externalId, null, [], 0, 10, $newExpiry, 'active');
    }

    /**
     * The adapter has no idea what the account's cap was, so it reports "unknown" (null) and lets
     * ProvisioningService apply its documented `old + extra` fallback. Returning a hardcoded
     * `10 + $extraGb` made every add-volume test assert a cap unrelated to the account under test.
     */
    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        return new AccountResult($externalId, null, [], 0, null, Carbon::now()->addDays(30), 'active');
    }

    /** Last absolute cap pushed, keyed by external id — so tests can assert what the panel was told. */
    public static array $dataLimits = [];

    /** Set to make setDataLimit() throw, mirroring a panel that rejects the ceiling write. */
    public static bool $failSetDataLimit = false;

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        if (self::$failSetDataLimit) {
            throw new \RuntimeException("fake panel: cannot set data limit [{$externalId}]");
        }

        self::$dataLimits[$externalId] = $dataLimitGb;

        return new AccountResult($externalId, null, [], 0, $dataLimitGb, Carbon::now()->addDays(30), 'active');
    }

    /**
     * Every external id whose traffic was reset.
     *
     * Recorded rather than inferred from $getAccountCalls, because the per-panel renewal modes are
     * defined as much by what they DO NOT touch as by what they do: «فقط زمان» must leave the meter
     * alone, and a test can only prove that against a call it can see.
     */
    public static array $resetTrafficCalls = [];

    public function resetTraffic(string $externalId): AccountResult
    {
        self::$resetTrafficCalls[] = $externalId;

        return $this->getAccount($externalId);
    }

    /** Set to make setEnabled() throw, mirroring a panel that rejects the call. */
    public static bool $failSetEnabled = false;

    /**
     * Every setEnabled() call as [externalId, enabled], so a test can see whether a service the bot
     * may not delete was at least switched off — the refund's answer for an adopted account.
     *
     * @var list<array{0:string,1:bool}>
     */
    public static array $enabledWrites = [];

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        if (self::$failSetEnabled) {
            throw new \RuntimeException("fake panel: cannot toggle [{$externalId}]");
        }

        self::$enabledWrites[] = [$externalId, $enabled];

        return new AccountResult($externalId, null, [], 0, 10, Carbon::now()->addDays(30), $enabled ? 'active' : 'disabled');
    }

    /** Last IP limit requested, keyed by external id — so tests can assert what was pushed. */
    public static array $ipLimits = [];

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        self::$ipLimits[$externalId] = $ipLimit;

        return $this->getAccount($externalId);
    }

    /** Set to make revokeSubscription() throw, mirroring a panel that refuses or is unreachable. */
    public static bool $failRevoke = false;

    /**
     * What the panel says the account is CALLED after the rotation, when it says anything.
     *
     * Null is «unchanged», which is what the x-ui family does: the client keeps its name and only
     * the sub token rotates. Hiddify is the other case — there the uuid IS the credential, so a
     * rotation renames the account and the app has to adopt the new id or every later call addresses
     * a user that no longer exists. An empty string models the adapter that returns nothing at all,
     * where adopting the answer would wipe the id the account is filed under.
     */
    public static ?string $revokeExternalId = null;

    /** The sub URL the panel reports back; '' models a panel that hands back nothing usable. */
    public static ?string $revokeSubscriptionUrl = null;

    /** The configs a rotation hands back, when a test needs them to be something other than vless. */
    public static ?array $revokeConfigs = null;

    public function revokeSubscription(string $externalId): AccountResult
    {
        if (self::$failRevoke) {
            throw new \RuntimeException("fake panel: cannot rotate [{$externalId}]");
        }

        return new AccountResult(
            self::$revokeExternalId ?? $externalId,
            self::$revokeSubscriptionUrl ?? 'https://sub.test/'.$externalId.'-new',
            self::$revokeConfigs ?? ['vless://rotated@host:443'],
            0,
            10,
            Carbon::now()->addDays(30),
            'active',
        );
    }

    /**
     * Set to make deleteAccount() throw — four of the six real adapters do exactly this when asked
     * to remove an account the panel no longer has, which is the ordinary case after an admin has
     * tidied up by hand.
     */
    public static bool $failDelete = false;

    /** Every id the app asked this panel to delete — so a test can assert what was NOT touched. */
    public static array $deleted = [];

    public function deleteAccount(string $externalId): void
    {
        if (self::$failDelete) {
            throw new \RuntimeException("fake panel: client [{$externalId}] not found");
        }

        self::$deleted[] = $externalId;
    }

    /**
     * Which external ids the panel reports as connected right now.
     *
     * Steerable because the sharing detector only probes a live device count for accounts the panel
     * already says are online — with this hardcoded to [], that whole path was untestable.
     */
    public static array $online = [];

    /**
     * `$online`, plus every account `$onlineIpCounts` claims has live devices.
     *
     * A real panel cannot report three connected IPs for a client and simultaneously leave it out
     * of its onlines list — the second answer is derived from the first. Deriving it here too keeps
     * the fake from being able to describe a state no panel can be in, which is what let a test set
     * a device count, never touch `$online`, and still exercise a code path that (correctly) only
     * probes accounts the panel says are connected.
     */
    public function listOnline(): array
    {
        return array_values(array_unique([
            ...self::$online,
            ...array_keys(array_filter(self::$onlineIpCounts, fn ($n) => (int) $n > 0)),
        ]));
    }

    /** Per-external-id connected IP counts tests can set to exercise IP-limit alerts. */
    public static array $onlineIpCounts = [];

    /**
     * Every external id the probe was actually SPENT on.
     *
     * The count this returns is cheap in a test and expensive in production — one HTTP request per
     * account, two on 3x-ui — so «was it asked at all?» is the assertion that protects the sync
     * job's request budget. Nothing else can observe a call that returns null.
     *
     * @var list<string>
     */
    public static array $probedIps = [];

    /**
     * Downloadable profiles. Steerable, so a delivery test can model a panel that sells
     * OpenVPN/WireGuard without reaching for the real vpn-ui adapter.
     *
     * @var list<ConfigFile>
     */
    public static array $configFiles = [];

    /** How many times the profiles were asked for — a delivery that should not reach the panel must not. */
    public static int $configFilesCalls = 0;

    /** @return list<ConfigFile> */
    public function configFiles(string $externalId): array
    {
        self::$configFilesCalls++;

        return self::$configFiles;
    }

    public function getOnlineIpCount(string $externalId): ?int
    {
        self::$probedIps[] = $externalId;

        return self::$onlineIpCounts[$externalId] ?? null;
    }
}
