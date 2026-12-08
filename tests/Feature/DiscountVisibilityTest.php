<?php

namespace Tests\Feature;

use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\InvoiceView;
use App\Support\PriceBreakdown;
use App\Support\ReceiptNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A price lower than the catalogue must say why — on every screen that shows it, not just one.
 *
 * «send message to admin or selected channel or group for new order confirmed but did not showed
 * coupon code applied».
 *
 * The invoice was taught to explain itself when the unexplained-group-discount bug was fixed. The
 * three ADMIN surfaces were not, so a shop watched a sale land at 160,000 against a 200,000
 * catalogue price with nothing anywhere naming the code that took the rest off — and a receipt
 * reviewer compared a bank statement against a figure the message never accounted for. Tracked links
 * make it sharper still: a code can now be applied without the customer ever typing one, so «ask the
 * customer» is not an answer either.
 */
class DiscountVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @return array{0:Tenant,1:BotUser,2:Order} */
    private function order(array $meta = [], int $amount = 160000, ?string $code = 'OFF20'): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop'.(++$this->n), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'branding' => ['admin_ids' => [900]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6000 + $this->n, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'paid',
            'amount' => $amount, 'currency' => 'IRT', 'discount_code' => $code, 'meta' => $meta,
        ]);

        return [$tenant, $user, $order];
    }

    private function account(Order $order): Account
    {
        return Account::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id,
            'order_id' => $order->id, 'external_id' => 'u1o1', 'data_limit_gb' => 50,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);
    }

    // ── The breakdown itself ────────────────────────────────────────────

    public function test_it_names_the_code_and_what_it_took_off(): void
    {
        [, , $order] = $this->order(['base_amount' => 200000]);

        $lines = implode("\n", PriceBreakdown::lines($order));

        $this->assertStringContainsString('OFF20', $lines);
        $this->assertStringContainsString('40,000', $lines, 'what the code was worth');
    }

    /**
     * The bug that having two copies of this produced: the invoice compared the CATALOGUE price
     * against the FINAL amount, so an order carrying both reductions credited the whole thing to
     * the group and the code the buyer had just entered disappeared into it.
     */
    public function test_a_group_discount_and_a_code_are_two_separate_lines(): void
    {
        [, , $order] = $this->order([
            'quote' => ['list' => 250000, 'percent' => 20, 'source' => 'group', 'name' => 'ویژه'],
            'base_amount' => 200000,
        ]);

        $lines = PriceBreakdown::lines($order);
        $text = implode("\n", $lines);

        $this->assertCount(3, $lines, 'list price, group discount, code');
        $this->assertStringContainsString('250,000', $text, 'the catalogue price');
        $this->assertStringContainsString('ویژه', $text, 'the group is named');
        $this->assertStringContainsString('50,000', $text, 'the group took 50,000 — not 90,000');
        $this->assertStringContainsString('OFF20', $text);
        $this->assertStringContainsString('40,000', $text, 'the code took the other 40,000');
    }

    public function test_a_full_price_order_explains_nothing(): void
    {
        [, , $order] = $this->order([], 200000, null);

        $this->assertSame([], PriceBreakdown::lines($order));
    }

    /** A family bundle's quote lists ONE config against a total for several — not a discount. */
    public function test_a_family_bundle_is_not_mistaken_for_a_discount(): void
    {
        [, , $order] = $this->order(['quote' => ['list' => 200000, 'source' => 'group'], 'family_qty' => 3], 600000, null);

        $this->assertSame([], PriceBreakdown::lines($order));
    }

    /** The gift/family alert is sent with no parse mode, so its lines must carry no markup. */
    public function test_the_plain_text_variant_has_no_markup(): void
    {
        [, , $order] = $this->order([
            'quote' => ['list' => 250000, 'percent' => 20, 'source' => 'group', 'name' => 'ویژه'],
            'base_amount' => 200000,
        ]);

        $text = implode("\n", PriceBreakdown::lines($order, html: false));

        $this->assertStringNotContainsString('<', $text);
        $this->assertStringContainsString('OFF20', $text);
    }

    // ── The surfaces ────────────────────────────────────────────────────

    /** The message the shop actually reads when a sale lands — the one this was reported against. */
    public function test_the_confirmed_sale_notification_names_the_code(): void
    {
        [, , $order] = $this->order(['base_amount' => 200000]);

        $message = ProvisionAccountJob::adminSaleMessage($order->fresh(), $this->account($order));

        $this->assertStringContainsString('OFF20', $message);
        $this->assertStringContainsString('40,000', $message);
        $this->assertStringContainsString('160,000', $message, 'and still what was actually paid');
    }

    /** The reviewer is holding this against a bank statement; an unexplained shortfall reads as fraud. */
    public function test_the_receipt_a_reviewer_approves_names_the_code(): void
    {
        [$tenant, , $order] = $this->order(['base_amount' => 200000]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 160000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        $caption = ReceiptNotice::caption($payment->fresh());

        $this->assertStringContainsString('OFF20', $caption);
        $this->assertStringContainsString('40,000', $caption);
    }

    /**
     * And the customer's own invoice, which offers «❌ حذف تخفیف» whenever a code is on the order —
     * a control to remove something the text never showed them.
     */
    public function test_the_invoice_names_the_code_it_offers_to_remove(): void
    {
        [, , $order] = $this->order(['base_amount' => 200000]);
        $order->update(['status' => 'pending']);

        $this->assertStringContainsString('OFF20', InvoiceView::text($order->fresh()));
    }

    /** A code worth nothing is still on the order, and the button to remove it is still drawn. */
    public function test_a_code_that_took_nothing_off_is_still_shown(): void
    {
        [, , $order] = $this->order(['base_amount' => 200000], 200000);

        $this->assertStringContainsString('OFF20', implode("\n", PriceBreakdown::lines($order)));
    }
}
