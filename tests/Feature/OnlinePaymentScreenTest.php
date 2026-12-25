<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Services\PaymentReviewService;
use App\Support\CustomGateways;
use App\Support\HeldPayments;
use App\Support\PayoutAddressNotice;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «✅ پرداخت کردم» on an online invoice, and the «⚠️ پرداخت‌های معطل» finance decides on. */
class OnlinePaymentScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 555;

    private Tenant $shop;

    private BotUser $buyer;

    private Order $order;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->shop = Tenant::create([
            'slug' => 'op', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:OP', 'bot_username' => 'opbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]], 'payment_config' => [],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Boss']);
        $this->buyer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::BUYER, 'first_name' => 'Buyer', 'wallet_balance' => 0]);
        $this->order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->buyer->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 50000,
            'currency' => 'IRT', 'tracking_number' => 'TRK1', 'meta' => ['wallet_topup' => true],
        ]);
        $this->freshBot();
    }

    public function test_a_gateway_the_bot_can_ask_confirms_the_moment_the_customer_taps(): void
    {
        $id = CustomGateways::add($this->shop, ['name' => 'G', 'pay_url' => 'https://g.test/go', 'verify_url' => 'https://g.test/verify']);
        $payment = $this->payment(['gw' => $id]);
        Http::fake(['g.test/*' => Http::sequence()->push(['status' => 'unpaid'])->push(['status' => 'paid'])]);

        $this->assertStringContainsString('هنوز پرداختی ثبت نکرده', $this->tap("paychk:{$payment->id}", self::BUYER));
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertStringContainsString('چند ثانیه صبر کنید', $this->tap("paychk:{$payment->id}", self::BUYER), 'the gateway is not hammered');

        Cache::flush();
        $this->assertStringContainsString('پرداخت شما تأیید شد', $this->tap("paychk:{$payment->id}", self::BUYER));
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance);
        $this->tap("paychk:{$payment->id}", self::BUYER);
        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance, 'credited once');
    }

    /** A gateway with neither a verify link nor a key: nobody to ask, so a person is — once. */
    public function test_a_gateway_nobody_can_ask_goes_to_finance_and_is_approved_there(): void
    {
        $payment = $this->saysPaid();

        $list = $this->tap('admin:heldpays', self::ADMIN);
        $this->assertStringContainsString("heldpay:{$payment->id}", $list);
        $this->assertStringContainsString('TRK1', $this->tap("heldpay:{$payment->id}", self::ADMIN));
        $this->tap("heldpayok:{$payment->id}", self::ADMIN);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame(0, HeldPayments::query($this->shop)->count());
        $this->tap("heldpayok:{$payment->id}", self::ADMIN);
        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance, 'a second tap on an old card pays nothing');
    }

    public function test_finance_can_say_no_and_the_customer_hears_it(): void
    {
        $payment = $this->saysPaid();

        $out = $this->tap("heldpayno:{$payment->id}", self::ADMIN);

        $this->assertNotSame('pending', $payment->fresh()->status);
        $this->assertNotSame('confirmed', $payment->fresh()->status);
        $this->assertSame(0, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertStringContainsString('"chat_id":'.self::BUYER, $out);
    }

    public function test_nobody_else_reaches_the_queue_or_another_customers_invoice(): void
    {
        $payment = $this->saysPaid();
        $other = 777;
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => $other, 'first_name' => 'X']);

        $this->assertStringContainsString('پیدا نشد', $this->tap("paychk:{$payment->id}", $other));
        foreach (["heldpay:{$payment->id}", "heldpayok:{$payment->id}", "heldpayno:{$payment->id}"] as $data) {
            $this->assertStringNotContainsString('TRK1', $this->tap($data, $other), $data);
        }
        $this->assertSame('pending', $payment->fresh()->status);

        // Another shop's finance admin holds the id, not the payment.
        $foreign = Tenant::create(['slug' => 'op2', 'name' => 'B', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '2:OP', 'branding' => ['name' => 'B', 'admin_ids' => [self::ADMIN]]]);
        BotUser::create(['tenant_id' => $foreign->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Boss']);
        $this->tap("heldpayok:{$payment->id}", self::ADMIN, $foreign);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    /**
     * A tap in the bot arrives in an HTTP request of its own, whose body is Telegram's update. CubePay's provider read
     * it as a callback about another invoice and never asked the gateway.
     */
    public function test_a_tap_asks_the_gateway_even_though_the_request_carries_telegrams_update(): void
    {
        $this->shop->update(['payment_config' => ['cubepay' => ['api_token' => 't']], 'switches' => ['payment_cubepay' => true]]);
        $payment = $this->payment([]);
        $payment->update(['rail' => 'cubepay', 'external_ref' => 'AUTH1']);
        Http::fake(['*verify-payment*' => Http::response(['success' => true, 'status' => 'verified', 'order_id' => (string) $payment->id, 'amount' => 500000])]);
        $update = Request::create('/bot/x', 'POST', content: json_encode(['update_id' => 1, 'callback_query' => ['data' => "paychk:{$payment->id}"]]));
        $this->app->instance('request', $update);

        $this->assertStringContainsString('پرداخت شما تأیید شد', $this->tap("paychk:{$payment->id}", self::BUYER));

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame($update, request(), 'the live request is put back');
    }

    /** The order's total went up while its payment was held: the money is the customer's, and finance is told so. */
    public function test_a_held_payment_of_an_order_that_grew_goes_to_the_wallet_and_says_so(): void
    {
        $this->order->update(['type' => 'new', 'amount' => 80000, 'meta' => []]);
        $payment = $this->payment(['held_for_support' => ['reason' => 'x', 'details' => []]]);

        $out = $this->tap("heldpayok:{$payment->id}", self::ADMIN);

        $this->assertSame(50000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertStringContainsString('به کیف پول مشتری رفت', $out);
        $this->assertStringNotContainsString('جای دیگری', $out);
    }

    /** The money could not be written down: the gateway is told to call again instead of «OK». */
    public function test_a_callback_whose_settlement_failed_is_not_acknowledged(): void
    {
        $id = CustomGateways::add($this->shop, ['name' => 'G', 'pay_url' => 'https://g.test/go', 'verify_url' => 'https://g.test/verify']);
        $payment = $this->payment(['gw' => $id]);
        Http::fake(['g.test/*' => Http::response(['status' => 'paid'])]);
        $review = $this->partialMock(PaymentReviewService::class, fn ($m) => $m->shouldReceive('approve')->andThrow(new RuntimeException('deadlock')));
        $result = app(PaymentManager::class)->forRail('customgw')->verify($payment);

        $this->assertTrue($result->isConfirmed());
        $this->assertFalse($review->settleVerdict($payment, $result, 'customgw'));
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_changed_payout_address_is_told_to_finance_with_both_addresses(): void
    {
        PayoutAddressNotice::send($this->shop, $this->buyer, 'کیف پول <تتر>', 'NEWADDR', 'OLDADDR');

        $out = $this->sent();
        $this->assertStringContainsString('NEWADDR', $out);
        $this->assertStringContainsString('OLDADDR', $out);
        $this->assertStringContainsString('&lt;تتر&gt;', $out);
        $this->assertStringContainsString('"chat_id":'.self::ADMIN, $out);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function saysPaid(): Payment
    {
        $id = CustomGateways::add($this->shop, ['name' => 'Link', 'pay_url' => 'https://link.test/go']);
        $payment = $this->payment(['gw' => $id]);

        $first = $this->tap("paychk:{$payment->id}", self::BUYER);
        $this->assertStringContainsString('به فروشنده خبر دادیم', $first);
        $this->assertStringContainsString('مشتری می‌گوید پرداخت کرده', $first);
        Cache::flush();
        $again = $this->tap("paychk:{$payment->id}", self::BUYER);
        $this->assertStringContainsString('در صف بررسی', $again);
        $this->assertStringNotContainsString('مشتری می‌گوید پرداخت کرده', $again, 'finance is told once');

        return $payment;
    }

    /** @param array<string, mixed> $payload */
    private function payment(array $payload): Payment
    {
        return $this->order->payments()->create([
            'tenant_id' => $this->shop->id, 'rail' => 'customgw', 'amount' => 50000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => $payload,
        ]);
    }

    private function freshBot(): void
    {
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    /** Everything the bot sent, to anybody, for one tap. */
    private function tap(string $data, int $from, ?Tenant $tenant = null): string
    {
        $this->freshBot();
        BotHandlers::register($this->bot, ($tenant ?? $this->shop)->fresh());
        $hydrator = new ReflectionProperty(Nutgram::class, 'hydrator')->getValue($this->bot);
        $who = ['id' => $from, 'is_bot' => false, 'first_name' => 'A'];
        $this->bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $who,
                'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => $who]],
        ]));

        return $this->sent();
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
