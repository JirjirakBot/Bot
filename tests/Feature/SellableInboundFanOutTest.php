<?php

namespace Tests\Feature;

use App\Jobs\CheckPanelHealthJob;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\InboundMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «همه لوکیشن‌ها» means the seller's locations, not every inbound the panel exposes.
 *
 * Reported from production: «i turned off all location in panel and mark location in plan but create
 * for all location!!!» and, with the flag off, «i mark create client on 3 inbound … but just inbound
 * A exists in config». Both halves of one gap. A shop with seven inbounds and «فروش» switched off on
 * four of them had two settings available and neither did what it configured:
 *
 *   flag ON  → all seven, the four closed ones included
 *   flag OFF → exactly one, the location the selector picked
 *
 * The cause is that `sale_enabled` lives in this bot's database and the adapters were fanning out
 * over the panel's raw inbound list, so turning a location off changed nothing about what a new
 * client was attached to. The seller's own configuration was being read by the storefront and
 * ignored by the thing that builds the account.
 */
class SellableInboundFanOutTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string,mixed>> */
    private array $sent = [];

    private function adapter(): ThreeXuiAdapter
    {
        $tenant = Tenant::create([
            'slug' => 'fanout', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'https://panel.test:2053/x', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);

        // Seven inbounds on the panel; the seller sells on three of them.
        foreach ([[4, 'A', true], [5, 'B', true], [6, 'Data', true],
            [12, '8880', false], [13, 'Reality', false], [14, '8080', false], [15, 'Direct', false]] as [$ref, $name, $sale]) {
            Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name,
                'external_ref' => (string) $ref, 'protocol' => 'vless', 'sale_enabled' => $sale,
            ]);
        }

        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (str_contains($url, '/panel/api/inbounds/list')) {
                $inbounds = [];
                foreach ([4, 5, 6, 12, 13, 14, 15] as $id) {
                    $inbounds[] = ['id' => $id, 'protocol' => 'vless', 'remark' => 'in'.$id,
                        'settings' => json_encode(['clients' => []]), 'streamSettings' => json_encode(['security' => 'none'])];
                }

                return Http::response(['success' => true, 'obj' => $inbounds], 200);
            }
            if (str_contains($url, '/panel/api/clients/add')) {
                $this->sent[] = $request->data();

                return Http::response(['success' => true, 'msg' => 'added'], 200);
            }
            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => true, 'obj' => ['client' => ['email' => 'x', 'enable' => true, 'totalGB' => 0, 'expiryTime' => 0]]], 200);
            }

            return Http::response(['success' => true, 'obj' => null], 200);
        });

        return app(PanelAdapterFactory::class)->make($panel->fresh());
    }

    /** @param  list<int>  $refs */
    private function spec(bool $fanOut, array $refs, string $chosen = '4'): AccountSpec
    {
        return new AccountSpec(
            label: 'ali_5423', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: now()->addDays(30), locationRef: $chosen,
            meta: ['all_inbounds' => $fanOut, 'inbound_refs' => array_map('strval', $refs)],
        );
    }

    public function test_the_fan_out_covers_only_the_locations_the_seller_sells_on(): void
    {
        $adapter = $this->adapter();

        $adapter->createAccount($this->spec(true, [4, 5, 6]));

        $add = collect($this->sent)->first(fn ($b) => isset($b['inboundIds']));
        $this->assertSame([4, 5, 6], array_values($add['inboundIds']),
            'the four locations the seller closed must not be given away with every sale');
    }

    public function test_a_caller_that_names_no_locations_still_gets_the_whole_panel(): void
    {
        // «I did not say» must not read as «none of them» — a probe or a manual build has no
        // locations behind it and has to keep working exactly as before.
        $adapter = $this->adapter();

        $adapter->createAccount($this->spec(true, []));

        $add = collect($this->sent)->first(fn ($b) => isset($b['inboundIds']));
        $this->assertSame([4, 5, 6, 12, 13, 14, 15], array_values($add['inboundIds']));
    }

    public function test_a_seller_list_that_matches_nothing_on_the_panel_does_not_strand_the_account(): void
    {
        // A misconfiguration to surface, not to act on: an empty intersection would create a client
        // attached to no inbound, which 3x-ui accepts and which serves no configs at all.
        $adapter = $this->adapter();

        $adapter->createAccount($this->spec(true, [999]));

        $add = collect($this->sent)->first(fn ($b) => isset($b['inboundIds']));
        $this->assertSame([4, 5, 6, 12, 13, 14, 15], array_values($add['inboundIds']));
    }

    public function test_with_the_flag_off_it_is_still_the_one_chosen_location(): void
    {
        $adapter = $this->adapter();

        $adapter->createAccount($this->spec(false, [4, 5, 6], chosen: '5'));

        $add = collect($this->sent)->first(fn ($b) => isset($b['inboundIds']));
        $this->assertSame([5], array_values($add['inboundIds']));
    }

    // ── the three answers, and the plan's ticks meaning something ───────

    public function test_the_plan_mode_builds_on_exactly_the_locations_the_plan_ticks(): void
    {
        $adapter = $this->adapter();
        $panel = Panel::first();

        // «۲۵ گیگ» is sold on A and Data only; Reality and 8080 are sellable on this panel but not
        // part of THIS product. The flag could not express that: on gave five, off gave one.
        $plan = Plan::create([
            'tenant_id' => $panel->tenant_id,
            'category_id' => Category::create(['tenant_id' => $panel->tenant_id, 'name' => 'c', 'is_visible' => true])->id,
            'name' => '25GB', 'duration_days' => 30, 'data_limit_gb' => 25, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $ids = Location::where('panel_id', $panel->id)->whereIn('name', ['A', 'Data'])->pluck('id');
        $plan->locations()->syncWithoutDetaching($ids->all());
        Location::where('panel_id', $panel->id)->whereIn('name', ['Reality', '8080'])->update(['sale_enabled' => true]);

        InboundMode::save($panel, InboundMode::PLAN);
        $refs = InboundMode::refsFor(InboundMode::of($panel->fresh()), $panel->id, $plan);

        $this->assertSame(['4', '6'], $refs, 'the plan\'s own ticks, not the panel\'s sellable set');

        $adapter->createAccount($this->spec(true, array_map('intval', $refs)));
        $add = collect($this->sent)->first(fn ($b) => isset($b['inboundIds']));
        $this->assertSame([4, 6], array_values($add['inboundIds']));
    }

    public function test_the_all_mode_still_covers_every_sellable_location_of_the_panel(): void
    {
        $this->adapter();
        $panel = Panel::first();

        InboundMode::save($panel, InboundMode::ALL);

        $this->assertSame(['4', '5', '6'], InboundMode::refsFor(InboundMode::of($panel->fresh()), $panel->id));
        $this->assertTrue(InboundMode::fansOut(InboundMode::of($panel->fresh())));
    }

    public function test_a_shop_that_never_chose_keeps_the_behaviour_it_had(): void
    {
        $this->adapter();
        $panel = Panel::first();

        // No mode stored at all → one location, which is what every shop had before this existed.
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel));
        $this->assertFalse(InboundMode::fansOut(InboundMode::of($panel)));

        // …and a shop that had set the legacy boolean keeps ITS behaviour until it chooses again.
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['all_inbounds' => true])]);
        $this->assertSame(InboundMode::ALL, InboundMode::of($panel->fresh()));
    }

    public function test_a_plan_with_no_location_on_this_panel_does_not_strand_the_account(): void
    {
        $this->adapter();
        $panel = Panel::first();
        $plan = Plan::create([
            'tenant_id' => $panel->tenant_id,
            'category_id' => Category::create(['tenant_id' => $panel->tenant_id, 'name' => 'c2', 'is_visible' => true])->id,
            'name' => 'elsewhere', 'duration_days' => 30, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);

        InboundMode::save($panel, InboundMode::PLAN);

        // A catalogue mismatch degrades to the panel's sellable set rather than answering «none»,
        // which would build a client attached to no inbound at all.
        $this->assertSame(['4', '5', '6'], InboundMode::refsFor(InboundMode::PLAN, $panel->id, $plan));
    }

    // ── the button that could not answer ────────────────────────────────

    /**
     * «test connection on all panels not works!! and i see all yellow» — a shop with «📡 مانیتورینگ
     * پنل» off has no five-minute tick, so «🔌 تست اتصال» dispatched a job that returned at its first
     * guard and the admin was told «⏳ در حال بررسی اتصال… دوباره بزنید» for as long as they cared to
     * keep tapping.
     */
    public function test_an_admin_asking_for_a_reading_gets_one_even_with_monitoring_switched_off(): void
    {
        $tenant = Tenant::create([
            'slug' => 'quiet', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'switches' => ['cron_monitor' => false],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'https://panel.test:2053/x', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);
        Http::fake(['*' => Http::response(['success' => true, 'obj' => []], 200)]);

        // The five-minute tick stays silent, which is what the switch is for…
        (new CheckPanelHealthJob($panel->id))->handle(app(PanelAdapterFactory::class));
        $this->assertNull($panel->fresh()->last_health_at, 'the cron tick still respects the switch');

        // …and the admin's own tap is answered.
        (new CheckPanelHealthJob($panel->id, onDemand: true))->handle(app(PanelAdapterFactory::class));
        $this->assertNotNull($panel->fresh()->last_health_at, 'the button must produce a reading');
    }
}
