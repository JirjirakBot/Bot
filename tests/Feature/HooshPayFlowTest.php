<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\IranGatewayScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\HooshPayProvider;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * HooshPay end to end: invoice out, signed webhook back, server-side verify, order fulfilled.
 *
 * Signatures here come from the SPEC (hex HMAC-SHA256 over the top-level-key-sorted JSON), written
 * out in this file independently of the provider, plus one fixed vector computed outside PHP — a
 * test that signed with the provider's own helper would pass if both sides canonicalised wrongly.
 */
class HooshPayFlowTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'hp_live_testkey1234567890';

    private const SECRET = 'sec_test_secret';

    private Nutgram $bot;

    /** What POST /invoices/{uid}/verify answers; null = HooshPay is down. */
    private ?array $verifyAnswer = null;

    private int $verifyCalls = 0;

    /** What GET /invoices/{uid} answers; null = follow verifyAnswer (the invoice's status is the same fact). */
    private ?array $statusAnswer = null;

    private int $statusCalls = 0;

    /** What POST /invoices answers instead of the stock success, when set: [body, status]. */
    private ?array $createAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
        $this->verifyAnswer = null;
        $this->verifyCalls = 0;
        $this->statusAnswer = null;
        $this->statusCalls = 0;

        // ONE routing closure: Http::fake() merges stubs, so flipping behaviour is done by property.
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/verify')) {
                $this->verifyCalls++;

                return $this->verifyAnswer === null
                    ? Http::response('', 503)
                    : Http::response($this->verifyAnswer);
            }

            if ($request->method() === 'GET' && str_contains($url, '/invoices/')) {
                $this->statusCalls++;
                $answer = $this->statusAnswer ?? $this->verifyAnswer;

                return $answer === null ? Http::response('', 503) : Http::response($answer);
            }

            if (str_ends_with($url, '/invoices') && $this->createAnswer !== null) {
                return Http::response(...$this->createAnswer);
            }

            if (str_ends_with($url, '/invoices')) {
                return Http::response(['success' => true, 'data' => [
                    'uid' => 'inv_AbC123xyz', 'amount' => 250000, 'fee_mode' => 'buyer', 'fee_percent' => 20,
                    'fee_amount' => 50000, 'payable_amount' => 300017, 'merchant_credit' => 250000,
                    'status' => 'pending', 'payment_url' => 'https://hooshpay.xyz/pay/inv_AbC123xyz',
                    'expires_at' => '2026-06-16T12:30:00', 'card' => ['number' => '6037000000000000'],
                ]], 201);
            }

            if (str_ends_with($url, '/account')) {
                return str_contains(json_encode($request->headers()), self::KEY)
                    ? Http::response(['success' => true, 'data' => []])
                    : Http::response(['success' => false], 401);
            }

            return Http::response('', 404);
        });
    }

    /** @return array{Tenant, Order, Payment} */
    private function world(array $config = [], int $amount = 250000, bool $withUid = true): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme'.random_int(1, 99999), 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok'.random_int(1, 99999), 'bot_username' => 'acmebot',
            'branding' => ['admin_ids' => [900]],
            'payment_config' => ['hooshpay' => array_merge([
                'api_key' => self::KEY, 'api_secret' => self::SECRET, 'fee_mode' => 'buyer',
            ], $config)],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'hooshpay', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending',
            'external_ref' => $withUid ? 'inv_AbC123xyz' : null,
            'payload' => ['hooshpay' => ['uid' => 'inv_AbC123xyz', 'payable_amount' => 300017, 'fee_mode' => 'buyer']],
        ]);

        return [$tenant, $order, $payment];
    }

    /** HooshPay's own rule from its docs: hex hmac_sha256(json_encode(ksort(payload)), secret). */
    private function sign(array $payload, string $secret = self::SECRET): string
    {
        ksort($payload);

        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
    }

    /** @return array<string,mixed> */
    private function hook(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'event' => 'payment.success', 'invoice' => 'inv_AbC123xyz', 'order_id' => (string) $payment->id,
            'status' => 'paid', 'amount' => 250000, 'payable_amount' => 300017, 'merchant_credit' => 250000,
            'fee_amount' => 50000, 'fee_mode' => 'buyer', 'tracking_code' => '556677', 'paid_at' => '2026-06-16T12:10:00',
        ], $overrides);
    }

    private function webhook(Payment $payment, array $body, ?string $signature = null)
    {
        return $this->call(
            'POST', "/payments/callback/hooshpay/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HOOSHPAY_SIGNATURE' => $signature ?? $this->sign($body)],
            json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * HooshPay's verify answer in the shape it REALLY has — recorded from a live account and
     * matching the docs: `paid` and `status` at the ROOT, the invoice under `data` with a `status` but
     * no `paid` of its own. The first version of this fixture put `paid` inside `data`, a shape HooshPay
     * never sends, so every test passed while every real paid invoice stayed pending.
     */
    private function paidAnswer(Payment $payment, array $overrides = []): array
    {
        $paid = $overrides['paid'] ?? true;
        $status = $overrides['status'] ?? 'paid';
        unset($overrides['paid']);

        return ['success' => true, 'paid' => $paid, 'status' => $status, 'data' => array_merge([
            'uid' => 'inv_AbC123xyz', 'order_id' => (string) $payment->id, 'amount' => 250000,
            'payable_amount' => 300017, 'fee_mode' => 'buyer', 'status' => 'paid',
        ], $overrides)];
    }

    // ── The answer as production gives it ───────────────────────────────

    /**
     * The verify answer exactly as HooshPay sent it for a real paid invoice (card stripped). Polled:
     * GET says paid (no `paid` field there either), POST verify says paid at the root — confirmed.
     */
    public function test_the_real_verify_answer_confirms_a_paid_invoice(): void
    {
        [, $order, $payment] = $this->world(['fee_mode' => 'buyer'], 120000);
        $payment->update(['payload' => ['hooshpay' => ['uid' => 'inv_AbC123xyz', 'payable_amount' => 138621, 'fee_mode' => 'buyer']]]);
        $invoice = [
            'uid' => 'inv_AbC123xyz', 'amount' => 120000, 'fee_mode' => 'buyer', 'fee_percent' => 15, 'fee_amount' => 18000,
            'payable_amount' => 138621, 'payable_rial' => 1386210, 'merchant_credit' => 120000, 'status' => 'paid',
            'description' => 'سفارش #'.$order->id, 'order_id' => (string) $payment->id,
            'payment_url' => 'https://hooshpay.xyz/pay/inv_AbC123xyz', 'created_at' => '2026-10-07T16:58:24.344234',
            'expires_at' => '2026-10-07T17:08:24.342404', 'paid_at' => '2026-10-07T16:59:36.678659',
            'tracking_code' => null, 'source' => 'api', 'customer_name' => null, 'customer_phone' => null,
        ];
        $this->statusAnswer = ['success' => true, 'data' => $invoice];
        $this->verifyAnswer = ['success' => true, 'paid' => true, 'status' => 'paid', 'data' => $invoice];

        $result = app(HooshPayProvider::class)->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        $this->assertSame(1, $this->statusCalls);
        $this->assertSame(1, $this->verifyCalls);
    }

    public function test_paid_false_at_the_root_is_not_a_confirmation(): void
    {
        [, , $payment] = $this->world();
        $this->statusAnswer = $this->paidAnswer($payment);
        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => false]);

        $this->assertSame('pending', app(HooshPayProvider::class)->verify($payment->fresh())->status);

        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => 'true']);
        $this->assertSame('pending', app(HooshPayProvider::class)->verify($payment->fresh())->status, 'a string is not a boolean');
    }

    /** A refusal says why: HooshPay's `detail` reaches the log instead of a bare «HTTP 400». */
    public function test_a_refused_invoice_reports_hooshpays_reason(): void
    {
        [, , $payment] = $this->world([], 5000, withUid: false);
        $this->createAnswer = [['detail' => [['loc' => ['body', 'amount'], 'msg' => 'Input should be greater than or equal to 10000']]], 400];

        try {
            app(HooshPayProvider::class)->createInvoice($payment->fresh());
            $this->fail('a refused invoice must throw');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
            $this->assertStringContainsString('greater than or equal to 10000', $e->getMessage());
        }
    }

    // ── The signature rule, pinned to the spec ──────────────────────────

    public function test_the_signature_matches_a_vector_computed_outside_php(): void
    {
        // python: json.dumps(sorted dict, ensure_ascii=False, separators=(',',':')) then
        // hmac-sha256 with «sec_test_secret». Unsorted input, a unicode order id and a slash — the
        // three things an implementation gets wrong (escaped slash, \uXXXX, unsorted keys).
        $payload = [
            'status' => 'paid', 'event' => 'payment.success', 'order_id' => 'سفارش/12',
            'invoice' => 'inv_AbC123xyz', 'amount' => 250000, 'payable_amount' => 300017,
        ];

        $this->assertSame(
            'c592982412c339ebedf7fc4a45dda28c45fc50aa3895cf6605ff73b627b1c927',
            HooshPayProvider::signature($payload, 'sec_test_secret'),
        );
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_an_invoice_is_created_against_the_shops_own_key_with_our_ids(): void
    {
        [, , $payment] = $this->world(withUid: false);

        $invoice = app(HooshPayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://hooshpay.xyz/pay/inv_AbC123xyz', $invoice->payUrl);
        $this->assertSame('inv_AbC123xyz', $payment->fresh()->external_ref);
        $this->assertArrayNotHasKey('card', $payment->fresh()->payload['hooshpay']);
        $this->assertNotEmpty($invoice->notes, 'the buyer must be shown the payable amount when it differs');
        Http::assertSent(function ($request) use ($payment) {
            return $request->url() === HooshPayProvider::BASE.'/invoices'
                && $request->header('X-API-KEY') === [self::KEY]
                && $request['amount'] === 250000
                && $request['fee_mode'] === 'buyer'
                && $request['order_id'] === (string) $payment->id
                && $request['return_url'] === 'https://t.me/acmebot';
        });
    }

    public function test_the_callback_url_never_comes_from_the_request_host(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        [, , $payment] = $this->world(withUid: false);

        app(HooshPayProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/invoices')
            && $r['callback_url'] === "https://bot.example.com/payments/callback/hooshpay/{$payment->id}");
    }

    public function test_an_amount_under_the_minimum_is_refused_before_any_request(): void
    {
        [, , $payment] = $this->world(amount: 999, withUid: false);

        $this->expectException(RuntimeException::class);
        try {
            app(HooshPayProvider::class)->createInvoice($payment->fresh());
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_shop_without_a_secret_cannot_open_an_invoice(): void
    {
        [, , $payment] = $this->world(['api_secret' => ''], withUid: false);

        $this->expectException(RuntimeException::class);
        app(HooshPayProvider::class)->createInvoice($payment->fresh());
    }

    // ── Back: the webhook ───────────────────────────────────────────────

    public function test_a_signed_webhook_confirmed_by_hooshpay_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->webhook($payment, $this->hook($payment))->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, $this->verifyCalls, 'the webhook alone is not trusted — HooshPay is asked');
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id]);
    }

    public function test_a_replayed_webhook_fulfils_once(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);
        $body = $this->hook($payment);

        $this->webhook($payment, $body)->assertOk();
        $this->webhook($payment, $body)->assertOk();
        $this->webhook($payment, $body)->assertOk();

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(1, $this->verifyCalls, 'a replay of a confirmed payment must not spend another verify call');
    }

    public function test_a_forged_signature_confirms_nothing_and_does_not_even_ask(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->webhook($payment, $this->hook($payment), signature: $this->sign($this->hook($payment), 'somebody-elses-secret'))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_an_unsigned_body_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->call('POST', "/payments/callback/hooshpay/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json'], json_encode($this->hook($payment)))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
    }

    public function test_a_body_edited_after_signing_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);
        $signature = $this->sign($this->hook($payment));

        $this->webhook($payment, $this->hook($payment, ['amount' => 1000]), signature: $signature);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function mismatchingHooks(): iterable
    {
        yield 'another invoice uid' => [['invoice' => 'inv_SOMEONEELSE']];
        yield 'another order id' => [['order_id' => '999999']];
        yield 'lower amount' => [['amount' => 1000]];
        yield 'another payable amount' => [['payable_amount' => 251000]];
        yield 'another fee mode' => [['fee_mode' => 'seller']];
        yield 'not a success event' => [['event' => 'payment.expired']];
        yield 'not paid' => [['status' => 'pending']];
    }

    /**
     * A genuine, correctly signed webhook that is about a DIFFERENT sale (a 1,000 invoice posted at a
     * 250,000 payment of the same shop). The signature authenticates HooshPay, not this invoice.
     *
     * @param  array<string,mixed>  $override
     */
    #[DataProvider('mismatchingHooks')]
    public function test_a_signed_webhook_about_another_sale_confirms_nothing(array $override): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->webhook($payment, $this->hook($payment, $override))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_valid_webhook_is_still_refused_when_hooshpay_says_not_paid(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'pending']);

        $this->webhook($payment, $this->hook($payment))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function lyingAnswers(): iterable
    {
        yield 'paid but another uid' => [['uid' => 'inv_SOMEONEELSE']];
        yield 'paid but another order' => [['order_id' => '424242']];
        yield 'paid but lower amount' => [['amount' => 1000]];
        yield 'paid flag true but status expired' => [['status' => 'expired']];
        yield 'paid as a string' => [['paid' => 'true']];
    }

    /**
     * @param  array<string,mixed>  $override
     */
    #[DataProvider('lyingAnswers')]
    public function test_a_verify_answer_that_does_not_describe_this_sale_confirms_nothing(array $override): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment, $override);

        $this->webhook($payment, $this->hook($payment))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_an_unreachable_hooshpay_leaves_the_payment_pending(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = null;

        // 503, not 200: HooshPay only retries a webhook that was not acknowledged, and OUR verify call
        // failing is exactly the case where it must come back.
        $this->webhook($payment, $this->hook($payment))->assertStatus(503);

        $this->assertSame('pending', $payment->fresh()->status);

        // ...and once the gateway is reachable again, the retry lands.
        $this->verifyAnswer = $this->paidAnswer($payment);
        $this->webhook($payment, $this->hook($payment))->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_a_forged_or_mismatched_body_is_acknowledged_so_nobody_retries_it(): void
    {
        [, , $payment] = $this->world();
        $this->verifyAnswer = null;   // even with the gateway down: a refusal is not a transient failure

        $this->webhook($payment, $this->hook($payment), signature: 'deadbeef')->assertOk();
        $this->webhook($payment, $this->hook($payment, ['invoice' => 'inv_OTHER']))->assertOk();
        $this->assertSame(0, $this->verifyCalls);
    }

    public function test_an_unwrapped_verify_answer_is_read_too(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        // Not wrapped in `data`: the invoice fields and `paid` side by side at the root.
        $this->verifyAnswer = ['paid' => true] + $this->paidAnswer($payment)['data'];

        $this->webhook($payment, $this->hook($payment))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    // ── Polling (no webhook at all) ─────────────────────────────────────

    public function test_polling_without_a_body_confirms_from_hooshpays_own_answer(): void
    {
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        $result = app(HooshPayProvider::class)->verify($payment->fresh());

        $this->assertTrue($result->isConfirmed());
        $this->assertSame(250000, $result->paidAmount);
    }

    public function test_polling_confirms_nothing_for_an_unpaid_invoice(): void
    {
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'pending']);

        $this->assertFalse(app(HooshPayProvider::class)->verify($payment->fresh())->isConfirmed());
    }

    public function test_a_payment_without_an_invoice_uid_is_never_asked_about(): void
    {
        [, , $payment] = $this->world(withUid: false);
        $payment->update(['external_ref' => null]);
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->assertFalse(app(HooshPayProvider::class)->verify($payment->fresh())->isConfirmed());
        $this->assertSame(0, $this->verifyCalls);
    }

    // ── Availability: off by default, key AND secret ────────────────────

    public function test_the_rail_is_off_by_default_even_with_credentials(): void
    {
        [$tenant] = $this->world();

        $this->assertFalse(PaymentRails::live($tenant, 'hooshpay'));
        $this->assertStringNotContainsString('hooshpay', json_encode(PaymentKeyboard::forOrder($tenant, 1, 'menu:main')));
    }

    public function test_the_rail_is_offered_once_switched_on_and_fully_configured(): void
    {
        [$tenant, $order] = $this->world();
        $tenant->update(['switches' => ['payment_hooshpay' => true]]);

        $this->assertTrue(PaymentRails::live($tenant->fresh(), 'hooshpay'));
        $this->assertStringContainsString("pay:{$order->id}:hooshpay", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));
    }

    public function test_a_missing_secret_means_not_configured_and_not_offered(): void
    {
        [$tenant, $order] = $this->world(['api_secret' => '']);
        $tenant->update(['switches' => ['payment_hooshpay' => true]]);

        $this->assertFalse(PaymentRails::configured($tenant->fresh(), 'hooshpay'));
        $this->assertStringNotContainsString("pay:{$order->id}:hooshpay", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));
    }

    // ── Settings wizard ─────────────────────────────────────────────────

    private function admin(Tenant $tenant): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Ad', 'role' => 'admin']);
    }

    private function save(Tenant $tenant, BotUser $admin, string $target, string $value): Tenant
    {
        $this->onScreen(IranGatewayScreen::class, 'saveField', Nutgram::fake(), $tenant, $admin, $target, $value);

        return $tenant->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = 900): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_guided_setup_asks_key_then_secret_then_a_fee_mode_picker(): void
    {
        $tenant = Tenant::create(['slug' => 'g1', 'name' => 'G', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:G1', 'bot_username' => 'g1', 'branding' => ['admin_ids' => [900]], 'payment_config' => []]);
        $admin = $this->admin($tenant);

        $this->tap($tenant, 'igstart:hooshpay');
        $this->assertSame('igfield:hooshpay:api_key:c', $admin->fresh()->meta['awaiting']);

        $tenant = $this->save($tenant, $admin, 'hooshpay:api_key:c', self::KEY);
        $this->assertSame(self::KEY, $tenant->payment_config['hooshpay']['api_key']);
        $this->assertSame('igfield:hooshpay:api_secret:c', $admin->fresh()->meta['awaiting']);

        $bot = Nutgram::fake();
        $this->onScreen(IranGatewayScreen::class, 'saveField', $bot, $tenant, $admin->fresh(), 'hooshpay:api_secret:c', self::SECRET);
        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            $sent .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }
        foreach (['igfee:seller', 'igfee:buyer', 'igfee:split'] as $cb) {
            $this->assertStringContainsString($cb, $sent);
        }
        $this->assertSame(self::SECRET, $tenant->fresh()->payment_config['hooshpay']['api_secret']);
    }

    public function test_the_fee_mode_is_picked_with_buttons_and_stored(): void
    {
        $tenant = Tenant::create(['slug' => 'g2', 'name' => 'G', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:G2', 'bot_username' => 'g2', 'branding' => ['admin_ids' => [900]], 'payment_config' => ['hooshpay' => ['api_key' => self::KEY]]]);
        $this->admin($tenant);

        $this->tap($tenant, 'igfee:split');
        $this->assertSame('split', $tenant->fresh()->payment_config['hooshpay']['fee_mode']);
        $this->assertSame(self::KEY, $tenant->fresh()->payment_config['hooshpay']['api_key']);

        $this->tap($tenant->fresh(), 'igfee:bogus');
        $this->assertSame('split', $tenant->fresh()->payment_config['hooshpay']['fee_mode']);
    }

    public function test_a_stranger_cannot_write_the_credentials(): void
    {
        $tenant = Tenant::create(['slug' => 'g3', 'name' => 'G', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:G3', 'bot_username' => 'g3', 'branding' => ['admin_ids' => [900]], 'payment_config' => []]);
        $stranger = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7777, 'first_name' => 'X', 'role' => 'user']);

        $tenant = $this->save($tenant, $stranger, 'hooshpay:api_key:s', 'ATTACKER-KEY-0987654321');

        $this->assertSame('', trim((string) ($tenant->payment_config['hooshpay']['api_key'] ?? '')));
    }

    public function test_a_mispasted_key_is_refused_and_a_dash_clears(): void
    {
        $tenant = Tenant::create(['slug' => 'g4', 'name' => 'G', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:G4', 'bot_username' => 'g4', 'branding' => ['admin_ids' => [900]], 'payment_config' => ['hooshpay' => ['api_key' => self::KEY]]]);
        $admin = $this->admin($tenant);

        $tenant = $this->save($tenant, $admin, 'hooshpay:api_key:s', 'short');
        $this->assertSame(self::KEY, $tenant->payment_config['hooshpay']['api_key']);

        $tenant = $this->save($tenant, $admin, 'hooshpay:api_key:s', '-');
        $this->assertSame('', $tenant->payment_config['hooshpay']['api_key']);
    }

    public function test_the_screen_masks_the_secrets_and_the_test_button_reaches_hooshpay(): void
    {
        [$tenant] = $this->world();
        $this->admin($tenant);

        $out = $this->tap($tenant, 'admin:hooshpay');
        $this->assertStringNotContainsString(self::KEY, $out);
        $this->assertStringNotContainsString(self::SECRET, $out);
        foreach (['igstart:hooshpay', 'igset:hooshpay:api_key', 'igset:hooshpay:api_secret', 'igfeepick:hooshpay', 'igtest:hooshpay'] as $cb) {
            $this->assertStringContainsString($cb, $out);
        }

        $this->assertStringContainsString('کلید API معتبر است', $this->tap($tenant, 'igtest:hooshpay'));

        $tenant->update(['payment_config' => ['hooshpay' => ['api_key' => 'hp_live_wrongkey12345']]]);
        $this->assertStringContainsString('پذیرفته نشد', $this->tap($tenant->fresh(), 'igtest:hooshpay'));
    }

    // ── Signature over the RAW body ─────────────────────────────────────

    public function test_a_body_signed_as_sent_with_a_float_and_a_nested_object_is_accepted(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);

        // `20.0` and a nested object: decoding and re-encoding turns them into `20` and (for `{}`) `[]`,
        // so a signature computed over the re-encoded array would not reproduce HooshPay's.
        $raw = '{"event":"payment.success","invoice":"inv_AbC123xyz","order_id":"'.$payment->id.'","status":"paid",'
            .'"amount":250000,"payable_amount":300017,"fee_mode":"buyer","fee_percent":20.0,'
            .'"card":{"number":"6037","meta":{}},"tracking_code":"556677"}';
        $this->assertNotSame($raw, json_encode(json_decode($raw, true)), 'the fixture must not survive a re-encode');

        $this->call('POST', "/payments/callback/hooshpay/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HOOSHPAY_SIGNATURE' => hash_hmac('sha256', $raw, self::SECRET)], $raw)->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(1, $this->verifyCalls);
    }

    public function test_a_raw_body_signed_with_another_secret_is_still_refused(): void
    {
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);
        $raw = '{"event":"payment.success","invoice":"inv_AbC123xyz","order_id":"'.$payment->id.'","status":"paid","amount":250000,"payable_amount":300017,"fee_mode":"buyer","fee_percent":20.0}';

        $this->call('POST', "/payments/callback/hooshpay/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HOOSHPAY_SIGNATURE' => hash_hmac('sha256', $raw, 'not-the-secret')], $raw)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
    }

    public function test_one_shops_secret_cannot_confirm_another_shops_payment(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment);
        $body = $this->hook($payment);

        // Tenant B's own, perfectly valid secret — signing a hook posted at tenant A's payment.
        $this->webhook($payment, $body, signature: $this->sign($body, 'tenant-b-own-secret'))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->verifyCalls);
    }

    // ── Polling: GET first, POST only for a paid invoice ────────────────

    public function test_polling_reads_the_status_and_spends_no_verify_on_an_unpaid_invoice(): void
    {
        [, , $payment] = $this->world();
        $this->statusAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'pending']);

        $this->assertSame('pending', app(HooshPayProvider::class)->verify($payment->fresh())->status);

        $this->assertSame(1, $this->statusCalls);
        $this->assertSame(0, $this->verifyCalls);
    }

    public function test_polling_a_dead_invoice_reports_failed_without_a_verify(): void
    {
        [, , $payment] = $this->world();
        $this->statusAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'expired']);

        $result = app(HooshPayProvider::class)->verify($payment->fresh());

        $this->assertSame('failed', $result->status);
        $this->assertSame(0, $this->verifyCalls);
    }

    public function test_polling_a_paid_invoice_goes_on_to_the_verify_call(): void
    {
        [, , $payment] = $this->world();
        $this->statusAnswer = $this->paidAnswer($payment);
        $this->verifyAnswer = $this->paidAnswer($payment);

        $this->assertTrue(app(HooshPayProvider::class)->verify($payment->fresh())->isConfirmed());
        $this->assertSame(1, $this->statusCalls);
        $this->assertSame(1, $this->verifyCalls);
    }

    public function test_a_status_that_says_paid_is_not_believed_without_the_verify_answer(): void
    {
        [, , $payment] = $this->world();
        $this->statusAnswer = $this->paidAnswer($payment);
        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'pending']);

        $this->assertFalse(app(HooshPayProvider::class)->verify($payment->fresh())->isConfirmed());
    }

    // ── Route level: a dead invoice ─────────────────────────────────────

    public function test_a_verify_answer_of_expired_tells_the_buyer_once_and_leaves_the_payment_pending(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $this->verifyAnswer = $this->paidAnswer($payment, ['paid' => false, 'status' => 'expired']);
        $body = $this->hook($payment);
        $incompletes = fn () => AuditLog::where('action', 'payment.online_incomplete')->where('subject_id', $payment->id)->count();
        $sent = fn () => count(array_filter($this->bot->getRequestHistory(), fn ($r) => isset($r['request'])
            && str_contains((string) $r['request']->getUri(), 'sendMessage')));

        $this->webhook($payment, $body)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(1, $incompletes());
        $this->assertSame('expired', $payment->fresh()->payload['dead_status']);
        $first = $sent();
        $this->assertSame(1, $first, 'the buyer is told once');

        $this->webhook($payment, $body)->assertOk();

        $this->assertSame($first, $sent(), 'a second call sends nothing');
        $this->assertSame(1, $incompletes());
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── Minimum amount ──────────────────────────────────────────────────

    public function test_an_order_under_the_minimum_is_not_offered_the_rail_and_a_tap_creates_no_payment(): void
    {
        [$tenant, $order] = $this->world(amount: 900);
        $tenant->update(['switches' => ['payment_hooshpay' => true]]);
        $before = Payment::count();

        $this->assertStringNotContainsString("pay:{$order->id}:hooshpay", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));

        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:hooshpay", from: 555);

        $this->assertStringContainsString('حداقل مبلغ پرداخت با درگاه هوش‌پی', $out);
        $this->assertSame($before, Payment::count(), 'no pending payment row for a refused amount');
        Http::assertNothingSent();
    }

    public function test_an_order_at_the_minimum_is_still_offered_the_rail(): void
    {
        [$tenant, $order] = $this->world(amount: HooshPayProvider::MIN_AMOUNT);
        $tenant->update(['switches' => ['payment_hooshpay' => true]]);

        $this->assertStringContainsString("pay:{$order->id}:hooshpay", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));
    }

    // ── The guided setup, through the real text router ──────────────────

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatchUpdate($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private'],
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    private function dispatchUpdate(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** @return array{Tenant, BotUser} */
    private function armedAdmin(string $awaiting): array
    {
        $tenant = Tenant::create(['slug' => 'ig'.random_int(1, 99999), 'name' => 'G', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:IG'.random_int(1, 99999), 'bot_username' => 'igbot', 'branding' => ['admin_ids' => [900]], 'payment_config' => []]);
        $admin = $this->admin($tenant);
        $admin->update(['meta' => ['awaiting' => $awaiting]]);

        return [$tenant, $admin];
    }

    public function test_a_typed_key_goes_through_the_text_router_and_arms_the_secret_step(): void
    {
        [$tenant, $admin] = $this->armedAdmin('igfield:hooshpay:api_key:c');

        $this->type($tenant, self::KEY);

        $this->assertSame(self::KEY, $tenant->fresh()->payment_config['hooshpay']['api_key']);
        $this->assertSame('igfield:hooshpay:api_secret:c', $admin->fresh()->meta['awaiting']);
    }

    public function test_cancel_during_a_credential_step_clears_it_and_returns_to_the_rails_own_screen(): void
    {
        foreach (['hooshpay', 'tonpays'] as $rail) {
            [$tenant, $admin] = $this->armedAdmin("igfield:{$rail}:api_key:c");

            $out = $this->tap($tenant, 'cancel');

            $this->assertArrayNotHasKey('awaiting', $admin->fresh()->meta ?? []);
            $this->assertStringContainsString("igstart:{$rail}", $out, "cancel returns to the {$rail} screen, not the payments list");
        }
    }
}
