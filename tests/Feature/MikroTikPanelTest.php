<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Panels\MikroTik\MikroTikAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Support\LoginCredential;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * MikroTik RouterOS v7 / User Manager — a small simulator of the REST routes the adapter documents (see
 * MikroTikAdapter): Basic auth, GET=print with property filters, PUT=add, PATCH=set, DELETE=remove, POST for
 * `user/monitor`, every value a string.
 *
 * Shaped from MikroTik's manuals, NOT recorded from a live router.
 */
class MikroTikPanelTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://rb.test';

    private const GB = 1073741824;

    /** @var array<string, array<string, array<string,mixed>>> menu => id => row */
    private array $db = [];

    private int $next = 1;

    private bool $down = false;

    /** @var array<string,int> user name => bytes counted by the router */
    private array $traffic = [];

    /** @var list<array{string,string,array}> */
    private array $calls = [];

    private bool $userManager = true;

    /** @var (callable(Request): mixed)|null answers first when set (Http::fake stacks, so a re-fake would not) */
    private $override = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (Request $r) => $this->router($r));
    }

    private function err(int $status, string $message, string $detail = '')
    {
        return Http::response(array_filter(['error' => $status, 'message' => $message, 'detail' => $detail]), $status);
    }

    private function router(Request $r)
    {
        if ($this->override !== null && ($answer = ($this->override)($r)) !== null) {
            return $answer;
        }
        if ($this->down) {
            return Http::response('bad gateway', 502);
        }
        $auth = $r->header('Authorization')[0] ?? '';
        if ($auth !== 'Basic '.base64_encode('api:pw')) {
            return $this->err(401, 'Unauthorized');
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $method = $r->method();
        $body = $r->data();
        $this->calls[] = [$method, $path, $body];

        if ($path === '/rest/system/resource') {
            return Http::response(['version' => '7.16 (stable)', 'board-name' => 'RB5009']);
        }
        if ($path === '/rest/system/identity') {
            return Http::response(['name' => 'edge-router']);
        }
        if ($path === '/rest/user-manager/user/monitor' && $method === 'POST') {
            foreach ($this->db['user'] ?? [] as $row) {
                if ($row['.id'] === ($body['.id'] ?? '')) {
                    $t = $this->traffic[$row['name']] ?? 0;

                    return Http::response([['total-download' => (string) intdiv($t * 3, 4), 'total-upload' => (string) ($t - intdiv($t * 3, 4)), 'active-sessions' => '0']]);
                }
            }

            return $this->err(404, 'Not Found');
        }
        if (! preg_match('#^/rest/user-manager/([a-z-]+)(?:/(.+))?$#', $path, $m)) {
            return $this->err(404, 'Not Found');
        }
        if (! $this->userManager) {
            return $this->err(400, 'Bad Request', 'no such command or directory (user-manager)');
        }
        [$menu, $id] = [$m[1], isset($m[2]) ? urldecode($m[2]) : null];
        $this->db[$menu] ??= [];

        if ($method === 'GET') {
            $rows = array_values(array_filter($this->db[$menu], function ($row) use ($q) {
                foreach ($q as $k => $v) {
                    if ($k !== '.proplist' && (string) ($row[$k] ?? '') !== $v) {
                        return false;
                    }
                }

                return true;
            }));

            return Http::response($rows);
        }
        if ($method === 'PUT') {
            if ($menu === 'user') {
                foreach ($this->db['user'] as $row) {
                    if ($row['name'] === $body['name']) {
                        return $this->err(400, 'Bad Request', 'failure: already have user with such name');
                    }
                }
            }
            if ($menu === 'user-profile' && ! $this->named('profile', $body['profile'] ?? '')) {
                return $this->err(400, 'Bad Request', 'failure: profile not found');
            }
            $newId = '*'.dechex($this->next++);
            $row = array_merge(['.id' => $newId], array_map('strval', $body));
            if ($menu === 'user') {
                $row += ['disabled' => 'false', 'shared-users' => '1'];
            }
            if ($menu === 'user-profile') {
                $profile = $this->named('profile', $body['profile']);
                $row += ['state' => 'running active', 'end-time' => $profile['validity'] === 'unlimited' ? '' : '2026-12-31 00:00:00'];
            }
            $this->db[$menu][$newId] = $row;

            return Http::response($row, 201);
        }
        if (! isset($this->db[$menu][$id])) {
            return $this->err(404, 'Not Found');
        }
        if ($method === 'PATCH') {
            $this->db[$menu][$id] = array_merge($this->db[$menu][$id], array_map('strval', $body));

            return Http::response($this->db[$menu][$id]);
        }
        if ($method === 'DELETE') {
            if ($menu === 'user') {
                $name = $this->db['user'][$id]['name'];
                foreach ($this->db['user-profile'] ?? [] as $k => $up) {
                    if ($up['user'] === $name) {
                        unset($this->db['user-profile'][$k]);
                    }
                }
            }
            unset($this->db[$menu][$id]);

            return Http::response('', 204);
        }

        return $this->err(404, 'Not Found');
    }

    private function named(string $menu, string $name): ?array
    {
        foreach ($this->db[$menu] ?? [] as $row) {
            if (($row['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }

    private function adapter(array $attrs = []): MikroTikAdapter
    {
        $tenant = Tenant::create(['slug' => 'mt'.Str::random(6), 'name' => 'M', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'mikrotik', 'name' => 'RB', 'base_url' => self::BASE,
            'username' => 'api', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $this->assertInstanceOf(MikroTikAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => [], 'dataLimitGb' => 10.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'usermanager', 'note' => 'order 7',
        ], $o));
    }

    // ── registration ────────────────────────────────────────────────────

    public function test_the_type_is_a_login_type_with_a_five_step_wizard(): void
    {
        $this->assertTrue(PanelType::supported('mikrotik'));
        $this->assertTrue(PanelType::needsLogin('mikrotik'));
        $this->assertFalse(PanelType::tokenOnly('mikrotik'));
        $this->assertSame(5, PanelType::wizardSteps('mikrotik'));
        $this->assertSame('https://rb.test', \App\Bot\Screens\PanelScreen::tidyBaseUrl('mikrotik', 'https://rb.test/rest/'));
        $this->assertSame('https://rb.test:8729', \App\Bot\Screens\PanelScreen::tidyBaseUrl('mikrotik', 'https://rb.test:8729/webfig/#Home'));
    }

    // ── health & locations ──────────────────────────────────────────────

    public function test_health_needs_the_router_and_the_user_manager_package(): void
    {
        $ok = $this->adapter()->health();
        $this->assertTrue($ok->reachable);
        $this->assertSame('7.16 (stable)', $ok->version);

        $this->assertFalse($this->adapter(['password' => 'wrong'])->health()->reachable);

        $this->userManager = false;
        $noUm = $this->adapter()->health();
        $this->assertFalse($noUm->reachable);
        $this->assertStringContainsString('User Manager', (string) $noUm->error);

        $this->down = true;
        $this->assertFalse($this->adapter()->health()->reachable);
    }

    public function test_the_sellers_profiles_are_the_locations_and_the_per_account_mode_comes_last(): void
    {
        $this->db['profile'] = [
            '*p1' => ['.id' => '*p1', 'name' => 'plan-30d', 'validity' => '30d', 'starts-when' => 'assigned', 'name-for-users' => 'Monthly'],
            '*p2' => ['.id' => '*p2', 'name' => 'plan-7d', 'validity' => '7d'],
            '*p3' => ['.id' => '*p3', 'name' => 'jjk-someone', 'validity' => '1d'],
        ];

        $locations = $this->adapter()->listLocations();

        $this->assertSame(['plan-30d', 'plan-7d', 'usermanager'], array_map(fn ($l) => $l->ref, $locations));
        $this->assertSame('Monthly', $locations[0]->name);
        $this->assertSame('plan-7d', $locations[1]->name);
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_create_builds_user_profile_limitation_and_hands_back_credentials_only(): void
    {
        $adapter = $this->adapter();
        $result = $adapter->createAccount($this->spec(['ipLimit' => 2]));

        $this->assertSame('ali_123', $result->externalId);
        $this->assertNull($result->subscriptionUrl, 'User Manager has no subscription link');
        $this->assertCount(1, $result->configs);
        $login = LoginCredential::parse($result->configs[0]);
        $this->assertSame('ali_123', $login['username']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $login['password']);
        $this->assertSame(10.0, $result->dataLimitGb);
        $this->assertSame('active', $result->status);
        $this->assertSame(2, $result->ipLimit);

        $profile = $this->named('profile', 'jjk-ali_123');
        $this->assertNotNull($profile);
        $this->assertSame('assigned', $profile['starts-when']);
        $this->assertEqualsWithDelta(30 * 86400, (int) rtrim($profile['validity'], 's'), 5);
        $this->assertSame((string) (10 * self::GB), $this->named('limitation', 'jjk-ali_123')['transfer-limit']);
        $link = array_values($this->db['profile-limitation'])[0];
        $this->assertSame(['jjk-ali_123', 'jjk-ali_123'], [$link['profile'], $link['limitation']]);
        $up = array_values($this->db['user-profile'])[0];
        $this->assertSame(['ali_123', 'jjk-ali_123'], [$up['user'], $up['profile']]);

        // the expiry the customer sees is the one the bot recorded, in the app timezone
        $this->assertEqualsWithDelta(CarbonImmutable::now()->addDays(30)->getTimestamp(), $result->expiresAt->getTimestamp(), 5);
        $this->assertSame(config('app.timezone'), $result->expiresAt->getTimezone()->getName());
    }

    public function test_an_unlimited_account_gets_no_limitation_and_unlimited_validity(): void
    {
        $result = $this->adapter()->createAccount($this->spec(['dataLimitGb' => null, 'expiresAt' => null]));

        $this->assertNull($result->dataLimitGb);
        $this->assertNull($result->expiresAt);
        $this->assertSame('unlimited', $this->named('profile', 'jjk-ali_123')['validity']);
        $this->assertSame([], $this->db['limitation'] ?? []);
        $this->assertSame([], $this->db['profile-limitation'] ?? []);
    }

    public function test_a_held_spec_counts_from_now_because_there_is_no_delayed_start(): void
    {
        $adapter = $this->adapter();
        $this->assertFalse($adapter->supportsDelayedStart());
        $this->assertSame([], $adapter->supportedResetStrategies());

        $result = $adapter->createAccount($this->spec(['expiresAt' => null, 'holdDays' => 5]));

        $this->assertEqualsWithDelta(CarbonImmutable::now()->addDays(5)->getTimestamp(), $result->expiresAt->getTimestamp(), 5);
        $this->assertFalse($result->notStarted);
    }

    public function test_a_stranger_s_name_gets_the_next_free_name_and_a_retry_adopts_its_own(): void
    {
        $adapter = $this->adapter();
        $first = $adapter->createAccount($this->spec());

        $second = $adapter->createAccount($this->spec());
        $this->assertNotSame($first->externalId, $second->externalId);
        $this->assertSame('ali_123_2', $second->externalId);

        $claimed = $adapter->createAccount($this->spec(['claim' => fn (string $name) => $name === 'ali_123']));
        $this->assertSame('ali_123', $claimed->externalId);
        $this->assertCount(2, $this->db['user'], 'adopting made no third user');
    }

    public function test_a_label_the_router_would_not_take_is_made_a_safe_name(): void
    {
        $result = $this->adapter()->createAccount($this->spec(['label' => 'علی ali/1']));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]{3,32}$/', $result->externalId);
    }

    public function test_a_failure_after_the_user_exists_takes_everything_back(): void
    {
        $adapter = $this->adapter();
        // the router refuses to assign the profile
        $this->override = fn (Request $r) => $r->method() === 'PUT' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/user-profile')
            ? $this->err(400, 'Bad Request', 'failure: boom') : null;

        try {
            $adapter->createAccount($this->spec());
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        foreach (['user', 'profile', 'limitation', 'profile-limitation'] as $menu) {
            $this->assertSame([], $this->db[$menu] ?? [], "{$menu} was left behind");
        }
    }

    // ── read ────────────────────────────────────────────────────────────

    public function test_usage_is_upload_plus_download_and_the_cap_turns_the_status_limited(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->traffic['ali_123'] = 3 * self::GB;
        $r = $adapter->getAccount('ali_123');
        $this->assertSame(3 * self::GB, $r->usedTrafficBytes);
        $this->assertSame('active', $r->status);

        $this->traffic['ali_123'] = 10 * self::GB;
        $this->assertSame('limited', $adapter->getAccount('ali_123')->status);
    }

    public function test_status_follows_disabled_and_a_used_up_user_profile(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame('disabled', $adapter->setEnabled('ali_123', false)->status);
        $this->assertSame('active', $adapter->setEnabled('ali_123', true)->status);

        foreach ($this->db['user-profile'] as $k => $_) {
            $this->db['user-profile'][$k]['state'] = 'used';
        }
        $this->assertSame('expired', $adapter->getAccount('ali_123')->status);
    }

    public function test_a_missing_user_is_a_404_failure_the_sweep_can_recognise(): void
    {
        try {
            $this->adapter()->getAccount('ghost');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }

        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $out = $adapter->getAccounts(['ali_123', 'ghost']);
        $this->assertSame(['ali_123'], array_keys($out));
        $this->assertSame([], $adapter->unreadable(), 'absent is not unreadable');
    }

    public function test_a_down_router_makes_a_bulk_read_unreadable_not_missing(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->down = true;

        $this->assertSame([], $adapter->getAccounts(['ali_123']));
        $this->assertSame(['ali_123'], $adapter->unreadable());
    }

    // ── change ──────────────────────────────────────────────────────────

    public function test_extend_moves_the_validity_and_the_recorded_expiry(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $new = CarbonImmutable::now()->addDays(60);
        $r = $adapter->extend('ali_123', $new);

        $this->assertEqualsWithDelta($new->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
        $this->assertEqualsWithDelta(60 * 86400, (int) rtrim($this->named('profile', 'jjk-ali_123')['validity'], 's'), 5);
        $this->assertCount(1, $this->db['user-profile'], 'a running profile is moved, not re-assigned');
    }

    public function test_extending_a_lapsed_account_assigns_the_profile_again_from_now(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        foreach ($this->db['user-profile'] as $k => $_) {
            $this->db['user-profile'][$k]['state'] = 'used';
        }
        $oldId = array_key_first($this->db['user-profile']);

        $new = CarbonImmutable::now()->addDays(10);
        $r = $adapter->extend('ali_123', $new);

        $this->assertCount(1, $this->db['user-profile']);
        $this->assertArrayNotHasKey($oldId, $this->db['user-profile']);
        $this->assertSame('running active', array_values($this->db['user-profile'])[0]['state']);
        $this->assertEqualsWithDelta(10 * 86400, (int) rtrim($this->named('profile', 'jjk-ali_123')['validity'], 's'), 5);
        $this->assertSame('active', $r->status);
    }

    public function test_add_traffic_raises_the_cap_and_leaves_unlimited_alone(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $r = $adapter->addTraffic('ali_123', 5);
        $this->assertSame(15.0, $r->dataLimitGb);
        $this->assertSame((string) (15 * self::GB), $this->named('limitation', 'jjk-ali_123')['transfer-limit']);

        $adapter->createAccount($this->spec(['label' => 'free', 'dataLimitGb' => null]));
        $this->assertNull($adapter->addTraffic('free', 5)->dataLimitGb);
    }

    public function test_set_data_limit_is_absolute_and_can_add_or_drop_a_cap(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame(2.5, $adapter->setDataLimit('ali_123', 2.5)->dataLimitGb);
        $this->assertSame((string) (int) (2.5 * self::GB), $this->named('limitation', 'jjk-ali_123')['transfer-limit']);

        $this->assertNull($adapter->setDataLimit('ali_123', null)->dataLimitGb);
        $this->assertNull($this->named('limitation', 'jjk-ali_123'));
        $this->assertSame([], $this->db['profile-limitation']);

        $this->assertSame(1.0, $adapter->setDataLimit('ali_123', 1)->dataLimitGb);
        $this->assertNotNull($this->named('limitation', 'jjk-ali_123'));
        $this->assertCount(1, $this->db['profile-limitation']);
    }

    public function test_reset_traffic_moves_a_baseline_because_the_router_has_no_counter_reset(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->traffic['ali_123'] = 4 * self::GB;

        $r = $adapter->resetTraffic('ali_123');

        $this->assertSame(0, $r->usedTrafficBytes);
        // the router keeps counting from 4 GB, so it must be told to stop at 4 + 10
        $this->assertSame((string) (14 * self::GB), $this->named('limitation', 'jjk-ali_123')['transfer-limit']);

        $this->traffic['ali_123'] = 6 * self::GB;
        $this->assertSame(2 * self::GB, $adapter->getAccount('ali_123')->usedTrafficBytes);

        // and a later top-up keeps the baseline
        $adapter->addTraffic('ali_123', 5);
        $this->assertSame((string) (19 * self::GB), $this->named('limitation', 'jjk-ali_123')['transfer-limit']);
        $this->calls = [];
        $this->assertSame(15.0, $adapter->getAccount('ali_123')->dataLimitGb);
    }

    public function test_the_ip_limit_is_the_shared_users_count(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame(3, $adapter->setIpLimit('ali_123', 3)->ipLimit);
        $this->assertSame('3', $this->named('user', 'ali_123')['shared-users']);
        $this->assertTrue($this->adapter()->getAccount('ali_123') !== null);
    }

    public function test_revoke_changes_the_password_and_keeps_the_terms(): void
    {
        $adapter = $this->adapter();
        $before = $adapter->createAccount($this->spec());
        $after = $adapter->revokeSubscription('ali_123');

        $this->assertNotSame($before->configs[0], $after->configs[0]);
        $this->assertSame(10.0, $after->dataLimitGb);
        $this->assertSame('order 7', trim(explode('[jirjirak]', $this->named('user', 'ali_123')['comment'])[0]));
    }

    // ── delete & online ─────────────────────────────────────────────────

    public function test_delete_removes_everything_the_account_owned_and_a_missing_one_is_success(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->createAccount($this->spec(['label' => 'other']));

        $adapter->deleteAccount('ali_123');

        $this->assertNull($this->named('user', 'ali_123'));
        $this->assertNull($this->named('profile', 'jjk-ali_123'));
        $this->assertNull($this->named('limitation', 'jjk-ali_123'));
        $this->assertNotNull($this->named('user', 'other'), 'a neighbour is untouched');
        $this->assertNotNull($this->named('profile', 'jjk-other'));

        $adapter->deleteAccount('ali_123');
        $this->assertTrue(true);
    }

    public function test_a_delete_the_router_refuses_is_an_error(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->override = fn (Request $r) => $r->method() === 'DELETE' ? $this->err(500, 'Internal Server Error', 'failure: busy') : null;

        $this->expectException(PanelRequestFailed::class);
        $adapter->deleteAccount('ali_123');
    }

    public function test_online_lists_the_users_with_an_active_session(): void
    {
        $adapter = $this->adapter();
        $this->db['session'] = [
            '*s1' => ['.id' => '*s1', 'user' => 'ali_123', 'active' => 'true'],
            '*s2' => ['.id' => '*s2', 'user' => 'ali_123', 'active' => 'true'],
            '*s3' => ['.id' => '*s3', 'user' => 'bob', 'active' => 'false'],
        ];

        $this->assertSame(['ali_123'], $adapter->listOnline());
        $this->assertSame([], $adapter->configFiles('ali_123'));
        $this->assertNull($adapter->getOnlineIpCount('ali_123'));
    }

    public function test_the_router_s_error_words_reach_the_exception_and_html_is_cut(): void
    {
        $adapter = $this->adapter();
        $this->override = fn () => Http::response('<html><title>Bad</title>'.str_repeat('x', 5000).'</html>', 500);

        try {
            $adapter->getAccount('ali_123');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertLessThan(500, strlen($e->getMessage()));
        }
    }

    // ── the seller's own profile (Mirza's flow) ─────────────────────────

    private function seedPlanProfile(): void
    {
        $this->db['profile'] = ['*p1' => ['.id' => '*p1', 'name' => 'plan-30d', 'validity' => '30d', 'starts-when' => 'assigned']];
        $this->next = 50;
    }

    public function test_a_sellers_profile_is_assigned_as_it_is_and_nothing_per_account_is_built(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();

        $r = $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));

        $this->assertSame(['ali_123', 'plan-30d'], [array_values($this->db['user-profile'])[0]['user'], array_values($this->db['user-profile'])[0]['profile']]);
        $this->assertCount(1, $this->db['profile'], 'no jjk- profile was made');
        $this->assertSame([], $this->db['limitation'] ?? []);
        $this->assertSame(10.0, $r->dataLimitGb, 'the plan volume is what the bot records');
        $this->assertNotNull(LoginCredential::parse($r->configs[0]));
        $this->assertStringContainsString('prof=plan-30d', $this->named('user', 'ali_123')['comment']);
    }

    public function test_extending_on_a_sellers_profile_queues_the_profile_again_and_never_edits_it(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));

        $new = CarbonImmutable::now()->addDays(60);
        $r = $adapter->extend('ali_123', $new);

        $this->assertCount(2, $this->db['user-profile']);
        $this->assertSame('30d', $this->db['profile']['*p1']['validity'], 'the seller\'s profile is untouched');
        $this->assertEqualsWithDelta($new->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_extending_a_spent_account_on_a_sellers_profile_starts_over(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));
        foreach ($this->db['user-profile'] as $k => $_) {
            $this->db['user-profile'][$k]['state'] = 'used';
        }

        $r = $adapter->extend('ali_123', CarbonImmutable::now()->addDays(30));

        $this->assertCount(1, $this->db['user-profile']);
        $this->assertSame('active', $r->status);
    }

    public function test_volume_changes_on_a_sellers_profile_are_recorded_by_the_bot_and_the_router_is_not_touched(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));
        $this->traffic['ali_123'] = 4 * self::GB;
        $this->calls = [];

        $this->assertSame(20.0, $adapter->setDataLimit('ali_123', 20)->dataLimitGb);
        $this->assertSame(0, $adapter->resetTraffic('ali_123')->usedTrafficBytes);

        $this->assertSame([], $this->db['limitation'] ?? []);
        $this->assertSame([], array_filter($this->calls, fn ($c) => str_contains($c[1], 'limitation')), 'the shared limitation was never read or written');
    }

    public function test_deleting_on_a_sellers_profile_removes_the_user_and_leaves_the_profile(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));

        $adapter->deleteAccount('ali_123');

        $this->assertNull($this->named('user', 'ali_123'));
        $this->assertNotNull($this->named('profile', 'plan-30d'));
    }

    public function test_an_unknown_profile_fails_and_leaves_no_user_behind(): void
    {
        $this->seedPlanProfile();

        try {
            $this->adapter()->createAccount($this->spec(['locationRef' => 'no-such-plan']));
            $this->fail('expected a failure');
        } catch (PanelRequestFailed) {
        }

        $this->assertSame([], $this->db['user'] ?? []);
    }

    public function test_a_customer_controlled_note_cannot_spell_the_terms_tag(): void
    {
        $adapter = $this->adapter();
        $expiry = CarbonImmutable::now()->addDays(30);
        // a Telegram first name goes into the note (ServiceNote): this one tries to give itself no end and no cap
        $hostile = '7 | [jirjirak] exp=4102444800 gb=0 prof=someone | buy';
        $r = $adapter->createAccount($this->spec(['note' => $hostile, 'expiresAt' => $expiry]));

        $this->assertEqualsWithDelta($expiry->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertNotNull($this->named('profile', 'jjk-ali_123'), 'it is a per-account service, not on «someone»\'s profile');

        // …and a later write (extend) keeps the real terms, and the delete still removes what the account owns
        $later = $adapter->extend('ali_123', $expiry->addDays(5));
        $this->assertEqualsWithDelta($expiry->addDays(5)->getTimestamp(), $later->expiresAt->getTimestamp(), 2);
        $adapter->deleteAccount('ali_123');
        $this->assertNull($this->named('profile', 'jjk-ali_123'));
    }

    public function test_a_404_on_a_menu_print_is_unreadable_never_a_vanished_account(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->override = fn (Request $r) => $r->method() === 'GET' ? Http::response('<html><title>404 Not Found</title></html>', 404) : null;

        try {
            $adapter->getAccount('ali_123');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertFalse($e->isNotFound());
        }
        $this->assertSame([], $adapter->getAccounts(['ali_123']));
        $this->assertSame(['ali_123'], $adapter->unreadable());
    }

    public function test_a_router_that_does_not_print_the_password_never_gets_a_blank_one_delivered(): void
    {
        $adapter = $this->adapter();
        $this->override = function (Request $r) {
            if ($r->method() !== 'GET' || ! str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/user-manager/user')) {
                return null;
            }

            return Http::response(array_values(array_map(fn ($row) => array_diff_key($row, ['password' => 1]), $this->db['user'] ?? [])));
        };

        $made = $adapter->createAccount($this->spec());
        $login = LoginCredential::in($made->configs);
        $this->assertSame($this->named('user', 'ali_123')['password'], $login['password']);
        $this->assertNotSame('', $login['password']);

        // a plain read has nothing to say about the password: no credential, so a sync keeps what it stored
        $this->assertSame([], $adapter->getAccount('ali_123')->configs);

        // the rotation knows the new one
        $rotated = LoginCredential::in($adapter->revokeSubscription('ali_123')->configs);
        $this->assertSame($this->named('user', 'ali_123')['password'], $rotated['password']);
        $this->assertNotSame($login['password'], $rotated['password']);
    }

    public function test_a_refused_credential_stops_a_bulk_read_at_the_first_answer(): void
    {
        $adapter = $this->adapter(['password' => 'wrong']);

        $this->assertSame([], $adapter->getAccounts(['a', 'b', 'c', 'd']));
        $this->assertSame(['a', 'b', 'c', 'd'], $adapter->unreadable());
        $this->assertCount(1, Http::recorded(), 'one refusal is the answer for all four');
    }

    public function test_an_unreachable_router_has_nobody_online_rather_than_an_exception(): void
    {
        $adapter = $this->adapter();
        $this->down = true;

        $this->assertSame([], $adapter->listOnline());
    }

    public function test_the_recorded_expiry_is_given_back_in_the_app_zone(): void
    {
        $adapter = $this->adapter();
        $expiry = CarbonImmutable::now()->addDays(30);
        $r = $adapter->createAccount($this->spec(['expiresAt' => $expiry]));

        $this->assertSame(config('app.timezone'), $r->expiresAt->getTimezone()->getName());
        $this->assertEqualsWithDelta($expiry->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_the_ip_limit_defaults_to_one_session_and_a_credentialed_name_with_symbols_is_made_safe(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['label' => 'علی & "x" <b>', 'ipLimit' => null]));

        $this->assertSame(1, $r->ipLimit);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]{3,32}$/', $r->externalId);
        $login = LoginCredential::parse($r->configs[0]);
        $this->assertSame($r->externalId, $login['username']);
    }

    public function test_a_partial_extension_on_a_sellers_profile_is_refused_before_anything_is_written(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $made = $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));
        $comment = $this->named('user', 'ali_123')['comment'];

        // a 2-day grace, «+3 days», a pull-back and a double period are none of them one whole profile
        foreach ([2, 3, -5, 60] as $days) {
            try {
                $adapter->extend('ali_123', $made->expiresAt->addDays($days));
                $this->fail("+{$days} days must be refused");
            } catch (UnsupportedPanelOperation) {
            }
        }
        $this->assertCount(1, $this->db['user-profile'], 'no profile period was queued');
        $this->assertSame($comment, $this->named('user', 'ali_123')['comment']);

        // the whole renewal still works, and so does a lapsed one counted from now
        $adapter->extend('ali_123', $made->expiresAt->addDays(30));
        $this->assertCount(2, $this->db['user-profile']);
    }

    public function test_a_profile_with_no_readable_validity_refuses_every_extension(): void
    {
        $this->seedPlanProfile();
        $adapter = $this->adapter();
        $made = $adapter->createAccount($this->spec(['locationRef' => 'plan-30d']));
        $this->db['profile']['*p1']['validity'] = 'unlimited';

        $this->expectException(UnsupportedPanelOperation::class);
        $adapter->extend('ali_123', $made->expiresAt->addDays(30));
    }

    public function test_router_durations_are_read_in_every_shape_and_unlimited_is_none(): void
    {
        foreach (['30d' => 2592000, '4w2d' => 2592000, '12h30m' => 45000, '1d12:00:00' => 129600, '720:00:00' => 2592000, '90s' => 90, '1w' => 604800] as $text => $seconds) {
            $this->assertSame($seconds, MikroTikAdapter::durationSeconds($text), $text);
        }
        foreach (['', 'unlimited', '0s', 'soon', null] as $none) {
            $this->assertNull(MikroTikAdapter::durationSeconds($none));
        }
    }

    public function test_the_profiles_listed_as_locations_carry_their_validity_in_seconds(): void
    {
        $this->seedPlanProfile();
        $first = $this->adapter()->listLocations()[0];

        $this->assertSame('plan-30d', $first->ref);
        $this->assertSame(30 * 86400, $first->raw['validity_seconds']);
    }
}
