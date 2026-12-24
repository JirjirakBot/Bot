<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «پرداخت ترکیبی» — 40 000 out of the wallet, the other 60 000 on a card.
 *
 * The wallet used to be all-or-nothing: a customer with 40 000 looking at a 100 000 invoice was sent
 * to the top-up screen, where they had to work out that 60 000 was the number, type it, pay it, find
 * their way back to the order and pay again. Five steps, two of them arithmetic, and nothing on
 * screen said the two halves could be combined at all.
 *
 * The shortfall is charged as a TOP-UP rather than as a part-payment of the order, deliberately: the
 * money path keeps one meaning of «this order is paid», and the order then settles from the wallet
 * the way any wallet payment does. What is pinned here is that connection — the credit lands, the
 * order pays itself, exactly once — and that the coupon is still inside the amount it works from.
 */
class HybridPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7100;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'hyb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:HYB', 'bot_username' => 'hybbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function fund(Tenant $tenant, int $amount): BotUser
    {
        $user = $this->customer($tenant);
        app(WalletService::class)->credit($user, $amount, 'adjustment', 'test');

        return $user->fresh();
    }

    private function plan(Tenant $tenant, int $price): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'د'], ['is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پلن',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => $price,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);
    }

    private function order(Tenant $tenant, int $amount, array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $this->customer($tenant)->id,
            'plan_id' => $this->plan($tenant, $amount)->id,
            'type' => 'new',
            'status' => 'pending',
            'amount' => $amount,
            'currency' => 'IRT',
            'meta' => $meta,
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** Confirm a card payment on an order the way the review screen does, and fulfil it. */
    private function confirmCard(Order $order): void
    {
        $payment = $order->payments()->create([
            'tenant_id' => $order->tenant_id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => $order->currency,
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $this->assertInstanceOf(Payment::class, $payment);

        app(OrderService::class)->markPaid($order->fresh());
    }

    // ── the offer ──────────────────────────────────────────────────────

    /** A customer with something in the wallet is offered the combination, with the number in it. */
    public function test_a_short_wallet_offers_the_hybrid_payment(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);

        $out = $this->tap($tenant, "wconfirm:{$order->id}");

        $this->assertStringContainsString("hybrid:{$order->id}", $out);
        $this->assertStringContainsString('60,000', $out, 'the remainder is stated, not left as homework');
    }

    /** An empty wallet has nothing to combine: that customer is offered the plain top-up. */
    public function test_an_empty_wallet_is_not_offered_a_hybrid_payment(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant, 100000);

        $out = $this->tap($tenant, "wconfirm:{$order->id}");

        $this->assertStringNotContainsString('hybrid:', $out);
        $this->assertStringContainsString('wallet:topup', $out);
    }

    /** The server was switched off while the card receipt waited: the money stays in the wallet. */
    public function test_a_renewal_on_a_panel_closed_since_is_not_settled(): void
    {
        $tenant = $this->shop();
        $user = $this->fund($tenant, 40000);
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $order = $this->order($tenant, 100000);
        $account = Account::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id, 'panel_id' => $panel->id,
            'external_id' => 'svc', 'status' => 'active', 'expires_at' => now()->addDay()]);
        $order->update(['type' => 'renew', 'meta' => ['account_id' => $account->id]]);
        $topup = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 60000,
            'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id]]);
        $panel->update(['status' => 'disabled']);

        $this->confirmCard($topup);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
    }

    /** Extra volume the same: the server went off between the split payment and its approval. */
    public function test_extra_volume_on_a_panel_switched_off_since_is_not_settled(): void
    {
        $tenant = $this->shop();
        $user = $this->fund($tenant, 40000);
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $order = $this->order($tenant, 100000);
        $account = Account::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id, 'panel_id' => $panel->id,
            'external_id' => 'svc', 'status' => 'active', 'expires_at' => now()->addDay()]);
        $order->update(['type' => 'topup', 'plan_id' => null, 'meta' => ['account_id' => $account->id, 'add_gb' => 10]]);
        $topup = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 60000,
            'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id]]);
        $panel->update(['status' => 'disabled']);

        $this->confirmCard($topup);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
    }

    // ── the top-up it raises ───────────────────────────────────────────

    public function test_the_hybrid_raises_a_top_up_for_exactly_the_shortfall(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);

        $this->tap($tenant, "hybrid:{$order->id}");

        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();
        $this->assertSame(60000, (int) $topup->amount);
        $this->assertSame($order->id, (int) $topup->meta['then_pay_order']);
        $this->assertTrue((bool) $topup->meta['wallet_topup']);
        $this->assertSame($topup->id, (int) $order->fresh()->meta['hybrid_topup_order']);
    }

    /**
     * Re-amounting the shortfall retires the stale invoices — never one a human is already looking
     * at. A TXID or a receipt on the row is money the customer says they sent; failing the row would
     * strand it (the approval finds nothing pending, the TXID stays locked to a dead row).
     */
    public function test_re_amounting_the_shortfall_never_retires_a_payment_under_review(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);
        $this->tap($tenant, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();

        $claimed = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'cryptowallet', 'amount' => 60000, 'currency' => 'IRT', 'status' => 'pending', 'txid' => str_repeat('a', 64)]);
        $receipted = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);
        $stale = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000, 'currency' => 'IRT', 'status' => 'pending', 'expected_amount' => 60123]);

        $this->fund($tenant, 10000);   // the wallet grew: the shortfall is 50,000 now
        $this->tap($tenant, "hybrid:{$order->id}");

        $this->assertSame(50000, (int) $topup->fresh()->amount);
        $this->assertSame('failed', $stale->fresh()->status, 'the stale demand is retired');
        $this->assertSame('pending', $claimed->fresh()->status, 'a TXID is a transfer waiting on a human');
        $this->assertSame(str_repeat('a', 64), $claimed->fresh()->txid);
        $this->assertSame('pending', $receipted->fresh()->status, 'and so is a receipt');
    }

    /** Two taps must not leave the customer with two demands for the same money. */
    public function test_tapping_twice_reuses_the_same_top_up(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);

        $this->tap($tenant, "hybrid:{$order->id}");
        $this->tap($tenant, "hybrid:{$order->id}");

        $this->assertSame(1, Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->count());
    }

    /** A balance that has since grown enough is not a hybrid any more — it is a wallet payment. */
    public function test_a_wallet_that_now_covers_it_falls_through_to_the_ordinary_confirm(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 100000);
        $order = $this->order($tenant, 100000);

        $out = $this->tap($tenant, "hybrid:{$order->id}");

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->count());
        $this->assertStringContainsString("pay:{$order->id}:wallet", $out);
    }

    // ── settlement ─────────────────────────────────────────────────────

    /**
     * The whole point: paying the shortfall pays the order, with no further tap.
     */
    public function test_confirming_the_shortfall_settles_the_order_from_the_wallet(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);
        $this->tap($tenant, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();

        $this->confirmCard($topup);

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(0, (int) $this->customer($tenant)->wallet_balance, '40k + 60k in, 100k out');
        $this->assertSame(1, $order->fresh()->payments()->where('rail', 'wallet')->where('status', 'confirmed')->count());
    }

    /** A coupon is applied to the order before this screen, so the shortfall is the discounted one. */
    public function test_a_discounted_order_only_asks_for_the_discounted_remainder(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'OFF20', 'type' => 'percent',
            'value' => 20, 'is_active' => true,
        ]);
        // What the invoice does once a code is applied: the order carries the reduced amount.
        $order = $this->order($tenant, 80000, ['discount_code_id' => $code->id, 'discount_amount' => 20000]);

        $this->tap($tenant, "hybrid:{$order->id}");

        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();
        $this->assertSame(40000, (int) $topup->amount, '80,000 due − 40,000 in the wallet');

        $this->confirmCard($topup);

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(0, (int) $this->customer($tenant)->wallet_balance);
    }

    /** An order that was cancelled or paid another way leaves the credit alone in the wallet. */
    public function test_a_vanished_order_leaves_the_money_in_the_wallet(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);
        $this->tap($tenant, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();

        $order->update(['status' => 'canceled']);
        $this->confirmCard($topup);

        $this->assertSame(100000, (int) $this->customer($tenant)->wallet_balance, 'credited, not spent');
        $this->assertSame('canceled', $order->fresh()->status);
    }

    /**
     * A price that moved up between the two steps: the credit stands and the order waits.
     *
     * The customer is never out of pocket — that is the property this flow has to keep, because the
     * two halves are separated by however long a bank transfer takes.
     */
    public function test_a_shortfall_that_no_longer_covers_the_order_keeps_the_credit(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $order = $this->order($tenant, 100000);
        $this->tap($tenant, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();

        $order->update(['amount' => 250000]);
        $this->confirmCard($topup);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(100000, (int) $this->customer($tenant)->wallet_balance);
    }

    /** Somebody else's order id in the callback settles nothing. */
    public function test_a_top_up_cannot_settle_another_customers_order(): void
    {
        $tenant = $this->shop();
        $this->fund($tenant, 40000);
        $stranger = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7999, 'first_name' => 'S']);
        $theirs = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 10000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $order = $this->order($tenant, 100000);
        $this->tap($tenant, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();
        $topup->update(['meta' => array_merge($topup->meta, ['then_pay_order' => $theirs->id])]);

        $this->confirmCard($topup);

        $this->assertSame('pending', $theirs->fresh()->status);
        $this->assertSame(100000, (int) $this->customer($tenant)->wallet_balance);
    }
}
