<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\PaymentManager;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\IranPayProvider;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\Switches;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * IranPay (Tetra98 API v1), AbanGateway and CubePay's crypto side, from their PUBLIC docs
 * (tetra98.com/docs, github.com/AbanGateway/docs, github.com/cubepy/cubepay-doc). Every gateway is faked by ONE closure
 * routed by URL and driven by properties (Http::fake merges stubs). No money moves.
 *
 * Signatures are computed here from each spec's own wording, not with the provider's helper, so a provider and a test
 * that both got the recipe wrong cannot agree with each other.
 */
class MirzaGatewaysTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 900;

    private const IP_KEY = 'tetra_api_key_1';

    private const IP_HOOK = 'whsec_tetra_hook';

    private const AB_TOKEN = 'ag_live_token_abc';

    private const AB_SECRET = 'aban_signing_secret';

    private const CC_TOKEN = 'cube_crypto_token';

    private Nutgram $outbox;

    /** @var list<array{string,string,array}> */
    private array $http = [];

    // IranPay
    private array $ipCreate = [];   // error override: [status, body]

    private array $ipVerify = [200, []];

    private int $ipVerifyCalls = 0;

    private int $ipProbe = 404;

    // AbanGateway
    private array $abGet = [200, []];

    private array $abVerify = [200, []];

    private int $abGetCalls = 0;

    private int $abVerifyCalls = 0;

    private int $abProbe = 404;

    // CubePay crypto
    private array $ccCreate = [];

    private array $ccStatus = [200, ['success' => true, 'status' => 'waiting']];

    private int $ccStatusCalls = 0;

    private int $ccProbe = 400;

    private ?string $ccPriceEcho = null;

    /** A test may take over the wire for a moment: return a response (or throw) to answer, null to fall through. */
    private ?\Closure $wire = null;

    private string $ccMethod = 'crypto';

    private array $ccCardVerify = [402, []];

    private int $ccCardVerifyCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_base_url' => 'https://bot.test']);
        $this->outbox = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->outbox);
        TelegramSender::flushBots();

        Http::fake(function (Request $r) {
            $this->http[] = [$r->method(), $r->url(), $r->data()];
            if ($this->wire !== null && ($taken = ($this->wire)($r)) !== null) {
                return $taken;
            }
            $url = $r->url();
            $path = parse_url($url, PHP_URL_PATH);

            // ── IranPay (Tetra98 v1)
            if ($url === IranPayProvider::BASE.'/payments' && $r->method() === 'POST') {
                if ($this->ipCreate !== []) {
                    // an error answer for the first attempt only when it names the field it complains about
                    [$status, $body, $when] = $this->ipCreate + [2 => null];
                    if ($when === null || (($when === 'webhook') && isset($r->data()['webhook_url'])) || (($when === 'callback') && ! str_starts_with((string) $r->data()['callback_url'], 'https://t.me/'))) {
                        return Http::response($body, $status);
                    }
                }

                return Http::response([
                    'token' => 'tok_1', 'payment_url' => 'https://tetrapay.online/pay/tok_1', 'bot_payment_url' => 'https://t.me/Tetra98_Bot?start=pay_tok_1',
                    'amount' => $r->data()['amount'], 'payable_amount' => (string) ((int) $r->data()['amount'] + 62500), 'net_amount' => $r->data()['amount'],
                    'fee_total' => '1', 'fee_payer' => '62500', 'fee_merchant' => '0', 'expires_at' => now()->addHour()->toIso8601String(),
                ], 201);
            }
            if ($url === IranPayProvider::BASE.'/payments/tok_1/verify') {
                $this->ipVerifyCalls++;

                return Http::response($this->ipVerify[1], $this->ipVerify[0]);
            }
            if ($url === IranPayProvider::BASE.'/payments/healthcheck') {
                return Http::response(['error' => ['code' => 'NOT_FOUND']], $this->ipProbe);
            }

            // ── AbanGateway
            if ($url === AbanGatewayProvider::BASE.'/invoices' && $r->method() === 'POST') {
                return Http::response([
                    'invoice_id' => 'inv_1', 'status' => 'pending', 'amount_rial' => $r->data()['amount_rial'], 'payable_rial' => $r->data()['amount_rial'] + 3240,
                    'payable_toman' => intdiv($r->data()['amount_rial'], 10) + 324, 'order_id' => $r->data()['order_id'], 'card_number' => '6037991234567890',
                    'card_holder' => 'X', 'bank' => 'ملی', 'iban' => null, 'account_number' => null, 'payment_url' => 'https://abangateway.ir/pay/inv_1',
                    'expires_at' => now()->addHour()->toIso8601String(), 'paid_at' => null, 'is_test' => false, 'agent' => null,
                ], 201);
            }
            if ($url === AbanGatewayProvider::BASE.'/invoices/inv_1') {
                $this->abGetCalls++;

                return Http::response($this->abGet[1], $this->abGet[0]);
            }
            if ($url === AbanGatewayProvider::BASE.'/invoices/inv_1/verify') {
                $this->abVerifyCalls++;

                return Http::response($this->abVerify[1], $this->abVerify[0]);
            }
            if ($url === AbanGatewayProvider::BASE.'/invoices/inv_healthcheck') {
                return Http::response(['error' => ['code' => 'invoice_not_found']], $this->abProbe);
            }

            // ── CubePay crypto
            if ($url === CubeCryptoProvider::CREATE) {
                if ($r->data() === []) {
                    return Http::response(['success' => false, 'message' => 'order_id missing'], $this->ccProbe);
                }
                if ($this->ccCreate !== []) {
                    return Http::response($this->ccCreate[1], $this->ccCreate[0]);
                }
                if ($this->ccMethod === 'card') {
                    return Http::response(['success' => true, 'method' => 'card', 'pay_page_url' => 'https://cubevps.ir/smspay/pay.php?authority=CAUTH1', 'authority' => 'CAUTH1', 'card' => ['number' => '6219861900412221'], 'pay_amount_toman' => $r->data()['price_amount'] + 72, 'expires_in_minutes' => 30]);
                }
                if ($this->ccMethod === 'choice') {
                    return Http::response(['success' => true, 'method' => 'choice', 'pay_page_url' => 'https://cubevps.ir/pay/choose.php?token=CHOICE1']);
                }

                return Http::response(['success' => true, 'method' => 'crypto', 'pay_page_url' => 'https://cubevps.ir/crypto/pay.php?token=PUBTOKEN', 'price_amount_toman' => $this->ccPriceEcho !== null ? (int) $this->ccPriceEcho : $r->data()['price_amount'], 'customer_fee_share_toman' => 1200, 'expires_in_minutes' => 60]);
            }
            if ($path === '/pay/check-order-status.php') {
                $this->ccStatusCalls++;

                return Http::response($this->ccStatus[1], $this->ccStatus[0]);
            }
            if ($url === CubeCryptoProvider::CARD_VERIFY) {
                $this->ccCardVerifyCalls++;

                return Http::response($this->ccCardVerify[1], $this->ccCardVerify[0]);
            }

            return Http::response('', 404);
        });
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** @return array{Tenant, BotUser, Payment} a pending 250,000-Toman wallet top-up on $rail */
    private function world(string $rail, int $amount = 250000, ?array $config = null): array
    {
        $tenant = Tenant::create([
            'slug' => 'mg'.random_int(1, 99999), 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => 'tok'.random_int(1, 99999), 'bot_username' => 'mgbot', 'branding' => ['admin_ids' => [self::OWNER]],
            'switches' => ['payment_iranpay' => true, 'payment_abangateway' => true, 'payment_cubecrypto' => true],
            'payment_config' => $config ?? [
                'iranpay' => ['api_key' => self::IP_KEY, 'webhook_key' => self::IP_HOOK],
                'abangateway' => ['api_token' => self::AB_TOKEN, 'webhook_secret' => self::AB_SECRET],
                'cubecrypto' => ['api_token' => self::CC_TOKEN],
            ],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Admin']);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        $payment = $order->payments()->create(['tenant_id' => $tenant->id, 'rail' => $rail, 'amount' => $amount, 'currency' => 'IRT', 'status' => 'pending']);

        return [$tenant, $user, $payment];
    }

    private function holdAlerts(): int
    {
        $n = 0;
        foreach ($this->outbox->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains(TelegramRequests::raw($r['request']), 'پرداخت نیازمند بررسی')) {
                $n++;
            }
        }

        return $n;
    }

    private function sentTo(string $url): array
    {
        return collect($this->http)->first(fn ($c) => $c[1] === $url && $c[2] !== [])[2];
    }

    // ═══ IranPay ════════════════════════════════════════════════════════════════════════

    private function ipInvoice(Payment $payment): Payment
    {
        app(IranPayProvider::class)->createInvoice($payment);

        return $payment->fresh();
    }

    private function ipPaid(Payment $payment, array $over = []): array
    {
        return [200, $over + ['token' => 'tok_1', 'status' => 'paid', 'order_id' => (string) $payment->id, 'amount' => '2500000', 'payable_amount' => '2562500', 'received_amount' => '2562500', 'method' => 'online', 'verified_before' => false]];
    }

    private function ipWebhook(Payment $payment, array $over = [], ?int $t = null, ?string $key = null, bool $sign = true)
    {
        $body = json_encode($over + ['event' => 'payment.paid', 'event_id' => 'e1', 'token' => 'tok_1', 'status' => 'paid', 'order_id' => (string) $payment->id, 'amount' => '2500000', 'payable_amount' => '2562500', 'received_amount' => '2562500', 'method' => 'online']);
        $t ??= time();
        // The spec: v1 = HMAC-SHA256 over "<t>.<raw body>" keyed by the webhook key.
        $headers = ['CONTENT_TYPE' => 'application/json'] + ($sign ? ['HTTP_X_TETRAPAY_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, $key ?? self::IP_HOOK)] : []);

        return $this->call('POST', "/payments/callback/iranpay/{$payment->id}", [], [], [], $headers, $body);
    }

    public function test_an_iranpay_link_is_asked_in_rial_strings_with_our_ids_and_the_shops_own_key(): void
    {
        [, , $payment] = $this->world('iranpay');

        $invoice = app(IranPayProvider::class)->createInvoice($payment);

        $sent = $this->sentTo(IranPayProvider::BASE.'/payments');
        $this->assertSame('2500000', $sent['amount'], 'rial, as a string');
        $this->assertSame((string) $payment->id, $sent['order_id']);
        $this->assertSame("https://bot.test/payments/callback/iranpay/{$payment->id}", $sent['callback_url']);
        $this->assertSame("https://bot.test/payments/callback/iranpay/{$payment->id}", $sent['webhook_url'], 'the shop has a webhook key');
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::IP_KEY));
        $this->assertSame('https://tetrapay.online/pay/tok_1', $invoice->payUrl);
        $this->assertSame('tok_1', $payment->fresh()->external_ref);
        $this->assertArrayHasKey('🤖 پرداخت در ربات تتراپی', $invoice->links);
        $this->assertNotSame([], $invoice->notes, 'the buyer is told the figure the gateway asks for');
    }

    public function test_without_a_webhook_key_no_webhook_address_is_sent(): void
    {
        [, , $payment] = $this->world('iranpay', 250000, ['iranpay' => ['api_key' => self::IP_KEY]]);

        $this->ipInvoice($payment);

        $this->assertArrayNotHasKey('webhook_url', $this->sentTo(IranPayProvider::BASE.'/payments'));
    }

    public function test_a_refused_webhook_address_and_a_refused_return_address_each_fall_back(): void
    {
        [, , $payment] = $this->world('iranpay');
        $this->ipCreate = [422, ['error' => ['code' => 'INVALID_WEBHOOK', 'message' => 'x']], 'webhook'];
        $this->ipInvoice($payment);
        $this->assertSame('tok_1', $payment->fresh()->external_ref);
        $this->assertFalse($payment->fresh()->payload['iranpay']['webhook']);

        [, , $second] = $this->world('iranpay');
        $this->http = [];
        $this->ipCreate = [422, ['error' => ['code' => 'INVALID_CALLBACK', 'message' => 'x']], 'callback'];
        $this->ipInvoice($second);
        $last = collect($this->http)->filter(fn ($c) => $c[1] === IranPayProvider::BASE.'/payments')->last()[2];
        $this->assertSame("https://t.me/mgbot?start=paid-{$second->id}", $last['callback_url']);
    }

    public function test_an_amount_under_the_gateways_floor_is_a_refusal_the_customer_can_act_on(): void
    {
        [, , $payment] = $this->world('iranpay', 2000);
        $this->ipCreate = [422, ['error' => ['code' => 'AMOUNT_OUT_OF_RANGE', 'message' => 'x', 'min' => '100000', 'max' => '1000000000']]];

        $this->expectException(InvoiceRefused::class);
        app(IranPayProvider::class)->createInvoice($payment);
    }

    public function test_iranpay_refuses_without_the_shops_key(): void
    {
        [, , $payment] = $this->world('iranpay', 250000, ['iranpay' => []]);

        $this->expectException(\RuntimeException::class);
        app(IranPayProvider::class)->createInvoice($payment);
    }

    public function test_a_browser_return_is_a_nudge_and_our_own_verify_credits_the_orders_own_amount_once(): void
    {
        [, $user, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = $this->ipPaid($payment);

        // The browser says «paid» in the query string — which proves nothing; the verify call does.
        $this->get("/payments/callback/iranpay/{$payment->id}?token=tok_1&status=paid")->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'the order amount, not the 256,250 the page asked for');
        $this->assertSame(1, $this->ipVerifyCalls);

        $this->get("/payments/callback/iranpay/{$payment->id}?token=tok_1&status=paid")->assertOk();
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'a replay credits nothing more');
        $this->assertSame(0, $this->holdAlerts());
    }

    public function test_a_status_paid_in_the_query_without_a_paid_verify_credits_nothing(): void
    {
        [, $user, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = [200, ['token' => 'tok_1', 'status' => 'created', 'order_id' => (string) $payment->id, 'amount' => '2500000']];

        $this->get("/payments/callback/iranpay/{$payment->id}?token=tok_1&status=paid")->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_paid_answer_for_another_order_or_amount_or_a_short_settlement_is_held_for_support(): void
    {
        foreach ([['order_id' => '999999'], ['amount' => '1000000'], ['partial' => true, 'received_amount' => '1200000']] as $i => $override) {
            [, $user, $payment] = $this->world('iranpay');
            $payment = $this->ipInvoice($payment);
            $this->ipVerify = $this->ipPaid($payment, $override);

            $this->get("/payments/callback/iranpay/{$payment->id}")->assertOk();

            $this->assertSame('pending', $payment->fresh()->status, "case {$i}");
            $this->assertSame(0, (int) $user->fresh()->wallet_balance);
            $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
        }
        $this->assertSame(3, $this->holdAlerts());
    }

    public function test_an_expired_link_is_marked_dead_and_an_unreachable_gateway_asks_for_a_retry(): void
    {
        [, $user, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);

        $this->ipVerify = [200, ['status' => 'expired', 'order_id' => (string) $payment->id]];
        $this->get("/payments/callback/iranpay/{$payment->id}")->assertOk();
        $this->assertSame('pending', $payment->fresh()->status, 'a late payment must still be able to land');
        $this->assertSame('expired', $payment->fresh()->payload['dead_status']);

        foreach ([500, 429, 401] as $status) {
            $this->ipVerify = [$status, []];
            $this->get("/payments/callback/iranpay/{$payment->id}")->assertStatus(503);
        }
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_correctly_signed_webhook_for_this_payment_triggers_the_verify_and_credits_once(): void
    {
        [, $user, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = $this->ipPaid($payment);

        $this->ipWebhook($payment)->assertOk();
        $this->ipWebhook($payment)->assertOk();   // Tetra98 retries until 2xx

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_webhook_that_does_not_authenticate_or_describe_this_payment_spends_no_verify(): void
    {
        [, $user, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = $this->ipPaid($payment);

        $this->ipWebhook($payment, key: 'whsec_wrong')->assertOk();                 // forged signature
        $this->ipWebhook($payment, t: time() - 3600)->assertOk();                   // replayed an hour later
        $this->ipWebhook($payment, ['order_id' => '999999'])->assertOk();           // genuine, but another order
        $this->ipWebhook($payment, ['amount' => '1000000'])->assertOk();            // genuine, but another amount
        $this->ipWebhook($payment, ['token' => 'tok_other'])->assertOk();          // genuine, but another link
        $this->ipWebhook($payment, ['event' => 'payment.underpaid'])->assertOk();  // not a payment
        $this->call('POST', "/payments/callback/iranpay/{$payment->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TETRAPAY_SIGNATURE' => 'garbage'], '{"status":"paid"}')->assertOk();

        $this->assertSame(0, $this->ipVerifyCalls);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_signed_webhook_is_ignored_when_the_shop_has_no_webhook_key(): void
    {
        [, , $payment] = $this->world('iranpay', 250000, ['iranpay' => ['api_key' => self::IP_KEY]]);
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = $this->ipPaid($payment);

        $this->ipWebhook($payment)->assertOk();

        $this->assertSame(0, $this->ipVerifyCalls);
    }

    public function test_iranpay_signature_vector(): void
    {
        // The recipe from tetra98.com/docs: HMAC-SHA256(key, "{t}.{raw body}"), hex.
        $this->assertSame(hash_hmac('sha256', '1727605304.{"a":1}', 'whsec_x'), IranPayProvider::signature('1727605304', '{"a":1}', 'whsec_x'));
    }

    public function test_iranpay_health_asks_for_a_link_that_cannot_exist(): void
    {
        [$tenant] = $this->world('iranpay');
        $this->assertTrue(app(IranPayProvider::class)->health($tenant)['key']);

        $this->ipProbe = 401;
        $this->assertFalse(app(IranPayProvider::class)->health($tenant)['key']);
        $this->assertSame([], collect($this->http)->filter(fn ($c) => $c[0] === 'POST' && $c[1] === IranPayProvider::BASE.'/payments')->all(), 'nothing was created');
    }

    // ═══ AbanGateway ════════════════════════════════════════════════════════════════════

    private function abInvoice(Payment $payment): Payment
    {
        app(AbanGatewayProvider::class)->createInvoice($payment);

        return $payment->fresh();
    }

    private function abPaid(Payment $payment, array $over = []): array
    {
        return [200, $over + ['invoice_id' => 'inv_1', 'status' => 'paid', 'amount_rial' => 2500000, 'payable_rial' => 2503240, 'order_id' => (string) $payment->id, 'is_test' => false]];
    }

    private function abWebhook(Payment $payment, array $over = [], ?string $secret = null, bool $sign = true, ?string $signature = null)
    {
        $body = json_encode($over + ['event' => 'invoice.paid', 'invoice_id' => 'inv_1', 'order_id' => (string) $payment->id, 'amount_rial' => 2500000, 'payable_rial' => 2503240, 'fee_rial' => 40000, 'status' => 'paid', 'is_test' => false, 'paid_at' => now()->toIso8601String(), 'metadata' => null, 'agent' => null, 'confirmed_by_hand' => false, 'paid_via' => 'card', 'crypto' => null]);
        // The spec: X-Signature = hex HMAC-SHA256 over the RAW body with the shop's signing key.
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_EVENT' => 'invoice.paid'] + ($sign ? ['HTTP_X_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, $secret ?? self::AB_SECRET)] : []);

        return $this->call('POST', "/payments/callback/abangateway/{$payment->id}", [], [], [], $headers, $body);
    }

    public function test_an_abangateway_invoice_is_asked_in_rial_with_our_ids_and_does_not_keep_the_sellers_card(): void
    {
        [, , $payment] = $this->world('abangateway');

        $invoice = app(AbanGatewayProvider::class)->createInvoice($payment);

        $sent = $this->sentTo(AbanGatewayProvider::BASE.'/invoices');
        $this->assertSame(2500000, $sent['amount_rial']);
        $this->assertSame((string) $payment->id, $sent['order_id']);
        $this->assertSame("https://bot.test/payments/callback/abangateway/{$payment->id}", $sent['callback_url']);
        $this->assertSame('https://t.me/mgbot', $sent['return_url']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::AB_TOKEN));
        $this->assertSame('https://abangateway.ir/pay/inv_1', $invoice->payUrl);
        $this->assertSame('inv_1', $payment->fresh()->external_ref);
        $this->assertArrayNotHasKey('card_number', $payment->fresh()->payload['abangateway']);
        $this->assertStringContainsString('250,324', (string) $invoice->instructions, 'the exact figure to transfer is shown');
        $this->assertStringContainsString('6037991234567890', (string) $invoice->instructions);
    }

    public function test_abangateway_needs_an_https_callback_and_the_shops_own_token(): void
    {
        config(['services.telegram.webhook_base_url' => 'http://insecure.test']);
        [, , $payment] = $this->world('abangateway');
        try {
            app(AbanGatewayProvider::class)->createInvoice($payment);
            $this->fail('expected a refusal');
        } catch (\RuntimeException) {
            $this->assertNull($payment->fresh()->external_ref);
        }

        config(['services.telegram.webhook_base_url' => 'https://bot.test']);
        [, , $bare] = $this->world('abangateway', 250000, ['abangateway' => []]);
        $this->expectException(\RuntimeException::class);
        app(AbanGatewayProvider::class)->createInvoice($bare);
    }

    public function test_a_signed_paid_webhook_is_confirmed_by_reading_the_invoice_and_the_verify_and_credits_once(): void
    {
        [, $user, $payment] = $this->world('abangateway');
        $payment = $this->abInvoice($payment);
        $this->abGet = $this->abPaid($payment);
        $this->abVerify = [200, ['verified' => true, 'invoice_id' => 'inv_1', 'order_id' => (string) $payment->id, 'amount_rial' => 2500000, 'paid_at' => now()->toIso8601String()]];

        $this->abWebhook($payment)->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'the order amount, not payable_rial');
        $this->assertSame([1, 1], [$this->abGetCalls, $this->abVerifyCalls]);

        // The gateway retries up to five times; the verify would now be 409 — we never ask again.
        $this->abVerify = [409, ['error' => ['code' => 'already_verified']]];
        $this->abWebhook($payment)->assertOk();
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, $this->abVerifyCalls);
        $this->assertSame(0, $this->holdAlerts());
    }

    public function test_already_verified_is_a_success_as_the_docs_say(): void
    {
        [, $user, $payment] = $this->world('abangateway');
        $payment = $this->abInvoice($payment);
        $this->abGet = $this->abPaid($payment);
        $this->abVerify = [409, ['error' => ['code' => 'already_verified', 'message' => 'x']]];

        $this->get("/payments/callback/abangateway/{$payment->id}")->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_webhook_that_does_not_authenticate_or_describe_this_payment_spends_no_call(): void
    {
        [, $user, $payment] = $this->world('abangateway');
        $payment = $this->abInvoice($payment);
        $this->abGet = $this->abPaid($payment);
        $this->abVerify = [200, ['verified' => true, 'order_id' => (string) $payment->id, 'amount_rial' => 2500000]];

        $this->abWebhook($payment, secret: 'someone_elses_secret')->assertOk();
        $this->abWebhook($payment, signature: 'deadbeef')->assertOk();
        $this->abWebhook($payment, ['order_id' => '999999'])->assertOk();
        $this->abWebhook($payment, ['amount_rial' => 10000])->assertOk();
        $this->abWebhook($payment, ['invoice_id' => 'inv_other'])->assertOk();
        $this->abWebhook($payment, ['event' => 'invoice.expired', 'status' => 'expired'])->assertOk();

        $this->assertSame([0, 0], [$this->abGetCalls, $this->abVerifyCalls]);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_paid_invoice_for_another_order_or_amount_is_held_for_support_and_never_verified(): void
    {
        foreach ([['order_id' => '999999'], ['amount_rial' => 1000000]] as $i => $override) {
            [, $user, $payment] = $this->world('abangateway');
            $payment = $this->abInvoice($payment);
            $this->abGet = $this->abPaid($payment, $override);

            $this->get("/payments/callback/abangateway/{$payment->id}")->assertOk();

            $this->assertSame('pending', $payment->fresh()->status, "case {$i}");
            $this->assertSame(0, (int) $user->fresh()->wallet_balance);
            $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
        }
        $this->assertSame(0, $this->abVerifyCalls, 'the gateway only answers success once — it is not spent on a mismatch');
        $this->assertSame(2, $this->holdAlerts());
    }

    public function test_pending_expired_not_yet_paid_and_an_unreachable_gateway_each_leave_the_payment_alone(): void
    {
        [, $user, $payment] = $this->world('abangateway');
        $payment = $this->abInvoice($payment);

        $this->abGet = [200, ['invoice_id' => 'inv_1', 'status' => 'pending', 'order_id' => (string) $payment->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertOk();

        $this->abGet = [200, ['invoice_id' => 'inv_1', 'status' => 'expired', 'order_id' => (string) $payment->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertOk();
        $this->assertSame('expired', $payment->fresh()->payload['dead_status']);

        $this->abGet = $this->abPaid($payment);
        $this->abVerify = [402, ['error' => ['code' => 'not_yet_paid']]];
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertOk();

        $this->abGet = [503, []];
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertStatus(503);

        $this->abGet = $this->abPaid($payment);
        $this->abVerify = [500, []];
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertStatus(503);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_abangateway_signature_vector_and_health(): void
    {
        // The recipe from the docs: hex HMAC-SHA256 over the raw body.
        $this->assertSame(hash_hmac('sha256', '{"event":"invoice.paid"}', 'k'), AbanGatewayProvider::signature('{"event":"invoice.paid"}', 'k'));

        [$tenant] = $this->world('abangateway');
        $this->assertTrue(app(AbanGatewayProvider::class)->health($tenant)['key']);
        $this->abProbe = 401;
        $this->assertFalse(app(AbanGatewayProvider::class)->health($tenant)['key']);

        $this->abProbe = 404;
        $tenant->update(['payment_config' => ['abangateway' => ['api_token' => 'ag_test_xyz', 'webhook_secret' => 's']]]);
        $this->assertStringContainsString('آزمایشی', app(AbanGatewayProvider::class)->health($tenant->fresh())['message']);
    }

    // ═══ CubePay crypto ═════════════════════════════════════════════════════════════════

    private function ccInvoice(Payment $payment): Payment
    {
        app(CubeCryptoProvider::class)->createInvoice($payment);

        return $payment->fresh();
    }

    private function ccCallback(Payment $payment, array $over = [], ?string $token = null, bool $sign = true)
    {
        $body = $over + ['success' => true, 'status' => 'paid', 'order_id' => (string) $payment->id, 'payment_id' => '4546796864', 'pay_currency' => 'usdtbsc', 'amount' => '0.26'];
        if ($sign && ! array_key_exists('sig', $body)) {
            // The spec: sig = HMAC-SHA256(api token, "{order_id}|{status}|{amount}").
            $body['sig'] = hash_hmac('sha256', $body['order_id'].'|'.$body['status'].'|'.$body['amount'], $token ?? self::CC_TOKEN);
        }

        return $this->postJson("/payments/callback/cubecrypto/{$payment->id}", $body);
    }

    public function test_a_cubepay_crypto_invoice_is_asked_in_toman_and_keeps_the_public_token(): void
    {
        [, , $payment] = $this->world('cubecrypto');

        $invoice = app(CubeCryptoProvider::class)->createInvoice($payment);

        $sent = $this->sentTo(CubeCryptoProvider::CREATE);
        $this->assertSame(250000, $sent['price_amount'], 'the unified router takes toman, not rial');
        $this->assertFalse($sent['redirect_after_payment']);
        $this->assertSame('555', $sent['customer_user_id']);
        $this->assertSame((string) $payment->id, $sent['order_id']);
        $this->assertSame("https://bot.test/payments/callback/cubecrypto/{$payment->id}", $sent['callback_url']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::CC_TOKEN));
        $this->assertSame('https://cubevps.ir/crypto/pay.php?token=PUBTOKEN', $invoice->payUrl);
        $this->assertSame('PUBTOKEN', $payment->fresh()->external_ref);
    }

    public function test_an_answer_that_quotes_another_price_is_not_offered(): void
    {
        [, , $payment] = $this->world('cubecrypto');
        $this->ccPriceEcho = '999';

        try {
            app(CubeCryptoProvider::class)->createInvoice($payment);
            $this->fail('expected a refusal');
        } catch (\RuntimeException) {
            $this->assertNull($payment->fresh()->external_ref);
        }
    }

    public function test_cubepay_crypto_below_a_coins_floor_is_a_customer_facing_refusal(): void
    {
        [, , $payment] = $this->world('cubecrypto', 12000);
        $this->ccCreate = [422, ['success' => false, 'message' => 'amount is below the minimum for this coin']];

        $this->expectException(InvoiceRefused::class);
        app(CubeCryptoProvider::class)->createInvoice($payment);
    }

    public function test_a_signed_callback_triggers_our_status_read_and_only_finished_credits_once(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $payment = $this->ccInvoice($payment);

        // Still confirming on the network: nothing is credited, whatever the callback says.
        $this->ccStatus = [200, ['success' => true, 'status' => 'confirming']];
        $this->ccCallback($payment)->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);

        $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];
        $this->ccCallback($payment)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);

        $this->ccCallback($payment)->assertOk();   // up to three tries
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'check-order-status.php') && str_contains($r->url(), 'order_id='.$payment->id) && $r->hasHeader('Authorization', 'Bearer '.self::CC_TOKEN));
    }

    public function test_a_forged_or_misaddressed_callback_spends_no_status_read(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $payment = $this->ccInvoice($payment);
        $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];

        $this->ccCallback($payment, token: 'not_the_token')->assertOk();        // forged signature
        $this->ccCallback($payment, ['order_id' => '999999'])->assertOk();      // genuine signature, another order
        $this->ccCallback($payment, ['sig' => 'abcdef'])->assertOk();           // a sig that does not reproduce
        $this->ccCallback($payment, ['order_id' => '999999'], sign: false)->assertOk();   // unsigned, another order

        $this->assertSame(0, $this->ccStatusCalls);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_an_unsigned_nudge_for_our_order_costs_a_read_and_the_read_decides(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $payment = $this->ccInvoice($payment);

        $this->ccStatus = [200, ['success' => true, 'status' => 'waiting']];
        $this->ccCallback($payment, ['status' => 'paid'], sign: false)->assertOk();
        $this->assertSame(1, $this->ccStatusCalls);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'a callback that says paid is not proof');
    }

    public function test_cubepay_crypto_failed_and_expired_are_dead_and_the_gateway_down_asks_for_a_retry(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $payment = $this->ccInvoice($payment);

        $this->ccStatus = [200, ['success' => true, 'status' => 'expired']];
        $this->ccCallback($payment)->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('expired', $payment->fresh()->payload['dead_status']);

        foreach ([500, 429, 401] as $status) {
            $this->ccStatus = [$status, []];
            $this->ccCallback($payment)->assertStatus(503);
        }
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_cubepay_crypto_signature_vector_and_health(): void
    {
        $this->assertSame(hash_hmac('sha256', 'ORD123|paid|0.26', 'tok'), CubeCryptoProvider::signature('ORD123', 'paid', '0.26', 'tok'));

        [$tenant] = $this->world('cubecrypto');
        $this->ccProbe = 400;
        $this->assertTrue(app(CubeCryptoProvider::class)->health($tenant)['ok']);
        $this->ccProbe = 422;
        $this->assertFalse(app(CubeCryptoProvider::class)->health($tenant)['ok'], 'no payment method switched on in CubePay');
        $this->ccProbe = 403;
        $h = app(CubeCryptoProvider::class)->health($tenant);
        $this->assertTrue($h['key']);
        $this->assertFalse($h['ok'], 'a valid token with crypto switched off is not ready');
        $this->ccProbe = 401;
        $this->assertFalse(app(CubeCryptoProvider::class)->health($tenant)['key']);
    }

    public function test_a_choice_invoice_lets_the_customer_pick_on_cubepays_page_and_a_verified_status_credits(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $this->ccMethod = 'choice';

        $invoice = $this->ccInvoice($payment);
        $this->assertSame('choice', $invoice->payload['cubecrypto']['method']);
        $this->assertSame('CHOICE1', $invoice->external_ref);

        $this->ccStatus = [200, ['success' => true, 'status' => 'choosing_method']];
        $this->ccCallback($payment, sign: false)->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);

        $this->ccStatus = [200, ['success' => true, 'method' => 'card', 'status' => 'verified']];
        $this->ccCallback($payment, sign: false)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_card_only_invoice_is_read_by_its_authority_with_our_order_and_amount(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $this->ccMethod = 'card';

        $payment = $this->ccInvoice($payment);
        $this->assertSame('CAUTH1', $payment->external_ref);
        $this->assertArrayNotHasKey('card', $payment->payload['cubecrypto'], "the merchant's card is not kept");

        // The card callback has no signature and names the authority; another authority is ignored without a call.
        $this->postJson("/payments/callback/cubecrypto/{$payment->id}", ['success' => true, 'status' => 'paid', 'authority' => 'OTHER', 'order_id' => (string) $payment->id, 'amount' => 2500000])->assertOk();
        $this->assertSame(0, $this->ccCardVerifyCalls);

        $this->ccCardVerify = [200, ['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2500000, 'status' => 'verified']];
        $this->postJson("/payments/callback/cubecrypto/{$payment->id}", ['success' => true, 'status' => 'paid', 'authority' => 'CAUTH1', 'order_id' => (string) $payment->id, 'amount' => 2500000])->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, $this->ccStatusCalls, 'the order lookup does not serve the card-only path');
    }

    public function test_a_card_answer_for_another_order_or_amount_is_held(): void
    {
        foreach ([[200, ['success' => true, 'order_id' => '999999', 'amount' => 2500000, 'status' => 'verified']], [200, ['success' => true, 'order_id' => 'SAME', 'amount' => 1000000, 'status' => 'verified']]] as $i => $answer) {
            [, $user, $payment] = $this->world('cubecrypto');
            $this->ccMethod = 'card';
            $payment = $this->ccInvoice($payment);
            if (($answer[1]['order_id'] ?? '') === 'SAME') {
                $answer[1]['order_id'] = (string) $payment->id;
            }
            $this->ccCardVerify = $answer;

            $this->ccCallback($payment, sign: false)->assertOk();

            $this->assertSame('pending', $payment->fresh()->status, "case {$i}");
            $this->assertSame(0, (int) $user->fresh()->wallet_balance);
            $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
        }
        $this->assertSame(2, $this->holdAlerts());
    }

    public function test_an_unrecorded_409_is_a_race_first_and_held_only_when_it_is_still_unrecorded_a_minute_later(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $this->ccMethod = 'card';
        $payment = $this->ccInvoice($payment);

        // The winner of a race has the one success; the loser meets 409 while the winner is still recording it.
        $this->ccCardVerify = [409, ['success' => false]];
        $this->ccCallback($payment, sign: false)->assertStatus(503);
        $this->assertSame(0, $this->holdAlerts(), 'no alarm for a payment that is about to be credited');
        $this->assertArrayNotHasKey('held_for_support', $payment->fresh()->payload);

        // …and the winner then confirms: a later 409 on the same payment is just the gateway's marker.
        $this->ccCardVerify = [200, ['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2500000, 'status' => 'verified']];
        $this->ccCallback($payment, sign: false)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->ccCardVerify = [409, ['success' => false]];
        $this->ccCallback($payment, sign: false)->assertOk();
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, $this->holdAlerts());

        // A verification we really lost: still 409 and unrecorded once the minute is up — held, once.
        [, $user2, $lost] = $this->world('cubecrypto');
        $lost = $this->ccInvoice($lost);
        $this->ccCallback($lost, sign: false)->assertStatus(503);
        $this->travel(CubeCryptoProvider::RACE_GRACE + 5)->seconds();
        $this->ccCallback($lost, sign: false)->assertOk();
        $this->ccCallback($lost, sign: false)->assertOk();
        $this->assertSame('pending', $lost->fresh()->status);
        $this->assertSame(0, (int) $user2->fresh()->wallet_balance);
        $this->assertArrayHasKey('held_for_support', $lost->fresh()->payload);
        $this->assertSame(1, $this->holdAlerts());
    }

    public function test_a_card_answer_matching_only_a_quote_below_the_order_is_not_a_payment_of_the_order(): void
    {
        [, $user, $payment] = $this->world('cubecrypto');
        $this->ccMethod = 'card';
        $payment = $this->ccInvoice($payment);
        // A tampered stored quote cannot lower the bar: 100 toman is not 250,000.
        $p = $payment->payload;
        $p['cubecrypto']['pay_amount_toman'] = 100;
        $payment->update(['payload' => $p]);
        $this->ccCardVerify = [200, ['success' => true, 'order_id' => (string) $payment->id, 'amount' => 1000, 'status' => 'verified']];

        $this->ccCallback($payment->fresh(), sign: false)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
    }

    public function test_abangateway_draws_its_card_invoice_in_the_bot_and_falls_back_to_the_link_without_a_card(): void
    {
        [$tenant, , $payment] = $this->world('abangateway');
        $orderId = $payment->order_id;

        $this->tap($tenant, "pay:{$orderId}:abangateway", 555);

        $text = $this->screenText();
        foreach (['6037991234567890', 'X (ملی)', '250,324', '2503240'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertStringContainsString('دقیقه', $text);
        $copies = collect($this->buttons())->pluck('copy_text.text')->filter()->all();
        foreach (['6037991234567890', '2503240', '250324'] as $v) {
            $this->assertContains($v, $copies);
        }
        $this->assertContains('https://abangateway.ir/pay/inv_1', collect($this->buttons())->pluck('url')->filter()->all());

        // The card is shown, not kept.
        $created = Payment::where('order_id', $orderId)->where('rail', 'abangateway')->where('id', '!=', $payment->id)->firstOrFail();
        $this->assertStringNotContainsString('6037991234567890', json_encode($created->payload));
    }

    // ═══ every state, every rail ════════════════════════════════════════════════════════

    public function test_iranpay_a_settlement_that_received_less_than_the_invoice_is_held_even_without_a_partial_flag(): void
    {
        // Sandbox: «پرداخت ناقص» is `paid` + `received_amount` at half the amount — nothing says «partial».
        foreach ([['received_amount' => '1250000'], ['received_amount' => '1250000', 'underpaid' => true], ['underpaid' => true]] as $i => $override) {
            [, $user, $payment] = $this->world('iranpay');
            $payment = $this->ipInvoice($payment);
            $this->ipVerify = $this->ipPaid($payment, $override);

            $this->get("/payments/callback/iranpay/{$payment->id}")->assertOk();

            $this->assertSame('pending', $payment->fresh()->status, "case {$i}");
            $this->assertSame(0, (int) $user->fresh()->wallet_balance, "case {$i}");
            $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
        }
        $this->assertSame(3, $this->holdAlerts());
    }

    public function test_iranpay_an_exact_or_larger_receipt_credits_the_orders_own_amount_only(): void
    {
        foreach (['2500000', '2562500', '2600000.5'] as $received) {
            [, $user, $payment] = $this->world('iranpay');
            $payment = $this->ipInvoice($payment);
            $this->ipVerify = $this->ipPaid($payment, ['received_amount' => $received]);

            $this->get("/payments/callback/iranpay/{$payment->id}")->assertOk();

            $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'overpayment never credits the shop more than the order');
        }
        $this->assertSame(0, $this->holdAlerts());
    }

    public function test_a_payment_that_landed_after_the_link_was_marked_expired_is_still_credited_on_every_gateway(): void
    {
        [, $user, $ip] = $this->world('iranpay');
        $ip = $this->ipInvoice($ip);
        $this->ipVerify = [200, ['status' => 'expired', 'order_id' => (string) $ip->id]];
        $this->get("/payments/callback/iranpay/{$ip->id}")->assertOk();
        $this->assertSame('expired', $ip->fresh()->payload['dead_status']);
        $this->ipVerify = $this->ipPaid($ip);
        $this->get("/payments/callback/iranpay/{$ip->id}")->assertOk();
        $this->assertSame('confirmed', $ip->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);

        [, $user2, $ab] = $this->world('abangateway');
        $ab = $this->abInvoice($ab);
        $this->abGet = [200, ['status' => 'expired', 'order_id' => (string) $ab->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$ab->id}")->assertOk();
        $this->abGet = $this->abPaid($ab);
        $this->abVerify = [200, ['verified' => true, 'order_id' => (string) $ab->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$ab->id}")->assertOk();
        $this->assertSame(250000, (int) $user2->fresh()->wallet_balance);

        [, $user3, $cc] = $this->world('cubecrypto');
        $cc = $this->ccInvoice($cc);
        $this->ccStatus = [200, ['success' => true, 'status' => 'expired']];
        $this->ccCallback($cc)->assertOk();
        $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];
        $this->ccCallback($cc)->assertOk();
        $this->assertSame(250000, (int) $user3->fresh()->wallet_balance);
    }

    public function test_a_rail_switched_off_after_the_invoice_still_credits_the_customer_who_paid(): void
    {
        [$t1, $u1, $ip] = $this->world('iranpay');
        $ip = $this->ipInvoice($ip);
        [$t2, $u2, $ab] = $this->world('abangateway');
        $ab = $this->abInvoice($ab);
        [$t3, $u3, $cc] = $this->world('cubecrypto');
        $cc = $this->ccInvoice($cc);
        foreach ([[$t1, 'payment_iranpay'], [$t2, 'payment_abangateway'], [$t3, 'payment_cubecrypto']] as [$t, $switch]) {
            $t->update(['switches' => [$switch => false]]);
        }

        $this->ipVerify = $this->ipPaid($ip);
        $this->get("/payments/callback/iranpay/{$ip->id}")->assertOk();
        $this->abGet = $this->abPaid($ab);
        $this->abVerify = [200, ['verified' => true, 'order_id' => (string) $ab->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$ab->id}")->assertOk();
        $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];
        $this->ccCallback($cc)->assertOk();

        foreach ([$u1, $u2, $u3] as $u) {
            $this->assertSame(250000, (int) $u->fresh()->wallet_balance);
        }
    }

    public function test_keys_cleared_after_the_invoice_leave_the_payment_pending_and_spend_no_call(): void
    {
        foreach (['iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            [$tenant, $user, $payment] = $this->world($rail);
            $payment = match ($rail) {
                'iranpay' => $this->ipInvoice($payment),
                'abangateway' => $this->abInvoice($payment),
                default => $this->ccInvoice($payment),
            };
            $tenant->update(['payment_config' => []]);
            $this->ipVerify = $this->ipPaid($payment);
            $this->abGet = $this->abPaid($payment);
            $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];
            $calls = $this->ipVerifyCalls + $this->abGetCalls + $this->ccStatusCalls;

            $this->get("/payments/callback/{$rail}/{$payment->id}")->assertOk();

            $this->assertSame('pending', $payment->fresh()->status, $rail);
            $this->assertSame(0, (int) $user->fresh()->wallet_balance, $rail);
            $this->assertSame($calls, $this->ipVerifyCalls + $this->abGetCalls + $this->ccStatusCalls, "{$rail}: no key, no call");
        }
    }

    public function test_one_shops_webhook_key_never_authenticates_another_shops_payment(): void
    {
        [, $victim, $payment] = $this->world('iranpay');
        $payment = $this->ipInvoice($payment);
        $this->ipVerify = $this->ipPaid($payment);
        // A second shop with its OWN valid keys signs a perfectly well-formed paid webhook for the first shop's payment.
        $this->ipWebhook($payment, key: 'whsec_the_other_shops_key')->assertOk();
        $this->assertSame(0, $this->ipVerifyCalls);

        [, $v2, $ab] = $this->world('abangateway');
        $ab = $this->abInvoice($ab);
        $this->abGet = $this->abPaid($ab);
        $this->abWebhook($ab, secret: 'the_other_shops_secret')->assertOk();
        $this->assertSame(0, $this->abGetCalls);

        [, $v3, $cc] = $this->world('cubecrypto');
        $cc = $this->ccInvoice($cc);
        $this->ccStatus = [200, ['success' => true, 'status' => 'finished']];
        $this->ccCallback($cc, token: 'the_other_shops_token')->assertOk();
        $this->assertSame(0, $this->ccStatusCalls);

        foreach ([$victim, $v2, $v3] as $u) {
            $this->assertSame(0, (int) $u->fresh()->wallet_balance);
        }

        // And the callback URL of one rail never reaches another rail's provider.
        $this->get("/payments/callback/abangateway/{$payment->id}")->assertNotFound();
    }

    public function test_a_gateway_that_is_down_answers_html_or_times_out_is_a_clean_failure_with_nothing_kept(): void
    {
        foreach (['iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            foreach ([['html', 502], ['empty', 200], ['connect', 0]] as [$kind, $status]) {
                $this->wire = function (Request $r) use ($kind, $status) {
                    if ($kind === 'connect') {
                        throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
                    }

                    return Http::response($kind === 'html' ? '<html><body>Bad gateway</body></html>' : '', $status);
                };
                [, , $payment] = $this->world($rail);
                $provider = app(PaymentManager::class)->forRail($rail);
                try {
                    $provider->createInvoice($payment);
                    $this->fail("{$rail}/{$kind}: expected a failure");
                } catch (\RuntimeException $e) {
                    $this->assertNull($payment->fresh()->external_ref, "{$rail}/{$kind}");
                    $this->assertStringNotContainsString(self::IP_KEY, $e->getMessage());
                    $this->assertStringNotContainsString(self::AB_TOKEN, $e->getMessage());
                    $this->assertStringNotContainsString(self::CC_TOKEN, $e->getMessage());
                }
            }
        }
    }

    public function test_a_200_that_is_not_json_is_no_answer_so_the_webhook_is_retried_not_acknowledged(): void
    {
        [, $user, $ip] = $this->world('iranpay');
        $ip = $this->ipInvoice($ip);
        [, $u2, $ab] = $this->world('abangateway');
        $ab = $this->abInvoice($ab);
        [, $u3, $cc] = $this->world('cubecrypto');
        $cc = $this->ccInvoice($cc);
        [, $u4, $card] = $this->world('cubecrypto');
        $this->ccMethod = 'card';
        $card = $this->ccInvoice($card);

        $this->wire = fn (Request $r) => Http::response('<html>maintenance</html>', 200);

        $this->ipWebhook($ip)->assertStatus(503);
        $this->get("/payments/callback/abangateway/{$ab->id}")->assertStatus(503);
        $this->ccCallback($cc)->assertStatus(503);
        $this->ccCallback($card, sign: false)->assertStatus(503);

        foreach ([$user, $u2, $u3, $u4] as $u) {
            $this->assertSame(0, (int) $u->fresh()->wallet_balance);
        }
    }

    public function test_a_customer_is_told_not_to_try_later_when_the_amount_is_under_a_rails_floor(): void
    {
        foreach (['iranpay' => 999, 'abangateway' => 999, 'cubecrypto' => 9999] as $rail => $amount) {
            [$tenant, , $payment] = $this->world($rail, $amount);
            $orderId = $payment->order_id;
            $this->tap($tenant, "pay:{$orderId}:{$rail}", 555);

            $this->assertStringContainsString('حداقل مبلغ', $this->alerts(), $rail);
            $this->assertSame(0, Payment::where('order_id', $orderId)->where('rail', $rail)->where('id', '!=', $payment->id)->count(), "{$rail}: no orphan payment row");
        }
    }

    public function test_abangateway_escapes_what_the_gateway_says_and_copies_raw_digits(): void
    {
        $this->wire = function (Request $r) {
            if ($r->url() === AbanGatewayProvider::BASE.'/invoices') {
                return Http::response([
                    'invoice_id' => 'inv_1', 'status' => 'pending', 'amount_rial' => $r->data()['amount_rial'], 'payable_rial' => 2503240, 'payable_toman' => 250324,
                    'card_number' => '6037-9912 3456 7890', 'card_holder' => '<b>Evil</b> & Co', 'bank' => '<i>ملی</i>', 'payment_url' => 'https://abangateway.ir/pay/inv_1',
                    'expires_at' => now()->addMinutes(20)->toIso8601String(),
                ], 201);
            }

            return null;
        };
        [, , $payment] = $this->world('abangateway');

        $invoice = app(AbanGatewayProvider::class)->createInvoice($payment);

        $this->assertStringNotContainsString('<b>Evil', (string) $invoice->instructions);
        $this->assertStringContainsString('&lt;b&gt;Evil&lt;/b&gt; &amp; Co', (string) $invoice->instructions);
        $this->assertSame('6037991234567890', $invoice->copyValue, 'the card as bare digits, whatever separators the gateway used');
        $this->assertSame(['2503240', '250324'], array_values($invoice->copies), 'rial then toman, no thousands separators');
        $this->assertMatchesRegularExpression('/مهلت: (19|20|21) دقیقه/', (string) $invoice->instructions);
    }

    public function test_abangateway_without_a_card_or_with_the_clock_run_out_falls_back_to_the_pay_link(): void
    {
        foreach ([['card_number' => null], ['expires_at' => now()->subMinute()->toIso8601String()]] as $i => $override) {
            $this->wire = fn (Request $r) => $r->url() === AbanGatewayProvider::BASE.'/invoices'
                ? Http::response($override + ['invoice_id' => 'inv_1', 'amount_rial' => 2500000, 'payable_rial' => 2503240, 'payable_toman' => 250324, 'card_number' => '6037991234567890', 'bank' => 'ملی', 'payment_url' => 'https://abangateway.ir/pay/inv_1', 'expires_at' => now()->addHour()->toIso8601String()], 201)
                : null;
            [, , $payment] = $this->world('abangateway');

            $invoice = app(AbanGatewayProvider::class)->createInvoice($payment);

            $this->assertNull($invoice->instructions, "case {$i}");
            $this->assertSame('https://abangateway.ir/pay/inv_1', $invoice->payUrl);
            $this->assertNotSame([], $invoice->notes);
        }
    }

    public function test_the_callback_route_is_throttled_and_outside_the_csrf_web_group(): void
    {
        $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName('payments.callback');
        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:payment-callback', $middleware);
        $this->assertNotContains('web', $middleware);
        $this->assertEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_contains($m, 'VerifyCsrfToken')));
    }

    public function test_every_new_rail_is_in_every_list_it_belongs_in_and_not_in_the_mini_app(): void
    {
        foreach (['iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto'] as $rail) {
            $this->assertContains($rail, PaymentKeyboard::RAILS, "{$rail}: PaymentKeyboard::RAILS");
            $this->assertContains($rail, \App\Accounting\Money::EXTERNAL_RAILS, "{$rail}: Money::EXTERNAL_RAILS");
            $this->assertContains($rail, \App\Support\TopUpHandoff::BOT_ONLY, "{$rail}: bot-only, never the mini app");
            $this->assertContains('payment_'.$rail, Switches::toggleable(), "{$rail}: a toggle");
            $this->assertNotSame('—', Payment::railLabel($rail), "{$rail}: a label");
            $this->assertContains($rail, \App\Support\RailLimits::rails(), "{$rail}: RailLimits");
        }
        foreach (['iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            $this->assertContains($rail, Payment::OPEN_INVOICE_RAILS, "{$rail}: an open provider invoice");
            $this->assertContains($rail, PaymentKeyboard::ONLINE_RAILS);
            $this->assertNotContains($rail, Payment::REVIEWED_RAILS, "{$rail}: confirmed by the gateway, not a reviewer");
        }
        $this->assertContains('offlinecrypto', Payment::REVIEWED_RAILS);
        $this->assertNotContains('offlinecrypto', Payment::OPEN_INVOICE_RAILS, 'no provider holds an invoice: a person decides');
        $this->assertNotContains('offlinecrypto', PaymentKeyboard::ONLINE_RAILS);

        // The mini app's own list of rails it can open in the webview never includes them.
        $source = file_get_contents(app_path('Http/Controllers/MiniAppController.php'));
        foreach (['iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto'] as $rail) {
            $this->assertStringNotContainsString("'{$rail}' =>", $source, "{$rail} is not offered by the mini app");
        }
    }

    public function test_the_cashback_reseller_and_platform_lists_know_the_gateway_rails(): void
    {
        foreach (['variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            $this->assertContains($rail, \App\Services\PaymentCashbackService::RAILS, "cashback: {$rail}");
            $direct = (new \ReflectionClassConstant(\App\Support\ResellerCredit::class, 'DIRECT_RAILS'))->getValue();
            $this->assertContains($rail, $direct, "reseller direct pay: {$rail}");
        }
        $this->assertNotContains('offlinecrypto', \App\Services\PaymentCashbackService::RAILS, 'a hand-checked own wallet is not a cashback rail');
    }

    public function test_a_test_mode_abangateway_token_is_never_offered_and_never_raises_or_delivers_an_order(): void
    {
        $config = ['abangateway' => ['api_token' => 'ag_test_abcdef', 'webhook_secret' => self::AB_SECRET]];
        [$tenant, $user, $payment] = $this->world('abangateway', 250000, $config);

        $this->assertFalse(PaymentRails::configured($tenant, 'abangateway'));
        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'abangateway'));
        try {
            app(AbanGatewayProvider::class)->createInvoice($payment);
            $this->fail('expected a refusal');
        } catch (\RuntimeException) {
            $this->assertSame(0, collect($this->http)->where(1, AbanGatewayProvider::BASE.'/invoices')->count(), 'not even a call');
        }
        $health = app(AbanGatewayProvider::class)->health($tenant);
        $this->assertFalse($health['ok']);
        $this->assertTrue($health['key'], 'the connection test still says the token itself is valid');

        // An invoice made before the switch (or by a live token) that the gateway calls a test is never delivered.
        [, $u2, $live] = $this->world('abangateway');
        $live = $this->abInvoice($live);
        $this->abGet = $this->abPaid($live, ['is_test' => true]);
        $this->abVerify = [200, ['verified' => true, 'order_id' => (string) $live->id, 'amount_rial' => 2500000]];
        $this->get("/payments/callback/abangateway/{$live->id}")->assertOk();
        $this->assertSame('pending', $live->fresh()->status);
        $this->assertSame(0, (int) $u2->fresh()->wallet_balance);
        $this->assertSame(0, $this->abVerifyCalls);
        $this->assertArrayHasKey('held_for_support', $live->fresh()->payload);
    }

    public function test_a_tetra98_callback_refusal_names_the_fix_to_the_shop_once_and_in_the_connection_test(): void
    {
        $this->ipCreate = [422, ['error' => ['code' => 'INVALID_CALLBACK', 'message' => 'x']]];
        [$tenant, , $payment] = $this->world('iranpay');

        foreach ([1, 2] as $_) {
            try {
                app(IranPayProvider::class)->createInvoice($payment);
                $this->fail('expected a failure');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('INVALID_CALLBACK', $e->getMessage());
            }
        }
        $alerts = 0;
        foreach ($this->outbox->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains(urldecode(TelegramRequests::raw($r['request'])), 'INVALID_CALLBACK')) {
                $alerts++;
            }
        }
        $this->assertSame(1, $alerts, 'one alert, however many customers hit it');

        $h = app(IranPayProvider::class)->health($tenant);
        $this->assertFalse($h['ok']);
        $this->assertStringContainsString('وب‌سایت', $h['message']);
        $this->assertStringContainsString('INVALID_CALLBACK', $h['message']);

        // A working invoice clears the memory.
        $this->ipCreate = [];
        [, , $ok] = $this->world('iranpay');
        $ok->update(['tenant_id' => $tenant->id]);
        app(IranPayProvider::class)->createInvoice($ok->fresh());
        $this->assertTrue(app(IranPayProvider::class)->health($tenant)['ok']);
    }

    // ═══ wiring ═════════════════════════════════════════════════════════════════════════

    public function test_every_new_rail_resolves_and_is_off_until_the_shop_turns_it_on_and_configured_only_with_its_keys(): void
    {
        foreach (['iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto'] as $rail) {
            $this->assertSame($rail, app(PaymentManager::class)->forRail($rail)->rail());
            $this->assertFalse(Switches::defaultFor('payment_'.$rail), "{$rail} ships off");
        }

        [$tenant] = $this->world('iranpay');
        foreach (['iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            $this->assertTrue(PaymentRails::configured($tenant, $rail));
            $this->assertTrue(PaymentKeyboard::railReady($tenant, $rail));
        }
        $tenant->update(['payment_config' => ['abangateway' => ['api_token' => self::AB_TOKEN]]]);
        $this->assertFalse(PaymentRails::configured($tenant->fresh(), 'abangateway'), 'its signing key is part of «configured»');
        $this->assertFalse(PaymentRails::configured($tenant->fresh(), 'iranpay'));
    }

    public function test_each_gateway_appears_on_the_invoice_keyboard_and_opens_a_pay_link(): void
    {
        foreach (['iranpay', 'abangateway', 'cubecrypto'] as $rail) {
            [$tenant, $user, $payment] = $this->world($rail);
            $orderId = $payment->order_id;

            $this->tap($tenant, 'orderback:'.$orderId, 555);
            // IranPay and AbanGateway are both ready here, so they sit behind «🏦 درگاه آنلاین»; CubePay crypto alone stays direct.
            if (in_array($rail, ['iranpay', 'abangateway'], true)) {
                $this->assertButton("paygrp:{$orderId}:iran");
                $this->assertNotContains("pay:{$orderId}:{$rail}", $this->callbacks(), 'behind the group, not on the main list');
                $sub = json_encode(PaymentKeyboard::forOrder($tenant, $orderId, 'menu:buy', 'iran'));
                $this->assertStringContainsString("pay:{$orderId}:{$rail}", $sub);
            } else {
                $this->assertButton("pay:{$orderId}:{$rail}");
            }

            $this->tap($tenant, "pay:{$orderId}:{$rail}", 555);
            $urls = collect($this->buttons())->pluck('url')->filter()->all();
            $this->assertNotSame([], $urls, "{$rail} shows a pay link");
            $this->assertSame(1, Payment::where('order_id', $orderId)->where('rail', $rail)->where('id', '!=', $payment->id)->count());
        }
    }

    public function test_the_admin_can_set_up_each_gateway_step_by_step_and_clear_the_optional_one(): void
    {
        [$tenant] = $this->world('iranpay', 250000, []);
        $tenant->update(['payment_config' => []]);

        $this->tap($tenant, 'admin:iranpay', self::OWNER);
        $this->assertButton('igstart:iranpay');
        $this->assertButton('igset:iranpay:webhook_key');
        $this->assertButton('igtest:iranpay');

        $this->tap($tenant, 'igstart:iranpay', self::OWNER);
        $this->say($tenant, 'tetra_new_api_key_12345', self::OWNER);
        $this->assertSame('tetra_new_api_key_12345', $tenant->fresh()->payment_config['iranpay']['api_key']);
        $this->say($tenant, 'whsec_new_hook_key_12345', self::OWNER);
        $this->assertSame('whsec_new_hook_key_12345', $tenant->fresh()->payment_config['iranpay']['webhook_key']);

        // The optional key can be cleared without breaking «configured».
        $this->tap($tenant, 'igset:iranpay:webhook_key', self::OWNER);
        $this->say($tenant, '-', self::OWNER);
        $this->assertSame('', $tenant->fresh()->payment_config['iranpay']['webhook_key']);
        $this->assertTrue(PaymentRails::configured($tenant->fresh(), 'iranpay'));

        // AbanGateway needs both of its keys.
        $this->tap($tenant, 'igstart:abangateway', self::OWNER);
        $this->say($tenant, 'ag_live_aaaaaaaaaaaa', self::OWNER);
        $this->assertFalse(PaymentRails::configured($tenant->fresh(), 'abangateway'));
        $this->say($tenant, 'signing_secret_aaaaaaa', self::OWNER);
        $this->assertTrue(PaymentRails::configured($tenant->fresh(), 'abangateway'));

        $this->tap($tenant, 'admin:cubecrypto', self::OWNER);
        $this->assertButton('igset:cubecrypto:api_token');

        // A cancel on a typed step returns to that rail's own screen.
        $this->tap($tenant, 'igset:iranpay:api_key', self::OWNER);
        $this->cancelWizard($tenant, self::OWNER);
        $this->assertStringContainsString('ایران‌پی', $this->screenText());
    }
}
