<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\LocationChange;
use App\Support\ResellerPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/** «📍 هزینه و سقف تغییر لوکیشن» — a reseller's own fee and limit, defaulting to the shop's. */
class ResellerLocationChangeTermsTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    private Location $other;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        $this->buildResellerWorld(discountPercent: 20);
        $this->shop->update(['branding' => array_merge($this->shop->branding, ['location_change_price' => 10000])]);
        $this->other = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $this->panel->id, 'name' => 'DE-2', 'external_ref' => '2', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $this->plan->locations()->sync([$this->node->id => ['price_delta' => 0], $this->other->id => ['price_delta' => 0]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function service(): Account
    {
        $user = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $this->node->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
    }

    private function move(Account $account, Location $to): ?Order
    {
        Order::where('type', 'migrate')->delete();
        $this->tap($this->sub->fresh(), "svcmigrateto:{$account->id}:{$to->id}", self::CUSTOMER);

        return Order::acrossTenants()->where('type', 'migrate')->latest('id')->first();
    }

    public function test_by_default_a_sub_bot_customer_gets_the_shops_fee_and_limit(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['max_location_changes' => 3])]);

        $policy = LocationChange::policyFor($this->sub->fresh());

        $this->assertSame(10000, $policy['fee']);
        $this->assertSame(3, $policy['max']);
        $this->assertSame(0, $policy['window']);
        $this->assertSame(10000, (int) $this->move($this->service(), $this->other)?->amount);
    }

    public function test_the_reseller_sets_their_own_fee_and_only_their_customers_pay_it(): void
    {
        $this->tap($this->sub, 'rpask:lcf:0', self::RESELLER);
        $this->say($this->sub, '15000', self::RESELLER);

        $this->assertSame(15000, LocationChange::policyFor($this->sub->fresh())['fee']);
        $this->assertSame(10000, LocationChange::policyFor($this->shop->fresh())['fee'], 'the shop and its other bots keep theirs');
        $this->assertSame(15000, (int) $this->move($this->service(), $this->other)?->amount);
    }

    public function test_a_fee_under_what_the_shop_costs_the_reseller_is_refused_and_a_stale_one_is_floored(): void
    {
        $this->tap($this->sub, 'rpask:lcf:0', self::RESELLER);
        $this->say($this->sub, '7999', self::RESELLER);
        $this->assertNull(ResellerPricing::locationTerms($this->sub->fresh())['fee'], '10000 less 20% is 8000');

        $this->say($this->sub, '8000', self::RESELLER);
        $this->assertSame(8000, LocationChange::policyFor($this->sub->fresh())['fee']);

        // The reseller's percent grows after they typed it: the floor falls, never rises past what was typed.
        $this->reseller->update(['discount_percent' => 0]);
        $this->assertSame(10000, LocationChange::policyFor($this->sub->fresh())['fee'], 'now the shop fee IS their cost');
    }

    public function test_the_limit_is_the_resellers_own_per_service_where_the_shop_has_none_and_can_be_unlimited(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['location_change_price' => 0, 'max_location_changes' => 0])]);
        $account = $this->service();

        $this->tap($this->sub, 'rpask:lcn:0', self::RESELLER);
        $this->say($this->sub, '2', self::RESELLER);
        $this->assertSame(2, LocationChange::policyFor($this->sub->fresh())['max']);

        $this->assertNotNull($this->move($account, $this->other));
        $this->assertNotNull($this->move($account->fresh(), $this->node));
        $out = $this->tap($this->sub->fresh(), "svcmigrateto:{$account->id}:{$this->other->id}", self::CUSTOMER);
        $this->assertStringContainsString('به سقف مجاز تغییر لوکیشن', $out);
        $this->assertSame(2, (int) $account->fresh()->meta['migrations']);

        $this->tap($this->sub, 'rpask:lcn:0', self::RESELLER);
        $this->say($this->sub, '0', self::RESELLER);
        $this->assertSame(0, LocationChange::policyFor($this->sub->fresh())['max'], '0 = unlimited is an answer, not unset');
    }

    public function test_the_shops_cap_binds_the_reseller_who_may_only_be_stricter(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['max_location_changes' => 3])]);

        ResellerPricing::setLocationMax($this->sub->fresh(), 0);
        $this->assertSame(3, LocationChange::policyFor($this->sub->fresh())['max'], 'unlimited cannot lift the shop cap');

        ResellerPricing::setLocationMax($this->sub->fresh(), 10);
        $this->assertSame(3, LocationChange::policyFor($this->sub->fresh())['max'], 'looser is capped');

        ResellerPricing::setLocationMax($this->sub->fresh(), 2);
        $this->assertSame(2, LocationChange::policyFor($this->sub->fresh())['max'], 'stricter wins');
    }

    public function test_the_reseller_screen_shows_the_effective_limit_and_why_it_was_capped(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['max_location_changes' => 3])]);
        ResellerPricing::setLocationMax($this->sub->fresh(), 10);

        $out = $this->tap($this->sub->fresh(), 'rprice:lc', self::RESELLER);

        $this->assertStringContainsString('سقف فروشگاه اصلی', $out);
        $this->assertStringContainsString('سقف فروشگاه اعمال می‌شود', $out);
    }

    public function test_a_windowed_limit_above_thirty_can_still_be_reached(): void
    {
        $meta = [];
        for ($i = 0; $i < 40; $i++) {
            $meta = LocationChange::recordMove($meta);
        }

        $this->assertCount(40, $meta['migration_log']);
        $account = new Account(['meta' => $meta]);
        $account->created_at = now()->subDays(100);
        $this->assertSame(40, LocationChange::movesUsed($account, ['window' => 30]));
    }

    public function test_the_move_log_is_pruned_by_age(): void
    {
        $old = now()->subDays(ResellerPricing::MAX_WINDOW_DAYS + 5)->toIso8601String();
        $recent = now()->subDays(3)->toIso8601String();

        $meta = LocationChange::recordMove(['migrations' => 2, 'migration_log' => [$old, $recent]]);

        $this->assertCount(2, $meta['migration_log']);
        $this->assertNotContains($old, $meta['migration_log']);
        $this->assertSame(3, $meta['migrations']);
    }

    public function test_a_window_without_a_log_seeds_from_the_counter_only_for_a_young_service(): void
    {
        $young = new Account(['meta' => ['migrations' => 2]]);
        $young->created_at = now()->subDays(3);
        $old = new Account(['meta' => ['migrations' => 2]]);
        $old->created_at = now()->subDays(90);

        $this->assertSame(2, LocationChange::movesUsed($young, ['window' => 7]));
        $this->assertSame(0, LocationChange::movesUsed($old, ['window' => 7]), 'moves of unknown age must not hold it at the cap forever');
        $this->assertSame(2, LocationChange::movesUsed($old, ['window' => 0]), 'no window still counts them all');
    }

    public function test_a_limit_per_period_counts_only_recent_moves(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['location_change_price' => 0])]);
        $account = $this->service();
        ResellerPricing::setLocationMax($this->sub, 1);
        $this->tap($this->sub, 'rpask:lcw:0', self::RESELLER);
        $this->say($this->sub, '7', self::RESELLER);
        $this->assertSame(7, LocationChange::policyFor($this->sub->fresh())['window']);

        $this->assertNotNull($this->move($account, $this->other));
        $this->assertCount(1, $account->fresh()->meta['migration_log']);
        $refused = $this->tap($this->sub->fresh(), "svcmigrateto:{$account->id}:{$this->node->id}", self::CUSTOMER);
        $this->assertStringContainsString('1 بار در 7 روز', $refused);

        Carbon::setTestNow(now()->addDays(8));
        $this->assertNotNull($this->move($account->fresh(), $this->node), 'the old move is outside the period');
        $this->assertSame(2, (int) $account->fresh()->meta['migrations']);
    }

    public function test_a_period_needs_an_own_limit_and_a_customer_cannot_set_anything(): void
    {
        $out = $this->tap($this->sub, 'rpask:lcw:0', self::RESELLER);
        $this->assertStringNotContainsString('rpset', $out);
        $this->assertNull(BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::RESELLER)->value('meta')['awaiting'] ?? null);

        $this->tap($this->sub, 'rpask:lcf:0', self::CUSTOMER);
        $this->say($this->sub, '99999', self::CUSTOMER);
        $this->tap($this->sub, 'rpclr:lc:0', self::CUSTOMER);
        $this->assertSame(['fee' => null, 'max' => null, 'window' => 0], ResellerPricing::locationTerms($this->sub->fresh()));
    }

    public function test_going_back_to_the_shop_terms_clears_all_three(): void
    {
        ResellerPricing::setLocationFee($this->sub, 20000);
        ResellerPricing::setLocationMax($this->sub->fresh(), 4);
        ResellerPricing::setLocationWindow($this->sub->fresh(), 30);

        $this->tap($this->sub, 'rpclr:lc:0', self::RESELLER);

        $this->assertSame(['fee' => null, 'max' => null, 'window' => 0], ResellerPricing::locationTerms($this->sub->fresh()));
        $this->assertSame(10000, LocationChange::policyFor($this->sub->fresh())['fee']);
    }
}
