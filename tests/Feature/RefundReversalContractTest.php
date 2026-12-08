<?php

namespace Tests\Feature;

use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\SaleReversal;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * ONE REFUND CONTRACT, whichever of the three doors the refund comes through.
 *
 * A sale pays out in two directions besides the service itself: a reseller's wholesale charge and
 * the buyer's own cashback. A refund that returns the price and none of those returns MORE than the
 * shop took in — the cashback half needs no accomplice at all: buy, refund, keep the percentage,
 * repeat.
 *
 * The three doors are the admin «♻️ بازپرداخت» (RefundService), the failed-fulfilment refund
 * (OrderService::refundToWallet) and the provisioning job's compensating refund. They reversed
 * different subsets, so this pins the behaviour they now share.
 */
class RefundReversalContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        // These are about what a refund gives BACK, not about what provisioning does; the shop here
        // deliberately has no panel, so leaving the job to run inline would fail every sale before
        // there was anything to refund.
        Queue::fake();
    }

    /**
     * A shop, a plan, a buyer, and a 10% cashback rule on the card rail.
     *
     * @return array{tenant:Tenant,plan:Plan,buyer:BotUser}
     */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'aff', 'name' => 'Aff', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);

        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8002]);

        PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => 'Card 10%', 'rail' => 'card',
            'applies_to' => 'both', 'reward_type' => 'percent', 'reward_value' => 10,
            'min_amount' => 0, 'is_active' => true,
        ]);

        return compact('tenant', 'plan', 'buyer');
    }

    /** A paid order carrying a cashback, ready to be refunded. */
    private function paidOrder(Tenant $tenant, Plan $plan, BotUser $buyer): Order
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 100000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        return $order->fresh();
    }

    private function assertSaleRewarded(Order $order, BotUser $buyer): void
    {
        $this->assertSame(10000, (int) $buyer->fresh()->wallet_balance, 'the buyer earned 10% cashback');
        $this->assertTrue(PaymentCashbackRedemption::where('order_id', $order->id)->exists());
    }

    public function test_the_admin_refund_takes_back_the_cashback(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);
        $this->assertSaleRewarded($order, $buyer);

        $result = app(RefundService::class)->refund($order, deleteService: false);

        $this->assertNotNull($result);
        // 10,000 cashback + 100,000 refund − 10,000 clawed back.
        $this->assertSame(100000, (int) $buyer->fresh()->wallet_balance, 'the price back, and only the price');
        $this->assertFalse(PaymentCashbackRedemption::where('order_id', $order->id)->exists());
    }

    public function test_the_failed_fulfilment_refund_reverses_the_same_things(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);
        $this->assertSaleRewarded($order, $buyer);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order));

        $this->assertSame(100000, (int) $buyer->fresh()->wallet_balance);
    }

    public function test_the_provisioning_jobs_refund_reverses_the_same_things(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);
        $order->update(['status' => 'failed']);

        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($order->fresh()));

        $this->assertSame(100000, (int) $buyer->fresh()->wallet_balance);
    }

    /**
     * The two doors stamp different flags — `refunded` and `ff_refunded` — and each used to read
     * only its own. A refund that has already happened must be refused by BOTH, or an admin who
     * taps one button after the other pays the customer twice for one order.
     */
    public function test_one_paths_refund_is_seen_by_the_others(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order));
        $paid = (int) $buyer->fresh()->wallet_balance;

        $this->assertSame(ProvisionAccountJob::ALREADY_REFUNDED, ProvisionAccountJob::refundOrder($order->fresh()));
        $this->assertNull(app(RefundService::class)->refund($order->fresh(), deleteService: false));

        $this->assertSame($paid, (int) $buyer->fresh()->wallet_balance, 'refunded exactly once');
    }

    /**
     * SPENDING THE CASHBACK FIRST MUST NOT SAVE IT.
     *
     * «Buy, spend the reward, ask for a refund» is the version of this a customer can run on
     * purpose, and it is what makes the ORDER of the two movements matter: reclaim before the refund
     * lands and an emptied wallet gives nothing back, so the reward survives the sale it was paid
     * for. Reclaimed afterwards it comes out of the refund itself, and the customer is left with what
     * they paid, less the reward they had already spent elsewhere.
     */
    public function test_spending_the_cashback_first_does_not_save_it_from_the_refund(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);

        // The buyer spends 6,000 of their 10,000 cashback on something else.
        app(WalletService::class)->debit($buyer, 6000, 'purchase');
        $this->assertSame(4000, (int) $buyer->fresh()->wallet_balance);

        $this->assertNotNull(app(RefundService::class)->refund($order, deleteService: false));

        // 4,000 + 100,000 refunded − the whole 10,000 reward.
        $this->assertSame(94000, (int) $buyer->fresh()->wallet_balance, 'the price back, the reward gone');
    }

    /**
     * A PARTIAL refund reclaims a matching share of the reward, not all of it.
     *
     * Half the price back while taking the whole cashback would make a partial refund cost the
     * customer money on a service they genuinely used half of. (The reseller charge cannot be
     * divided this way, which is why an order carrying it is offered the full refund only — see
     * RefundService::partialBlocked.)
     */
    public function test_a_partial_refund_reclaims_a_matching_share_of_the_cashback(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();

        $order = $this->paidOrder($tenant, $plan, $buyer->fresh());
        $this->assertSame(10000, (int) $buyer->fresh()->wallet_balance, '10% cashback');

        $result = app(RefundService::class)->refund($order, deleteService: false, amount: 40000);

        $this->assertSame(40000, $result['amount']);
        $this->assertTrue($result['partial']);
        // 10,000 + 40,000 refunded − 4,000 (40% of the reward).
        $this->assertSame(46000, (int) $buyer->fresh()->wallet_balance);
    }

    /** A refund with nothing paid out behind it must not invent a claw-back. */
    public function test_an_ordinary_refund_is_untouched_by_all_of_this(): void
    {
        $tenant = Tenant::create([
            'slug' => 'plain', 'name' => 'Plain', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8100]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'paid', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $this->assertNotNull(app(RefundService::class)->refund($order, deleteService: false));
        $this->assertSame(50000, (int) $buyer->fresh()->wallet_balance);
    }

    public function test_a_refund_of_an_unfulfilled_order_gives_the_buyer_bonus_back(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'referral_reward_mode' => 'days',
            'referral_reward_days' => 5,
        ])]);
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8111]);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 8112,
            'referrer_id' => $referrer->id,
        ]);

        $order = $this->paidOrder($tenant, $plan, $buyer);

        $this->assertTrue((bool) ($buyer->fresh()->meta['referral_buyer_bonus'] ?? false));
        $this->assertSame(5, (int) ($order->fresh()->meta['bonus_days'] ?? 0));

        $result = app(RefundService::class)->refund($order, deleteService: false);
        $this->assertNotNull($result);
        $this->assertArrayNotHasKey('referral_buyer_bonus', $buyer->fresh()->meta ?? []);
    }

    // ── the welcome days and «➕ روز بیشتر» share `bonus_days` ───────────────────────────────

    /** A days-reward shop and a buyer a customer invited. @return array{tenant:Tenant,plan:Plan,buyer:BotUser} */
    private function welcomeWorld(): array
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'referral_reward_mode' => 'days',
            'referral_reward_days' => 5,
        ])]);
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8111]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8112, 'referrer_id' => $referrer->id]);

        return compact('tenant', 'plan', 'buyer');
    }

    /** A paid order with «➕ ۷ روز بیشتر» taken on its invoice — an add-on bought on the invoice. */
    private function paidOrderWithExtraDays(Tenant $tenant, Plan $plan, BotUser $buyer): Order
    {
        $bump = ['kind' => 'days', 'amount' => 7, 'price' => 4900, 'full' => 7000, 'saved' => 2100];
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 104900, 'currency' => 'IRT',
            'meta' => ['bump' => $bump, 'bonus_days' => 7, 'base_amount' => 104900],
        ]);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 104900,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        return $order->fresh();
    }

    /**
     * The welcome is ADDED to the add-on, not written over it: the stamp used to set `bonus_days`
     * to the welcome's five, and the seven days the customer had just paid for were never built.
     */
    public function test_a_referred_first_buyer_who_took_extra_days_gets_both(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->welcomeWorld();

        $order = $this->paidOrderWithExtraDays($tenant, $plan, $buyer);

        $this->assertSame(12, (int) $order->meta['bonus_days'], '7 bought + 5 welcome');
        $this->assertSame(5, (int) $order->meta['referral_bonus_days'], 'the gift is known apart from the add-on');
        $this->assertTrue((bool) ($buyer->fresh()->meta['referral_buyer_bonus'] ?? false));
    }

    /**
     * That order failing hands the welcome back — ONCE. Reversal is safe to call twice, and by the
     * second call the customer can have claimed the welcome again on the purchase they made with
     * the refund; that claim is not this order's to release.
     */
    public function test_a_failed_order_with_both_releases_the_welcome_exactly_once(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->welcomeWorld();
        $order = $this->paidOrderWithExtraDays($tenant, $plan, $buyer);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order));
        $this->assertArrayNotHasKey('referral_buyer_bonus', $buyer->fresh()->meta ?? [], 'never delivered, so given back');

        $again = $this->paidOrder($tenant, $plan, $buyer->fresh());
        $this->assertSame(5, (int) $again->meta['referral_bonus_days'], 'the next purchase gets it instead');

        app(SaleReversal::class)->reverse($order->fresh());

        $this->assertTrue((bool) ($buyer->fresh()->meta['referral_buyer_bonus'] ?? false), "the later claim is not the failed order's to undo");
    }

    /**
     * An order that carried only the add-on never claimed the welcome, so it has none to give back:
     * read off `bonus_days > 0`, its refund released the welcome spent on an EARLIER purchase.
     */
    public function test_an_order_with_only_extra_days_does_not_release_an_earlier_welcome(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->welcomeWorld();
        $buyer->forceFill(['meta' => ['referral_buyer_bonus' => true]])->save();   // spent on an earlier purchase

        $order = $this->paidOrderWithExtraDays($tenant, $plan, $buyer);
        $this->assertSame(7, (int) $order->meta['bonus_days'], 'no second welcome on this one');
        $this->assertArrayNotHasKey('referral_bonus_days', $order->meta);

        $this->assertNotNull(app(RefundService::class)->refund($order, deleteService: false));

        $this->assertTrue((bool) ($buyer->fresh()->meta['referral_buyer_bonus'] ?? false));
    }

    /**
     * Orders written before the welcome had its own key carry `bonus_days` only. With no add-on on
     * the invoice every one of those days was the welcome's; with a day add-on, the old stamp had
     * overwritten the add-on's days, so a figure other than the add-on's is the welcome's.
     */
    public function test_a_legacy_order_still_gives_the_welcome_back(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->welcomeWorld();
        $bump = ['kind' => 'days', 'amount' => 7, 'price' => 4900, 'full' => 7000, 'saved' => 2100];

        foreach (['no add-on' => ['bonus_days' => 5], 'overwritten add-on' => ['bump' => $bump, 'bonus_days' => 5]] as $case => $meta) {
            $buyer->forceFill(['meta' => ['referral_buyer_bonus' => true]])->save();
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
                'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => $meta,
            ]);
            Payment::create([
                'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 100000,
                'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
            ]);

            $this->assertNotNull(app(RefundService::class)->refund($order, deleteService: false), $case);
            $this->assertArrayNotHasKey('referral_buyer_bonus', $buyer->fresh()->meta ?? [], $case);
        }
    }

    public function test_the_refund_outcome_names_the_cashback_that_was_clawed(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = $this->paidOrder($tenant, $plan, $buyer);

        $result = app(RefundService::class)->refund($order, deleteService: false);

        $this->assertSame(10000, $result['clawed']);
        $this->assertStringContainsString('10,000', RefundService::clawbackNote($result));
    }

    public function test_retry_says_busy_when_provision_is_already_in_flight(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'buyer' => $buyer] = $this->world();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $this->assertSame('started', app(OrderService::class)->retryFulfilment($order));
        $this->assertSame('busy', app(OrderService::class)->retryFulfilment($order->fresh()));
    }
}
