<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * bot:purge and the invoice the provider is still holding.
 *
 * Step 2 of the sweep deletes never-paid pending orders older than three days, with their payments.
 * It already spared an order whose card receipt was awaiting a reviewer. It did not spare an order
 * whose CRYPTO or GATEWAY invoice was still open: a NowPayments or Plisio invoice stays payable for
 * hours to days after the customer closed the bot, and when they paid it late the webhook named a
 * Payment and an Order the purge had deleted — the money moved, the callback 404'd, and nothing on
 * this side recorded that it had ever been owed.
 *
 * The window is a config value (`purge.provider_window_days`, default seven), measured from the
 * payment's creation, and an invoice the provider has already called dead is not an open one.
 */
class PurgeKeepsOpenInvoicesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private BotUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create([
            'slug' => 'purge-'.uniqid(), 'name' => 'Acme', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => null,
        ]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5]);
    }

    /** A pending order old enough for the sweep. */
    private function staleOrder(): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'created_at' => now()->subDays(10),
        ]);
    }

    private function payment(Order $order, string $rail, int $ageDays, array $attrs = []): Payment
    {
        $payment = Payment::create(array_merge([
            'order_id' => $order->id, 'tenant_id' => $this->tenant->id, 'rail' => $rail,
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ], $attrs));
        // Set after create: the model stamps created_at itself.
        Payment::whereKey($payment->id)->update(['created_at' => now()->subDays($ageDays)]);

        return $payment->fresh();
    }

    public function test_an_order_whose_crypto_invoice_is_still_open_is_kept_with_its_payment(): void
    {
        $order = $this->staleOrder();
        $invoice = $this->payment($order, 'nowpay', ageDays: 2);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($order->id), 'the provider may still deliver this payment');
        $this->assertNotNull(Payment::find($invoice->id), 'and its webhook has to find the invoice it names');
    }

    /** Every online rail is an open invoice; a wallet attempt is not. */
    public function test_every_provider_rail_holds_the_order_and_a_wallet_attempt_does_not(): void
    {
        $held = [];
        foreach (Payment::OPEN_INVOICE_RAILS as $rail) {
            $order = $this->staleOrder();
            $this->payment($order, $rail, ageDays: 1);
            $held[$rail] = $order->id;
        }
        $wallet = $this->staleOrder();
        $this->payment($wallet, 'wallet', ageDays: 1);

        $this->artisan('bot:purge')->assertSuccessful();

        foreach ($held as $rail => $id) {
            $this->assertNotNull(Order::find($id), "an open {$rail} invoice holds its order");
        }
        $this->assertNull(Order::find($wallet->id), 'nobody outside is holding a wallet attempt');
    }

    public function test_an_invoice_older_than_the_provider_window_no_longer_holds_the_order(): void
    {
        $order = $this->staleOrder();
        $invoice = $this->payment($order, 'plisio', ageDays: 10);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($order->id), 'lapsed at every provider: ordinary cruft again');
        $this->assertNull(Payment::find($invoice->id));
    }

    public function test_the_window_is_the_configured_one(): void
    {
        config(['purge.provider_window_days' => 1]);
        $order = $this->staleOrder();
        $this->payment($order, 'nowpay', ageDays: 2);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($order->id), 'two days is outside a one-day window');
    }

    /** Seven: past the longest invoice any configured provider keeps, and past recover-orders' five-day re-check. */
    public function test_the_default_window_is_seven_days(): void
    {
        $this->assertSame(7, (int) config('purge.provider_window_days'));
    }

    /** A provider that has already said the invoice is dead is not holding anything. */
    public function test_an_invoice_the_provider_called_dead_does_not_hold_the_order(): void
    {
        $order = $this->staleOrder();
        $this->payment($order, 'hooshpay', ageDays: 1, attrs: ['payload' => ['dead_status' => 'expired', 'dead_at' => now()->toIso8601String()]]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($order->id));
    }

    /** Money a person was told to settle by hand must outlive the sweep. */
    public function test_a_payment_carrying_a_late_payment_mark_holds_the_order(): void
    {
        $retired = $this->staleOrder();
        $this->payment($retired, 'gateway', ageDays: 20, attrs: ['payload' => ['paid_after_retired' => now()->subDays(19)->toIso8601String()]]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($retired->id), 'the shop was told to settle this by hand; the record stays');
    }

    /** The other late-payment mark holds its order too — money the customer was credited for. */
    public function test_a_payment_marked_paid_on_a_settled_order_holds_its_order(): void
    {
        $order = $this->staleOrder();
        $this->payment($order, 'nowpay', ageDays: 20, attrs: ['payload' => ['paid_on_settled_order' => now()->subDays(19)->toIso8601String()]]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($order->id));
    }

    /**
     * A mark on ONE order's payment holds that order and no other. The two marks are an OR inside
     * the relation's subquery; ungrouped, that OR would sit beside the order↔payment correlation and
     * a single marked payment anywhere would have kept every stale order in every shop.
     */
    public function test_one_orders_late_payment_mark_does_not_hold_any_other_order(): void
    {
        $marked = $this->staleOrder();
        $this->payment($marked, 'gateway', ageDays: 20, attrs: ['payload' => ['paid_on_settled_order' => now()->toIso8601String()]]);
        $abandoned = $this->staleOrder();
        $this->payment($abandoned, 'gateway', ageDays: 20);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($marked->id));
        $this->assertNull(Order::find($abandoned->id), 'a lapsed, unmarked invoice is still cruft');
    }

    /** A held order costs nothing: the purge's page goes to the orders it may delete, not to the ones it keeps. */
    public function test_held_orders_do_not_fill_the_page_the_limit_allows(): void
    {
        foreach (range(1, 3) as $_) {
            $this->payment($this->staleOrder(), 'nowpay', ageDays: 1);
        }
        $abandoned = $this->staleOrder();

        $this->artisan('bot:purge', ['--limit' => 2])->assertSuccessful();

        $this->assertNull(Order::find($abandoned->id), 'filtered in SQL, so the three held orders never took the page');
    }

    /** The discount slot a never-paid order was holding still goes back when the order is purged. */
    public function test_a_purged_order_still_hands_back_its_discount_reservation(): void
    {
        $code = DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'HALF', 'type' => 'percent', 'value' => 50,
            'is_active' => true, 'max_uses' => 1, 'used_count' => 1,
        ]);
        $order = $this->staleOrder();
        $order->update(['discount_code' => 'HALF', 'meta' => ['discount_id' => $code->id]]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $code->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->payment($order, 'plisio', ageDays: 10);   // lapsed: not held

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($order->id));
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the slot is free for the next customer');
    }

    /** A confirmed payment on a still-pending order is the recovery sweep's case, never the purge's. */
    public function test_a_confirmed_payment_whose_fulfilment_never_ran_holds_the_order(): void
    {
        $order = $this->staleOrder();
        $this->payment($order, 'gateway', ageDays: 20, attrs: ['status' => 'confirmed', 'confirmed_at' => now()->subDays(20)]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($order->id), 'paid money is never "never paid"');
    }

    /** The old behaviour, unchanged: no payment at all, or only an abandoned card attempt, is purged. */
    public function test_a_truly_abandoned_order_is_still_purged(): void
    {
        $bare = $this->staleOrder();
        $cardNoReceipt = $this->staleOrder();
        $this->payment($cardNoReceipt, 'card', ageDays: 1);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($bare->id));
        $this->assertNull(Order::find($cardNoReceipt->id), 'a card attempt with no receipt is not an invoice anybody holds');
    }

    /** Stars carry a charge id only once Telegram has taken them, and it is the only refund handle. */
    public function test_a_stars_payment_telegram_already_charged_holds_its_order(): void
    {
        $order = $this->staleOrder();
        $this->payment($order, 'stars', ageDays: 9, attrs: ['external_ref' => 'charge-1']);
        $unpaid = $this->staleOrder();
        $this->payment($unpaid, 'stars', ageDays: 9);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($order->id));
        $this->assertNull(Order::find($unpaid->id), 'a Stars invoice nobody paid is still abandoned');
    }

    /** A hybrid checkout's receipt sits on its top-up order; the order it pays for waits with it. */
    public function test_a_hybrid_order_is_held_while_its_top_up_is_pending(): void
    {
        $topup = $this->staleOrder();
        $this->payment($topup, 'card', ageDays: 5, attrs: ['receipt_path' => 'file-1']);
        $parent = $this->staleOrder();
        $parent->update(['meta' => ['hybrid_topup_order' => $topup->id]]);

        $this->artisan('bot:purge')->assertSuccessful();
        $this->assertNotNull(Order::find($parent->id), 'the receipt for it is still with a reviewer');

        $topup->update(['status' => 'failed']);
        $this->artisan('bot:purge')->assertSuccessful();
        $this->assertNull(Order::find($parent->id), 'once the top-up is decided, the abandoned parent goes');
    }

    /**
     * «🗑 حذف منقضی‌ها» off keeps a shop's EXPIRED services for a late renewal. It used to keep its
     * never-paid invoices too — one shop had 303 older than twenty days. The switch is the services'
     * only; a suspended shop is still left alone.
     */
    public function test_a_shop_with_the_purge_switched_off_still_loses_its_abandoned_invoices(): void
    {
        $this->tenant->update(['switches' => ['cron_purge' => false]]);
        $abandoned = $this->staleOrder();
        $suspended = Tenant::create([
            'slug' => 'gone-'.uniqid(), 'name' => 'Gone', 'type' => 'seller', 'status' => 'suspended',
            'currency' => 'IRT', 'bot_token' => null,
        ]);
        $theirs = Order::create([
            'tenant_id' => $suspended->id, 'bot_user_id' => BotUser::create(['tenant_id' => $suspended->id, 'telegram_id' => 6])->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'created_at' => now()->subDays(10),
        ]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Order::find($abandoned->id));
        $this->assertNotNull(Order::find($theirs->id), 'a suspended shop is not swept');
    }
}
