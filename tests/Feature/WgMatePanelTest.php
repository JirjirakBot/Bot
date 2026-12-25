<?php

namespace Tests\Feature;

use App\Bot\Screens\PanelScreen;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Panels\WgMate\WgMateAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * WG-Mate — a small simulator of the routes the adapter documents (see WgMateAdapter): `X-API-Key`, routes
 * under /api, answers in {data}, errors in {error}, users by id and by username, quota in bytes, ISO expiry.
 *
 * Shaped from the flow of a third-party bot, NOT recorded from a live WG-Mate.
 */
class WgMatePanelTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'wm-key';

    private const GB = 1073741824;

    /** @var array<string, array<string,mixed>> id => user */
    private array $users = [];

    private int $next = 1;

    private bool $down = false;

    /** @var (callable(Request): mixed)|null answers first (Http::fake stacks, so a re-fake would not) */
    private $override = null;

    /** @var list<array{string,string,array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (Request $r) => $this->panelAnswers($r));
    }

    private function data(mixed $payload, int $status = 200)
    {
        return Http::response(['data' => $payload], $status);
    }

    private function error(string $message, int $status)
    {
        return Http::response(['error' => $message], $status);
    }

    private function panelAnswers(Request $r)
    {
        if ($this->override !== null && ($answer = ($this->override)($r)) !== null) {
            return $answer;
        }
        if ($this->down) {
            return Http::response('bad gateway', 502);
        }
        if (($r->header('X-API-Key')[0] ?? '') !== self::KEY) {
            return $this->error('invalid api key', 401);
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $body = $r->data();
        $this->calls[] = [$r->method(), $path, $body];

        if (preg_match('#^/api/users/by-username/(.+)$#', $path, $m)) {
            foreach ($this->users as $u) {
                if ($u['username'] === urldecode($m[1])) {
                    return $this->data($u);
                }
            }

            return $this->error('user not found', 404);
        }
        if ($path === '/api/users' && $r->method() === 'POST') {
            foreach ($this->users as $u) {
                if ($u['username'] === $body['username']) {
                    return $this->error('username already exists', 409);
                }
            }
            $id = 'u'.$this->next++;
            $this->users[$id] = array_merge([
                'id' => $id, 'status' => 'active', 'usedBytes' => 0, 'quotaBytes' => 0, 'expiresAt' => '', 'holdDays' => 0,
                'disableReason' => '', 'subToken' => 'tok'.$id, 'connLimit' => 0,
            ], $body);

            return $this->data(['id' => $id, 'username' => $body['username'], 'subToken' => 'tok'.$id], 201);
        }
        if (preg_match('#^/api/users/([\w-]+)(?:/(\w+))?$#', $path, $m)) {
            $id = $m[1];
            if (! isset($this->users[$id])) {
                return $this->error('user not found', 404);
            }
            $u = &$this->users[$id];
            $action = $m[2] ?? '';
            if ($r->method() === 'PATCH') {
                $u = array_merge($u, $body);

                return $this->data($u);
            }
            if ($r->method() === 'DELETE') {
                unset($this->users[$id]);

                return Http::response('', 204);
            }

            return match ($action) {
                'links' => $this->data(['subscription' => 'http://wg.test/sub/'.$u['subToken'], 'amnezia' => 'awg-link://'.$u['username']]),
                'subscription' => $this->data(['configs' => [
                    ['shareUri' => 'wireguard://'.$u['username'].'@1.2.3.4:51820'],
                    ['shareUri' => 'amneziawg://'.$u['username'].'@1.2.3.4:51821'],
                ]]),
                'enable' => $this->peerStatusIs($u, 'active'),
                'disable' => $this->peerStatusIs($u, 'disabled'),
                'reset' => $this->resetUsage($u),
                'revoke' => $this->revoke($u),
                default => $this->error('not found', 404),
            };
        }

        return $this->error('not found', 404);
    }

    private function peerStatusIs(array &$u, string $status)
    {
        $u['status'] = $status;
        $u['disableReason'] = $status === 'disabled' ? 'admin' : '';

        return $this->data($u);
    }

    private function resetUsage(array &$u)
    {
        $u['usedBytes'] = 0;

        return $this->data($u);
    }

    private function revoke(array &$u)
    {
        $u['subToken'] = 'rotated'.$this->next++;

        return $this->data($u);
    }

    private function adapter(array $attrs = []): WgMateAdapter
    {
        $tenant = Tenant::create(['slug' => 'wm'.Str::random(6), 'name' => 'W', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'wgmate', 'name' => 'WM', 'base_url' => 'https://wg.test',
            'token' => self::KEY, 'status' => 'active', 'audience' => 'all',
        ], $attrs));
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $this->assertInstanceOf(WgMateAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => [], 'dataLimitGb' => 10.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'auto', 'note' => 'order 7',
        ], $o));
    }

    private function sent(string $method, string $path): array
    {
        $hit = collect($this->calls)->first(fn ($c) => $c[0] === $method && $c[1] === $path);
        $this->assertNotNull($hit, "no {$method} {$path} was made");

        return $hit[2];
    }

    public function test_the_type_is_token_only_with_a_four_step_wizard(): void
    {
        $this->assertTrue(PanelType::tokenOnly('wgmate'));
        $this->assertSame(4, PanelType::wizardSteps('wgmate'));
        $this->assertSame('https://wg.test', PanelScreen::tidyBaseUrl('wgmate', 'https://wg.test/api/'));
    }

    public function test_health_is_alive_with_the_key_and_not_with_a_wrong_key_or_a_dead_gateway(): void
    {
        $this->assertTrue($this->adapter()->health()->reachable);
        $this->assertFalse($this->adapter(['token' => 'wrong'])->health()->reachable);
        $this->down = true;
        $this->assertFalse($this->adapter()->health()->reachable);
    }

    public function test_the_discovered_location_is_auto(): void
    {
        $locations = $this->adapter()->listLocations();

        $this->assertSame(['auto'], array_map(fn ($l) => $l->ref, $locations));
        $this->assertSame('wireguard', $locations[0]->protocol);
    }

    public function test_create_sends_quota_in_bytes_and_an_iso_expiry_and_reads_the_account_back(): void
    {
        $expiry = CarbonImmutable::now()->addDays(30);
        $r = $this->adapter()->createAccount($this->spec(['expiresAt' => $expiry, 'ipLimit' => 2]));

        $sent = $this->sent('POST', '/api/users');
        $this->assertSame('ali_123', $sent['username']);
        $this->assertSame(10 * self::GB, $sent['quotaBytes']);
        $this->assertSame($expiry->utc()->format('Y-m-d\TH:i:s\Z'), $sent['expiresAt']);
        $this->assertSame(2, $sent['connLimit']);
        $this->assertArrayNotHasKey('serverId', $sent, '«auto» lets the panel place the user');

        $this->assertSame('ali_123', $r->externalId);
        $this->assertSame('https://wg.test/sub/toku1', $r->subscriptionUrl);
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertSame('active', $r->status);
        $this->assertEqualsWithDelta($expiry->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
        $this->assertSame(config('app.timezone'), $r->expiresAt->getTimezone()->getName());
        $this->assertSame(['awg-link://ali_123', 'wireguard://ali_123@1.2.3.4:51820', 'amneziawg://ali_123@1.2.3.4:51821'], $r->configs);
    }

    public function test_a_location_ref_other_than_auto_pins_the_server(): void
    {
        $this->adapter()->createAccount($this->spec(['locationRef' => 'srv-de-1']));

        $this->assertSame('srv-de-1', $this->sent('POST', '/api/users')['serverId']);
    }

    public function test_an_unlimited_account_sends_zero_and_no_end(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['dataLimitGb' => null, 'expiresAt' => null]));

        $sent = $this->sent('POST', '/api/users');
        $this->assertSame(0, $sent['quotaBytes']);
        $this->assertSame('', $sent['expiresAt']);
        $this->assertNull($r->dataLimitGb);
        $this->assertNull($r->expiresAt);
    }

    public function test_a_held_account_sends_hold_days_and_reads_back_as_not_started(): void
    {
        $adapter = $this->adapter();
        $this->assertTrue($adapter->supportsDelayedStart());

        $r = $adapter->createAccount($this->spec(['expiresAt' => null, 'holdDays' => 7]));

        $sent = $this->sent('POST', '/api/users');
        $this->assertSame(7, $sent['holdDays']);
        $this->assertSame('', $sent['expiresAt']);
        $this->assertTrue($r->notStarted);
        $this->assertSame(7, $r->holdDays);
        $this->assertNull($r->expiresAt);
    }

    public function test_a_taken_name_moves_on_and_a_retry_adopts_its_own(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->assertSame('ali_123_2', $adapter->createAccount($this->spec())->externalId);
        $this->assertSame('ali_123', $adapter->createAccount($this->spec(['claim' => fn (string $n) => $n === 'ali_123']))->externalId);
        $this->assertCount(2, $this->users);
    }

    public function test_status_follows_the_panels_words(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $id = array_key_first($this->users);

        $this->users[$id]['status'] = 'disabled';
        $this->users[$id]['disableReason'] = 'user_quota';
        $this->assertSame('limited', $adapter->getAccount('ali_123')->status);

        $this->users[$id]['disableReason'] = 'admin';
        $this->assertSame('disabled', $adapter->getAccount('ali_123')->status);

        $this->users[$id]['status'] = 'expired';
        $this->assertSame('expired', $adapter->getAccount('ali_123')->status);

        $this->users[$id]['status'] = 'active';
        $this->users[$id]['usedBytes'] = 10 * self::GB;
        $this->assertSame('limited', $adapter->getAccount('ali_123')->status);
        $this->assertSame(10 * self::GB, $adapter->getAccount('ali_123')->usedTrafficBytes);
    }

    public function test_extend_patches_the_expiry_in_utc(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $new = CarbonImmutable::now()->addDays(60);

        $r = $adapter->extend('ali_123', $new);

        $this->assertSame(['expiresAt' => $new->utc()->format('Y-m-d\TH:i:s\Z')], $this->sent('PATCH', '/api/users/u1'));
        $this->assertEqualsWithDelta($new->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_add_traffic_raises_the_quota_and_a_quota_disabled_user_is_switched_back_on(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->users['u1']['status'] = 'disabled';
        $this->users['u1']['disableReason'] = 'user_quota';

        $r = $adapter->addTraffic('ali_123', 5);

        $this->assertSame(15 * self::GB, $this->sent('PATCH', '/api/users/u1')['quotaBytes']);
        $this->assertSame(15.0, $r->dataLimitGb);
        $this->assertSame('active', $r->status);
    }

    public function test_a_persons_disable_is_not_undone_by_a_quota_change_and_unlimited_stays_unlimited(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->setEnabled('ali_123', false);

        $this->assertSame(20.0, $adapter->setDataLimit('ali_123', 20)->dataLimitGb);
        $this->assertSame('disabled', $adapter->getAccount('ali_123')->status);

        $adapter->createAccount($this->spec(['label' => 'free', 'dataLimitGb' => null]));
        $this->assertNull($adapter->addTraffic('free', 5)->dataLimitGb);
        $this->assertNull($adapter->setDataLimit('free', null)->dataLimitGb);
    }

    public function test_reset_enable_and_revoke_use_the_action_routes(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->users['u1']['usedBytes'] = 4 * self::GB;

        $this->assertSame(0, $adapter->resetTraffic('ali_123')->usedTrafficBytes);
        $this->assertSame('disabled', $adapter->setEnabled('ali_123', false)->status);
        $this->assertSame('active', $adapter->setEnabled('ali_123', true)->status);

        $before = $adapter->getAccount('ali_123')->subscriptionUrl;
        $this->assertNotSame($before, $adapter->revokeSubscription('ali_123')->subscriptionUrl);
    }

    public function test_delete_removes_the_user_and_a_missing_one_is_success(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $adapter->deleteAccount('ali_123');
        $this->assertSame([], $this->users);

        $adapter->deleteAccount('ali_123');
        $this->assertTrue(true);
    }

    public function test_a_missing_user_is_a_404_failure_and_a_down_panel_is_unreadable_not_missing(): void
    {
        $adapter = $this->adapter();
        try {
            $adapter->getAccount('ghost');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
        $this->assertSame([], $adapter->getAccounts(['ghost']));
        $this->assertSame([], $adapter->unreadable());

        $adapter->createAccount($this->spec());
        $this->down = true;
        $this->assertSame([], $adapter->getAccounts(['ali_123']));
        $this->assertSame(['ali_123'], $adapter->unreadable());
    }

    public function test_a_failed_config_read_does_not_hide_the_account(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->override = fn (Request $r) => str_contains($r->url(), '/links') || str_contains($r->url(), '/subscription')
            ? Http::response('oops', 500) : null;

        $r = $this->adapter()->getAccount('ali_123');
        $this->assertSame('ali_123', $r->externalId);
        $this->assertSame([], $r->configs);
    }

    public function test_it_reports_no_online_list_files_or_refill_cycle(): void
    {
        $adapter = $this->adapter();
        $this->assertSame([], $adapter->listOnline());
        $this->assertSame([], $adapter->configFiles('x'));
        $this->assertSame([], $adapter->supportedResetStrategies());
        $this->assertNull($adapter->getOnlineIpCount('x'));
    }

    public function test_a_web_page_where_the_user_should_be_is_unreadable_never_absent(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        foreach ([
            fn () => Http::response('<html><title>Maintenance</title></html>', 200),
            fn () => Http::response('<html><title>404 Not Found</title></html>', 404),
            fn () => Http::response(['unexpected' => true], 200),
        ] as $page) {
            $this->override = fn (Request $r) => str_contains($r->url(), 'by-username') ? $page() : null;

            try {
                $adapter->getAccount('ali_123');
                $this->fail('expected a failure');
            } catch (PanelRequestFailed $e) {
                $this->assertFalse($e->isNotFound());
            }
            $this->assertSame([], $adapter->getAccounts(['ali_123']));
            $this->assertSame(['ali_123'], $adapter->unreadable());

            // …and a delete must not read it as «already gone» and let the bot forget a live user
            try {
                $adapter->deleteAccount('ali_123');
                $this->fail('a delete that could not look the user up is not a success');
            } catch (PanelRequestFailed) {
            }
        }
        $this->assertArrayHasKey('u1', $this->users);
    }

    public function test_extending_does_not_switch_a_quota_disabled_user_back_on_but_lifting_the_quota_does(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->users['u1']['status'] = 'disabled';
        $this->users['u1']['disableReason'] = 'user_quota';
        $this->users['u1']['usedBytes'] = 10 * self::GB;

        $adapter->extend('ali_123', CarbonImmutable::now()->addDays(60));
        $this->assertNotContains(['POST', '/api/users/u1/enable'], array_map(fn ($c) => [$c[0], $c[1]], $this->calls));

        // a cap still under the usage leaves nothing to use: the panel would only disable it again
        $adapter->setDataLimit('ali_123', 5);
        $this->assertNotContains(['POST', '/api/users/u1/enable'], array_map(fn ($c) => [$c[0], $c[1]], $this->calls));

        $adapter->setDataLimit('ali_123', 20);
        $this->assertContains(['POST', '/api/users/u1/enable'], array_map(fn ($c) => [$c[0], $c[1]], $this->calls));
        $adapter->setDataLimit('ali_123', null);
    }

    public function test_the_expiry_is_read_as_utc_and_handed_back_in_the_app_zone(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        foreach (['2031-03-05T10:30:00Z', '2031-03-05T10:30:00', '2031-03-05T14:00:00+03:30'] as $stamp) {
            $this->users['u1']['expiresAt'] = $stamp;
            $r = $adapter->getAccount('ali_123');
            $this->assertSame(CarbonImmutable::parse('2031-03-05T10:30:00Z')->getTimestamp(), $r->expiresAt->getTimestamp(), $stamp);
            $this->assertSame(config('app.timezone'), $r->expiresAt->getTimezone()->getName());
        }
    }

    public function test_a_fractional_volume_survives_the_trip_in_bytes(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec(['dataLimitGb' => 0.5]));

        $this->assertSame((int) (0.5 * self::GB), $this->sent('POST', '/api/users')['quotaBytes']);
        $this->assertSame(0.5, $r->dataLimitGb);
        $this->assertSame(1.5, $adapter->addTraffic('ali_123', 1)->dataLimitGb);
    }

    public function test_a_panel_with_no_key_stored_is_not_reachable_and_creates_nothing(): void
    {
        $adapter = $this->adapter(['token' => null]);

        $this->assertFalse($adapter->health()->reachable);
        $this->assertSame([], $this->calls);
        $this->expectException(\RuntimeException::class);
        $adapter->createAccount($this->spec());
    }

    public function test_a_gateway_timeout_on_create_is_a_failure_a_retry_can_adopt_from(): void
    {
        $adapter = $this->adapter();
        // the create landed on the panel but the answer was lost…
        $landed = false;
        $this->override = function (Request $r) use (&$landed) {
            if ($r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/api/users') && ! $landed) {
                $landed = true;
                $this->users['u9'] = ['id' => 'u9', 'username' => 'ali_123', 'note' => '', 'quotaBytes' => 10 * self::GB, 'usedBytes' => 0,
                    'expiresAt' => '', 'holdDays' => 0, 'status' => 'active', 'disableReason' => '', 'subToken' => 'toku9', 'connLimit' => 0];

                return Http::response('gateway timeout', 504);
            }

            return null;
        };

        try {
            $adapter->createAccount($this->spec());
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue(WgMateAdapter::mayHaveLanded($e));
        }

        // the retry finds ITS user (claimed by the order) instead of creating a second
        $r = $adapter->createAccount($this->spec(['claim' => fn (string $name, $existing) => true]));
        $this->assertSame('ali_123', $r->externalId);
        $this->assertCount(1, $this->users);
    }

    public function test_a_refused_key_stops_a_bulk_read_at_the_first_answer(): void
    {
        $adapter = $this->adapter(['token' => 'wrong']);

        $this->assertSame([], $adapter->getAccounts(['a', 'b', 'c']));
        $this->assertSame(['a', 'b', 'c'], $adapter->unreadable());
        $this->assertCount(1, Http::recorded());
    }

    public function test_a_bulk_read_asks_for_the_user_record_only_and_a_single_read_still_fetches_the_links(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->createAccount($this->spec(['label' => 'bob']));
        $this->calls = [];

        $bulk = $adapter->getAccounts(['ali_123', 'bob']);

        $this->assertSame(['ali_123', 'bob'], array_keys($bulk));
        $this->assertSame([], $bulk['ali_123']->configs, 'the sync keeps the configs it already stored');
        $this->assertSame('https://wg.test/sub/toku1', $bulk['ali_123']->subscriptionUrl);
        $this->assertSame(10.0, $bulk['ali_123']->dataLimitGb);
        $paths = array_column($this->calls, 1);
        $this->assertSame(['/api/users/by-username/ali_123', '/api/users/by-username/bob'], $paths);

        $this->calls = [];
        $this->assertNotSame([], $adapter->getAccount('ali_123')->configs);
        $this->assertContains('/api/users/u1/links', array_column($this->calls, 1));
        $this->assertContains('/api/users/u1/subscription', array_column($this->calls, 1));
    }

    /** The panel zeroes the counter and leaves the quota switch-off on: a renewed service stayed dead. */
    public function test_a_reset_switches_back_on_a_user_its_quota_switched_off_and_nobody_else(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        foreach (['user_quota' => 'active', 'admin' => 'disabled'] as $reason => $after) {
            $this->users['u1']['status'] = 'disabled';
            $this->users['u1']['disableReason'] = $reason;

            $this->assertSame($after, $adapter->resetTraffic('ali_123')->status, $reason);
        }
    }
}
