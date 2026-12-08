<?php

namespace Tests\Feature;

use App\Accounting\Money;
use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Payments\Data\PaymentResult;
use App\Payments\PaymentManager;
use App\Payments\Providers\NowPaymentsProvider;
use App\Support\NoticeAction;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Money that arrives for an order which no longer needs it.
 *
 * One order, two payments: the customer filed a card receipt and, waiting for the review, paid again
 * from the wallet; or they opened the gateway twice and paid both tabs; or the bank's callback came
 * back after they had already settled another way. The second confirmation is refused — rightly, the
 * order is paid — but the refusal was the end of it:
 *
 *  · the wallet rail took the money while a receipt for the same order sat in the review queue (the
 *    free-checkout path refuses exactly this; the instant rails did not);
 *  · the reviewer approving that receipt was told «someone else reviewed this at the same time»,
 *    which is false and sends them away from a customer who has paid twice;
 *  · a gateway confirmation on a settled order was dropped in silence — verify() had already
 *    captured the money at the bank, and nobody in the shop ever heard about it.
 */
class PaymentOnSettledOrderTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9701;

    private const BUYER = 9702;

    private Nutgram $sender;

    private Tenant $tenant;

    private BotUser $buyer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'settled', 'name' => 'Settled', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => '1:SETTLED', 'bot_username' => 'settledbot',
            'branding' => ['name' => 'Settled', 'admin_ids' => [self::ADMIN]],
            'payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t']],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);
        DB::table('bot_users')->where('id', $this->buyer->id)->update(['wallet_balance' => 200000]);
        // A real plan behind the invoice: a plan-less `new` order is one whose plan was deleted, and
        // pay() refuses that before any rail (BuyScreen::planGone) — not the state under test here.
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '30GB',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 50000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => ['payment_back' => 'menu:buy'],
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function cardReceipt(): Payment
    {
        return $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 50000, 'currency' => 'IRT',
            'status' => 'pending', 'receipt_path' => 'file-1', 'payload' => ['receipt_file_id' => 'file-1'],
        ]);
    }

    /** The order as it stands once another payment settled it. */
    private function settleElsewhere(): void
    {
        $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'wallet', 'amount' => 50000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $this->order->update(['status' => 'paid']);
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

    // ── the wallet, while a receipt for the same order is being reviewed ─

    public function test_the_wallet_does_not_pay_an_order_whose_receipt_is_under_review(): void
    {
        $receipt = $this->cardReceipt();

        $this->tap($this->tenant, "pay:{$this->order->id}:wallet", self::BUYER);

        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'charged twice for one order');
        $this->assertSame('pending', $this->order->fresh()->status);
        $this->assertSame('pending', $receipt->fresh()->status, 'the receipt still waits for its reviewer');
        $this->assertStringContainsString('در حال بررسی', $this->alerts());
    }

    public function test_a_receipt_that_was_rejected_does_not_block_the_wallet(): void
    {
        $receipt = $this->cardReceipt();
        $receipt->update(['status' => 'failed']);

        $this->tap($this->tenant, "pay:{$this->order->id}:wallet", self::BUYER);

        $this->assertSame(150000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame('paid', $this->order->fresh()->status);
    }

    // ── the reviewer, approving a receipt for an order paid another way ─

    public function test_approving_a_receipt_for_an_order_paid_another_way_says_so(): void
    {
        $receipt = $this->cardReceipt();
        $this->settleElsewhere();

        $this->tap($this->tenant, "approve:{$receipt->id}", self::ADMIN);

        $said = $this->everything();
        $this->assertStringNotContainsString('کس دیگری هم‌زمان', $said, 'nobody else reviewed it');
        $this->assertStringContainsString('قبلاً از راه دیگری پرداخت شده', $said);
        $this->assertSame('pending', $receipt->fresh()->status, 'not confirmed onto a settled order');
        $this->assertSame('paid', $this->order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_genuinely_concurrent_review_keeps_its_own_message(): void
    {
        $receipt = $this->cardReceipt();
        $receipt->update(['status' => 'failed']);   // the other reviewer rejected it first

        $this->tap($this->tenant, "approve:{$receipt->id}", self::ADMIN);

        // Settled before the tap, so the lookup itself refuses it — no longer a pending receipt.
        $this->assertStringContainsString('قبلاً بررسی شده', $this->everything());
        $this->assertStringNotContainsString('قبلاً از راه دیگری پرداخت شده', $this->everything());
    }

    // ── the customer told their receipt was rejected ────────────────────

    /**
     * «پرداخت صحیح را انجام دهید … با پشتیبانی تماس بگیرید» — and not one button to do either with. The
     * order behind it has just been cancelled, so the invoice they paid from is dead too: the message
     * was the end of the road unless they knew to type /start.
     */
    public function test_a_rejected_receipt_leaves_the_customer_a_way_on(): void
    {
        $receipt = $this->cardReceipt();

        $this->tap($this->tenant, "prej:{$receipt->id}:amount", self::ADMIN);

        $toBuyer = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendMessage'
            && (int) ($c['params']['chat_id'] ?? 0) === self::BUYER));
        $this->assertCount(1, $toBuyer);
        $this->assertStringContainsString('رد شد', (string) $toBuyer[0]['params']['text']);
        $callbacks = $this->callbacks($toBuyer[0]['params']);
        $this->assertContains(NoticeAction::PREFIX.'menu:support', $callbacks, 'the support the text sends them to');
        $this->assertContains(NoticeAction::PREFIX.'menu:main', $callbacks);
    }

    public function test_a_customer_blocked_for_a_fake_receipt_is_offered_no_shop_buttons(): void
    {
        $receipt = $this->cardReceipt();

        $this->tap($this->tenant, "prejban:{$receipt->id}:fake", self::ADMIN);

        $toBuyer = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendMessage'
            && (int) ($c['params']['chat_id'] ?? 0) === self::BUYER));
        $this->assertCount(1, $toBuyer);
        $this->assertSame([], $this->callbacks($toBuyer[0]['params']), 'a banned customer cannot use them');
    }

    // ── a gateway confirmation on a settled order ───────────────────────

    private function gatewayPayment(): Payment
    {
        return $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'customgw', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
    }

    private function returnFromGateway(Payment $gw): void
    {
        $token = hash_hmac('sha256', $gw->id.':'.(int) $gw->amount, 's3cr3t');
        $this->get("/payments/callback/customgw/{$gw->id}?token={$token}");
    }

    /** @return list<string> what the BUYER was sent, in order */
    private function sentToBuyer(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            if ((int) ($body['chat_id'] ?? 0) === self::BUYER) {
                $out[] = (string) ($body['text'] ?? '');
            }
        }

        return $out;
    }

    /**
     * The money the gateway took for an order the wallet had already paid lands in the customer's
     * wallet — once, however often the gateway replays its callback — and both sides hear about it.
     */
    public function test_a_gateway_payment_on_an_already_paid_order_becomes_wallet_credit_once(): void
    {
        $gw = $this->gatewayPayment();
        $this->settleElsewhere();

        $this->returnFromGateway($gw);
        $this->returnFromGateway($gw);   // replayed

        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame('paid', $this->order->fresh()->status);
        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance, 'the captured 50,000 is theirs again, exactly once');
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->buyer->id)->where('type', 'late_payment')->count());
        $this->assertSame(50000, (int) $gw->fresh()->payload['late_payment_credited']);
        $this->assertSame(1, AuditLog::where('action', 'payment.paid_on_settled_order')->where('subject_id', $gw->id)->count());

        $toBuyer = array_filter($this->sentToBuyer(), fn ($t) => str_contains($t, 'به کیف پول شما اضافه شد'));
        $this->assertCount(1, $toBuyer, 'the customer is told once that the money is in their wallet');
        $this->assertStringContainsString((string) $this->order->tracking_number, reset($toBuyer));
        $this->assertStringContainsString('250,000', reset($toBuyer), 'with their new balance');

        $notices = array_filter($this->sentBy(), fn ($t) => str_contains($t, 'سفارشِ تسویه‌شده') && str_contains($t, 'به کیف پول مشتری واریز شد'));
        $this->assertCount(1, $notices, 'the shop is told the money went to the wallet, not that it is waiting on them');
        $this->assertSame([], array_filter($this->sentBy(), fn ($t) => str_contains($t, 'روی هیچ سفارشی اعمال نشد')));
    }

    /**
     * Two tabs of the same gateway: the first confirms and fulfils the order, the second arrives for
     * an order that is now paid. The second payment is credited to the wallet, the first is not
     * touched, and a replay of the second credits nothing more.
     */
    public function test_an_order_paid_twice_through_the_gateway_credits_the_second_payment_to_the_wallet(): void
    {
        $first = $this->gatewayPayment();
        $second = $this->gatewayPayment();

        $this->returnFromGateway($first);
        $this->assertSame('paid', $this->order->fresh()->status);
        $this->assertSame('confirmed', $first->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'the sale itself is not wallet money');

        $this->returnFromGateway($second);
        $this->returnFromGateway($second);   // the gateway retries

        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame('pending', $second->fresh()->status, 'never confirmed onto a settled order');
        $this->assertNotNull($second->fresh()->payload['paid_on_settled_order']);
        $this->assertArrayNotHasKey('paid_on_settled_order', $first->fresh()->payload ?? [], 'the payment that bought the service is untouched');
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->buyer->id)->where('type', 'late_payment')->count());
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    /**
     * The wallet confirmed the order a moment ago and its fulfilment has not finished, so the order
     * still reads `pending`. Gateway money arriving now is the same second payment — wallet credit,
     * not a «retired invoice» left for a person to settle.
     */
    public function test_a_gateway_payment_while_another_payment_is_still_settling_the_order_is_wallet_credit(): void
    {
        $gw = $this->gatewayPayment();
        $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'wallet', 'amount' => 50000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $this->returnFromGateway($gw);

        $this->assertSame('pending', $gw->fresh()->status, 'never a second confirmation on one order');
        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertNotNull($gw->fresh()->payload['paid_on_settled_order'] ?? null);
    }

    /** A refunded order is settled too: a late gateway payment on it is wallet money, not a sale. */
    public function test_a_gateway_payment_on_a_refunded_order_is_wallet_credit(): void
    {
        $gw = $this->gatewayPayment();
        $this->order->update(['status' => 'refunded']);

        $this->returnFromGateway($gw);

        $this->assertSame('refunded', $this->order->fresh()->status);
        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * The ledger row says what it is. «بازپرداخت» would describe it as money the shop charged and
     * gave back; «شارژ کیف پول» as a load the customer asked for. It is neither, and the customer's
     * own history has to be able to say so.
     */
    public function test_the_ledger_row_is_labelled_as_a_late_payment(): void
    {
        $gw = $this->gatewayPayment();
        $this->settleElsewhere();

        $this->returnFromGateway($gw);

        $row = WalletTransaction::where('bot_user_id', $this->buyer->id)->latest('id')->first();
        $this->assertSame('late_payment', $row->type);
        $this->assertSame(Payment::class, $row->reference_type);
        $this->assertSame($gw->id, (int) $row->reference_id);
        $this->assertStringContainsString((string) $this->order->tracking_number, (string) $row->description);
        $this->assertNotSame('late_payment', WalletTransaction::typeLabel('late_payment'), 'the type has a Persian label');
    }

    /**
     * The «کارمزد درگاه» a customer paid on top went to the gateway, not to the shop: the wallet gets
     * the base, exactly as a top-up through the same gateway would have.
     */
    public function test_a_gateway_surcharge_is_not_credited_to_the_wallet(): void
    {
        $gw = $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'customgw', 'amount' => 52000, 'surcharge_amount' => 2000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $this->settleElsewhere();

        $this->returnFromGateway($gw);

        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance, '50,000 base, not the 52,000 the gateway took');
        $this->assertSame(50000, (int) $gw->fresh()->payload['late_payment_credited']);
    }

    /**
     * A reseller who bought on credit and then also paid a gateway paid that second time with their
     * OWN money: it lands in their wallet, and their credit line is not touched.
     */
    public function test_a_reseller_credit_buyers_late_payment_goes_to_their_wallet_not_their_credit_line(): void
    {
        $reseller = Reseller::create([
            'bot_user_id' => $this->buyer->id, 'parent_tenant_id' => $this->tenant->id,
            'tier' => 'normal', 'credit' => 300000, 'status' => 'active',
        ]);
        $gw = $this->gatewayPayment();
        $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'rcredit', 'amount' => 50000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $this->order->update(['status' => 'paid', 'reseller_id' => $reseller->id, 'meta' => ['reseller_buy' => true]]);

        $this->returnFromGateway($gw);

        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame(300000, (int) $reseller->fresh()->credit, 'never a reseller line');
    }

    /**
     * Crypto confirmations arrive as server-to-server webhooks, not a browser coming back. They take
     * the same branch, credit the same wallet once, and the provider still gets its JSON 2xx — a
     * redirect or an error would make it retry the delivery.
     */
    public function test_a_crypto_webhook_on_a_settled_order_credits_the_wallet_once_and_answers_json(): void
    {
        $provider = Mockery::mock(NowPaymentsProvider::class);
        $provider->shouldReceive('verify')->andReturn(new PaymentResult('confirmed', 'np-1', 50000));
        $manager = Mockery::mock(PaymentManager::class);
        $manager->shouldReceive('forRail')->with('nowpay')->andReturn($provider);
        $this->app->instance(PaymentManager::class, $manager);

        $np = $this->order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'nowpay', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $this->settleElsewhere();

        $this->post("/payments/callback/nowpay/{$np->id}")->assertOk()->assertJson(['ok' => true]);
        $this->post("/payments/callback/nowpay/{$np->id}")->assertOk()->assertJson(['ok' => true]);   // IPN retry

        $this->assertSame(250000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->buyer->id)->where('type', 'late_payment')->count());
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }
}
