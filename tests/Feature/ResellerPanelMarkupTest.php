<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\ReplyNav;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\WalletService;
use App\Support\ResellerPricing;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/** «🖥 درصد فروش هر سرور» — a reseller's own margin per server, for their bot's customers only. */
class ResellerPanelMarkupTest extends TestCase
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

    private function customer(): BotUser
    {
        return BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function quote(): array
    {
        return app(PricingService::class)->quote($this->plan, $this->node, null, $this->customer()->fresh());
    }

    public function test_the_reseller_sets_a_percent_for_a_server_by_typing_it(): void
    {
        $this->assertStringContainsString("rpask:pan:{$this->panel->id}", $this->tap($this->sub, 'rprice:pan', self::RESELLER));

        $this->tap($this->sub, "rpask:pan:{$this->panel->id}", self::RESELLER);
        $this->say($this->sub, '۱۵', self::RESELLER);

        $this->assertSame(15.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id));
    }

    public function test_an_unset_server_keeps_todays_price_and_a_set_one_adds_the_percent_for_the_customer_only(): void
    {
        $this->assertSame(100000, $this->quote()['amount'], 'default = the shop price');

        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 15);

        $quote = $this->quote();
        $this->assertSame(115000, $quote['amount']);
        $this->assertSame(115000, $quote['list'], 'the list moves with it so no phantom discount appears');
        $this->assertNull($quote['source']);

        $shopCustomer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 9001]);
        $this->assertSame(100000, app(PricingService::class)->quote($this->plan, $this->node, null, $shopCustomer)['amount'], 'the shop and other bots are untouched');
    }

    public function test_the_shelf_button_shows_the_marked_up_price_for_that_server(): void
    {
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 10);

        $out = $this->tap($this->sub->fresh(), "buypc:{$this->panel->id}:{$this->category->id}", self::CUSTOMER);

        $this->assertStringContainsString('110,000', $out);
        $this->assertStringNotContainsString('100,000', $out);
    }

    public function test_the_shelf_button_matches_the_invoice_with_a_group_percent_and_a_node_surcharge(): void
    {
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 10);
        $this->plan->locations()->sync([$this->node->id => ['price_delta' => 20000]]);
        $group = UserGroup::create(['tenant_id' => $this->sub->id, 'name' => 'VIP', 'discount_percent' => 10]);
        $this->customer()->update(['group_id' => $group->id]);
        $buyer = $this->customer()->fresh();
        $pricing = app(PricingService::class);

        $invoice = (int) $pricing->quote($this->plan, $this->node, null, $buyer)['amount'];
        $shelf = $pricing->shelfPrices($buyer, [$this->plan], (int) $this->panel->id);

        // (100000 + 20000) less 10% = 108000, then +10% margin.
        $this->assertSame(118800, $invoice);
        $this->assertSame([$this->plan->id => $invoice], $shelf, 'the button is what the invoice asks');
    }

    public function test_a_shelf_with_no_single_server_adds_no_margin_to_a_vpn_plan(): void
    {
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 10);

        $this->assertSame([], app(PricingService::class)->shelfPrices($this->customer()->fresh(), [$this->plan]));
    }

    public function test_the_parent_charge_to_the_reseller_does_not_move_when_the_margin_does(): void
    {
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 50);

        $order = TenantContext::for($this->sub, function () {
            $buyer = $this->customer();
            app(WalletService::class)->credit($buyer, 2_000_000, 'adjustment', 'opening balance');
            $order = app(OrderService::class)->createNew($buyer, $this->plan, $this->node);
            $this->assertSame(150000, (int) $order->amount, 'the customer pays the margin');
            $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
            app(OrderService::class)->markPaid($order->fresh());

            return Order::acrossTenants()->find($order->id);
        });

        $this->assertSame(80000, (int) $order->meta['reseller_cost'], '100000 less the reseller\'s 20%, exactly as before');
        $this->assertSame(1_000_000 - 80000, (int) $this->reseller->fresh()->credit);
    }

    public function test_the_margin_can_never_price_below_the_shop(): void
    {
        $this->assertSame(100000, ResellerPricing::marked(100000, 0));
        $this->assertSame(100000, ResellerPricing::marked(100000, -30));
        $this->assertSame(0.0, ResellerPricing::clamp(-5));
        $this->assertSame((float) ResellerPricing::MAX_PERCENT, ResellerPricing::clamp(99999));
    }

    public function test_bad_input_is_asked_again_and_zero_clears_the_percent(): void
    {
        $this->tap($this->sub, "rpask:pan:{$this->panel->id}", self::RESELLER);
        $this->say($this->sub, 'abc', self::RESELLER);
        $this->assertSame(0.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id));
        $this->assertSame("rpset:pan:{$this->panel->id}", BotUser::where('telegram_id', self::RESELLER)->where('tenant_id', $this->sub->id)->value('meta')['awaiting'], 'still armed for a retry');

        $this->say($this->sub, '9999', self::RESELLER);
        $this->assertSame(0.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id), 'past the cap is refused');

        $this->say($this->sub, '20', self::RESELLER);
        $this->assertSame(20.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id));

        $this->tap($this->sub, "rpask:pan:{$this->panel->id}", self::RESELLER);
        $this->say($this->sub, '0', self::RESELLER);
        $this->assertSame([], ResellerPricing::panelPercents($this->sub->fresh()));
    }

    public function test_a_customer_cannot_open_or_answer_the_screen_and_the_shop_bot_has_none(): void
    {
        $this->tap($this->sub, "rpask:pan:{$this->panel->id}", self::CUSTOMER);
        $this->say($this->sub, '30', self::CUSTOMER);
        $this->assertSame(0.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id));

        BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail()
            ->forceFill(['meta' => ['awaiting' => "rpset:pan:{$this->panel->id}"]])->save();
        $this->say($this->sub, '30', self::CUSTOMER);
        $this->assertSame(0.0, ResellerPricing::panelPercent($this->sub->fresh(), (int) $this->panel->id), 'a typed answer from a non-admin is ignored');

        $this->assertStringContainsString('این بخش مخصوص ربات نماینده است', $this->tap($this->shop, 'rprice', self::OWNER));
        $this->assertArrayNotHasKey('reseller_pricing', (array) $this->shop->fresh()->branding);
    }

    public function test_a_server_the_bot_does_not_sell_is_refused(): void
    {
        $this->tap($this->sub, 'rpask:pan:999999', self::RESELLER);
        $this->say($this->sub, '12', self::RESELLER);

        $this->assertSame([], ResellerPricing::panelPercents($this->sub->fresh()));
    }

    public function test_the_bottom_keyboard_shows_the_same_price_as_the_button(): void
    {
        ResellerPricing::setPanelPercent($this->sub, (int) $this->panel->id, 35);

        $rows = TenantContext::for($this->sub, function () {
            $customer = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
            $context = new BotContext(Nutgram::fake(), $this->sub->fresh(), $customer);

            return (new ReflectionMethod(ReplyNav::class, 'planRows'))->invoke(app(ReplyNav::class), $context, (int) $this->panel->id, (int) $this->category->id);
        });

        $shown = (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('135,000', $shown);
        $this->assertStringNotContainsString('100,000', $shown);
    }
}
