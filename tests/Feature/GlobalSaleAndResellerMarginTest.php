<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\WalletService;
use App\Support\GlobalDiscount;
use App\Support\ResellerPricing;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/**
 * The shop-wide sale and a reseller's margin together (release v2.22.0): the sale never reaches a sub-bot customer
 * (the reseller pays wholesale unchanged), the margin is added last, and the parent's wholesale debit is the same
 * with either one set.
 */
class GlobalSaleAndResellerMarginTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function subCustomer(): BotUser
    {
        return BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    public function test_the_parents_sale_does_not_reach_the_sub_bot_and_the_margin_still_applies(): void
    {
        GlobalDiscount::save($this->shop, 50, 0);
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 10);
        $pricing = app(PricingService::class);
        $buyer = $this->subCustomer()->fresh();

        $this->assertSame(110000, (int) $pricing->quote($this->plan->fresh(), $this->node, null, $buyer)['amount']);
        $this->assertSame([$this->plan->id => 110000], $pricing->shelfPrices($buyer, [$this->plan->fresh()], (int) $this->panel->id), 'the button agrees');

        $shopCustomer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 9002]);
        $this->assertSame(50000, (int) $pricing->quote($this->plan->fresh(), $this->node, null, $shopCustomer->fresh())['amount'], 'the shop customer gets the sale');
    }

    public function test_the_wholesale_debit_is_the_same_with_the_sale_and_the_margin_both_set(): void
    {
        GlobalDiscount::save($this->shop, 50, 0);
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 50);

        $order = TenantContext::for($this->sub, function () {
            $buyer = $this->subCustomer();
            app(WalletService::class)->credit($buyer, 2_000_000, 'adjustment', 'opening balance');
            $order = app(OrderService::class)->createNew($buyer, $this->plan->fresh(), $this->node);
            $this->assertSame(150000, (int) $order->amount);
            $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
            app(OrderService::class)->markPaid($order->fresh());

            return Order::acrossTenants()->find($order->id);
        });

        $this->assertSame(80000, (int) $order->meta['reseller_cost']);
    }
}
