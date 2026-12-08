<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\CustomServiceScreen;
use App\Models\BotUser;
use App\Models\Order;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\WalletService;
use App\Support\ResellerPricing;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/** «🛠 تعرفهٔ سرویس دلخواه» — a reseller's own custom-build rates, never under what the build costs them. */
class ResellerCustomTariffTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        Queue::fake();
        $this->buildResellerWorld(discountPercent: 20);
        // The shop's list: 1 000 a GB, 100 a day.
        $this->shop->update(['branding' => array_merge($this->shop->branding, ['price_per_gb' => 1000, 'price_per_day' => 100]), 'switches' => ['bot' => true, 'sales' => true, 'custom_service' => true, 'service_name' => false]]);
        $this->sub->update(['switches' => ['bot' => true, 'sales' => true, 'custom_service' => true, 'service_name' => false]]);
        $buyer = $this->customer();
        TenantContext::for($this->sub, fn () => app(WalletService::class)->credit($buyer, 5_000_000, 'adjustment', 'opening balance'));
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function customer(): BotUser
    {
        return BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function quote(): array
    {
        return app(CustomServiceScreen::class)->quoteFor(
            $this->sub->fresh(), $this->customer()->fresh(), ['gb' => 10, 'days' => 30, 'location' => $this->node->id],
        );
    }

    private function tariff(int $perGb, int $perDay): void
    {
        ResellerPricing::setCustomRate($this->sub, 'gb', $perGb);
        ResellerPricing::setCustomRate($this->sub->fresh(), 'day', $perDay);
    }

    private function buildAndPay(): Order
    {
        $buyer = $this->customer();
        $buyer->update(['meta' => array_merge($buyer->meta ?? [], ['awaiting' => null, 'custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'ali']])]);
        $this->tap($this->sub->fresh(), "customloc:{$this->node->id}", self::CUSTOMER);
        $order = Order::acrossTenants()->where('tenant_id', $this->sub->id)->where('meta->custom', true)->latest('id')->firstOrFail();

        return TenantContext::for($this->sub, function () use ($order) {
            $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
            app(OrderService::class)->markPaid($order->fresh());

            return $order->fresh();
        });
    }

    public function test_the_reseller_sets_both_rates_by_typing_and_can_go_back_to_the_shops_tiers(): void
    {
        $this->assertStringContainsString('هزینهٔ شما برای هر گیگ: 800 تومان', $this->tap($this->sub, 'rprice:ct', self::RESELLER), 'the cost is shown beside the rates: 1000 less 20%');

        $this->tap($this->sub, 'rpask:ctg:0', self::RESELLER);
        $this->say($this->sub, '۳۰۰۰', self::RESELLER);
        $this->assertNull(ResellerPricing::customTariff($this->sub->fresh()), 'half a tariff is no tariff');
        $this->tap($this->sub, 'rpask:ctd:0', self::RESELLER);
        $this->say($this->sub, '200', self::RESELLER);
        $this->assertSame(['per_gb' => 3000, 'per_day' => 200], ResellerPricing::customTariff($this->sub->fresh()));

        $this->tap($this->sub, 'rpclr:ct:0', self::RESELLER);
        $this->assertNull(ResellerPricing::customTariff($this->sub->fresh()));
    }

    public function test_without_a_tariff_the_shops_price_applies_exactly_as_today(): void
    {
        $this->assertSame(13000, $this->quote()['price'], '10 GB × 1000 + 30 days × 100');
    }

    public function test_with_a_tariff_the_customer_pays_it_and_the_reseller_is_charged_the_old_wholesale(): void
    {
        $this->tariff(3000, 200);

        $this->assertSame(36000, $this->quote()['price'], '10 × 3000 + 30 × 200');

        $order = $this->buildAndPay();
        $this->assertSame(36000, (int) $order->amount);
        $this->assertSame(10400, (int) $order->meta['reseller_cost'], '13000 less 20% — the shop\'s list, untouched by the tariff');
        $this->assertSame(1_000_000 - 10400, (int) $this->reseller->fresh()->credit);
    }

    public function test_a_tariff_under_the_resellers_cost_is_floored_at_the_cost(): void
    {
        $this->tariff(500, 10);

        $this->assertSame(10400, $this->quote()['price'], '5300 would sell at a loss; the build costs 10400');
        $order = $this->buildAndPay();
        $this->assertSame(10400, (int) $order->amount);
        $this->assertSame(10400, (int) $order->meta['reseller_cost']);
    }

    public function test_the_tariff_is_for_this_bots_customers_only(): void
    {
        $this->tariff(3000, 200);

        $this->assertSame(13000, app(PricingService::class)->customPrice($this->shop, 10, 30), 'the shop list is unchanged');
        $this->assertSame(10400, app(PricingService::class)->customWholesale($this->shop, $this->reseller, 10, 30, 0), 'and so is the wholesale');
    }

    public function test_bad_rates_are_asked_again_and_a_customer_cannot_set_them(): void
    {
        $this->tap($this->sub, 'rpask:ctg:0', self::RESELLER);
        $this->say($this->sub, '0', self::RESELLER);
        $this->say($this->sub, 'abc', self::RESELLER);
        $this->say($this->sub, '-4', self::RESELLER);
        $this->assertSame(0, ResellerPricing::customRate($this->sub->fresh(), 'gb'));

        $this->tap($this->sub, 'rpask:ctg:0', self::CUSTOMER);
        $this->say($this->sub, '5000', self::CUSTOMER);
        $this->tap($this->sub, 'rpclr:ct:0', self::CUSTOMER);
        $this->assertSame(0, ResellerPricing::customRate($this->sub->fresh(), 'gb'));
    }

    public function test_the_custom_service_switch_sits_on_the_tariff_screen_and_returns_there(): void
    {
        $this->assertStringContainsString('admin:toggle:custom_service', $this->tap($this->sub, 'rprice:ct', self::RESELLER));

        $out = $this->tap($this->sub, 'admin:toggle:custom_service', self::RESELLER);

        $this->assertFalse($this->sub->fresh()->switch('custom_service', false));
        $this->assertStringContainsString('تعرفهٔ سرویس دلخواه', $out);
    }
}
