<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Services\PaymentCashbackService;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

class PaymentCashbackTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        // One shared fake, and TelegramSender's per-tenant cache flushed: the admin notice goes out
        // through that cache rather than through the bot handling any update.
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** Every sendMessage text the bot produced. @return list<string> */
    private function sentTexts(): array
    {
        $texts = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $texts[] = TelegramRequests::raw($r['request']);
            }
        }

        return $texts;
    }

    /** @return array{Tenant,BotUser,null,null} a shop with one customer, ready to take a sale */
    private function shopThatSells(): array
    {
        $tenant = Tenant::create([
            'slug' => 'cb-sell-'.uniqid(), 'name' => 'Cashback', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'bot_token' => '1:T', 'bot_username' => 'cbbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 999999),
            'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);

        return [$tenant, $user, null, null];
    }

    /** A completed card sale, taken all the way through markPaid(). */
    private function sell(Tenant $tenant, BotUser $user, $plan = null, $location = null, int $amount = 500000): Order
    {
        Queue::fake();

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($order);

        return $order->fresh();
    }

    public function test_wallet_topup_principal_and_percent_cashback_are_atomic_and_idempotent(): void
    {
        Queue::fake();
        [$tenant, $user, $order, $payment] = $this->topup('card', 1000000);
        PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => 'شارژ میلیونی', 'rail' => 'card',
            'min_amount' => 1000000, 'reward_type' => 'percent', 'reward_value' => 10,
            'is_active' => true,
        ]);

        app(OrderService::class)->markPaid($order);
        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame('active', $order->fresh()->status);
        $this->assertSame(1100000, $user->fresh()->wallet_balance);
        $this->assertSame(1, PaymentCashbackRedemption::where('payment_id', $payment->id)->count());
        $this->assertSame(100000, PaymentCashbackRedemption::where('payment_id', $payment->id)->value('reward_amount'));
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->where('type', 'topup')->count());
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->where('type', 'cashback')->count());
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_highest_matching_tier_wins_and_exact_rail_beats_all_at_same_tier(): void
    {
        [$tenant] = $this->topup('gateway', 2000000);
        $this->rule($tenant, 'عمومی پایه', 'all', 0, 'percent', 2);
        $this->rule($tenant, 'عمومی میلیونی', 'all', 1000000, 'percent', 5);
        $exact = $this->rule($tenant, 'درگاه میلیونی', 'gateway', 1000000, 'percent', 10);

        $preview = app(PaymentCashbackService::class)->preview($tenant, 'gateway', 2000000);

        $this->assertSame($exact->id, $preview['rule']->id);
        $this->assertSame(200000, $preview['amount']);
    }

    public function test_fixed_reward_cap_schedule_and_tenant_scope_are_enforced(): void
    {
        [$tenant] = $this->topup('nowpay', 3000000);
        $other = Tenant::create([
            'slug' => 'other-cashback', 'name' => 'Other', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'branding' => [],
        ]);
        $this->rule($other, 'بیگانه', 'nowpay', 0, 'fixed', 999999);
        $this->rule($tenant, 'آینده', 'nowpay', 0, 'fixed', 800000, 150000, now()->addDay(), null);
        $active = $this->rule($tenant, 'فعلی', 'nowpay', 0, 'fixed', 300000, 150000);

        $preview = app(PaymentCashbackService::class)->preview($tenant, 'nowpay', 3000000);

        $this->assertSame($active->id, $preview['rule']->id);
        $this->assertSame(150000, $preview['amount']);
        $active->update(['is_active' => false]);
        $this->assertNull(app(PaymentCashbackService::class)->preview($tenant, 'nowpay', 3000000));
    }

    /**
     * Paying from the wallet earns nothing, whatever the rule says.
     *
     * Not an oversight in the rail list: crediting wallet cashback on a wallet purchase is a discount
     * wearing a loyalty badge, and a shop that wants that should price the plan lower. `wallet` and
     * `rcredit` are absent from PaymentCashbackService::RAILS, which is where the decision lives.
     */
    public function test_a_wallet_paid_purchase_earns_nothing(): void
    {
        [$tenant, $user] = $this->topup('card', 1000000);
        $this->rule($tenant, 'همه', 'all', 0, 'percent', 10, scope: 'both');
        [$order, $payment] = $this->purchase($tenant, $user, 1000000, 'wallet');

        $this->assertNull(app(PaymentCashbackService::class)->preview($tenant, 'wallet', 1000000, 'purchase'));
        $this->assertNull(app(PaymentCashbackService::class)->reward($order, $payment));
        $this->assertSame(0, $user->fresh()->wallet_balance);
    }

    // ── cashback on what the shop SELLS ─────────────────────────────────

    /**
     * The bug this was reported as: «cash back works on wallet charge and not on orders».
     *
     * The rule engine only ever asked `rewardTopup()`, so a shop that wrote «۵٪ back on card
     * payments» watched it pay on top-ups and do nothing on the sales those same cards paid for.
     */
    public function test_a_purchase_earns_cashback_when_the_rule_covers_purchases(): void
    {
        [$tenant, $user] = $this->topup('card', 1);
        $this->rule($tenant, 'خرید', 'card', 0, 'percent', 10, 999999, scope: 'purchase');
        [$order, $payment] = $this->purchase($tenant, $user, 500000, 'card');

        $redemption = app(PaymentCashbackService::class)->reward($order, $payment);

        $this->assertNotNull($redemption);
        $this->assertSame(50000, (int) $redemption->reward_amount);
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
    }

    /** A rule scoped to top-ups keeps meaning that — which is what every pre-existing rule is. */
    public function test_a_top_up_only_rule_still_ignores_purchases(): void
    {
        [$tenant, $user] = $this->topup('card', 1);
        $this->rule($tenant, 'فقط شارژ', 'card', 0, 'percent', 10, 999999, scope: 'topup');
        [$order, $payment] = $this->purchase($tenant, $user, 500000, 'card');

        $this->assertNull(app(PaymentCashbackService::class)->reward($order, $payment));
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    /**
     * A top-up that pays a purchase's shortfall («پرداخت ترکیبی») is a purchase: a «فقط شارژ کیف پول» rule paid on
     * it, so service purchases paid by card earned top-up cashback (a live shop, 11-28).
     */
    public function test_a_hybrid_top_up_is_a_purchase_for_cashback(): void
    {
        [$tenant, $user, $order, $payment] = $this->topup('card', 300000);
        [$invoice] = $this->purchase($tenant, $user, 350000, 'wallet');
        $order->update(['meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $invoice->id]]);
        $this->rule($tenant, 'فقط شارژ', 'card', 0, 'percent', 10, 999999, scope: 'topup');

        $this->assertSame(PaymentCashbackService::PURCHASE, PaymentCashbackService::scopeOf($order->fresh()));
        $this->assertNull(app(PaymentCashbackService::class)->reward($order->fresh(), $payment), 'a top-up-only rule ignores it');
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);

        $this->rule($tenant, 'خرید', 'card', 0, 'percent', 5, 999999, scope: 'purchase');
        $this->assertNotNull(app(PaymentCashbackService::class)->reward($order->fresh(), $payment), 'a purchase rule pays on it');
        $this->assertSame(15000, (int) $user->fresh()->wallet_balance, '5% of the card part');
    }

        /** …and the mirror: a purchase-only rule must not start paying on top-ups. */
    public function test_a_purchase_only_rule_ignores_top_ups(): void
    {
        [$tenant, $user, $order, $payment] = $this->topup('card', 500000);
        $this->rule($tenant, 'فقط خرید', 'card', 0, 'percent', 10, 999999, scope: 'purchase');

        $this->assertNull(app(PaymentCashbackService::class)->reward($order, $payment));
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_both_rule_pays_on_either(): void
    {
        [$tenant, $user, $topOrder, $topPayment] = $this->topup('card', 100000);
        $this->rule($tenant, 'هر دو', 'card', 0, 'percent', 10, 999999, scope: 'both');
        [$buyOrder, $buyPayment] = $this->purchase($tenant, $user, 200000, 'card');

        $this->assertNotNull(app(PaymentCashbackService::class)->reward($topOrder, $topPayment));
        $this->assertNotNull(app(PaymentCashbackService::class)->reward($buyOrder, $buyPayment));
        $this->assertSame(30000, (int) $user->fresh()->wallet_balance, '10% of each');
    }

    /** One payment, one reward — a replayed callback or a re-approved receipt must not pay twice. */
    public function test_a_purchase_is_rewarded_exactly_once(): void
    {
        [$tenant, $user] = $this->topup('card', 1);
        $this->rule($tenant, 'خرید', 'card', 0, 'percent', 10, 999999, scope: 'purchase');
        [$order, $payment] = $this->purchase($tenant, $user, 500000, 'card');

        app(PaymentCashbackService::class)->reward($order, $payment);
        app(PaymentCashbackService::class)->reward($order, $payment);

        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, PaymentCashbackRedemption::where('order_id', $order->id)->count());
    }

    /** A free trial is not a sale, so there is nothing to pay a percentage of. */
    public function test_a_trial_earns_nothing(): void
    {
        [$tenant, $user] = $this->topup('card', 1);
        $this->rule($tenant, 'خرید', 'card', 0, 'percent', 10, 999999, scope: 'both');
        [$order, $payment] = $this->purchase($tenant, $user, 500000, 'card', ['trial' => true]);

        $this->assertNull(app(PaymentCashbackService::class)->reward($order, $payment));
    }

    // ── telling both sides ──────────────────────────────────────────────

    /**
     * Cashback was the one money movement nobody was told about.
     *
     * `WalletService` announces debits and leaves credits to whichever path created them, because
     * most of them send their own tailored message. Cashback on a purchase had no such path: the
     * balance simply went up, unexplained, and the shop's owner never learned it had happened.
     */
    public function test_a_purchase_cashback_tells_the_customer_and_the_admins(): void
    {
        [$tenant, $user, $plan, $location] = $this->shopThatSells();
        $this->rule($tenant, 'کارت', 'card', 0, 'percent', 10, 999999, scope: 'purchase');

        $this->sell($tenant, $user, $plan, $location);

        $sent = $this->sentTexts();
        $this->assertNotEmpty(
            array_filter($sent, fn (string $t) => str_contains($t, 'کش‌بک به کیف پول شما اضافه شد')),
            'the customer is told their balance grew, and why',
        );
        $this->assertNotEmpty(
            array_filter($sent, fn (string $t) => str_contains($t, 'کش‌بک پرداخت شد')),
            'and the shop is told money left the till',
        );
    }

    /** A shop that muted sale alerts has said what it wants; cashback rides that switch. */
    public function test_the_admin_notice_follows_the_sales_alert_switch(): void
    {
        [$tenant, $user, $plan, $location] = $this->shopThatSells();
        $tenant->update(['switches' => ['notify_admin_sales' => false]]);
        $this->rule($tenant->fresh(), 'کارت', 'card', 0, 'percent', 10, 999999, scope: 'purchase');

        $this->sell($tenant->fresh(), $user, $plan, $location);

        $this->assertEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'کش‌بک پرداخت شد')));
        // The customer still hears about their own money.
        $this->assertNotEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'کش‌بک به کیف پول شما')));
    }

    /** No rule matched, so nothing was paid — and nothing should be announced. */
    public function test_nothing_is_announced_when_no_cashback_is_paid(): void
    {
        [$tenant, $user, $plan, $location] = $this->shopThatSells();

        $this->sell($tenant, $user, $plan, $location);

        $this->assertEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'کش‌بک')));
    }

    /** @return array{Order,Payment} a completed sale on a given rail */
    private function purchase(Tenant $tenant, BotUser $user, int $amount, string $rail, array $meta = []): array
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => $meta,
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => $rail,
            'amount' => $amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return [$order, $payment];
    }

    /** @return array{Tenant,BotUser,Order,Payment} */
    private function topup(string $rail, int $amount): array
    {
        $tenant = Tenant::create([
            'slug' => 'cashback-'.strtolower($rail).'-'.uniqid(), 'name' => 'Cashback',
            'type' => 'seller', 'currency' => 'IRT', 'status' => 'active', 'branding' => [],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 9999999), 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => $rail,
            'amount' => $amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return [$tenant, $user, $order, $payment];
    }

    private function rule(
        Tenant $tenant,
        string $name,
        string $rail,
        int $min,
        string $type,
        float $value,
        ?int $cap = null,
        mixed $startsAt = null,
        mixed $endsAt = null,
        string $scope = 'both',
    ): PaymentCashbackRule {
        return PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => $name, 'rail' => $rail, 'applies_to' => $scope,
            'min_amount' => $min, 'reward_type' => $type, 'reward_value' => $value,
            'max_reward' => $cap, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'is_active' => true,
        ]);
    }
}
