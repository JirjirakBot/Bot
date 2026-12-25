<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Panels\Remnawave\RemnawaveAdapter;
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
 * Remnawave — a small simulator of the routes the adapter documents (see RemnawaveAdapter): bearer token,
 * every answer wrapped in {response}, users by uuid, PATCH /api/users with the uuid in the body, the
 * /actions/* routes, internal squads as locations.
 *
 * The fixtures are shaped from third-party SDK sources and the amo-bot driver's behaviour, NOT recorded from a
 * live panel: this adapter has not been verified against a real Remnawave.
 */
class RemnawavePanelTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'rw-token';

    private const BASE = 'https://rw.test';

    private const GB = 1073741824;

    /** @var array<string, array<string,mixed>> uuid => user */
    private array $users = [];

    private int $next = 1;

    /** @var list<array<string,mixed>> */
    private array $squads = [];

    private bool $down = false;

    /** Remnawave 3: a user is a numeric `id`, no uuid, and the update takes that id alone. */
    private bool $v3 = false;

    /** @var (callable(Request): mixed)|null answers first when set */
    private $override = null;

    /** @var list<array{string,string,array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->squads = [
            ['uuid' => 'sq-de', 'name' => 'Germany', 'info' => ['membersCount' => 0, 'inboundsCount' => 2], 'inbounds' => []],
            ['uuid' => 'sq-empty', 'name' => 'Empty', 'info' => ['membersCount' => 0, 'inboundsCount' => 0], 'inbounds' => []],
            ['uuid' => 'sq-fr', 'name' => 'France', 'info' => ['membersCount' => 0, 'inboundsCount' => 1], 'inbounds' => []],
        ];
        Http::fake(fn (Request $r) => $this->panelAnswers($r));
    }

    private function wrap(mixed $payload, int $status = 200)
    {
        return Http::response(['response' => $payload], $status);
    }

    private function panelAnswers(Request $r)
    {
        if ($this->override !== null && ($answer = ($this->override)($r)) !== null) {
            return $answer;
        }
        if ($this->down) {
            return Http::response('bad gateway', 502);
        }
        if (($r->header('Authorization')[0] ?? '') !== 'Bearer '.self::TOKEN) {
            return Http::response(['message' => 'Unauthorized'], 401);
        }
        $path = parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $method = $r->method();
        $body = $r->data();
        $this->calls[] = [$method, $path, $body];

        if ($path === '/api/internal-squads') {
            return $this->wrap(['total' => count($this->squads), 'internalSquads' => $this->squads]);
        }
        if ($path === '/api/users' && $method === 'GET') {
            $rows = array_values($this->users);
            $size = (int) ($q['size'] ?? 25);
            $start = (int) ($q['start'] ?? 0);

            return $this->wrap(['users' => array_slice($rows, $start, $size), 'total' => count($rows)]);
        }
        if ($path === '/api/users' && $method === 'POST') {
            foreach ($this->users as $u) {
                if ($u['username'] === $body['username']) {
                    return Http::response(['message' => 'User username already exists', 'errorCode' => 'A019'], 400);
                }
            }
            $uuid = $this->v3 ? (string) $this->next++ : 'u-'.$this->next++;
            $this->users[$uuid] = $this->shape($uuid, $body);
            if ($this->v3) {
                unset($this->users[$uuid]['uuid']);
                $this->users[$uuid]['id'] = (int) $uuid;
            }

            return $this->wrap($this->users[$uuid], 201);
        }
        if ($path === '/api/users' && $method === 'PATCH') {
            if ($this->v3 && ! is_int($body['id'] ?? null) && ! isset($body['username'])) {
                return Http::response(['message' => 'At least one of username, id must be provided'], 400);
            }
            if (isset($body['expireAt']) && strtotime($body['expireAt']) <= time()) {
                return Http::response(['message' => 'Expiration date cannot be in the past'], 400);
            }
            $uuid = (string) ($body[$this->v3 ? 'id' : 'uuid'] ?? '');
            if (! isset($this->users[$uuid])) {
                return Http::response(['message' => 'User not found', 'errorCode' => 'A025'], 404);
            }
            foreach ($body as $k => $v) {
                if ($k !== 'uuid') {
                    $this->users[$uuid][$k] = $v;
                }
            }

            return $this->wrap($this->users[$uuid]);
        }
        if (preg_match('#^/api/users/by-username/(.+)$#', $path, $m)) {
            foreach ($this->users as $u) {
                if ($u['username'] === urldecode($m[1])) {
                    return $this->wrap($u);
                }
            }

            return Http::response(['message' => 'User not found', 'errorCode' => 'A063'], 404);
        }
        if (preg_match('#^/api/users/([\w-]+)(?:/actions/([\w-]+))?$#', $path, $m)) {
            $uuid = $m[1];
            if (! isset($this->users[$uuid])) {
                return Http::response(['message' => 'User not found', 'errorCode' => 'A025'], 404);
            }
            $u = &$this->users[$uuid];
            $action = $m[2] ?? '';
            if ($method === 'GET') {
                return $this->wrap($u);
            }
            if ($method === 'DELETE') {
                unset($this->users[$uuid]);

                return $this->wrap(['isDeleted' => true]);
            }
            if (($action === 'disable' && $u['status'] === 'DISABLED') || ($action === 'enable' && $u['status'] === 'ACTIVE')) {
                return Http::response(['message' => 'User already '.$action.'d', 'errorCode' => $action === 'enable' ? 'A030' : 'A029'], 400);
            }
            if ($action === 'disable') {
                $u['status'] = 'DISABLED';
            } elseif ($action === 'enable') {
                $u['status'] = 'ACTIVE';
            } elseif ($action === 'reset-traffic') {
                $u['userTraffic']['usedTrafficBytes'] = 0;
                if ($u['status'] === 'LIMITED') {
                    $u['status'] = 'ACTIVE';
                }
            } elseif ($action === 'revoke') {
                $u['shortUuid'] = 'rotated'.$this->next++;
                $u['subscriptionUrl'] = 'https://sub.rw.test/sub/'.$u['shortUuid'];
            } else {
                return Http::response(['message' => 'Cannot '.$method.' '.$path], 404);
            }

            return $this->wrap($u);
        }

        return Http::response(['message' => 'Cannot '.$method.' '.$path], 404);
    }

    /** @return array<string,mixed> */
    private function shape(string $uuid, array $body): array
    {
        return array_merge([
            'uuid' => $uuid, 'shortUuid' => 'short'.$uuid, 'status' => 'ACTIVE', 'trafficLimitBytes' => 0,
            'trafficLimitStrategy' => 'NO_RESET', 'hwidDeviceLimit' => 0, 'description' => '',
            'userTraffic' => ['usedTrafficBytes' => 0, 'onlineAt' => null],
        ], $body, [
            'subscriptionUrl' => 'https://sub.rw.test/sub/short'.$uuid,
            'activeInternalSquads' => array_map(fn ($id) => ['uuid' => $id, 'name' => $id], $body['activeInternalSquads'] ?? []),
        ]);
    }

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create(['slug' => 'rw'.Str::random(6), 'name' => 'R', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'remnawave', 'name' => 'RW',
            'base_url' => self::BASE, 'token' => self::TOKEN, 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(array $attrs = []): RemnawaveAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel($attrs));
        $this->assertInstanceOf(RemnawaveAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => ['vless'], 'dataLimitGb' => 50.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'sq-de', 'note' => 'خرید از ربات',
        ], $o));
    }

    private function sent(string $method, string $path): array
    {
        $hit = collect($this->calls)->first(fn ($c) => $c[0] === $method && $c[1] === $path);
        $this->assertNotNull($hit, "no {$method} {$path} was made");

        return $hit[2];
    }

    // ── health & locations ──────────────────────────────────────────────

    public function test_health_is_reachable_with_the_token_and_not_with_a_bad_token_or_a_dead_gateway(): void
    {
        $this->assertTrue($this->adapter()->health()->reachable);
        $this->assertFalse($this->adapter(['token' => 'wrong'])->health()->reachable);

        $this->down = true;
        $down = $this->adapter()->health();
        $this->assertFalse($down->reachable);
        $this->assertNotNull($down->error);
    }

    public function test_internal_squads_are_the_locations_and_one_without_an_inbound_is_not_offered(): void
    {
        $locations = $this->adapter()->listLocations();

        $this->assertSame(['sq-de', 'sq-fr'], array_map(fn ($l) => $l->ref, $locations));
        $this->assertSame('Germany', $locations[0]->name);
    }

    public function test_a_plain_http_address_sends_the_forwarding_headers_the_panel_insists_on(): void
    {
        $seen = null;
        $this->override = function (Request $r) use (&$seen) {
            $seen = $r;

            return null;
        };

        $this->adapter(['base_url' => 'http://10.0.0.5:3000'])->health();

        $this->assertSame('https', $seen->header('X-Forwarded-Proto')[0] ?? null);
        $this->assertNotEmpty($seen->header('X-Forwarded-For'));
    }

    // ── create / get ────────────────────────────────────────────────────

    public function test_create_puts_the_user_on_its_squad_with_limits_and_returns_the_sub_link(): void
    {
        $result = $this->adapter()->createAccount($this->spec());

        $this->assertSame('u-1', $result->externalId, 'the external id is the panel uuid');
        $this->assertSame('https://sub.rw.test/sub/shortu-1', $result->subscriptionUrl);
        $this->assertSame(50.0, $result->dataLimitGb);
        $this->assertSame('active', $result->status);
        $this->assertSame(['sq-de'], $result->locationRefs);
        $this->assertNotNull($result->expiresAt);

        $sent = $this->sent('POST', '/api/users');
        $this->assertSame('ali_123', $sent['username']);
        $this->assertSame(50 * self::GB, $sent['trafficLimitBytes']);
        $this->assertSame(['sq-de'], $sent['activeInternalSquads']);
        $this->assertSame('NO_RESET', $sent['trafficLimitStrategy']);
    }

    public function test_an_unlimited_account_without_an_end_is_sent_as_zero_and_a_far_date_and_read_back_as_none(): void
    {
        $result = $this->adapter()->createAccount($this->spec(['dataLimitGb' => null, 'expiresAt' => null, 'locationRef' => null]));

        $this->assertNull($result->dataLimitGb);
        $this->assertNull($result->expiresAt, 'the 2099 stand-in reads as never');
        $this->assertSame(0, $this->sent('POST', '/api/users')['trafficLimitBytes']);
        $this->assertSame(['sq-de', 'sq-fr'], $this->sent('POST', '/api/users')['activeInternalSquads'], 'no location = every squad that serves something');
    }

    public function test_a_label_the_panel_would_refuse_is_made_a_valid_username(): void
    {
        $this->adapter()->createAccount($this->spec(['label' => 'علی ✓ x']));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{3,36}$/', $this->sent('POST', '/api/users')['username']);
    }

    public function test_a_name_taken_by_a_stranger_gets_the_next_free_name_and_a_retry_adopts_its_own(): void
    {
        $adapter = $this->adapter();
        $stranger = $adapter->createAccount($this->spec());
        $this->assertSame('u-1', $stranger->externalId);

        $second = $adapter->createAccount($this->spec());
        $this->assertNotSame('u-1', $second->externalId);
        $this->assertSame('ali_123_2', $this->users[$second->externalId]['username']);

        $mine = $adapter->createAccount($this->spec(['claim' => fn (string $name, $existing) => $existing->externalId === 'u-1']));
        $this->assertSame('u-1', $mine->externalId, 'a retry of the same order reuses its own user');
        $this->assertCount(2, $this->users);
    }

    public function test_the_reset_strategy_maps_to_the_panels_cycle_and_year_is_not_offered(): void
    {
        $adapter = $this->adapter();
        $this->assertSame(['day', 'week', 'month'], $adapter->supportedResetStrategies());

        $adapter->createAccount($this->spec(['resetStrategy' => 'month']));
        $this->assertSame('MONTH', $this->sent('POST', '/api/users')['trafficLimitStrategy']);

        $id = array_key_first($this->users);
        $adapter->setResetStrategy($id, 'week');
        $this->assertSame('WEEK', $this->users[$id]['trafficLimitStrategy']);
        $adapter->setResetStrategy($id, null);
        $this->assertSame('NO_RESET', $this->users[$id]['trafficLimitStrategy']);
        $adapter->setResetStrategy($id, 'year');
        $this->assertSame('NO_RESET', $this->users[$id]['trafficLimitStrategy'], 'an unsupported cycle changes nothing');
    }

    public function test_status_follows_the_panels_words_and_usage_is_read_from_user_traffic(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->users[$id]['userTraffic']['usedTrafficBytes'] = 5 * self::GB;
        foreach (['ACTIVE' => 'active', 'LIMITED' => 'limited', 'EXPIRED' => 'expired', 'DISABLED' => 'disabled'] as $panel => $ours) {
            $this->users[$id]['status'] = $panel;
            $r = $adapter->getAccount($id);
            $this->assertSame($ours, $r->status);
            $this->assertSame(5 * self::GB, $r->usedTrafficBytes);
        }
    }

    public function test_it_advertises_no_delayed_start_and_no_ip_cap(): void
    {
        $adapter = $this->adapter();
        $this->assertFalse($adapter->supportsDelayedStart());
        $this->assertNotContains('remnawave', Panel::ipLimitTypes());
    }

    // ── changes ─────────────────────────────────────────────────────────

    public function test_extend_sets_the_new_expiry_and_revives_an_expired_user(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->users[$id]['status'] = 'EXPIRED';

        $to = CarbonImmutable::now()->addDays(60);
        $r = $adapter->extend($id, $to);

        $this->assertSame('active', $r->status);
        $this->assertEqualsWithDelta($to->getTimestamp(), $r->expiresAt->getTimestamp(), 2);
    }

    public function test_add_traffic_raises_the_cap_revives_a_limited_user_and_leaves_unlimited_alone(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 10.0]))->externalId;
        $this->users[$id]['status'] = 'LIMITED';
        $this->users[$id]['userTraffic']['usedTrafficBytes'] = 10 * self::GB;

        $r = $adapter->addTraffic($id, 5);
        $this->assertSame(15.0, $r->dataLimitGb);
        $this->assertSame('active', $r->status);

        $free = $adapter->createAccount($this->spec(['label' => 'free_1', 'dataLimitGb' => null]))->externalId;
        $this->assertNull($adapter->addTraffic($free, 5)->dataLimitGb);
    }

    public function test_set_data_limit_is_absolute_and_a_person_s_disable_is_not_undone(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertSame(20.0, $adapter->setDataLimit($id, 20.0)->dataLimitGb);
        $this->assertNull($adapter->setDataLimit($id, null)->dataLimitGb);

        $adapter->setEnabled($id, false);
        $adapter->setDataLimit($id, 99.0);
        $this->assertSame('disabled', $adapter->getAccount($id)->status);
    }

    public function test_reset_traffic_zeroes_usage_and_enable_toggles(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->users[$id]['userTraffic']['usedTrafficBytes'] = 3 * self::GB;

        $this->assertSame(0, $adapter->resetTraffic($id)->usedTrafficBytes);
        $this->assertSame('disabled', $adapter->setEnabled($id, false)->status);
        $this->assertSame('active', $adapter->setEnabled($id, true)->status);
    }

    public function test_revoke_rotates_the_subscription_link(): void
    {
        $adapter = $this->adapter();
        $first = $adapter->createAccount($this->spec());

        $after = $adapter->revokeSubscription($first->externalId);

        $this->assertNotSame($first->subscriptionUrl, $after->subscriptionUrl);
        $this->assertStringContainsString('rotated', (string) $after->subscriptionUrl);
    }

    public function test_delete_removes_the_user_and_a_missing_one_is_success(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $adapter->deleteAccount($id);
        $this->assertArrayNotHasKey($id, $this->users);
        $adapter->deleteAccount($id);
        $this->addToAssertionCount(1);
    }

    public function test_a_delete_the_panel_refuses_is_an_error(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->override = fn (Request $r) => $r->method() === 'DELETE' ? Http::response(['message' => 'Forbidden'], 403) : null;

        $this->expectException(PanelRequestFailed::class);
        $adapter->deleteAccount($id);
    }

    public function test_a_huge_html_error_page_is_cut_before_it_reaches_the_exception(): void
    {
        $page = '<html><body>'.str_repeat('<p>upstream connect error or disconnect/reset before headers</p>', 400).'<i>TAIL-MARKER</i></body></html>';
        $this->override = fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/api/users/') ? Http::response($page, 502) : null;

        try {
            $this->adapter()->getAccount('any-uuid');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertStringContainsString('HTTP 502', $e->getMessage());
            $this->assertStringContainsString('upstream connect error', $e->getMessage(), 'the start still names the problem');
            $this->assertStringNotContainsString('TAIL-MARKER', $e->getMessage());
            $this->assertLessThan(500, mb_strlen($e->getMessage()));
        }
    }

    public function test_a_missing_user_is_a_404_failure_the_sweep_can_recognise(): void
    {
        try {
            $this->adapter()->getAccount('nope');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
    }

    // ── bulk, online, unsupported ───────────────────────────────────────

    public function test_a_bulk_read_pages_the_list_for_many_ids_and_omits_the_ones_the_panel_lacks(): void
    {
        $adapter = $this->adapter();
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $adapter->createAccount($this->spec(['label' => 'bulk_'.$i]))->externalId;
        }

        $out = $adapter->getAccounts([...$ids, 'ghost']);

        $this->assertCount(12, $out);
        $this->assertArrayNotHasKey('ghost', $out);
        $this->assertSame('active', $out[$ids[0]]->status);
    }

    public function test_a_down_panel_makes_a_bulk_read_unreadable_not_missing(): void
    {
        $adapter = $this->adapter();
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $adapter->createAccount($this->spec(['label' => 'dn_'.$i]))->externalId;
        }

        $this->down = true;
        $out = $adapter->getAccounts($ids);

        $this->assertSame([], $out);
        $this->assertNotSame([], $adapter->unreadable(), 'what could not be read is reported as unreadable, never as vanished');
    }

    public function test_online_lists_users_seen_within_the_window(): void
    {
        $adapter = $this->adapter();
        $a = $adapter->createAccount($this->spec(['label' => 'on_a']))->externalId;
        $b = $adapter->createAccount($this->spec(['label' => 'on_b']))->externalId;
        $this->users[$a]['userTraffic']['onlineAt'] = now()->subSeconds(10)->utc()->toIso8601String();
        $this->users[$b]['userTraffic']['onlineAt'] = now()->subHour()->utc()->toIso8601String();

        $this->assertSame([$a], $adapter->listOnline());
        $this->assertTrue($this->panel()->reportsOnlineStatus());
    }

    public function test_files_and_ip_counts_are_not_offered(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertSame([], $adapter->configFiles($id));
        $this->assertNull($adapter->getOnlineIpCount($id));
    }

    // ── registration & wizard ───────────────────────────────────────────

    public function test_the_type_is_registered_as_token_only(): void
    {
        $this->assertTrue(PanelType::supported('remnawave'));
        $this->assertTrue(PanelType::tokenOnly('remnawave'));
        $this->assertFalse(PanelType::needsLogin('remnawave'));
        $this->assertSame(4, PanelType::wizardSteps('remnawave'));
    }

    public function test_the_wizard_asks_name_url_token_and_probes_before_saving(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'slug' => 'rwshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RW', 'bot_username' => 'rwbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $this->botTap($tenant, 'paneltype:remnawave');
        $this->botType($tenant, 'رم‌ناوه');
        $this->botType($tenant, self::BASE.'/');
        $this->assertSame('paneltoken', BotUser::where('telegram_id', 900)->first()->meta['awaiting']);

        $this->botType($tenant, 'wrong-token');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first(), 'a dead token is refused before it is stored');

        $this->botTap($tenant, 'paneltype:remnawave');
        $this->botType($tenant, 'رم‌ناوه');
        $this->botType($tenant, self::BASE);
        $this->botType($tenant, self::TOKEN);

        $panel = Panel::where('tenant_id', $tenant->id)->sole();
        $this->assertSame('remnawave', $panel->type);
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
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));
    }

    // ── Remnawave 3 ─────────────────────────────────────────────────────

    /** Every renewal and top-up failed there: the update no longer knows a uuid. */
    public function test_a_remnawave_3_user_is_changed_by_its_numeric_id(): void
    {
        $this->v3 = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 10.0]))->externalId;
        $this->assertSame('1', $id);

        $to = CarbonImmutable::now()->addDays(60);
        $this->assertEqualsWithDelta($to->getTimestamp(), $adapter->extend($id, $to)->expiresAt->getTimestamp(), 2);
        $this->assertSame(15.0, $adapter->addTraffic($id, 5)->dataLimitGb);
        $this->assertSame(1, $this->sent('PATCH', '/api/users')['id']);
        $this->assertArrayNotHasKey('uuid', $this->sent('PATCH', '/api/users'));
    }

    public function test_a_switch_already_where_it_was_asked_to_be_is_not_a_failure(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertSame('active', $adapter->setEnabled($id, true)->status);
        $adapter->setEnabled($id, false);
        $this->assertSame('disabled', $adapter->setEnabled($id, false)->status);
    }

    public function test_a_date_that_has_passed_ends_the_service_instead_of_being_refused(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertLessThan(90, abs($adapter->extend($id, CarbonImmutable::now()->subDays(3))->expiresAt->getTimestamp() - time()));
    }
}
