<?php

namespace App\Panels\WgPanel;

use App\Models\Account;
use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * «Jirjirak WireGuard» (WGPanel) — a WireGuard panel built for this bot, read against its own
 * openapi.yaml (the panel's /openapi.yaml, v1.0.0).
 *
 * Five things shape this adapter:
 *
 *  1. **Every request is signed.** An API key (`X-API-Key` = key id) plus an HMAC of the method,
 *     path, timestamp and exact body (RequestSigner). The key id lives in `panels.username` and the
 *     secret in `panels.password` (encrypted), so the wizard's two credential steps fill them. The
 *     key only ever sees accounts it created itself (`owner_key_namespace`), which is what keeps the
 *     bot away from accounts an admin made by hand on the panel.
 *
 *  2. **The account id is a UUID the panel picks**, and it is the external id stored in
 *     `accounts.external_id`. Idempotency comes from `external_ref`, unique on the panel: a create
 *     retried after a lost answer is refused `external_ref_taken`, and the account is then found in
 *     the key's own list by that ref and adopted. The ref is per ORDER (AccountSpec::$reference), so
 *     finding it is proof the account is this order's.
 *
 *  3. **One account, many nodes.** Without a `node_id` the panel gives the account a peer on every
 *     eligible node; there is one location here, «auto». The `.conf` is per node, so configFiles()
 *     asks the panel's own steering for the node to hand out. Configs already point at the relay
 *     and the node's resolver — they are passed on byte for byte.
 *
 *  4. **Quota is decimal, the bot is not.** The panel counts a GB as 10⁹ bytes; every reader of
 *     `used_traffic_bytes` in the bot divides by 2³⁰ (alerts, ServiceDoctor, «سرویس‌های من»). The GB
 *     NUMBER is kept identical on both sides — a «5 GB» plan is 5×10⁹ bytes on the panel and reads
 *     «5 GB» in the bot — so the bytes handed to the bot are scaled into its unit (toBotBytes).
 *     Otherwise the panel cuts the customer off at «4.66 of 5 GB» and the 100% alert never fires.
 *
 *  5. **«Reset usage» is new on the panel.** A renewal that starts a fresh period zeroes the meter
 *     (resetTraffic) with `POST …/reset-usage`. A panel without it gets an OFFSET instead: the bytes already used when the
 *     period began, written into the account's own label on the panel (`… [jj-reset=…]`, the
 *     WGDashboard «[jirjirak]» notes idea). Usage is reported net of it, and the panel's quota is the
 *     sold cap plus it, so the panel still cuts the account off at exactly the right byte.
 *
 * Read against the panel's own source as well as its spec, three behaviours matter that the spec
 * leaves out: the account list is the OLDEST 200 and never shows a deleted account, a PATCH reads
 * `null` as «unchanged», and the signature is checked over the path the panel itself receives.
 * The panel now has the answers — `?external_ref=`, `?offset=`, `reset-usage`, the `clear_*` flags
 * and `last_handshake_at` — and each is used when present, with the older way kept for a panel not
 * yet upgraded (an unknown route answers a code-less 404; unknown params and fields are ignored).
 */
class WgPanelAdapter extends AbstractPanelAdapter
{
    public const DEFAULT_LOCATION = 'auto';

    private ?float $lastRequestAt = null;

    /** The panel's GB: decimal. */
    private const GB = 1_000_000_000;

    /** The bot's GB: every reader of used_traffic_bytes divides by this. */
    private const BOT_GB = 1_073_741_824;

    /**
     * «No cap», as far as a PATCH can say it. The panel's PATCH reads null as «unchanged»
     * (COALESCE), so a cap set once can never be cleared — only lifted out of reach. Anything at or
     * above these reads back as unlimited.
     */
    private const UNLIMITED_GB = 1_000_000;

    private const NO_DEVICE_LIMIT = 100_000;

    /** One page of the key's own list — the panel's cap. */
    private const LIST_LIMIT = 200;

    /** Pages read in one bulk pass: 10 000 accounts. */
    private const MAX_PAGES = 50;

    /** «Online»: a handshake this recent (the panel's own reports use the same window). */
    private const ONLINE_SECONDS = 180;

    private const OFFSET_TAG = '/\s*\[jj-reset=(\d+)\]\s*$/';

    /** Network errors and 5xx are retried this many times in all, each with a fresh signature. */
    private const ATTEMPTS = 3;

    /** A 429 is waited out this many times in all, per request; the panel guarantees nothing ran. */
    private const RATE_RETRIES = 3;

    /** The longest a single Retry-After is honoured. */
    private const RETRY_AFTER_CAP_SECONDS = 10;

    /** A gap between the requests of a bulk loop: the panel's default budget is 20 per second. */
    private const PACE_MS = 60;

    /** How long a panel that ignored `on_hold` stays on the «expiry_at» way before it is asked again. */
    private const NO_HOLD_TTL_DAYS = 1;

    /** Cursor restarts after `invalid_cursor`, before paging falls back to offsets. */
    private const CURSOR_RESTARTS = 2;

    private const RESET_MAP = ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'];

    /**
     * «شروع پس از اولین اتصال». The panel from v3 holds an account until its first handshake. An older
     * one ignores the fields, so createAccount() checks the answer and falls back to a plain expiry.
     *
     * Always true, because an order for a plan that starts on first use must never be REFUSED over it —
     * the fallback is the contract. What the plan editor is told is knownWithoutHold().
     */
    public function supportsDelayedStart(): bool
    {
        return true;
    }

    /**
     * Has this panel just shown that it ignores `on_hold` (v3 not deployed)? Remembered for a day, so the
     * plan editor stops offering «از اولین اتصال» on it and a create does not send fields it will ignore.
     */
    public function knownWithoutHold(): bool
    {
        return ! $this->isV3() && Cache::has($this->noHoldKey());
    }

    /**
     * Scheduled quota reset (`reset_strategy`) exists from v3 only, and an older panel silently ignores
     * the field — so it is promised only once this panel has shown it is v3.
     */
    public function supportedResetStrategies(): array
    {
        return $this->isV3() ? array_keys(self::RESET_MAP) : [];
    }

    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        $value = $this->resetUpdateValue($strategy, self::RESET_MAP, 'none');
        if ($value !== null) {
            $this->patch($externalId, ['reset_strategy' => $value], 'setResetStrategy');
        }
    }

    /** Has this panel shown the v3 account fields (`on_hold`)? Learned from any account it returned. */
    public function isV3(): bool
    {
        return (bool) ($this->panel->meta['wg_v3'] ?? false);
    }

    private function noHoldKey(): string
    {
        return 'wgpanel:no-hold:'.$this->panel->id;
    }

    /** Remember that an account answer carried the v3 fields, once per panel. */
    private function learnVersion(array $a): void
    {
        if (! array_key_exists('on_hold', $a) || $this->isV3() || ! $this->panel->exists) {
            return;
        }

        // One key, not the whole column: this copy of the row can be minutes old (a sync's), and writing
        // it back would erase whatever was stored since — the webhook a seller just registered.
        $this->panel->stampMeta(['wg_v3' => true]);
        Cache::forget($this->noHoldKey());
    }

    /**
     * An AUTHENTICATED read: `/healthz` answers without a key, so it would call a panel with a dead
     * or revoked key healthy.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->call('GET', '/api/v1/accounts', query: ['limit' => 1], attempts: 1);

            return new PanelHealth(
                reachable: $res->successful(),
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $res->successful() ? null : $this->failure($res, 'health')->getMessage(),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * One location: «every eligible node», which is how the panel is meant to be sold — it fans the
     * account out across the fleet and steers each client to the best node itself.
     */
    public function listLocations(): array
    {
        return [new LocationInfo(
            ref: self::DEFAULT_LOCATION,
            name: 'WireGuard (همهٔ نودها)',
            protocol: 'wireguard',
            network: 'udp',
        )];
    }

    // ── accounts ────────────────────────────────────────────────────────

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // «Start on first use»: the panel's own `on_hold` (v3), which refuses an `expiry_at` beside it.
        // A panel already known to ignore it is sent the date, as before.
        $held = $spec->isHeld() && ! $this->knownWithoutHold();
        $holdDays = $held ? (int) $spec->holdDays : null;
        $expiresAt = $held ? null : ($spec->expiresAt ?? ($spec->isHeld() ? CarbonImmutable::now()->addDays((int) $spec->holdDays) : null));

        $base = self::reference($spec);
        $payload = array_filter([
            // The panel's only free-text field, so the buyer note rides in it: «ali_1 | 115027650 | buy».
            'label' => self::labelFor($spec),
            'data_quota_gb' => $spec->dataLimitGb !== null && $spec->dataLimitGb > 0 ? round($spec->dataLimitGb, 9) : null,
            'expiry_at' => $expiresAt !== null ? self::rfc3339($expiresAt) : null,
            'on_hold' => $holdDays !== null ? true : null,
            'hold_duration_days' => $holdDays,
            'reset_strategy' => $this->resetValue($spec, self::RESET_MAP),
            'device_limit' => $spec->ipLimit !== null && $spec->ipLimit > 0 ? $spec->ipLimit : null,
            'bandwidth_limit_mbps' => is_numeric($spec->meta['bandwidth_limit_mbps'] ?? null) && (int) $spec->meta['bandwidth_limit_mbps'] > 0
                ? (int) $spec->meta['bandwidth_limit_mbps'] : null,
        ], fn ($v) => $v !== null);
        // «auto» (and no ref at all) is the panel's own fan-out; a node's UUID pins that one node.
        $node = strtolower(trim((string) $spec->locationRef));
        if ($node !== '' && $node !== self::DEFAULT_LOCATION) {
            if (! self::isUuid($node)) {
                throw new RuntimeException("WGPanel createAccount: location «{$spec->locationRef}» is neither «auto» nor a node id.");
            }
            $payload['node_id'] = $node;
        }

        for ($n = 1; $n <= 3; $n++) {
            $ref = $n === 1 ? $base : "{$base}#{$n}";

            try {
                return $this->afterCreate(
                    $this->ok($this->call('POST', '/api/v1/accounts', $payload + ['external_ref' => $ref]), 'createAccount'),
                    $holdDays,
                );
            } catch (WgPanelRequestFailed $e) {
                if ($e->errorCode !== 'external_ref_taken') {
                    throw $e;
                }
            }

            // Our own earlier attempt landed and its answer was lost: adopt it — never a deleted one,
            // which a panel that finds by ref returns too. Through the same check as a fresh answer: a
            // held create that an older panel took without `on_hold` is an account with no end date.
            $found = $this->findByRef($ref);
            if ($found !== null && ($found['status'] ?? null) !== 'deleted') {
                return $this->afterCreate($found, $holdDays);
            }

            // A deleted account keeps its ref for ever: this order's service is being built again after
            // a delete. Not found at all is the same on a panel that cannot find by ref (its list never
            // shows a deleted account), or a lost answer past the LIST_LIMIT it does show. Either way
            // the next ref: one row too many is the cheaper mistake (see AccountSpec::$claim).
            if ($found === null) {
                Log::warning('WGPanel createAccount: external_ref taken by an account this key cannot list; using the next one', [
                    'panel' => $this->panel->id, 'external_ref' => $ref,
                ]);
            }
        }

        throw new WgPanelRequestFailed("WGPanel createAccount failed (HTTP 409) [external_ref_taken]: every reference for «{$base}» is taken.", 409, 'external_ref_taken');
    }

    /**
     * The created account — and, when it was meant to be held, the proof that the panel could hold it.
     *
     * A panel without `on_hold` ignores the fields and answers without one: the account then exists with
     * NO end date, which must never be left standing. It is given the plain expiry the plan means (days
     * from now), the panel is remembered as one that cannot hold, and if even that write fails the
     * account is removed again so the retry does not adopt an unlimited one.
     *
     * @param  array<string,mixed>  $created
     */
    private function afterCreate(array $created, ?int $holdDays): AccountResult
    {
        if ($holdDays === null || array_key_exists('on_hold', $created)) {
            return $this->toResult($created);
        }

        Cache::put($this->noHoldKey(), true, now()->addDays(self::NO_HOLD_TTL_DAYS));
        $id = is_string($created['id'] ?? null) ? $created['id'] : '';
        try {
            return $this->toResult($this->patch($id, ['expiry_at' => self::rfc3339(CarbonImmutable::now()->addDays($holdDays))], 'createAccount'));
        } catch (Throwable $e) {
            try {
                $this->ok($this->call('DELETE', self::path($id)), 'createAccount');
            } catch (Throwable) {
                Log::error('WGPanel createAccount: an account made without an end date could not be removed', ['panel' => $this->panel->id, 'account' => $id]);
            }

            throw $e;
        }
    }

    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($this->account($externalId));
    }

    /**
     * One request for the whole page: the key lists only its own accounts. Past LIST_LIMIT the list
     * cannot be paged, so an id it did not return is then read one by one rather than called gone.
     */
    public function getAccounts(array $externalIds): array
    {
        $this->resetUnreadable();
        if ($externalIds === []) {
            return [];
        }

        try {
            ['rows' => $rows, 'complete' => $complete] = $this->listAll('getAccounts');
        } catch (Throwable $e) {
            // One refused list is one answer for every id on the page — a revoked key, a 5xx, a proxy
            // page. Asking per id instead turned it into a request and a logged exception per account,
            // on every pass, for as long as the key stayed dead.
            report($e);
            $this->markUnreadable(array_map('strval', $externalIds));

            return [];
        }

        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $byId[$row['id']] = $row;
            }
        }

        $out = [];
        $unlisted = [];
        foreach ($externalIds as $id) {
            $row = $byId[(string) $id] ?? null;
            if ($row !== null) {
                // The panel leaves deleted accounts out of the list; one that slips in is gone all the same.
                if (($row['status'] ?? null) !== 'deleted') {
                    try {
                        $out[(string) $id] = $this->toResult($row);
                    } catch (Throwable $e) {
                        report($e);
                        $this->markUnreadable([(string) $id]);
                    }
                }
            } elseif (! $complete) {
                // A panel that cannot page lists only its OLDEST accounts; past them, absence says nothing.
                $unlisted[] = (string) $id;
            }
        }

        if ($unlisted !== []) {
            $already = $this->unreadable;
            $out += parent::getAccounts($unlisted);
            $this->unreadable = array_merge($already, $this->unreadable);
        }

        return $out;
    }

    /**
     * Absolute: the bot always knows the date it sold.
     *
     * An account still waiting for its first connection has no date to move, and writing one would
     * start its clock (the panel activates it with that fixed date). Its hold is lengthened instead, to
     * the days the new date stands for from now — also absolute, so a retried renewal asks for the same
     * figure — and never below what the customer already holds.
     */
    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $current = $this->account($externalId);

        if (($current['on_hold'] ?? false) === true) {
            $days = (int) ceil(($newExpiry->getTimestamp() - now()->getTimestamp()) / 86400);
            $days = max($days, (int) ($current['hold_duration_days'] ?? 0), 1);
            if ($days !== (int) ($current['hold_duration_days'] ?? 0)) {
                $this->patch($externalId, ['hold_duration_days' => min($days, 3650)], 'extend');
            }

            return $this->revived($externalId);
        }

        $this->patch($externalId, ['expiry_at' => self::rfc3339($newExpiry)], 'extend');

        return $this->revived($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        // An unlimited account has no cap to raise, and setting one would REDUCE what it has.
        if (self::unlimited($this->account($externalId)) || $extraGb <= 0) {
            return $this->getAccount($externalId);
        }

        // Relative, so never retried here: a retry after a lost answer would add it twice.
        $this->ok($this->call('POST', self::path($externalId, '/renew'), ['add_quota_gb' => $extraGb], attempts: 1), 'addTraffic');

        return $this->revived($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        $offset = self::offset($this->account($externalId));

        if ($dataLimitGb !== null && $dataLimitGb > 0) {
            $this->patch($externalId, ['data_quota_gb' => round($dataLimitGb + $offset / self::GB, 9)], 'setDataLimit');
        } elseif (is_numeric($this->patch($externalId, ['clear_data_quota' => true], 'setDataLimit')['data_quota_bytes'] ?? null)) {
            // A panel without `clear_data_quota` ignores it (and a PATCH cannot null a field): lift
            // the cap out of reach instead.
            $this->patch($externalId, ['data_quota_gb' => self::UNLIMITED_GB], 'setDataLimit');
        }

        return $this->revived($externalId);
    }

    /**
     * Start a fresh period. A panel with `POST …/reset-usage` zeroes the meter itself (and lifts its
     * own «out of data» suspension). An older one cannot, so the bytes used so far become the offset
     * and the quota moves up by the same amount, so what is LEFT is the cap the bot sold — see the
     * class docblock (5).
     */
    public function resetTraffic(string $externalId): AccountResult
    {
        try {
            $a = $this->ok($this->call('POST', self::path($externalId, '/reset-usage')), 'resetTraffic');
        } catch (WgPanelRequestFailed $e) {
            // A key on a reseller account with a traffic credit may not reset (the credit counts
            // quota handed out); the offset way raises the quota instead, which spends that credit.
            if (! self::unknownRoute($e) && $e->errorCode !== 'reseller_reset_not_allowed') {
                throw $e;
            }
            $a = null;
        }

        if ($a !== null) {
            // An account reset the old way still carries its offset: take it off the label and the
            // quota both, or every later byte would be reported net of usage that was just zeroed.
            if (($old = self::offset($a)) > 0) {
                $patch = ['label' => self::bareLabel($a)];
                if (! self::unlimited($a)) {
                    $patch['data_quota_gb'] = round(max(0, (int) $a['data_quota_bytes'] - $old) / self::GB, 9);
                }
                $this->patch($externalId, $patch, 'resetTraffic');
            }

            return $this->revived($externalId);
        }

        return $this->offsetReset($externalId);
    }

    private function offsetReset(string $externalId): AccountResult
    {
        $a = $this->account($externalId);
        $used = (int) ($a['data_used_bytes'] ?? 0);
        $old = self::offset($a);
        $patch = ['label' => self::labelWith(self::bareLabel($a), $used)];
        if (! self::unlimited($a)) {
            $cap = max(0, (int) $a['data_quota_bytes'] - $old);
            $patch['data_quota_gb'] = round(($cap + $used) / self::GB, 9);
        }

        $this->patch($externalId, $patch, 'resetTraffic');

        return $this->revived($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        if ($enabled) {
            return $this->renew($externalId, null, null, enableOnly: true);
        }

        // Already off is the end state asked for — unless it is off for a reason of the panel's own,
        // which a switch-off by the shop must override so a later renewal does not revive it.
        $a = $this->account($externalId);
        if (($a['status'] ?? null) === 'suspended' && ($a['suspend_reason'] ?? null) === 'manual') {
            return $this->toResult($a);
        }

        return $this->toResult($this->ok($this->call('POST', self::path($externalId, '/suspend'), ['reason' => 'manual']), 'setEnabled'));
    }

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        if ($ipLimit > 0) {
            return $this->toResult($this->patch($externalId, ['device_limit' => $ipLimit], 'setIpLimit'));
        }

        $a = $this->patch($externalId, ['clear_device_limit' => true], 'setIpLimit');

        // Ignored by a panel without it — then the limit is lifted out of reach instead.
        return $this->toResult(is_int($a['device_limit'] ?? null) ? $this->patch($externalId, ['device_limit' => self::NO_DEVICE_LIMIT], 'setIpLimit') : $a);
    }

    /**
     * A new subscription link. The WireGuard key pair is the panel's to keep — it has no endpoint to
     * re-key — so a `.conf` that leaked keeps working until the account is deleted.
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        return $this->toResult($this->ok($this->call('POST', self::path($externalId, '/subscription/rotate')), 'revokeSubscription'));
    }

    public function deleteAccount(string $externalId): void
    {
        try {
            $this->ok($this->call('DELETE', self::path($externalId)), 'deleteAccount');
        } catch (WgPanelRequestFailed $e) {
            // Already gone is the desired end state.
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * `POST …/renew` — quota added on top, days added to the current expiry (or to now). The bot's
     * renewals write absolute values instead (extend/setDataLimit); this is the panel's own verb, for
     * the console check and for callers that want relative terms.
     */
    public function renew(string $externalId, ?float $addQuotaGb, ?int $extendDays, bool $enableOnly = false): AccountResult
    {
        $terms = array_filter([
            'add_quota_gb' => $addQuotaGb !== null && $addQuotaGb > 0 ? round($addQuotaGb, 9) : null,
            'extend_days' => $extendDays !== null && $extendDays > 0 ? $extendDays : null,
        ], fn ($v) => $v !== null);
        if (! $enableOnly && $terms !== []) {
            // Relative, so never retried here: a retry after a lost answer would add it twice.
            $this->ok($this->call('POST', self::path($externalId, '/renew'), $terms, attempts: 1), 'renew');
        }

        $a = $this->account($externalId);
        if (($a['status'] ?? null) === 'suspended') {
            try {
                $a = $this->ok($this->call('POST', self::path($externalId, '/enable')), 'setEnabled');
            } catch (WgPanelRequestFailed $e) {
                // An account the panel's own admin suspended can only be brought back by one. A
                // renewal's ReEnable must not fail the paid order over it: it stays off, said once.
                if ($e->errorCode !== 'account_suspended_by_admin') {
                    throw $e;
                }
                report($e);
            }
        }

        return $this->toResult($a);
    }

    /**
     * The panel has no fleet-wide «who is connected» read, only devices per account. So: the devices
     * of every live account in the list that has ever moved a byte (one never used cannot be online).
     *
     * The list is only the OLDEST LIST_LIMIT accounts, and the newest are exactly the ones «هنوز وصل
     * نشده‌اید» is about (NotifyInactiveCommand): on a full list, the bot's own accounts here that have
     * never been seen connecting are asked about as well, or every new customer on a big panel would
     * be told they never connected. Single attempts; a host that stops answering ends the pass.
     */
    public function listOnline(): array
    {
        try {
            ['rows' => $rows, 'complete' => $complete] = $this->listAll('listOnline', attempts: 1);
        } catch (Throwable) {
            return [];
        }

        // A panel that puts each account's latest handshake in the list answers it in the pages
        // already read — no request per account.
        if ($rows !== [] && array_key_exists('last_handshake_at', $rows[0])) {
            $since = now()->subSeconds(self::ONLINE_SECONDS);

            return array_values(array_map(fn ($r) => $r['id'], array_filter($rows, fn ($r) => ($r['status'] ?? null) === 'active'
                && ($at = self::time($r['last_handshake_at'] ?? null)) !== null && $at->greaterThanOrEqualTo($since))));
        }

        $ask = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row['status'] ?? null) === 'active' && (int) ($row['data_used_bytes'] ?? 0) > 0 && is_string($row['id'] ?? null)) {
                $ask[$row['id']] = true;
            }
        }
        if (! $complete && $this->panel->exists) {
            $unseen = Account::acrossTenants()->where('panel_id', $this->panel->id)->where('status', 'active')
                ->whereNull('last_connect_at')->latest('id')->limit(self::LIST_LIMIT)->pluck('external_id');
            foreach ($unseen as $id) {
                if (is_string($id) && self::isUuid($id)) {
                    $ask[$id] = true;
                }
            }
        }

        $out = [];
        foreach (array_keys($ask) as $id) {
            try {
                $devices = $this->ok($this->call('GET', self::path((string) $id, '/devices'), attempts: 1), 'listOnline');
            } catch (Throwable $e) {
                if (self::unreachable($e)) {
                    break;
                }

                continue;
            }

            if ((int) ($devices['active_devices'] ?? 0) > 0) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }

    /**
     * The account's `.conf`, for the node the panel's own steering recommends, sent on byte for byte
     * (Endpoint and DNS are the relay's and the node's, and are not ours to rewrite). Also marked for
     * a QR: the WireGuard app scans one.
     */
    public function configFiles(string $externalId): array
    {
        try {
            $a = $this->account($externalId);
            $peers = array_values(array_filter(is_array($a['peers'] ?? null) ? $a['peers'] : [], fn ($p) => is_array($p) && is_string($p['node_id'] ?? null)));
            $node = count($peers) > 1 ? $this->recommendedNode($externalId) ?? $peers[0]['node_id'] : null;
            $res = $this->call('GET', self::path($externalId, '/config'), query: $node !== null ? ['node_id' => $node] : []);
            $contents = $this->ok($res, 'configFiles', json: false);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        if (! str_contains($contents, '[Interface]') || ! str_contains($contents, '[Peer]')) {
            return [];
        }

        $nodeName = null;
        foreach ($peers as $p) {
            if ($node === null || $p['node_id'] === $node) {
                $nodeName = is_string($p['node_name'] ?? null) ? $p['node_name'] : null;
                break;
            }
        }
        // The official app names the tunnel after the file and accepts only [A-Za-z0-9_=+.-]{1,15}.
        $base = substr(trim((string) preg_replace('/[^A-Za-z0-9_=+.-]+/', '', self::serviceName($a)), '.-'), 0, 15);

        return [new ConfigFile(
            filename: ($base !== '' ? $base : 'wg-1').'.conf',
            contents: $contents,
            label: 'WireGuard'.($nodeName ? ' — '.$nodeName : ''),
            protocol: 'wireguard',
            qr: true,
        )];
    }

    /** Distinct source endpoints that handshaked in the last five minutes. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        try {
            $data = $this->ok($this->call('GET', self::path($externalId, '/devices')), 'devices');
        } catch (Throwable) {
            return null;
        }

        return is_int($data['active_devices'] ?? null) ? $data['active_devices'] : null;
    }

    /**
     * What this panel's version can do, read off its own answers — for `wgpanel:smoke`.
     *
     * Each entry is true/false, or null when the panel gave nothing to decide on (an empty account list
     * has no row to look at, so the account-level fields are read from `$accountId` when one is given).
     * `webhooks` is one of ok | forbidden (the key lacks the permission) | unsupported (an older panel) | error.
     *
     * @return array{rate_limit_headers: ?bool, rate_limit: ?int, cursor: bool, subscription_path: ?bool, subscription_url: ?bool, on_hold: ?bool, reset_strategy: ?bool, webhooks: string}
     */
    public function probeFeatures(?string $accountId = null): array
    {
        $list = $this->call('GET', '/api/v1/accounts', query: ['limit' => 1, 'cursor' => ''], attempts: 1);
        $body = $list->successful() && is_array($list->json()) ? $list->json() : [];
        $row = is_array($body['accounts'][0] ?? null) ? $body['accounts'][0] : null;
        if ($accountId !== null) {
            $row = $this->account($accountId);
        }

        try {
            $this->listWebhooks();
            $webhooks = 'ok';
        } catch (WgPanelRequestFailed $e) {
            $webhooks = match (true) {
                $e->status === 403 => 'forbidden',
                self::unknownRoute($e) => 'unsupported',
                default => 'error',
            };
        }

        return [
            'rate_limit_headers' => $list->header('X-RateLimit-Limit') !== '' ? true : ($list->successful() ? false : null),
            'rate_limit' => is_numeric($list->header('X-RateLimit-Limit')) ? (int) $list->header('X-RateLimit-Limit') : null,
            'cursor' => array_key_exists('next_cursor', $body),
            'subscription_path' => $row === null ? null : is_string($row['subscription_path'] ?? null) && $row['subscription_path'] !== '',
            'subscription_url' => $row === null ? null : is_string($row['subscription_url'] ?? null) && $row['subscription_url'] !== '',
            'on_hold' => $row === null ? null : array_key_exists('on_hold', $row),
            'reset_strategy' => $row === null ? null : array_key_exists('reset_strategy', $row),
            'webhooks' => $webhooks,
        ];
    }

    // ── webhooks (panel v3 + the `webhooks` key permission) ─────────────

    /**
     * The key's own webhooks. A panel without them answers a code-less 404/405 (see unknownRoute()), a key
     * without the `webhooks` permission a 403 `forbidden`; both surface as WgPanelRequestFailed.
     *
     * @return list<array<string,mixed>>
     */
    public function listWebhooks(): array
    {
        $items = $this->ok($this->call('GET', '/api/v1/webhooks'), 'listWebhooks')['items'] ?? [];

        return array_values(array_filter(is_array($items) ? $items : [], fn ($w) => is_array($w) && is_string($w['id'] ?? null)));
    }

    /**
     * Register an endpoint. The answer carries the signing `secret` — the one time it is ever shown.
     *
     * @param  list<string>  $events  empty = every event the key may receive
     * @return array<string,mixed>
     */
    public function createWebhook(string $url, array $events, string $description = ''): array
    {
        return $this->ok($this->call('POST', '/api/v1/webhooks', ['url' => $url, 'events' => array_values($events), 'description' => $description]), 'createWebhook');
    }

    /**
     * @param  array<string,mixed>  $fields  url, events, description, enabled
     * @return array<string,mixed>
     */
    public function updateWebhook(string $id, array $fields): array
    {
        return $this->ok($this->call('PATCH', self::webhookPath($id), $fields), 'updateWebhook');
    }

    /** @return array<string,mixed> the webhook with its NEW `secret` */
    public function rotateWebhookSecret(string $id): array
    {
        return $this->ok($this->call('POST', self::webhookPath($id, '/rotate-secret')), 'rotateWebhookSecret');
    }

    /** A signed `ping` sent to the endpoint right now; the answer is the delivery (status code, latency). */
    public function testWebhook(string $id): array
    {
        return $this->ok($this->call('POST', self::webhookPath($id, '/test'), attempts: 1), 'testWebhook');
    }

    /** Already gone is the end state asked for. */
    public function deleteWebhook(string $id): void
    {
        try {
            $this->ok($this->call('DELETE', self::webhookPath($id)), 'deleteWebhook', json: false);
        } catch (WgPanelRequestFailed $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }

    private static function webhookPath(string $id, string $suffix = ''): string
    {
        if (! self::isUuid($id)) {
            throw new WgPanelRequestFailed('WGPanel webhook failed (HTTP 404) [webhook_not_found]: not a webhook id.', 404, 'webhook_not_found');
        }

        return '/api/v1/webhooks/'.strtolower($id).$suffix;
    }

    /** A route this panel's version does not have — what a pre-webhook panel answers. */
    public static function lacksRoute(WgPanelRequestFailed $e): bool
    {
        return self::unknownRoute($e);
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @return array<string,mixed> the account, deleted ones answered as not found */
    private function account(string $externalId): array
    {
        $a = $this->ok($this->call('GET', self::path($externalId)), 'getAccount');
        if (($a['status'] ?? null) === 'deleted') {
            throw new WgPanelRequestFailed('WGPanel getAccount failed (HTTP 404) [account_not_found]: the account is deleted on the panel.', 404, 'account_not_found');
        }

        return $a;
    }

    /** @return array<string,mixed> */
    private function patch(string $externalId, array $fields, string $op): array
    {
        return $this->ok($this->call('PATCH', self::path($externalId), $fields), $op);
    }

    /**
     * After new terms: bring back an account the PANEL switched off for the terms just changed
     * (expired, out of data) — never one the shop or an abuse flag switched off.
     */
    private function revived(string $externalId): AccountResult
    {
        $a = $this->account($externalId);
        $reason = $a['suspend_reason'] ?? null;

        if (($a['status'] ?? null) === 'suspended' && in_array($reason, ['expired', 'quota_exceeded'], true) && self::withinTerms($a)) {
            $a = $this->ok($this->call('POST', self::path($externalId, '/enable')), 'enable');
        }

        return $this->toResult($a);
    }

    private static function withinTerms(array $a): bool
    {
        $expiry = self::time($a['expiry_at'] ?? null);
        if ($expiry !== null && $expiry->isPast()) {
            return false;
        }

        return ! is_numeric($a['data_quota_bytes'] ?? null) || (int) ($a['data_used_bytes'] ?? 0) < (int) $a['data_quota_bytes'];
    }

    private function recommendedNode(string $externalId): ?string
    {
        try {
            $nodes = $this->ok($this->call('GET', self::path($externalId, '/steer')), 'steer')['nodes'] ?? [];
        } catch (Throwable) {
            return null;
        }

        foreach (is_array($nodes) ? $nodes : [] as $n) {
            if (is_array($n) && ($n['recommended'] ?? false) === true && is_string($n['node_id'] ?? null)) {
                return $n['node_id'];
            }
        }

        return null;
    }

    /** @return array<string,mixed>|null */
    /**
     * The account holding this ref. A panel that knows `?external_ref=` answers with that one account,
     * deleted ones included; an older panel ignores the parameter and returns its plain list — the
     * oldest LIST_LIMIT live accounts — which is searched instead.
     *
     * @return array<string,mixed>|null
     */
    private function findByRef(string $ref): ?array
    {
        $rows = $this->ok($this->call('GET', '/api/v1/accounts', query: ['external_ref' => $ref, 'limit' => self::LIST_LIMIT]), 'createAccount')['accounts'] ?? [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && ($row['external_ref'] ?? null) === $ref) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every account this key can see, a page at a time.
     *
     * Keyset paging first (`?cursor=` — an empty value starts it; the panel answers `next_cursor`, null on
     * the last page). A panel without it ignores the parameter and answers no `next_cursor` at all; that
     * page is kept and the walk goes on with `?offset=`. An older panel still ignores offset too and
     * answers page one again, which is how it is recognised: then only the first page is known, and
     * `complete` says so. `invalid_cursor` (a cursor the panel no longer accepts) restarts from the top.
     *
     * @return array{rows: list<array<string,mixed>>, complete: bool}
     */
    private function listAll(string $op, int $attempts = self::ATTEMPTS): array
    {
        for ($restart = 0; $restart <= self::CURSOR_RESTARTS; $restart++) {
            try {
                return $this->listByCursor($op, $attempts);
            } catch (WgPanelRequestFailed $e) {
                if ($e->errorCode !== 'invalid_cursor') {
                    throw $e;
                }
            }
        }

        return $this->listByOffset($op, $attempts);
    }

    /** @return array{rows: list<array<string,mixed>>, complete: bool} */
    private function listByCursor(string $op, int $attempts): array
    {
        $rows = [];
        $cursor = '';
        $seen = [];

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $body = $this->ok($this->call('GET', '/api/v1/accounts', query: ['limit' => self::LIST_LIMIT, 'cursor' => $cursor], attempts: $attempts), $op);
            $page = self::accountRows($body['accounts'] ?? null, $op);

            if (! array_key_exists('next_cursor', $body)) {
                // No cursor support: this page is page one of the plain list, and offsets take over.
                return $pages === 0 ? $this->listByOffset($op, $attempts, $page) : ['rows' => [...$rows, ...$page], 'complete' => false];
            }

            array_push($rows, ...$page);
            $next = $body['next_cursor'];
            if (! is_string($next) || $next === '') {
                return ['rows' => $rows, 'complete' => true];
            }
            if (isset($seen[$next])) {
                return ['rows' => $rows, 'complete' => false];   // a cursor that does not advance
            }
            $seen[$next] = true;
            $cursor = $next;
        }

        return ['rows' => $rows, 'complete' => false];
    }

    /**
     * @param  list<array<string,mixed>>|null  $firstPage  page one when it has already been read
     * @return array{rows: list<array<string,mixed>>, complete: bool}
     */
    private function listByOffset(string $op, int $attempts, ?array $firstPage = null): array
    {
        $rows = [];
        $first = null;

        for ($offset = 0; $offset < self::LIST_LIMIT * self::MAX_PAGES; $offset += self::LIST_LIMIT) {
            if ($offset === 0 && $firstPage !== null) {
                $page = $firstPage;
            } else {
                $page = self::accountRows($this->ok($this->call('GET', '/api/v1/accounts', query: ['limit' => self::LIST_LIMIT, 'offset' => $offset], attempts: $attempts), $op)['accounts'] ?? null, $op);
            }

            if ($offset > 0 && $page !== [] && $page[0]['id'] === $first) {
                return ['rows' => $rows, 'complete' => false];   // the offset was ignored
            }
            $first ??= $page[0]['id'] ?? null;
            array_push($rows, ...$page);

            if (count($page) < self::LIST_LIMIT) {
                return ['rows' => $rows, 'complete' => true];
            }
        }

        return ['rows' => $rows, 'complete' => false];
    }

    /** @return list<array<string,mixed>> */
    private static function accountRows(mixed $page, string $op): array
    {
        if (! is_array($page) || ! array_is_list($page)) {
            throw new RuntimeException("WGPanel {$op}: the panel answered without a list of accounts.");
        }

        return array_values(array_filter($page, fn ($r) => is_array($r) && is_string($r['id'] ?? null)));
    }

    private function toResult(array $a): AccountResult
    {
        if (! is_string($a['id'] ?? null) || $a['id'] === '') {
            throw new RuntimeException('WGPanel: the panel answered without an account id.');
        }

        $offset = self::offset($a);
        $quota = self::unlimited($a) ? null : (int) $a['data_quota_bytes'];
        $this->learnVersion($a);
        // Waiting for the first handshake: live and connectable, with no end date until it starts.
        $onHold = ($a['on_hold'] ?? false) === true;
        $status = match ($a['status'] ?? null) {
            'active', 'on_hold' => 'active',
            'suspended' => match ($a['suspend_reason'] ?? null) {
                'expired' => 'expired',
                'quota_exceeded' => 'limited',
                default => 'disabled',
            },
            default => 'disabled',
        };
        $sub = is_string($a['subscription_url'] ?? null) && $a['subscription_url'] !== ''
            ? $a['subscription_url']
            : $this->absoluteSubUrl(is_string($a['subscription_path'] ?? null) ? $a['subscription_path'] : null);
        $peers = array_values(array_filter(is_array($a['peers'] ?? null) ? $a['peers'] : [], 'is_array'));

        return new AccountResult(
            externalId: $a['id'],
            subscriptionUrl: $sub,
            configs: [],
            usedTrafficBytes: self::toBotBytes(max(0, (int) ($a['data_used_bytes'] ?? 0) - $offset)),
            dataLimitGb: $quota !== null ? round(max(0, $quota - $offset) / self::GB, 3) : null,
            expiresAt: $onHold ? null : self::time($a['expiry_at'] ?? null),
            status: $status,
            notStarted: $onHold,
            holdDays: $onHold && is_numeric($a['hold_duration_days'] ?? null) ? (int) $a['hold_duration_days'] : null,
            locationRefs: [self::DEFAULT_LOCATION],
            raw: [
                'label' => self::bareLabel($a),
                'external_ref' => $a['external_ref'] ?? null,
                'status' => $a['status'] ?? null,
                'suspend_reason' => $a['suspend_reason'] ?? null,
                'device_limit_exceeded' => $a['device_limit_exceeded'] ?? null,
                'on_hold' => $onHold,
                'hold_deadline_at' => $a['hold_deadline_at'] ?? null,
                'activated_at' => $a['activated_at'] ?? null,
                'reset_strategy' => $a['reset_strategy'] ?? null,
                'next_reset_at' => $a['next_reset_at'] ?? null,
                'last_reset_at' => $a['last_reset_at'] ?? null,
                'subscription_path' => $a['subscription_path'] ?? null,
                'nodes' => array_values(array_filter(array_map(fn ($p) => $p['node_name'] ?? null, $peers), 'is_string')),
            ],
            ipLimit: is_int($a['device_limit'] ?? null) && $a['device_limit'] < self::NO_DEVICE_LIMIT ? $a['device_limit'] : 0,
        );
    }

    /**
     * A route this panel's version does not have: Go's mux answers 404 or 405 in plain text, which
     * carries no error code — unlike a real «not found», which says `account_not_found`.
     */
    private static function unknownRoute(WgPanelRequestFailed $e): bool
    {
        return in_array($e->status, [404, 405], true) && $e->errorCode === null;
    }

    /** No cap at all, or the sentinel a PATCH lifts a cap to (it cannot clear one). */
    private static function unlimited(array $a): bool
    {
        return ! is_numeric($a['data_quota_bytes'] ?? null) || (int) $a['data_quota_bytes'] >= self::UNLIMITED_GB * self::GB;
    }

    /** Panel bytes into the bot's unit, so the GB figure reads the same on both sides. */
    private static function toBotBytes(int $panelBytes): int
    {
        return (int) round($panelBytes * self::BOT_GB / self::GB);
    }

    private static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private static function rfc3339(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function offset(array $a): int
    {
        return preg_match(self::OFFSET_TAG, (string) ($a['label'] ?? ''), $m) ? (int) $m[1] : 0;
    }

    private static function bareLabel(array $a): string
    {
        return trim((string) preg_replace(self::OFFSET_TAG, '', (string) ($a['label'] ?? '')));
    }

    private static function labelFor(AccountSpec $spec): string
    {
        $note = trim((string) ($spec->note ?? ''));

        return mb_substr($note !== '' ? $spec->label.' | '.$note : $spec->label, 0, 120);
    }

    /** The service's own name: the label up to the buyer note. */
    private static function serviceName(array $a): string
    {
        return trim(explode(' | ', self::bareLabel($a), 2)[0]);
    }

    private static function labelWith(string $label, int $offset): string
    {
        return $offset > 0 ? "{$label} [jj-reset={$offset}]" : $label;
    }

    /** The order's idempotency key, or — for a caller with no order — the name it is creating. */
    private static function reference(AccountSpec $spec): string
    {
        $ref = trim((string) ($spec->reference ?? ''));

        return mb_substr($ref !== '' ? $ref : 'label:'.$spec->label, 0, 120);
    }

    private static function path(string $externalId, string $suffix = ''): string
    {
        // A UUID is the only id this panel hands out; anything else is not an account it can hold.
        if (! self::isUuid($externalId)) {
            throw new WgPanelRequestFailed('WGPanel getAccount failed (HTTP 404) [account_not_found]: not an account id this panel can hold.', 404, 'account_not_found');
        }

        return '/api/v1/accounts/'.strtolower($externalId).$suffix;
    }

    // ── transport ───────────────────────────────────────────────────────

    /**
     * One signed request, retried on a network error or a 5xx with a FRESH timestamp and signature.
     * The body is encoded once and those bytes are both signed and sent; a create's retry therefore
     * carries the same external_ref, which is what makes it safe.
     */
    private function call(string $method, string $path, ?array $payload = null, array $query = [], int $attempts = self::ATTEMPTS): Response
    {
        [$keyId, $secret] = $this->credentials();
        // `{}` for an empty body, never `[]`: the panel decodes into a struct and refuses an array.
        // A note with broken UTF-8 is mended rather than silently sending an empty body.
        $body = $payload === null ? '' : json_encode(
            $payload === [] ? new \stdClass : $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );

        $rateWaits = 0;

        for ($try = 1; ; $try++) {
            // Signed over the path alone: the panel checks the path IT receives, and its routes are
            // absolute, so any prefix in the address is a proxy's and has been stripped by then.
            // No redirects: one would turn a POST into a GET and the signature with it.
            $this->pace();
            $request = $this->client()->withoutRedirecting()->withHeaders(RequestSigner::headers($keyId, $secret, $method, $path, $body));
            if ($body !== '') {
                $request = $request->withBody($body, 'application/json');
            }

            try {
                $res = $request->send($method, $path, $query !== [] ? ['query' => $query] : []);
            } catch (ConnectionException $e) {
                if ($try >= $attempts) {
                    throw $e;
                }
                Sleep::for(300 * $try)->milliseconds();

                continue;
            }

            // Over the key's rate limit. The limiter runs after the signature check and BEFORE the
            // handler, so nothing was executed and a retry is safe for every method — a relative write
            // like renew included. It costs no network attempt, and it is signed afresh.
            if ($res->status() === 429 && $rateWaits < self::RATE_RETRIES) {
                $rateWaits++;
                $try--;
                Sleep::for(self::retryAfterMs($res))->milliseconds();

                continue;
            }

            if ($res->serverError() && $try < $attempts) {
                Sleep::for(300 * $try)->milliseconds();

                continue;
            }

            return $res;
        }
    }

    /** `Retry-After` in milliseconds: whole seconds as the panel sends them, one second when it sends none, capped. */
    private static function retryAfterMs(Response $res): int
    {
        $header = trim((string) $res->header('Retry-After'));
        $seconds = is_numeric($header) ? (float) $header : 1.0;

        return (int) (min(max($seconds, 0.0), self::RETRY_AFTER_CAP_SECONDS) * 1000);
    }

    /**
     * Keeps this adapter's own requests at least PACE_MS apart, so a bulk loop (a sync page, a per-account
     * read, an online scan) does not spend the key's whole burst. A lone request is never delayed.
     */
    private function pace(): void
    {
        if ($this->lastRequestAt !== null) {
            $wait = self::PACE_MS - (int) ((microtime(true) - $this->lastRequestAt) * 1000);
            if ($wait > 0) {
                Sleep::for($wait)->milliseconds();
            }
        }
        $this->lastRequestAt = microtime(true);
    }

    /**
     * The key id and secret the shop gave the add-panel wizard — the panel row's own, like every
     * other panel's login. There is no install-wide key: each shop signs with the key it made on
     * its own panel.
     *
     * @return array{0: string, 1: string}
     */
    private function credentials(): array
    {
        $keyId = trim((string) ($this->panel->username ?? ''));
        $secret = (string) ($this->panel->password ?? '');

        if ($keyId === '' || $secret === '') {
            throw new RuntimeException("WGPanel panel #{$this->panel->id} has no API key stored.");
        }

        return [$keyId, $secret];
    }

    /**
     * The decoded body of a success, or a WgPanelRequestFailed carrying the panel's code.
     *
     * @return ($json is true ? array<string,mixed> : string)
     */
    private function ok(Response $res, string $op, bool $json = true): array|string
    {
        if (! $res->successful()) {
            throw $this->failure($res, $op);
        }
        if (! $json) {
            return $res->body();
        }

        $data = $res->json();
        if (! is_array($data)) {
            throw new RuntimeException("WGPanel {$op}: the panel answered with something that is not JSON.");
        }

        return $data;
    }

    private function failure(Response $res, string $op): WgPanelRequestFailed
    {
        $code = $res->json('error.code');
        $code = match (true) {
            is_string($code) && $code !== '' => $code,
            $res->redirect() => 'redirected',
            $res->status() === 401 => 'unauthorized',
            default => null,
        };
        $message = $res->json('error.message');
        $message = match (true) {
            is_string($message) && $message !== '' => $message,
            $code === 'redirected' => 'the address redirects to '.$res->header('Location'),
            default => mb_substr($res->body(), 0, 300),
        };

        // The seller is told about the codes with a sentence (WgPanelErrors); the rest is for us.
        if (WgPanelErrors::persian($code, $message) === null && $code !== 'external_ref_taken') {
            Log::warning('WGPanel request refused', ['panel' => $this->panel->id, 'op' => $op, 'status' => $res->status(), 'code' => $code, 'message' => $message]);
        }

        return new WgPanelRequestFailed(
            sprintf('WGPanel %s failed (HTTP %d) [%s]: %s', $op, $res->status(), $code ?? '-', $message),
            $res->status(),
            $code,
        );
    }
}
