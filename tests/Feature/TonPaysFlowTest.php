<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\IranGatewayScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\TonPaysProvider;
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
 * TonPays end to end. Its callback is UNSIGNED, so the whole security story is that the callback is
 * only a trigger and the answer comes from our own call to the check endpoint, bound to OUR order id
 * and amount. The tests drive the real route, middleware and controller, and fake TonPays with one
 * routing closure whose answer is a property.
 */
class TonPaysFlowTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'tp_standard_key_1234567890';

    private const INVOICE = 'TP-ABC123XYZ0';

    private Nutgram $bot;

    /** What GET /invoices/check/{id} answers; null = TonPays is down. @var array<string,mixed>|null */
    private ?array $checkAnswer = null;

    private int $checkCalls = 0;

    private bool $refuseCreate = false;

    private bool $omitWebUrl = false;

    /** TonPays refuses this buyer_chat_id as the merchant's own Telegram id. */
    private ?int $merchantChatId = null;

    /** @var list<array<string,mixed>> every create body sent */
    private array $creates = [];

    /** @var list<string> */
    private array $checked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
        $this->checkAnswer = null;
        $this->checkCalls = 0;
        $this->refuseCreate = false;
        $this->omitWebUrl = false;
        $this->checked = [];

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, '/invoices/check/')) {
                $this->checkCalls++;
                $this->checked[] = $url;

                if (str_ends_with($url, 'TP-0000000000')) {
                    return ($request->header('X-API-Key')[0] ?? '') === self::KEY
                        ? Http::response(['detail' => 'not found'], 404)
                        : Http::response(['success' => false, 'error' => ['code' => 'INVALID_API_KEY']], 401);
                }

                return $this->checkAnswer === null ? Http::response('', 503) : Http::response($this->checkAnswer);
            }

            if (str_ends_with($url, '/invoices/create')) {
                $this->creates[] = $request->data();
                if ($this->merchantChatId !== null && (int) ($request['buyer_chat_id'] ?? 0) === $this->merchantChatId) {
                    return Http::response(['detail' => 'buyer_chat_id cannot be the merchant Telegram id'], 400);
                }
                if ((int) $request['amount'] < 20000) {
                    return Http::response(['detail' => 'Minimum invoice amount is 20,000 Toman'], 400);
                }
                if ($this->refuseCreate) {
                    return Http::response(['success' => false, 'error' => ['code' => 'INVALID_API_KEY', 'message' => 'Invalid API key']], 401);
                }

                return Http::response([
                    'invoice_id' => self::INVOICE, 'order_id' => (string) $request['order_id'],
                    'request_amount' => $request['amount'], 'final_amount' => $request['amount'] + 37,
                    'status' => 'pending', 'invoice_url' => 'https://t.me/TonPaysBot?start=inv_x',
                    'web_invoice_url' => isset($request['buyer_chat_id']) && ! $this->omitWebUrl ? 'https://tonpays.online/pay/abc' : null,
                    'callback_url' => $request['callback_url'] ?? null, 'card_number' => '6037000000000000', 'card_name' => 'X',
                ], 201);
            }

            if (str_ends_with($url, '/health')) {
                return Http::response(['status' => 'ok']);
            }

            return Http::response('', 404);
        });
    }

    /** @return array{Tenant, Order, Payment} */
    private function world(array $config = [], int $amount = 50000, bool $withInvoice = true): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme'.random_int(1, 99999), 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok'.random_int(1, 99999), 'bot_username' => 'acmebot',
            'branding' => ['admin_ids' => [900]],
            'payment_config' => ['tonpays' => array_merge(['api_key' => self::KEY], $config)],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'tonpays', 'amount' => $amount, 'currency' => 'IRT', 'status' => 'pending',
            'external_ref' => $withInvoice ? self::INVOICE : null,
        ]);

        return [$tenant, $order, $payment];
    }

    /** The unsigned callback exactly as TonPays documents it. */
    private function hook(Payment $payment, array $overrides = [])
    {
        $body = array_merge([
            'invoice_id' => self::INVOICE, 'order_id' => (string) $payment->id, 'request_amount' => 50000,
            'final_amount' => 50037, 'status' => 'completed', 'paid' => true,
        ], $overrides);

        return $this->call('POST', "/payments/callback/tonpays/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    }

    /** @return array<string,mixed> TonPays' check answer for a paid invoice of this payment. */
    private function completed(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'invoice_id' => self::INVOICE, 'order_id' => (string) $payment->id, 'request_amount' => 50000,
            'final_amount' => 50037, 'status' => 'completed', 'paid' => true,
        ], $overrides);
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_an_invoice_uses_the_payment_id_as_order_id_and_both_links(): void
    {
        [, , $payment] = $this->world(withInvoice: false);

        $invoice = app(TonPaysProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://t.me/TonPaysBot?start=inv_x', $invoice->payUrl);
        $this->assertSame(['🌐 پرداخت در مرورگر' => 'https://tonpays.online/pay/abc'], $invoice->links);
        $this->assertNotEmpty($invoice->notes, 'the exact final amount is shown to the buyer');
        $this->assertSame(self::INVOICE, $payment->fresh()->external_ref);
        $this->assertArrayNotHasKey('card_number', $payment->fresh()->payload['tonpays']);
        $this->assertLessThanOrEqual(20, strlen((string) $payment->id));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/invoices/create')
            && $r->header('X-API-Key') === [self::KEY]
            && $r['amount'] === 50000
            && $r['order_id'] === (string) $payment->id
            && $r['buyer_chat_id'] === 555);
    }

    public function test_a_shop_without_a_key_cannot_open_an_invoice(): void
    {
        [, , $payment] = $this->world(['api_key' => ''], withInvoice: false);

        $this->expectException(RuntimeException::class);
        app(TonPaysProvider::class)->createInvoice($payment->fresh());
    }

    public function test_a_refused_invoice_surfaces_the_reason(): void
    {
        $this->refuseCreate = true;
        [, , $payment] = $this->world(withInvoice: false);

        $this->expectExceptionMessage('Invalid API key');
        app(TonPaysProvider::class)->createInvoice($payment->fresh());
    }

    // ── Back: the unsigned callback ─────────────────────────────────────

    public function test_a_callback_the_check_endpoint_confirms_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment);

        $this->hook($payment)->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id]);
    }

    public function test_the_order_is_credited_for_the_request_amount_not_the_final_amount(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment, ['final_amount' => 50999]);

        $this->hook($payment)->assertOk();

        $this->assertSame(50000, (int) $payment->fresh()->amount);
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_a_forged_paid_callback_that_the_check_endpoint_denies_confirms_nothing(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment, ['paid' => false, 'status' => 'pending']);

        $this->hook($payment)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(1, $this->checkCalls, 'the body is a trigger: TonPays is asked');
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_the_stored_invoice_id_is_asked_about_never_the_one_in_the_body(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment, ['paid' => false, 'status' => 'pending']);

        // Body names another (genuinely paid) invoice: ignored without a round trip.
        $this->hook($payment, ['invoice_id' => 'TP-SOMEONEELSE'])->assertOk();

        $this->assertSame([], $this->checked);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_callback_naming_another_order_is_ignored(): void
    {
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment);

        $this->hook($payment, ['order_id' => '99999'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->checkCalls);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function lyingAnswers(): iterable
    {
        yield 'another invoice id' => [['invoice_id' => 'TP-SOMEONEELSE']];
        yield 'another order id' => [['order_id' => '424242']];
        yield 'null order id' => [['order_id' => null]];
        yield 'lower request amount' => [['request_amount' => 1000]];
        yield 'higher request amount' => [['request_amount' => 90000]];
        yield 'paid but status not completed' => [['status' => 'pending']];
        yield 'completed but paid false' => [['paid' => false]];
        yield 'paid as a string' => [['paid' => 'true']];
    }

    /**
     * @param  array<string,mixed>  $override
     */
    #[DataProvider('lyingAnswers')]
    public function test_a_check_answer_that_does_not_describe_this_sale_confirms_nothing(array $override): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment, $override);

        $this->hook($payment)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_replayed_callback_fulfils_once(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment);

        $this->hook($payment)->assertOk();
        $this->hook($payment)->assertOk();
        $this->hook($payment)->assertOk();

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(1, $this->checkCalls, 'a confirmed payment is answered from our own record');
    }

    public function test_an_unreachable_tonpays_leaves_the_payment_pending(): void
    {
        [, , $payment] = $this->world();
        $this->checkAnswer = null;

        $this->hook($payment)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_expired_invoice_is_reported_failed_but_not_closed(): void
    {
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment, ['paid' => false, 'status' => 'expired']);

        $result = app(TonPaysProvider::class)->verify($payment->fresh());

        $this->assertSame('failed', $result->status);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    // ── Polling ─────────────────────────────────────────────────────────

    public function test_polling_without_a_body_confirms_from_the_check_endpoint(): void
    {
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment);

        $result = app(TonPaysProvider::class)->verify($payment->fresh());

        $this->assertTrue($result->isConfirmed());
        $this->assertSame(50000, $result->paidAmount);
        $this->assertStringEndsWith('/invoices/check/'.self::INVOICE, $this->checked[0]);
    }

    public function test_a_payment_without_an_invoice_id_is_never_asked_about(): void
    {
        [, , $payment] = $this->world(withInvoice: false);
        $this->checkAnswer = $this->completed($payment);

        $this->assertFalse(app(TonPaysProvider::class)->verify($payment->fresh())->isConfirmed());
        $this->assertSame(0, $this->checkCalls);
    }

    // ── Availability ────────────────────────────────────────────────────

    // ── TonPays' own refusals, as production met them ──────────────────

    /** «Minimum invoice amount is 20,000 Toman»: not offered below it, and a tap makes no payment row. */
    public function test_an_order_under_twenty_thousand_is_not_offered_tonpays(): void
    {
        [$tenant, $order] = $this->world(amount: 5000, withInvoice: false);
        $tenant->update(['switches' => ['payment_tonpays' => true]]);
        $before = Payment::count();

        $keyboard = json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString("pay:{$order->id}:tonpays", $keyboard);
        // «تون‌پی رو وصل کردم ولی توی خرید نمیاره»: not a missing button but a disabled one that says why.
        $this->assertStringContainsString('درگاه تون‌پی — برای مبلغ ۲۰,۰۰۰ تومان به بالا', $keyboard);
        $this->assertStringContainsString('"disabled"', $keyboard);
        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:tonpays", from: 555);

        $this->assertStringContainsString('حداقل مبلغ پرداخت با درگاه تون‌پی', $out);
        $this->assertSame($before, Payment::count(), 'no pending payment row for a refused amount');
        $this->assertSame([], $this->creates, 'TonPays is not asked');

        [$tenant2, $order2] = $this->world(amount: TonPaysProvider::MIN_AMOUNT, withInvoice: false);
        $tenant2->update(['switches' => ['payment_tonpays' => true]]);
        $keyboard2 = json_encode(PaymentKeyboard::forOrder($tenant2->fresh(), $order2->id, 'menu:main'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString("pay:{$order2->id}:tonpays", $keyboard2);
        $this->assertStringNotContainsString('به بالا', $keyboard2, 'at the floor it is an ordinary button');
    }

    /** The disabled row is not a way to pay: a TonPays-only shop still points a small order at support. */
    public function test_a_shop_whose_only_rail_is_under_its_floor_still_offers_support(): void
    {
        [$tenant, $order] = $this->world(amount: 15000, withInvoice: false);
        $tenant->update(['switches' => ['payment_tonpays' => true, 'payment_card' => false, 'payment_wallet' => false, 'payment_stars' => false]]);

        $keyboard = json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('درگاه تون‌پی — برای مبلغ', $keyboard);
        $this->assertStringContainsString('روش پرداختی فعال نیست', $keyboard);
    }

    /**
     * «buyer_chat_id cannot be the merchant Telegram id» — the shop owner testing their own checkout.
     * The id is optional, so the invoice is asked for again without it instead of failing the sale.
     */
    public function test_the_merchants_own_telegram_id_is_dropped_and_the_invoice_still_made(): void
    {
        [, , $payment] = $this->world(withInvoice: false);
        $this->merchantChatId = (int) $payment->order->botUser->telegram_id;

        $invoice = app(TonPaysProvider::class)->createInvoice($payment->fresh());

        $this->assertNotNull($invoice->payUrl);
        $this->assertCount(2, $this->creates);
        $this->assertArrayHasKey('buyer_chat_id', $this->creates[0]);
        $this->assertArrayNotHasKey('buyer_chat_id', $this->creates[1]);
        $this->assertSame(self::INVOICE, $payment->fresh()->external_ref);
    }

    public function test_the_rail_is_off_by_default_and_offered_once_on(): void
    {
        [$tenant, $order] = $this->world();

        $this->assertFalse(PaymentRails::live($tenant, 'tonpays'));
        $this->assertStringNotContainsString("pay:{$order->id}:tonpays", json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:main')));

        $tenant->update(['switches' => ['payment_tonpays' => true]]);
        $this->assertTrue(PaymentRails::live($tenant->fresh(), 'tonpays'));
        $this->assertStringContainsString("pay:{$order->id}:tonpays", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));
    }

    public function test_a_switched_on_rail_without_a_key_is_not_offered(): void
    {
        [$tenant, $order] = $this->world(['api_key' => '']);
        $tenant->update(['switches' => ['payment_tonpays' => true]]);

        $this->assertStringNotContainsString("pay:{$order->id}:tonpays", json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main')));
    }

    // ── Settings ────────────────────────────────────────────────────────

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

    public function test_the_setup_wizard_stores_the_key_and_is_cancelable(): void
    {
        $tenant = Tenant::create(['slug' => 't1', 'name' => 'T', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T1', 'bot_username' => 't1', 'branding' => ['admin_ids' => [900]], 'payment_config' => []]);
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A', 'role' => 'admin']);

        $out = $this->tap($tenant, 'igstart:tonpays');
        $this->assertSame('igfield:tonpays:api_key:c', $admin->fresh()->meta['awaiting']);
        $this->assertStringContainsString('cancel', $out, 'every prompt carries a cancel button');

        $this->onScreen(IranGatewayScreen::class, 'saveField', Nutgram::fake(), $tenant, $admin, 'tonpays:api_key:c', self::KEY);

        $this->assertSame(self::KEY, $tenant->fresh()->payment_config['tonpays']['api_key']);
    }

    public function test_the_screen_masks_the_key_and_the_test_button_probes_it(): void
    {
        [$tenant] = $this->world();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A', 'role' => 'admin']);

        $out = $this->tap($tenant, 'admin:tonpays');
        $this->assertStringNotContainsString(self::KEY, $out);
        $this->assertStringContainsString('igset:tonpays:api_key', $out);

        $this->assertStringContainsString('کلید API پذیرفته شد', $this->tap($tenant, 'igtest:tonpays'));

        $tenant->update(['payment_config' => ['tonpays' => ['api_key' => 'wrong_key_1234567']]]);
        $this->assertStringContainsString('پذیرفته نشد', $this->tap($tenant->fresh(), 'igtest:tonpays'));
    }

    // ── Review hardening ────────────────────────────────────────────────

    public function test_no_web_invoice_url_means_no_second_button(): void
    {
        [, , $payment] = $this->world(withInvoice: false);
        $this->omitWebUrl = true;

        $invoice = app(TonPaysProvider::class)->createInvoice($payment->fresh());

        $this->assertSame([], $invoice->links);
        $this->assertNotSame('', $invoice->payUrl);
    }

    public function test_a_callback_body_that_is_not_json_still_asks_the_check_endpoint(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $this->checkAnswer = $this->completed($payment);

        $this->call('POST', "/payments/callback/tonpays/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'text/plain'], 'this is not json at all')->assertOk();

        $this->assertSame(1, $this->checkCalls);
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_numeric_ids_in_the_body_and_the_answer_are_compared_as_strings(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => '777001']);
        // TonPays (or a JSON encoder in between) sending the ids as numbers must not be refused.
        $this->checkAnswer = $this->completed($payment, ['invoice_id' => 777001, 'order_id' => $payment->id]);

        $this->hook($payment, ['invoice_id' => 777001, 'order_id' => $payment->id])->assertOk();

        $this->assertSame(1, $this->checkCalls);
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_a_numeric_id_of_another_invoice_is_still_ignored(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => '777001']);
        $this->checkAnswer = $this->completed($payment, ['invoice_id' => 777001]);

        $this->hook($payment, ['invoice_id' => 888002, 'order_id' => $payment->id])->assertOk();

        $this->assertSame(0, $this->checkCalls);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_the_invoice_text_sends_the_buyer_to_the_tonpays_bot_not_a_bank_page(): void
    {
        [$tenant, $order] = $this->world(withInvoice: false);
        $tenant->update(['switches' => ['payment_tonpays' => true]]);

        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:tonpays", from: 555);

        $this->assertStringContainsString('ربات تون‌پی', $out);
        $this->assertStringNotContainsString('به درگاه بانک بروید', $out);
    }
}
