<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\PanelScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Panels\WgDashboard\WgDashboardAdapter;
use App\Services\PanelNodeSyncService;
use App\Support\ConfigDelivery;
use App\Support\ProvisionErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * WGDashboard — peers that are public keys, terms that are schedule jobs, and «disabled» that is a move.
 *
 * The panel here is a small simulator of the API as v4.3.3's own source behaves (src/dashboard.py,
 * modules/PeerJobs.py, modules/WireguardConfiguration.py), including the parts that bite:
 *   · nearly every per-peer endpoint finds LIVE peers only, and deletePeers crashes on any other;
 *   · a restricted peer's jobs are swept, and a job's id stays taken after it is gone (primary key);
 *   · the date job is compared with the panel's own local clock.
 */
class WgDashboardPanelTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'key-123';

    /** @var array<string, array<string,mixed>> */
    private array $configs = [];

    /** @var array<string, array<string, array<string,mixed>>> config => id => peer (with `_restricted`) */
    private array $peers = [];

    /** @var array<string, array<string,mixed>> JobID => job (with `_dead`) */
    private array $jobs = [];

    /** The panel's local clock, in minutes from UTC. */
    private int $panelOffset = 0;

    /** The whole panel answering 502, as a proxy in front of a dead dashboard does. */
    private bool $down = false;

    /** A dashboard older than v4.3: no `notes` on a peer, and writing one is silently ignored. */
    private bool $notesSupported = true;

    /** The panel's own job acting between our read and our next call: the peer changes side first. */
    private ?string $flipBeforeNextMove = null;

    /** @var list<string> method + path, in order */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configs = [
            'wg0' => ['Name' => 'wg0', 'Status' => true, 'Protocol' => 'wg', 'ListenPort' => 51820,
                'Address' => '10.0.0.1/24', 'PrivateKey' => 'SERVER-PRIVATE-KEY', 'PublicKey' => 'pub', 'TotalPeers' => 0, 'ConnectedPeers' => 1],
        ];
        Http::fake(fn (Request $r) => $this->handle($r));
    }

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'w'.Str::random(6), 'name' => 'W', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'wgdashboard', 'name' => 'WG-DE',
            'base_url' => 'http://wg.test:10086', 'token' => self::KEY, 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(?Panel $panel = null): WgDashboardAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($panel ?? $this->panel());
        $this->assertInstanceOf(WgDashboardAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $overrides = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123',
            'protocols' => ['wireguard'],
            'dataLimitGb' => 50.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30),
            'locationRef' => 'wg0',
            'note' => 'خرید از ربات',
        ], $overrides));
    }

    /** A dashboard older than v4.3.4, with the two old job routes. */
    private bool $oldJobs = false;

    // ── the simulated panel ─────────────────────────────────────────────

    private function handle(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $this->calls[] = $r->method().' '.$path;
        if ($this->down) {
            return Http::response('Bad gateway', 502);
        }
        $body = $r->method() !== 'GET' ? $r->data() : [];

        if ($path === '/api/getDashboardVersion') {
            return $this->env(true, 'v4.3.3');
        }
        if ($r->header('wg-dashboard-apikey')[0] ?? null) {
            if ($r->header('wg-dashboard-apikey')[0] !== self::KEY) {
                return Http::response(['status' => false, 'message' => 'API Key does not exist', 'data' => null], 401);
            }
        } else {
            return Http::response(['status' => false, 'message' => 'Unauthorized access.', 'data' => null], 401);
        }

        $config = null;
        if (preg_match('~^/api/(\w+)/([^/]+)$~', $path, $m)) {
            $config = rawurldecode($m[2]);
            $path = '/api/'.$m[1];
        }

        return match ($path) {
            '/api/getWireguardConfigurations' => $this->env(true, array_values($this->configs)),
            '/api/getWireguardConfigurationInfo' => $this->simInfo((string) ($query['configurationName'] ?? '')),
            '/api/addPeers' => $this->simAddPeer($config, $body),
            '/api/savePeerScheduleJob' => $this->oldJobs ? $this->simSaveJob($body['Job']) : Http::response('not found', 404),
            '/api/deletePeerScheduleJob' => $this->oldJobs ? $this->simDeleteJob($body['Job']) : Http::response('not found', 404),
            '/api/PeerScheduleJob' => $this->oldJobs ? Http::response('<h1>Method Not Allowed</h1>', 405) : $this->simJob($r->method(), $body),
            '/api/restrictPeers' => $this->simMove($config, $body['peers'], true),
            '/api/allowAccessPeers' => $this->simMove($config, $body['peers'], false),
            '/api/updatePeerSettings' => $this->simUpdate($config, $body),
            '/api/resetPeerData' => $this->simReset($config, $body),
            '/api/deletePeers' => $this->simDelete($config, $body['peers']),
            '/api/downloadPeer' => $this->simDownload($config, (string) ($query['id'] ?? '')),
            default => Http::response('not found', 404),
        };
    }

    private function env(bool $status, mixed $data = null, ?string $message = null)
    {
        return Http::response(['status' => $status, 'message' => $message, 'data' => $data]);
    }

    private function live(?string $config, string $id): ?array
    {
        $p = $this->peers[$config][$id] ?? null;

        return $p !== null && ! $p['_restricted'] ? $p : null;
    }

    private function withJobs(array $peer): array
    {
        $jobs = array_values(array_filter($this->jobs, fn ($j) => $j['Peer'] === $peer['id'] && ! $j['_dead']));
        $peer['jobs'] = array_map(fn ($j) => array_diff_key($j, ['_dead' => 1]), $jobs);

        return array_diff_key($peer, ['_restricted' => 1]);
    }

    private function simInfo(string $config)
    {
        if (! isset($this->configs[$config])) {
            return $this->env(false, null, 'Please provide configuration name');
        }
        $all = $this->peers[$config] ?? [];

        return $this->env(true, [
            'configurationInfo' => $this->configs[$config],
            'configurationPeers' => array_values(array_map(fn ($p) => $this->withJobs($p), array_filter($all, fn ($p) => ! $p['_restricted']))),
            'configurationRestrictedPeers' => array_values(array_map(fn ($p) => $this->withJobs($p), array_filter($all, fn ($p) => $p['_restricted']))),
        ]);
    }

    private function simAddPeer(?string $config, array $body)
    {
        if (! isset($this->configs[$config])) {
            return $this->env(false, null, 'Configuration does not exist');
        }
        $id = $this->newKey();
        if ($this->configs[$config]['_full'] ?? false) {
            return $this->env(false, null, 'No more available IP can assign');
        }
        $peer = [
            'id' => $id, 'name' => (string) ($body['name'] ?? ''), 'private_key' => 'priv-'.$id,
            'DNS' => (string) ($body['DNS'] ?? '1.1.1.1'), 'endpoint_allowed_ip' => (string) ($body['endpoint_allowed_ip'] ?? '0.0.0.0/0'),
            'allowed_ip' => '10.0.0.'.(count($this->peers[$config] ?? []) + 2).'/32', 'preshared_key' => (string) ($body['preshared_key'] ?? ''),
            'mtu' => 1420, 'keepalive' => 21, 'notes' => $this->notesSupported ? (string) ($body['notes'] ?? '') : null,
            'total_data' => 0.0, 'cumu_data' => 0.0, 'total_receive' => 0.0, 'total_sent' => 0.0,
            'status' => 'stopped', 'latest_handshake' => 'No Handshake', '_restricted' => false,
        ];
        if (! $this->notesSupported) {
            unset($peer['notes']);
        }
        $this->peers[$config][$id] = $peer;

        return $this->env(true, [$this->withJobs($peer)]);
    }

    private function newKey(): string
    {
        return substr(base64_encode(random_bytes(32)), 0, 43).'=';
    }

    /** v4.3.4+: one route, a flat body, POST refuses an id it knows and PUT one it does not. */
    private function simJob(string $method, array $job)
    {
        $known = isset($this->jobs[$job['JobID'] ?? '']) && ! $this->jobs[$job['JobID']]['_dead'];
        if ($method === 'POST' && $known) {
            return Http::response(['status' => false, 'message' => 'Job already exists', 'data' => null], 409);
        }
        if ($method === 'PUT' && ! $known) {
            return Http::response(['status' => false, 'message' => 'Job does not exist', 'data' => null], 404);
        }

        return $method === 'DELETE' ? $this->simDeleteJob($job) : $this->simSaveJob($job);
    }

    private function simSaveJob(array $job)
    {
        if (! $this->live($job['Configuration'], $job['Peer'])) {
            return $this->env(false, null, 'Peer does not exist');
        }
        $existing = $this->jobs[$job['JobID']] ?? null;
        if ($existing !== null && $existing['_dead']) {
            return $this->env(false, null, 'UNIQUE constraint failed: PeerJobs.JobID');
        }
        if ($existing !== null) {
            $this->jobs[$job['JobID']] = array_merge($existing, array_intersect_key($job, array_flip(['Field', 'Operator', 'Value', 'Action'])));
        } else {
            $this->jobs[$job['JobID']] = array_merge($job, [
                'CreationDate' => CarbonImmutable::now('UTC')->addMinutes($this->panelOffset)->format('Y-m-d H:i:s'),
                'ExpireDate' => null, '_dead' => false,
            ]);
        }
        $saved = $this->jobs[$job['JobID']];

        return $this->env(true, [array_diff_key($saved, ['_dead' => 1])]);
    }

    private function simDeleteJob(array $job)
    {
        if (! isset($this->jobs[$job['JobID']]) || $this->jobs[$job['JobID']]['_dead']) {
            return $this->env(false, null, 'Job does not exist');
        }
        $this->jobs[$job['JobID']]['_dead'] = true;

        return $this->env(true);
    }

    private function simMove(?string $config, array $ids, bool $restrict)
    {
        if ($this->flipBeforeNextMove !== null) {
            $flip = $this->flipBeforeNextMove;
            $this->flipBeforeNextMove = null;
            $this->peers[$config][$flip]['_restricted'] = ! $this->peers[$config][$flip]['_restricted'];
        }
        foreach ($ids as $id) {
            // As the panel answers: restricting needs a live peer, letting back needs a restricted one.
            if (! isset($this->peers[$config][$id]) || $this->peers[$config][$id]['_restricted'] === $restrict) {
                return $this->env(false, null, $restrict ? 'Restricted 0 peer(s) successfully. Failed to restrict 1 peer(s)' : 'Failed to allow access of peer '.$id);
            }
            if (isset($this->peers[$config][$id])) {
                $this->peers[$config][$id]['_restricted'] = $restrict;
                if ($restrict) {
                    // The panel's sweep: a job whose peer it cannot find is failing, and is removed.
                    foreach ($this->jobs as $jid => $j) {
                        if ($j['Peer'] === $id) {
                            $this->jobs[$jid]['_dead'] = true;
                        }
                    }
                }
            }
        }

        return $this->env(true);
    }

    private function simUpdate(?string $config, array $body)
    {
        foreach (['id', 'name', 'private_key', 'DNS', 'allowed_ip', 'endpoint_allowed_ip', 'preshared_key', 'mtu', 'keepalive'] as $required) {
            if (! array_key_exists($required, $body)) {
                return Http::response('KeyError: '.$required, 500);
            }
        }
        if (! $this->live($config, $body['id'])) {
            return $this->env(false, null, 'Peer does not exist');
        }
        if ($this->notesSupported) {
            $this->peers[$config][$body['id']]['notes'] = (string) ($body['notes'] ?? '');
        }

        return $this->env(true);
    }

    private function simReset(?string $config, array $body)
    {
        if (! $this->live($config, $body['id'])) {
            return $this->env(false, null, 'Configuration/Peer does not exist');
        }
        $this->peers[$config][$body['id']]['total_data'] = 0.0;
        $this->peers[$config][$body['id']]['cumu_data'] = 0.0;

        return $this->env(true);
    }

    private function simDelete(?string $config, array $ids)
    {
        foreach ($ids as $id) {
            if (! $this->live($config, $id)) {
                return Http::response('AttributeError: NoneType has no attribute jobs', 500);
            }
            unset($this->peers[$config][$id]);
        }

        return $this->env(true);
    }

    private function simDownload(?string $config, string $id)
    {
        $p = $this->live($config, $id);
        if (! $p) {
            return $this->env(false, null, 'Peer does not exist');
        }
        $awg = ($this->configs[$config]['Protocol'] ?? 'wg') === 'awg';

        return $this->env(true, [
            'fileName' => str_replace(' ', '', $p['name']),
            'file' => "[Interface]\nPrivateKey = {$p['private_key']}\nAddress = {$p['allowed_ip']}\n".($awg ? "Jc = 4\nJmin = 40\n" : '')
                ."\n[Peer]\nPublicKey = pub\nAllowedIPs = 0.0.0.0/0\nEndpoint = 198.51.100.10:51820\n",
        ]);
    }

    /** Put a peer straight on the panel, as if the panel itself had acted on it. */
    private function seedPeer(string $name, array $fields = []): string
    {
        $id = $this->newKey();
        $this->peers['wg0'][$id] = array_merge([
            'id' => $id, 'name' => $name, 'private_key' => 'priv', 'DNS' => '1.1.1.1', 'endpoint_allowed_ip' => '0.0.0.0/0',
            'allowed_ip' => '10.0.0.9/32', 'preshared_key' => '', 'mtu' => 1420, 'keepalive' => 21, 'notes' => '',
            'total_data' => 0.0, 'cumu_data' => 0.0, 'status' => 'stopped', '_restricted' => false,
        ], $fields);

        return $id;
    }

    private function liveJobs(string $id): array
    {
        return array_values(array_filter($this->jobs, fn ($j) => $j['Peer'] === $id && ! $j['_dead']));
    }

    private function jobFor(string $id, string $field): ?array
    {
        foreach ($this->liveJobs($id) as $j) {
            if ($j['Field'] === $field) {
                return $j;
            }
        }

        return null;
    }

    // ── discovery ───────────────────────────────────────────────────────

    public function test_each_configuration_is_a_location_and_the_server_key_is_not_kept(): void
    {
        $this->configs['awg0'] = ['Name' => 'awg0', 'Status' => false, 'Protocol' => 'awg', 'ListenPort' => 51821, 'PrivateKey' => 'X'];

        $locations = $this->adapter()->listLocations();

        $this->assertSame(['wg0', 'awg0'], array_map(fn (LocationInfo $l) => $l->ref, $locations));
        $this->assertSame(['wireguard', 'amneziawg'], array_map(fn (LocationInfo $l) => $l->protocol, $locations));
        $this->assertSame([true, false], array_map(fn (LocationInfo $l) => $l->enabled, $locations), 'a stopped interface is not for sale');
        $this->assertSame(51820, $locations[0]->raw['port']);
        $this->assertStringNotContainsString('PRIVATE', json_encode(array_map(fn ($l) => $l->raw, $locations)));
    }

    /** AmneziaWG is this panel's own protocol — not one of 3x-ui's new inbounds held back from sale. */
    public function test_an_amnezia_configuration_is_sold_at_once_unlike_a_new_xui_inbound(): void
    {
        $this->configs['awg0'] = ['Name' => 'awg0', 'Status' => true, 'Protocol' => 'awg', 'ListenPort' => 51821];
        $panel = $this->panel();

        app(PanelNodeSyncService::class)->sync($panel);

        $this->assertTrue((bool) Location::where('panel_id', $panel->id)->where('external_ref', 'awg0')->value('sale_enabled'));
        $xui = new Panel(['type' => '3x-ui']);
        $this->assertTrue(PanelNodeSyncService::notYetSold($xui, new LocationInfo(ref: '9', name: 'x', protocol: 'amneziawg')));
        $this->assertFalse(PanelNodeSyncService::notYetSold(new Panel(['type' => 's-ui']), new LocationInfo(ref: '9', name: 'x', protocol: 'tuic')));
    }

    public function test_health_uses_the_key_and_a_wrong_key_is_unreachable(): void
    {
        $ok = $this->adapter()->health();
        $this->assertTrue($ok->reachable);
        $this->assertSame('v4.3.3', $ok->version);

        $bad = $this->adapter($this->panel(['token' => 'wrong']))->health();
        $this->assertFalse($bad->reachable, 'the public version route must not vouch for a dead key');
        $this->assertStringContainsString('API Key does not exist', (string) $bad->error);
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_a_new_peer_carries_its_terms_as_jobs_and_in_its_notes(): void
    {
        $expiry = CarbonImmutable::now()->addDays(30)->startOfSecond();

        $r = $this->adapter()->createAccount($this->spec(['expiresAt' => $expiry]));

        [$config, $key] = explode(':', $r->externalId, 2);
        $this->assertSame('wg0', $config);
        $this->assertSame('ali_123', $this->peers['wg0'][$key]['name']);
        $this->assertNotSame('', $this->peers['wg0'][$key]['preshared_key']);
        $this->assertStringContainsString('خرید از ربات', $this->peers['wg0'][$key]['notes']);
        $this->assertStringContainsString('[jirjirak] exp='.$expiry->getTimestamp().' gb=50', $this->peers['wg0'][$key]['notes']);

        $date = $this->jobFor($key, 'date');
        $data = $this->jobFor($key, 'total_data');
        $this->assertSame(['lgt', 'restrict'], [$date['Operator'], $date['Action']]);
        $this->assertSame($expiry->utc()->format('Y-m-d H:i:s'), $date['Value']);
        $this->assertSame('50', $data['Value']);

        $this->assertSame('active', $r->status);
        $this->assertSame(50.0, $r->dataLimitGb);
        $this->assertSame($expiry->getTimestamp(), $r->expiresAt?->getTimestamp());
        $this->assertNull($r->subscriptionUrl);
    }

    /** The date job runs on the panel's local clock; the first new job tells the adapter what it is. */
    public function test_the_expiry_job_is_written_in_the_panels_own_clock(): void
    {
        $this->panelOffset = 210;   // a dashboard on Asia/Tehran
        $panel = $this->panel();
        $expiry = CarbonImmutable::now()->addDays(30)->startOfSecond();

        $r = $this->adapter($panel)->createAccount($this->spec(['expiresAt' => $expiry]));

        $key = explode(':', $r->externalId, 2)[1];
        $this->assertSame($expiry->utc()->addMinutes(210)->format('Y-m-d H:i:s'), $this->jobFor($key, 'date')['Value']);
        $this->assertSame(210, $panel->fresh()->meta['wgd_utc_offset']);
        $this->assertCount(1, array_filter($this->liveJobs($key), fn ($j) => $j['Field'] === 'date'), 'corrected in place, not doubled');
    }

    public function test_an_unlimited_service_gets_no_data_job(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['dataLimitGb' => null]));

        $this->assertNull($this->jobFor(explode(':', $r->externalId, 2)[1], 'total_data'));
        $this->assertNull($r->dataLimitGb);
    }

    /** Names are not unique on this panel: a stranger's peer under the name is stepped over, a retried job's own is adopted. */
    public function test_a_name_already_on_the_panel_is_adopted_only_when_claimed(): void
    {
        $theirs = $this->seedPeer('ali_123');

        $r = $this->adapter()->createAccount($this->spec());
        $this->assertNotSame('wg0:'.$theirs, $r->externalId);
        $this->assertCount(2, $this->peers['wg0']);

        $again = $this->adapter()->createAccount($this->spec(['claim' => fn (string $name, $found) => $found->externalId === 'wg0:'.$theirs]));
        $this->assertSame('wg0:'.$theirs, $again->externalId);
        $this->assertCount(2, $this->peers['wg0'], 'nothing new was added');
    }

    // ── what a restricted peer is ───────────────────────────────────────

    public function test_a_restricted_peer_reads_as_expired_out_of_data_or_switched_off(): void
    {
        $adapter = $this->adapter();
        $past = $this->seedPeer('a', ['_restricted' => true, 'notes' => '[jirjirak] exp='.(time() - 60).' gb=50']);
        $spent = $this->seedPeer('b', ['_restricted' => true, 'total_data' => 30.0, 'cumu_data' => 21.0, 'notes' => '[jirjirak] exp='.(time() + 9999).' gb=50']);
        $off = $this->seedPeer('c', ['_restricted' => true, 'notes' => '[jirjirak] exp='.(time() + 9999).' gb=50']);

        $this->assertSame('expired', $adapter->getAccount("wg0:{$past}")->status);
        $this->assertSame('limited', $adapter->getAccount("wg0:{$spent}")->status);
        $this->assertSame((int) round(51 * 1073741824), $adapter->getAccount("wg0:{$spent}")->usedTrafficBytes);
        $this->assertSame('disabled', $adapter->getAccount("wg0:{$off}")->status);
    }

    // ── renewals and changes ────────────────────────────────────────────

    public function test_renewing_an_expired_peer_lets_it_back_with_new_jobs(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec(['expiresAt' => CarbonImmutable::now()->addDays(1)]));
        $key = explode(':', $r->externalId, 2)[1];
        // The panel acted: past the date, restricted, its jobs swept.
        $this->peers['wg0'][$key]['notes'] = '[jirjirak] exp='.(time() - 60).' gb=50';
        $this->simMove('wg0', [$key], true);

        $new = CarbonImmutable::now()->addDays(30)->startOfSecond();
        $after = $adapter->extend($r->externalId, $new);

        $this->assertSame('active', $after->status);
        $this->assertFalse($this->peers['wg0'][$key]['_restricted']);
        $this->assertSame($new->getTimestamp(), $after->expiresAt?->getTimestamp());
        $this->assertNotNull($this->jobFor($key, 'date'), 'a NEW job — the swept one\'s id is still taken');
        $this->assertNotNull($this->jobFor($key, 'total_data'));
        $this->assertStringContainsString('exp='.$new->getTimestamp(), $this->peers['wg0'][$key]['notes']);
    }

    /** Switched off by the shop: a renewal records the new terms and leaves it off. */
    public function test_renewing_a_switched_off_peer_keeps_it_off(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());
        $adapter->setEnabled($r->externalId, false);

        $after = $adapter->extend($r->externalId, CarbonImmutable::now()->addDays(60));

        $this->assertSame('disabled', $after->status);
        $this->assertTrue($this->peers['wg0'][explode(':', $r->externalId, 2)[1]]['_restricted']);
    }

    public function test_extending_a_live_peer_updates_its_job_instead_of_adding_one(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());
        $key = explode(':', $r->externalId, 2)[1];
        $before = $this->jobFor($key, 'date')['JobID'];

        $adapter->extend($r->externalId, CarbonImmutable::now()->addDays(90));

        $this->assertSame($before, $this->jobFor($key, 'date')['JobID']);
        $this->assertCount(2, $this->liveJobs($key));
    }

    public function test_extra_data_raises_the_cap_and_unlimited_stays_unlimited(): void
    {
        $adapter = $this->adapter();
        $capped = $adapter->createAccount($this->spec(['label' => 'capped']));
        $this->assertSame(60.0, $adapter->addTraffic($capped->externalId, 10)->dataLimitGb);
        $this->assertSame('60', $this->jobFor(explode(':', $capped->externalId, 2)[1], 'total_data')['Value']);

        $open = $adapter->createAccount($this->spec(['label' => 'open', 'dataLimitGb' => null]));
        $this->assertNull($adapter->addTraffic($open->externalId, 10)->dataLimitGb);

        $this->assertNull($adapter->setDataLimit($capped->externalId, null)->dataLimitGb);
        $this->assertNull($this->jobFor(explode(':', $capped->externalId, 2)[1], 'total_data'), 'unlimited drops the data job');
    }

    public function test_a_reset_brings_back_a_peer_that_ran_out_but_not_one_that_expired(): void
    {
        $adapter = $this->adapter();
        $spent = $this->seedPeer('spent', ['_restricted' => true, 'total_data' => 60.0, 'notes' => '[jirjirak] exp='.(time() + 9999).' gb=50']);
        $expired = $this->seedPeer('old', ['_restricted' => true, 'total_data' => 60.0, 'notes' => '[jirjirak] exp='.(time() - 60).' gb=50']);

        $this->assertSame('active', $adapter->resetTraffic("wg0:{$spent}")->status);
        $this->assertSame(0, $adapter->getAccount("wg0:{$spent}")->usedTrafficBytes);
        $this->assertNotNull($this->jobFor($spent, 'total_data'), 'its cap is enforced again');

        $this->assertSame('expired', $adapter->resetTraffic("wg0:{$expired}")->status);
        $this->assertTrue($this->peers['wg0'][$expired]['_restricted']);
    }

    // ── rotation, deletion, files ───────────────────────────────────────

    /** A leaked .conf is a leaked private key: a new peer takes over with what was LEFT, and the old one goes. */
    public function test_revoking_rotates_the_key_and_carries_only_the_data_left(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());
        $old = explode(':', $r->externalId, 2)[1];
        $this->peers['wg0'][$old]['total_data'] = 20.0;

        $new = $adapter->revokeSubscription($r->externalId);

        $this->assertNotSame($r->externalId, $new->externalId);
        $this->assertArrayNotHasKey($old, $this->peers['wg0']);
        $this->assertSame(30.0, $new->dataLimitGb);
        $this->assertSame($r->expiresAt?->getTimestamp(), $new->expiresAt?->getTimestamp());
        $this->assertSame('ali_123', $this->peers['wg0'][explode(':', $new->externalId, 2)[1]]['name']);
    }

    public function test_deleting_a_restricted_or_missing_peer_works(): void
    {
        $adapter = $this->adapter();
        $off = $this->seedPeer('off', ['_restricted' => true]);

        $adapter->deleteAccount("wg0:{$off}");
        $this->assertArrayNotHasKey($off, $this->peers['wg0'], 'let back first — deletePeers only finds live peers');

        $adapter->deleteAccount("wg0:{$off}");   // already gone: the desired end state
        $adapter->deleteAccount('wg9:'.$this->newKey());
        $this->assertTrue(true);
    }

    public function test_the_conf_file_is_what_the_customer_receives(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec(['label' => 'ali 123 علی']));

        $files = $adapter->configFiles($r->externalId);

        $this->assertCount(1, $files);
        $this->assertSame('ali123.conf', $files[0]->filename);
        $this->assertSame('wireguard', $files[0]->protocol);
        $this->assertStringContainsString('[Interface]', $files[0]->contents);

        $adapter->setEnabled($r->externalId, false);
        $this->assertSame([], $adapter->configFiles($r->externalId), 'the panel serves live peers only');
    }

    public function test_an_amnezia_conf_is_labelled_as_one(): void
    {
        $this->configs['awg0'] = ['Name' => 'awg0', 'Status' => true, 'Protocol' => 'awg', 'ListenPort' => 51821];
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec(['locationRef' => 'awg0']));

        $this->assertSame('amneziawg', $adapter->configFiles($r->externalId)[0]->protocol);
    }

    // ── review: what the first version missed ───────────────────────────

    /** v4.2.x has no notes: the terms come from the jobs, and a renewal must not drop the data cap. */
    public function test_on_a_dashboard_without_notes_a_renewal_keeps_the_data_cap(): void
    {
        $this->notesSupported = false;
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());
        $key = explode(':', $r->externalId, 2)[1];
        $this->assertSame(50.0, $r->dataLimitGb, 'read back from the job');

        $after = $adapter->extend($r->externalId, CarbonImmutable::now()->addDays(60));

        $this->assertSame(50.0, $after->dataLimitGb);
        $this->assertSame('50', $this->jobFor($key, 'total_data')['Value'] ?? null, 'the cap job survives the renewal');
    }

    /** The panel's timer acted between our read and our write: the peer is already where we wanted it. */
    public function test_a_peer_that_changed_side_meanwhile_is_not_a_failure(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());
        $key = explode(':', $r->externalId, 2)[1];
        $this->peers['wg0'][$key]['notes'] = '[jirjirak] exp='.(time() - 60).' gb=50';
        $this->simMove('wg0', [$key], true);

        // Something else let it back just before our allow.
        $this->flipBeforeNextMove = $key;
        $this->assertSame('active', $adapter->extend($r->externalId, CarbonImmutable::now()->addDays(30))->status);

        // …and something else restricted it just before our restrict.
        $this->flipBeforeNextMove = $key;
        $this->assertSame('disabled', $adapter->setEnabled($r->externalId, false)->status);
    }

    public function test_a_held_spec_starts_its_clock_now_rather_than_never_ending(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['expiresAt' => null, 'holdDays' => 30]));

        $this->assertNotNull($r->expiresAt, 'this panel cannot wait for a first connection');
        $this->assertEqualsWithDelta(CarbonImmutable::now()->addDays(30)->getTimestamp(), $r->expiresAt->getTimestamp(), 5);
    }

    public function test_a_full_subnet_is_said_plainly(): void
    {
        $this->configs['wg0']['_full'] = true;

        try {
            $this->adapter()->createAccount($this->spec());
            $this->fail('a full configuration cannot take a peer');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no free IP address left', $e->getMessage());
        }
    }

    public function test_the_seller_reads_a_full_subnet_as_capacity_in_persian(): void
    {
        $this->configs['wg0']['_full'] = true;

        try {
            $this->adapter()->createAccount($this->spec());
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ظرفیت این کانفیگ WGDashboard', (string) ProvisionErrorText::explain($e->getMessage()));

            return;
        }
        $this->fail('a full configuration cannot take a peer');
    }

    /** The bot's own delivery: no link, no URI — the .conf arrives as a document in every mode. */
    public function test_the_customer_receives_the_conf_through_the_bots_delivery(): void
    {
        $panel = $this->panel();
        $panel->tenant->update(['bot_token' => '1:WGD', 'branding' => ['name' => 'Shop', 'delivery_mode' => 'sublink']]);
        $r = $this->adapter($panel)->createAccount($this->spec());
        $user = BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 8300, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => $r->externalId, 'subscription_url' => null, 'configs' => [],
            'data_limit_gb' => 50, 'expires_at' => $r->expiresAt, 'status' => 'active',
        ]);

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, 8300, $account->fresh()));

        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertStringContainsString('filename="ali_123.conf"', $sent);
        $this->assertStringNotContainsString('با پشتیبانی تماس بگیرید', $sent);
    }

    // ── the reconciliation read ─────────────────────────────────────────

    public function test_a_bulk_read_is_one_request_per_configuration(): void
    {
        $adapter = $this->adapter();
        $a = $adapter->createAccount($this->spec(['label' => 'a']))->externalId;
        $b = $adapter->createAccount($this->spec(['label' => 'b']))->externalId;
        $this->calls = [];

        $out = $adapter->getAccounts([$a, $b, 'wg0:'.$this->newKey(), 'wg9:'.$this->newKey(), 'not-an-id']);

        $this->assertSame([$a, $b], array_keys($out));
        $this->assertSame(2, count(array_filter($this->calls, fn ($c) => str_contains($c, 'getWireguardConfigurationInfo'))), 'wg0 and the vanished wg9');
        $this->assertSame([], $adapter->unreadable(), 'a configuration that is gone is an answer, not a failed read');
    }

    public function test_a_failed_bulk_read_is_unreadable_not_gone(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->down = true;   // one fake for the whole test: a second Http::fake() would stack, not replace

        $this->assertSame([], $adapter->getAccounts([$id]));
        $this->assertSame([$id], $adapter->unreadable());
    }

    public function test_online_peers_are_the_running_ones(): void
    {
        $adapter = $this->adapter();
        $on = $this->seedPeer('on', ['status' => 'running']);
        $this->seedPeer('idle');

        $this->assertSame(["wg0:{$on}"], $adapter->listOnline());
    }

    // ── the add-panel wizard ────────────────────────────────────────────

    public function test_the_wizard_asks_for_an_api_key_and_probes_it_before_saving(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'slug' => 'wgshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WG', 'bot_username' => 'wgbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $this->assertTrue(PanelType::tokenOnly('wgdashboard'));
        $this->assertSame(4, PanelType::wizardSteps('wgdashboard'));

        $this->botTap($tenant, 'paneltype:wgdashboard');
        $this->botType($tenant, 'WG آلمان');
        $this->botType($tenant, 'http://wg.test:10086/#/configuration/wg0');
        $this->assertSame('paneltoken', BotUser::where('telegram_id', 900)->first()->meta['awaiting'], 'a key, not a username');

        $this->botType($tenant, 'wrong-key');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first(), 'a dead key is refused before it is stored');

        $this->botTap($tenant, 'paneltype:wgdashboard');
        $this->botType($tenant, 'WG آلمان');
        $this->botType($tenant, 'http://wg.test:10086/#/configuration/wg0');
        $this->botType($tenant, self::KEY);

        $panel = Panel::where('tenant_id', $tenant->id)->sole();
        $this->assertSame('wgdashboard', $panel->type);
        $this->assertSame('http://wg.test:10086', $panel->base_url, 'the SPA route is not part of the address');
        $this->assertSame(self::KEY, $panel->token);
        $this->assertNull($panel->username);
    }

    public function test_the_address_keeps_an_app_prefix_and_drops_the_hash_route(): void
    {
        $this->assertSame('https://h.test/wgd', PanelScreen::tidyBaseUrl('wgdashboard', 'https://h.test/wgd/#/signin'));
        $this->assertSame('http://h.test:10086', PanelScreen::tidyBaseUrl('wgdashboard', 'http://h.test:10086/'));
    }

    private function botTap(Tenant $tenant, string $data): void
    {
        $this->botDispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]]);
    }

    private function botType(Tenant $tenant, string $text): void
    {
        $this->botDispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private'],
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    private function botDispatch(Tenant $tenant, array $payload): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));
    }

    /** v4.3.3 and older keep the names they had: created, moved and dropped through the old routes. */
    public function test_an_older_dashboard_is_asked_by_its_own_routes(): void
    {
        $this->oldJobs = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $key = explode(':', $id, 2)[1];
        $this->assertCount(2, $this->liveJobs($key));

        $to = CarbonImmutable::now()->addDays(90)->startOfSecond();
        $adapter->extend($id, $to);
        $adapter->setDataLimit($id, null);

        $this->assertSame($to->utc()->format('Y-m-d H:i:s'), $this->jobFor($key, 'date')['Value']);
        $this->assertCount(1, $this->liveJobs($key));
        $this->assertCount(1, array_filter($this->calls, fn ($c) => str_ends_with($c, '/api/PeerScheduleJob')), 'the new route is tried once');
    }

    /** A real refusal by the new route is an error — never a reason to try the old one. */
    public function test_a_refused_job_is_reported(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        Http::swap(tap(new Factory, fn ($f) => $f->fake(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/api/PeerScheduleJob')
            ? Http::response(['status' => false, 'message' => 'Peer does not exist', 'data' => null], 404)
            : $this->handle($r))));

        $this->expectExceptionMessage('Peer does not exist');
        $adapter->extend($id, CarbonImmutable::now()->addDays(90));
    }

    /** The first try added the peer and stopped before its jobs: adopted without them, it never ended. */
    public function test_a_retried_order_gets_the_jobs_its_first_try_did_not_write(): void
    {
        $adapter = $this->adapter();
        $first = $adapter->createAccount($this->spec())->externalId;
        $this->jobs = [];

        $again = $adapter->createAccount($this->spec(['claim' => fn () => true]))->externalId;

        $this->assertSame($first, $again);
        $this->assertCount(2, $this->liveJobs(explode(':', $first, 2)[1]));
    }
}
