<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Support\ResellerCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/** «💳 پرداخت مستقیم با درگاه» — an advanced reseller at their debt ceiling pays that purchase by gateway. */
class ResellerDirectGatewayPaymentTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        $this->buildResellerWorld(discountPercent: 20);
        // Advanced, 100 000 of debt allowed, 50 000 already owed: 50 000 spendable against an 80 000 service.
        $this->reseller->update(['tier' => 'advanced', 'credit_ceiling' => 100000, 'credit' => -50000]);
        $this->shop->update(['payment_config' => ['gateway' => ['merchant_id' => 'merchant-abc']]]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function shortage(): string
    {
        $this->tap($this->sub->fresh(), "rbuyplan:{$this->plan->id}", self::RESELLER);

        return $this->tap($this->sub->fresh(), "rbuyloc:{$this->plan->id}:{$this->node->id}", self::RESELLER);
    }

    public function test_in_the_sub_bot_a_shortage_offers_the_gateway_link_beside_the_top_up(): void
    {
        $out = $this->shortage();

        $this->assertStringContainsString('پرداخت مستقیم با درگاه', $out);
        $this->assertStringContainsString("https://t.me/rfxbot?start=rbuy_{$this->plan->id}_{$this->node->id}", $out);
        $this->assertStringContainsString('https://t.me/rfxbot?start=menu_reseller', $out, 'the top-up stays');
        $this->assertSame(-50000, (int) $this->reseller->fresh()->credit, 'nothing was charged');
    }

    public function test_it_is_offered_only_to_an_advanced_reseller_and_only_with_a_gateway(): void
    {
        $this->reseller->update(['tier' => 'normal', 'credit' => 0, 'credit_ceiling' => 0]);
        $this->assertStringNotContainsString('پرداخت مستقیم با درگاه', $this->shortage(), 'a prepaid reseller tops up');

        $this->reseller->update(['tier' => 'advanced', 'credit' => -50000, 'credit_ceiling' => 100000]);
        $this->shop->update(['payment_config' => []]);
        $out = $this->shortage();
        $this->assertStringNotContainsString('پرداخت مستقیم با درگاه', $out, 'no gateway configured');
        $this->assertStringContainsString('menu_reseller', $out);

        $this->shop->update(['payment_config' => ['gateway' => ['merchant_id' => 'm']], 'switches' => ['bot' => true, 'sales' => true, 'payment_gateway' => false]]);
        $this->assertNull(ResellerCredit::directRail($this->shop->fresh(), $this->reseller->fresh()), 'the shop switched the gateway off');
    }

    public function test_the_link_opens_the_shops_invoice_for_that_service_at_the_resellers_price(): void
    {
        $this->say($this->shop, "/start rbuy_{$this->plan->id}_{$this->node->id}", self::RESELLER);

        $order = Order::acrossTenants()->where('tenant_id', $this->shop->id)->where('plan_id', $this->plan->id)->firstOrFail();
        $this->assertSame(80000, (int) $order->amount, 'wholesale: 100000 less 20%');
        $this->assertSame('pending', $order->status);
    }

    public function test_the_link_does_nothing_for_anybody_who_is_not_a_trading_reseller(): void
    {
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 9100, 'first_name' => 'X']);

        $this->say($this->shop, "/start rbuy_{$this->plan->id}_{$this->node->id}", 9100);

        $this->assertSame(0, Order::acrossTenants()->where('tenant_id', $this->shop->id)->count());
    }

    public function test_in_the_shops_bot_the_credit_refusal_offers_the_gateway_for_the_same_order(): void
    {
        $this->tap($this->shop, "buypp:{$this->node->panel_id}:{$this->plan->id}", self::RESELLER);
        $order = Order::acrossTenants()->where('tenant_id', $this->shop->id)->firstOrFail();

        $out = $this->tap($this->shop, "pay:{$order->id}:rcredit", self::RESELLER);

        $this->assertStringContainsString('اعتبار نمایندگی کافی نیست', $out);
        $this->assertStringContainsString("pay:{$order->id}:gateway", $out);
        $this->assertSame(-50000, (int) $this->reseller->fresh()->credit);

        // The button is the ordinary gateway rail of the same order: tapping it opens a payment on it.
        $this->tap($this->shop, "pay:{$order->id}:gateway", self::RESELLER);
        $this->assertSame(1, Payment::where('order_id', $order->id)->where('rail', 'gateway')->count());
    }

    public function test_a_normal_reseller_in_the_shops_bot_sees_no_gateway_button_on_the_refusal(): void
    {
        $this->reseller->update(['tier' => 'normal', 'credit' => 1000, 'credit_ceiling' => 0]);
        $this->tap($this->shop, "buypp:{$this->node->panel_id}:{$this->plan->id}", self::RESELLER);
        $order = Order::acrossTenants()->where('tenant_id', $this->shop->id)->firstOrFail();

        $out = $this->tap($this->shop, "pay:{$order->id}:rcredit", self::RESELLER);

        $this->assertStringContainsString('اعتبار نمایندگی کافی نیست', $out);
        $this->assertStringNotContainsString("pay:{$order->id}:gateway", $out);
    }
}
