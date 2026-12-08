<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\SyncPanelServicesJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Services\PanelServiceSync;
use App\Support\ClientGroup;
use App\Support\InboundMode;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «یک اینباند جدید ساختم و روی پلن تیک زدم، ولی به کلاینت‌های قبلی اضافه نشد» — and the shop
 * that reported it sells volume and unlimited services from one 3x-ui admin account, so the panel's
 * own UI could not pick out which clients should get it.
 *
 * Built on the shape of that shop: one 3x-ui, inbounds A/B/Data plus a new «Iran» (18), a volume
 * plan that ticks Iran and an unlimited plan that does not.
 */
class PanelServiceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7171;

    private static int $updateId = 9100;

    private Tenant $tenant;

    private Panel $panel;

    private Plan $volume;

    private Plan $unlimited;

    private BotUser $buyer;

    private Nutgram $bot;

    /** @var array<string, array{inboundIds: list<int>, group: string}> what the fake panel holds */
    private array $clients = [];

    /** @var list<array{url:string, body:array<string,mixed>}> */
    private array $writes = [];

    private bool $bulkRoutes = true;

    /** Override for the `clients/list` obj — a string, null… what a broken or empty panel answers. */
    private mixed $listPayload = 'real';

    /** `success: false` on the bulk routes, with this message. */
    private ?string $bulkRefusal = null;

    /** Per-email errors the bulk routes report alongside success. */
    private array $bulkErrors = [];

    private bool $groupsRoute = true;

    /** @var array<string, int> calls per route */
    private array $calls = [];

    /** @var array<string, Nutgram> the fake bot each tenant token sent through */
    private array $bots = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'road'.random_int(1000, 9999), 'name' => 'Road', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TEST',
            'branding' => ['name' => 'Road', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'اشتراک VIP',
            'base_url' => 'https://panel.test:2053/x', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);
        InboundMode::save($this->panel, InboundMode::PLAN);
        $this->panel->refresh();

        $locs = [];
        foreach ([[4, 'A'], [5, 'B'], [6, 'Data'], [18, 'Iran']] as $i => [$ref, $name]) {
            $locs[$ref] = Location::create([
                'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => $name,
                'external_ref' => (string) $ref, 'protocol' => 'vless', 'sale_enabled' => true, 'sort_order' => $i,
            ]);
        }

        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $plan = fn (string $name, ?int $gb) => Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->volume = $plan('۲۵ گیگ', 25);
        $this->unlimited = $plan('نامحدود', null);
        $this->volume->locations()->sync(array_fill_keys([$locs[4]->id, $locs[5]->id, $locs[18]->id], ['price_delta' => 0]));
        $this->unlimited->locations()->sync(array_fill_keys([$locs[4]->id, $locs[5]->id], ['price_delta' => 0]));

        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'Ali']);

        $this->fakePanel();

        BotFactory::fakeUsing(fn (string $token) => $this->bots[$token] = Nutgram::fake());
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** Everything the shop's bot sent, decoded — what the admin was told. */
    private function sentToAdmin(): string
    {
        $out = '';
        foreach (($this->bots[$this->tenant->bot_token] ?? null)?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out .= urldecode((string) $r['request']->getBody())."\n";
            }
        }

        return $out;
    }

    private function fakePanel(): void
    {
        Http::fake(function ($request) {
            $url = (string) $request->url();
            $body = $request->data();

            if (str_contains($url, '/panel/api/clients/list')) {
                if ($this->listPayload !== 'real') {
                    return Http::response(['success' => true, 'obj' => $this->listPayload]);
                }
                $rows = [];
                foreach ($this->clients as $email => $c) {
                    $rows[] = ['email' => $email, 'inboundIds' => $c['inboundIds'], 'group' => $c['group']];
                }

                return Http::response(['success' => true, 'obj' => $rows]);
            }
            if (preg_match('#/clients/(bulkAttach|bulkDetach|groups/bulkAdd)$#', $url, $m)) {
                $this->calls[$m[1]] = ($this->calls[$m[1]] ?? 0) + 1;
                if (! $this->bulkRoutes || ($m[1] === 'groups/bulkAdd' && ! $this->groupsRoute)) {
                    return Http::response('404 page not found', 404);
                }
                if ($this->bulkRefusal !== null) {
                    return Http::response(['success' => false, 'msg' => $this->bulkRefusal]);
                }
                $this->writes[] = ['url' => $m[1], 'body' => $body];
                $done = [];
                foreach ($body['emails'] as $email) {
                    if (! isset($this->clients[$email])) {
                        continue;
                    }
                    $done[] = $email;
                    if ($m[1] === 'groups/bulkAdd') {
                        $this->clients[$email]['group'] = $body['group'];
                    } elseif ($m[1] === 'bulkAttach') {
                        $this->clients[$email]['inboundIds'] = array_values(array_unique([...$this->clients[$email]['inboundIds'], ...$body['inboundIds']]));
                    } else {
                        $this->clients[$email]['inboundIds'] = array_values(array_diff($this->clients[$email]['inboundIds'], $body['inboundIds']));
                    }
                }

                return Http::response(['success' => true, 'obj' => $m[1] === 'groups/bulkAdd'
                    ? count($done)
                    : [($m[1] === 'bulkAttach' ? 'attached' : 'detached') => $done, 'skipped' => [], 'errors' => $this->bulkErrors]]);
            }
            if (preg_match('#/clients/([^/]+)/(attach|detach)$#', $url, $m)) {
                $this->writes[] = ['url' => 'single-'.$m[2], 'body' => ['email' => urldecode($m[1])] + $body];
                $email = urldecode($m[1]);
                $this->clients[$email]['inboundIds'] = array_values(array_unique([...$this->clients[$email]['inboundIds'], ...$body['inboundIds']]));

                return Http::response(['success' => true]);
            }
            if (str_contains($url, '/clients/links/')) {
                $email = urldecode((string) preg_replace('#.*/clients/links/#', '', $url));

                return Http::response(['success' => true, 'obj' => array_map(
                    fn (int $id) => "vless://{$email}@in{$id}",
                    $this->clients[$email]['inboundIds'] ?? [],
                )]);
            }
            if (str_contains($url, '/clients/get/')) {
                $email = urldecode((string) preg_replace('#.*/clients/get/#', '', $url));

                return Http::response(['success' => true, 'obj' => [
                    'client' => ['email' => $email, 'enable' => true, 'totalGB' => 0, 'expiryTime' => 0, 'subId' => 's'],
                    'inboundIds' => $this->clients[$email]['inboundIds'] ?? [],
                ]]);
            }
            if (str_contains($url, '/clients/add')) {
                $this->writes[] = ['url' => 'add', 'body' => $body];

                return Http::response(['success' => true]);
            }

            return Http::response(['success' => true, 'obj' => []]);
        });
    }

    /**
     * A service on the panel, bought on `$bought` — and renewed onto `$renewedOnto` when given.
     *
     * @param  list<int>  $inbounds
     */
    private function service(string $email, Plan $bought, array $inbounds, ?Plan $renewedOnto = null, array $meta = [], bool $onPanel = true, string $group = ''): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $bought->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => $email, 'status' => 'active',
            'location_refs' => array_map('strval', $inbounds), 'meta' => $meta, 'configs' => ['vless://old'],
        ]);
        if ($renewedOnto) {
            Order::create([
                'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $renewedOnto->id,
                'type' => 'renew', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
            ]);
        }
        if ($onPanel) {
            $this->clients[$email] = ['inboundIds' => $inbounds, 'group' => $group];
        }

        return $account;
    }

    private function sync(): PanelServiceSync
    {
        return app(PanelServiceSync::class);
    }

    // ── locations ────────────────────────────────────────────────────────

    public function test_the_new_location_goes_to_the_volume_services_and_not_the_unlimited_ones(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->service('vol_2', $this->volume, [4, 5, 18]);
        $this->service('unl_1', $this->unlimited, [4, 5]);

        $preview = $this->sync()->preview($this->panel);

        $this->assertSame(['18' => ['vol_1']], $preview['add']);
        $this->assertSame([], $preview['remove']);
        $this->assertSame(3, $preview['checked']);
        $this->assertSame([], $this->writes, 'a preview must not write to the panel');
    }

    public function test_apply_attaches_with_bulk_attach_records_refs_and_refreshes_configs(): void
    {
        $vol = $this->service('vol_1', $this->volume, [4, 5]);
        $this->service('unl_1', $this->unlimited, [4, 5]);

        $result = $this->sync()->apply($this->panel);

        $attach = collect($this->writes)->where('url', 'bulkAttach')->values();
        $this->assertCount(1, $attach);
        $this->assertSame(['vol_1'], $attach[0]['body']['emails']);
        $this->assertSame([18], $attach[0]['body']['inboundIds']);
        $this->assertSame(1, $result['added']);
        $this->assertSame([4, 5], $this->clients['unl_1']['inboundIds']);

        $vol->refresh();
        $this->assertSame(['4', '5', '18'], $vol->location_refs);
        $this->assertContains('vless://vol_1@in18', $vol->configs);
        $this->assertSame(1, $result['refreshed']);
    }

    public function test_a_renewal_onto_another_plan_is_judged_by_the_plan_it_is_on_now(): void
    {
        $this->service('moved_up', $this->unlimited, [4, 5], renewedOnto: $this->volume);
        $this->service('moved_down', $this->volume, [4, 5], renewedOnto: $this->unlimited);

        $preview = $this->sync()->preview($this->panel);

        $this->assertSame(['18' => ['moved_up']], $preview['add']);
    }

    public function test_trials_strangers_and_plans_without_ticks_here_are_left_alone(): void
    {
        $elsewhere = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->volume->category_id, 'name' => 'other',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 1, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->service('trial_1', $this->volume, [4], meta: ['trial' => true]);
        $this->service('gone_1', $this->volume, [4], onPanel: false);
        $this->service('no_tick', $elsewhere, [4]);

        $preview = $this->sync()->preview($this->panel);

        $this->assertSame([], $preview['add'], 'a plan with no tick here must NOT be widened to the panel set');
        $this->assertSame(1, $preview['skipped']['trial']);
        $this->assertSame(1, $preview['skipped']['not_on_panel']);
        $this->assertSame(1, $preview['skipped']['no_ticks']);
    }

    public function test_removal_happens_only_on_a_full_pass_and_never_for_a_paused_tick(): void
    {
        $this->service('extra', $this->volume, [4, 5, 6, 18]);
        // «B» stays ticked on the plan but its sale is paused: customers on it keep it.
        Location::where('panel_id', $this->panel->id)->where('external_ref', '5')->update(['sale_enabled' => false]);

        $preview = $this->sync()->preview($this->panel);
        $this->assertSame(['6' => ['extra']], $preview['remove']);

        $this->sync()->apply($this->panel);
        $this->assertSame([4, 5, 6, 18], $this->clients['extra']['inboundIds'], 'the add-only pass must not detach');

        $this->sync()->apply($this->panel, detach: true);
        $this->assertSame([4, 5, 18], $this->clients['extra']['inboundIds']);
    }

    public function test_the_all_locations_mode_never_offers_removal(): void
    {
        InboundMode::save($this->panel, InboundMode::ALL);
        Location::where('panel_id', $this->panel->id)->where('external_ref', '6')->update(['sale_enabled' => false]);
        $this->service('everyone', $this->unlimited, [4, 6]);

        $preview = $this->sync()->preview($this->panel->fresh());

        $this->assertSame(['5' => ['everyone'], '18' => ['everyone']], $preview['add']);
        $this->assertSame([], $preview['remove']);
    }

    public function test_a_panel_without_bulk_attach_falls_back_to_one_client_at_a_time(): void
    {
        $this->bulkRoutes = false;
        $this->service('vol_1', $this->volume, [4, 5]);

        $result = $this->sync()->apply($this->panel);

        $this->assertSame(1, $result['added']);
        $this->assertSame('single-attach', collect($this->writes)->last()['url']);
        $this->assertSame([4, 5, 18], $this->clients['vol_1']['inboundIds']);
    }

    /**
     * «📌 لوکیشن ثابت» and «👤 مثل کاربر الگو» place the NEXT services — the seller's words were «سرویس
     * های بعدی رو بسازه». A changed pick reaching the services already sold would re-home every
     * customer on the panel, so neither mode is a sync mode, on a panel that could attach.
     */
    public function test_the_sellers_own_placement_never_moves_services_already_sold(): void
    {
        $this->service('vol_1', $this->volume, [4]);
        $this->assertTrue(PanelServiceSync::locationsSupported($this->panel->fresh()), 'PLAN, on a 3x-ui that attaches');

        $iran = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->value('id');
        InboundMode::setFixed($this->panel, [(int) $iran]);
        $this->assertTrue(InboundMode::save($this->panel, InboundMode::FIXED));
        $this->assertFalse(PanelServiceSync::locationsSupported($this->panel->fresh()));
        $this->assertSame([], $this->sync()->preview($this->panel->fresh())['add']);

        InboundMode::setTemplate($this->panel, 'tpl');
        $this->assertTrue(InboundMode::save($this->panel, InboundMode::TEMPLATE));
        $this->assertFalse(PanelServiceSync::locationsSupported($this->panel->fresh()));
    }

    public function test_the_one_location_mode_has_nothing_to_sync_but_the_group(): void
    {
        InboundMode::save($this->panel, InboundMode::ONE);
        $this->service('vol_1', $this->volume, [4]);

        $this->assertFalse(PanelServiceSync::locationsSupported($this->panel->fresh()));
        $this->assertTrue(PanelServiceSync::available($this->panel->fresh()));
        $this->assertSame([], $this->sync()->preview($this->panel->fresh())['add']);
    }

    // ── client groups ────────────────────────────────────────────────────

    public function test_new_clients_are_created_in_the_servers_group(): void
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel);
        $adapter->createAccount(new AccountSpec(
            label: 'fresh_1', protocols: ['vless'], dataLimitGb: 10, expiresAt: now()->addDays(30), locationRef: '4',
        ));

        $add = collect($this->writes)->firstWhere('url', 'add');
        $this->assertSame('اشتراک VIP', $add['body']['client']['group']);
    }

    public function test_a_switched_off_group_is_not_sent(): void
    {
        $this->panel->update(['meta' => ClientGroup::metaAfter($this->panel, false)]);
        app(PanelAdapterFactory::class)->make($this->panel->fresh())->createAccount(new AccountSpec(
            label: 'fresh_2', protocols: ['vless'], dataLimitGb: 10, expiresAt: now()->addDays(30), locationRef: '4',
        ));

        $add = collect($this->writes)->firstWhere('url', 'add');
        $this->assertArrayNotHasKey('group', $add['body']['client']);
    }

    public function test_old_clients_are_grouped_but_a_group_set_by_hand_is_kept(): void
    {
        $this->service('bare', $this->volume, [4, 5, 18]);
        $this->service('mine', $this->volume, [4, 5, 18], group: 'اشتراک VIP');
        $this->service('hand', $this->volume, [4, 5, 18], group: 'family');

        $preview = $this->sync()->preview($this->panel);
        $this->assertSame(['bare'], $preview['group']['assign']);
        $this->assertSame(1, $preview['group']['foreign']);
        $this->assertSame(1, $preview['group']['done']);

        $result = $this->sync()->apply($this->panel);
        $this->assertSame(1, $result['grouped']);
        $this->assertSame('اشتراک VIP', $this->clients['bare']['group']);
        $this->assertSame('family', $this->clients['hand']['group']);
    }

    public function test_a_renamed_server_moves_its_clients_off_the_old_name(): void
    {
        $this->service('old_name', $this->volume, [4, 5, 18], group: 'اشتراک VIP');
        $this->panel->update(['name' => 'حجمی']);
        $panel = $this->panel->fresh();

        $this->assertSame('حجمی', ClientGroup::nameFor($panel));
        $this->assertSame(['اشتراک VIP'], ClientGroup::previous($panel));

        $this->sync()->apply($panel);
        $this->assertSame('حجمی', $this->clients['old_name']['group']);
    }

    // ── triggers ─────────────────────────────────────────────────────────

    public function test_a_tick_queues_one_delayed_add_only_pass(): void
    {
        Queue::fake();

        $this->assertTrue(PanelServiceSync::schedule($this->panel, self::ADMIN));
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO
            && $job->panelId === $this->panel->id && $job->delay !== null);

        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO => false])]);
        $this->assertFalse(PanelServiceSync::schedule($this->panel->fresh(), self::ADMIN));
    }

    public function test_a_burst_of_ticks_queues_one_pass_but_a_button_tap_is_never_swallowed(): void
    {
        Queue::fake();

        PanelServiceSync::schedule($this->panel, self::ADMIN);
        PanelServiceSync::schedule($this->panel, self::ADMIN);
        PanelServiceSync::schedule($this->panel, self::ADMIN);
        SyncPanelServicesJob::dispatch($this->panel->id, SyncPanelServicesJob::ADD, self::ADMIN);

        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO);
        Queue::assertPushed(SyncPanelServicesJob::class, 2);
    }

    public function test_ticking_a_location_on_the_plan_screen_schedules_the_pass(): void
    {
        Queue::fake();
        $data = Location::where('panel_id', $this->panel->id)->where('external_ref', '6')->value('id');

        $this->tap("planloctog:{$this->unlimited->id}:{$data}");

        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO);
    }

    public function test_unticking_does_not_schedule_anything(): void
    {
        Queue::fake();
        $loc = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->value('id');

        $this->tap("planloctog:{$this->volume->id}:{$loc}");

        Queue::assertNotPushed(SyncPanelServicesJob::class);
    }

    public function test_the_buttons_queue_a_preview_and_then_the_chosen_pass(): void
    {
        Queue::fake();

        $this->tap("svcsync:{$this->panel->id}");
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::PREVIEW && $job->requestedBy === self::ADMIN);

        $this->tap("svcsyncgo:{$this->panel->id}:full");
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::FULL);

        $this->tap("svcsyncgo:{$this->panel->id}:bogus");
        Queue::assertPushed(SyncPanelServicesJob::class, 2);
    }

    public function test_the_auto_switch_and_group_switch_flip_from_advanced_settings(): void
    {
        $this->tap("panelautoloc:{$this->panel->id}");
        $this->assertFalse(PanelServiceSync::autoEnabled($this->panel->fresh()));

        $this->tap("panelgrptog:{$this->panel->id}");
        $this->assertNull(ClientGroup::nameFor($this->panel->fresh()));

        $this->tap("panelgrptog:{$this->panel->id}");
        $this->assertSame('اشتراک VIP', ClientGroup::nameFor($this->panel->fresh()));
    }

    public function test_the_preview_text_names_the_location_the_plans_and_the_group(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->service('trial_1', $this->volume, [4], meta: ['trial' => true]);

        $text = SyncPanelServicesJob::previewText($this->panel, $this->sync()->preview($this->panel));

        $this->assertStringContainsString('«Iran» به ۱ سرویس اضافه می‌شود', $text);
        $this->assertStringContainsString('۲۵ گیگ', $text);
        $this->assertStringContainsString('گروه کاربری «اشتراک VIP»', $text);
        $this->assertStringContainsString('تست/اضطراری', $text);
    }

    // ── what the panel can answer wrong ──────────────────────────────────

    public function test_a_client_list_that_is_not_a_list_stops_the_pass_before_any_write(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->listPayload = 'Cloudflare: please wait';

        try {
            $this->sync()->apply($this->panel);
            $this->fail('a non-list payload must not be read as «no clients»');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-list client payload', $e->getMessage());
        }
        $this->assertSame([], $this->writes);
    }

    public function test_an_empty_panel_answers_null_and_nothing_is_attached(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->listPayload = null;

        $preview = $this->sync()->preview($this->panel);

        $this->assertSame([], $preview['add']);
        $this->assertSame(1, $preview['skipped']['not_on_panel']);
    }

    public function test_a_refused_bulk_call_is_reported_and_not_counted_as_done(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->bulkRefusal = 'inbound 18: something went wrong';

        $result = $this->sync()->apply($this->panel);

        $this->assertSame(0, $result['added']);
        $this->assertStringContainsString('inbound 18: something went wrong', implode("\n", $result['errors']));
    }

    public function test_per_client_errors_from_a_partial_bulk_attach_are_kept(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->bulkErrors = ['vol_9 -> inbound 18: wireguard: no free address'];

        $result = $this->sync()->apply($this->panel);

        $this->assertSame(1, $result['added']);
        $this->assertSame(['vol_9 -> inbound 18: wireguard: no free address'], $result['errors']);
    }

    public function test_a_big_panel_is_sent_in_batches(): void
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel);
        $emails = array_map(fn ($i) => "u{$i}", range(1, 450));

        $adapter->attachLocation($emails, '18');
        $adapter->assignGroup($emails, 'VIP');

        $this->assertSame(3, $this->calls['bulkAttach'], '200 per attach call');
        $this->assertSame(1, $this->calls['groups/bulkAdd'], '500 per group call');
    }

    public function test_a_panel_older_than_groups_says_so_instead_of_failing_the_pass(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->groupsRoute = false;

        $result = $this->sync()->apply($this->panel);

        $this->assertSame(1, $result['added'], 'the locations still go through');
        $this->assertSame(0, $result['grouped']);
        $this->assertStringContainsString('3.4', implode("\n", $result['errors']));
    }

    // ── which services, on which plan ────────────────────────────────────

    public function test_a_move_onto_another_plan_counts_like_a_renewal(): void
    {
        $account = $this->service('moved', $this->unlimited, [4, 5]);
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->volume->id,
            'type' => 'migrate', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'migrate' => true],
        ]);
        // A move that never finished does not count.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->unlimited->id,
            'type' => 'migrate', 'status' => 'failed', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);

        $this->assertSame(['18' => ['moved']], $this->sync()->preview($this->panel)['add']);
    }

    public function test_vanished_and_emergency_services_are_left_alone(): void
    {
        $this->service('vanished', $this->volume, [4, 5])->forceFill(['missing_strikes' => Account::VANISHED_STRIKES])->save();
        $this->service('sos', $this->volume, [4], meta: ['emergency' => true]);

        $preview = $this->sync()->preview($this->panel);

        $this->assertSame([], $preview['add']);
        $this->assertSame(1, $preview['skipped']['trial']);
    }

    public function test_a_resellers_customers_on_the_sellers_panel_are_included_inside_the_sellers_context(): void
    {
        $sub = Tenant::create([
            'slug' => 'sub'.random_int(1000, 9999), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:SUB', 'parent_tenant_id' => $this->tenant->id, 'branding' => [],
        ]);
        $theirs = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 5151, 'first_name' => 'R']);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $theirs->id, 'plan_id' => $this->volume->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $theirs->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => 'res_1', 'status' => 'active',
        ]);
        $this->clients['res_1'] = ['inboundIds' => [4, 5], 'group' => ''];

        // The admin's tap runs in the SELLER's context; the tenant scope must not hide the reseller.
        $preview = TenantContext::for($this->tenant, fn () => $this->sync()->preview($this->panel));

        $this->assertSame(['18' => ['res_1']], $preview['add']);
        $this->assertSame(['res_1'], $preview['group']['assign']);
    }

    // ── the job ──────────────────────────────────────────────────────────

    public function test_the_preview_job_sends_the_preview_with_its_apply_button_and_changes_nothing(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::PREVIEW, self::ADMIN))->handle($this->sync());

        $sent = $this->sentToAdmin();
        $this->assertStringContainsString('پیش‌نمایش', $sent);
        $this->assertStringContainsString("svcsyncgo:{$this->panel->id}:add", $sent);
        $this->assertSame([], $this->writes);
    }

    public function test_the_auto_pass_is_silent_when_there_was_nothing_to_do(): void
    {
        $this->service('vol_1', $this->volume, [4, 5, 18], group: 'اشتراک VIP');

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO, self::ADMIN))->handle($this->sync());

        $this->assertSame('', $this->sentToAdmin());
    }

    public function test_the_auto_pass_reports_what_it_did(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO, self::ADMIN))->handle($this->sync());

        $sent = $this->sentToAdmin();
        $this->assertStringContainsString('همگام‌سازی خودکار', $sent);
        $this->assertStringContainsString('«Iran» → ۱ سرویس', $sent);
    }

    public function test_the_auto_pass_does_nothing_if_the_switch_went_off_after_the_tick(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO => false])]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO, self::ADMIN))->handle($this->sync());

        $this->assertSame([], $this->writes);
        $this->assertSame('', $this->sentToAdmin());
    }

    public function test_a_failing_panel_is_reported_to_the_admin_who_asked(): void
    {
        $this->service('vol_1', $this->volume, [4, 5]);
        $this->listPayload = 'nope';

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::ADD, self::ADMIN))->handle($this->sync());

        $this->assertStringContainsString('انجام نشد', $this->sentToAdmin());
    }

    public function test_the_full_pass_from_the_job_detaches_and_says_so(): void
    {
        $this->service('extra', $this->volume, [4, 5, 6, 18]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([4, 5, 18], $this->clients['extra']['inboundIds']);
        $this->assertStringContainsString('«Data» از ۱ سرویس برداشته شد', $this->sentToAdmin());
    }

    // ── an untick, where the seller asked for it to reach the services already sold ─────────

    public function test_an_untick_schedules_a_removal_pass_only_where_the_seller_switched_it_on(): void
    {
        Queue::fake();
        $this->assertFalse(PanelServiceSync::autoDetachEnabled($this->panel), 'off unless somebody turns it on');
        $this->assertFalse(PanelServiceSync::scheduleRemoval($this->panel, self::ADMIN));
        Queue::assertNothingPushed();

        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);

        $this->assertTrue(PanelServiceSync::scheduleRemoval($this->panel->fresh(), self::ADMIN));
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO_FULL
            && $job->panelId === $this->panel->id && $job->delay !== null && $job->requestedBy === self::ADMIN);
    }

    public function test_unticking_on_the_plan_screen_schedules_the_removal_when_it_is_on(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        Queue::fake();
        $iran = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->value('id');

        $this->tap("planloctog:{$this->volume->id}:{$iran}");

        $this->assertFalse($this->volume->locations()->where('locations.id', $iran)->exists());
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO_FULL);
        Queue::assertNotPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO);
    }

    public function test_turning_a_whole_server_off_for_a_plan_schedules_the_removal_too(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        Queue::fake();

        $this->tap("planlocbulk:{$this->volume->id}:{$this->panel->id}:0");

        $this->assertSame(0, $this->volume->locations()->count());
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO_FULL);
    }

    public function test_unticks_from_the_location_side_schedule_the_removal_and_say_so(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        $iran = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->first();

        // The confirm screen for «⬜️ هیچ‌کدام» says what it will now do to services already sold.
        $this->tap("nodeplannoneask:{$iran->id}:1");
        $this->assertStringContainsString('از سرویس‌های فروخته‌شدهٔ این پلن‌ها هم برداشته می‌شود', $this->screen()['text']);

        Queue::fake();
        $this->tap("nodeplantog:{$iran->id}:{$this->volume->id}");
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO_FULL);

        $a = Location::where('panel_id', $this->panel->id)->where('external_ref', '4')->first();
        Queue::fake();
        $this->tap("nodeplannone:{$a->id}:1");
        $this->assertSame(0, $a->plans()->count());
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO_FULL);
    }

    public function test_with_the_switch_off_the_confirm_screen_still_says_services_are_untouched(): void
    {
        $iran = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->first();

        $this->tap("nodeplannoneask:{$iran->id}:1");

        $this->assertStringContainsString('سرویس‌های فروخته‌شده دست نمی‌خورند', $this->screen()['text']);
    }

    public function test_the_removal_pass_takes_the_unticked_location_off_and_says_why(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        $this->service('extra', $this->volume, [4, 5, 6, 18]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([4, 5, 18], $this->clients['extra']['inboundIds'], 'Data is not ticked on the volume plan');
        $told = $this->sentToAdmin();
        $this->assertStringContainsString('همگام‌سازی خودکار', $told);
        $this->assertStringContainsString('«Data» از ۱ سرویس برداشته شد', $told);
        $this->assertStringContainsString('بعد از برداشتن تیک لوکیشن از پلن', $told);
    }

    public function test_the_removal_pass_keeps_a_location_whose_sale_is_only_paused(): void
    {
        // 🔴 on a ticked location stops NEW sales. It is not an untick, and the customers on it stay.
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->update(['sale_enabled' => false]);
        $this->service('on_iran', $this->volume, [4, 5, 18], group: 'اشتراک VIP');

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([4, 5, 18], $this->clients['on_iran']['inboundIds']);
    }

    public function test_an_untick_put_back_inside_the_two_minutes_removes_nothing(): void
    {
        // The delay is the window to undo a slip of the thumb: the pass reads the ticks when it runs.
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        $iran = Location::where('panel_id', $this->panel->id)->where('external_ref', '18')->value('id');
        $this->service('vol_1', $this->volume, [4, 5, 18], group: 'اشتراک VIP');
        Queue::fake();

        $this->tap("planloctog:{$this->volume->id}:{$iran}");
        $this->tap("planloctog:{$this->volume->id}:{$iran}");
        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([4, 5, 18], $this->clients['vol_1']['inboundIds']);
    }

    public function test_no_panel_means_no_removal_pass(): void
    {
        Queue::fake();

        $this->assertFalse(PanelServiceSync::scheduleRemoval(null, self::ADMIN));
        Queue::assertNothingPushed();
    }

    public function test_the_removal_pass_never_leaves_a_service_on_nothing(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        // Bought on the unlimited plan (A, B) but sitting only on Data: taking Data off would strand it
        // if A and B could not be added first — and a plan with no tick at all is never «synced».
        $this->service('only_data', $this->unlimited, [6]);
        $this->unlimited->locations()->detach();

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([6], $this->clients['only_data']['inboundIds']);
    }

    public function test_the_removal_pass_does_nothing_if_the_switch_went_off_after_the_untick(): void
    {
        $this->service('extra', $this->volume, [4, 5, 6, 18]);

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([], $this->writes);
        $this->assertSame([4, 5, 6, 18], $this->clients['extra']['inboundIds']);
        $this->assertSame('', $this->sentToAdmin());
    }

    public function test_the_removal_pass_is_silent_when_there_was_nothing_to_do(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);
        $this->service('fine', $this->volume, [4, 5, 18], group: 'اشتراک VIP');

        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO_FULL, self::ADMIN))->handle($this->sync());

        $this->assertSame([], $this->writes);
        $this->assertSame('', $this->sentToAdmin());
    }

    public function test_the_removal_switch_flips_from_advanced_settings_and_is_explained_there(): void
    {
        $this->tap("apaneladv:{$this->panel->id}");
        $this->assertContains("panelautodet:{$this->panel->id}", $this->screen()['data']);
        $this->assertStringContainsString('برداشتن تیک پلن → سرویس‌های فعلی: 🔴 خاموش', $this->screen()['text']);

        $this->tap("panelautodet:{$this->panel->id}");
        $this->assertTrue(PanelServiceSync::autoDetachEnabled($this->panel->fresh()));
        $this->assertStringContainsString('برداشتن تیک پلن → سرویس‌های فعلی: 🟢 روشن', $this->screen()['text']);
        $this->assertTrue(PanelServiceSync::autoEnabled($this->panel->fresh()), 'the other switch is its own');

        $this->tap("panelautodet:{$this->panel->id}");
        $this->assertFalse(PanelServiceSync::autoDetachEnabled($this->panel->fresh()));
    }

    public function test_the_removal_switch_is_not_offered_where_services_cannot_be_moved(): void
    {
        $pg = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'https://pg.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->tap("apaneladv:{$pg->id}");
        $this->assertNotContains("panelautodet:{$pg->id}", $this->screen()['data']);

        $this->tap("panelautodet:{$pg->id}");
        $this->assertFalse(PanelServiceSync::autoDetachEnabled($pg->fresh()), 'and a forged tap changes nothing');
    }

    public function test_the_plan_screen_says_an_untick_is_applied_once_the_switch_is_on(): void
    {
        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO_DETACH => true])]);

        $this->tap("planloc:{$this->volume->id}");

        $text = $this->screen()['text'];
        $this->assertStringContainsString('برداشتن تیک هم ظرف ۲ دقیقه آن لوکیشن را از سرویس‌های فعلیِ این پلن برمی‌دارد', $text);
        $this->assertStringNotContainsString('برنمی‌دارد؛ برای آن', $text);
    }

    // ── a new inbound, and the plans of ITS server in one tap ───────────────────────────────

    /** A location nobody ticks yet on this server, and a plan that sells on another server only. */
    private function newInboundAndAPlanElsewhere(): array
    {
        $new = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'Tunnel-NL',
            'external_ref' => '20', 'protocol' => 'vless', 'sale_enabled' => true, 'sort_order' => 9,
        ]);
        $other = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'اشتراک نامحدود',
            'base_url' => 'https://other.test:2053/x', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $there = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $other->id, 'name' => 'A',
            'external_ref' => '4', 'protocol' => 'vless', 'sale_enabled' => true, 'sort_order' => 0,
        ]);
        $elsewhere = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->volume->category_id, 'name' => 'پلن سرور دیگر',
            'duration_days' => 30, 'data_limit_gb' => null, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 5,
        ]);
        $elsewhere->locations()->sync([$there->id => ['price_delta' => 0]]);

        return [$new, $elsewhere];
    }

    public function test_a_new_inbound_offers_the_plans_of_its_own_server_in_one_tap(): void
    {
        [$new] = $this->newInboundAndAPlanElsewhere();

        $this->tap("nodeplans:{$new->id}");

        $screen = $this->screen();
        $this->assertContains("nodeplansrv:{$new->id}:1", $screen['data']);
        $this->assertStringContainsString('پلن‌های همین سرور (۲)', $screen['labels']);
        $this->assertStringContainsString('۲ پلن روی لوکیشن‌های دیگرِ همین سرور فروخته می‌شوند و ۲ تای آن‌ها این لوکیشن را ندارند', $screen['text']);
        $this->assertContains("nodeplanall:{$new->id}:1", $screen['data'], '«all plans» stays, for the shop that means it');
    }

    public function test_the_server_scoped_confirm_names_the_plans_and_no_others(): void
    {
        [$new] = $this->newInboundAndAPlanElsewhere();

        $this->tap("nodeplansrv:{$new->id}:1");

        $screen = $this->screen();
        $this->assertStringContainsString('۲ پلن به لوکیشن «Tunnel-NL» وصل شوند؟', $screen['text']);
        $this->assertStringContainsString('۲۵ گیگ', $screen['text']);
        $this->assertStringContainsString('نامحدود', $screen['text']);
        $this->assertStringNotContainsString('پلن سرور دیگر', $screen['text']);
        $this->assertContains("nodeplansrvok:{$new->id}:1", $screen['data']);
        $this->assertSame(0, $new->plans()->count(), 'asking changes nothing');
    }

    public function test_a_stale_confirm_button_says_there_is_nothing_left_and_asks_nothing(): void
    {
        [$new] = $this->newInboundAndAPlanElsewhere();
        $new->plans()->sync(array_fill_keys([$this->volume->id, $this->unlimited->id], ['price_delta' => 0]));

        $this->tap("nodeplansrv:{$new->id}:1");

        $this->assertNotContains("nodeplansrvok:{$new->id}:1", $this->screen()['data'], 'back on the plan list, not on a confirm for zero plans');
    }

    public function test_the_all_plans_button_still_ticks_every_plan_of_the_shop(): void
    {
        [$new, $elsewhere] = $this->newInboundAndAPlanElsewhere();
        Queue::fake();

        $this->tap("nodeplanallok:{$new->id}:1");

        $this->assertSame(3, $new->plans()->count());
        $this->assertTrue($elsewhere->locations()->where('locations.id', $new->id)->exists());
    }

    public function test_the_server_scoped_tick_leaves_other_servers_plans_alone_and_schedules_one_pass(): void
    {
        [$new, $elsewhere] = $this->newInboundAndAPlanElsewhere();
        Queue::fake();

        $this->tap("nodeplansrvok:{$new->id}:1");

        $ticked = $new->plans()->pluck('plans.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$this->volume->id, $this->unlimited->id])->sort()->values()->all(), $ticked);
        $this->assertFalse($elsewhere->locations()->where('locations.id', $new->id)->exists(), 'the unlimited server\'s plan did not get the tunnel inbound');
        Queue::assertPushed(SyncPanelServicesJob::class, 1);
        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO && $job->panelId === $this->panel->id);
    }

    public function test_the_whole_road_from_one_tap_to_the_services_already_sold(): void
    {
        // What the seller wanted: add an inbound on the panel, one tap, and every tunnel customer has it.
        [$new] = $this->newInboundAndAPlanElsewhere();
        $this->service('vol_1', $this->volume, [4, 5, 18]);
        $this->service('unl_1', $this->unlimited, [4, 5]);

        $this->tap("nodeplansrvok:{$new->id}:1");
        (new SyncPanelServicesJob($this->panel->id, SyncPanelServicesJob::AUTO, self::ADMIN))->handle($this->sync());

        $this->assertContains(20, $this->clients['vol_1']['inboundIds']);
        $this->assertContains(20, $this->clients['unl_1']['inboundIds']);
    }

    public function test_the_server_button_is_not_shown_when_it_would_be_the_same_as_all_plans_or_nothing(): void
    {
        // Every plan of the shop sells on this server: «✅ همهٔ پلن‌ها» already is that button.
        $new = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'Tunnel-NL',
            'external_ref' => '20', 'protocol' => 'vless', 'sale_enabled' => true, 'sort_order' => 9,
        ]);
        $this->tap("nodeplans:{$new->id}");
        $this->assertNotContains("nodeplansrv:{$new->id}:1", $this->screen()['data']);

        // And once this server's plans all have it, there is nothing left to offer.
        [, $elsewhere] = [null, Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->volume->category_id, 'name' => 'بی‌سرور',
            'duration_days' => 30, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 7,
        ])];
        $new->plans()->sync(array_fill_keys([$this->volume->id, $this->unlimited->id], ['price_delta' => 0]));
        $this->tap("nodeplans:{$new->id}");
        $this->assertNotContains("nodeplansrv:{$new->id}:1", $this->screen()['data']);
        $this->assertStringNotContainsString('این لوکیشن را ندارند', $this->screen()['text']);
    }

    public function test_someone_who_is_not_an_admin_cannot_bulk_tick_or_flip_the_removal_switch(): void
    {
        [$new] = $this->newInboundAndAPlanElsewhere();
        Queue::fake();

        $this->tap("nodeplansrvok:{$new->id}:1", 4242);
        $this->tap("panelautodet:{$this->panel->id}", 4242);

        $this->assertSame(0, $new->plans()->count());
        $this->assertFalse(PanelServiceSync::autoDetachEnabled($this->panel->fresh()));
        Queue::assertNothingPushed();
    }

    // ── the screens ──────────────────────────────────────────────────────

    public function test_the_sync_button_is_on_3x_ui_and_not_on_other_panels(): void
    {
        $this->tap("panelloc:{$this->panel->id}");
        $this->assertContains("svcsync:{$this->panel->id}", $this->screen()['data']);

        $pg = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'https://pg.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->tap("panelloc:{$pg->id}");
        $this->assertNotContains("svcsync:{$pg->id}", $this->screen()['data']);

        Queue::fake();
        $this->tap("svcsync:{$pg->id}");
        Queue::assertNothingPushed();
    }

    public function test_someone_who_is_not_an_admin_cannot_queue_a_sync(): void
    {
        Queue::fake();

        $this->tap("svcsync:{$this->panel->id}", from: 8888);
        $this->tap("svcsyncgo:{$this->panel->id}:full", from: 8888);

        Queue::assertNothingPushed();
    }

    public function test_switching_sale_on_and_ticking_from_the_location_side_schedule_the_pass(): void
    {
        Queue::fake();
        $data = Location::where('panel_id', $this->panel->id)->where('external_ref', '6')->first();
        $data->update(['sale_enabled' => false]);

        $this->tap("loctoggle:{$data->id}");
        $this->tap("nodeplantog:{$data->id}:{$this->unlimited->id}");
        $this->tap("nodesale:{$this->panel->id}:1");

        Queue::assertPushed(SyncPanelServicesJob::class, fn ($job) => $job->action === SyncPanelServicesJob::AUTO);

        // Switching sale OFF schedules nothing.
        Queue::fake();
        $this->tap("loctoggle:{$data->id}");
        $this->tap("nodesale:{$this->panel->id}:0");
        Queue::assertNothingPushed();
    }

    public function test_the_plan_screen_says_what_a_tick_and_an_untick_do(): void
    {
        $this->tap("planloc:{$this->volume->id}");
        $text = $this->screen()['text'];
        $this->assertStringContainsString('تیک تازه ظرف ۲ دقیقه به سرویس‌های فعلیِ این پلن هم اضافه می‌شود', $text);
        $this->assertStringContainsString('برداشتن تیک، سرویس‌های فعلی را از آن لوکیشن برنمی‌دارد', $text);

        $this->panel->update(['meta' => array_merge($this->panel->meta, [PanelServiceSync::AUTO => false])]);
        $this->tap("planloc:{$this->volume->id}");
        $this->assertStringContainsString('فقط برای فروش‌های جدید است', $this->screen()['text']);
    }

    public function test_the_advanced_screen_offers_both_switches_on_3x_ui_only(): void
    {
        $this->tap("apaneladv:{$this->panel->id}");
        $this->assertContains("panelautoloc:{$this->panel->id}", $this->screen()['data']);
        $this->assertContains("panelgrp:{$this->panel->id}", $this->screen()['data']);
        $this->assertStringContainsString('گروه کاربری: اشتراک VIP', $this->screen()['labels']);

        $pg = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'https://pg.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->tap("apaneladv:{$pg->id}");
        $this->assertNotContains("panelgrp:{$pg->id}", $this->screen()['data']);
    }

    public function test_the_group_name_is_typed_cleared_and_validated_through_the_prompt(): void
    {
        $this->tap("panelgrp:{$this->panel->id}");
        $this->assertContains("peset:group:{$this->panel->id}", $this->screen()['data']);

        $this->tap("peset:group:{$this->panel->id}");
        $this->say("\u{200F}\u{0007}");
        $this->assertStringContainsString('نام معتبر نیست', $this->sentText());
        $this->say('  VIP   Road ');
        $this->assertSame('VIP Road', ClientGroup::nameFor($this->panel->fresh()));
        $this->assertStringContainsString("svcsync:{$this->panel->id}", $this->sentText());

        $this->tap("peset:group:{$this->panel->id}");
        $this->say('-');
        $panel = $this->panel->fresh();
        $this->assertSame('اشتراک VIP', ClientGroup::nameFor($panel), '«-» goes back to the server name');
        $this->assertContains('VIP Road', ClientGroup::previous($panel), 'clients labelled VIP Road are still ours to move');
    }

    public function test_a_rename_from_any_edit_path_remembers_the_old_label_unless_the_name_is_custom(): void
    {
        $this->panel->update(['name' => 'حجمی']);
        $this->assertSame(['اشتراک VIP'], ClientGroup::previous($this->panel->fresh()));

        $panel = $this->panel->fresh();
        $panel->update(['meta' => ClientGroup::metaAfter($panel, 'Custom')]);
        $panel->fresh()->update(['name' => 'دیگر']);
        $this->assertSame('Custom', ClientGroup::nameFor($panel->fresh()), 'a custom label does not follow a rename');
        $this->assertNotContains('حجمی‌دیگر', ClientGroup::previous($panel->fresh()));
    }

    public function test_switching_the_group_off_and_on_reclaims_the_clients_of_the_old_label(): void
    {
        $this->panel->update(['meta' => ClientGroup::metaAfter($this->panel, 'Old')]);
        $this->service('labelled', $this->volume, [4, 5, 18], group: 'Old');

        $this->tap("panelgrptog:{$this->panel->id}");
        $this->assertNull(ClientGroup::nameFor($this->panel->fresh()));
        $this->assertNull($this->sync()->preview($this->panel->fresh())['group'], 'off: groups are left alone');

        $this->tap("panelgrptog:{$this->panel->id}");
        $panel = $this->panel->fresh();
        $this->assertSame('اشتراک VIP', ClientGroup::nameFor($panel));
        $this->assertSame(['labelled'], $this->sync()->preview($panel)['group']['assign']);
    }

    /** Tap an inline button as the shop admin (or `$from`), exactly as Telegram would deliver it. */
    private function tap(string $data, int $from = self::ADMIN): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'callback_query' => [
                'id' => (string) self::$updateId,
                'chat_instance' => '1',
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ], Update::class));
    }

    private function say(string $text): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'message' => [
                'message_id' => (int) self::$updateId, 'date' => time(),
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'text' => $text,
            ],
        ], Update::class));
    }

    /** @return array{text:string, labels:string, data:list<string>} the last screen the tap drew */
    private function screen(): array
    {
        $text = '';
        $labels = [];
        $data = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $markup = is_string($body['reply_markup'] ?? null) ? json_decode($body['reply_markup'], true) : ($body['reply_markup'] ?? null);
            $text = (string) ($body['text'] ?? '');
            $labels = [];
            $data = [];
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $labels[] = (string) ($button['text'] ?? '');
                    $data[] = (string) ($button['callback_data'] ?? '');
                }
            }
        }

        return ['text' => $text, 'labels' => implode("\n", $labels), 'data' => $data];
    }

    /** Every sendMessage of the last update, text and buttons. */
    private function sentText(): string
    {
        $out = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (str_contains((string) ($r['request']?->getUri() ?? ''), 'sendMessage')) {
                $out .= urldecode((string) $r['request']->getBody())."\n";
            }
        }

        return $out;
    }
}
