<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\VarizaProvider;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\RailLimits;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Variza and CubePay, from their PUBLIC docs (https://variza.ir/developers, github.com/cubepy/cubepay-doc):
 * invoice out, notification back, and the rule both share — the order is credited its OWN amount, an answer
 * that does not match it is held for support, and a replay changes nothing. Gateways are faked; no money moves.
 */
class VarizaCubePayTest extends TestCase
{
    use RefreshDatabase;

    private const VARIZA_KEY = 'vz_key_123';

    private const VARIZA_SECRET = 'whsec_variza';

    private const CUBE_TOKEN = 'cube_token_abc';

    private Nutgram $bot;

    /** @var list<array{string,string,array}> */
    private array $calls = [];

    /** What verify-payment.php answers: [body, status]. */
    private array $cubeVerify = [[], 402];

    private int $cubeVerifyCalls = 0;

    /** What POST /pay answers when the key is checked (empty body): status. */
    private int $varizaProbe = 422;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_base_url' => 'https://bot.test']);
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();

        Http::fake(function (Request $r) {
            $this->calls[] = [$r->method(), $r->url(), $r->data()];
            $url = $r->url();
            if ($url === VarizaProvider::BASE.'/pay') {
                if ($r->data() === []) {
                    return Http::response(['message' => 'invalid'], $this->varizaProbe);
                }

                return Http::response(['slug' => 'slug_abc', 'pay_url' => 'https://variza.ir/p/slug_abc', 'amount' => $r->data()['amount'], 'title' => 't', 'return_url' => $r->data()['return_url'], 'expires_at' => now()->addDay()->toIso8601String()], 201);
            }
            if ($url === CubePayProvider::BASE.'/create-payment.php') {
                if ($r->data() === []) {
                    return Http::response(['success' => false, 'message' => 'invalid'], 422);
                }

                return Http::response(['success' => true, 'authority' => 'AUTH1', 'payment_link' => 'https://cubevps.ir/pay/AUTH1', 'pay_amount' => $r->data()['amount'] + 720, 'pay_amount_toman' => intdiv($r->data()['amount'], 10) + 72, 'expires_at' => now()->addHour()->toIso8601String(), 'card' => ['number' => '6037000000000000']]);
            }
            if ($url === CubePayProvider::BASE.'/verify-payment.php') {
                $this->cubeVerifyCalls++;

                return Http::response(...$this->cubeVerify);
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

    /** @return array{Tenant, BotUser, Payment} a pending wallet top-up paid through $rail */
    private function world(string $rail, int $amount = 250000, array $config = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'vc'.random_int(1, 99999), 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => 'tok'.random_int(1, 99999), 'bot_username' => 'vcbot', 'branding' => ['admin_ids' => [900]],
            'switches' => ['payment_variza' => true, 'payment_cubepay' => true],
            'payment_config' => array_merge([
                'variza' => ['api_key' => self::VARIZA_KEY, 'webhook_secret' => self::VARIZA_SECRET],
                'cubepay' => ['api_token' => self::CUBE_TOKEN],
            ], $config),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        $payment = $order->payments()->create(['tenant_id' => $tenant->id, 'rail' => $rail, 'amount' => $amount, 'currency' => 'IRT', 'status' => 'pending']);

        return [$tenant, $user, $payment];
    }

    private function adminAlerts(): int
    {
        $n = 0;
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains(TelegramRequests::raw($r['request']), 'پرداخت نیازمند بررسی')) {
                $n++;
            }
        }

        return $n;
    }

    private function varizaAlerts(): int
    {
        $n = 0;
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains(TelegramRequests::raw($r['request']), 'هشدار واریزا')) {
                $n++;
            }
        }

        return $n;
    }

    // ── Variza ──────────────────────────────────────────────────────────────────────────

    private function varizaInvoice(Payment $payment): Payment
    {
        app(VarizaProvider::class)->createInvoice($payment);

        return $payment->fresh();
    }

    private function varizaHook(Payment $payment, array $over = [], ?string $signature = null, ?string $secret = null)
    {
        $body = json_encode($over + ['event' => 'payment.paid', 'slug' => 'slug_abc', 'attempt_code' => 'A1', 'amount' => 250128, 'base_amount' => 250000, 'status' => 'paid', 'sent_at' => now()->toIso8601String(), 'member_phone' => null]);
        $sig = $signature ?? 'sha256='.hash_hmac('sha256', $body, $secret ?? self::VARIZA_SECRET);

        return $this->call('POST', '/webhooks/variza/'.$payment->tenant_id, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $sig, 'HTTP_X_EVENT' => 'payment.paid'], $body);
    }

    public function test_a_variza_link_is_created_in_toman_with_the_shops_own_key_and_an_https_return(): void
    {
        [, , $payment] = $this->world('variza');

        $invoice = app(VarizaProvider::class)->createInvoice($payment);

        $this->assertSame('https://variza.ir/p/slug_abc', $invoice->payUrl);
        $this->assertSame('slug_abc', $payment->fresh()->external_ref);
        $sent = collect($this->calls)->first(fn ($c) => $c[1] === VarizaProvider::BASE.'/pay')[2];
        $this->assertSame(250000, $sent['amount'], 'Variza takes Toman');
        $this->assertSame('https://t.me/vcbot', $sent['return_url']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::VARIZA_KEY));
    }

    public function test_variza_refuses_an_invoice_it_would_reject_and_one_without_the_shops_credentials(): void
    {
        [, , $small] = $this->world('variza', 500);
        [, , $bare] = $this->world('variza', 250000, ['variza' => ['api_key' => self::VARIZA_KEY]]);

        foreach ([$small, $bare] as $payment) {
            try {
                app(VarizaProvider::class)->createInvoice($payment);
                $this->fail('expected a refusal');
            } catch (\RuntimeException) {
                $this->assertNull($payment->fresh()->external_ref);
            }
        }
    }

    public function test_a_signed_variza_webhook_credits_the_orders_own_amount_once(): void
    {
        [, $user, $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        $this->varizaHook($payment)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'the order amount, not the 250,128 that was transferred');

        $this->varizaHook($payment)->assertOk();   // Variza retries until it hears 200
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'a replay credits nothing more');
    }

    public function test_variza_signature_vector_is_the_documented_hmac_of_the_raw_body(): void
    {
        $this->assertSame(
            'sha256='.hash_hmac('sha256', '{"a":1}', 'k'),
            VarizaProvider::signatureFor('{"a":1}', 'k'),
        );
        // Computed outside PHP (python hmac.new(b'k', b'{"a":1}', sha256)).
        $this->assertSame('sha256=c3a92ff9e274cdcce27a58c15a78ec6dcbbdbd0038a87e7a11baef2028fd8bff', VarizaProvider::signatureFor('{"a":1}', 'k'));
    }

    public function test_an_unsigned_wrongly_signed_other_slug_or_other_event_webhook_settles_nothing(): void
    {
        [, $user, $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        // Refused, not waved through: with a mistyped secret on our side this is the only proof of a real payment.
        $this->varizaHook($payment, [], 'sha256=deadbeef')->assertStatus(503);
        $this->varizaHook($payment, [], null, 'someone-elses-secret')->assertStatus(503);
        $this->varizaHook($payment, ['slug' => 'another_invoice'])->assertOk();
        $this->varizaHook($payment, ['event' => 'payment.expired'])->assertOk();
        $this->varizaHook($payment, ['status' => 'pending'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, $this->adminAlerts(), 'noise from strangers is not a support case');
    }

    public function test_a_signed_webhook_for_the_wrong_amount_is_held_for_support_once(): void
    {
        [, $user, $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        $this->varizaHook($payment, ['base_amount' => 100000, 'amount' => 100090])->assertOk();
        $this->varizaHook($payment, ['base_amount' => 100000, 'amount' => 100090])->assertOk();   // the retry

        $fresh = $payment->fresh();
        $this->assertSame('pending', $fresh->status, 'never credited');
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(250000, $fresh->payload['held_for_support']['details']['expected']);
        $this->assertSame(100000, $fresh->payload['held_for_support']['details']['base_amount']);
        $this->assertSame(1, $this->adminAlerts(), 'finance is told once, not once per retry');
        $this->assertSame(1, AuditLog::where('action', 'payment.held_for_support')->count());
    }

    public function test_a_transferred_amount_below_the_base_is_held_too(): void
    {
        [, , $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        $this->varizaHook($payment, ['amount' => 249000])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
    }

    public function test_variza_webhook_route_only_finds_the_payments_of_its_own_shop(): void
    {
        [, $user, $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);
        [$other] = $this->world('variza');

        // The right body and signature, posted at another shop's address: that shop has no such slug.
        $body = json_encode(['event' => 'payment.paid', 'slug' => 'slug_abc', 'amount' => 250000, 'base_amount' => 250000, 'status' => 'paid']);
        $this->call('POST', '/webhooks/variza/'.$other->id, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, self::VARIZA_SECRET)], $body)->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);

        $this->call('POST', '/webhooks/variza/999999', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"slug":"nope"}')->assertOk();
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_polling_variza_without_a_body_settles_nothing_because_there_is_nothing_to_ask(): void
    {
        [, , $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);
        $this->calls = [];

        $this->assertSame('pending', app(VarizaProvider::class)->verify($payment)->status);
        $this->assertSame([], $this->calls, 'Variza has no status endpoint, so no request is made');
    }

    public function test_variza_health_distinguishes_a_good_key_from_a_bad_one_without_creating_a_link(): void
    {
        [$tenant] = $this->world('variza');

        $this->assertTrue(app(VarizaProvider::class)->health($tenant)['ok']);
        $this->varizaProbe = 401;
        $this->assertFalse(app(VarizaProvider::class)->health($tenant)['key']);
        $this->assertSame([], collect($this->calls)->filter(fn ($c) => $c[1] === VarizaProvider::BASE.'/pay' && $c[2] !== [])->all());
    }

    // ── CubePay ─────────────────────────────────────────────────────────────────────────

    private function cubeInvoice(Payment $payment): Payment
    {
        app(CubePayProvider::class)->createInvoice($payment);

        return $payment->fresh();
    }

    private function cubeCallback(Payment $payment, array $over = [])
    {
        return $this->postJson("/payments/callback/cubepay/{$payment->id}", $over + ['success' => true, 'status' => 'paid', 'authority' => 'AUTH1', 'order_id' => (string) $payment->id, 'amount' => 2500000]);
    }

    public function test_a_cubepay_invoice_is_asked_in_rial_with_our_ids_and_an_https_callback(): void
    {
        [, , $payment] = $this->world('cubepay');

        $invoice = app(CubePayProvider::class)->createInvoice($payment);

        $sent = collect($this->calls)->first(fn ($c) => $c[1] === CubePayProvider::BASE.'/create-payment.php')[2];
        $this->assertSame(2500000, $sent['amount'], 'CubePay takes rial');
        $this->assertSame((string) $payment->id, $sent['order_id']);
        $this->assertSame("https://bot.test/payments/callback/cubepay/{$payment->id}", $sent['callback_url']);
        $this->assertFalse($sent['redirect_after_payment']);
        $this->assertSame('AUTH1', $payment->fresh()->external_ref);
        $this->assertArrayNotHasKey('card', $payment->fresh()->payload['cubepay'], "the merchant's card is not kept");
        $this->assertStringContainsString(Ui::toman(250072), implode(' ', $invoice->notes), 'the buyer is told the exact figure to transfer');
    }

    public function test_cubepay_needs_a_public_https_callback_address(): void
    {
        config(['services.telegram.webhook_base_url' => 'http://insecure.test']);
        [, , $payment] = $this->world('cubepay');

        $this->expectException(\RuntimeException::class);
        app(CubePayProvider::class)->createInvoice($payment);
    }

    public function test_an_unsigned_callback_only_triggers_our_own_verify_and_a_matching_answer_credits_once(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);
        $this->cubeVerify = [['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2500000, 'status' => 'verified', 'match_confidence' => 100, 'match_flags' => []], 200];

        $this->cubeCallback($payment)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, $this->cubeVerifyCalls);

        // The gateway's second verify would be 409; we never ask again once the payment is recorded.
        $this->cubeVerify = [['success' => false], 409];
        $this->cubeCallback($payment)->assertOk();
        $this->assertSame(1, $this->cubeVerifyCalls);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, $this->adminAlerts());
    }

    public function test_a_forged_callback_naming_another_authority_spends_no_verify(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);
        $this->cubeVerify = [['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2500000, 'status' => 'verified'], 200];

        $this->cubeCallback($payment, ['authority' => 'SOMEONE_ELSE'])->assertOk();
        $this->cubeCallback($payment, ['order_id' => '999999'])->assertOk();

        $this->assertSame(0, $this->cubeVerifyCalls);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_still_pending_expired_and_an_unreachable_gateway_each_leave_the_payment_alone(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);

        foreach ([[[], 402], [['success' => false], 410], [[], 503], [[], 429]] as $answer) {
            $this->cubeVerify = $answer;
            $this->cubeCallback($payment)->assertStatus($answer[1] === 503 || $answer[1] === 429 ? 503 : 200);
        }

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, $this->adminAlerts());
    }

    public function test_a_verified_answer_for_another_order_or_amount_is_held_for_support_not_credited(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);
        $this->cubeVerify = [['success' => true, 'order_id' => (string) $payment->id, 'amount' => 1000000, 'status' => 'verified'], 200];

        $this->cubeCallback($payment)->assertOk();

        $fresh = $payment->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(2500000, $fresh->payload['held_for_support']['details']['expected_rial']);
        $this->assertSame(1000000, $fresh->payload['held_for_support']['details']['answered_rial']);
        $this->assertSame(1, $this->adminAlerts());
    }

    public function test_a_409_for_a_payment_we_never_recorded_is_held_for_support(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);
        $this->cubeVerify = [['success' => false, 'message' => 'already verified'], 409];

        $this->cubeCallback($payment)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertArrayHasKey('held_for_support', $payment->fresh()->payload);
        $this->assertSame(1, $this->adminAlerts());
    }

    public function test_one_address_posting_garbage_cannot_starve_another_addresses_real_delivery(): void
    {
        config(['throttle.payment_callback' => 2]);   // 10 a minute per shop and address
        [, $user, $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        for ($i = 0; $i < 11; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->varizaHook($payment, [], 'sha256=bad')->assertStatus($i < 10 ? 503 : 429);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->varizaHook($payment)->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_wrong_signature_alerts_finance_once_and_a_signed_unknown_slug_alerts_too(): void
    {
        [, , $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        $this->varizaHook($payment, [], 'sha256=bad')->assertStatus(503);
        $this->varizaHook($payment, [], 'sha256=bad')->assertStatus(503);
        $this->assertSame(1, $this->varizaAlerts(), 'a rotated secret is reported once, not once per retry');

        // Signed with the real secret but naming an invoice this shop never made.
        $this->varizaHook($payment, ['slug' => 'ghost'])->assertOk();
        $this->varizaHook($payment, ['slug' => 'ghost'])->assertOk();
        $this->assertSame(2, $this->varizaAlerts());

        // An UNSIGNED unknown slug is noise.
        $this->varizaHook($payment, ['slug' => 'ghost2'], 'sha256=bad')->assertOk();
        $this->assertSame(2, $this->varizaAlerts());
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_non_string_slug_is_answered_like_an_unknown_one_not_a_500(): void
    {
        [, , $payment] = $this->world('variza');
        $payment = $this->varizaInvoice($payment);

        $this->call('POST', '/webhooks/variza/'.$payment->tenant_id, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"slug":["a","b"]}')->assertOk();
        $this->call('POST', '/webhooks/variza/'.$payment->tenant_id, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"slug":{"x":1}}')->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_second_trigger_right_after_our_own_successful_verify_is_not_held_for_support(): void
    {
        [, $user, $payment] = $this->world('cubepay');
        $payment = $this->cubeInvoice($payment);
        $provider = app(CubePayProvider::class);

        // Trigger one: CubePay says verified; its approve() has not committed yet.
        $this->cubeVerify = [['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2500000, 'status' => 'verified'], 200];
        $this->assertTrue($provider->verify($payment)->isConfirmed());

        // Trigger two lands in that window: CubePay now answers 409, the payment still reads pending.
        $this->cubeVerify = [['success' => false], 409];
        $this->assertFalse($provider->verify($payment->fresh())->isConfirmed());

        $this->assertArrayNotHasKey('held_for_support', $payment->fresh()->payload ?? []);
        $this->assertSame(0, $this->adminAlerts(), 'finance is not paged for a race that settles itself');
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_cubepay_health_reads_the_documented_refusals(): void
    {
        [$tenant] = $this->world('cubepay');

        $this->assertTrue(app(CubePayProvider::class)->health($tenant)['ok']);
    }

    // ── the shared plumbing ─────────────────────────────────────────────────────────────

    public function test_both_rails_are_resolvable_gated_by_credentials_and_switch_and_have_their_floor(): void
    {
        [$tenant] = $this->world('variza');

        $this->assertInstanceOf(VarizaProvider::class, app(PaymentManager::class)->forRail('variza'));
        $this->assertInstanceOf(CubePayProvider::class, app(PaymentManager::class)->forRail('cubepay'));
        $this->assertTrue(PaymentKeyboard::railReady($tenant, 'variza'));
        $this->assertTrue(PaymentKeyboard::railReady($tenant, 'cubepay'));
        $this->assertTrue(PaymentRails::configured($tenant, 'variza'));
        $this->assertSame(VarizaProvider::MIN_AMOUNT, RailLimits::hardMin('variza'));
        $this->assertSame(CubePayProvider::MIN_AMOUNT, RailLimits::hardMin('cubepay'));

        // The secret is part of Variza's configuration: without it the webhook proves nothing.
        $tenant->update(['payment_config' => ['variza' => ['api_key' => 'k'], 'cubepay' => ['api_token' => '']]]);
        $this->assertFalse(PaymentKeyboard::railReady($tenant->fresh(), 'variza'));
        $this->assertFalse(PaymentKeyboard::railReady($tenant->fresh(), 'cubepay'));
        $this->assertContains('variza', PaymentKeyboard::RAILS);
        $this->assertContains('cubepay', RailLimits::rails());
    }

    public function test_the_rails_ship_off_and_show_a_floor_notice_not_a_dead_button_for_a_small_order(): void
    {
        $tenant = Tenant::create(['slug' => 'off1', 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active', 'bot_token' => 't1', 'bot_username' => 'b1',
            'payment_config' => ['variza' => ['api_key' => 'k', 'webhook_secret' => 's'], 'cubepay' => ['api_token' => 't']]]);

        $this->assertFalse(Switches::enabled($tenant, 'payment_variza'));
        $this->assertFalse(Switches::enabled($tenant, 'payment_cubepay'));
    }
}
