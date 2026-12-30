<?php

namespace App\Panels\ThreeXui;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Concerns\XuiConventions;
use App\Panels\Contracts\AttachesLocations;
use App\Panels\Contracts\ControlsVisionFlow;
use App\Panels\Contracts\FindsAccountsByCredential;
use App\Panels\Contracts\GroupsClients;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Contracts\PlacesAccounts;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Support\ClientGroup;
use App\Support\DeviceMode;
use App\Support\Num;
use App\Support\VisionFlow;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 3x-ui (MHSanaei/3x-ui) 3.x — token-authenticated REST API.
 * Auth: Authorization: Bearer <API token> (Settings → Security → API Token).
 * Clients attach to one or more inbounds; a location's external_ref is an inbound id.
 *
 * The x-ui data conventions it shares with the alireza0 fork (negative-expiry delayed start,
 * Vision flow selection, subscription-URL assembly) live in XuiConventions.
 */
class ThreeXuiAdapter extends AbstractPanelAdapter implements AttachesLocations, ControlsVisionFlow, FindsAccountsByCredential, GroupsClients, ListsNodes, PlacesAccounts
{
    use ReadsNodes;
    use XuiConventions;

    private const GB = 1073741824; // 1024^3 bytes

    /** First 3x-ui whose `clients/links` reads managed hosts (3.4–3.7 built links from the legacy externalProxy). */
    private const HOST_LINKS_FIXED_IN = '3.8.0';

    /** Cached panel subscription settings (subEnable/subPort/subPath/subDomain/subURI). */
    private ?array $subSettingsCache = null;

    /** `hosts/list` → ids of the inbounds with an enabled managed host. See hostedInbounds(). */
    private ?array $hostedInboundsCache = null;

    /** `server/status` → `panelVersion`, '' once asked and not answered. See panelVersion(). */
    private ?string $panelVersionCache = null;

    /** `clients/list` keyed by email; cleared by every write below. See clientRows(). */
    private ?array $clientRowsCache = null;

    protected function api(): PendingRequest
    {
        return $this->client()->withToken($this->panel->token);
    }

    /**
     * Yes — encoded as a negative expiryTime; see expiryTimeFor().
     *
     * Not version-gated: the app already refuses to add a 3x-ui below 3.0.0 (it probes for the token
     * REST API when the panel is created), and the negative-expiry convention holds across 3.x.
     */
    /**
     * «نوع ریست حجم» — the per-client `trafficReset` cycle 3x-ui added in the 3.7 line
     * (never/hourly/daily/weekly/monthly). There is no yearly one.
     *
     * Not the older `reset` field: that one is «auto-renew after N days» — it extends the EXPIRY and
     * zeroes usage when the service ends, which on a paid plan would be handing out free months. An
     * older 3.x panel ignores the unknown key, so the plan screen says which version it needs.
     *
     * Renewal keeps it: carryForward() echoes `trafficReset` on every client update.
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return ['day', 'week', 'month'];
    }

    public function supportsDelayedStart(): bool
    {
        return true;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/panel/api/inbounds/list');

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
        $inbounds = $this->ok($this->api()->get('/panel/api/inbounds/list'), 'listLocations') ?? [];

        // `?? []` only guards a null `obj`, not a non-list one — and `success: true` is no promise of
        // shape. A fork with a different payload, or a reverse proxy answering with its own JSON,
        // hands a string to mapInbounds(array) and raises a TypeError. This is the second place in
        // this adapter where trusting the shape bit (getAccounts was the first): the catalog would
        // fail with an unreadable type error instead of «the panel answered something we can't use».
        if (! is_array($inbounds)) {
            throw new RuntimeException(sprintf(
                '3x-ui listLocations: panel #%d returned a non-list inbound payload (%s).',
                $this->panel->id,
                get_debug_type($inbounds),
            ));
        }

        return $this->mapInbounds($inbounds);
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        // Idempotent: if a client with this label already exists (e.g. a retried job
        // after a partial success), reuse it instead of POSTing a duplicate — which
        // 3x-ui rejects, permanently failing a paid order.
        if ($existing = $this->adoptable($spec, $spec->label, $this->tryGetAccount($spec->label))) {
            return $existing;
        }

        // Fetch inbounds once — used both to resolve the target set and to derive the
        // per-client `flow` for VLESS + Reality/TLS (Vision) inbounds.
        $locations = $this->listLocations();
        $byRef = [];
        foreach ($locations as $loc) {
            $byRef[(string) $loc->ref] = $loc;
        }
        // Narrowed to the locations the seller actually sells on — see sellableRefs(). Without it
        // «همه لوکیشن‌ها» handed out every inbound the panel exposes, including the ones the seller
        // had switched off for sale.
        $allIds = array_values(array_filter(array_map(
            fn ($ref) => (int) $ref,
            $this->sellableRefs($spec, array_map(fn (LocationInfo $l) => $l->ref, $locations)),
        )));

        // Normally attach to the plan's inbound; when the panel's "all-inbounds"
        // flag is set, attach the client to every location the shop sells on this panel.
        $inboundIds = ($spec->meta['all_inbounds'] ?? false)
            ? $allIds
            : array_values(array_filter([(int) $spec->locationRef]));

        // No inbound id on the plan (admin left it blank) → attach to EVERY inbound the panel
        // has, so a client is never created with an empty inbound set (3x-ui would silently
        // drop it, leaving a broken, config-less account).
        //
        // Except for an account nobody paid for. «Every inbound» on a free test is the shop's whole
        // catalogue given away — the seller who reported this had one inbound set aside as VIP and
        // watched the trial deliver it. A pinned spec (trial, emergency config) fails instead.
        if ($inboundIds === [] && ($spec->meta['pin_location'] ?? false)) {
            throw new RuntimeException(
                "3x-ui createAccount: [{$spec->label}] must be pinned to one inbound, but no inbound id "
                .'was resolved on panel #'.$this->panel->id.'.'
            );
        }
        if ($inboundIds === []) {
            $inboundIds = $allIds;
        }

        $client = [
            'email' => $spec->label,
            'totalGB' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'expiryTime' => self::expiryTimeFor($spec),
            'enable' => true,
            'tgId' => 0,
            // The panel's «Comment» box: who this is and how they bought it, for an admin reading the
            // panel rather than the bot.
            'comment' => (string) ($spec->note ?? ''),
        ];

        // The plan's device cap as limitIp, limitHwid or both — the panel's «محدودیت دستگاه».
        $client += $this->deviceFields(max(0, (int) ($spec->ipLimit ?? 0)));

        // «گروه کاربری»: which of the bot's servers this client was sold on, so a panel shared by a
        // volume and an unlimited product can be told apart from its own UI. A panel older than
        // groups (pre-3.4) ignores the unknown key.
        if (($group = ClientGroup::nameFor($this->panel)) !== null) {
            $client['group'] = $group;
        }

        if ($reset = $this->resetValue($spec, ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'])) {
            $client['trafficReset'] = $reset;
        }

        // Vision (xtls-rprx-vision) for VLESS over TCP+Reality/TLS or VLESS encryption: on its own
        // only when every VLESS inbound in the set can carry it, or wherever the seller switched
        // «🔐 Vision» on — see visionFlow().
        if ($flow = $this->visionFlow($inboundIds, $byRef)) {
            $client['flow'] = $flow;
        }

        // This panel answers a duplicate with HTTP 200 and `success: false`, so the conflict is only
        // in the message — see isNameConflict(). The pre-check at the top of this method and this
        // POST are still two round trips, and a paid order must not die in the gap between them.
        return $this->createUnderFreeName(
            $spec->label,
            function (string $name) use ($client, $inboundIds) {
                $this->ok($this->api()->post('/panel/api/clients/add', [
                    'client' => ['email' => $name] + $client,
                    'inboundIds' => $inboundIds,
                ]), 'createAccount');

                return $this->getAccount($name);
            },
            fn (string $name) => $this->tryGetAccount($name),
            $spec->claim,
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        // obj = { client: {...}, inboundIds: [...], usedTraffic: int, externalLinks: [] }
        $obj = $this->ok($this->api()->get('/panel/api/clients/get/'.rawurlencode($externalId)), 'getAccount') ?? [];
        $client = $obj['client'] ?? $obj;
        $links = $this->api()->get('/panel/api/clients/links/'.rawurlencode($externalId))->json('obj');

        // Epoch millis, 0 for "never", and negative for 3x-ui's start-on-first-use countdown —
        // parseExpiry() rejects all the non-dates rather than letting one become a 1970 expiry.
        $expiresAt = $this->parseExpiry($client['expiryTime'] ?? null, 'ms');
        $limitBytes = (int) ($client['totalGB'] ?? 0); // 3x-ui stores the byte cap under totalGB

        // Use the panel's OWN subscription link (3x-ui sub server), built from its
        // subscription settings + the client's subId.
        $subscriptionUrl = $this->buildSubUrl($client['subId'] ?? null);

        return new AccountResult(
            externalId: $externalId,
            subscriptionUrl: $subscriptionUrl,
            configs: $this->hostAwareLinks($client, $obj['inboundIds'] ?? null, is_array($links) ? array_values($links) : []),
            usedTrafficBytes: (int) ($obj['usedTraffic'] ?? 0),
            dataLimitGb: $limitBytes > 0 ? round($limitBytes / self::GB, 3) : null,
            expiresAt: $expiresAt,
            status: ($client['enable'] ?? true) ? 'active' : 'disabled',
            notStarted: self::isHeldExpiry($client['expiryTime'] ?? null),
            holdDays: self::holdDaysFromExpiry($client['expiryTime'] ?? null),
            // The inbounds this client is really on. `clients/get` answers with them alongside the
            // client, so the fan-out stops being invisible above this layer.
            locationRefs: AccountResult::refsFrom($obj['inboundIds'] ?? null),
            raw: $obj,
            // Same read-back as the bulk path, because this is not a dead end: AbstractPanelAdapter
            // calls it per id, and getAccounts() falls back to it both for a non-list payload and
            // for any id the inbound list omitted. Leaving it out meant a cap an admin changed in
            // the panel was refreshed on the bulk path and silently stale on the fallback.
            ipLimit: $this->capFrom($client),
        );
    }

    /**
     * The client fields for a device cap, per the panel's DeviceMode. `limitIp` is always present (it
     * is the pre-3.7 field and the update body is a full replace); `limitHwid` only when the mode
     * wants it AND the panel's version carries it — an older panel gets the IP cap instead of a
     * field it would ignore, and the version is only asked when HWID was chosen.
     *
     * @return array<string,int>
     */
    private function deviceFields(int $cap): array
    {
        $mode = isset($this->panel) ? DeviceMode::of($this->panel) : DeviceMode::IP;
        if ($mode !== DeviceMode::IP) {
            $mode = DeviceMode::effective($mode, $this->panelVersion());
        }

        $out = ['limitIp' => DeviceMode::usesIp($mode) ? $cap : 0];
        if (DeviceMode::usesHwid($mode)) {
            $out['limitHwid'] = $cap;
        }

        return $out;
    }

    /**
     * The cap a client record states, as the bot stores it in accounts.ip_limit. Under HWID the number
     * lives in `limitHwid`; a client created before the switch still has its cap in `limitIp`, and
     * reading 0 from the new field would zero the bot's copy on the next sync — so a 0 HWID falls
     * back to the IP cap. null = the panel did not say.
     *
     * @param  array<string,mixed>  $client
     */
    private function capFrom(array $client): ?int
    {
        $ip = array_key_exists('limitIp', $client) ? max(0, (int) $client['limitIp']) : null;
        if (! isset($this->panel) || DeviceMode::of($this->panel) !== DeviceMode::HWID) {
            return $ip;
        }
        $hwid = array_key_exists('limitHwid', $client) ? max(0, (int) $client['limitHwid']) : null;

        if (($hwid ?? 0) > 0) {
            return $hwid;
        }

        // The bulk list's copy of a client has no `limitHwid` at all. An IP cap of 0 there is not «no
        // cap», it is the field this panel does not use — and the sync wrote it over the real one.
        return $hwid === null && ($ip ?? 0) === 0 ? null : ($ip ?? $hwid);
    }

    /**
     * The client's links as its subscription serves them, on the 3x-ui versions whose `clients/links`
     * does not.
     *
     * 3.4 moved «which address a link points at» to managed hosts (the Hosts page) and dropped the
     * inbound's `externalProxy` from the form, but until 3.8 `clients/links` still built every link
     * from that now-hidden field while the sub server read the hosts. A seller who moved servers and
     * fixed the host got a working subscription and a bot handing out the dead address, with no way
     * to see why from the panel (seen on a live shop). `clients/subLinks` runs the sub server's own
     * code, so it is what the customer's app would have imported.
     *
     * Asked only where the two can differ: a panel past the fix, or a client on no inbound with an
     * enabled host, keeps the links it gave. subLinks answers for the whole subId, which a panel lets
     * several clients share, so only links carrying this client's own credential are taken — and
     * with none of them, the original links stand.
     *
     * @param  list<string>  $links
     * @return list<string>
     */
    private function hostAwareLinks(array $client, mixed $inboundIds, array $links): array
    {
        $subId = is_scalar($client['subId'] ?? null) ? trim((string) $client['subId']) : '';
        if ($subId === '') {
            return $links;
        }

        // Hosts before the version: a panel without them, most of them, is never asked the version
        // on a create (see VisionFlowTest).
        $hosted = $this->hostedInbounds();
        $on = is_array($inboundIds) ? array_map('intval', $inboundIds) : [];
        // No inbound list in the reply: any hosted inbound may be this client's.
        if ($hosted === [] || ($on !== [] && array_intersect($on, $hosted) === [])) {
            return $links;
        }

        $version = $this->panelVersion();
        if ($version !== '' && version_compare($version, self::HOST_LINKS_FIXED_IN, '>=')) {
            return $links;
        }

        $creds = array_values(array_filter(
            [$client['uuid'] ?? null, $client['id'] ?? null, $client['password'] ?? null, $client['auth'] ?? null],
            fn ($v) => is_string($v) && strlen(trim($v)) >= 6,
        ));
        if ($creds === []) {
            return $links;
        }

        try {
            $res = $this->api()->get('/panel/api/clients/subLinks/'.rawurlencode($subId));
            $sub = $res->successful() && $res->json('success') === true ? $res->json('obj') : null;
        } catch (Throwable $e) {
            report($e);

            return $links;
        }

        $own = array_values(array_filter(
            is_array($sub) ? $sub : [],
            fn ($link) => is_string($link) && self::linkCarries($link, $creds),
        ));

        return $own !== [] ? $own : $links;
    }

    /**
     * Inbound ids with at least one enabled managed host, read once per adapter. [] on a panel from
     * before hosts (3.4), where the route is a 404.
     *
     * @return list<int>
     */
    private function hostedInbounds(): array
    {
        if ($this->hostedInboundsCache !== null) {
            return $this->hostedInboundsCache;
        }

        try {
            $res = $this->api()->get('/panel/api/hosts/list');
            $list = $res->successful() && $res->json('success') === true ? $res->json('obj') : null;
        } catch (Throwable) {
            $list = null;
        }

        $ids = [];
        foreach (is_array($list) ? $list : [] as $host) {
            if (! is_array($host) || ! empty($host['isDisabled'])) {
                continue;
            }
            // One host row per inbound on 3.4–3.7; 3.8+ answers host GROUPS with an inboundIds list.
            foreach ([$host['inboundId'] ?? null, ...(array) ($host['inboundIds'] ?? [])] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[(int) $id] = (int) $id;
                }
            }
        }

        return $this->hostedInboundsCache = array_values($ids);
    }

    /**
     * Whether a share link carries one of these credentials: vmess has it inside its base64 JSON,
     * ss inside a base64 userinfo, vless/trojan/hysteria in the clear before the «@».
     *
     * @param  list<string>  $creds
     */
    private static function linkCarries(string $link, array $creds): bool
    {
        $body = (string) preg_replace('/#.*$/s', '', Str::after($link, '://'));
        $texts = [rawurldecode($body)];
        foreach ([$body, Str::before($body, '@')] as $part) {
            $decoded = base64_decode(strtr(rawurldecode($part), '-_', '+/'), true);
            if (is_string($decoded) && $decoded !== '') {
                $texts[] = $decoded;
            }
        }

        foreach ($creds as $cred) {
            foreach ($texts as $text) {
                if (str_contains($text, $cred)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Bulk read for the reconciliation path: ONE request for the whole page.
     *
     * 3x-ui's inbound list already carries everything a sync needs — `clientStats` has each client's
     * up/down/total/expiryTime/enable, and `settings.clients` has the subId behind its subscription
     * link. Asking per account instead cost two requests each (`clients/get` + `clients/links`), so
     * a 500-account page was 1 000 sequential round-trips and a 10 000-account panel took ten hours
     * of half-hourly runs to complete one pass.
     *
     * `configs` is deliberately left empty: the per-config URIs come from a separate per-account
     * endpoint, and a reconciliation pass has no reason to re-fetch links that have not changed —
     * SyncPanelAccountsJob keeps the stored configs when the result carries none.
     *
     * Falls back to the per-account path for any requested id the inbound list does not describe, so
     * a fork that omits clientStats degrades to the old behaviour rather than reporting zero usage
     * (which would read as "this customer used nothing" and silently reset their quota warnings).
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
            $inbounds = $this->ok($this->api()->get('/panel/api/inbounds/list'), 'getAccounts') ?? [];
        } catch (Throwable $e) {
            report($e);

            return parent::getAccounts($externalIds);
        }

        // `success: true` does not guarantee `obj` is a list.
        //
        // A fork that shapes the payload differently, or a reverse proxy that answers with its own
        // JSON body, both produce a truthy `success` and something that is not iterable — and the
        // two `foreach ($inbounds …)` loops below then raise a TypeError in the middle of a sync
        // pass, taking the whole page of 500 accounts with it. Falling back to the per-account path
        // is the same degradation this method already applies when the request itself fails.
        if (! is_array($inbounds)) {
            report(new RuntimeException(sprintf(
                '3x-ui getAccounts: panel #%d returned a non-list inbound payload (%s); falling back to per-account reads.',
                $this->panel->id,
                get_debug_type($inbounds),
            )));

            return parent::getAccounts($externalIds);
        }

        // subId and limitIp live in the inbound's `settings` blob, the usage totals in `clientStats`.
        $subIds = [];
        $caps = [];
        $out = [];

        foreach ($inbounds as $inbound) {
            $settings = $inbound['settings'] ?? null;
            if (is_string($settings)) {
                $settings = json_decode($settings, true) ?: [];
            }
            foreach ((is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
                $email = $client['email'] ?? null;
                if ($email !== null && isset($wanted[$email])) {
                    $subIds[$email] = $client['subId'] ?? null;
                    // Only when the panel actually stated one. A client record that omits the field
                    // is a panel that cannot tell us, which is not the same as «no cap» — see
                    // AccountResult::$ipLimit.
                    if (($cap = $this->capFrom($client)) !== null) {
                        $caps[$email] = $cap;
                    }
                }
            }
        }

        foreach ($inbounds as $inbound) {
            foreach ((array) ($inbound['clientStats'] ?? []) as $stat) {
                $email = $stat['email'] ?? null;
                if ($email === null || ! isset($wanted[$email]) || isset($out[$email])) {
                    continue;
                }

                // 3x-ui splits usage across two counters and caps on their sum.
                $used = (int) ($stat['up'] ?? 0) + (int) ($stat['down'] ?? 0);
                $limitBytes = (int) ($stat['total'] ?? 0);

                $out[$email] = new AccountResult(
                    externalId: $email,
                    subscriptionUrl: $this->buildSubUrl($subIds[$email] ?? null),
                    configs: [],
                    usedTrafficBytes: $used,
                    dataLimitGb: $limitBytes > 0 ? round($limitBytes / self::GB, 3) : null,
                    expiresAt: $this->parseExpiry($stat['expiryTime'] ?? null, 'ms'),
                    status: ($stat['enable'] ?? true) ? 'active' : 'disabled',
                    notStarted: self::isHeldExpiry($stat['expiryTime'] ?? null),
                    holdDays: self::holdDaysFromExpiry($stat['expiryTime'] ?? null),
                    raw: $stat,
                    ipLimit: $caps[$email] ?? null,
                );
            }
        }

        // Anything the list did not describe: ask for it individually rather than guess.
        $missing = array_values(array_diff($externalIds, array_keys($out)));

        return $missing === [] ? $out : $out + parent::getAccounts($missing);
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $this->updateClient($externalId, ['expiryTime' => $newExpiry->getTimestamp() * 1000]);

        return $this->getAccount($externalId);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        // Read the client once and hand it to updateClient, which would otherwise fetch the very
        // same record again — every volume top-up was paying for a duplicate round-trip.
        $client = $this->rawClient($externalId);
        $currentBytes = (int) ($client['totalGB'] ?? 0);

        // An unlimited account (totalGB == 0) must stay unlimited — never let a top-up
        // convert it into a capped one.
        if ($currentBytes > 0) {
            $this->updateClient($externalId, ['totalGB' => $currentBytes + $extraGb * self::GB], $client);
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        // Absolute set, so it can shrink as well as grow. 3x-ui reads totalGB = 0 as unlimited.
        $this->updateClient($externalId, [
            'totalGB' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ]);

        return $this->getAccount($externalId);
    }

    /** «نوع ریست حجم» on a live client — `trafficReset`, through the carry-forward update. */
    public function setResetStrategy(string $externalId, ?string $strategy): void
    {
        if ($value = $this->resetUpdateValue($strategy, ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly'], 'never')) {
            $this->updateClient($externalId, ['trafficReset' => $value]);
        }
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        $this->ok($this->api()->post('/panel/api/clients/resetTraffic/'.rawurlencode($externalId)), 'resetTraffic');

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        $this->updateClient($externalId, ['enable' => $enabled]);

        return $this->getAccount($externalId);
    }

    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        // 3x-ui enforces concurrent connections per client via `limitIp` and, from 3.7, registered
        // devices via `limitHwid` (0 = unlimited for both) — which of them is the panel's DeviceMode.
        $this->updateClient($externalId, $this->deviceFields(max(0, $ipLimit)));

        return $this->getAccount($externalId);
    }

    /**
     * A new password of the same kind, or null when the client has none. The 2022 shadowsocks ciphers take
     * a base64 key of an exact width, and a wrong one stops the whole inbound, so the width is kept.
     */
    private static function rotated(string $password): ?string
    {
        if ($password === '') {
            return null;
        }
        $key = base64_decode($password, true);

        return $key !== false && in_array(strlen($key), [16, 32], true) && base64_encode($key) === $password
            ? base64_encode(random_bytes(strlen($key)))
            : Str::random(max(16, min(64, strlen($password))));
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        // updateClient maps `id` → the UUID credential, so a new id rotates the vless/vmess
        // UUID; a new subId rotates the subscription URL. Both kill the leaked link/config.
        // A trojan or shadowsocks inbound knows the client by its password and hysteria by its auth:
        // left alone, those configs kept working after the customer was told they would not.
        $client = $this->rawClient($externalId);
        $this->updateClient($externalId, array_filter([
            'id' => (string) Str::uuid(),
            'subId' => Str::random(16),
            'password' => self::rotated((string) ($client['password'] ?? '')),
            'auth' => (string) ($client['auth'] ?? '') !== '' ? str_replace('-', '', (string) Str::uuid()) : null,
        ]), $client);

        return $this->getAccount($externalId);
    }

    public function deleteAccount(string $externalId): void
    {
        $this->ok($this->api()->post('/panel/api/clients/del/'.rawurlencode($externalId)), 'deleteAccount');
    }

    /**
     * Every client and the inbounds it is on, from `clients/list` — one call for the whole panel.
     *
     * An empty panel answers `obj: null` (Go's nil slice), which is an empty list. Anything else that
     * is not a list is refused: a proxy page or a fork's other shape is no answer, and the sync must
     * stop rather than act on it.
     *
     * @return array<string, list<string>>
     */
    public function attachments(): array
    {
        return array_map(fn (array $c) => AccountResult::refsFrom($c['inboundIds'] ?? null) ?? [], $this->clientRows());
    }

    /** `group` on each `clients/list` row — '' for none, and on a panel older than groups (pre-3.4). */
    public function clientGroups(): array
    {
        return array_map(fn (array $c) => is_scalar($c['group'] ?? null) ? trim((string) $c['group']) : '', $this->clientRows());
    }

    /**
     * `clients/groups/bulkAdd`: relabels the client row and its copy inside every inbound in one
     * transaction, creating the group if it is new. No Xray restart — a label is not a credential.
     */
    public function assignGroup(array $externalIds, string $group): array
    {
        $out = ['done' => [], 'skipped' => [], 'errors' => []];
        $group = trim($group);
        $emails = array_values(array_unique(array_filter(array_map('strval', $externalIds), fn ($e) => $e !== '')));
        if ($group === '' || $emails === []) {
            return $out;
        }

        $this->clientRowsCache = null;
        foreach (array_chunk($emails, 500) as $chunk) {
            $res = $this->api()->post('/panel/api/clients/groups/bulkAdd', ['emails' => $chunk, 'group' => $group]);
            if ($res->status() === 404) {
                $out['errors'][] = 'این نسخهٔ 3x-ui گروه کاربری ندارد (از نسخهٔ 3.4 به بعد).';

                break;
            }
            if (! $res->successful() || $res->json('success') !== true) {
                $out['errors'][] = '3x-ui groups/bulkAdd (HTTP '.$res->status().'): '.($res->json('msg') ?: mb_substr($res->body(), 0, 200));

                continue;
            }
            $out['done'] = [...$out['done'], ...$chunk];
        }

        return $out;
    }

    /**
     * The flow each client has on THIS inbound. `inbounds/get` carries the inbound's own copy of
     * every client — the one Xray runs — where `clients/list` only has one flow per client, and that
     * one is whichever inbound wrote last (the panel's own EffectiveFlow note).
     */
    public function inboundFlows(string $ref): array
    {
        $inbound = $this->ok($this->api()->get('/panel/api/inbounds/get/'.(int) $ref), 'inboundFlows');
        $settings = is_array($inbound) ? ($inbound['settings'] ?? null) : null;
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }
        if (! is_array($settings)) {
            throw new RuntimeException(sprintf('3x-ui inboundFlows: panel #%d returned no settings for inbound %s.', $this->panel->id, $ref));
        }

        $out = [];
        foreach ((array) ($settings['clients'] ?? []) as $client) {
            $email = is_array($client) && is_scalar($client['email'] ?? null) ? (string) $client['email'] : '';
            if ($email !== '') {
                $out[$email] = is_scalar($client['flow'] ?? null) ? trim((string) $client['flow']) : '';
            }
        }

        return $out;
    }

    /**
     * `clients/bulkAdjust` with a `flow` directive (3.4+). The panel walks every inbound of each
     * client and writes the flow only where the inbound can carry it; «none» clears it everywhere.
     * One Xray restart per batch, no change to UUID, subId or traffic.
     */
    public function setVisionFlow(array $externalIds, bool $on, ?string $flow = null): array
    {
        $out = ['done' => [], 'skipped' => [], 'errors' => []];
        $emails = array_values(array_unique(array_filter(array_map('strval', $externalIds), fn ($e) => $e !== '')));
        if ($emails === []) {
            return $out;
        }

        // Before 3.4 the route has no `flow`, ignores it and answers «no adjustment specified» —
        // which reads like our bug. Said plainly instead, when the panel tells us its version.
        $version = $this->panelVersion();
        if ($version !== '' && version_compare($version, VisionFlow::BULK_SINCE, '<')) {
            $out['errors'][] = 'این کار به 3x-ui نسخهٔ '.VisionFlow::BULK_SINCE." یا بالاتر نیاز دارد؛ نسخهٔ این پنل {$version} است.";

            return $out;
        }

        $this->clientRowsCache = null;
        foreach (array_chunk($emails, 200) as $chunk) {
            // A batch restarts Xray, and the client gives up after 15 s: the second of two batches
            // timing out used to throw away the first batch's result — which the panel HAD applied —
            // so the stored configs were never refreshed. A batch that throws is its own error line.
            try {
                $res = $this->api()->post('/panel/api/clients/bulkAdjust', [
                    'emails' => $chunk,
                    'addDays' => 0,
                    'addBytes' => 0,
                    'flow' => $on ? ($flow !== null && VisionFlow::isVariant($flow) ? $flow : VisionFlow::FLOW) : 'none',
                ]);
            } catch (Throwable $e) {
                report($e);
                $out['errors'][] = '3x-ui clients/bulkAdjust: '.Num::persian((string) count($chunk)).' کلاینت بی‌پاسخ ماند ('.mb_substr($e->getMessage(), 0, 120).') — دوباره اجرا کنید.';

                continue;
            }
            if (! $res->successful() || $res->json('success') !== true) {
                $out['errors'][] = '3x-ui clients/bulkAdjust (HTTP '.$res->status().'): '.($res->json('msg') ?: mb_substr($res->body(), 0, 200));

                continue;
            }

            $skipped = [];
            foreach ((array) $res->json('obj.skipped') as $row) {
                if (is_array($row) && is_scalar($row['email'] ?? null)) {
                    $skipped[(string) $row['email']] = true;
                }
            }
            foreach ($chunk as $email) {
                if (isset($skipped[$email])) {
                    $out['skipped'][] = $email;
                } else {
                    $out['done'][] = $email;
                }
            }
        }

        return $out;
    }

    /** 3.3 is the first 3x-ui that drops a client's flow on each inbound that cannot carry it. */
    protected function stripsFlowPerInbound(): bool
    {
        $version = $this->panelVersion();

        return $version !== '' && version_compare($version, VisionFlow::STRIPS_SINCE, '>=');
    }

    /** The panel's version for screens that gate a setting on it; '' when it will not say. */
    public function serverVersion(): string
    {
        return $this->panelVersion();
    }

    /**
     * «3.11.0», from `server/status` (every 3.x has it), '' when the panel will not say. Asked once per
     * adapter, and only by the decisions that depend on it (Vision stripping, hostAwareLinks()).
     */
    private function panelVersion(): string
    {
        if ($this->panelVersionCache !== null) {
            return $this->panelVersionCache;
        }

        try {
            $res = $this->api()->get('/panel/api/server/status');
            $version = $res->successful() ? $res->json('obj.panelVersion') : null;
        } catch (Throwable $e) {
            report($e);
            $version = null;
        }

        return $this->panelVersionCache = is_scalar($version) ? ltrim(trim((string) $version), 'vV') : '';
    }

    /**
     * The clients holding `$secret` as their config UUID or password — what a customer has in hand
     * when the configs they hold are named after the inbound rather than after them.
     *
     * `clients/list` (3.x) answers for the whole panel in one request. A build without it falls back
     * to the inbound list, whose `settings.clients` carry the same fields (the UUID as `id` there).
     *
     * @return list<string>
     */
    public function accountsWithCredential(string $secret): array
    {
        return $this->clientsWith($secret, ['uuid', 'id', 'password', 'auth']);
    }

    /** The clients whose `subId` — the token in their subscription link — is `$token`. @return list<string> */
    public function accountsWithSubscriptionToken(string $token): array
    {
        return $this->clientsWith($token, ['subId']);
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function clientsWith(string $secret, array $fields): array
    {
        if (strlen($secret) < 8) {
            return [];
        }

        try {
            $clients = array_values($this->clientRows());
        } catch (Throwable) {
            $clients = [];
            $inbounds = $this->ok($this->api()->get('/panel/api/inbounds/list'), 'clientsWith') ?? [];
            foreach (is_array($inbounds) ? $inbounds : [] as $inbound) {
                $settings = is_array($inbound) ? ($inbound['settings'] ?? null) : null;
                if (is_string($settings)) {
                    $settings = json_decode($settings, true) ?: [];
                }
                foreach ((is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
                    if (is_array($client)) {
                        $clients[] = $client;
                    }
                }
            }
        }

        $out = [];
        foreach ($clients as $client) {
            $email = is_array($client) && is_scalar($client['email'] ?? null) ? (string) $client['email'] : '';
            if ($email === '' || isset($out[$email])) {
                continue;
            }
            foreach ($fields as $field) {
                $value = $client[$field] ?? null;
                // `id` is the row number in clients/list and the UUID in an inbound's settings.
                if (is_string($value) && strlen($value) >= 8 && hash_equals($value, $secret)) {
                    $out[$email] = true;
                    break;
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * `clients/list`, keyed by email, read once per adapter until something here writes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function clientRows(): array
    {
        if ($this->clientRowsCache !== null) {
            return $this->clientRowsCache;
        }

        $clients = $this->ok($this->api()->get('/panel/api/clients/list'), 'clientList') ?? [];
        if (! is_array($clients) || ! array_is_list($clients)) {
            throw new RuntimeException(sprintf(
                '3x-ui clientList: panel #%d returned a non-list client payload (%s).',
                $this->panel->id,
                get_debug_type($clients),
            ));
        }

        $out = [];
        foreach ($clients as $client) {
            $email = is_array($client) && is_scalar($client['email'] ?? null) ? (string) $client['email'] : '';
            if ($email !== '') {
                $out[$email] = $client;
            }
        }

        return $this->clientRowsCache = $out;
    }

    /**
     * `clients/bulkAttach` (3.2+): every client keeps its UUID, subId and shared traffic row, and the
     * panel restarts Xray once for the batch. 3.1 only has the per-client `{email}/attach`, which is
     * what a 404 on the bulk route falls back to.
     */
    public function attachLocation(array $externalIds, string $ref): array
    {
        $this->clientRowsCache = null;

        return $this->membership('bulkAttach', 'attach', $externalIds, $ref);
    }

    public function detachLocation(array $externalIds, string $ref): array
    {
        $this->clientRowsCache = null;

        return $this->membership('bulkDetach', 'detach', $externalIds, $ref);
    }

    /** Attached before detached, so the client is never on no inbound at all. */
    public function placeAccount(string $externalId, array $refs): AccountResult
    {
        $have = $this->getAccount($externalId)->locationRefs ?? [];

        foreach (array_diff($refs, $have) as $ref) {
            $this->placed($externalId, $ref, $this->attachLocation([$externalId], $ref));
        }
        foreach (array_diff($have, $refs) as $ref) {
            $this->placed($externalId, $ref, $this->detachLocation([$externalId], $ref));
        }

        return $this->getAccount($externalId);
    }

    /** @param  array{done: list<string>, skipped: list<string>, errors: list<string>}  $outcome */
    private function placed(string $externalId, string $ref, array $outcome): void
    {
        if ($outcome['errors'] !== []) {
            throw new RuntimeException("3x-ui placeAccount [{$externalId}] on inbound {$ref}: ".implode(' · ', $outcome['errors']));
        }
    }

    /**
     * @param  list<string>  $externalIds
     * @return array{done: list<string>, skipped: list<string>, errors: list<string>}
     */
    private function membership(string $bulk, string $single, array $externalIds, string $ref): array
    {
        $out = ['done' => [], 'skipped' => [], 'errors' => []];
        $inbound = (int) $ref;
        $emails = array_values(array_unique(array_filter(array_map('strval', $externalIds), fn ($e) => $e !== '')));
        if ($inbound <= 0 || $emails === []) {
            return $out;
        }

        foreach (array_chunk($emails, 200) as $chunk) {
            $res = $this->api()->post('/panel/api/clients/'.$bulk, ['emails' => $chunk, 'inboundIds' => [$inbound]]);

            if ($res->status() === 404) {
                foreach ($chunk as $email) {
                    $one = $this->api()->post('/panel/api/clients/'.rawurlencode($email).'/'.$single, ['inboundIds' => [$inbound]]);
                    if ($one->successful() && $one->json('success') === true) {
                        $out['done'][] = $email;
                    } else {
                        $out['errors'][] = $email.': '.($one->json('msg') ?: 'HTTP '.$one->status());
                    }
                }

                continue;
            }

            if (! $res->successful() || $res->json('success') !== true) {
                $out['errors'][] = '3x-ui '.$bulk.' (HTTP '.$res->status().'): '.($res->json('msg') ?: mb_substr($res->body(), 0, 200));

                continue;
            }

            // {attached|detached, skipped, errors}. A skipped one is already where it was asked to be.
            $obj = (array) $res->json('obj');
            $done = (array) ($obj['attached'] ?? $obj['detached'] ?? []);
            $skipped = array_map('strval', (array) ($obj['skipped'] ?? []));
            $out['skipped'] = [...$out['skipped'], ...$skipped];
            $out['done'] = [...$out['done'], ...array_values(array_diff(array_map('strval', $done), $skipped))];
            $out['errors'] = [...$out['errors'], ...array_map('strval', (array) ($obj['errors'] ?? []))];
        }

        return $out;
    }

    /**
     * Who the panel says is connected right now.
     *
     * Two spellings, for the same reason CLIENT_IP_ROUTES has two: the 3.x rewrite moved the whole
     * client tree out of `/panel/api/inbounds`, and a fork that never followed it still answers at
     * the old address. Only the IP route was given the fallback, and this one was left asking a
     * single spelling — so on a panel serving the other tree it read a 404 as «nobody is online».
     *
     * That silence is expensive out of all proportion to its size. `observeConnections()` probes a
     * client's addresses ONLY for accounts this list names, so an empty list is not a degraded
     * signal, it is no signal: nothing samples a device reading and the connection
     * alert can never fire, on the one panel family that can supply either. Both features look
     * switched off while reporting themselves on.
     */
    public function listOnline(): array
    {
        foreach (self::ONLINE_ROUTES as $route) {
            try {
                $res = $this->api()->post($route);
            } catch (Throwable) {
                return [];
            }

            if ($res->status() === 404) {
                continue;
            }

            $obj = $res->json('obj');

            return is_array($obj) ? $obj : [];
        }

        return [];
    }

    /** Where each x-ui generation lists the clients currently connected, newest spelling first. */
    private const ONLINE_ROUTES = [
        '/panel/api/clients/onlines',
        '/panel/api/inbounds/onlines',
    ];

    /**
     * Where each x-ui generation serves a client's recorded source IPs, newest spelling first.
     *
     * The 3.x rewrite moved the route out of the inbounds tree: `/panel/api/inbounds/clientIps/`
     * is the 2.x address and every 3.x build answers at `/panel/api/clients/ips/` instead. Both
     * are tried because the first 404 is the only reliable way to tell which tree a panel serves —
     * the 2.x spelling is kept for forks that never followed the rewrite.
     */
    private const CLIENT_IP_ROUTES = [
        '/panel/api/clients/ips/',
        '/panel/api/inbounds/clientIps/',
    ];

    /**
     * How many distinct addresses a client's credentials have connected from — the device signal
     * behind the «you are at your connection limit» warning.
     *
     * This asked 3x-ui 2.x's route, which no supported panel serves: 3.0 moved it under
     * /panel/api/clients (see CLIENT_IP_ROUTES). Gin answers a missing route with a plain-text
     * 404, `->json('obj')` reads that as null, and null is this method's «the panel cannot tell
     * us» — so the answer was «unknown» for every account on every 3x-ui, which is the ONLY panel
     * family that can supply the signal at all. Sharing detection has been running on traffic
     * velocity alone and the ip-limit alert could never fire.
     *
     * Null is preserved for a genuinely unreadable answer: a missing signal must never be
     * mistaken for «zero devices connected», which reads as an idle, well-behaved account.
     */
    public function getOnlineIpCount(string $externalId): ?int
    {
        foreach (self::CLIENT_IP_ROUTES as $route) {
            try {
                $res = $this->api()->post($route.rawurlencode($externalId));
            } catch (Throwable) {
                return null; // transport failure — unknown, and not worth a second round-trip
            }

            if ($res->status() === 404) {
                continue; // not this panel's spelling of the route
            }

            return $this->countClientIps($res->json('obj'));
        }

        return null;
    }

    /**
     * Count distinct IPs across every shape the x-ui family answers with: 3.x returns
     * [{ip,time,node}, …], older builds a plain list of address strings, and some forks a
     * "No IP Record" sentinel or a newline/comma-joined string. Null = unreadable.
     */
    private function countClientIps(mixed $obj): ?int
    {
        if (is_array($obj)) {
            $ips = [];
            foreach ($obj as $entry) {
                // 3.x annotates each address with the node it was seen on. One device reaching two
                // nodes is still one device, so distinct addresses are counted, not rows.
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
                : count(array_unique(preg_split('/[\s,]+/', $t, -1, PREG_SPLIT_NO_EMPTY)));
        }

        return null;
    }

    /**
     * 3x-ui's update REPLACES the whole client, so we carry the current client's fields
     * onto the change set. We copy an explicit set of scalar fields — crucially id (the
     * VLESS/VMESS UUID = the credential), subId (drives the sub URL), flow and password —
     * rather than the raw object, because some raw fields come back in a shape the update
     * endpoint rejects: `allowedIPs` is a STRING on the client record and a LIST in the update
     * body, so echoing it verbatim fails the whole call on type. (The panel carries the
     * WireGuard/AmneziaWG credentials forward itself when they are absent, so leaving them out
     * is also the correct thing to do.) Preserving id/subId is what keeps a renew from
     * silently breaking the customer's installed config.
     *
     * Everything the PANEL owns and this bot never sets is echoed back by carryForward(): with
     * replace semantics, omitting a field is not «leave it alone», it is «set it to zero».
     */
    private function updateClient(string $email, array $changes, ?array $client = null): void
    {
        // $client lets a caller that has already read the record skip the re-read.
        $client ??= $this->rawClient($email);

        if (empty($client)) {
            throw new RuntimeException("3x-ui update failed: client [$email] not found.");
        }

        // The update endpoint expects the stock 3x-ui shape: `id` is the UUID *string*.
        // Some forks return a numeric row `id` plus the UUID in `uuid`, so we source the
        // credential from `uuid` first. We send an explicit, correctly-typed field set
        // (preserving id/subId/flow/password = the credential) rather than the raw client,
        // whose extra fields (e.g. allowedIPs as "") the endpoint rejects on type.
        $payload = array_merge([
            'id' => $client['uuid'] ?? $client['id'] ?? null,
            'email' => $email,
            'subId' => $client['subId'] ?? '',
            'flow' => $client['flow'] ?? '',
            'password' => $client['password'] ?? '',
            'limitIp' => (int) ($client['limitIp'] ?? 0),
            'totalGB' => (int) ($client['totalGB'] ?? 0),
            'expiryTime' => (int) ($client['expiryTime'] ?? 0),
            'enable' => (bool) ($client['enable'] ?? true),
            'tgId' => (int) ($client['tgId'] ?? 0),
            'reset' => (int) ($client['reset'] ?? 0),
        ], $this->carryForward($client), $changes);

        $this->ok($this->api()->post('/panel/api/clients/update/'.rawurlencode($email), $payload), 'update');
    }

    /**
     * The settings on a client that an ADMIN owns, echoed back so a bot-side write can't erase them.
     *
     * The update endpoint rebuilds the row from the body alone, so a field we don't send is stored
     * as its zero value rather than left alone. That already quietly emptied the panel's «Comment»
     * box — the note this adapter itself writes at creation, saying whose service the row is — on
     * the customer's first renew, together with the client's group and its `security`.
     *
     * 3.7 widened the same hole considerably: per-client HWID caps, calendar-day renewals
     * (`resetDay`), a cap on auto-renewals (`resetMax`) and a per-client traffic-reset cycle are
     * all new columns an admin sets in the panel UI and this bot knows nothing about — and every
     * extend / top-up / enable call would have reset each of them to «off».
     *
     * Only keys the panel actually returned are echoed, which is what keeps ONE payload valid
     * across the whole 3.x line in both directions: a 3.0 panel never mentions `limitHwid`, so we
     * never invent it, and a field a FUTURE release adds is preserved the day that release starts
     * returning it — with no version check anywhere to keep in step.
     *
     * @param  array<string,mixed>  $client
     * @return array<string,mixed>
     */
    private function carryForward(array $client): array
    {
        $out = [];

        foreach (['comment', 'security', 'group', 'adTag', 'trafficReset'] as $key) {
            if (isset($client[$key]) && is_scalar($client[$key])) {
                $out[$key] = (string) $client[$key];
            }
        }

        foreach (['limitHwid', 'resetDay', 'resetMax', 'trafficResetDay'] as $key) {
            if (isset($client[$key]) && is_numeric($client[$key])) {
                $out[$key] = (int) $client[$key];
            }
        }

        // VLESS reverse-proxy settings: an object on the record and an object in the update body,
        // so it round-trips as-is. The panel sends null when unset, which is left out rather than
        // sent back as a shape the endpoint would have to interpret.
        if (is_array($client['reverse'] ?? null) && $client['reverse'] !== []) {
            $out['reverse'] = $client['reverse'];
        }

        return $out;
    }

    /** Panel subscription settings (cached per adapter instance). POST, not GET. */
    protected function subSettings(): array
    {
        if ($this->subSettingsCache !== null) {
            return $this->subSettingsCache;
        }
        try {
            $res = $this->api()->post('/panel/api/setting/all');
            $obj = $res->successful() ? $res->json('obj') : null;
        } catch (Throwable) {
            $obj = null;
        }

        return $this->subSettingsCache = is_array($obj) ? $obj : [];
    }

    private function rawClient(string $email): array
    {
        $obj = $this->ok($this->api()->get('/panel/api/clients/get/'.rawurlencode($email)), 'getClient') ?? [];

        return $obj['client'] ?? [];
    }

    /** Return the account if a client with this label already exists, else null (never throws). */
    private function tryGetAccount(string $externalId): ?AccountResult
    {
        try {
            $res = $this->api()->get('/panel/api/clients/get/'.rawurlencode($externalId));
            $obj = $res->successful() && $res->json('success') === true ? $res->json('obj') : null;
            $client = is_array($obj) ? ($obj['client'] ?? $obj) : null;

            if (! empty($client['email'])) {
                return $this->getAccount($externalId);
            }
        } catch (Throwable) {
            // not found / transient — caller will create
        }

        return null;
    }

    /** Assert a {success,msg,obj} 3x-ui response and return obj. */
    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful() || $res->json('success') !== true) {
            throw new PanelRequestFailed(sprintf(
                '3x-ui %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $res->json('msg') ?: $res->body(),
                // 0 rather than 200 when the refusal came as `success: false` on an HTTP 200 — that is
                // the fork's normal «no», it carries no status, and «no status» has to read as «no
                // answer» so getAccounts() never counts it as a vanished service…
            ), $res->successful() ? (self::saysRecordNotFound($res) ? 404 : 0) : $res->status());
        }

        return $res->json('obj');
    }

    /**
     * …except the one `success: false` that IS an answer: «Obtain (record not found)».
     *
     * The panel wraps the database error in its localised verb («Obtain», «دریافت», …), but the part
     * in parentheses is GORM's `ErrRecordNotFound` text and is never translated. It means the client
     * row does not exist — the definitive «no such account». Filed as «no answer», a client deleted
     * on the panel was re-asked about every pass for ever and never counted as missing: a panel
     * with deleted accounts polled each of them dozens of times a day.
     */
    private static function saysRecordNotFound(Response $res): bool
    {
        $msg = $res->json('msg');

        return is_string($msg) && str_contains(mb_strtolower($msg), 'record not found');
    }
}
