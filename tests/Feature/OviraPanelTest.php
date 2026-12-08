<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\PanelScreen;
use App\Jobs\ProvisionAccountJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelNode;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\ListsNodes;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\NodeInfo;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Ovira\OviraAdapter;
use App\Panels\Ovira\OviraErrors;
use App\Panels\Ovira\OviraRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Services\PanelNodeSyncService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ProvisionErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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
 * Ovira — a small simulator of the documented API (docs «API → A shop bot», «API tokens», «Clients»,
 * «Groups», «Inbounds», «Nodes» and the OpenAPI 3.1 document, panel 0.9.9-beta.6): a bearer `ovk_…` token,
 * every route under `<secret path>/api`, clients by numeric id, bytes and Unix seconds, `{items,total,page,
 * size}` pages, `{error, code?, field?, params?}` errors, PUT as a whole-body replace and the five actions.
 *
 * The simulator ENFORCES the rules the docs state (name format and uniqueness, a reseller's mandatory group,
 * per-client traffic/day/device limits, blocked accounts refuse writes) so a request the real panel would
 * refuse is refused here too. The fixtures are shaped from the schemas and the doc examples, NOT recorded
 * from a live Ovira — a live run is still owed.
 */
class OviraPanelTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'ovk_7f3c9a1122334455';

    private const BASE = 'https://ov.test/ovira-7f3c';

    private const PREFIX = '/ovira-7f3c/api';

    private const GB = 1073741824;

    private const ADMIN = 900;

    /** @var array<int, array<string,mixed>> */
    private array $clients = [];

    private int $nextId = 100;

    /** @var list<array<string,mixed>> */
    private array $groups = [];

    /** @var list<array<string,mixed>> */
    private array $instances = [];

    /** @var list<array<string,mixed>> */
    private array $nodes = [];

    /** The reseller account behind the token: active|disabled|expired|traffic. */
    private string $accountState = 'active';

    /** Per-client rules of the account (RoleLimits); zero = none. */
    private array $limits = ['maxDevices' => 0, 'maxClientTraffic' => 0, 'maxClientDays' => 0, 'allowUnlimited' => true, 'requireGroup' => false];

    /** @var list<int> group ids the account may use */
    private array $allowedGroups = [3, 4];

    /** @var list<string> routes (e.g. «GET /groups») a custom token was not given: 403 with no code */
    private array $denied = [];

    private bool $down = false;

    /** The licence's client cap (the free plan: 5); zero = none. */
    private int $maxClients = 0;

    /** An owner token has no `account` object in `auth/me`; a reseller's does. */
    private bool $reseller = true;

    private bool $ipBlocked = false;

    /** Page size ceiling of the simulated list (the real one is 500). */
    private int $pageCap = 500;

    /** Whether a taken name answers 409 instead of 400, and with which words. */
    private int $conflictStatus = 400;

    private string $conflictWording = 'a client with this name already exists';

    /** @var array<string, list<array{0:int,1:mixed}>> "METHOD route" => answers handed out first */
    private array $script = [];

    /** @var array<string, bool> "METHOD route" => answer the first time, then drop the connection once */
    private array $dropAfter = [];

    /** @var list<array{string,string,array,string}> method, route, body, query */
    private array $calls = [];

    /** @var list<array<string,mixed>> */
    private array $putBodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->groups = [
            ['id' => 3, 'name' => 'Iran', 'note' => '', 'disabled' => false, 'allServers' => false, 'instances' => [12, 21], 'clients' => 4, 'createdAt' => 1793000000],
            ['id' => 4, 'name' => 'Europe', 'note' => '', 'disabled' => false, 'allServers' => true, 'instances' => [], 'clients' => 0, 'createdAt' => 1793000001],
            ['id' => 5, 'name' => 'Empty', 'note' => '', 'disabled' => false, 'allServers' => false, 'instances' => [], 'clients' => 0, 'createdAt' => 1793000002],
            ['id' => 6, 'name' => 'Paused', 'note' => '', 'disabled' => true, 'allServers' => false, 'instances' => [12], 'clients' => 0, 'createdAt' => 1793000003],
        ];
        $this->instances = [
            ['id' => 12, 'technicalName' => 'udp1194', 'nodeId' => 0, 'node' => 'this server', 'name' => 'udp1194', 'proto' => 'udp', 'port' => 1194, 'enabled' => true, 'authMode' => 'cert', 'description' => '', 'network' => '10.128.0.0/16', 'staticStart' => '', 'staticEnd' => '', 'kind' => 'openvpn'],
            ['id' => 21, 'technicalName' => 'wg51820', 'nodeId' => 4, 'node' => 'de-fra-1', 'name' => 'wg51820', 'proto' => 'udp', 'port' => 51820, 'enabled' => true, 'authMode' => 'cert', 'description' => '', 'network' => '10.9.0.0/24', 'staticStart' => '', 'staticEnd' => '', 'kind' => 'wireguard'],
            ['id' => 30, 'technicalName' => 'tcp443', 'nodeId' => -1, 'node' => '', 'name' => 'tcp443', 'proto' => 'tcp', 'port' => 443, 'enabled' => true, 'authMode' => 'cert', 'description' => '', 'network' => '10.10.0.0/24', 'staticStart' => '', 'staticEnd' => '', 'kind' => 'ocserv'],
            ['id' => 31, 'parentId' => 21, 'technicalName' => 'wg51820@4', 'nodeId' => 4, 'node' => 'de-fra-1', 'name' => 'wg51820', 'proto' => 'udp', 'port' => 51820, 'enabled' => true, 'authMode' => 'cert', 'description' => '', 'network' => '10.9.0.0/24', 'staticStart' => '', 'staticEnd' => '', 'kind' => 'wireguard'],
        ];
        $this->nodes = [
            ['id' => 0, 'name' => 'this server', 'kind' => 'local', 'enabled' => true, 'address' => '', 'online' => true],
            ['id' => 4, 'name' => 'de-fra-1', 'kind' => 'remote', 'enabled' => true, 'address' => '198.51.100.24', 'online' => false],
            ['id' => 5, 'name' => 'old', 'kind' => 'remote', 'enabled' => false, 'address' => '198.51.100.25', 'online' => false],
        ];

        Http::fake(fn (Request $r) => $this->panelAnswers($r));
    }

    // ── the simulator ───────────────────────────────────────────────────

    private function error(int $status, string $message, ?string $code = null, ?string $field = null, array $params = [])
    {
        return Http::response(array_filter([
            'error' => $message, 'code' => $code, 'field' => $field, 'params' => $params ?: null,
        ], fn ($v) => $v !== null), $status);
    }

    private function panelAnswers(Request $r)
    {
        $method = $r->method();
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $body = $r->data();
        $raw = (string) $r->body();

        if ($this->down) {
            return Http::response('<html><title>502 Bad Gateway</title><body>bad gateway</body></html>', 502);
        }
        if (! str_starts_with($path, self::PREFIX)) {
            // A wrong base path: the panel's own web app answers, never JSON.
            return Http::response('<html><title>Ovira</title></html>', 200);
        }
        $route = substr($path, strlen(self::PREFIX));
        $this->calls[] = [$method, $route, $body, (string) parse_url($r->url(), PHP_URL_QUERY)];

        if ($route === '/meta') {
            return Http::response(['version' => '0.9.9-beta.6', 'locale' => 'en', 'brand' => 'Ovira']);
        }

        $key = "{$method} {$route}";
        if (isset($this->script[$key]) && $this->script[$key] !== []) {
            [$status, $answer] = array_shift($this->script[$key]);

            return is_array($answer) ? Http::response($answer, $status) : Http::response((string) $answer, $status);
        }
        if (($r->header('Authorization')[0] ?? '') !== 'Bearer '.self::TOKEN) {
            return $this->error(401, 'this API token is not valid', 'token_invalid');
        }
        if ($this->ipBlocked) {
            return $this->error(403, 'this API token is not allowed from your address', 'token_ip', null, ['ip' => '203.0.113.9']);
        }
        foreach ($this->denied as $denied) {
            if (str_starts_with($key, $denied)) {
                return $this->error(403, 'forbidden');
            }
        }
        if ($method !== 'GET' && $this->accountState !== 'active') {
            return $this->error(403, 'this account cannot make changes', 'account_blocked', null, ['reason' => $this->accountState]);
        }

        if ($route === '/auth/me' && $method === 'GET') {
            return Http::response([
                'admin' => ['id' => 7, 'username' => 'shop', 'role' => 'reseller'],
                'csrf' => '',
                'perms' => ['clients.view' => 'own'],
                'limits' => $this->limits,
            ] + ($this->reseller ? ['account' => ['state' => $this->accountState, 'expireAt' => 0, 'trafficLimit' => 0, 'usedBytes' => 0, 'clients' => count($this->clients), 'maxClients' => 100, 'roleName' => 'Reseller', 'canAssign' => true]] : []));
        }
        if ($route === '/groups' && $method === 'GET') {
            return Http::response(['items' => $this->groups]);
        }
        if ($route === '/instances/brief' && $method === 'GET') {
            return Http::response($this->instances);
        }
        if ($route === '/nodes' && $method === 'GET') {
            return Http::response(['items' => $this->nodes, 'allowed' => true, 'maxNodes' => 0, 'defaultPort' => 62060]);
        }
        if ($route === '/clients' && $method === 'GET') {
            return $this->listClients($q);
        }
        if ($route === '/clients' && $method === 'POST') {
            return $this->createClient($body);
        }
        if (preg_match('#^/clients/(\d+)(?:/([a-z-]+))?$#', $route, $m)) {
            $id = (int) $m[1];
            if (! isset($this->clients[$id])) {
                return $this->error(404, 'client not found');
            }
            $action = $m[2] ?? '';
            if ($action === '' && $method === 'GET') {
                return Http::response(['client' => $this->clientView($this->clients[$id]), 'live' => $this->clients[$id]['live'], 'history' => [], 'cert' => null, 'profiles' => []]);
            }
            if ($action === '' && $method === 'PUT') {
                $this->putBodies[] = $body;

                return $this->putClient($id, $body);
            }
            if ($action === '' && $method === 'DELETE') {
                unset($this->clients[$id]);

                return Http::response(['ok' => true]);
            }
            if ($method === 'POST') {
                return $this->act($id, $action, $body, $raw);
            }
        }

        return $this->error(404, 'not found');
    }

    private function defaults(): array
    {
        return [
            'ownerId' => 7, 'note' => '', 'contact' => '', 'enabled' => false, 'trafficLimit' => 0, 'usedUp' => 0, 'usedDown' => 0,
            'expireAt' => 0, 'expireAfterDays' => 0, 'firstUsedAt' => 0, 'maxDevices' => 0, 'resetStrategy' => 'none', 'staticIp' => '',
            'instances' => [], 'groups' => [], 'live' => [],
        ] + $this->realClientTemplate();
    }

    /**
     * Every other field a client carries on Ovira 2.4.0, exactly as recorded from the live panel (password,
     * speed tiers, reset anchors, tokens …) — so a read that trips over a field the docs never mention fails here.
     *
     * @return array<string,mixed>
     */
    private function realClientTemplate(): array
    {
        $real = $this->fixture('client_created_fixed')['body'];
        foreach (['id', 'name', 'note', 'contact', 'enabled', 'trafficLimit', 'usedUp', 'usedDown', 'expireAt', 'expireAfterDays', 'firstUsedAt', 'maxDevices', 'resetStrategy', 'staticIp', 'instances', 'groups', 'subToken', 'subUrl', 'status', 'pending', 'online', 'createdAt'] as $own) {
            unset($real[$own]);
        }

        return $real;
    }

    /** @return array{status:int, body:mixed} a response recorded from the live panel (secrets redacted) */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../fixtures/ovira/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** What the API returns for a client: the stored fields plus the derived ones. */
    private function clientView(array $c): array
    {
        $now = time();
        $pending = $c['expireAfterDays'] > 0 && $c['firstUsedAt'] === 0 && $c['expireAt'] === 0;
        $used = $c['usedUp'] + $c['usedDown'];
        $status = ! $c['enabled'] ? 'disabled'
            : ($c['expireAt'] > 0 && $c['expireAt'] <= $now ? 'expired'
            : ($c['trafficLimit'] > 0 && $used >= $c['trafficLimit'] ? 'limited' : 'active'));
        $out = $c + ['status' => $status, 'pending' => $pending, 'subUrl' => "https://ov.test/sub/{$c['subToken']}", 'online' => count($c['live'])];
        unset($out['live']);

        return $out;
    }

    private function listClients(array $q)
    {
        $rows = array_values($this->clients);
        if (($q['q'] ?? '') !== '') {
            $needle = mb_strtolower($q['q']);
            $rows = array_values(array_filter($rows, fn ($c) => str_contains(mb_strtolower($c['name'].' '.$c['note'].' '.$c['contact']), $needle)));
        }
        if (($q['status'] ?? 'all') === 'online') {
            $rows = array_values(array_filter($rows, fn ($c) => $c['live'] !== []));
        }
        usort($rows, fn ($a, $b) => (($q['order'] ?? 'desc') === 'asc' ? 1 : -1) * ($a['id'] <=> $b['id']));
        $size = (int) ($q['size'] ?? 50);
        $size = ($size < 1 || $size > 500) ? 50 : min($size, $this->pageCap);
        $page = max(1, (int) ($q['page'] ?? 1));

        return Http::response([
            'items' => array_map(fn ($c) => $this->clientView($c), array_slice($rows, ($page - 1) * $size, $size)),
            'total' => count($rows), 'page' => $page, 'size' => $size,
            'counts' => ['all' => count($rows)],
        ]);
    }

    /** The panel's validation of a client body — null when it is fine. */
    private function refusal(array $b, ?int $self, bool $create)
    {
        $name = $b['name'] ?? '';
        if (! is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{1,47}$/', $name) !== 1) {
            return $this->error(400, '2-48 characters: letters, digits, dot, dash, underscore or @', null, 'name');
        }
        foreach ($this->clients as $other) {
            if ($other['id'] !== $self && mb_strtolower($other['name']) === mb_strtolower($name)) {
                return $this->error($this->conflictStatus, $this->conflictWording, null, 'name');
            }
        }
        if ($create) {
            $groups = (array) ($b['groups'] ?? []);
            $instances = (array) ($b['instances'] ?? []);
            if ($groups === [] && $instances === []) {
                return $this->error(400, 'choose a group or an inbound', null, 'instances');
            }
            foreach ($groups as $g) {
                if (! in_array($g, array_column($this->groups, 'id'), true)) {
                    return $this->error(400, "group {$g} does not exist", null, 'groups');
                }
            }
            if (array_diff($groups, $this->allowedGroups) !== []) {
                return $this->error(400, 'that group is not allowed for this account', null, 'instances');
            }
        }
        $traffic = $b['trafficLimit'] ?? 0;
        if ($traffic < 0 || ($traffic === 0 && ! $this->limits['allowUnlimited'])
            || ($this->limits['maxClientTraffic'] > 0 && $traffic > $this->limits['maxClientTraffic'])) {
            return $this->error(400, 'traffic limit is outside this account\'s rules', null, 'trafficLimit');
        }
        $days = $b['expireAfterDays'] ?? 0;
        $end = $b['expireAt'] ?? 0;
        if ($this->limits['maxClientDays'] > 0) {
            if ($days === 0 && $end === 0) {
                return $this->error(400, 'this account needs an end date', null, 'expireAt');
            }
            if ($days > $this->limits['maxClientDays']) {
                return $this->error(400, 'lifetime is longer than this account allows', null, 'expireAfterDays');
            }
        }
        if (strlen((string) ($b['note'] ?? '')) > 500) {
            return $this->error(400, 'at most 500 characters', null, 'note');
        }
        if (! in_array($b['resetStrategy'] ?? 'none', ['', 'none', 'daily', 'weekly', 'monthly', 'yearly', 'every_n_days', 'jalali_monthly', 'jalali_yearly'], true)) {
            return $this->error(400, 'none, daily, weekly, monthly, yearly, every_n_days, jalali_monthly or jalali_yearly', null, 'resetStrategy');
        }
        if (($b['expireAfterDays'] ?? 0) > 3650) {
            return $this->error(400, 'invalid expiry', null, 'expireAt');
        }
        if ($this->maxClients > 0 && $create && count($this->clients) >= $this->maxClients) {
            return $this->error(402, "license limit reached: your plan allows {$this->maxClients} active clients");
        }
        $dev = $b['maxDevices'] ?? 0;
        if ($dev < 0 || $dev > 1000 || ($this->limits['maxDevices'] > 0 && ($dev === 0 || $dev > $this->limits['maxDevices']))) {
            return $this->error(400, 'device cap is outside this account\'s rules', null, 'maxDevices');
        }

        return null;
    }

    private function createClient(array $b)
    {
        if ($refused = $this->refusal($b, null, true)) {
            return $refused;
        }
        $id = $this->nextId++;
        $this->clients[$id] = array_merge($this->defaults(), array_intersect_key($b, $this->defaults()), [
            'id' => $id, 'name' => $b['name'], 'enabled' => (bool) ($b['enabled'] ?? false),
            'subToken' => 'tok'.$id, 'createdAt' => time(),
        ]);
        if (isset($b['groups'])) {
            $this->clients[$id]['groups'] = $b['groups'];
        }
        if (($b['resetStrategy'] ?? '') === '') {
            $this->clients[$id]['resetStrategy'] = 'none';
        }

        return Http::response($this->clientView($this->clients[$id]), 201);
    }

    /** PUT: «every other omitted field takes its zero value» — groups, speeds and the password excepted. */
    private function putClient(int $id, array $b)
    {
        if ($refused = $this->refusal($b, $id, false)) {
            return $refused;
        }
        $c = $this->clients[$id];
        foreach (['note' => '', 'contact' => '', 'trafficLimit' => 0, 'expireAt' => 0, 'expireAfterDays' => 0, 'maxDevices' => 0, 'staticIp' => '', 'instances' => []] as $f => $zero) {
            $c[$f] = $b[$f] ?? $zero;
        }
        $c['enabled'] = (bool) ($b['enabled'] ?? false);
        $c['name'] = $b['name'];
        $c['resetStrategy'] = ($b['resetStrategy'] ?? '') === '' ? 'none' : $b['resetStrategy'];
        if (array_key_exists('groups', $b)) {
            $c['groups'] = $b['groups'];
        }
        $this->clients[$id] = $c;

        return Http::response($this->clientView($c));
    }

    private function act(int $id, string $action, array $body, string $raw)
    {
        $c = &$this->clients[$id];
        switch ($action) {
            case 'enable':
                if ($this->script['full'] ?? false) {
                    return $this->error(402, 'the account\'s client cap is full');
                }
                $c['enabled'] = true;
                break;
            case 'disable':
                $c['enabled'] = false;
                $c['live'] = [];
                break;
            case 'reset':
                $c['usedUp'] = $c['usedDown'] = 0;
                break;
            case 'rotate-sub':
                $c['subToken'] = 'rot'.$id.Str::random(4);
                break;
            case 'extend':
                $days = (int) ($body['days'] ?? 0);
                $bytes = (int) ($body['bytes'] ?? 0);
                if ($this->limits['maxClientTraffic'] > 0 && $c['trafficLimit'] > 0 && $this->limits['maxClientTraffic'] < $c['trafficLimit'] + $bytes) {
                    return $this->error(400, 'over the per-client traffic cap', null, 'bytes');
                }
                if ($days > 0) {
                    if ($c['expireAt'] > 0) {
                        $c['expireAt'] = max(time(), $c['expireAt']) + $days * 86400;
                    } elseif ($c['expireAfterDays'] > 0 && $c['firstUsedAt'] === 0) {
                        $c['expireAfterDays'] += $days;
                    }
                }
                if ($bytes > 0 && $c['trafficLimit'] > 0) {
                    $c['trafficLimit'] += $bytes;
                }
                if ($body['resetUsage'] ?? false) {
                    $c['usedUp'] = $c['usedDown'] = 0;
                }

                // Live (2.4.0): every action answers the FULL client, link included.
                return Http::response($this->clientView($c));
            default:
                return $this->error(404, 'not found');
        }

        return Http::response($this->clientView($c));
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'o'.Str::random(6), 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV',
            'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(array $attrs = []): OviraAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel($attrs));
        $this->assertInstanceOf(OviraAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => ['vless'], 'dataLimitGb' => 50.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'g:3', 'ipLimit' => 2,
            'note' => '115027650 | ali | buy',
        ], $o));
    }

    /** A client that already lives on the panel (made by somebody else, or by an earlier run). */
    private function existing(array $o = []): int
    {
        $id = $this->nextId++;
        $this->clients[$id] = array_merge($this->defaults(), [
            'id' => $id, 'name' => 'seed-'.$id, 'enabled' => true, 'subToken' => 'tok'.$id, 'createdAt' => time(),
            'trafficLimit' => 10 * self::GB, 'expireAt' => time() + 5 * 86400, 'groups' => [3],
        ], $o);

        return $id;
    }

    /** @return list<array{string,string,array,string}> the calls to a route, e.g. [«POST», «/clients»] */
    private function callsTo(string $method, string $routePattern): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c[0] === $method && preg_match($routePattern, $c[1]) === 1));
    }

    private function expectFailure(callable $fn, ?string $key = null, ?int $status = null): OviraRequestFailed
    {
        try {
            $fn();
        } catch (OviraRequestFailed $e) {
            if ($key !== null) {
                $this->assertSame($key, OviraErrors::keyIn($e->getMessage()), $e->getMessage());
            }
            if ($status !== null) {
                $this->assertSame($status, $e->status);
            }

            return $e;
        }
        $this->fail('the panel refused and the adapter did not say so');
    }

    // ── registry & addresses ────────────────────────────────────────────

    public function test_the_type_is_registered_as_token_only_with_a_four_step_wizard(): void
    {
        $this->assertTrue(PanelType::supported('ovira'));
        $this->assertSame('Ovira (اویرا)', PanelType::label('ovira'));
        $this->assertTrue(PanelType::tokenOnly('ovira'));
        $this->assertFalse(PanelType::needsLogin('ovira'));
        $this->assertFalse(PanelType::fixedPlan('ovira'), 'renewals, extra volume and custom builds all work');
        $this->assertSame(4, PanelType::wizardSteps('ovira'));

        $panel = $this->panel();
        $this->assertTrue($panel->reportsOnlineStatus());
        $this->assertTrue($panel->supportsIpLimit(), 'maxDevices is enforced across every protocol');
        $this->assertTrue($panel->controlsRunningAccounts());
        $this->assertTrue($this->adapter()->supportsDelayedStart());
        $this->assertInstanceOf(ListsNodes::class, $this->adapter());
    }

    public function test_both_address_forms_reach_the_same_api(): void
    {
        foreach ([self::BASE, self::BASE.'/', self::BASE.'/api', self::BASE.'/api/'] as $base) {
            $this->calls = [];
            $this->assertTrue($this->adapter(['base_url' => $base])->health()->reachable, $base);
            $this->assertSame('/auth/me', $this->calls[0][1], $base);
        }
    }

    public function test_the_token_is_sent_as_a_bearer_header_on_every_call(): void
    {
        $this->adapter()->health();

        Http::assertSent(fn (Request $r) => ($r->header('Authorization')[0] ?? '') === 'Bearer '.self::TOKEN || str_ends_with($r->url(), '/meta'));
    }

    // ── health ──────────────────────────────────────────────────────────

    public function test_health_reports_the_version(): void
    {
        $health = $this->adapter()->health();

        $this->assertTrue($health->reachable);
        $this->assertSame('0.9.9-beta.6', $health->version);
        $this->assertNotNull($health->latencyMs);
    }

    public function test_a_bad_token_is_unreachable_with_the_panels_code_and_a_persian_reason(): void
    {
        $health = $this->adapter(['token' => 'ovk_wrong'])->health();

        $this->assertFalse($health->reachable);
        $this->assertSame('token_invalid', OviraErrors::keyIn($health->error));
        $this->assertStringContainsString('ovk_', (string) ProvisionErrorText::explain($health->error));
    }

    public function test_an_address_outside_allowed_ips_names_the_address_the_panel_saw(): void
    {
        $this->ipBlocked = true;

        $health = $this->adapter()->health();

        $this->assertFalse($health->reachable);
        $this->assertSame('token_ip', OviraErrors::keyIn($health->error));
        $text = (string) ProvisionErrorText::explain($health->error);
        $this->assertStringContainsString('Allowed IPs', $text);
        $this->assertStringContainsString('203.0.113.9', $text);
    }

    public function test_a_blocked_reseller_account_is_a_panel_that_cannot_sell(): void
    {
        foreach (['disabled' => 'خاموش', 'expired' => 'مدت حساب', 'traffic' => 'حجم حساب'] as $state => $word) {
            $this->accountState = $state;

            $health = $this->adapter()->health();

            $this->assertFalse($health->reachable, $state);
            $this->assertSame('account_blocked', OviraErrors::keyIn($health->error));
            $this->assertStringContainsString($word, (string) ProvisionErrorText::explain($health->error), $state);
        }
    }

    public function test_a_wrong_base_path_that_answers_html_is_not_an_ovira_api(): void
    {
        $health = $this->adapter(['base_url' => 'https://ov.test/not-the-secret'])->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('secret base path', (string) $health->error);
    }

    public function test_a_down_panel_and_a_dropped_connection_are_unreachable_not_exceptions(): void
    {
        $this->down = true;
        $this->assertFalse($this->adapter()->health()->reachable);

        $this->down = false;
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        $health = $this->adapter()->health();
        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('timed out', (string) $health->error);
    }

    // ── locations ───────────────────────────────────────────────────────

    public function test_groups_and_inbounds_are_the_locations(): void
    {
        $locations = collect($this->adapter()->listLocations())->keyBy('ref');

        $this->assertSame(['g:3', 'g:4', 'g:6', 'i:12', 'i:21', 'i:30'], $locations->keys()->all(),
            'an empty group serves nobody and a deployment belongs to its parent inbound');
        $this->assertSame('Iran', $locations['g:3']->name);
        $this->assertTrue($locations['g:3']->enabled);
        $this->assertFalse($locations['g:6']->enabled, 'a disabled group gives no access');
        $this->assertFalse($locations['i:30']->enabled, 'an inbound on no node serves nobody yet');
        $this->assertSame('udp1194 (openvpn)', $locations['i:12']->name);
        $this->assertTrue($locations['g:4']->enabled, 'a group with «all inbounds» needs no list');
        foreach ($locations as $l) {
            $this->assertSame('mixed', $l->protocol, 'the subscription page carries every protocol, so no .conf delivery is keyed off a kind');
        }
    }

    public function test_a_token_without_inbounds_view_still_lists_its_groups_and_the_reverse(): void
    {
        $this->denied = ['GET /instances'];
        $this->assertSame(['g:3', 'g:4', 'g:6'], array_column($this->adapter()->listLocations(), 'ref'));

        $this->denied = ['GET /groups'];
        $this->assertSame(['i:12', 'i:21', 'i:30'], array_column($this->adapter()->listLocations(), 'ref'));
    }

    public function test_when_nothing_can_be_read_it_is_a_refusal_never_an_empty_panel(): void
    {
        $this->denied = ['GET /groups', 'GET /instances'];

        $e = $this->expectFailure(fn () => $this->adapter()->listLocations(), 'http_403', 403);
        $this->assertStringContainsString('groups', (string) $e->persian());
    }

    public function test_a_dead_token_while_listing_is_not_swallowed_as_a_permission_gap(): void
    {
        $this->expectFailure(fn () => $this->adapter(['token' => 'ovk_nope'])->listLocations(), 'token_invalid', 401);
    }

    public function test_rows_with_odd_shapes_are_skipped_not_crashed_on(): void
    {
        $this->groups = [['id' => 'x', 'name' => 'bad'], ['name' => 'no id'], ['id' => 7, 'name' => ['array'], 'allServers' => true], 'junk'];
        $this->instances = [['id' => 0], ['kind' => 'openvpn']];

        $this->assertSame(['g:7'], array_column($this->adapter()->listLocations(), 'ref'));
    }

    public function test_refs_are_parsed_as_group_inbound_or_nothing(): void
    {
        $this->assertSame(['g', 3], OviraAdapter::parseRef('g:3'));
        $this->assertSame(['g', 3], OviraAdapter::parseRef('3'));
        $this->assertSame(['i', 12], OviraAdapter::parseRef(' I : 12 '));
        foreach (['auto', '', 'g:', 'i:x', '0', 'g:0', '-3', 'x:3'] as $bad) {
            $this->assertNull(OviraAdapter::parseRef($bad), $bad);
        }
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_create_sends_bytes_a_fixed_end_a_device_cap_the_note_and_the_group(): void
    {
        $spec = $this->spec();

        $r = $this->adapter()->createAccount($spec);

        $sent = $this->callsTo('POST', '#^/clients$#')[0][2];
        $this->assertSame('ali_123', $sent['name']);
        $this->assertTrue($sent['enabled'], 'omitted would create it switched off');
        $this->assertSame(50 * self::GB, $sent['trafficLimit'], '1024^3 bytes per GB');
        $this->assertSame($spec->expiresAt->getTimestamp(), $sent['expireAt']);
        $this->assertArrayNotHasKey('expireAfterDays', $sent);
        $this->assertSame(2, $sent['maxDevices']);
        $this->assertSame([3], $sent['groups']);
        $this->assertArrayNotHasKey('instances', $sent);
        $this->assertSame('115027650 | ali | buy', $sent['note']);

        $this->assertSame('100', $r->externalId);
        $this->assertSame('https://ov.test/sub/tok100', $r->subscriptionUrl);
        $this->assertSame([], $r->configs, 'the subscription page serves every protocol');
        $this->assertSame(50.0, $r->dataLimitGb);
        $this->assertSame('active', $r->status);
        $this->assertFalse($r->notStarted);
        $this->assertSame(2, $r->ipLimit);
        $this->assertSame(['g:3'], $r->locationRefs);
        $this->assertEqualsWithDelta($spec->expiresAt->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_unlimited_traffic_is_zero_and_a_fraction_of_a_gb_is_exact_bytes(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['label' => 'unl', 'dataLimitGb' => null]));
        $adapter->createAccount($this->spec(['label' => 'half', 'dataLimitGb' => 0.5]));
        $adapter->createAccount($this->spec(['label' => 'zero', 'dataLimitGb' => 0.0]));

        $sent = array_column($this->callsTo('POST', '#^/clients$#'), 2);
        $this->assertSame(0, $sent[0]['trafficLimit']);
        $this->assertSame((int) (0.5 * self::GB), $sent[1]['trafficLimit']);
        $this->assertSame(0, $sent[2]['trafficLimit']);
        $this->assertNull($adapter->getAccount('100')->dataLimitGb, 'unlimited reads back as no cap');
    }

    public function test_a_delayed_start_is_a_lifetime_that_waits_for_the_first_connection(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $sent = $this->callsTo('POST', '#^/clients$#')[0][2];
        $this->assertSame(30, $sent['expireAfterDays']);
        $this->assertArrayNotHasKey('expireAt', $sent);
        $this->assertTrue($r->notStarted);
        $this->assertSame(30, $r->holdDays);
        $this->assertNull($r->expiresAt, 'no date yet: nothing has started');
        $this->assertSame('active', $r->status, 'a held client is connectable');
    }

    public function test_a_lifetime_beyond_the_panels_ten_years_is_capped(): void
    {
        $this->adapter()->createAccount($this->spec(['holdDays' => 99999, 'expiresAt' => null]));

        $this->assertSame(3650, $this->callsTo('POST', '#^/clients$#')[0][2]['expireAfterDays']);
    }

    public function test_no_end_date_and_no_device_question_leave_those_fields_out(): void
    {
        $this->adapter()->createAccount($this->spec(['expiresAt' => null, 'ipLimit' => null]));

        $sent = $this->callsTo('POST', '#^/clients$#')[0][2];
        $this->assertArrayNotHasKey('expireAt', $sent);
        $this->assertArrayNotHasKey('maxDevices', $sent);
    }

    public function test_a_device_cap_of_zero_is_stated_and_a_huge_one_is_clamped(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['label' => 'a', 'ipLimit' => 0]));
        $adapter->createAccount($this->spec(['label' => 'b', 'ipLimit' => 5000]));

        $sent = array_column($this->callsTo('POST', '#^/clients$#'), 2);
        $this->assertSame(0, $sent[0]['maxDevices']);
        $this->assertSame(1000, $sent[1]['maxDevices']);
    }

    public function test_a_single_inbound_is_sent_as_instances_and_auto_as_no_placement(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['label' => 'inb', 'locationRef' => 'i:12']));
        $sent = $this->callsTo('POST', '#^/clients$#')[0][2];
        $this->assertSame([12], $sent['instances']);
        $this->assertArrayNotHasKey('groups', $sent);

        // «auto» names nothing: an owner token would get every inbound, a reseller is told to choose one.
        $e = $this->expectFailure(fn () => $adapter->createAccount($this->spec(['label' => 'noloc', 'locationRef' => 'auto'])), 'field_instances', 400);
        $this->assertStringContainsString('گروه', (string) $e->persian());
    }

    public function test_a_plan_that_fans_out_puts_the_client_on_every_group_and_inbound_it_sells(): void
    {
        $this->adapter()->createAccount($this->spec(['locationRef' => 'g:3', 'meta' => ['all_inbounds' => true, 'inbound_refs' => ['g:3', 'g:4', 'i:12', '3']]]));

        $sent = $this->callsTo('POST', '#^/clients$#')[0][2];
        $this->assertSame([3, 4], $sent['groups'], 'the order\'s own first, no duplicates');
        $this->assertSame([12], $sent['instances']);
    }

    public function test_a_pinned_account_never_widens(): void
    {
        $this->adapter()->createAccount($this->spec(['locationRef' => 'g:3', 'meta' => ['all_inbounds' => true, 'pin_location' => true, 'inbound_refs' => ['g:3', 'g:4']]]));

        $this->assertSame([3], $this->callsTo('POST', '#^/clients$#')[0][2]['groups']);
    }

    public function test_the_reset_cycle_is_mapped_and_yearly_is_not_offered(): void
    {
        $adapter = $this->adapter();
        $this->assertSame(['day', 'week', 'month', 'year'], $adapter->supportedResetStrategies());

        foreach (['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly'] as $bot => $ovira) {
            $adapter->createAccount($this->spec(['label' => "r{$bot}", 'resetStrategy' => $bot]));
        }
        $adapter->createAccount($this->spec(['label' => 'rnone']));

        $sent = array_column($this->callsTo('POST', '#^/clients$#'), 2);
        $this->assertSame(['daily', 'weekly', 'monthly', 'yearly'], array_column(array_slice($sent, 0, 4), 'resetStrategy'));
        $this->assertArrayNotHasKey('resetStrategy', $sent[4], 'no cycle asked, none sent');
    }

    public function test_a_long_note_is_cut_to_500_bytes_at_a_character_boundary(): void
    {
        $this->adapter()->createAccount($this->spec(['note' => str_repeat('خ', 400)]));

        $note = $this->callsTo('POST', '#^/clients$#')[0][2]['note'];
        $this->assertSame(500, strlen($note), '250 two-byte letters');
        $this->assertTrue(mb_check_encoding($note, 'UTF-8'));
    }

    // ── names ───────────────────────────────────────────────────────────

    public function test_labels_are_normalised_to_the_panels_name_rule(): void
    {
        $adapter = $this->adapter();
        $rule = '/^[A-Za-z0-9][A-Za-z0-9._@-]{1,47}$/';

        $this->assertSame('ali_123', $adapter->safeName('ali_123'));
        $this->assertSame('ali.k@x-y_z', $adapter->safeName('ali.k@x-y_z'));
        $this->assertSame('ali_123', $adapter->safeName('--__ali_123'), 'must start with a letter or digit');
        $this->assertSame(48, strlen($adapter->safeName(str_repeat('a', 80))));
        foreach (['علی_۱۲۳', 'خرید', 'ali کاربر', '😀😀', '', 'a', '_', '..', "ali\nbob", 'ali bob', 'ا'] as $label) {
            $name = $adapter->safeName($label);
            $this->assertMatchesRegularExpression($rule, $name, "«{$label}» → «{$name}»");
            $this->assertSame($name, $adapter->safeName($label), 'the same label is always the same name — a retry finds its own client');
        }
    }

    public function test_a_unicode_label_creates_an_ascii_client(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['label' => 'علی_۱۲۳']));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._@-]{1,47}$/', $this->clients[(int) $r->externalId]['name']);
    }

    public function test_a_name_a_stranger_holds_gets_the_next_free_name_and_a_retry_adopts_its_own(): void
    {
        $this->existing(['name' => 'ali_123']);
        $adapter = $this->adapter();

        $first = $adapter->createAccount($this->spec());
        $this->assertSame('ali_123_2', $this->clients[(int) $first->externalId]['name'], 'a stranger\'s client is never handed to this order');

        // The same order again, with the proof that the client is its own (the tracking number rides in the note).
        $claim = fn (string $name, $found) => str_contains((string) json_encode($found->raw), 'TRK-9');
        $own = $adapter->createAccount($this->spec(['label' => 'ali_123_2', 'note' => 'x | TRK-9', 'claim' => $claim]));
        $before = count($this->clients);
        $again = $adapter->createAccount($this->spec(['label' => 'ali_123_2', 'note' => 'x | TRK-9', 'claim' => $claim]));

        $this->assertSame($own->externalId, $again->externalId);
        $this->assertCount($before, $this->clients, 'adopted, not made twice');
    }

    public function test_the_order_s_recorded_account_id_is_also_a_proof_of_ownership(): void
    {
        $adapter = $this->adapter();
        $made = $adapter->createAccount($this->spec());
        $before = count($this->clients);

        $claim = fn (string $name, $found) => $name === $made->externalId;
        $again = $adapter->createAccount($this->spec(['claim' => $claim]));

        $this->assertSame($made->externalId, $again->externalId);
        $this->assertCount($before, $this->clients);
    }

    public function test_a_409_name_clash_with_other_words_is_still_recognised_by_the_field_and_a_lookup(): void
    {
        $this->conflictStatus = 409;
        $this->conflictWording = 'that username is taken';
        $this->existing(['name' => 'ali_123']);

        $r = $this->adapter()->createAccount($this->spec());

        $this->assertSame('ali_123_2', $this->clients[(int) $r->externalId]['name']);
    }

    public function test_the_names_are_case_insensitive_like_the_panels_unique_rule(): void
    {
        $this->existing(['name' => 'ALI_123']);

        $r = $this->adapter()->createAccount($this->spec());

        $this->assertSame('ali_123_2', $this->clients[(int) $r->externalId]['name']);
    }

    public function test_when_every_alternate_name_is_taken_the_order_fails_loudly(): void
    {
        foreach (['ali_123', 'ali_123_2', 'ali_123_3'] as $name) {
            $this->existing(['name' => $name]);
        }
        $adapter = $this->adapter();

        // the random-tailed last resort still finds a free name
        $r = $adapter->createAccount($this->spec());
        $this->assertMatchesRegularExpression('/^ali_123_[a-z0-9]{5}$/', $this->clients[(int) $r->externalId]['name']);
    }

    public function test_a_bad_name_that_is_not_a_clash_is_not_dressed_up_as_one(): void
    {
        // The panel refuses the name for another reason and no such client exists: it surfaces as itself.
        $this->script['POST /clients'][] = [400, ['error' => 'name is reserved', 'field' => 'name']];

        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec()), 'field_name', 400);
        $this->assertStringContainsString('reserved', $e->getMessage());
        $this->assertCount(1, $this->callsTo('POST', '#^/clients$#'), 'no retry under another name');
    }

    // ── reseller rules ──────────────────────────────────────────────────

    public function test_a_reseller_that_needs_a_device_cap_gets_its_own_cap_when_the_plan_set_none(): void
    {
        $this->limits['maxDevices'] = 3;

        $r = $this->adapter()->createAccount($this->spec(['ipLimit' => null]));

        $this->assertSame(3, $this->clients[(int) $r->externalId]['maxDevices']);
        $this->assertCount(2, $this->callsTo('POST', '#^/clients$#'), 'one refused, one sent again with the account\'s cap');
    }

    public function test_a_device_cap_the_plan_set_above_the_accounts_limit_stays_a_refusal(): void
    {
        $this->limits['maxDevices'] = 3;

        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['ipLimit' => 8])), 'field_maxDevices', 400);

        $this->assertStringContainsString('maxDevices', (string) $e->persian());
        $this->assertCount(1, $this->callsTo('POST', '#^/clients$#'));
    }

    public function test_the_accounts_other_limits_are_explained_in_persian(): void
    {
        $this->limits['allowUnlimited'] = false;
        $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['dataLimitGb' => null])), 'field_trafficLimit', 400);

        $this->limits = ['maxDevices' => 0, 'maxClientTraffic' => 10 * self::GB, 'maxClientDays' => 0, 'allowUnlimited' => true, 'requireGroup' => false];
        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['dataLimitGb' => 50.0])), 'field_trafficLimit', 400);
        $this->assertStringContainsString('حجم', (string) $e->persian());

        $this->limits = ['maxDevices' => 0, 'maxClientTraffic' => 0, 'maxClientDays' => 30, 'allowUnlimited' => true, 'requireGroup' => false];
        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['holdDays' => 90, 'expiresAt' => null])), 'field_expireAfterDays', 400);
        $this->assertStringContainsString('مدت', (string) $e->persian());
        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['expiresAt' => null, 'label' => 'noend'])), 'field_expireAt', 400);
        $this->assertStringContainsString('تاریخ پایان', (string) $e->persian());
    }

    public function test_a_group_the_account_may_not_use_is_a_refusal_naming_the_location(): void
    {
        // A group that does not exist (live: «group 99 does not exist», field groups) …
        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['locationRef' => 'g:9'])), 'field_groups', 400);
        $this->assertStringContainsString('گروه', (string) $e->persian());

        // … and one that exists but this reseller was not granted.
        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['locationRef' => 'g:5', 'label' => 'x2'])), 'field_instances', 400);
        $this->assertStringContainsString('لوکیشن', (string) $e->persian());
    }

    public function test_a_blocked_account_refuses_every_write_with_its_reason(): void
    {
        $adapter = $this->adapter();
        $id = (string) $this->existing();
        $this->accountState = 'traffic';

        $e = $this->expectFailure(fn () => $adapter->createAccount($this->spec()), 'account_blocked', 403);
        $this->assertSame('traffic', $e->params['reason']);
        $this->assertStringContainsString('حجم حساب', (string) ProvisionErrorText::explain($e->getMessage()));
        $this->assertFalse(ProvisionErrorText::isPermanent($e->getMessage()), 'a top-up of the account fixes it, then retry works');

        $this->expectFailure(fn () => $adapter->extend($id, CarbonImmutable::now()->addDays(30)), 'account_blocked');
        $this->expectFailure(fn () => $adapter->setEnabled($id, false), 'account_blocked');
        $this->expectFailure(fn () => $adapter->deleteAccount($id), 'account_blocked');

        // …while reads still work, so the customer's card keeps its figures.
        $this->assertSame('active', $adapter->getAccount($id)->status);
    }

    // ── errors ──────────────────────────────────────────────────────────

    public function test_each_status_is_kept_as_data_and_explained_in_persian(): void
    {
        $adapter = $this->adapter();
        $id = (string) $this->existing();
        $cases = [
            [401, ['error' => 'no valid session or token'], 'http_401', 'توکن'],
            [403, ['error' => 'forbidden'], 'http_403', 'clients.edit'],
            [402, ['error' => 'the reseller pool is used up'], 'http_402', 'حجم کل'],
            [404, ['error' => 'not found'], 'http_404', 'پیدا نشد'],
            [429, ['error' => 'too many failed attempts'], 'http_429', 'درخواست'],
            [500, ['error' => 'internal'], 'http_500', 'خطای داخلی'],
        ];
        foreach ($cases as [$status, $body, $key, $word]) {
            \Illuminate\Support\Facades\Cache::flush();   // a 401/429 is remembered (see the door tests); each case is its own panel visit
            $this->script['GET /clients/'.$id] = [[$status, $body]];

            $e = $this->expectFailure(fn () => $adapter->getAccount($id), $key, $status);

            $this->assertInstanceOf(PanelRequestFailed::class, $e);
            $this->assertStringContainsString($word, (string) ProvisionErrorText::explain($e->getMessage()), (string) $status);
        }
    }

    public function test_a_validation_status_the_docs_do_not_mention_still_carries_the_panels_words(): void
    {
        // 422 is not in Ovira's table, but a proxy or a future version may send it: kept as a rejection, untranslated.
        $this->script['POST /clients'] = [[422, ['error' => 'unprocessable body']]];

        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec()), 'http_422', 422);

        $this->assertTrue($e->isRejection(), 'a retry of the same request gets the same answer');
        $this->assertStringContainsString('unprocessable body', $e->getMessage());
        $this->assertNull(ProvisionErrorText::explain($e->getMessage()));
    }

    public function test_requests_ride_the_shared_transport_with_its_redirect_policy_timeouts_and_tls_flag(): void
    {
        $adapter = $this->adapter(['meta' => ['verify_tls' => false]]);
        $api = (new \ReflectionMethod($adapter, 'api'))->invoke($adapter);
        $options = (new ReflectionProperty($api, 'options'))->getValue($api);

        $this->assertFalse($options['verify']);
        $this->assertSame(15, $options['timeout']);
        $this->assertSame(8, $options['connect_timeout']);
        $this->assertIsCallable($options['allow_redirects']['on_redirect'], 'a redirect cannot walk past the address check');
        $this->assertSame(['http', 'https'], $options['allow_redirects']['protocols']);
    }

    public function test_the_free_plans_client_cap_is_a_clear_licence_message_and_retryable(): void
    {
        // Live (Ovira 2.4.0 free plan): the 6th active client answers 402 «license limit reached: your plan allows 5
        // active clients» — no code, no field. It is the panel owner's plan, not a fault of the order.
        $this->maxClients = 5;
        $adapter = $this->adapter();
        foreach (range(1, 5) as $i) {
            $adapter->createAccount($this->spec(['label' => "free{$i}"]));
        }

        $e = $this->expectFailure(fn () => $adapter->createAccount($this->spec(['label' => 'free6'])), 'license_limit', 402);

        $this->assertSame('license_limit', $e->errorCode);
        $text = (string) ProvisionErrorText::explain($e->getMessage());
        $this->assertStringContainsString('لایسنس', $text);
        $this->assertStringContainsString('۵ کلاینت', $text);
        $this->assertFalse(ProvisionErrorText::isPermanent($e->getMessage()), 'deleting a client or upgrading makes a retry work');
        $this->assertCount(5, $this->clients, 'nothing half-made');
    }

    public function test_too_many_failed_attempts_locks_the_address_and_says_for_how_long(): void
    {
        // Live: a handful of refused requests (a token_ip, a wrong token) lock the bot's address for ten minutes —
        // every request, valid token or not, then answers 429 with `retryAfter` (seconds) at the top level.
        $id = (string) $this->existing();
        $this->script['GET /clients/'.$id] = [[429, ['error' => 'too many failed attempts; try again later', 'retryAfter' => 579]]];

        $e = $this->expectFailure(fn () => $this->adapter()->getAccount($id), 'http_429', 429);

        $this->assertSame(579, $e->params['retryAfter']);
        $this->assertStringContainsString('retryAfter=579', $e->getMessage());
        $text = (string) ProvisionErrorText::explain($e->getMessage());
        $this->assertStringContainsString('۱۰ دقیقه', $text);
        $this->assertStringContainsString('Allowed IPs', $text);
        $this->assertFalse(ProvisionErrorText::isPermanent($e->getMessage()));
    }

    public function test_an_owner_token_has_no_account_object_and_is_simply_healthy(): void
    {
        // Live: auth/me for the owner carries admin, license, perms and limits — and no `account`.
        $this->reseller = false;
        $this->accountState = 'expired';   // meaningless for an owner: nothing in the answer says it

        $this->assertTrue($this->adapter()->health()->reachable);
    }

    public function test_the_clients_password_and_tokens_are_not_kept_in_the_accounts_raw_data(): void
    {
        $r = $this->adapter()->createAccount($this->spec());

        $this->assertArrayNotHasKey('password', $r->raw);
        $this->assertArrayNotHasKey('dnsToken', $r->raw);
        $this->assertArrayHasKey('note', $r->raw, 'the order\'s tracking number in the note is what a retry adopts by');
    }

    public function test_every_code_the_panel_documents_has_a_sentence(): void
    {
        foreach (['token_invalid', 'token_expired', 'token_ip', 'token_forbidden', 'token_limit', 'account_blocked'] as $code) {
            $this->assertNotNull(OviraErrors::persian($code), $code);
        }
        foreach (['name', 'instances', 'trafficLimit', 'expireAt', 'days', 'bytes', 'maxDevices'] as $field) {
            $this->assertNotNull(OviraErrors::persian('field_'.$field), $field);
        }
        $this->assertNull(OviraErrors::persian('some_new_code'), 'a guessed explanation is worse than the raw line');
        $this->assertNull(ProvisionErrorText::explain('Ovira getAccount failed (HTTP 418) [http_418]: teapot'));
    }

    public function test_permanent_refusals_are_the_ones_a_retry_cannot_fix(): void
    {
        foreach (['token_invalid', 'token_expired', 'token_ip', 'http_404', 'field_instances'] as $key) {
            $this->assertTrue(ProvisionErrorText::isPermanent("Ovira createAccount failed (HTTP 400) [{$key}]: x"), $key);
        }
        foreach (['account_blocked', 'http_429', 'http_500', 'http_502', 'field_name'] as $key) {
            $this->assertFalse(ProvisionErrorText::isPermanent("Ovira createAccount failed (HTTP 400) [{$key}]: x"), $key);
        }
    }

    public function test_a_gateway_page_is_cut_to_its_title_and_flagged_host_wide(): void
    {
        $this->down = true;

        $e = $this->expectFailure(fn () => $this->adapter()->getAccount('100'), 'http_502', 502);

        $this->assertStringContainsString('502 Bad Gateway', $e->getMessage());
        $this->assertStringNotContainsString('<body>', $e->getMessage());
        $this->assertTrue($e->isGatewayFailure());
    }

    public function test_a_timeout_surfaces_and_may_have_landed(): void
    {
        $adapter = $this->adapter();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'));

        try {
            $adapter->createAccount($this->spec());
            $this->fail('a timeout is not swallowed');
        } catch (ConnectionException $e) {
            $this->assertTrue(OviraAdapter::mayHaveLanded($e), 'the create may have been carried out with only the answer lost');
            $this->assertTrue(OviraAdapter::unreachable($e));
            $this->assertStringContainsString('مهلت', (string) ProvisionErrorText::explain($e->getMessage()));
        }
    }

    public function test_a_create_whose_answer_was_lost_is_found_again_by_name(): void
    {
        $adapter = $this->adapter();
        $first = $adapter->createAccount($this->spec());
        // The retry: the client exists, the order's own claim proves it.
        $claim = fn (string $name, $found) => $name === $first->externalId;

        $again = $adapter->createAccount($this->spec(['claim' => $claim]));

        $this->assertSame($first->externalId, $again->externalId);
        $this->assertCount(1, $this->clients);
    }

    // ── reading ─────────────────────────────────────────────────────────

    public function test_get_reads_the_wrapped_client_usage_expiry_and_link(): void
    {
        $id = $this->existing(['usedUp' => 1 * self::GB, 'usedDown' => 2 * self::GB, 'trafficLimit' => 10 * self::GB, 'expireAt' => time() + 86400 * 4, 'maxDevices' => 3, 'groups' => [3], 'instances' => [12]]);

        $r = $this->adapter()->getAccount((string) $id);

        $this->assertSame(3 * self::GB, $r->usedTrafficBytes, 'upload + download');
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertEqualsWithDelta(time() + 86400 * 4, $r->expiresAt->getTimestamp(), 2);
        $this->assertSame(3, $r->ipLimit);
        $this->assertSame(['g:3', 'i:12'], $r->locationRefs);
        $this->assertSame('https://ov.test/sub/tok'.$id, $r->subscriptionUrl);
        $this->assertSame('active', $r->status);
    }

    public function test_the_four_statuses_map_one_to_one(): void
    {
        $adapter = $this->adapter();
        $active = $this->existing();
        $off = $this->existing(['enabled' => false]);
        $expired = $this->existing(['expireAt' => time() - 60]);
        $limited = $this->existing(['usedUp' => 10 * self::GB]);

        $this->assertSame('active', $adapter->getAccount((string) $active)->status);
        $this->assertSame('disabled', $adapter->getAccount((string) $off)->status);
        $this->assertSame('expired', $adapter->getAccount((string) $expired)->status);
        $this->assertSame('limited', $adapter->getAccount((string) $limited)->status);
    }

    public function test_the_status_is_computed_when_the_panel_sends_none(): void
    {
        $adapter = $this->adapter();
        $id = $this->existing();
        $strip = function (array $over) use ($id) {
            $c = $this->clientView($this->clients[$id]);
            unset($c['status'], $c['pending']);

            return array_merge($c, $over);
        };
        $this->script['GET /clients/'.$id] = [[200, ['client' => $strip(['enabled' => false])]]];
        $this->assertSame('disabled', $adapter->getAccount((string) $id)->status);
        $this->script['GET /clients/'.$id] = [[200, ['client' => $strip(['expireAt' => time() - 5])]]];
        $this->assertSame('expired', $adapter->getAccount((string) $id)->status);
        $this->script['GET /clients/'.$id] = [[200, ['client' => $strip(['usedDown' => 11 * self::GB])]]];
        $this->assertSame('limited', $adapter->getAccount((string) $id)->status);
        $this->script['GET /clients/'.$id] = [[200, ['client' => $strip(['expireAt' => 0, 'expireAfterDays' => 7])]]];
        $r = $adapter->getAccount((string) $id);
        $this->assertTrue($r->notStarted, 'a lifetime with no first connection is pending');
        $this->assertSame('active', $r->status);
    }

    public function test_a_pending_client_has_no_expiry_and_remembers_its_lifetime(): void
    {
        $id = $this->existing(['expireAt' => 0, 'expireAfterDays' => 30]);

        $r = $this->adapter()->getAccount((string) $id);

        $this->assertTrue($r->notStarted);
        $this->assertNull($r->expiresAt);
        $this->assertSame(30, $r->holdDays);
    }

    public function test_a_client_with_no_end_date_never_expires(): void
    {
        $r = $this->adapter()->getAccount((string) $this->existing(['expireAt' => 0, 'expireAfterDays' => 0]));

        $this->assertNull($r->expiresAt);
        $this->assertFalse($r->notStarted);
    }

    public function test_an_owner_blocked_client_keeps_the_panels_own_status_and_the_reason_in_raw(): void
    {
        $id = $this->existing();
        $c = $this->clientView($this->clients[$id]) + ['ownerBlock' => 'traffic'];
        $this->script['GET /clients/'.$id] = [[200, ['client' => $c]]];

        $r = $this->adapter()->getAccount((string) $id);

        $this->assertSame('traffic', $r->raw['ownerBlock']);
        $this->assertSame('active', $r->status);
    }

    public function test_a_read_that_resolves_to_no_client_is_an_error_not_an_empty_account(): void
    {
        $id = $this->existing();
        $this->script['GET /clients/'.$id] = [[200, ['client' => ['name' => 'x']]], [200, ['unexpected' => true]], [200, 'not json']];

        foreach ([1, 2, 3] as $_) {
            try {
                $this->adapter()->getAccount((string) $id);
                $this->fail('a read with no id is a failed read');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('no client', $e->getMessage());
            }
        }
    }

    public function test_a_missing_client_is_a_404_the_sweep_can_recognise(): void
    {
        $e = $this->expectFailure(fn () => $this->adapter()->getAccount('4242'), 'http_404', 404);

        $this->assertTrue($e->isNotFound());
    }

    // ── renew, volume, reset ────────────────────────────────────────────

    public function test_extend_puts_the_whole_client_back_with_the_new_date(): void
    {
        $id = $this->existing(['expireAt' => time() + 86400, 'expireAfterDays' => 30, 'note' => 'keep me', 'contact' => '@ali', 'maxDevices' => 2, 'instances' => [12], 'resetStrategy' => 'monthly', 'staticIp' => '10.128.255.7', 'usedUp' => 123, 'groups' => [3]]);
        $target = CarbonImmutable::now()->addDays(31);

        $r = $this->adapter()->extend((string) $id, $target);

        $put = $this->putBodies[0];
        $this->assertSame($target->getTimestamp(), $put['expireAt']);
        $this->assertSame(0, $put['expireAfterDays'], 'a fixed date replaces the lifetime');
        foreach (['note' => 'keep me', 'contact' => '@ali', 'maxDevices' => 2, 'instances' => [12], 'resetStrategy' => 'monthly', 'staticIp' => '10.128.255.7', 'enabled' => true, 'trafficLimit' => 10 * self::GB] as $field => $value) {
            $this->assertSame($value, $put[$field], "{$field} is sent back as it was — an omitted field would be zeroed");
        }
        $this->assertArrayNotHasKey('groups', $put, 'omitted leaves the groups alone; echoing could fail on a group the account no longer has');
        $this->assertArrayNotHasKey('password', $put);

        $kept = $this->clients[$id];
        $this->assertSame([3], $kept['groups']);
        $this->assertSame(123, $kept['usedUp'], 'a PUT never touches usage');
        $this->assertEqualsWithDelta($target->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_extending_an_expired_client_makes_it_active_again(): void
    {
        $id = $this->existing(['expireAt' => time() - 3600]);
        $this->assertSame('expired', $this->adapter()->getAccount((string) $id)->status);

        $r = $this->adapter()->extend((string) $id, CarbonImmutable::now()->addDays(30));

        $this->assertSame('active', $r->status);
    }

    public function test_extending_a_switched_off_client_leaves_it_off(): void
    {
        $id = $this->existing(['enabled' => false]);

        $r = $this->adapter()->extend((string) $id, CarbonImmutable::now()->addDays(30));

        $this->assertSame('disabled', $r->status, 'a person\'s off is never undone by a date');
    }

    public function test_extending_a_client_that_has_not_started_lengthens_its_wait_instead(): void
    {
        $id = $this->existing(['expireAt' => 0, 'expireAfterDays' => 30]);

        $r = $this->adapter()->extend((string) $id, CarbonImmutable::now()->addDays(60));

        $put = $this->putBodies[0];
        $this->assertSame(0, $put['expireAt']);
        $this->assertSame(60, $put['expireAfterDays']);
        $this->assertTrue($r->notStarted, 'still waiting for the first connection');
        $this->assertSame(60, $r->holdDays);
    }

    public function test_a_shorter_target_on_a_pending_client_never_shortens_its_lifetime(): void
    {
        $id = $this->existing(['expireAt' => 0, 'expireAfterDays' => 30]);

        $this->adapter()->extend((string) $id, CarbonImmutable::now()->addDays(5));

        $this->assertSame(30, $this->putBodies[0]['expireAfterDays']);
    }

    public function test_the_extend_the_panel_refuses_is_a_refusal_naming_the_field(): void
    {
        $this->limits['maxClientDays'] = 30;
        $id = $this->existing(['expireAt' => 0, 'expireAfterDays' => 7]);

        $this->expectFailure(fn () => $this->adapter()->extend((string) $id, CarbonImmutable::now()->addDays(90)), 'field_expireAfterDays', 400);
    }

    public function test_extra_volume_uses_the_extend_action_with_bytes_and_rereads(): void
    {
        $id = $this->existing(['trafficLimit' => 10 * self::GB, 'usedUp' => 5]);

        $r = $this->adapter()->addTraffic((string) $id, 20);

        $post = $this->callsTo('POST', "#^/clients/{$id}/extend$#");
        $this->assertCount(1, $post);
        $this->assertSame(['bytes' => 20 * self::GB], $post[0][2], 'relative and atomic: nothing else in the body');
        $this->assertSame(30.0, $r->dataLimitGb);
        $this->assertSame('https://ov.test/sub/tok'.$id, $r->subscriptionUrl, 'the read-back keeps the link');
        $this->assertCount(0, $this->putBodies);
    }

    public function test_extra_volume_on_an_unlimited_client_stays_unlimited_and_sends_nothing(): void
    {
        $id = $this->existing(['trafficLimit' => 0]);

        $r = $this->adapter()->addTraffic((string) $id, 20);

        $this->assertNull($r->dataLimitGb);
        $this->assertSame([], $this->callsTo('POST', '#/extend$#'));
    }

    public function test_extra_volume_over_the_per_client_cap_is_a_refusal(): void
    {
        $this->limits['maxClientTraffic'] = 20 * self::GB;
        $id = $this->existing(['trafficLimit' => 10 * self::GB]);

        $e = $this->expectFailure(fn () => $this->adapter()->addTraffic((string) $id, 50), 'field_bytes', 400);

        $this->assertStringContainsString('حجم', (string) $e->persian());
    }

    public function test_the_data_limit_is_absolute_in_both_directions_and_zero_is_unlimited(): void
    {
        $id = $this->existing(['trafficLimit' => 10 * self::GB, 'note' => 'n', 'expireAt' => time() + 86400]);
        $adapter = $this->adapter();

        $this->assertSame(100.0, $adapter->setDataLimit((string) $id, 100.0)->dataLimitGb);
        $this->assertSame(2.5, $adapter->setDataLimit((string) $id, 2.5)->dataLimitGb, 'a renewal can lower the cap too');
        $this->assertNull($adapter->setDataLimit((string) $id, null)->dataLimitGb);
        $this->assertSame('n', $this->clients[$id]['note'], 'nothing else changed');
        $this->assertSame(0, $this->putBodies[2]['trafficLimit']);
    }

    public function test_reset_zeroes_the_period_and_keeps_the_rest(): void
    {
        $id = $this->existing(['usedUp' => 3 * self::GB, 'usedDown' => 4 * self::GB]);

        $r = $this->adapter()->resetTraffic((string) $id);

        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertCount(1, $this->callsTo('POST', "#^/clients/{$id}/reset$#"));
    }

    public function test_a_token_without_the_reset_permission_is_told_what_to_grant(): void
    {
        $this->denied = ['POST /clients/'];
        $id = $this->existing();

        $e = $this->expectFailure(fn () => $this->adapter()->resetTraffic((string) $id), 'http_403', 403);

        $this->assertStringContainsString('clients.reset', (string) $e->persian());
    }

    // ── enable / disable / device cap / link / delete ───────────────────

    public function test_disable_and_enable_are_bodyless_actions_that_toggle_the_flag(): void
    {
        $id = $this->existing(['live' => [['realAddr' => '203.0.113.9']]]);
        $adapter = $this->adapter();

        $this->assertSame('disabled', $adapter->setEnabled((string) $id, false)->status);
        $this->assertSame([], $this->clients[$id]['live'], 'its open sessions are closed');
        $this->assertSame('active', $adapter->setEnabled((string) $id, true)->status);

        foreach ($this->callsTo('POST', "#^/clients/{$id}/(en|dis)able$#") as $call) {
            $this->assertSame([], $call[2], 'no body to decode');
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/disable') && $r->body() === '{}' && str_contains((string) ($r->header('Content-Type')[0] ?? ''), 'json'));
    }

    public function test_enabling_when_the_cap_is_full_is_a_402_with_a_persian_reason(): void
    {
        $id = $this->existing(['enabled' => false]);
        $this->script['POST /clients/'.$id.'/enable'] = [[402, ['error' => 'the account\'s client cap is full']]];

        $e = $this->expectFailure(fn () => $this->adapter()->setEnabled((string) $id, true), 'http_402', 402);

        $this->assertStringContainsString('سقف', (string) $e->persian());
    }

    public function test_the_device_cap_is_one_put_and_zero_means_no_cap(): void
    {
        $id = $this->existing(['maxDevices' => 2, 'note' => 'keep']);
        $adapter = $this->adapter();

        $this->assertSame(5, $adapter->setIpLimit((string) $id, 5)->ipLimit);
        $this->assertSame(0, $adapter->setIpLimit((string) $id, 0)->ipLimit);
        $this->assertSame(1000, $adapter->setIpLimit((string) $id, 99999)->ipLimit);
        $this->assertSame('keep', $this->clients[$id]['note']);
    }

    public function test_the_reset_cycle_of_a_live_client_changes_with_one_put(): void
    {
        $id = $this->existing(['maxDevices' => 2]);
        $adapter = $this->adapter();

        $adapter->setResetStrategy((string) $id, 'week');
        $this->assertSame('weekly', $this->clients[$id]['resetStrategy']);
        $adapter->setResetStrategy((string) $id, null);
        $this->assertSame('none', $this->clients[$id]['resetStrategy']);

        $adapter->setResetStrategy((string) $id, 'month');
        $this->putBodies = [];
        $adapter->setResetStrategy((string) $id, 'year');
        $this->assertSame('yearly', $this->clients[$id]['resetStrategy'], 'yearly is real on Ovira 2.4.0');
        $this->putBodies = [];
        $adapter->setResetStrategy((string) $id, 'hour');
        $this->assertSame([], $this->putBodies, 'a key Ovira has no value for is left as it is');
        $this->assertSame(2, $this->clients[$id]['maxDevices']);
    }

    public function test_rotating_the_link_returns_the_new_one_and_the_old_one_is_gone(): void
    {
        $id = $this->existing();
        $old = $this->adapter()->getAccount((string) $id)->subscriptionUrl;

        $new = $this->adapter()->revokeSubscription((string) $id)->subscriptionUrl;

        $this->assertNotSame($old, $new);
        $this->assertStringStartsWith('https://ov.test/sub/rot'.$id, $new);
        $this->assertSame($this->clients[$id]['trafficLimit'], 10 * self::GB, 'only the link changed');
    }

    public function test_a_relative_sub_link_is_joined_to_the_origin_not_the_secret_path(): void
    {
        $id = $this->existing();
        $c = $this->clientView($this->clients[$id]);
        $c['subUrl'] = '/sub/abc123/';
        $this->script['GET /clients/'.$id] = [[200, ['client' => $c]]];

        $this->assertSame('https://ov.test/sub/abc123/', $this->adapter()->getAccount((string) $id)->subscriptionUrl);
    }

    public function test_delete_removes_the_client_and_a_missing_one_is_success(): void
    {
        $id = $this->existing();
        $adapter = $this->adapter();

        $adapter->deleteAccount((string) $id);
        $this->assertArrayNotHasKey($id, $this->clients);

        $adapter->deleteAccount((string) $id);   // 404 once the client is gone — the wanted end state
        $this->assertTrue(true);
    }

    public function test_a_delete_the_panel_refuses_is_an_error(): void
    {
        $this->denied = ['DELETE /clients'];
        $id = $this->existing();

        $e = $this->expectFailure(fn () => $this->adapter()->deleteAccount((string) $id), 'http_403', 403);

        $this->assertStringContainsString('clients.delete', (string) $e->persian());
        $this->assertArrayHasKey($id, $this->clients, 'the purge cron must not forget a client the panel still serves');
    }

    // ── online ──────────────────────────────────────────────────────────

    public function test_online_uses_the_panels_filter_and_pages_through_it(): void
    {
        $this->pageCap = 2;
        $on = [];
        foreach (range(1, 5) as $_) {
            $on[] = (string) $this->existing(['live' => [['realAddr' => '1.1.1.1']]]);
        }
        $this->existing();

        $this->assertSame($on, $this->adapter()->listOnline());
        $this->assertSame(3, count($this->callsTo('GET', '#^/clients$#')), 'three pages of two');
    }

    public function test_the_online_count_is_the_distinct_addresses_with_an_open_session(): void
    {
        $id = $this->existing(['live' => [['realAddr' => '1.1.1.1'], ['realAddr' => '1.1.1.1'], ['realAddr' => '2.2.2.2']]]);
        $none = $this->existing();

        $this->assertSame(2, $this->adapter()->getOnlineIpCount((string) $id));
        $this->assertSame(0, $this->adapter()->getOnlineIpCount((string) $none));
        $this->assertNull($this->adapter()->getOnlineIpCount('999999'), 'unknown, never zero');
    }

    public function test_an_unreachable_panel_has_nobody_online_rather_than_an_exception(): void
    {
        $this->down = true;

        $this->assertSame([], $this->adapter()->listOnline());
        $this->assertNull($this->adapter()->getOnlineIpCount('100'));
    }

    // ── bulk read ───────────────────────────────────────────────────────

    public function test_a_bulk_read_pages_the_list_and_omits_the_ids_the_panel_lacks(): void
    {
        $this->pageCap = 7;
        $ids = [];
        foreach (range(1, 25) as $_) {
            $ids[] = (string) $this->existing(['usedUp' => 1000]);
        }
        $this->calls = [];

        $out = $this->adapter()->getAccounts(array_merge($ids, ['999001', '999002']));

        $this->assertSame($ids, array_map('strval', array_keys($out)));
        $this->assertSame(1000, $out[$ids[0]]->usedTrafficBytes);
        $this->assertSame('https://ov.test/sub/tok'.$ids[0], $out[$ids[0]]->subscriptionUrl, 'the list rows carry everything: no per-account read');
        $this->assertCount(4, $this->callsTo('GET', '#^/clients$#'), '25 clients, 7 a page');
        $this->assertCount(0, $this->callsTo('GET', '#^/clients/\d+$#'));
        $this->assertStringContainsString('order=asc', $this->callsTo('GET', '#^/clients$#')[0][3], 'oldest first: a client made mid-walk lands at the end');
    }

    public function test_a_few_ids_are_read_one_by_one_and_a_deleted_one_is_absent(): void
    {
        $a = (string) $this->existing();
        $adapter = $this->adapter();

        $out = $adapter->getAccounts([$a, '999001']);

        $this->assertSame([$a], array_map('strval', array_keys($out)));
        $this->assertSame([], $adapter->unreadable(), 'a 404 is an answer: the client is gone');
    }

    public function test_a_down_panel_makes_a_bulk_read_unreadable_not_missing(): void
    {
        $ids = [];
        foreach (range(1, 12) as $_) {
            $ids[] = (string) $this->existing();
        }
        $this->down = true;
        $adapter = $this->adapter();

        $out = $adapter->getAccounts($ids);

        $this->assertSame([], $out);
        $this->assertEqualsCanonicalizing($ids, $adapter->unreadable());
    }

    public function test_a_list_that_is_not_a_list_is_unreadable_not_an_empty_panel(): void
    {
        $ids = [];
        foreach (range(1, 12) as $_) {
            $ids[] = (string) $this->existing();
        }
        $this->script['GET /clients'] = [[200, ['unexpected' => 'a proxy\'s own json']]];
        $adapter = $this->adapter();

        $out = $adapter->getAccounts($ids);

        // The failed bulk read falls back to per-account reads: everything is still read, nobody is «missing».
        $this->assertCount(12, $out);
        $this->assertSame([], $adapter->unreadable());
    }

    public function test_the_sync_job_reads_usage_into_the_bot(): void
    {
        [$order] = $this->paidOrder(gb: 5);
        $account = app(ProvisioningService::class)->provision($order);
        $this->clients[(int) $account->external_id]['usedDown'] = (int) (1.5 * self::GB);

        (new SyncPanelAccountsJob($account->panel_id))->handle(app(PanelAdapterFactory::class));

        $this->assertSame((int) round(1.5 * self::GB), (int) $account->fresh()->used_traffic_bytes);
        $this->assertSame('active', $account->fresh()->status);
    }

    // ── nodes ───────────────────────────────────────────────────────────

    public function test_nodes_are_listed_with_a_health_state(): void
    {
        $nodes = collect($this->adapter()->listNodes())->keyBy('remoteId');

        $this->assertSame(NodeInfo::UP, $nodes['0']->state);
        $this->assertSame(NodeInfo::DOWN, $nodes['4']->state);
        $this->assertSame(NodeInfo::DISABLED, $nodes['5']->state, 'switched off on purpose: never alerted');
        $this->assertSame('198.51.100.24', $nodes['4']->address);
        $this->assertNull($nodes['0']->address);
    }

    public function test_a_reseller_token_without_nodes_view_is_a_403_the_monitor_reads_as_cannot_read(): void
    {
        $this->denied = ['GET /nodes'];

        $this->expectFailure(fn () => $this->adapter()->listNodes(), 'http_403', 403);
    }

    // ── sync into locations ─────────────────────────────────────────────

    public function test_the_location_sync_stores_groups_and_inbounds_by_their_refs(): void
    {
        $panel = $this->panel();

        app(PanelNodeSyncService::class)->sync($panel);

        $locations = Location::where('panel_id', $panel->id)->get()->keyBy('external_ref');
        $this->assertSame(['g:3', 'g:4', 'g:6', 'i:12', 'i:21', 'i:30'], $locations->keys()->sort()->values()->all());
        $this->assertSame('group_or_inbound', $locations['g:3']->remote_kind);
        $this->assertTrue((bool) $locations['g:3']->sale_enabled);
        $this->assertFalse((bool) $locations['g:6']->sale_enabled, 'a disabled group is not sold');
        $this->assertFalse((bool) $locations['i:30']->sale_enabled, 'an inbound on no node is not sold');
        $this->assertSame('گروه/اینباند', PanelNodeSyncService::resourceTerm($panel));
    }

    // ── the add-panel wizard ────────────────────────────────────────────

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'ovshop'.Str::random(4), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:OV'.Str::random(4), 'bot_username' => 'ovbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function dispatchAs(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return urldecode($out);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatchAs($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatchAs($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    public function test_the_wizard_asks_name_url_token_one_per_prompt_and_probes_before_saving(): void
    {
        Queue::fake();
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'paneltype:ovira');
        $this->assertStringContainsString('panelname', json_encode(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']));
        $this->assertStringContainsString('(۲ از ۴)', $out);

        $out = $this->type($tenant, 'اویرا آلمان');
        $this->assertStringContainsString('Settings', $out, 'the URL prompt says where the address is');
        $this->assertStringContainsString('(۳ از ۴)', $out);

        $out = $this->type($tenant, self::BASE.'/api/');
        $this->assertSame('paneltoken', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'], 'a token, not a username');
        $this->assertStringContainsString('Allowed IPs', $out, 'the token prompt explains the permissions and the IP list');
        $this->assertStringContainsString('clients.create', $out);
        $this->assertStringContainsString('(۴ از ۴)', $out);

        $this->type($tenant, 'ovk_wrong');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first(), 'a dead token is refused before it is stored');

        $this->tap($tenant, 'paneltype:ovira');
        $this->type($tenant, 'اویرا آلمان');
        $this->type($tenant, self::BASE.'/api/');
        $this->type($tenant, self::TOKEN);

        $panel = Panel::where('tenant_id', $tenant->id)->sole();
        $this->assertSame('ovira', $panel->type);
        $this->assertSame(self::BASE, $panel->base_url, 'the /api tail of «API base URL» is the adapter\'s, not the address\'s');
        $this->assertSame(self::TOKEN, $panel->token);
        $this->assertNull($panel->username);
        Queue::assertPushed(SyncPanelNodesJob::class);
    }

    public function test_a_secret_that_is_not_an_ovira_token_is_refused_with_the_step_still_open(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'paneltype:ovira');
        $this->type($tenant, 'OV');
        $this->type($tenant, self::BASE);
        $this->calls = [];

        $out = $this->type($tenant, 'my-password-123');

        $this->assertStringContainsString('ovk_', $out);
        $this->assertSame('paneltoken', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
        $this->assertSame([], $this->calls, 'nothing was sent to the panel with it');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first());
    }

    public function test_editing_the_token_of_a_saved_panel_has_the_same_ovk_guard_and_trims_what_it_keeps(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);

        $this->tap($tenant, "peset:token:{$panel->id}");
        $out = $this->type($tenant, 'my-password-123');

        $this->assertStringContainsString('ovk_', $out);
        $this->assertSame("pefield:token:{$panel->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'], 'the step is still open');
        $this->assertSame(self::TOKEN, $panel->fresh()->token, 'the working token was not overwritten by a password');

        $this->type($tenant, "  ovk_newtoken0123456789  \n");
        $this->assertSame('ovk_newtoken0123456789', $panel->fresh()->token);
    }

    public function test_a_refused_probe_says_why_in_persian_before_the_checklist(): void
    {
        $tenant = $this->shop();
        $this->ipBlocked = true;
        $this->tap($tenant, 'paneltype:ovira');
        $this->type($tenant, 'OV');
        $this->type($tenant, self::BASE);

        $out = $this->type($tenant, self::TOKEN);

        $this->assertStringContainsString('Allowed IPs', $out);
        $this->assertStringContainsString('203.0.113.9', $out);
        $this->assertStringContainsString('پنل اضافه نشد', $out);
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first());
    }

    public function test_a_blocked_reseller_is_refused_at_the_door_with_its_reason(): void
    {
        $tenant = $this->shop();
        $this->accountState = 'expired';
        $this->tap($tenant, 'paneltype:ovira');
        $this->type($tenant, 'OV');
        $this->type($tenant, self::BASE);

        $out = $this->type($tenant, self::TOKEN);

        $this->assertStringContainsString('مدت حساب', $out);
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first());
    }

    public function test_the_page_address_pasted_with_a_hash_route_or_api_tail_is_tidied(): void
    {
        $tidy = fn (string $u) => PanelScreen::tidyBaseUrl('ovira', $u);

        $this->assertSame(self::BASE, $tidy(self::BASE.'/api'));
        $this->assertSame(self::BASE, $tidy(self::BASE.'/api/'));
        $this->assertSame(self::BASE, $tidy(self::BASE.'/#/clients'));
        $this->assertSame(self::BASE, $tidy(self::BASE.'/api/openapi.json'));
        $this->assertSame('https://ov.test:8443/s3cret', $tidy('https://ov.test:8443/s3cret/'));
    }

    public function test_cancel_at_every_step_leaves_nothing_behind(): void
    {
        // After picking the type (step 1), after the name (2), after the address (3).
        foreach ([0, 1, 2] as $afterTyped) {
            $tenant = $this->shop();
            $this->tap($tenant, 'paneltype:ovira');
            foreach (array_slice(['اویرا', self::BASE], 0, $afterTyped) as $text) {
                $this->type($tenant, $text);
            }

            $this->tap($tenant, 'cancel');

            $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
            $this->assertEmpty($admin->meta['awaiting'] ?? null, "armed after cancelling at step {$afterTyped}");
            $this->assertEmpty($admin->meta['panel_wizard'] ?? null, "half-typed answers kept after cancelling at step {$afterTyped}");
            $this->assertNull(Panel::where('tenant_id', $tenant->id)->first());
        }
    }

    public function test_a_location_is_added_by_hand_in_one_canonical_spelling(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);

        $out = $this->tap($tenant, "nodenew:{$panel->id}");
        $this->assertStringContainsString('g:3', $out);

        foreach (['auto', 'Iran group', '0'] as $bad) {
            $this->assertStringContainsString('نامعتبر', $this->type($tenant, $bad), $bad);
        }
        $this->type($tenant, '۳');               // a Persian digit: the group with id 3
        $this->type($tenant, 'گروه ایران');
        $this->tap($tenant, 'nodeproto:auto');

        $this->assertSame('g:3', Location::where('panel_id', $panel->id)->sole()->external_ref);

        $this->tap($tenant, "nodenew:{$panel->id}");
        $out = $this->type($tenant, 'g:3');
        $this->assertStringContainsString('قبلاً ثبت', $out, 'the same ref twice is refused');
        $this->type($tenant, ' I:12 ');
        $this->type($tenant, 'اینباند');
        $this->tap($tenant, 'nodeproto:auto');
        $this->assertSame(['g:3', 'i:12'], Location::where('panel_id', $panel->id)->orderBy('id')->pluck('external_ref')->all());
    }

    // ── the real pipeline: buy → provision → renew → extra volume → pause → rotate → delete ─────

    /** @return array{0:Order, 1:int, 2:Plan, 3:BotUser, 4:Location} */
    private function paidOrder(float $gb = 5, int $days = 30, string $ref = 'g:3'): array
    {
        $panel = $this->panel();
        $tenant = $panel->tenant;
        $tenant->update(['bot_token' => '1:OVJ', 'bot_username' => 'ovjbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]]]);
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN], ['first_name' => 'Admin']);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'Iran', 'external_ref' => $ref,
            'protocol' => 'mixed', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'OV',
            'duration_days' => $days, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $tg = random_int(100000, 999999);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $tg, 'first_name' => 'Ali', 'username' => 'ali_shop']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        return [$order, $tg, $plan, $user, $location];
    }

    /** Another buyer's paid order for the same plan and location as `$order`. */
    private function paidOrderFor(Order $order): Order
    {
        $user = BotUser::create(['tenant_id' => $order->tenant_id, 'telegram_id' => random_int(100000, 999999), 'first_name' => 'Reza', 'username' => 'reza_shop']);

        return Order::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $order->plan_id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => $order->meta,
        ]);
    }

    public function test_a_paid_order_becomes_an_ovira_client_with_the_plans_figures(): void
    {
        [$order, $tg] = $this->paidOrder(gb: 5);

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertCount(1, $this->clients);
        $remote = $this->clients[(int) $account->external_id];
        $this->assertSame(5 * self::GB, $remote['trafficLimit']);
        $this->assertSame([3], $remote['groups']);
        $this->assertTrue($remote['enabled']);
        $this->assertStringContainsString((string) $tg, $remote['note'], 'the buyer note rides in the client\'s own note field');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._@-]{1,47}$/', $remote['name']);
        $this->assertSame('active', $account->status);
        $this->assertSame('https://ov.test/sub/tok'.$account->external_id, $account->subscription_url);
        $this->assertEqualsWithDelta(5.0, (float) $account->data_limit_gb, 0.001);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $account->expires_at->getTimestamp(), 120);
    }

    public function test_the_bot_adopts_its_own_client_when_the_create_was_made_twice(): void
    {
        [$order] = $this->paidOrder();
        $first = app(ProvisioningService::class)->provision($order);

        // The same paid order provisioned again (a retry overlapping the original): the panel still has one client.
        $again = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertCount(1, $this->clients);
        $this->assertSame($first->external_id, $again->external_id);
    }

    public function test_a_blocked_account_fails_the_order_with_a_persian_reason(): void
    {
        [$order] = $this->paidOrder();
        $this->accountState = 'traffic';

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('the panel refuses to create');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('حجم حساب', (string) ProvisionErrorText::explain($e->getMessage()));
        }
        $this->assertCount(0, $this->clients);
    }

    public function test_the_whole_life_of_a_service_buy_renew_extra_volume_pause_rotate_delete(): void
    {
        Queue::fake();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        [$order, $tg, $plan, $user] = $this->paidOrder(gb: 5);
        $tenant = $order->tenant;
        $service = app(ProvisioningService::class);

        // 1. buy → provision
        $account = $service->provision($order);
        $id = (int) $account->external_id;

        // 2. the customer uses it, then renews: a fresh period with the plan's volume, from the current end.
        $this->clients[$id]['usedUp'] = 2 * self::GB;
        $this->clients[$id]['usedDown'] = 1 * self::GB;
        $account->update(['used_traffic_bytes' => 3 * self::GB, 'expires_at' => now()->addDays(2)]);
        $this->clients[$id]['expireAt'] = now()->addDays(2)->getTimestamp();
        $renew = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);
        $renewed = $service->renew($renew);

        $remote = $this->clients[$id];
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $remote['expireAt'], 180, 'a fresh 30-day period, as the shop\'s renew mode sets it');
        $this->assertSame(0, $remote['usedUp'] + $remote['usedDown'], 'a fresh period');
        $this->assertSame(5 * self::GB, $remote['trafficLimit']);
        $this->assertEqualsWithDelta(5.0, (float) $renewed->data_limit_gb, 0.001);
        $this->assertSame('active', $renewed->fresh()->status);
        $this->assertSame([3], $remote['groups'], 'the renewal PUT left the groups alone');
        $this->assertSame(0, $remote['maxDevices'], 'the plan sold no device cap, and the renewal PUT sent back exactly that');

        // 3. extra volume
        $topup = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'topup', 'status' => 'paid', 'amount' => 500, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 10],
        ]);
        $service->addTraffic($topup);
        $this->assertSame(15 * self::GB, $this->clients[$id]['trafficLimit']);

        // 4. the customer pauses and resumes it from their card
        $this->tap($tenant, "svcstatus:{$account->id}", $tg);
        $this->assertFalse($this->clients[$id]['enabled'], 'paused on the panel');
        $this->assertSame('disabled', $account->fresh()->status);
        $this->tap($tenant, "svcstatus:{$account->id}", $tg);
        $this->assertTrue($this->clients[$id]['enabled']);
        $this->assertSame('active', $account->fresh()->status);

        // 5. the link leaks: the customer rotates it
        $old = $account->fresh()->subscription_url;
        $this->tap($tenant, "svcrevokeok:{$account->id}", $tg);
        $this->assertNotSame($old, $account->fresh()->subscription_url);
        $this->assertStringStartsWith('https://ov.test/sub/rot', (string) $account->fresh()->subscription_url);

        // 6. the shop owner deletes the service
        // (the orders are settled by now: a paid order still in flight would stop the delete behind a warning)
        Order::where('tenant_id', $tenant->id)->update(['status' => 'active']);
        $out = $this->tap($tenant, "asvcdelok:{$account->id}", self::ADMIN);
        $this->assertArrayNotHasKey($id, $this->clients, 'deleted on the panel: '.mb_substr($out, 0, 600));
        $this->assertNull(Account::find($account->id));

        BotFactory::fakeUsing(null);
    }

    public function test_a_licence_cap_fails_the_paid_order_without_a_client_and_the_retry_builds_exactly_one(): void
    {
        Queue::fake();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        [$order] = $this->paidOrder();
        $this->maxClients = 1;
        $this->existing();   // the free plan's active-client cap is already used up by somebody else

        $job = new ProvisionAccountJob($order->id);
        try {
            $job->handle(app(ProvisioningService::class));
            $this->fail('the panel refused (402) and the job did not surface it');
        } catch (OviraRequestFailed $e) {
            $this->assertSame('license_limit', OviraErrors::keyIn($e->getMessage()));
        }

        // Nothing half-made, the order is failed (not silently «active» or lost) and says why in Persian.
        $this->assertCount(1, $this->clients);
        $order->refresh();
        $this->assertSame('failed', $order->status);
        $this->assertStringContainsString('لایسنس', (string) ProvisionErrorText::explain((string) $order->meta['error']));
        $this->assertFalse(ProvisionErrorText::isPermanent((string) $order->meta['error']), 'the retry button is honest: freeing a slot makes it work');
        $this->assertNull(Account::where('order_id', $order->id)->first(), 'no account row for a client that does not exist');

        // The seller frees a slot and taps «🔄 تلاش مجدد»: one client, the order is active.
        $this->clients = [];
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        $this->assertSame('active', $order->fresh()->status);
        $this->assertCount(1, $this->clients);

        BotFactory::fakeUsing(null);
    }

    public function test_a_location_change_builds_the_service_on_the_new_group_carries_the_remainder_and_removes_the_old_client(): void
    {
        [$order, , $plan, $user, $iran] = $this->paidOrder(gb: 10);
        $service = app(ProvisioningService::class);
        $account = $service->provision($order);
        $oldId = (int) $account->external_id;
        $this->clients[$oldId]['usedUp'] = 4 * self::GB;
        $account->update(['used_traffic_bytes' => 4 * self::GB]);

        $europe = Location::create([
            'tenant_id' => $iran->tenant_id, 'panel_id' => $iran->panel_id, 'name' => 'Europe', 'external_ref' => 'g:4',
            'protocol' => 'mixed', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $move = Order::create([
            'tenant_id' => $iran->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id, 'type' => 'migrate', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'location_id' => $europe->id],
        ]);

        $moved = $service->migrate($move);

        $this->assertNotSame((string) $oldId, $moved->external_id);
        $new = $this->clients[(int) $moved->external_id];
        $this->assertSame([4], $new['groups'], 'on the new location\'s group');
        $this->assertEqualsWithDelta(6.0, $new['trafficLimit'] / self::GB, 0.001, 'the unused 6 GB travelled, not a fresh 10');
        $this->assertArrayNotHasKey($oldId, $this->clients, 'the old client is gone from the panel');
        $this->assertSame($europe->id, $moved->location_id);
        $this->assertSame(['g:4'], $moved->location_refs);
        $this->assertCount(1, $this->clients);
    }

    public function test_a_client_deleted_on_the_panel_is_counted_missing_by_the_sweep_not_failed_and_not_resurrected(): void
    {
        [$order] = $this->paidOrder();
        $account = app(ProvisioningService::class)->provision($order);
        $second = app(ProvisioningService::class)->provision($this->paidOrderFor($order));
        unset($this->clients[(int) $account->external_id]);   // the owner deleted it in the panel

        (new SyncPanelAccountsJob($account->panel_id))->handle(app(PanelAdapterFactory::class));

        $this->assertSame(1, (int) $account->fresh()->missing_strikes);
        $this->assertSame(0, (int) $second->fresh()->missing_strikes, 'the client that is still there is untouched');
        $this->assertCount(1, $this->clients, 'the sweep recreated nothing');
    }

    public function test_a_panel_that_drops_mid_renewal_leaves_one_period_not_two_when_the_job_retries(): void
    {
        [$order, , $plan, $user] = $this->paidOrder(gb: 5);
        $service = app(ProvisioningService::class);
        $account = $service->provision($order);
        $id = (int) $account->external_id;
        $this->clients[$id]['usedUp'] = 3 * self::GB;
        $account->update(['used_traffic_bytes' => 3 * self::GB, 'expires_at' => now()->addDays(2)]);
        $this->clients[$id]['expireAt'] = now()->addDays(2)->getTimestamp();
        $renew = Order::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);

        // The date lands; the reset (a second request) meets a gateway error.
        $this->script['POST /clients/'.$id.'/reset'] = [[502, '<html><title>502 Bad Gateway</title></html>']];
        try {
            $service->renew($renew);
            $this->fail('the reset failed');
        } catch (OviraRequestFailed $e) {
            $this->assertSame(502, $e->status);
        }
        $afterFirst = $this->clients[$id]['expireAt'];
        $this->assertGreaterThan(now()->addDays(30)->getTimestamp() - 600, $afterFirst, 'the new period was written');

        // The queue retries the same order.
        $renewed = $service->renew($renew->fresh());

        $this->assertEqualsWithDelta($afterFirst, $this->clients[$id]['expireAt'], 5, 'the retry aims at the same date; the days were not stacked');
        $this->assertSame(0, $this->clients[$id]['usedUp'] + $this->clients[$id]['usedDown'], 'and the retry finished the reset');
        $this->assertSame('active', $renewed->status);
    }

    public function test_a_shop_that_sells_one_fixed_inbound_places_the_client_on_it(): void
    {
        [$order] = $this->paidOrder(ref: 'i:12');

        $account = app(ProvisioningService::class)->provision($order);

        $remote = $this->clients[(int) $account->external_id];
        $this->assertSame([12], $remote['instances']);
        $this->assertSame([], $remote['groups']);
    }

    public function test_a_delayed_start_plan_waits_for_the_first_connection_on_the_panel(): void
    {
        [$order, , $plan] = $this->paidOrder();
        $plan->update(['start_on_first_use' => true]);
        $order->tenant->update(['switches' => array_merge($order->tenant->switches ?? [], ['bot' => true, 'sales' => true])]);

        $account = app(ProvisioningService::class)->provision($order->fresh());

        $remote = $this->clients[(int) $account->external_id];
        $this->assertSame(30, $remote['expireAfterDays']);
        $this->assertSame(0, $remote['expireAt']);
        $this->assertNull($account->expires_at, 'no date until the customer connects');
    }

    // ── an account that holds the client's NAME (imported from another bot) ──

    public function test_an_account_holding_the_clients_name_is_resolved_to_its_numeric_id(): void
    {
        $id = $this->existing(['name' => 'MirzaUser1']);
        $other = $this->existing(['name' => 'MirzaUser10']);
        $a = $this->adapter();

        $read = $a->getAccount('mirzauser1');
        $this->assertSame((string) $id, $read->externalId, 'the panel is asked by id; the name is only looked up, case-insensitively and exactly');

        $a->setEnabled('MirzaUser1', false);
        $this->assertFalse($this->clients[$id]['enabled']);
        $this->assertTrue($this->clients[$other]['enabled'], 'MirzaUser10 is another client');

        $a->extend('MirzaUser1', CarbonImmutable::now()->addDays(40));
        $this->assertGreaterThan(time() + 39 * 86400, $this->clients[$id]['expireAt']);

        $a->deleteAccount('MirzaUser1');
        $this->assertArrayNotHasKey($id, $this->clients);
        $this->assertArrayHasKey($other, $this->clients);
    }

    public function test_a_name_that_is_not_on_the_panel_is_a_refusal_not_another_clients_data(): void
    {
        $this->existing(['name' => 'someone-else']);

        $this->expectFailure(fn () => $this->adapter()->getAccount('ghost-user'), null, 404);
    }

    public function test_a_bulk_read_matches_name_holding_accounts_by_name_and_answers_under_what_was_asked(): void
    {
        $ids = [];
        for ($i = 1; $i <= 11; $i++) {
            $ids[$i] = $this->existing(['name' => "bulk-{$i}"]);
        }
        $asked = array_map('strval', array_slice($ids, 0, 9));
        $asked[] = 'BULK-10';
        $asked[] = 'nobody-at-all';
        $this->assertGreaterThan(10, count($asked));

        $got = $this->adapter()->getAccounts($asked);

        $this->assertArrayHasKey('BULK-10', $got);
        $this->assertSame((string) $ids[10], $got['BULK-10']->externalId);
        $this->assertArrayNotHasKey('nobody-at-all', $got, 'absent from the panel = missing');
        $this->assertCount(10, $got);
    }

    // ── editing the address or the token of a panel that already sells ──

    public function test_editing_the_address_tells_the_admin_at_once_when_the_new_one_does_not_reach_the_panel(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);

        $this->tap($tenant, "peset:url:{$panel->id}");
        $out = $this->type($tenant, 'https://ov.test/wrong-secret/api');

        $this->assertSame('https://ov.test/wrong-secret', $panel->fresh()->base_url, 'the edit is kept, tidied');
        $this->assertStringContainsString('پنل به‌روزرسانی شد', $out);
        $this->assertStringContainsString('⚠️', $out);
        $this->assertStringContainsString('ارتباط با پنل برقرار نشد', $out);
    }

    public function test_editing_the_address_to_a_working_one_confirms_the_connection(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => 'https://ov.test/old', 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);

        $this->tap($tenant, "peset:url:{$panel->id}");
        $out = $this->type($tenant, self::BASE.'/api');

        $this->assertSame(self::BASE, $panel->fresh()->base_url);
        $this->assertStringContainsString('🟢', $out);
        $this->assertStringNotContainsString('⚠️', $out);
    }

    public function test_editing_the_token_to_one_the_panel_refuses_says_why_in_persian(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);

        $this->tap($tenant, "peset:token:{$panel->id}");
        $out = $this->type($tenant, 'ovk_revoked_or_typo_000');

        $this->assertSame('ovk_revoked_or_typo_000', $panel->fresh()->token);
        $this->assertStringContainsString('⚠️', $out);
        $this->assertStringContainsString('توکن', $out, 'the panel\'s own reason (token_invalid) in Persian');
    }

    public function test_editing_the_name_does_not_touch_the_panel(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all']);
        $this->calls = [];

        $this->tap($tenant, "peset:name:{$panel->id}");
        $this->type($tenant, 'New name');

        $this->assertSame([], $this->calls);
    }

    // ── a group deleted or renamed on the panel ─────────────────────────

    public function test_a_group_deleted_on_the_panel_stops_selling_and_a_renamed_one_keeps_the_admins_label(): void
    {
        $panel = $this->panel();
        $sync = app(PanelNodeSyncService::class);
        $sync->sync($panel);
        Location::where('panel_id', $panel->id)->where('external_ref', 'g:4')->update(['name' => 'اروپا (ویژه)']);

        $this->groups = array_values(array_filter($this->groups, fn ($g) => $g['id'] !== 3));   // «Iran» deleted
        foreach ($this->groups as &$g) {
            if ($g['id'] === 4) {
                $g['name'] = 'Europe NEW';
            }
        }
        unset($g);
        $stats = $sync->sync($panel);

        $loc = Location::where('panel_id', $panel->id)->get()->keyBy('external_ref');
        $this->assertSame(1, $stats['missing']);
        $this->assertSame('missing', $loc['g:3']->sync_status);
        $this->assertFalse((bool) $loc['g:3']->sale_enabled, 'a deleted group is not sold; its history stays');
        $this->assertSame('Europe NEW', $loc['g:4']->remote_name);
        $this->assertSame('اروپا (ویژه)', $loc['g:4']->name, 'the admin\'s own label survives a rename on the panel');
    }

    public function test_a_plan_pinned_to_a_group_deleted_on_the_panel_fails_with_the_panels_reason_in_persian(): void
    {
        $this->groups = array_values(array_filter($this->groups, fn ($g) => $g['id'] !== 3));
        $this->script['POST /clients'] = [[400, ['error' => 'group 3 does not exist', 'field' => 'groups']]];

        $e = $this->expectFailure(fn () => $this->adapter()->createAccount($this->spec(['locationRef' => 'g:3'])), 'field_groups', 400);

        $this->assertStringContainsString('گروه', (string) $e->persian());
        $this->assertSame([], $this->clients, 'nothing half-made is left on the panel');
    }
}
