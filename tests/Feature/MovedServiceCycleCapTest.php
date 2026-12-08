<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\CycleCap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «تغییر لوکیشن» × «نوع ریست حجم»: a moved service keeps its leftover for the current cycle, and at the
 * next cycle boundary its cap goes back to the full per-cycle cap — never farmed by moving, never
 * stuck at the leftover (or the 0.001 GB token cap) for every month after.
 */
class MovedServiceCycleCapTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$dataLimits = [];
        FakePanelAdapter::$failSetDataLimit = false;
        $this->tenant = Tenant::create([
            'slug' => 'mcc'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:MCC', 'bot_username' => 'mccbot', 'branding' => ['name' => 'Shop'],
        ]);
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$failSetDataLimit = false;
        parent::tearDown();
    }

    /** @return array{0:Plan,1:Location} */
    private function plan(array $attrs = []): array
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'name' => 'P'.random_int(1, 99999), 'type' => 'marzban',
            'base_url' => 'https://p'.random_int(1, 99999).'.test', 'username' => 'a', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => '1m'], ['is_visible' => true]);
        $location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'external_ref' => '1', 'name' => 'L', 'sale_enabled' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '۵۰ گیگ ماهانه',
            'duration_days' => 90, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true, 'data_reset' => 'month',
        ], $attrs));
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return [$plan, $location];
    }

    /** A monthly 50 GB service with 40 GB used, moved to another server. */
    private function moved(array $planAttrs = []): Account
    {
        [$plan, $location] = $this->plan($planAttrs);
        $buyer = BotUser::firstOrCreate(['tenant_id' => $this->tenant->id, 'telegram_id' => 8102], ['first_name' => 'B']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $account = app(ProvisioningService::class)->provision($order);
        $account->update(['used_traffic_bytes' => 40 * 1073741824]);

        [, $target] = $this->plan(['name' => 'مقصد']);
        $move = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $target->id],
        ]);
        app(ProvisioningService::class)->migrate($move);

        return $account->fresh();
    }

    public function test_the_move_keeps_the_leftover_now_and_stamps_the_full_cap_for_the_next_cycle(): void
    {
        $account = $this->moved();

        $this->assertEqualsWithDelta(10.0, (float) $account->data_limit_gb, 0.01, 'no fresh allowance by moving');
        $this->assertEqualsWithDelta(50.0, (float) $account->meta[CycleCap::CAP], 0.01);
        $at = Carbon::parse($account->meta[CycleCap::AT]);
        $this->assertTrue($at->between(now()->addMonthNoOverflow()->subMinute(), now()->addMonthNoOverflow()->addMinute()));
        $this->assertStringEndsWith('+03:30', $account->meta[CycleCap::AT], 'stamped in the shop\'s clock');
    }

    public function test_the_sweep_restores_the_full_cap_only_once_the_cycle_has_turned(): void
    {
        $account = $this->moved();

        $this->artisan('bot:restore-cycle-caps')->assertSuccessful();
        $this->assertEqualsWithDelta(10.0, (float) $account->fresh()->data_limit_gb, 0.01, 'restored before the cycle ended');

        $this->travel(32)->days();
        $this->artisan('bot:restore-cycle-caps')->assertSuccessful();

        $account->refresh();
        $this->assertEqualsWithDelta(50.0, (float) $account->data_limit_gb, 0.01);
        $this->assertEqualsWithDelta(50.0, (float) FakePanelAdapter::$dataLimits[$account->external_id], 0.01, 'the panel was not told');
        $this->assertArrayNotHasKey(CycleCap::AT, $account->meta ?? [], 'it would be restored again every run');
    }

    public function test_volume_bought_after_the_move_is_kept_on_top_of_the_restored_cap(): void
    {
        $account = $this->moved();
        $account->update(['data_limit_gb' => 15]);   // «➕ ۵ گیگ» bought on the leftover

        $this->travel(32)->days();
        $this->artisan('bot:restore-cycle-caps');

        $this->assertEqualsWithDelta(55.0, (float) $account->fresh()->data_limit_gb, 0.01);
    }

    public function test_a_failed_panel_write_keeps_the_stamp_for_the_next_run(): void
    {
        $account = $this->moved();
        $this->travel(32)->days();
        FakePanelAdapter::$failSetDataLimit = true;

        $this->artisan('bot:restore-cycle-caps');

        $this->assertArrayHasKey(CycleCap::AT, $account->fresh()->meta);
        $this->assertEqualsWithDelta(10.0, (float) $account->fresh()->data_limit_gb, 0.01);
    }

    public function test_a_suspended_shop_is_not_swept(): void
    {
        $account = $this->moved();
        $this->tenant->update(['status' => 'suspended']);
        $this->travel(32)->days();

        $this->artisan('bot:restore-cycle-caps');

        $this->assertEqualsWithDelta(10.0, (float) $account->fresh()->data_limit_gb, 0.01);
    }

    public function test_a_plan_without_a_cycle_is_not_stamped(): void
    {
        $account = $this->moved(['data_reset' => null]);

        $this->assertArrayNotHasKey(CycleCap::AT, $account->meta ?? []);
    }

    public function test_a_renewal_that_resets_the_volume_drops_the_pending_restore(): void
    {
        $account = $this->moved();
        $renew = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $account->order->plan_id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);
        app(ProvisioningService::class)->renew($renew);

        $this->assertArrayNotHasKey(CycleCap::AT, $account->fresh()->meta ?? []);
    }
}
