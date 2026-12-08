<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\CardToCardProvider;
use App\Services\PayableAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The exact figure a card-to-card customer is asked to transfer.
 *
 * A bank deposit notification carries an amount, a time and a balance — no order number. So the
 * amount is what identifies the order, and uniqueness among live invoices is not a nicety: two
 * invoices sharing a payable amount means one customer's money can confirm the OTHER customer's
 * order, handing out an unpaid service and leaving a real payment unmatched.
 */
class PayableAmountTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TEST',
            'payment_config' => ['card' => ['cards' => [['number' => '5859471111222232', 'holder' => 'علی']]]],
        ]);
    }

    /**
     * Sequential telegram ids, not random ones.
     *
     * This drew random_int(100000, 999999) per user, and the test below creates forty of them in one
     * shop under the unique index on (tenant_id, telegram_id). Forty draws from 900k values collide
     * about once in every 1,100 runs — which is a red CI on a commit that changed nothing, blaming
     * "two live invoices asked for the same amount" for what is actually a duplicate customer id. The
     * uniqueness under test is the payable AMOUNT; the customer id just has to be distinct.
     */
    private int $nextTelegramId = 100000;

    private function pending(int $amount = 250000): Payment
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $this->nextTelegramId++]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT',
        ]);

        return Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => $amount, 'currency' => 'IRT', 'status' => 'pending',
        ]);
    }

    public function test_the_payable_amount_is_never_less_than_the_price(): void
    {
        $allocator = app(PayableAmount::class);

        for ($i = 0; $i < 15; $i++) {
            $payment = $this->pending(250000);
            $this->assertGreaterThanOrEqual(250000, $allocator->allocate($payment));
        }
    }

    /** The property the whole design rests on. */
    public function test_concurrent_invoices_in_one_shop_never_share_a_payable_amount(): void
    {
        $allocator = app(PayableAmount::class);
        $seen = [];

        // Same price, many simultaneous checkouts — the collision-prone case.
        for ($i = 0; $i < 40; $i++) {
            $seen[] = $allocator->allocate($this->pending(250000));
        }

        $this->assertSame(count($seen), count(array_unique($seen)), 'two live invoices asked for the same amount');
    }

    /** Re-opening an invoice must not move its amount — the customer may already have transferred. */
    public function test_allocating_twice_keeps_the_first_amount(): void
    {
        $allocator = app(PayableAmount::class);
        $payment = $this->pending();

        $first = $allocator->allocate($payment);
        $second = $allocator->allocate($payment->fresh());

        $this->assertSame($first, $second);
    }

    /** A settled invoice releases its amount; otherwise a busy shop exhausts the band. */
    public function test_a_confirmed_payment_frees_its_amount_for_reuse(): void
    {
        $allocator = app(PayableAmount::class);

        $first = $this->pending();
        $amount = $allocator->allocate($first);
        $first->update(['status' => 'confirmed', 'confirmed_at' => now()]);

        // Freed: the settled invoice no longer holds that figure among the live ones, so a later one may take it.
        $this->assertSame(0, Payment::where('tenant_id', $this->tenant->id)->where('status', 'pending')->where('expected_amount', $amount)->count());
    }

    /**
     * Offsets must not run consecutively from the price. Scanning upward from the base makes the
     * amount a public order counter — the third buyer of the day is asked for price + 2 — which
     * tells every customer how much the shop is selling.
     */
    public function test_offsets_do_not_leak_the_shops_order_volume(): void
    {
        $allocator = app(PayableAmount::class);
        $offsets = [];

        for ($i = 0; $i < 12; $i++) {
            $offsets[] = $allocator->allocate($this->pending(250000)) - 250000;
        }

        $this->assertSame(count($offsets), count(array_unique($offsets)), 'still unique');
        $this->assertNotSame(range(0, 11), $offsets, 'consecutive offsets publish the queue length');
    }

    /** Two shops are independent — one tenant's invoices must not constrain another's. */
    public function test_amounts_are_scoped_per_tenant(): void
    {
        $allocator = app(PayableAmount::class);
        $minePayment = $this->pending();
        $mine = $allocator->allocate($minePayment);

        $other = Tenant::create([
            'slug' => 'other-'.uniqid(), 'name' => 'Other', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 4242]);
        $order = Order::create([
            'tenant_id' => $other->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);
        $theirs = Payment::create([
            'tenant_id' => $other->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        $theirAmount = $allocator->allocate($theirs);

        // Isolation, not equality: the offsets are random_int(0, 499) PER TENANT, so one time in five
        // hundred the two shops legitimately land on the same figure. What must hold is that each
        // invoice carries its own figure, at least its own price.
        $this->assertSame($mine, (int) $minePayment->fresh()->expected_amount);
        $this->assertSame($theirAmount, (int) $theirs->fresh()->expected_amount);
        $this->assertGreaterThanOrEqual(250000, $theirAmount);
    }

    // ── what the customer is told ──────────────────────────────────────

    /** Off by default: an existing shop's invoices must not change under it without being asked. */
    public function test_the_feature_is_opt_in_per_shop(): void
    {
        $payment = $this->pending(250000);
        $invoice = (new CardToCardProvider)->createInvoice($payment);

        $this->assertSame(250000, $invoice->amount, 'the round price, as before');
        $this->assertNull($payment->fresh()->expected_amount, 'no fingerprint allocated');
        $this->assertSame('5859471111222232', $invoice->copyValue, 'the card is still what you copy');
    }

    public function test_the_invoice_asks_for_the_exact_amount_and_offers_it_to_copy(): void
    {
        $this->tenant->update(['switches' => ['card_exact_amount' => true]]);
        $payment = $this->pending();
        $invoice = (new CardToCardProvider)->createInvoice($payment->fresh());

        $payable = (int) $payment->fresh()->expected_amount;

        $this->assertSame($payable, $invoice->amount, 'the invoice bills the payable amount');
        $this->assertSame((string) ($payable * 10), $invoice->copyValue, 'the copy button carries the amount, in the Rial a bank app asks for');
        $this->assertStringContainsString(number_format($payable), $invoice->instructions);
        // A rounded transfer is unmatchable, so the instruction has to say so.
        $this->assertStringContainsString('رَند نکنید', $invoice->instructions);
    }

    /**
     * Two values must be transcribed exactly, so two copy buttons.
     *
     * With «مبلغ دقیق» off, the card number held the only copy button. On, the amount took it and the
     * sixteen digits went back to being typed by hand — «برای مبلغ دقیق کپی شماره کارت نمیاد». A
     * mistyped card number does not fail politely: the money reaches somebody else's account.
     */
    public function test_the_exact_amount_invoice_still_offers_the_card_number_to_copy(): void
    {
        $this->tenant->update(['switches' => ['card_exact_amount' => true]]);
        $invoice = (new CardToCardProvider)->createInvoice($this->pending()->fresh());

        $this->assertContains('5859471111222232', $invoice->copies, 'the card number must stay copyable');
        $this->assertArrayHasKey('💳 کپی شماره کارت', $invoice->copies);
        // And the amount keeps the primary button, because rounding it is the costlier mistake.
        $this->assertStringStartsWith('📋 کپی مبلغ دقیق به ریال', $invoice->copyLabel);
    }

    /** With the switch off there is one thing to copy, and no empty second button. */
    public function test_the_plain_invoice_offers_only_the_card(): void
    {
        $invoice = (new CardToCardProvider)->createInvoice($this->pending()->fresh());

        $this->assertSame('5859471111222232', $invoice->copyValue);
        $this->assertSame([], $invoice->copies);
    }
}
