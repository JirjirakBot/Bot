<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\Data\LocationInfo;
use App\Panels\PanelAdapterFactory;
use App\Services\PanelNodeSyncService;
use App\Services\Provisioning\LocationSelector;
use App\Services\Provisioning\ProvisioningService;
use App\Support\InboundMode;
use App\Support\ServiceTargets;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «Where may a service be built?» — one answer, asked by the pickers AND by the provisioner.
 *
 * The predicate was written out longhand in nine places and the copies had drifted, and every
 * divergence broke a promise a screen makes. The worst was that `LocationSelector` — the thing that
 * actually builds the account — held the WEAKEST copy: `sale_enabled` plus an active panel, and
 * nothing about «🏪 نمایش در فروشگاه», `audience`, or the panels an owner hides from one reseller.
 * So all three settings held for the picker and then quietly did not for the failover behind it.
 *
 * These tests pin the resolver AND the two places most likely to drift from it again.
 */
class ServiceTargetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$reportRefs = null;
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$throwOnListLocations = null;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$reportRefs = null;
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$throwOnListLocations = null;
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(string $slug = 'shop'): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p'.uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Tenant $tenant, Panel $panel, array $attrs = []): Location
    {
        static $ref = 0;

        return Location::create(array_merge([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id,
            'name' => 'N'.(++$ref), 'external_ref' => (string) $ref,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ], $attrs));
    }

    private function plan(Tenant $tenant, array $locations): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'p',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($locations)->mapWithKeys(
            fn (Location $l) => [$l->id => ['price_delta' => 0]],
        )->all());

        return $plan;
    }

    private function order(Tenant $tenant, Plan $plan, ?Location $at = null): Order
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(1000, 999999)]);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => $at ? ['location_id' => $at->id] : [],
        ]);
    }

    // ── the predicate itself ────────────────────────────────────────────

    public function test_the_query_drops_every_location_a_sale_may_not_land_on(): void
    {
        $tenant = $this->shop();
        $good = $this->node($tenant, $this->panel($tenant, ['name' => 'GOOD']));

        $cases = [
            'sale switched off' => $this->node($tenant, $this->panel($tenant, ['name' => 'A']), ['sale_enabled' => false]),
            'gone from the panel' => $this->node($tenant, $this->panel($tenant, ['name' => 'B']), ['sync_status' => 'missing']),
            'disabled panel' => $this->node($tenant, $this->panel($tenant, ['name' => 'C', 'status' => 'disabled'])),
            'hidden from the shop' => $this->node($tenant, $this->panel($tenant, ['name' => 'D', 'meta' => ['shop_hidden' => true]])),
            'reseller-only panel' => $this->node($tenant, $this->panel($tenant, ['name' => 'E', 'audience' => 'reseller'])),
        ];

        $ids = ServiceTargets::query($tenant)->pluck('locations.id')->all();

        $this->assertSame([$good->id], $ids);
        foreach ($cases as $why => $location) {
            $this->assertNotContains($location->id, $ids, "a location that is {$why} must not be sellable");
        }
    }

    public function test_a_panel_whose_sellable_volume_is_spent_stops_being_sold_from(): void
    {
        // «چقدر اجازه داریم روش حجم بفروشیم» — the traffic package a shop bought on somebody else's
        // box. Spent, it has to leave the catalogue the same way «نمایش در فروشگاه» does, and for the
        // same reason: what is already on the panel keeps working, nothing new may be built there.
        $tenant = $this->shop();
        $room = $this->node($tenant, $this->panel($tenant, ['name' => 'ROOM', 'sale_quota_gb' => 500, 'sold_gb' => 120]));
        $spent = $this->node($tenant, $this->panel($tenant, ['name' => 'SPENT', 'sale_quota_gb' => 500, 'sold_gb' => 500]));

        $ids = ServiceTargets::query($tenant)->pluck('locations.id')->all();

        $this->assertContains($room->id, $ids);
        $this->assertNotContains($spent->id, $ids);
        $this->assertTrue(ServiceTargets::allows($room->load('panel'), ['all', 'customer'], []));
        $this->assertFalse(ServiceTargets::allows($spent->load('panel'), ['all', 'customer'], []));
    }

    public function test_no_quota_and_a_zero_quota_both_mean_no_ceiling(): void
    {
        // Zero is not usable as «exhausted»: the column is nullable precisely so «no ceiling» stays
        // distinguishable, and a seller who typed 0 meant «unlimited», not «never sell anything».
        $tenant = $this->shop();
        $none = $this->node($tenant, $this->panel($tenant, ['name' => 'NONE', 'sold_gb' => 9000]));
        $zero = $this->node($tenant, $this->panel($tenant, ['name' => 'ZERO', 'sale_quota_gb' => 0, 'sold_gb' => 9000]));

        $ids = ServiceTargets::query($tenant)->pluck('locations.id')->all();

        $this->assertContains($none->id, $ids);
        $this->assertContains($zero->id, $ids);
    }

    public function test_a_move_may_land_on_a_panel_the_shop_hides_but_still_not_on_a_dead_or_spent_one(): void
    {
        // A backup panel is hidden from the catalogue BY DEFINITION — «فقط پنل حسین داخل فروشگاه
        // نمایش داده بشه، پنل بکاپ نمایش داده نشه» — and is exactly where the seller wants a customer
        // whose server stopped working to move themselves. That one clause is the whole difference
        // between the two questions; every other one still holds.
        $tenant = $this->shop();
        $backup = $this->node($tenant, $this->panel($tenant, ['name' => 'BACKUP', 'meta' => ['shop_hidden' => true]]));
        $dead = $this->node($tenant, $this->panel($tenant, ['name' => 'DEAD', 'status' => 'disabled']));
        $spent = $this->node($tenant, $this->panel($tenant, ['name' => 'SPENT', 'sale_quota_gb' => 10, 'sold_gb' => 10]));
        $wrongAudience = $this->node($tenant, $this->panel($tenant, ['name' => 'RES', 'audience' => 'reseller']));

        $forSale = ServiceTargets::query($tenant)->pluck('locations.id')->all();
        $forMove = ServiceTargets::query($tenant, null, ServiceTargets::MOVE)->pluck('locations.id')->all();

        $this->assertNotContains($backup->id, $forSale, 'a hidden panel is still not SOLD from');
        $this->assertContains($backup->id, $forMove, 'but a service the customer owns may move onto it');

        foreach (['disabled' => $dead, 'out of quota' => $spent, 'the wrong audience' => $wrongAudience] as $why => $location) {
            $this->assertNotContains($location->id, $forMove, "a move must not land on a panel that is {$why}");
        }
    }

    public function test_a_missing_inbound_is_refused_even_when_sale_was_switched_back_on_by_hand(): void
    {
        // The sync forces `sale_enabled = false` on a vanished node, so the two clauses agree in
        // practice — but a row written before that guard, or flipped in the database, would
        // otherwise be handed to the panel as an inbound id the panel no longer has.
        $tenant = $this->shop();
        $gone = $this->node($tenant, $this->panel($tenant), ['sync_status' => 'missing', 'sale_enabled' => true]);

        $this->assertEmpty(ServiceTargets::query($tenant)->pluck('locations.id')->all());
        $this->assertFalse(ServiceTargets::allows($gone->load('panel'), ['all', 'customer'], []));
    }

    public function test_a_shop_never_sees_another_shops_locations(): void
    {
        $mine = $this->shop('mine');
        $theirs = $this->shop('theirs');
        $ours = $this->node($mine, $this->panel($mine));
        $foreign = $this->node($theirs, $this->panel($theirs));

        $ids = ServiceTargets::query($mine)->pluck('locations.id')->all();

        $this->assertSame([$ours->id], $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_a_foreign_location_cannot_be_reached_through_a_plan_either(): void
    {
        // The mapping table has no tenant column, so a row pairing one shop's plan with another
        // shop's location is physically writable. forPlan() has to refuse it whatever the pivot says.
        $mine = $this->shop('mine');
        $theirs = $this->shop('theirs');
        $foreign = $this->node($theirs, $this->panel($theirs));
        $plan = $this->plan($mine, []);
        $plan->locations()->syncWithoutDetaching([$foreign->id => ['price_delta' => 0]]);

        $this->assertNull(ServiceTargets::forPlan($plan, $mine)->first());
    }

    public function test_a_reseller_sub_bot_sells_its_parents_locations_but_not_the_hidden_ones(): void
    {
        $owner = $this->shop('owner');
        $open = $this->node($owner, $this->panel($owner, ['name' => 'OPEN', 'audience' => 'reseller']));
        $walled = $this->panel($owner, ['name' => 'WALLED', 'audience' => 'reseller']);
        $hiddenNode = $this->node($owner, $walled);

        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $owner->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 5001]);
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $owner->id, 'bot_user_id' => $buyer->id,
            'tier' => 'normal', 'status' => 'active', 'limits' => ['hidden_panels' => [$walled->id]],
        ]);

        $ids = ServiceTargets::query($sub->fresh(), $buyer->fresh())->pluck('locations.id')->all();

        $this->assertSame([$open->id], $ids, 'the parent catalogue, minus the panel the owner walled off');
        $this->assertNotContains($hiddenNode->id, $ids);
    }

    // ── the provisioner asks the SAME question ──────────────────────────

    public function test_the_failover_will_not_build_on_a_panel_the_seller_hid_from_the_shop(): void
    {
        // The regression this whole resolver exists for. panelDelete tells the seller to switch a
        // panel off «so new sales stop»; «نمایش در فروشگاه» says the same about the shop switch.
        // Sales did stop in every picker — and the failover behind them kept going.
        $tenant = $this->shop();
        $first = $this->node($tenant, $this->panel($tenant, ['name' => 'FIRST']), ['sort_order' => 0]);
        $hidden = $this->node(
            $tenant,
            $this->panel($tenant, ['name' => 'HIDDEN', 'meta' => ['shop_hidden' => true]]),
            ['sort_order' => 10],
        );
        $plan = $this->plan($tenant, [$first, $hidden]);
        $order = $this->order($tenant, $plan, $first);

        $ids = app(LocationSelector::class)
            ->candidates($plan->fresh(), $first, $order->tenant, $order->botUser)
            ->pluck('id')->all();

        $this->assertSame([$first->id], $ids);
    }

    public function test_a_retail_buyer_never_fails_over_onto_a_reseller_only_server(): void
    {
        $tenant = $this->shop();
        $retail = $this->node($tenant, $this->panel($tenant, ['name' => 'RETAIL']), ['sort_order' => 0]);
        $wholesale = $this->node($tenant, $this->panel($tenant, ['name' => 'WHOLESALE', 'audience' => 'reseller']), ['sort_order' => 10]);
        $plan = $this->plan($tenant, [$retail, $wholesale]);
        $order = $this->order($tenant, $plan, $retail);

        $ids = app(LocationSelector::class)
            ->candidates($plan->fresh(), $retail, $order->tenant, $order->botUser)
            ->pluck('id')->all();

        $this->assertSame([$retail->id], $ids);
    }

    // ── what a service was really built on ──────────────────────────────

    public function test_a_fanned_out_service_records_every_location_it_landed_on(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['meta' => ['inbound_mode' => InboundMode::PLAN]]);
        $a = $this->node($tenant, $panel, ['external_ref' => '4', 'name' => 'A', 'sort_order' => 0]);
        $b = $this->node($tenant, $panel, ['external_ref' => '5', 'name' => 'B', 'sort_order' => 10]);
        $this->node($tenant, $panel, ['external_ref' => '9', 'name' => 'UNTICKED', 'sort_order' => 20]);
        $plan = $this->plan($tenant, [$a, $b]);
        $order = $this->order($tenant, $plan, $a);

        $account = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertSame(['4', '5'], $account->location_refs, 'the plan’s two ticks, and not the third inbound');
        $this->assertEqualsCanonicalizing(['A', 'B'], $account->fresh()->locationNames());
        $this->assertSame('ok', $order->fresh()->meta['provisioning']['outcome']);
    }

    public function test_the_panels_own_answer_wins_over_what_we_asked_for(): void
    {
        // The partial case that used to be invisible: the app hands the panel three inbound ids and
        // the panel attaches the client to two of them. Nothing above the adapter was told.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['meta' => ['inbound_mode' => InboundMode::PLAN]]);
        $a = $this->node($tenant, $panel, ['external_ref' => '4', 'sort_order' => 0]);
        $b = $this->node($tenant, $panel, ['external_ref' => '5', 'sort_order' => 10]);
        $plan = $this->plan($tenant, [$a, $b]);
        $order = $this->order($tenant, $plan, $a);
        FakePanelAdapter::$reportRefs = ['4'];

        $account = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertSame(['4'], $account->location_refs);
        $this->assertSame('partial', $order->fresh()->meta['provisioning']['outcome']);
        $this->assertSame(['4', '5'], $order->fresh()->meta['provisioning']['requested_refs']);
    }

    public function test_a_tick_that_was_not_sellable_is_reported_rather_than_silently_dropped(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['meta' => ['inbound_mode' => InboundMode::PLAN]]);
        $live = $this->node($tenant, $panel, ['external_ref' => '4', 'name' => 'Live', 'sort_order' => 0]);
        $closed = $this->node($tenant, $panel, ['external_ref' => '5', 'name' => 'Closed', 'sale_enabled' => false, 'sort_order' => 10]);
        $plan = $this->plan($tenant, [$live, $closed]);
        $order = $this->order($tenant, $plan, $live);

        app(ProvisioningService::class)->provision($order->fresh());
        $log = $order->fresh()->meta['provisioning'];

        $this->assertSame('partial', $log['outcome']);
        $this->assertSame(['Closed'], $log['skipped_locations']);
        $this->assertSame(['4'], $log['requested_refs']);
    }

    public function test_a_server_that_refused_the_order_is_named_on_the_one_that_took_it(): void
    {
        $tenant = $this->shop();
        $broken = $this->panel($tenant, ['name' => 'BROKEN']);
        $working = $this->panel($tenant, ['name' => 'WORKING']);
        $first = $this->node($tenant, $broken, ['sort_order' => 0]);
        $second = $this->node($tenant, $working, ['sort_order' => 10]);
        $plan = $this->plan($tenant, [$first, $second]);
        $order = $this->order($tenant, $plan, $first);
        FakePanelAdapter::$failPanelIds = [$broken->id];

        $account = app(ProvisioningService::class)->provision($order->fresh());
        $log = $order->fresh()->meta['provisioning'];

        $this->assertSame($working->id, $account->panel_id);
        $this->assertSame('partial', $log['outcome'], 'a build that needed a second server is not a clean one');
        $this->assertCount(2, $log['attempts']);
        $this->assertFalse($log['attempts'][0]['ok']);
        $this->assertSame('BROKEN', $log['attempts'][0]['panel']);
        $this->assertTrue($log['attempts'][1]['ok']);
    }

    public function test_a_deleted_location_row_still_names_the_inbound_the_service_is_on(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($tenant, $panel, ['external_ref' => '7', 'name' => 'Berlin']);
        $plan = $this->plan($tenant, [$node]);
        $order = $this->order($tenant, $plan, $node);

        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame(['Berlin'], $account->fresh()->locationNames());

        $node->delete();

        $this->assertSame(['7 (در پنل نیست)'], $account->fresh()->locationNames());
    }

    // ── the resolver behind the fan-out ─────────────────────────────────

    public function test_the_plan_mode_reports_what_it_dropped_and_when_it_widened(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $live = $this->node($tenant, $panel, ['external_ref' => '4', 'name' => 'Live', 'sort_order' => 0]);
        $gone = $this->node($tenant, $panel, ['external_ref' => '5', 'name' => 'Gone', 'sync_status' => 'missing', 'sale_enabled' => true, 'sort_order' => 10]);
        $plan = $this->plan($tenant, [$live, $gone]);

        $targets = InboundMode::targetsFor(InboundMode::PLAN, $panel->id, $plan->fresh());

        $this->assertSame(['4'], $targets['refs'], 'a vanished inbound is never handed to the panel');
        $this->assertSame(['Gone'], $targets['dropped']);
        $this->assertFalse($targets['widened']);

        // Now nothing the plan ticks is usable: the fan-out falls back to the panel's own sellable
        // set — deliberately, since an account attached to nothing is worse — and says so.
        $live->update(['sale_enabled' => false]);
        $spare = $this->node($tenant, $panel, ['external_ref' => '8', 'sort_order' => 20]);

        $widened = InboundMode::targetsFor(InboundMode::PLAN, $panel->id, $plan->fresh());

        $this->assertSame([$spare->external_ref], $widened['refs']);
        $this->assertTrue($widened['widened']);
    }

    public function test_the_mode_picker_explains_itself_with_this_panels_own_numbers(): void
    {
        // It used to be a constant naming five invented inbounds («A, B, Data, Reality, 8080»), which
        // an admin reads as a statement about their own shop.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $a = $this->node($tenant, $panel, ['name' => 'Frankfurt']);
        $b = $this->node($tenant, $panel, ['name' => 'Amsterdam']);
        $plan = $this->plan($tenant, [$a, $b]);

        $text = InboundMode::exampleFor($panel->fresh());

        $this->assertStringContainsString('Frankfurt', $text);
        $this->assertStringContainsString('Amsterdam', $text);
        $this->assertStringContainsString($plan->name, $text);
        $this->assertStringNotContainsString('Reality', $text);
        $this->assertStringNotContainsString('8080', $text);
    }

    // ── the inbound list, and keeping it honest ─────────────────────────

    public function test_a_panel_that_answers_with_nothing_does_not_close_the_whole_server(): void
    {
        // One unhappy answer — a token that lost permission to read the list, a proxy page that
        // parses to nothing — used to mark every location missing and stop every sale on the panel.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($tenant, $panel, ['external_ref' => '4']);
        FakePanelAdapter::$locations = [];

        $stats = app(PanelNodeSyncService::class)->sync($panel->fresh());

        $this->assertSame(PanelNodeSyncService::EMPTY_PAYLOAD, $stats['refused']);
        $this->assertSame(0, $stats['missing']);
        $this->assertTrue($node->fresh()->sale_enabled, 'nothing was closed');
        $this->assertSame('synced', $node->fresh()->sync_status);
        $this->assertFalse($panel->fresh()->meta['node_sync']['ok']);
        $this->assertNotEmpty($panel->fresh()->meta['node_sync']['error']);
    }

    public function test_an_empty_answer_is_believed_when_we_hold_nothing_yet(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        FakePanelAdapter::$locations = [];

        $stats = app(PanelNodeSyncService::class)->sync($panel->fresh());

        $this->assertNull($stats['refused']);
        $this->assertTrue($panel->fresh()->meta['node_sync']['ok']);
    }

    public function test_the_last_sync_failure_is_kept_where_a_screen_can_read_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        FakePanelAdapter::$locations = [new LocationInfo(ref: '4', name: 'A', enabled: true)];
        app(PanelNodeSyncService::class)->sync($panel->fresh());
        $this->assertTrue($panel->fresh()->meta['node_sync']['ok']);
        $this->assertStringContainsString('✅', PanelNodeSyncService::freshnessLine($panel->fresh()));

        FakePanelAdapter::$throwOnListLocations = 'HTTP 403: forbidden';
        try {
            app(PanelNodeSyncService::class)->sync($panel->fresh());
            $this->fail('a failing list must not be swallowed');
        } catch (\RuntimeException $e) {
            // expected: recorded, then re-thrown
        }

        $state = $panel->fresh()->meta['node_sync'];
        $this->assertFalse($state['ok']);
        $this->assertStringContainsString('403', $state['error']);
        // The last GOOD counts survive beside the failure, so «how stale is this list?» stays answerable.
        $this->assertSame(1, $state['found']);
        $this->assertStringContainsString('ناموفق', PanelNodeSyncService::freshnessLine($panel->fresh()));
    }

    public function test_one_panel_inbound_cannot_exist_as_two_location_rows(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($tenant, $panel, ['external_ref' => '4']);

        $this->expectException(QueryException::class);
        $this->node($tenant, $panel, ['external_ref' => '4']);
    }

    public function test_two_hand_made_locations_with_no_panel_side_id_are_still_allowed(): void
    {
        // A unique index permits repeated NULLs on both MySQL and sqlite, and it has to: a location
        // an admin typed in without an inbound id is a real thing and must stay repeatable.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($tenant, $panel, ['external_ref' => null, 'is_manual' => true]);
        $this->node($tenant, $panel, ['external_ref' => null, 'is_manual' => true]);

        $this->assertSame(2, Location::where('panel_id', $panel->id)->count());
    }

    public function test_the_same_inbound_id_on_two_different_panels_is_normal(): void
    {
        $tenant = $this->shop();
        $one = $this->panel($tenant, ['name' => 'ONE']);
        $two = $this->panel($tenant, ['name' => 'TWO']);
        $this->node($tenant, $one, ['external_ref' => '1']);
        $this->node($tenant, $two, ['external_ref' => '1']);

        $this->assertSame(2, Location::where('external_ref', '1')->count());
    }

    public function test_a_pool_sold_config_has_nothing_to_say_about_locations(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, []);
        $order = $this->order($tenant, $plan);
        $account = Account::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'bot_user_id' => $order->bot_user_id,
            'panel_id' => null, 'location_id' => null, 'external_id' => 'manual-1',
            'configs' => ['vless://x'], 'status' => 'active',
        ]);

        $this->assertSame([], $account->locationNames());
    }

            /** @return array{0: Tenant, 1: Panel, 2: Panel, 3: Location, 4: Location, 5: Plan, 6: UserGroup, 7: BotUser} */
    private function groupedShop(string $slug): array
    {
        $tenant = $this->shop($slug);
        $vip = $this->panel($tenant, ['name' => 'VIP']);
        $open = $this->panel($tenant, ['name' => 'OPEN']);
        $vipNode = $this->node($tenant, $vip, ['sort_order' => 0]);
        $openNode = $this->node($tenant, $open, ['sort_order' => 10]);
        $plan = $this->plan($tenant, [$vipNode, $openNode]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'عادی', 'discount_percent' => 0]);
        $member = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(1000, 999999), 'group_id' => $group->id]);

        return [$tenant, $vip, $open, $vipNode, $openNode, $plan, $group, $member];
    }

            public function test_the_resellers_hidden_panel_is_never_lifted_for_the_chosen_location(): void
    {
        $owner = $this->shop('own3');
        $walled = $this->panel($owner, ['name' => 'WALLED']);
        $walledNode = $this->node($owner, $walled);
        $openNode = $this->node($owner, $this->panel($owner, ['name' => 'OPEN']));
        $plan = $this->plan($owner, [$walledNode, $openNode]);
        $sub = Tenant::create([
            'slug' => 'sub3', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $owner->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 5003]);
        $holder = BotUser::create(['tenant_id' => $owner->id, 'telegram_id' => 5004]);
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $owner->id, 'bot_user_id' => $holder->id,
            'tier' => 'normal', 'status' => 'active', 'limits' => ['hidden_panels' => [$walled->id]],
        ]);

        $ids = app(LocationSelector::class)->candidates($plan->fresh(), $walledNode, $sub->fresh(), $buyer)->pluck('id')->all();

        $this->assertSame([$openNode->id], $ids);
    }

        }
