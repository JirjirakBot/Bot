<?php

namespace Tests\Feature;

use App\Bot\Screens\BuyScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Payments\Providers\CardToCardProvider;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The three ways a customer pays, end to end, with the invariants each must keep:
 *
 *  A. wallet only            — debited once, never below zero, one provisioning job
 *  B. card-to-card           — an admin's approval confirms the invoice once; a replayed approval
 *                              changes nothing, and two open invoices never share a figure
 *  C. wallet + card for the  — the card top-up is credited, THEN the order is paid from the wallet;
 *     remainder ("hybrid")     money spent elsewhere meanwhile leaves the credit in the wallet and the
 *                              order unpaid — never lost, never charged twice
 *
 * Provisioning is queued (Queue::fake) and asserted as dispatched exactly once per paid order.
 * Telegram and the panel are fakes; no network.
 */
class PurchasePathsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::today()->setTime(12, 0));
        Queue::fake();

        $this->tenant = Tenant::create([
            'slug' => 'paths', 'name' => 'Road', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:PATHS', 'bot_username' => 'pathsbot',
            'branding' => ['name' => 'Road', 'admin_ids' => [900]],
            'switches' => [
                'card_exact_amount' => true, 'payment_wallet' => true, 'payment_card' => true, 'hybrid_pay' => true,
            ],
            'payment_config' => ['card' => ['cards' => [['number' => '5859471111222232', 'holder' => 'ف']]]],
        ]);
    }

    /** A customer with a clean paying history. */
    private function customer(int $wallet = 0): BotUser
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => random_int(10000, 99999), 'first_name' => 'C']);
        foreach (range(1, 20) as $_) {
            Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 90000, 'currency' => 'IRT']);
        }
        if ($wallet > 0) {
            app(WalletService::class)->credit($user, $wallet, 'adjustment', 'test');
        }

        return $user->fresh();
    }

    private function order(BotUser $user, int $amount, array $over = []): Order
    {
        return Order::create(array_merge(['tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => []], $over));
    }

    private function cardInvoice(Order $order): Payment
    {
        $payment = Payment::create(['tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'pending']);
        (new CardToCardProvider)->createInvoice($payment);

        return $payment->fresh();
    }

    /** An admin approves the receipt, the way the review screen does. */
    private function approve(Payment $payment): void
    {
        app(PaymentReviewService::class)->approve($payment->fresh(), 900);
    }

    private function provisioned(Order $order): int
    {
        return Queue::pushed(ProvisionAccountJob::class, fn (ProvisionAccountJob $job) => $job->orderId === $order->id)->count();
    }

    // ── A. wallet only ────────────────────────────────────────────────────────────────────────

    public function test_a_wallet_purchase_is_debited_once_and_provisioned_once(): void
    {
        $user = $this->customer(150000);
        $order = $this->order($user, 120000);
        $service = app(OrderService::class);

        $this->assertTrue($service->settleFromWallet($order));
        $this->assertFalse($service->settleFromWallet($order->fresh()), 'a second tap pays nothing');
        $service->markPaid($order->fresh());
        $service->markPaid($order->fresh());   // a replayed confirmation

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(30000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, $order->payments()->where('rail', 'wallet')->where('status', 'confirmed')->count());
        $this->assertSame(1, $this->provisioned($order));
    }

    public function test_two_purchases_against_one_wallet_never_overspend_it(): void
    {
        $user = $this->customer(150000);
        $first = $this->order($user, 100000);
        $second = $this->order($user, 100000);

        $this->assertTrue(app(OrderService::class)->settleFromWallet($first));
        $this->assertFalse(app(OrderService::class)->settleFromWallet($second));

        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
        $this->assertSame('pending', $second->fresh()->status);
    }

    // ── B. card-to-card ───────────────────────────────────────────────────────────────────────

    public function test_an_admins_approval_confirms_the_card_order_once(): void
    {
        $user = $this->customer();
        $order = $this->order($user, 150000);
        $payment = $this->cardInvoice($order);
        $payable = (int) $payment->expected_amount;
        $this->assertGreaterThanOrEqual(150000, $payable, 'never asked for less than the price');
        $this->assertLessThanOrEqual(150499, $payable);

        Log::spy();
        $this->approve($payment);
        $this->approve($payment);   // a replayed approval

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('manual', $payment->fresh()->payload['approved_via']);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, Payment::where('order_id', $order->id)->where('status', 'confirmed')->count());
        $this->assertSame(1, $this->provisioned($order));

        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c) => $m === 'journey.payment.confirmed' && $c['via'] === 'manual' && ! array_key_exists('raw', $c));
    }

    public function test_two_open_invoices_for_the_same_price_never_share_a_figure(): void
    {
        $a = $this->cardInvoice($this->order($this->customer(), 150000));
        $b = $this->cardInvoice($this->order($this->customer(), 150000));

        $this->assertNotSame((int) $a->expected_amount, (int) $b->expected_amount);
    }

    // ── C. wallet + card for the remainder ────────────────────────────────────────────────────

    public function test_the_card_top_up_for_the_shortfall_pays_the_order_from_the_wallet(): void
    {
        $user = $this->customer(40000);
        $order = $this->order($user, 100000);
        $topup = app(BuyScreen::class)->hybridTopUpFor($this->tenant, $order, 60000);
        $this->assertSame(60000, (int) $topup->amount, 'the external part is exactly the shortfall');

        $payment = $this->cardInvoice($topup);
        $offset = (int) $payment->expected_amount - 60000;
        $this->approve($payment);
        $this->approve($payment);   // a replayed approval

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, $order->payments()->where('rail', 'wallet')->where('status', 'confirmed')->count());
        // 40,000 + (60,000 + offset) in, 100,000 out: the fingerprint offset stays the customer's.
        $this->assertSame($offset, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $user->id)->where('type', 'topup')->count(), 'credited once');
        $this->assertSame(1, $this->provisioned($order));
        $this->assertSame(0, $this->provisioned($topup), 'a top-up builds nothing');
    }

    public function test_money_spent_elsewhere_meanwhile_stays_in_the_wallet_and_the_order_waits(): void
    {
        $user = $this->customer(40000);
        $order = $this->order($user, 100000);
        $topup = app(BuyScreen::class)->hybridTopUpFor($this->tenant, $order, 60000);
        $payment = $this->cardInvoice($topup);

        // While the transfer is on its way, the customer spends the 40,000 on something else.
        $other = $this->order($user, 40000);
        $this->assertTrue(app(OrderService::class)->settleFromWallet($other));

        $this->approve($payment);

        $this->assertSame('active', $topup->fresh()->status, 'the top-up itself completed');
        $this->assertSame('pending', $order->fresh()->status, 'not paid with money that is not there');
        $this->assertSame((int) $payment->expected_amount, (int) $user->fresh()->wallet_balance, 'nothing lost');
        $this->assertSame(0, $this->provisioned($order));
    }

    public function test_a_cancelled_order_leaves_the_top_up_in_the_wallet(): void
    {
        $user = $this->customer(40000);
        $order = $this->order($user, 100000);
        $topup = app(BuyScreen::class)->hybridTopUpFor($this->tenant, $order, 60000);
        $payment = $this->cardInvoice($topup);
        $order->update(['status' => 'canceled']);

        $this->approve($payment);

        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame(40000 + (int) $payment->expected_amount, (int) $user->fresh()->wallet_balance);
    }
}
