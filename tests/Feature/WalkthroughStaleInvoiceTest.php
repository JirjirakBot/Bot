<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\OrderPricing;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — an invoice opened, then the order's total changes under it.
 *
 * The pay-time discount scope re-check and «❌ حذف تخفیف» both rewrite `orders.amount` and hand the
 * code's reserved use back. The gateway link (with its surcharge) or card invoice raised BEFORE that
 * still asks for the old, discounted figure — and a callback on it fulfilled the order at the price of
 * a code whose use was already returned: reusable on the next order, without limit.
 */
class WalkthroughStaleInvoiceTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const BUYER = 9601;

    private const ADMIN = 9602;

    private Nutgram $sender;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** @return array{Tenant, Order, Payment, DiscountCode} a 50,000 order at 40,000 with a code, and its gateway invoice */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'stale', 'name' => 'Stale', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => '1:STALE', 'bot_username' => 'stalebot',
            'branding' => ['name' => 'Stale', 'admin_ids' => [self::ADMIN]],
            'payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t']],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 0]);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'OFF10', 'type' => 'fixed', 'value' => 10000,
            'max_uses' => 1, 'used_count' => 1, 'is_active' => true,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 40000, 'currency' => 'IRT', 'discount_code' => 'OFF10',
            'meta' => ['base_amount' => 50000, 'discount_id' => $code->id],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 40000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $order, $payment, $code];
    }

    private function payAtGateway(Payment $payment)
    {
        $token = hash_hmac('sha256', $payment->id.':'.(int) $payment->amount, 's3cr3t');

        return $this->get("/payments/callback/{$payment->rail}/{$payment->id}?token={$token}");
    }

    public function test_removing_the_code_retires_the_invoice_raised_for_the_discounted_total(): void
    {
        [$tenant, $order, $payment] = $this->world();

        $this->tap($tenant, "discrm:{$order->id}", self::BUYER);

        $this->assertSame(50000, (int) $order->fresh()->amount);
        $this->assertSame('failed', $payment->fresh()->status, 'the 40,000 link is still payable');
    }

    /** …and paying the retired link anyway neither fulfils the order nor is lost: it is wallet money, once. */
    public function test_paying_a_retired_link_does_not_fulfil_the_order_at_the_old_price(): void
    {
        [$tenant, $order, $payment] = $this->world();
        $this->tap($tenant, "discrm:{$order->id}", self::BUYER);

        $this->payAtGateway($payment->fresh());
        $this->payAtGateway($payment->fresh());   // a replayed callback

        $this->assertSame('pending', $order->fresh()->status, 'fulfilled at 40,000 with the code handed back');
        $this->assertSame(40000, (int) $order->botUser->fresh()->wallet_balance, 'the captured 40,000 is theirs to pay the new total with');
        $this->assertSame(1, AuditLog::where('action', 'payment.paid_on_settled_order')->count(), 'credited once, replay or not');
        $notices = array_filter($this->sentBy(), fn ($t) => str_contains($t, 'فاکتور کنارگذاشته') && str_contains($t, 'به کیف پول مشتری واریز شد'));
        $this->assertCount(1, $notices, 'the shop is told the money went to the wallet');
    }

    public function test_the_pay_time_scope_recheck_retires_the_old_invoice_too(): void
    {
        [, $order, $payment, $code] = $this->world();
        // The seller re-scopes the code to a plan this order is not for.
        $code->update(['plan_id' => 999999]);

        $this->assertTrue(OrderPricing::dropOutOfScopeDiscount($order->fresh()));

        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_an_invoice_raised_after_the_change_is_paid_normally(): void
    {
        [$tenant, $order, $payment] = $this->world();
        $this->tap($tenant, "discrm:{$order->id}", self::BUYER);
        $fresh = $order->fresh()->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        $this->payAtGateway($fresh);

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    /** @return list<string> */
    private function sentBy(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            $out[] = (string) ($body['text'] ?? '');
        }

        return $out;
    }
}
