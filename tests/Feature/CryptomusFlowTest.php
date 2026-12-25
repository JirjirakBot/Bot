<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\CryptomusProvider;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The Cryptomus round trip: invoice out, webhook back, order fulfilled.
 *
 * The rail's only runtime test was a single leftover — that a `paid` status carrying no amount does
 * not confirm. Everything else about it was covered at the settings screen: where the keys are
 * stored, that a shop cannot reach the server's account, what the health screen says. None of
 * that exercises the code that decides whether a customer gets their service.
 *
 * Cryptomus is the one crypto rail whose callback is not signed at all. What stands in for a
 * signature is that the body is thrown away: the webhook is a nudge, and the verdict comes from our
 * own authenticated POST to `/payment/info` about the uuid WE stored at invoice time. So the two
 * things worth pinning are that a forged body confirms nothing, and that the amount check is made
 * against the USDT figure stamped when the invoice was issued rather than today's exchange rate.
 *
 * Cryptomus itself is faked. Whether it still returns these field names is not something a suite
 * can answer.
 */
class CryptomusFlowTest extends TestCase
{
    use RefreshDatabase;

    private const MERCHANT = 'merchant-abc-123';

    private const API_KEY = 'api-key-abc-1234567890';

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_an_invoice_is_created_against_the_shops_own_merchant_account(): void
    {
        Http::fake(['*' => Http::response(['result' => ['uuid' => 'uuid-1', 'url' => 'https://pay.cryptomus.com/pay/uuid-1']])]);
        [, , $payment] = $this->world();

        $invoice = app(CryptomusProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://pay.cryptomus.com/pay/uuid-1', $invoice->payUrl);
        $this->assertSame('USDT', $invoice->currency);
        Http::assertSent(fn ($r) => $r->hasHeader('merchant', self::MERCHANT)
            && str_starts_with($r->url(), 'https://api.cryptomus.com/v1/payment'));
    }

    /**
     * Cryptomus' signing rule, written out here rather than reused from the provider: a test that
     * signed with the code under test would pass just as happily if both sides were wrong.
     */
    public function test_the_request_is_signed_the_way_cryptomus_signs_it(): void
    {
        Http::fake(['*' => Http::response(['result' => ['uuid' => 'uuid-1', 'url' => 'https://x/pay']])]);
        [, , $payment] = $this->world();

        app(CryptomusProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(function ($r) {
            $expected = md5(base64_encode(json_encode(
                $r->data(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )).self::API_KEY);

            return $r->header('sign')[0] === $expected;
        });
    }

    public function test_the_uuid_cryptomus_issues_is_stored_on_the_payment(): void
    {
        Http::fake(['*' => Http::response(['result' => ['uuid' => 'uuid-1', 'url' => 'https://x/pay']])]);
        [, , $payment] = $this->world();

        app(CryptomusProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('uuid-1', $payment->fresh()->external_ref);
    }

    /**
     * The invoice is priced in USDT at the shop's own rate, and the rate itself is kept — without it
     * the accounting layer cannot tell «the coin moved» from «we sold more».
     */
    public function test_the_price_is_converted_at_the_shops_own_rate_and_the_rate_is_kept(): void
    {
        Http::fake(['*' => Http::response(['result' => ['uuid' => 'uuid-1', 'url' => 'https://x/pay']])]);
        [, , $payment] = $this->world(amount: 600000);

        app(CryptomusProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(fn ($r) => ($r->data()['amount'] ?? null) === '10.00' && ($r->data()['currency'] ?? null) === 'USDT');
        $fresh = $payment->fresh();
        $this->assertSame(10.0, (float) $fresh->foreign_amount);
        $this->assertSame('USDT', $fresh->foreign_currency);
        $this->assertSame(60000, (int) $fresh->fx_rate);
    }

    /**
     * Half a credential is no credential. The refusal is what keeps this rail paying into the shop's
     * own account and nowhere else — there is deliberately no fallback to a server-wide key.
     */
    public function test_a_shop_with_only_half_its_credentials_cannot_invoice(): void
    {
        Http::fake();

        foreach ([
            ['cryptomus_merchant_id' => self::MERCHANT],
            ['cryptomus_api_key' => self::API_KEY],
            [],
        ] as $half) {
            [, , $payment] = $this->world(crypto: $half + ['usdt_irt_rate' => '60000']);

            try {
                app(CryptomusProvider::class)->createInvoice($payment->fresh());
                $this->fail('an unconfigured shop must not be able to take a crypto payment');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not configured', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_refused_invoice_surfaces_the_reason_instead_of_a_broken_button(): void
    {
        Http::fake(['*' => Http::response(['message' => 'The amount must be at least 1.'], 422)]);
        [, , $payment] = $this->world();

        $this->expectExceptionMessage('The amount must be at least 1.');
        app(CryptomusProvider::class)->createInvoice($payment->fresh());
    }

    // ── Back: the webhook ───────────────────────────────────────────────

    public function test_a_paid_invoice_confirms_the_payment_and_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->invoiced();
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id,
        ]);
    }

    public function test_the_buyer_is_told_their_payment_landed(): void
    {
        Queue::fake();
        [, , $payment] = $this->invoiced();
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1']);

        $this->assertNotEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت شما تأیید شد')));
    }

    /**
     * The whole security model of this rail: the body is a nudge, not a statement. A POST claiming
     * `paid` at a public URL with a sequential payment id on it must decide nothing.
     */
    public function test_a_forged_paid_webhook_confirms_nothing(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('check');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1', 'merchant_amount' => '10.00'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** And it asks about OUR uuid, not the one the caller put in the body. */
    public function test_the_lookup_is_about_the_invoice_we_issued(): void
    {
        Queue::fake();
        [, , $payment] = $this->invoiced();
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'somebody-elses-uuid']);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/payment/info') && ($r->data()['uuid'] ?? null) === 'uuid-1');
    }

    /** «paid» on an invoice smaller than the one we issued is not our sale. */
    public function test_an_underpayment_is_not_a_paid_order(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid', invoiceAmount: '9.50');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    /**
     * What reaches the merchant is after Cryptomus' commission and in the coin the customer chose, so
     * it is never the USDT price. Judged on it, a fully paid invoice stayed pending until the purge.
     */
    public function test_a_paid_invoice_settles_whatever_coin_paid_it_and_whatever_the_commission(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    /** An invoice in another currency than the USDT one we issued is not judged on its number. */
    public function test_an_invoice_in_another_currency_is_not_confirmed(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid', currency: 'TRX');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    /** A rounding-sized shortfall is within tolerance — it is not a customer who underpaid. */
    public function test_a_payment_a_hundredth_short_still_settles(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid', invoiceAmount: '9.99');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1']);

        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_an_overpayment_is_still_a_sale(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid_over', invoiceAmount: '10.00');

        $this->webhook($payment, ['status' => 'paid_over', 'uuid' => 'uuid-1']);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    /** The final «paid short»: the coins are in the shop's balance, so their share belongs in the customer's wallet. */
    public function test_a_short_payment_goes_to_the_wallet_once(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $info = fn (string $status, string $sent) => Http::response(['result' => ['uuid' => 'uuid-1', 'payment_status' => $status, 'amount' => '10.00',
            'currency' => 'USDT', 'payer_currency' => 'BTC', 'payer_amount' => '0.00020000', 'payment_amount' => $sent]]);
        Http::fake(['*' => Http::sequence()->pushResponse($info('wrong_amount', '0.00010000'))->pushResponse($info('wrong_amount', '0.00010000'))]);

        $this->webhook($payment, ['status' => 'wrong_amount', 'uuid' => 'uuid-1'])->assertOk();
        $this->webhook($payment, ['status' => 'wrong_amount', 'uuid' => 'uuid-1'])->assertOk();
        $this->assertSame(300_000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_excess_goes_to_the_wallet_once(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        Http::fake(['*' => Http::response(['result' => ['uuid' => 'uuid-1', 'payment_status' => 'paid_over', 'amount' => '10.00',
            'currency' => 'USDT', 'payer_currency' => 'BTC', 'payer_amount' => '0.00020000', 'payment_amount' => '0.00030000']])]);

        $this->webhook($payment, ['status' => 'paid_over', 'uuid' => 'uuid-1'])->assertOk();
        $this->webhook($payment, ['status' => 'paid_over', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertEqualsWithDelta(300_000, (int) $order->botUser->fresh()->wallet_balance, 1);
    }

    public function test_the_connection_test_tells_a_refused_key_from_a_good_one(): void
    {
        [$tenant] = $this->world();
        Http::fake(['*' => Http::sequence()->push(['message' => 'Invalid Sign'], 401)->push(['state' => 1], 422)->push('', 503)]);
        $health = fn () => app(CryptomusProvider::class)->health($tenant);

        $this->assertFalse($health()['ok']);
        $this->assertTrue($health()['ok'], '«no such invoice» is an answer to an accepted key');
        $this->assertNull($health()['key'], 'a 503 says nothing about the key');
    }

    /**
     * The invoice is checked against the USDT figure stamped when it was issued. Re-pricing at
     * today's rate is how a market move after createInvoice makes a fully-paid invoice look short —
     * or an underpayment look covered.
     */
    public function test_the_invoice_is_judged_at_the_rate_it_was_struck_at(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->invoiced();
        // Tether doubles against the Toman after the customer has been given their address.
        $tenant->update(['payment_config' => ['crypto' => [
            'cryptomus_merchant_id' => self::MERCHANT, 'cryptomus_api_key' => self::API_KEY,
            'usdt_irt_rate' => '120000',
        ]]]);
        $this->infoSays('paid', invoiceAmount: '10.00');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1']);

        $this->assertSame('paid', $order->fresh()->status, 'they paid what they were asked for');
    }

    /** A payment that was never priced cannot be judged, so it is never confirmed on a label alone. */
    public function test_a_payment_with_no_recorded_price_is_never_confirmed(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $payment->update(['foreign_amount' => null]);
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_invoice_still_waiting_on_the_chain_is_not_confirmed(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('confirm_check');

        $this->webhook($payment, ['status' => 'confirm_check', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame([], $this->sentTexts(), 'nothing is said about a payment still in flight');
    }

    /** @param  string  $status  one of Cryptomus' terminal refusals */
    #[DataProvider('deadStatuses')]
    public function test_a_dead_invoice_tells_the_buyer_and_leaves_the_order_open(string $status): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays($status);

        $this->webhook($payment, ['status' => $status, 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status, 'left open so a late confirmation can still land');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNotEmpty(
            array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت آنلاین تکمیل نشد')),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function deadStatuses(): iterable
    {
        yield 'cancelled' => ['cancel'];
        yield 'failed' => ['fail'];
        yield 'wrong amount' => ['wrong_amount'];
    }

    public function test_a_retried_webhook_fulfils_once(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        $this->infoSays('paid');

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1']);
        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1']);

        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(
            1,
            AuditLog::where('action', 'payment.approved')->where('subject_id', $payment->id)->count(),
        );
    }

    /** Cryptomus re-sends until it gets a 200, so a replay must not cost another round trip. */
    public function test_a_settled_payment_is_not_asked_about_again(): void
    {
        Http::fake();
        [, , $payment] = $this->invoiced();
        $payment->update(['status' => 'confirmed']);

        $result = app(CryptomusProvider::class)->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        Http::assertNothingSent();
    }

    /** A crypto webhook must not be able to drive a card payment awaiting a human's approval. */
    public function test_a_webhook_cannot_be_pushed_through_another_rails_verifier(): void
    {
        Http::fake();
        [, , $payment] = $this->invoiced();
        $payment->update(['rail' => 'card']);

        $this->postJson("/payments/callback/crypto/{$payment->id}", ['status' => 'paid'])->assertNotFound();

        Http::assertNothingSent();
    }

    /**
     * A webhook must ALWAYS get a 2xx, network outage included.
     *
     * verify() is called outside PaymentCallbackController's try/catch, so an unguarded outbound
     * call here answered Cryptomus with a 500 — and Cryptomus retries until it gets a 2xx, each
     * retry spending the payment's own rate-limit budget until the genuine delivery is answered 429.
     * The honest verdict for «we could not reach them» is «we do not know», not a crash.
     */
    public function test_an_unreachable_cryptomus_still_answers_the_webhook(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->invoiced();
        Http::fake(fn () => throw new ConnectionException('cURL error 7: connection refused'));

        $this->webhook($payment, ['status' => 'paid', 'uuid' => 'uuid-1'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Cryptomus' answer to «what really happened to this invoice?». */
    /**
     * Shaped like Cryptomus' own example: `amount`/`currency` are the invoice, while `payment_amount`
     * and `merchant_amount` are in the coin the customer paid with, the latter after commission.
     */
    private function infoSays(string $status, string $invoiceAmount = '10.00', string $currency = 'USDT'): void
    {
        Http::fake(['*' => Http::response(['result' => [
            'uuid' => 'uuid-1',
            'payment_status' => $status,
            'amount' => $invoiceAmount,
            'currency' => $currency,
            'payer_currency' => 'BTC',
            'payment_amount' => '0.00016000',
            'merchant_amount' => '0.00015680',
        ]])]);
    }

    private function webhook(Payment $payment, array $body)
    {
        return $this->postJson("/payments/callback/crypto/{$payment->id}", $body);
    }

    /** @return list<string> */
    private function sentTexts(): array
    {
        $texts = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $texts[] = (string) (is_array($body) ? ($body['text'] ?? '') : '');
        }

        return $texts;
    }

    /**
     * A shop whose invoice has already been issued: uuid stored, USDT figure and rate stamped.
     *
     * @return array{Tenant, Order, Payment}
     */
    private function invoiced(): array
    {
        [$tenant, $order, $payment] = $this->world();
        $payment->update(['external_ref' => 'uuid-1']);
        $payment->recordForeignPrice(10.0, 'USDT', 60000);

        return [$tenant, $order, $payment->fresh()];
    }

    /** @return array{Tenant, Order, Payment} */
    private function world(array $crypto = [], int $amount = 600000): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme'.bin2hex(random_bytes(3)), 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'bot_token' => 'tok'.bin2hex(random_bytes(3)),
            'bot_username' => 'acmebot',
            'payment_config' => ['crypto' => $crypto ?: [
                'cryptomus_merchant_id' => self::MERCHANT,
                'cryptomus_api_key' => self::API_KEY,
                'usdt_irt_rate' => '60000',
            ]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'crypto', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $order, $payment];
    }
}
