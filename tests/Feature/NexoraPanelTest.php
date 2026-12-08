<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Nexora\NexoraAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * Nexora («NX Panel») — a small simulator of the panel's documented /api/v1, built from its OpenAPI
 * document (https://docs.nx-panel.org/openapi.yaml, panel v0.1.1): list envelope `{items,total,limit,
 * offset}`, bearer token, users by numeric id, `PATCH` as a true patch, `POST /users/renew/{id}`,
 * templates as the sellable unit, no status field (derived from enable/expiry/volume/duration).
 *
 * The fixtures are shaped from the schemas, not recorded from a live panel — a live run is still owed.
 */
class NexoraPanelTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'nx-token';

    private const BASE = 'http://nx.test:28431/secret';

    private const GB = 1073741824;

    /** @var array<int, array<string,mixed>> */
    private array $users = [];

    private int $nextId = 1;

    /** @var list<array<string,mixed>> */
    private array $templates = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->templates = [
            ['id' => 3, 'name' => 'Germany', 'inbounds' => [['id' => 1, 'tag' => 'vless-de']], 'endpoints' => []],
            ['id' => 5, 'name' => 'Empty', 'inbounds' => [], 'endpoints' => []],
            ['id' => 9, 'name' => 'France', 'inbounds' => [['id' => 2, 'tag' => 'hy2-fr']], 'endpoints' => []],
        ];

        Http::fake(fn (Request $r) => $this->panelAnswers($r));
    }

    private function panelAnswers(Request $r)
    {
        if ($this->down) {
            return Http::response('bad gateway', 502);
        }
        if (($r->header('Authorization')[0] ?? '') !== 'Bearer '.self::TOKEN) {
            return Http::response(['error' => 'unauthorized'], 401);
        }

        $path = parse_url($r->url(), PHP_URL_PATH);
        $this->assertStringStartsWith('/secret/api/v1/', $path, 'every route lives under the base path and /api/v1');
        $path = substr($path, strlen('/secret/api/v1'));
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $method = $r->method();
        $body = $r->data();

        if ($path === '/panel/info') {
            return Http::response(['version' => 'v0.1.1', 'uptime' => 100]);
        }
        if ($path === '/templates') {
            return Http::response(['items' => $this->templates, 'total' => count($this->templates), 'limit' => 1000, 'offset' => 0]);
        }
        if ($path === '/users' && $method === 'GET') {
            $rows = array_values($this->users);
            if (isset($q['q'])) {
                $rows = array_values(array_filter($rows, fn ($u) => str_contains(strtolower($u['name']), strtolower($q['q']))));
            }
            if (($q['online'] ?? null) === 'true') {
                $rows = array_values(array_filter($rows, fn ($u) => $u['onlineAt'] > time() - 90));
            }
            $limit = (int) ($q['limit'] ?? 100);
            $offset = (int) ($q['offset'] ?? 0);

            return Http::response(['items' => array_slice($rows, $offset, $limit), 'total' => count($rows), 'limit' => $limit, 'offset' => $offset]);
        }
        if ($path === '/users' && $method === 'POST') {
            foreach ($this->users as $u) {
                if ($u['name'] === $body['name']) {
                    return Http::response(['error' => 'name already exists'], 409);
                }
            }
            $id = $this->nextId++;
            $this->users[$id] = array_merge([
                'id' => $id, 'enable' => true, 'config' => ['uuid' => 'u-'.$id, 'password' => 'p-'.$id, 'ss16' => 'k16', 'ss32' => 'k32'],
                'volume' => 0, 'expiry' => 0, 'duration' => 0, 'activatedAt' => 0, 'up' => 0, 'down' => 0, 'onlineAt' => 0,
                'ipLimit' => 0, 'deviceLimit' => 0, 'allTemplates' => false, 'templateIds' => [], 'disabledReason' => '',
                'subId' => 'sub'.$id, 'updatedAt' => 1000,
            ], $body);
            $this->users[$id]['subUrl'] = 'https://sub.nx.test/sub/sub'.$id;

            return Http::response($this->users[$id]);
        }
        if (preg_match('#^/users/renew/(\d+)$#', $path, $m)) {
            if (! isset($this->users[(int) $m[1]])) {
                return Http::response(['error' => 'not found'], 404);
            }
            $u = &$this->users[(int) $m[1]];
            if (isset($body['traffic'])) {
                if ($u['volume'] === 0) {
                    return Http::response(['error' => 'unlimited'], 409);
                }
                $u['volume'] += $body['traffic'];
            }
            if (! empty($body['resetUsage'])) {
                $u['up'] = $u['down'] = 0;
            }
            if ($u['enable'] === false && in_array($u['disabledReason'], ['volume', 'expiry'], true)
                && ($u['volume'] === 0 || $u['volume'] > $u['up'] + $u['down'])) {
                $u['enable'] = true;
                $u['disabledReason'] = '';
            }

            return Http::response($u);
        }
        if (preg_match('#^/users/(\w+)(/links|/addresses|/app-configs)?$#', $path, $m)) {
            $id = (int) $m[1];
            if (! isset($this->users[$id])) {
                return Http::response(['error' => 'user not found'], 404);
            }
            $u = &$this->users[$id];
            $sub = $m[2] ?? '';
            if ($sub === '/links') {
                return Http::response(['links' => ['vless://'.$u['config']['uuid'].'@de.test:443#de', 'hysteria2://x@fr.test:443#fr']]);
            }
            if ($sub === '/addresses') {
                return Http::response(['limit' => $u['ipLimit'], 'addresses' => [['address' => '1.2.3.4/32', 'seenAt' => time()], ['address' => '5.6.7.8/32', 'seenAt' => time()]]]);
            }
            if ($sub === '/app-configs') {
                return Http::response(['configs' => [
                    ['name' => 'WG Germany', 'type' => 'wireguard', 'fileName' => 'wg-de.conf', 'content' => "[Interface]\nPrivateKey = x\n"],
                    ['name' => 'OVPN', 'type' => 'openvpn', 'fileName' => 'de.ovpn', 'content' => 'client'],
                ]]);
            }
            if ($method === 'GET') {
                return Http::response($u);
            }
            if ($method === 'DELETE') {
                unset($this->users[$id]);

                return Http::response(['ok' => true]);
            }
            if ($method === 'PATCH') {
                foreach ($body as $k => $v) {
                    if (in_array($k, ['up', 'down', 'id', 'subToken'], true)) {
                        return Http::response(['error' => "field $k cannot be changed"], 400);
                    }
                    $u[$k] = $v;
                    if ($k === 'enable' && $v === false) {
                        $u['disabledReason'] = 'manual';
                    }
                    if ($k === 'enable' && $v === true) {
                        $u['disabledReason'] = '';
                    }
                }
                $u['updatedAt']++;

                return Http::response($u);
            }
        }

        return Http::response(['error' => 'no such route '.$method.' '.$path], 404);
    }

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'n'.Str::random(6), 'name' => 'N', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'nexora', 'name' => 'NX',
            'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(array $attrs = []): NexoraAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel($attrs));
        $this->assertInstanceOf(NexoraAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => ['vless'], 'dataLimitGb' => 50.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => '3', 'ipLimit' => 2,
            'note' => 'خرید از ربات',
        ], $o));
    }

    // ── health & locations ──────────────────────────────────────────────

    public function test_health_reports_the_version_and_a_bad_token_as_unreachable(): void
    {
        $health = $this->adapter()->health();
        $this->assertTrue($health->reachable);
        $this->assertSame('v0.1.1', $health->version);

        $this->assertFalse($this->adapter(['token' => 'wrong'])->health()->reachable);

        $this->down = true;
        $down = $this->adapter()->health();
        $this->assertFalse($down->reachable);
        $this->assertNotNull($down->error);
    }

    public function test_templates_are_the_locations_and_an_empty_one_is_not_offered(): void
    {
        $locations = $this->adapter()->listLocations();

        $this->assertSame(['3', '9'], array_map(fn ($l) => $l->ref, $locations));
        $this->assertSame('Germany', $locations[0]->name);
    }

    // ── create / get ────────────────────────────────────────────────────

    public function test_create_puts_the_account_on_its_template_with_limits_and_returns_links_and_sub(): void
    {
        $result = $this->adapter()->createAccount($this->spec());

        $this->assertSame('1', $result->externalId, 'the external id is the panel user id');
        $this->assertSame('https://sub.nx.test/sub/sub1', $result->subscriptionUrl);
        $this->assertCount(2, $result->configs);
        $this->assertSame(50.0, $result->dataLimitGb);
        $this->assertSame('active', $result->status);
        $this->assertSame(2, $result->ipLimit);
        $this->assertSame(['3'], $result->locationRefs);
        $this->assertFalse($result->notStarted);

        $sent = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/api/v1/users'))[0]->data();
        $this->assertSame('ali_123', $sent['name']);
        $this->assertSame(50 * self::GB, $sent['volume']);
        $this->assertSame([3], $sent['templateIds']);
        $this->assertFalse($sent['allTemplates']);
        $this->assertSame(2, $sent['ipLimit']);
    }

    public function test_an_account_with_no_location_goes_on_every_template(): void
    {
        $this->adapter()->createAccount($this->spec(['locationRef' => null]));

        $this->assertTrue($this->users[1]['allTemplates']);
    }

    public function test_a_held_account_is_a_duration_plan_that_waits_for_the_first_connection(): void
    {
        $result = $this->adapter()->createAccount($this->spec(['expiresAt' => null, 'holdDays' => 30]));

        $this->assertTrue($result->notStarted);
        $this->assertSame(30, $result->holdDays);
        $this->assertNull($result->expiresAt, 'a provisional date is not the real one');
        $this->assertSame(30 * 86400, $this->users[1]['duration']);
        $this->assertTrue($this->adapter()->supportsDelayedStart());
    }

    public function test_a_name_taken_by_a_stranger_gets_the_next_free_name_and_a_retry_adopts_its_own(): void
    {
        $adapter = $this->adapter();
        $this->users[7] = ['id' => 7, 'name' => 'ali_123', 'enable' => true, 'up' => 0, 'down' => 0, 'volume' => 0, 'expiry' => 0, 'duration' => 0, 'activatedAt' => 0, 'config' => ['uuid' => 'x']];
        $this->nextId = 8;

        $result = $adapter->createAccount($this->spec());
        $this->assertNotSame('7', $result->externalId, 'someone else\'s account is never handed over');
        $this->assertSame('ali_123_2', $this->users[(int) $result->externalId]['name']);

        $again = $adapter->createAccount($this->spec([
            'claim' => fn (string $name, $existing) => $existing->externalId === $result->externalId,
            'label' => 'ali_123_2',
        ]));
        $this->assertSame($result->externalId, $again->externalId);
        $this->assertCount(2, $this->users);
    }

    public function test_the_reset_strategy_is_mapped_to_the_panels_cycle_fields(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['resetStrategy' => 'month']));

        $this->assertTrue($this->users[1]['autoReset']);
        $this->assertSame('monthly', $this->users[1]['resetPeriod']);
        $this->assertSame(CarbonImmutable::now(config('app.timezone'))->day, $this->users[1]['resetStartDay']);

        $adapter->setResetStrategy('1', 'day');
        $this->assertSame('', $this->users[1]['resetPeriod']);
        $this->assertSame(1, $this->users[1]['resetDays']);

        $adapter->setResetStrategy('1', null);
        $this->assertFalse($this->users[1]['autoReset']);
    }

    // ── status is derived ───────────────────────────────────────────────

    public function test_status_is_derived_the_way_the_panel_derives_it(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->users[1]['expiry'] = time() - 10;
        $this->assertSame('expired', $adapter->getAccount('1')->status);

        $this->users[1]['expiry'] = time() + 1000;
        $this->users[1]['up'] = 50 * self::GB;
        $this->assertSame('limited', $adapter->getAccount('1')->status);

        $this->users[1]['up'] = 0;
        $this->users[1]['enable'] = false;
        $this->users[1]['disabledReason'] = 'manual';
        $this->assertSame('disabled', $adapter->getAccount('1')->status);

        $this->users[1]['disabledReason'] = 'expiry';
        $this->assertSame('expired', $adapter->getAccount('1')->status, 'an enforcer-disabled account is expired, not disabled');
    }

    // ── renew / traffic / enable / limits ───────────────────────────────

    public function test_extend_sets_the_new_expiry(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $new = CarbonImmutable::now()->addDays(60);

        $result = $adapter->extend('1', $new);

        $this->assertSame($new->getTimestamp(), $this->users[1]['expiry']);
        $this->assertEqualsWithDelta($new->getTimestamp(), $result->expiresAt->getTimestamp(), 1);
    }

    public function test_extending_a_started_duration_plan_makes_it_fixed_date(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['expiresAt' => null, 'holdDays' => 30]));
        $this->users[1]['activatedAt'] = time() - 86400;

        $adapter->extend('1', CarbonImmutable::now()->addDays(60));

        $this->assertSame(0, $this->users[1]['duration']);
    }

    public function test_extend_revives_an_account_the_quota_enforcer_switched_off(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->users[1]['enable'] = false;
        $this->users[1]['disabledReason'] = 'expiry';
        $this->users[1]['expiry'] = time() - 100;

        $result = $adapter->extend('1', CarbonImmutable::now()->addDays(30));

        $this->assertTrue($this->users[1]['enable']);
        $this->assertSame('active', $result->status);
    }

    public function test_a_person_s_disable_is_not_undone_by_a_renewal(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->setEnabled('1', false);
        $this->assertSame('disabled', $adapter->getAccount('1')->status);

        $adapter->extend('1', CarbonImmutable::now()->addDays(30));

        $this->assertFalse($this->users[1]['enable']);
    }

    public function test_add_traffic_uses_the_renew_route_and_leaves_unlimited_alone(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $result = $adapter->addTraffic('1', 10);
        $this->assertSame(60.0, $result->dataLimitGb);

        $adapter->createAccount($this->spec(['label' => 'free_user', 'dataLimitGb' => null]));
        $unlimited = $adapter->addTraffic('2', 10);
        $this->assertNull($unlimited->dataLimitGb, 'a renewal never takes an unlimited allowance away');
    }

    public function test_set_data_limit_is_absolute_and_zero_means_unlimited(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame(20.0, $adapter->setDataLimit('1', 20.0)->dataLimitGb);
        $this->assertNull($adapter->setDataLimit('1', null)->dataLimitGb);
    }

    public function test_reset_traffic_zeroes_the_cycle_and_enable_toggles(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->users[1]['up'] = 5 * self::GB;
        $this->users[1]['down'] = 1 * self::GB;
        $this->assertSame(6 * self::GB, $adapter->getAccount('1')->usedTrafficBytes);

        $this->assertSame(0, $adapter->resetTraffic('1')->usedTrafficBytes);

        $this->assertSame('disabled', $adapter->setEnabled('1', false)->status);
        $this->assertSame('active', $adapter->setEnabled('1', true)->status);
    }

    public function test_set_ip_limit_writes_ip_limit_and_the_panel_type_advertises_it(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame(5, $adapter->setIpLimit('1', 5)->ipLimit);
        $this->assertTrue($this->panel()->supportsIpLimit());
    }

    public function test_revoke_rotates_the_sub_id_and_credentials_and_keeps_the_rest_of_the_config(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $old = $this->users[1];

        $adapter->revokeSubscription('1');

        $this->assertNotSame($old['subId'], $this->users[1]['subId']);
        $this->assertNotSame($old['config']['uuid'], $this->users[1]['config']['uuid']);
        $this->assertNotSame($old['config']['password'], $this->users[1]['config']['password']);
        $this->assertSame('k16', $this->users[1]['config']['ss16'], 'the keys the panel owns are carried over exactly');
    }

    // ── delete / list / online / bulk read ──────────────────────────────

    public function test_delete_removes_the_user_and_a_missing_one_is_success(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $adapter->deleteAccount('1');
        $this->assertSame([], $this->users);

        $adapter->deleteAccount('1'); // already gone: no exception
        $this->assertTrue(true);
    }

    public function test_a_delete_the_panel_refuses_is_an_error(): void
    {
        $adapter = $this->adapter();
        $this->down = true;

        $this->expectException(\RuntimeException::class);
        $adapter->deleteAccount('1');
    }

    public function test_online_uses_the_panels_filter_and_the_ip_count_reads_addresses(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->createAccount($this->spec(['label' => 'bob_1']));
        $this->users[2]['onlineAt'] = time() - 10;

        $this->assertSame(['2'], $adapter->listOnline());
        $this->assertSame(2, $adapter->getOnlineIpCount('1'));
    }

    public function test_a_bulk_read_pages_the_list_for_many_ids_and_omits_the_ones_the_panel_lacks(): void
    {
        $adapter = $this->adapter();
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $adapter->createAccount($this->spec(['label' => "user_$i"]))->externalId;
        }
        $this->users[3]['up'] = 4 * self::GB;
        Http::fake(fn (Request $r) => $this->panelAnswers($r));   // forget the recording above

        $out = $adapter->getAccounts(array_merge($ids, ['999']));

        $this->assertCount(12, $out);
        $this->assertArrayNotHasKey('999', $out);
        $this->assertSame(4 * self::GB, $out['3']->usedTrafficBytes);
        $this->assertSame([], $out['3']->configs, 'a reconciliation read does not fetch share links');
        $this->assertSame([], $adapter->unreadable());
        $listCalls = collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'GET' && str_ends_with(parse_url($p[0]->url(), PHP_URL_PATH), '/api/v1/users'))->count();
        $this->assertSame(1, $listCalls, 'one page for twelve accounts, not twelve reads');
    }

    public function test_a_down_panel_makes_a_bulk_read_unreadable_not_missing(): void
    {
        $adapter = $this->adapter();
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $adapter->createAccount($this->spec(['label' => "user_$i"]))->externalId;
        }
        $this->down = true;

        $out = $adapter->getAccounts($ids);

        $this->assertSame([], $out);
        $this->assertNotSame([], $adapter->unreadable(), 'a 502 is no answer about the account');
    }

    public function test_app_configs_become_downloadable_files(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $files = $adapter->configFiles('1');

        $this->assertSame(['wg-de.conf', 'de.ovpn'], array_map(fn ($f) => $f->filename, $files));
        $this->assertSame('wireguard', $files[0]->protocol);
        $this->assertSame('application/x-openvpn-profile', $files[1]->mime);
    }

    public function test_a_missing_user_is_a_404_failure_the_sweep_can_recognise(): void
    {
        try {
            $this->adapter()->getAccount('404');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
    }

    // ── registry & the add-panel wizard ─────────────────────────────────

    public function test_the_type_is_registered_as_token_only(): void
    {
        $this->assertTrue(PanelType::supported('nexora'));
        $this->assertTrue(PanelType::tokenOnly('nexora'));
        $this->assertFalse(PanelType::needsLogin('nexora'));
        $this->assertSame(4, PanelType::wizardSteps('nexora'));
        $this->assertTrue($this->panel()->reportsOnlineStatus());
    }

    public function test_the_wizard_asks_name_url_token_one_per_prompt_and_probes_before_saving(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'slug' => 'nxshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:NX', 'bot_username' => 'nxbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $this->botTap($tenant, 'paneltype:nexora');
        $this->botType($tenant, 'نکسورا آلمان');
        $this->botType($tenant, self::BASE.'/');
        $this->assertSame('paneltoken', BotUser::where('telegram_id', 900)->first()->meta['awaiting'], 'a token, not a username');

        $this->botType($tenant, 'wrong-token');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first(), 'a dead token is refused before it is stored');

        $this->botTap($tenant, 'paneltype:nexora');
        $this->botType($tenant, 'نکسورا آلمان');
        $this->botType($tenant, self::BASE);
        $this->botType($tenant, self::TOKEN);

        $panel = Panel::where('tenant_id', $tenant->id)->sole();
        $this->assertSame('nexora', $panel->type);
        $this->assertSame(self::BASE, $panel->base_url, 'the secret base path is part of the address');
        $this->assertSame(self::TOKEN, $panel->token);
        $this->assertNull($panel->username);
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
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));
    }
}
