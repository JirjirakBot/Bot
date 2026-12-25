<?php

namespace App\Panels\WgDashboard;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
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
 * WGDashboard (donaldzou/WGDashboard, v4.x) — a dashboard over plain WireGuard and AmneziaWG.
 *
 * Read against the panel's own source (src/dashboard.py and modules/, v4.3.3). Four ways it is unlike
 * every other panel here, and each one shapes this adapter:
 *
 *  1. **A peer is a public key inside a configuration.** Every call names the configuration
 *     (`/api/addPeers/wg0`) and the peer by its key, so the external id carries both:
 *     `wg0:<base64 public key>`. A location is a configuration (an interface, `wg0`); its name is the
 *     ref because that is what the API addresses — there is no numeric id.
 *
 *  2. **There is no expiry or data cap on a peer.** The panel enforces both through «schedule jobs»
 * (`PeerScheduleJob`, see job()): «if date > X then restrict», «if total_data > N GB then restrict».
 *     A job that fires is DELETED, and a restricted peer's remaining jobs are swept away as failing —
 *     so after the panel has acted, the panel no longer knows why. The terms are therefore also
 *     written into the peer's `notes` («[jirjirak] exp=… gb=…»), which survive restriction; that is
 *     how a restricted peer is told apart as expired, out of data, or switched off.
 *
 *  3. **Disabling is moving.** `restrictPeers` takes the peer off the interface into a separate
 *     table, and nearly every per-peer endpoint (`savePeerScheduleJob`, `updatePeerSettings`,
 *     `resetPeerData`, `downloadPeer`, `deletePeers`) looks only at live peers. So every change to a
 *     restricted peer is: allow → change → restrict again when it should still be off.
 *
 *  4. **Answers are an envelope.** `{status, message, data}`, and a refusal is usually HTTP 200 with
 *     `status: false` — a wrong API key is the exception (401).
 *
 * Authentication is an API key in the `wg-dashboard-apikey` header (Settings → API Keys). There is
 * no subscription link: the customer gets the `.conf` file (configFiles()), which the official
 * WireGuard and AmneziaWG apps import directly.
 */
class WgDashboardAdapter extends AbstractPanelAdapter
{
    /** What the bot writes into a peer's notes, after whatever the seller's note says. */
    private const TERMS_TAG = '[jirjirak]';

    /** One GB as the panel counts it: its byte counters are divided by 1024³. */
    private const GB = 1073741824;

    /** This dashboard is older than v4.3.4 (see job()). Learned from its answer, for this adapter's life. */
    private bool $legacyJobs = false;

    /** WireGuard's interface-name alphabet; anything else in a ref is not a configuration. */
    private const CONFIG_NAME = '/^[A-Za-z0-9_=+.-]{1,15}$/';

    protected function api(): PendingRequest
    {
        $key = (string) ($this->panel->token ?? '');

        if ($key === '') {
            throw new RuntimeException("WGDashboard panel #{$this->panel->id} has no API key stored.");
        }

        return $this->client()->withHeaders(['wg-dashboard-apikey' => $key]);
    }

    public function supportsDelayedStart(): bool
    {
        return false;
    }

    // ── availability & discovery ────────────────────────────────────────

    /**
     * Health asks an AUTHENTICATED route: `/api/getDashboardVersion` is on the panel's whitelist and
     * answers without a key, so it would call a panel with a dead key healthy.
     */
    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $res = $this->api()->get('/api/getWireguardConfigurations');
            $ok = $res->successful() && $res->json('status') !== false;
            $version = null;
            if ($ok) {
                try {
                    $v = $this->client()->get('/api/getDashboardVersion')->json('data');
                    $version = is_string($v) && $v !== '' ? $v : null;
                } catch (Throwable) {
                    // the version is a nicety; the panel answered
                }
            }

            return new PanelHealth(
                reachable: $ok,
                version: $version,
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $ok ? null : $this->detail($res),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * One location per configuration. Only the fields a seller needs travel in `raw` — the panel's
     * configuration object also carries the interface's PRIVATE key, which must not end up stored.
     */
    public function listLocations(): array
    {
        $out = [];

        foreach ($this->configurations() as $c) {
            $name = is_string($c['Name'] ?? null) ? $c['Name'] : '';
            if (! preg_match(self::CONFIG_NAME, $name)) {
                continue;
            }

            $out[] = new LocationInfo(
                ref: $name,
                name: $name,
                protocol: self::protocolOf($c),
                // A stopped interface carries no traffic. The panel starts it on the next peer added,
                // but a seller who stopped it meant it — so it is not offered for sale until it runs.
                enabled: ($c['Status'] ?? false) === true,
                network: 'udp',
                raw: array_filter([
                    'port' => is_numeric($c['ListenPort'] ?? null) ? (int) $c['ListenPort'] : null,
                    'address' => is_string($c['Address'] ?? null) ? $c['Address'] : null,
                    'peers' => is_numeric($c['TotalPeers'] ?? null) ? (int) $c['TotalPeers'] : null,
                ], fn ($v) => $v !== null),
            );
        }

        return $out;
    }

    // ── accounts ────────────────────────────────────────────────────────

    /**
     * Create a peer, then hand the panel its terms.
     *
     * Names are not unique on this panel, so it has to look before it writes (the S-UI shape): a peer
     * already holding this name is this order's only if the caller can claim it — a retried job — and
     * is stepped over otherwise.
     */
    public function createAccount(AccountSpec $spec): AccountResult
    {
        $config = (string) $spec->locationRef;
        if (! preg_match(self::CONFIG_NAME, $config)) {
            throw new RuntimeException(
                "WGDashboard createAccount: panel #{$this->panel->id} was given no configuration to put [{$spec->label}] on."
            );
        }

        $peers = $this->peers($config);
        // This panel cannot wait for a first connection (supportsDelayedStart() says so, and the
        // catalog keeps such plans off it). A held spec reaching it anyway must not become a peer
        // with NO end: its clock starts now, for the days it was sold with.
        $expiresAt = $spec->isHeld() && $spec->expiresAt === null
            ? CarbonImmutable::now()->addDays((int) $spec->holdDays)
            : $spec->expiresAt;
        $terms = self::termsFrom($expiresAt, $spec->dataLimitGb);

        $name = null;
        foreach ($this->nameAlternates($spec->label) as $candidate) {
            $existing = self::peerNamed($peers, $candidate);
            if ($existing === null) {
                $name = $candidate;
                break;
            }

            $found = $this->toResult($config, $existing['peer'], $existing['restricted']);
            if ($spec->claim !== null && ($spec->claim)($candidate, $found)) {
                // This order's own peer, from a try that may have stopped between adding it and writing
                // its jobs. Without them nothing on the panel would ever end it.
                if (! $existing['restricted']) {
                    [$conf, $peerKey] = self::split($found->externalId);
                    $this->applyJobs($conf, $peerKey, $this->terms($existing['peer']), self::jobsOf($existing['peer']));
                }

                return $found;
            }
        }

        if ($name === null) {
            throw new RuntimeException(
                "WGDashboard createAccount: «{$spec->label}» and its alternates are all taken by peers that are not this order's."
            );
        }

        $added = $this->addPeer($config, [
            'name' => $name,
            // A preshared key on top of the key pair, as the dashboard's own «add peer» offers.
            'preshared_key' => base64_encode(random_bytes(32)),
            'notes' => self::notesWith((string) ($spec->note ?? ''), $terms),
        ], 'createAccount');

        $peer = is_array($added) && is_array($added[0] ?? null) ? $added[0] : null;
        $key = is_string($peer['id'] ?? null) ? $peer['id'] : null;
        if ($key === null) {
            // An older build that answers without the peer: find it by the name just written.
            $key = self::peerNamed($this->peers($config), $name)['peer']['id'] ?? null;
        }
        if (! is_string($key) || $key === '') {
            throw new RuntimeException("WGDashboard createAccount: the panel added [{$name}] but did not say which peer it is.");
        }

        $this->applyJobs($config, $key, $terms, []);

        return $this->getAccount(self::externalId($config, $key));
    }

    public function getAccount(string $externalId): AccountResult
    {
        [$config, $key] = self::split($externalId);
        $found = $this->find($config, $key);

        return $this->toResult($config, $found['peer'], $found['restricted']);
    }

    /**
     * One request per CONFIGURATION, not per account: the configuration info carries every peer on
     * it, live and restricted alike.
     */
    public function getAccounts(array $externalIds): array
    {
        $this->resetUnreadable();
        if ($externalIds === []) {
            return [];
        }

        $byConfig = [];
        foreach ($externalIds as $id) {
            try {
                [$config, $key] = self::split((string) $id);
                $byConfig[$config][$key] = (string) $id;
            } catch (Throwable) {
                // not an id this adapter wrote — the panel cannot have it
            }
        }

        $out = [];
        foreach ($byConfig as $config => $wanted) {
            try {
                $peers = $this->peers($config);
            } catch (Throwable $e) {
                if ($e instanceof PanelRequestFailed && $e->isNotFound()) {
                    continue;   // the configuration itself is gone, and its peers with it
                }
                report($e);
                $this->markUnreadable(array_values($wanted));

                continue;
            }

            foreach ($peers as $row) {
                $key = (string) ($row['peer']['id'] ?? '');
                if (isset($wanted[$key])) {
                    $out[$wanted[$key]] = $this->toResult($config, $row['peer'], $row['restricted']);
                }
            }
        }

        return $out;
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        return $this->rewrite($externalId, fn (array $t) => ['exp' => $newExpiry->getTimestamp()] + $t, 'extend');
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        // An unlimited peer has no cap to raise, and setting one would REDUCE what the customer has.
        return $this->rewrite(
            $externalId,
            fn (array $t) => $t['gb'] > 0 ? ['gb' => round($t['gb'] + $extraGb, 3)] + $t : $t,
            'addTraffic',
        );
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        return $this->rewrite(
            $externalId,
            fn (array $t) => ['gb' => $dataLimitGb !== null && $dataLimitGb > 0 ? round($dataLimitGb, 3) : 0.0] + $t,
            'setDataLimit',
        );
    }

    /**
     * `resetPeerData` with type `total` zeroes both the live and the cumulative counters — the pair
     * the panel adds up for a peer's usage and for its data job.
     */
    public function resetTraffic(string $externalId): AccountResult
    {
        [$config, $key] = self::split($externalId);
        $found = $this->find($config, $key);
        $terms = $this->terms($found['peer']);
        // Why it is off decides whether it comes back on: out of data is cured by a reset; expired or
        // switched off by the shop is not.
        $reason = $found['restricted'] ? self::offReason($found['peer'], $terms) : null;

        if ($found['restricted']) {
            $this->allow($config, $key);
        }

        $this->ok($this->api()->post('/api/resetPeerData/'.rawurlencode($config), [
            'id' => $key, 'type' => 'total',
        ]), 'resetTraffic');

        if ($reason === 'expired' || $reason === 'disabled') {
            $this->restrict($config, $key);
        } elseif ($found['restricted']) {
            $this->applyJobs($config, $key, $terms, self::jobsOf($found['peer']));
        }

        return $this->getAccount($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        [$config, $key] = self::split($externalId);
        $found = $this->find($config, $key);

        if ($enabled && $found['restricted']) {
            $this->allow($config, $key);
            // Its jobs were swept while it was off; an expired or spent peer is restricted again by
            // the panel's own job on its next pass, exactly as a live one would be.
            $this->applyJobs($config, $key, $this->terms($found['peer']), self::jobsOf($found['peer']));
        } elseif (! $enabled && ! $found['restricted']) {
            $this->restrict($config, $key);
        }

        return $this->getAccount($externalId);
    }

    /**
     * A leaked WireGuard config is a leaked PRIVATE KEY, and a peer's key is its identity — it cannot
     * be changed in place. So a new peer takes over: same name, same notes, the same expiry, and the
     * data still LEFT as its cap (the counters start at zero on a new peer, so carrying the old cap
     * over would hand back everything already used). Then the old peer is deleted.
     *
     * The result carries a DIFFERENT external id, which the callers persist (as for Hiddify).
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        [$config, $key] = self::split($externalId);
        $found = $this->find($config, $key);
        $old = $found['peer'];
        $terms = $this->terms($old);
        if ($terms['gb'] > 0) {
            $terms['gb'] = max(0.001, round($terms['gb'] - self::usedGb($old), 3));
        }

        $added = $this->addPeer($config, array_filter([
            'name' => (string) ($old['name'] ?? ''),
            'preshared_key' => base64_encode(random_bytes(32)),
            'DNS' => is_string($old['DNS'] ?? null) && $old['DNS'] !== '' ? $old['DNS'] : null,
            'endpoint_allowed_ip' => is_string($old['endpoint_allowed_ip'] ?? null) && $old['endpoint_allowed_ip'] !== '' ? $old['endpoint_allowed_ip'] : null,
            'notes' => self::notesWith(self::sellerNote($old), $terms),
        ], fn ($v) => $v !== null), 'revokeSubscription');

        $fresh = is_array($added) && is_string($added[0]['id'] ?? null) ? $added[0]['id'] : null;
        if ($fresh === null || $fresh === $key) {
            throw new RuntimeException('WGDashboard revokeSubscription: the panel did not return the new peer.');
        }

        try {
            $this->deletePeer($config, $key, $found['restricted']);
        } catch (Throwable $e) {
            // The old key still works, so the rotation has not happened: take the new peer back out
            // rather than leave two live peers for one service.
            try {
                $this->deletePeer($config, $fresh, false);
            } catch (Throwable $cleanup) {
                report($cleanup);
            }

            throw $e;
        }

        $this->applyJobs($config, $fresh, $terms, []);
        if ($found['restricted']) {
            $this->restrict($config, $fresh);
        }

        return $this->getAccount(self::externalId($config, $fresh));
    }

    public function deleteAccount(string $externalId): void
    {
        try {
            [$config, $key] = self::split($externalId);
            $found = $this->find($config, $key);
        } catch (PanelRequestFailed $e) {
            // Already gone is the desired end state.
            if ($e->isNotFound()) {
                return;
            }

            throw $e;
        }

        $this->deletePeer($config, $key, $found['restricted']);
    }

    /** Peers the panel shows as connected (`status: running`, from the latest handshake). */
    public function listOnline(): array
    {
        $out = [];

        try {
            foreach ($this->configurations() as $c) {
                $name = is_string($c['Name'] ?? null) ? $c['Name'] : '';
                if (! preg_match(self::CONFIG_NAME, $name) || (int) ($c['ConnectedPeers'] ?? 1) === 0) {
                    continue;
                }
                foreach ($this->peers($name) as $row) {
                    if (! $row['restricted'] && ($row['peer']['status'] ?? null) === 'running' && is_string($row['peer']['id'] ?? null)) {
                        $out[] = self::externalId($name, $row['peer']['id']);
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    /**
     * The peer's `.conf`, as the dashboard's own download builds it (endpoint, DNS, MTU and the
     * AmneziaWG obfuscation values all come from the panel's settings). A restricted peer has none:
     * the panel only serves live ones.
     */
    public function configFiles(string $externalId): array
    {
        try {
            [$config, $key] = self::split($externalId);
            $res = $this->api()->get('/api/downloadPeer/'.rawurlencode($config), ['id' => $key]);
        } catch (Throwable) {
            return [];
        }

        $data = $res->successful() && $res->json('status') === true ? $res->json('data') : null;
        $contents = is_array($data) && is_string($data['file'] ?? null) ? $data['file'] : '';
        if (! str_contains($contents, '[Interface]') || ! str_contains($contents, '[Peer]')) {
            return [];
        }

        $amnezia = (bool) preg_match('/^\s*Jc\s*=/mi', $contents);
        // The official app names the tunnel after the file and accepts only [A-Za-z0-9_=+.-]{1,15}.
        $base = substr(trim((string) preg_replace('/[^A-Za-z0-9_=+.-]+/', '', (string) ($data['fileName'] ?? '')), '.-'), 0, 15);

        return [new ConfigFile(
            filename: ($base !== '' ? $base : 'wg-1').'.conf',
            contents: $contents,
            label: ($amnezia ? 'AmneziaWG' : 'WireGuard').' — '.$config,
            protocol: $amnezia ? 'amneziawg' : 'wireguard',
        )];
    }

    public function getOnlineIpCount(string $externalId): ?int
    {
        return null;
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * Change a peer's terms and make the panel enforce them.
     *
     * @param  callable(array{exp:int, gb:float}): array{exp:int, gb:float}  $change
     */
    private function rewrite(string $externalId, callable $change, string $op): AccountResult
    {
        [$config, $key] = self::split($externalId);
        $found = $this->find($config, $key);
        $peer = $found['peer'];
        $before = $this->terms($peer);
        $after = $change($before);
        $reason = $found['restricted'] ? self::offReason($peer, $before) : null;

        // Live peers only, for every write below — see the class docblock.
        if ($found['restricted']) {
            $this->allow($config, $key);
        }

        $this->writeNotes($config, $peer, self::notesWith(self::sellerNote($peer), $after), $op);
        $this->applyJobs($config, $key, $after, self::jobsOf($peer));

        // Off because the shop switched it off: a renewal does not switch it on behind the shop's
        // back. Off because it ran out: the new terms decide, and the panel's own job restricts it
        // again on its next pass if they still say so.
        if ($reason === 'disabled' || self::offReason($peer, $after) === 'expired' || self::offReason($peer, $after) === 'limited') {
            if ($found['restricted']) {
                $this->restrict($config, $key);
            }
        }

        return $this->getAccount($externalId);
    }

    /**
     * Save (or drop) the two jobs that enforce a peer's terms.
     *
     * A job the peer already has for that field is UPDATED under its own id, so a renewal does not
     * stack a second «restrict when» beside the first. A new one gets a fresh id: the panel keys its
     * jobs table on the id and keeps every finished or swept job's row, so an id reused after the
     * panel acted would collide with its own history and the save would fail.
     *
     * @param  array{exp:int, gb:float}  $terms
     * @param  list<array<string,mixed>>  $existing  the peer's live jobs as the panel listed them
     */
    private function applyJobs(string $config, string $key, array $terms, array $existing): void
    {
        $jobs = [
            'date' => $terms['exp'] > 0 ? $this->panelTime($terms['exp']) : null,
            'total_data' => $terms['gb'] > 0 ? (string) $terms['gb'] : null,
        ];

        foreach ($jobs as $field => $value) {
            $mine = self::termJob($existing, $field);
            $job = [
                'JobID' => is_string($mine['JobID'] ?? null) ? $mine['JobID'] : (string) Str::uuid(),
                'Configuration' => $config,
                'Peer' => $key,
                'Field' => $field,
                'Operator' => 'lgt',
                'Value' => (string) $value,
                'CreationDate' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'ExpireDate' => null,
                'Action' => 'restrict',
            ];

            if ($value === null) {
                if ($mine !== null) {
                    $this->job('DELETE', $job);
                }

                continue;
            }

            $saved = $this->job($mine === null ? 'POST' : 'PUT', $job);

            // The date job is compared with the panel's own LOCAL clock (`datetime.now()`), which the
            // API never states. A freshly created job echoes its CreationDate in that clock, so a new
            // one teaches the offset; the date is written again if the guess was wrong.
            if ($field === 'date' && $mine === null && $this->learnOffset($saved)) {
                $job['Value'] = $this->panelTime($terms['exp']);
                $this->job('PUT', $job);
            }
        }
    }

    /**
     * Create (POST), change (PUT) or drop (DELETE) one job.
     *
     * v4.3.4 replaced `savePeerScheduleJob` and `deletePeerScheduleJob` with one route and a flat body;
     * the old names are gone from it, so without this no service sold there ever expired. An older
     * dashboard has no such route — a 404 or 405 with no envelope of its own (a real refusal has one) —
     * and is asked by the old names from then on.
     *
     * @param  'POST'|'PUT'|'DELETE'  $method
     * @param  array<string,mixed>  $job
     */
    private function job(string $method, array $job): mixed
    {
        if (! $this->legacyJobs) {
            $res = $this->api()->send($method, '/api/PeerScheduleJob', ['json' => $job]);
            if (! in_array($res->status(), [404, 405], true) || $res->json('status') !== null) {
                return $this->ok($res, "{$method} PeerScheduleJob");
            }
            $this->legacyJobs = true;
        }

        $route = $method === 'DELETE' ? 'deletePeerScheduleJob' : 'savePeerScheduleJob';

        return $this->ok($this->api()->post('/api/'.$route, ['Job' => $job]), $route);
    }

    /**
     * The peer's own «restrict when FIELD passes a value» job — the shape this adapter writes, and the
     * dashboard's own «schedule job» form makes too. Other jobs the seller set up are left alone.
     *
     * @param  list<array<string,mixed>>  $jobs
     * @return array<string,mixed>|null
     */
    private static function termJob(array $jobs, string $field): ?array
    {
        foreach ($jobs as $job) {
            if (($job['Field'] ?? null) === $field && ($job['Action'] ?? null) === 'restrict' && ($job['Operator'] ?? null) === 'lgt') {
                return $job;
            }
        }

        return null;
    }

    /** True when the panel's UTC offset was learned or changed by this answer. */
    private function learnOffset(mixed $saved): bool
    {
        $created = is_array($saved) && is_array($saved[0] ?? null) ? ($saved[0]['CreationDate'] ?? null) : null;
        if (! is_string($created)) {
            return false;
        }

        try {
            $theirs = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $created, 'UTC');
        } catch (Throwable) {
            return false;
        }
        if (! $theirs) {
            return false;
        }

        $minutes = (int) round(($theirs->getTimestamp() - time()) / 60 / 15) * 15;
        if (abs($minutes) > 14 * 60) {
            return false;   // not a fresh stamp — nothing to learn from it
        }

        if ($minutes === $this->offsetMinutes()) {
            return false;
        }

        $this->panel->update(['meta' => array_merge($this->panel->meta ?? [], ['wgd_utc_offset' => $minutes])]);

        return true;
    }

    private function offsetMinutes(): int
    {
        return (int) ($this->panel->meta['wgd_utc_offset'] ?? 0);
    }

    /** A unix time as the panel's local wall clock. */
    private function panelTime(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, 'UTC')->addMinutes($this->offsetMinutes())->format('Y-m-d H:i:s');
    }

    /** The panel's local wall clock back to a moment. */
    private function fromPanelTime(string $value): ?CarbonImmutable
    {
        try {
            $at = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $at ? $at->subMinutes($this->offsetMinutes())->setTimezone(config('app.timezone')) : null;
    }

    /**
     * The notes field is only writable through `updatePeerSettings`, which wants EVERY field back.
     * A build without notes support ignores the key; a refusal costs only the record, not the
     * change — the jobs are what the panel enforces.
     */
    private function writeNotes(string $config, array $peer, string $notes, string $op): void
    {
        if (($peer['notes'] ?? null) === $notes) {
            return;
        }

        try {
            $this->ok($this->api()->post('/api/updatePeerSettings/'.rawurlencode($config), [
                'id' => (string) ($peer['id'] ?? ''),
                'name' => (string) ($peer['name'] ?? ''),
                'private_key' => (string) ($peer['private_key'] ?? ''),
                'DNS' => (string) ($peer['DNS'] ?? ''),
                'allowed_ip' => (string) ($peer['allowed_ip'] ?? ''),
                'endpoint_allowed_ip' => (string) ($peer['endpoint_allowed_ip'] ?? ''),
                'preshared_key' => (string) ($peer['preshared_key'] ?? ''),
                'mtu' => is_numeric($peer['mtu'] ?? null) ? (int) $peer['mtu'] : 0,
                'keepalive' => is_numeric($peer['keepalive'] ?? null) ? (int) $peer['keepalive'] : 0,
                'notes' => $notes,
            ]), $op);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Let a restricted peer back. The panel's own job runs on a timer, so a peer can change sides
     * between our read and this call; already live is the end state asked for, not a failure.
     */
    private function allow(string $config, string $key): void
    {
        try {
            $this->ok($this->api()->post('/api/allowAccessPeers/'.rawurlencode($config), ['peers' => [$key]]), 'allowAccessPeers');
        } catch (PanelRequestFailed $e) {
            if ($e->status !== 0 || $this->find($config, $key)['restricted']) {
                throw $e;
            }
        }
    }

    /** Restrict a live peer — and, as above, one the panel restricted a moment ago is done already. */
    private function restrict(string $config, string $key): void
    {
        try {
            $this->ok($this->api()->post('/api/restrictPeers/'.rawurlencode($config), ['peers' => [$key]]), 'restrictPeers');
        } catch (PanelRequestFailed $e) {
            if ($e->status !== 0 || ! $this->find($config, $key)['restricted']) {
                throw $e;
            }
        }
    }

    /**
     * `addPeers`, with the one refusal a seller has to act on said plainly. A configuration's subnet
     * is its capacity — a /24 holds 253 peers, and a restricted peer keeps its address until it is
     * deleted — and «No more available IP can assign» buried in a failed order reads like a bug.
     */
    private function addPeer(string $config, array $payload, string $op): mixed
    {
        try {
            return $this->ok($this->api()->post('/api/addPeers/'.rawurlencode($config), $payload), $op);
        } catch (PanelRequestFailed $e) {
            if (stripos($e->getMessage(), 'available IP') !== false || stripos($e->getMessage(), 'maximum number of peers') !== false) {
                throw new PanelRequestFailed(
                    "WGDashboard {$op}: configuration [{$config}] has no free IP address left — delete expired peers or widen its subnet.",
                    $e->status,
                );
            }

            throw $e;
        }
    }

    /** `deletePeers` only finds live peers (and crashes on any other), so a restricted one is let back first. */
    private function deletePeer(string $config, string $key, bool $restricted): void
    {
        if ($restricted) {
            $this->allow($config, $key);
        }

        $this->ok($this->api()->post('/api/deletePeers/'.rawurlencode($config), ['peers' => [$key]]), 'deleteAccount');
    }

    /** @return list<array<string,mixed>> */
    private function configurations(): array
    {
        $data = $this->ok($this->api()->get('/api/getWireguardConfigurations'), 'listLocations');
        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException('WGDashboard listLocations: the panel answered without a list of configurations.');
        }

        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * Every peer on a configuration, live and restricted.
     *
     * @return list<array{peer: array<string,mixed>, restricted: bool}>
     */
    private function peers(string $config): array
    {
        $res = $this->api()->get('/api/getWireguardConfigurationInfo', ['configurationName' => $config]);
        // A configuration the panel does not have is answered «Please provide configuration name»,
        // status false on HTTP 200 — an ANSWER (it is gone), not a failure to read.
        if ($res->successful() && $res->json('status') === false && $res->json('data') === null) {
            throw new PanelRequestFailed("WGDashboard: configuration [{$config}] does not exist on the panel.", 404);
        }

        $data = $this->ok($res, 'getAccount');
        if (! is_array($data)) {
            throw new RuntimeException("WGDashboard: configuration [{$config}] answered without its peers.");
        }

        $out = [];
        foreach (['configurationPeers' => false, 'configurationRestrictedPeers' => true] as $list => $restricted) {
            foreach (is_array($data[$list] ?? null) ? $data[$list] : [] as $peer) {
                if (is_array($peer) && is_string($peer['id'] ?? null) && $peer['id'] !== '') {
                    $out[] = ['peer' => $peer, 'restricted' => $restricted];
                }
            }
        }

        return $out;
    }

    /** @return array{peer: array<string,mixed>, restricted: bool} */
    private function find(string $config, string $key): array
    {
        foreach ($this->peers($config) as $row) {
            if ($row['peer']['id'] === $key) {
                return $row;
            }
        }

        throw new PanelRequestFailed("WGDashboard: peer not found on configuration [{$config}].", 404);
    }

    /**
     * @param  list<array{peer: array<string,mixed>, restricted: bool}>  $peers
     * @return array{peer: array<string,mixed>, restricted: bool}|null
     */
    private static function peerNamed(array $peers, string $name): ?array
    {
        foreach ($peers as $row) {
            if (($row['peer']['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }

    private function toResult(string $config, array $peer, bool $restricted): AccountResult
    {
        $terms = $this->terms($peer);
        $status = $restricted ? (self::offReason($peer, $terms) ?? 'disabled') : 'active';

        return new AccountResult(
            externalId: self::externalId($config, (string) $peer['id']),
            subscriptionUrl: null,
            configs: [],
            usedTrafficBytes: (int) round(self::usedGb($peer) * self::GB),
            dataLimitGb: $terms['gb'] > 0 ? $terms['gb'] : null,
            expiresAt: $terms['exp'] > 0 ? CarbonImmutable::createFromTimestamp($terms['exp'])->setTimezone(config('app.timezone')) : null,
            status: $status,
            locationRefs: [$config],
            raw: array_intersect_key($peer, array_flip(['name', 'status', 'allowed_ip', 'latest_handshake', 'endpoint'])),
        );
    }

    /**
     * Why a restricted peer is off: past its date, out of data, or — neither — switched off.
     *
     * @param  array{exp:int, gb:float}  $terms
     */
    private static function offReason(array $peer, array $terms): ?string
    {
        if ($terms['exp'] > 0 && $terms['exp'] <= time()) {
            return 'expired';
        }
        if ($terms['gb'] > 0 && self::usedGb($peer) >= $terms['gb']) {
            return 'limited';
        }

        return 'disabled';
    }

    /** Live counters plus the cumulative ones the panel folds them into on each interface restart. */
    private static function usedGb(array $peer): float
    {
        $n = fn (string $k) => is_numeric($peer[$k] ?? null) ? (float) $peer[$k] : 0.0;

        return max(0.0, $n('total_data') + $n('cumu_data'));
    }

    /** @return list<array<string,mixed>> */
    private static function jobsOf(array $peer): array
    {
        return array_values(array_filter(is_array($peer['jobs'] ?? null) ? $peer['jobs'] : [], 'is_array'));
    }

    /** @return array{exp:int, gb:float} */
    private static function termsFrom(?DateTimeInterface $expiresAt, ?float $gb): array
    {
        return ['exp' => $expiresAt?->getTimestamp() ?? 0, 'gb' => $gb !== null && $gb > 0 ? round($gb, 3) : 0.0];
    }

    /**
     * A peer's terms: the bot's notes line, with the gaps filled from the peer's live «restrict when»
     * jobs. The jobs matter in three cases — a peer made outside the bot, a dashboard older than
     * v4.3 that has no notes at all (writing them is silently ignored there), and a job the seller
     * added by hand in the dashboard. Reading the notes alone, a renewal on any of those would have
     * written «gb=0» back and deleted the peer's data cap.
     *
     * @return array{exp:int, gb:float}
     */
    private function terms(array $peer): array
    {
        $terms = self::termsIn($peer);

        foreach (self::jobsOf($peer) as $job) {
            if (($job['Action'] ?? null) !== 'restrict' || ($job['Operator'] ?? null) !== 'lgt') {
                continue;
            }
            if (($job['Field'] ?? null) === 'date' && $terms['exp'] === 0 && is_string($job['Value'] ?? null)) {
                $terms['exp'] = $this->fromPanelTime($job['Value'])?->getTimestamp() ?? 0;
            }
            if (($job['Field'] ?? null) === 'total_data' && $terms['gb'] <= 0 && is_numeric($job['Value'] ?? null)) {
                $terms['gb'] = (float) $job['Value'];
            }
        }

        return $terms;
    }

    /** @return array{exp:int, gb:float} */
    private static function termsIn(array $peer): array
    {
        $notes = is_string($peer['notes'] ?? null) ? $peer['notes'] : '';
        if (preg_match('/'.preg_quote(self::TERMS_TAG, '/').' exp=(\d+) gb=([\d.]+)/', $notes, $m)) {
            return ['exp' => (int) $m[1], 'gb' => (float) $m[2]];
        }

        return ['exp' => 0, 'gb' => 0.0];
    }

    /** The seller's part of the notes: everything but the bot's terms line. */
    private static function sellerNote(array $peer): string
    {
        $notes = is_string($peer['notes'] ?? null) ? $peer['notes'] : '';

        return trim((string) preg_replace('/\n?'.preg_quote(self::TERMS_TAG, '/').'[^\n]*/', '', $notes));
    }

    /** @param  array{exp:int, gb:float}  $terms */
    private static function notesWith(string $note, array $terms): string
    {
        $line = self::TERMS_TAG.' exp='.$terms['exp'].' gb='.rtrim(rtrim(number_format($terms['gb'], 3, '.', ''), '0'), '.');

        return trim(mb_substr(trim($note), 0, 300)."\n".$line);
    }

    private static function protocolOf(array $config): string
    {
        return strtolower((string) ($config['Protocol'] ?? 'wg')) === 'awg' ? 'amneziawg' : 'wireguard';
    }

    public static function externalId(string $config, string $key): string
    {
        return $config.':'.$key;
    }

    /** @return array{0: string, 1: string} */
    private static function split(string $externalId): array
    {
        $at = strpos($externalId, ':');
        $config = $at === false ? '' : substr($externalId, 0, $at);
        $key = $at === false ? '' : substr($externalId, $at + 1);

        if (! preg_match(self::CONFIG_NAME, $config) || ! preg_match('~^[A-Za-z0-9+/]{42,43}=?$~', $key)) {
            throw new PanelRequestFailed('WGDashboard: not a peer id this panel can hold.', 404);
        }

        return [$config, $key];
    }

    private function detail(Response $res): string
    {
        $message = $res->json('message');

        return is_string($message) && $message !== '' ? $message : mb_substr($res->body(), 0, 300);
    }

    /** The envelope's `data`, or an exception naming the panel's own reason. */
    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful() || $res->json('status') !== true) {
            throw new PanelRequestFailed(sprintf(
                'WGDashboard %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                $this->detail($res),
            ), $res->successful() ? 0 : $res->status());
        }

        return $res->json('data');
    }
}
