<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\Providers\CryptomusProvider;
use App\Payments\Providers\NowPaymentsProvider;
use App\Payments\Providers\PlisioProvider;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A dollar-priced rail (NowPayments, Plisio, Cryptomus) refusing an amount under its own minimum.
 *
 * Their floors live in their dashboards, so the bot cannot hide the rail in advance; what it can do is
 * tell the customer the amount is too small for this rail instead of «try again later», which sent a
 * customer topping up 50,000 Toman back to the same refusal.
 */
class InvoiceRefusalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
    }

    public function test_nowpayments_under_its_minimum_is_a_refusal_the_customer_can_act_on(): void
    {
        Http::fake(['*' => Http::response(['statusCode' => 400, 'code' => 'AMOUNT_MINIMAL_ERROR', 'message' => 'Crypto amount 0.43 is less than minimal'], 400)]);
        $payment = $this->payment(['nowpay' => ['api_key' => 'K', 'usd_irt_rate' => '115000']], 'nowpay', 50000);

        $this->expectException(InvoiceRefused::class);
        app(NowPaymentsProvider::class)->createInvoice($payment);
    }

    public function test_any_other_nowpayments_refusal_stays_a_plain_failure(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid API key'], 403)]);
        $payment = $this->payment(['nowpay' => ['api_key' => 'K', 'usd_irt_rate' => '115000']], 'nowpay', 50000);

        try {
            app(NowPaymentsProvider::class)->createInvoice($payment);
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(InvoiceRefused::class, $e);
            $this->assertStringContainsString('Invalid API key', $e->getMessage());
        }
    }

    public function test_plisio_under_its_minimum_is_a_refusal(): void
    {
        Http::fake(['*' => Http::response(['status' => 'error', 'data' => ['name' => 'InvalidArgument', 'message' => 'The amount is less than the minimum: 1 USD', 'code' => 0]])]);
        $payment = $this->payment(['plisio' => ['api_key' => 'K', 'usd_irt_rate' => '115000']], 'plisio', 50000);

        $this->expectException(InvoiceRefused::class);
        app(PlisioProvider::class)->createInvoice($payment);
    }

    public function test_cryptomus_under_its_minimum_is_a_refusal(): void
    {
        Http::fake(['*' => Http::response(['state' => 1, 'message' => 'Validation error', 'errors' => ['amount' => ['The amount must be at least 1.']]], 422)]);
        $payment = $this->payment(['crypto' => ['cryptomus_merchant_id' => 'M', 'cryptomus_api_key' => 'K', 'usdt_irt_rate' => '115000']], 'crypto', 50000);

        $this->expectException(InvoiceRefused::class);
        app(CryptomusProvider::class)->createInvoice($payment);
    }

    public function test_the_customer_is_told_the_amount_is_under_the_rails_minimum_and_no_payment_is_left_open(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Crypto amount 0.43 is less than minimal'], 400)]);
        $tenant = $this->shop(['nowpay' => ['api_key' => 'K', 'usd_irt_rate' => '115000']]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'A']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        $out = $this->tap($tenant, 555, "pay:{$order->id}:nowpay");

        $this->assertStringContainsString('این مبلغ از حداقل پرداخت این درگاه کمتر است', $out);
        $this->assertStringNotContainsString('بعداً دوباره تلاش کنید', $out);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, Payment::where('order_id', $order->id)->where('status', 'pending')->count());
    }

    private function shop(array $paymentConfig): Tenant
    {
        return Tenant::create([
            'slug' => 'acme-'.uniqid(), 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => $paymentConfig,
        ]);
    }

    private function payment(array $paymentConfig, string $rail, int $amount): Payment
    {
        $tenant = $this->shop($paymentConfig);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        return $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => $rail, 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ])->fresh();
    }

    private function tap(Tenant $tenant, int $from, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => time(),
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
