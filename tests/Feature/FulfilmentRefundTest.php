<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «💸 عودت» — the refund an admin issues when a PAID order was never fulfilled.
 *
 * It is the third of three refund paths, and the only one that used to skip two things the other
 * two (ProvisionAccountJob::refundOrder and the admin «♻️ بازپرداخت») always did: reversing the
 * reseller-credit the sale billed at markPaid, and returning the money to the rail that paid.
 */
class FulfilmentRefundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        // The sale is paid but nothing builds the service: the case «💸 عودت» exists for.
        Queue::fake();
    }

    /** @return array{parent:Tenant,sub:Tenant,plan:Plan,reseller:Reseller} */
    private function resellerShop(int $credit = 500000): array
    {
        $parent = Tenant::create([
            'slug' => 'par', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'price_reseller' => 120000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 7001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'advanced', 'credit' => $credit,
            'credit_ceiling' => 0, 'discount_percent' => 10,
        ]);

        return compact('parent', 'sub', 'plan', 'reseller');
    }

    public function test_refunding_an_unfulfilled_order_hands_the_reseller_their_credit_back(): void
    {
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller] = $this->resellerShop();

        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7100]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => [],
        ]);
        $order->payments()->create([
            'tenant_id' => $sub->id, 'rail' => 'card', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        // The sale billed the reseller the plan's reseller-cost.
        $this->assertSame(380000, (int) $reseller->fresh()->credit, '500000 - 120000 cost');
        $this->assertTrue((bool) $order->fresh()->meta['reseller_charged']);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order->fresh()));

        // Buyer made whole AND the reseller is no longer paying for an order that was handed back.
        $this->assertSame(200000, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'reseller charge reversed');
        $this->assertSame('refunded', $order->fresh()->status);
    }

    /**
     * THE RESELLER IS BILLED FOR THE NODE THE CUSTOMER ACTUALLY BOUGHT.
     *
     * A location carries a `price_delta` — the surcharge that makes a scarce server dearer — and the
     * retail price the customer pays includes it. The wholesale charge was computed with no location
     * at all, so every sale on a dearer node cost the parent seller the difference, and the more the
     * seller charged for that node the more each sale cost them.
     */
    public function test_a_dearer_location_is_billed_to_the_reseller_too(): void
    {
        ['parent' => $parent, 'sub' => $sub, 'plan' => $plan, 'reseller' => $reseller] = $this->resellerShop();

        $location = $plan->locations()->first();
        $plan->locations()->updateExistingPivot($location->id, ['price_delta' => 50000]);

        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7150]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $order->payments()->create([
            'tenant_id' => $sub->id, 'rail' => 'card', 'amount' => 250000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        // 120,000 wholesale + the 50,000 surcharge the customer paid, not 120,000 flat.
        $this->assertSame(170000, (int) $order->fresh()->meta['reseller_cost']);
        $this->assertSame(330000, (int) $reseller->fresh()->credit, '500,000 − 170,000');

        // …and the refund hands back exactly what was billed.
        $this->assertTrue(app(OrderService::class)->refundToWallet($order->fresh()));
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    public function test_the_reversal_is_idempotent_across_refund_paths(): void
    {
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller] = $this->resellerShop();

        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7101]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => [],
        ]);
        $order->payments()->create([
            'tenant_id' => $sub->id, 'rail' => 'card', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($order);

        app(OrderService::class)->refundToWallet($order->fresh());
        // A second tap, and the other path's reversal, must not mint credit from nothing.
        $this->assertFalse(app(OrderService::class)->refundToWallet($order->fresh()));
        app(OrderService::class)->reverseResellerCharge($order->fresh());

        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'reversed exactly once');
        $this->assertSame(200000, (int) $buyer->fresh()->wallet_balance, 'refunded exactly once');
    }

    public function test_a_reseller_credit_purchase_is_refunded_to_credit_not_to_a_wallet(): void
    {
        // A reseller buying for themselves in the PARENT bot, paying from prepaid credit.
        ['parent' => $parent, 'plan' => $plan, 'reseller' => $reseller] = $this->resellerShop();
        $owner = $reseller->botUser;

        $order = Order::create([
            'tenant_id' => $parent->id, 'bot_user_id' => $owner->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 120000, 'currency' => 'IRT',
            'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $parent->id, 'rail' => 'rcredit', 'amount' => 120000,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
        app(PaymentManager::class)->forRail('rcredit')->createInvoice($payment);
        $this->assertSame(380000, (int) $reseller->fresh()->credit);

        app(OrderService::class)->markPaid($order->fresh());
        $this->assertTrue(app(OrderService::class)->refundToWallet($order->fresh()));

        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'money went back to the rail that paid');
        $this->assertSame(0, (int) $owner->fresh()->wallet_balance, 'wallet must NOT be credited');
    }

    public function test_a_plain_seller_bot_refund_still_goes_to_the_wallet(): void
    {
        // Guard against over-reach: no reseller anywhere in the picture.
        $tenant = Tenant::create([
            'slug' => 'solo', 'name' => 'Solo', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7200]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'paid', 'amount' => 75000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 75000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order));
        $this->assertSame(75000, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame('refunded', $order->fresh()->status);
    }

    /**
     * «👥 کاربر اضافه» raises a 3x-ui service's concurrent-connection cap. On a service with NO
     * finite cap (ip_limit 0/null = unlimited) there is nothing to raise — applying it would turn
     * an unlimited service INTO a capped one, i.e. the customer paying to be restricted. The menu
     * refused already; the executor did not, so a crafted `svcusersset:` callback or the
     * custom-amount wizard could still create the order.
     */
    public function test_extra_users_cannot_be_sold_for_a_service_with_no_device_cap(): void
    {
        $tenant = Tenant::create([
            'slug' => 'u', 'name' => 'U', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['price_per_user' => 3000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7300]);
        $mkOrder = fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $unlimited = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $mkOrder()->id, 'external_id' => 'u1', 'status' => 'active',
            'ip_limit' => 0, 'used_traffic_bytes' => 0,
        ]);
        $capped = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $mkOrder()->id, 'external_id' => 'u2', 'status' => 'active',
            'ip_limit' => 2, 'used_traffic_bytes' => 0,
        ]);

        $make = new ReflectionMethod(ServiceTopUpScreen::class, 'devicesOrder');

        $before = Order::count();
        $this->assertNull($make->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $unlimited, $user, 5), 'unlimited devices: nothing to raise');
        $this->assertSame($before, Order::count(), 'no order, so no invoice and no charge');

        // …and the normal case is untouched.
        $this->assertIsArray($make->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $capped, $user, 5));
    }
}
