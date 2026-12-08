<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\PaymentResult;
use App\Payments\PaymentManager;
use App\Services\PaymentReviewService;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The path from «the money arrived» to «the order is paid» — and the ways it confirmed the wrong thing.
 *
 *  · a total raised on the invoice (bump, family size, gift) left the old payment open, and approve()
 *    confirmed whatever figure a payment was opened for;
 *  · removing the bump after a percentage code subtracted its list price from a discounted total;
 *  · a payment confirmed whose markPaid() then threw was a pending order nothing ever picked up;
 *  · two payments on one order could both confirm.
 */
class PaymentApprovalIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9801;

    private const BUYER = 9802;

    private Nutgram $sender;

    private Tenant $tenant;

    private BotUser $buyer;

    private Plan $plan;

    private Panel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'integrity', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:INTEGRITY', 'bot_username' => 'integritybot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000],
            'switches' => ['service_name' => false],
            'payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t']],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Buyer']);

        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'عمومی', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 200000, 'is_active' => true,
            'visibility' => 'public',
        ]);
        $this->plan->locations()->attach($node->id);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function openInvoice(): Order
    {
        $this->tap($this->tenant, "buypp:{$this->panel->id}:{$this->plan->id}", self::BUYER);

        return Order::where('tenant_id', $this->tenant->id)->latest('id')->firstOrFail();
    }

    private function order(int $amount, array $meta = [], string $status = 'pending'): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => ($meta['wallet_topup'] ?? false) ? 'topup' : 'new',
            'status' => $status, 'amount' => $amount, 'currency' => 'IRT', 'meta' => $meta,
        ]);
    }

    private function pay(Order $order, string $rail, int $amount, array $extra = []): Payment
    {
        return $order->payments()->create($extra + [
            'tenant_id' => $this->tenant->id, 'rail' => $rail, 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
    }

    private function approve(Payment $payment, string $via): array
    {
        return TenantContext::for($this->tenant, fn () => app(PaymentReviewService::class)->approve($payment, null, $via));
    }

    /** Everything the shop's bot sent outside the tapped screen — admin alerts land here. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            $out .= (string) ((TelegramRequests::decode($r['request'] ?? null) ?: [])['text'] ?? '')."\n";
        }

        return $out;
    }

    // ── A1: a total that moves retires what was opened for the old one ──

    public function test_a_total_changed_on_the_invoice_retires_the_payment_opened_for_the_old_one(): void
    {
        DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'OFF20', 'type' => 'percent', 'value' => 20, 'is_active' => true,
        ]);
        $order = $this->openInvoice();
        $link = $this->pay($order, 'customgw', (int) $order->amount);

        $this->tap($this->tenant, "discount:{$order->id}", self::BUYER);
        $this->say($this->tenant, 'OFF20', self::BUYER);
        $this->assertSame(160000, (int) $order->fresh()->amount);
        $this->assertSame('failed', $link->fresh()->status, 'a 200,000 link left open on a 160,000 order');

        // A receipt with a reviewer is money sent for THIS total: a second code is refused.
        DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'OFF50', 'type' => 'percent', 'value' => 50, 'is_active' => true,
        ]);
        $this->pay($order, 'card', 160000, ['receipt_path' => 'file-1']);
        $this->tap($this->tenant, "discount:{$order->id}", self::BUYER);
        $this->say($this->tenant, 'OFF50', self::BUYER);
        $this->assertSame(160000, (int) $order->fresh()->amount);
    }

    /** The backstop: whatever path forgot to retire it, approve() never sells at the stale figure. */
    public function test_approve_refuses_a_payment_opened_for_less_than_the_order_now_costs(): void
    {
        $order = $this->order(120000);
        // A card transfer: a person settles it, so the shop gets the numbers.
        $stale = $this->pay($order, 'card', 50000);

        $result = $this->approve($stale, 'customgw');

        $this->assertFalse($result['processed']);
        $this->assertSame('pending', $order->fresh()->status, 'fulfilled at 50,000 for a 120,000 order');
        $this->assertSame('failed', $stale->fresh()->status, 'retired, as the price change should have');
        $this->assertNotNull($stale->fresh()->payload['paid_after_retired'] ?? null, 'and the shop is told');
        $this->assertStringContainsString('فاکتور کنارگذاشته', $this->sent());

        // Like with like: the «کارمزد درگاه» on top, and a top-up crediting what it was paid, still confirm.
        $fee = $this->pay($this->order(50000), 'customgw', 51000, ['surcharge_amount' => 1000]);
        $this->assertTrue($this->approve($fee, 'customgw')['processed']);
        $topup = $this->pay($this->order(80000, ['wallet_topup' => true]), 'customgw', 60000);
        $this->assertTrue($this->approve($topup, 'customgw')['processed']);
        $this->assertSame(60000, (int) $this->buyer->fresh()->wallet_balance);
    }

    /** Online money on an outgrown invoice is already captured and nobody reviews it: the wallet, once. */
    public function test_a_stale_online_payment_is_credited_to_the_wallet_and_the_customer_told(): void
    {
        $order = $this->order(120000);
        $stale = $this->pay($order, 'customgw', 50000);

        $this->assertFalse($this->approve($stale, 'customgw')['processed']);
        $this->approve($stale, 'customgw');   // a replay

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance, 'captured, and the customer never heard');
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->buyer->id)->where('type', 'late_payment')->count());
        $this->assertArrayNotHasKey('paid_after_retired', $stale->fresh()->payload ?? [], 'no «credit it by hand» for money already credited');
        $this->assertSame(1, substr_count($this->sent(), 'به کیف پول شما اضافه شد'));
        $this->assertSame(1, substr_count($this->sent(), 'به کیف پول مشتری واریز شد'));
    }

    // ── A2b: a receipt under review holds its total, and a refused one is explained ──

    /** The seller deleted the code after the customer paid the discounted total: a rail tap must not drop it. */
    public function test_a_receipt_under_review_keeps_the_code_it_was_paid_with(): void
    {
        $code = DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'OFF20', 'type' => 'percent', 'value' => 20, 'is_active' => true,
        ]);
        $order = $this->openInvoice();
        $this->tap($this->tenant, "discount:{$order->id}", self::BUYER);
        $this->say($this->tenant, 'OFF20', self::BUYER);
        $receipt = $this->pay($order, 'card', 160000, ['receipt_path' => 'file-1']);
        $code->delete();

        $this->tap($this->tenant, "pay:{$order->id}:card", self::BUYER);

        $this->assertSame(160000, (int) $order->fresh()->amount, 'the total the receipt paid');
        $this->assertTrue($this->approve($receipt, 'manual')['processed']);
    }

    public function test_approving_a_receipt_for_a_total_since_raised_says_so(): void
    {
        $receipt = $this->pay($this->order(200000), 'card', 160000, ['receipt_path' => 'file-1']);

        $this->tap($this->tenant, "approve:{$receipt->id}", self::ADMIN);

        $this->assertStringNotContainsString('کس دیگری هم‌زمان', $this->screenText(), 'nobody else reviewed it');
        $this->assertStringContainsString('بعد از صدور فاکتورش تغییر کرده', $this->screenText());
        $this->assertSame('pending', $receipt->fresh()->status, 'still with the reviewer');
    }

    // ── A3: confirmed, then markPaid() threw ─────────────────────────────

    public function test_a_confirmed_payment_left_on_a_pending_order_is_settled_by_the_sweep(): void
    {
        $sale = $this->order(50000);
        $this->pay($sale, 'card', 50000, ['status' => 'confirmed', 'confirmed_at' => now()->subMinutes(15)]);
        $topup = $this->order(30000, ['wallet_topup' => true]);
        $this->pay($topup, 'card', 30000, ['status' => 'confirmed', 'confirmed_at' => now()->subMinutes(15)]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('paid', $sale->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame('active', $topup->fresh()->status);
        $this->assertSame(30000, (int) $this->buyer->fresh()->wallet_balance, 'the top-up landed');
    }

    /** That sweep runs every ten minutes over every confirmed payment ever taken. */
    public function test_the_confirmed_payment_sweep_reads_an_index(): void
    {
        $this->assertTrue(Schema::hasIndex('payments', ['status', 'confirmed_at']));
    }

    // ── A4: one order, two payments ──────────────────────────────────────

    public function test_a_second_payment_on_an_order_already_confirmed_is_refused_as_settled(): void
    {
        $order = $this->order(50000);
        // The wallet confirmed it a moment ago; its markPaid() has not run, so the order still reads pending.
        $this->pay($order, 'wallet', 50000, ['status' => 'confirmed', 'confirmed_at' => now()]);
        $card = $this->pay($order, 'card', 50000, ['receipt_path' => 'file-1']);

        $result = $this->approve($card, 'auto');

        $this->assertFalse($result['processed']);
        $this->assertTrue($result['order_settled'] ?? false, 'so the caller credits or alerts');
        $this->assertSame('pending', $card->fresh()->status);
        $this->assertSame(1, $order->payments()->where('status', 'confirmed')->count());
    }

    /** @return array{Order, Order} a renewal paid and still queued, and a second one opened before it */
    private function renewals(): array
    {
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'panel_id' => $this->panel->id,
            'order_id' => $this->order(200000, [], 'active')->id, 'external_id' => 'u_renew', 'status' => 'active',
        ]);
        $first = $this->order(200000, ['account_id' => $account->id], 'paid');
        $first->update(['type' => 'renew']);
        $second = $this->order(200000, ['account_id' => $account->id]);
        $second->update(['type' => 'renew']);

        return [$first, $second];
    }

    /** Every online rail «verified» by a provider that says the money is there. */
    private function gatewaySaysPaid(): void
    {
        $provider = Mockery::mock(PaymentProvider::class);
        $provider->shouldReceive('verify')->andReturn(new PaymentResult('confirmed', 'ref-1', 200000));
        $manager = Mockery::mock(PaymentManager::class);
        $manager->shouldReceive('forRail')->andReturn($provider);
        $this->app->instance(PaymentManager::class, $manager);
    }

    /**
     * The renew buttons refuse a second renewal while one is paid and not yet applied, but an invoice
     * opened BEFORE the first was paid could still be paid: built, it charged twice for one period.
     * The refusal is for good — once the first lands, the same receipt must not renew a second time.
     */
    public function test_a_second_renewal_paid_while_the_first_is_queued_is_refused_as_settled(): void
    {
        [$first, $second] = $this->renewals();
        $card = $this->pay($second, 'card', 200000, ['receipt_path' => 'file-2']);

        $result = $this->approve($card, 'manual');

        $this->assertFalse($result['processed']);
        $this->assertTrue($result['order_settled'] ?? false, 'so the caller credits or alerts');
        $this->assertSame('pending', $second->fresh()->status, 'nothing renewed a second time');

        $first->update(['status' => 'active']);
        $again = $this->approve($card, 'manual');
        $this->assertFalse($again['processed'], 'the reviewer was told to credit it by hand; approving it too pays twice');
        $this->assertTrue($again['order_settled'] ?? false);
        $this->assertSame('pending', $second->fresh()->status);
    }

    /**
     * The gateway money for the second renewal went to the wallet. Once the first lands, neither the
     * customer re-opening the return page nor bot:recover-orders asking the gateway builds it too.
     */
    public function test_a_superseded_gateway_renewal_credited_to_the_wallet_is_never_built_later(): void
    {
        $this->gatewaySaysPaid();
        [$first, $second] = $this->renewals();
        $gw = $this->pay($second, 'customgw', 200000);

        $this->post("/payments/callback/customgw/{$gw->id}");
        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertStringContainsString('تمدید قبلی همین سرویس', $this->sent(), 'not «already settled»: the order is still open');

        $first->update(['status' => 'active']);
        $this->post("/payments/callback/customgw/{$gw->id}");   // the return page, opened again
        $this->travel(15)->minutes();
        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('pending', $gw->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status, 'credited AND renewed: the customer keeps both');
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'credited once');
    }

    /** A lost callback found by the sweep on an order that no longer takes it: wallet credit, not silence. */
    public function test_the_reconcile_sweep_credits_money_it_finds_on_a_settled_order(): void
    {
        $this->gatewaySaysPaid();
        [, $second] = $this->renewals();
        $gw = $this->pay($second, 'customgw', 200000);
        $this->travel(15)->minutes();

        $this->artisan('bot:recover-orders')
            ->doesntExpectOutputToContain('reconciled')
            ->assertSuccessful();

        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'captured, and nobody told');
        $this->assertNotNull($gw->fresh()->payload['paid_on_settled_order'] ?? null);
        $this->assertStringContainsString('به کیف پول شما اضافه شد', $this->sent());
    }

    /** approve() locks order then payment; reject() taking them the other way round deadlocked against it. */
    public function test_reject_locks_the_order_before_the_payment(): void
    {
        $card = $this->pay($this->order(50000), 'card', 50000, ['receipt_path' => 'file-1']);

        DB::enableQueryLog();
        app(PaymentReviewService::class)->reject($card, 'fake', self::ADMIN);
        $tables = array_map(fn ($q) => preg_match('/from "(\w+)"/', $q['query'], $m) ? $m[1] : null, DB::getQueryLog());

        $this->assertLessThan(array_search('payments', $tables, true), array_search('orders', $tables, true));
    }
}
