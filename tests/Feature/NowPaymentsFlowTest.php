<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Data\PaymentResult;
use App\Payments\Providers\NowPaymentsProvider;
use App\Services\PaymentReviewService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The whole NowPayments round trip: invoice out, signed IPN back, order fulfilled.
 *
 * Every other test of this rail stops at the edge of our own process — it fakes the HTTP layer and
 * asserts we read the reply correctly. That leaves the half that actually decides whether a customer
 * gets their service untested: the IPN arrives at a PUBLIC, unauthenticated URL with sequential
 * payment ids on it, and the only thing separating «NowPayments says this is paid» from «anybody
 * says this is paid» is an HMAC-SHA512 over the recursively key-sorted body.
 *
 * So the signature here is computed the way NowPayments computes it — independently of the code
 * under test — and the request goes through the real route, the real middleware and the real
 * controller. What is NOT covered, and cannot be from a test suite, is NowPayments' own behaviour:
 * that its sandbox signs exactly this way and sends exactly these fields. That needs a sandbox key
 * and one real invoice, which is what the 🩺 تست اتصال button and the sandbox toggle exist for.
 */
class NowPaymentsFlowTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    private const IPN_SECRET = 'ipn-secret-value-1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    /** @return array{Tenant, Order, Payment} */
    private function world(array $nowpay = [], int $amount = 600000): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => ['nowpay' => array_merge([
                'api_key' => 'ABCDEF-1234567890-GHIJKL',
                'ipn_secret' => self::IPN_SECRET,
                'usd_irt_rate' => '60000',
            ], $nowpay)],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'nowpay', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $order, $payment];
    }

    /**
     * NowPayments' own signing rule, written out here rather than reused from the provider.
     *
     * A test that signed with the provider's helper would pass just as happily if BOTH sides sorted
     * the wrong way — it would be checking that the code agrees with itself, which is the one thing
     * never in doubt.
     */
    private function sign(array $body): string
    {
        $sorted = $body;
        $this->deepKsort($sorted);

        return hash_hmac(
            'sha512',
            json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            self::IPN_SECRET,
        );
    }

    private function deepKsort(array &$array): void
    {
        ksort($array);
        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->deepKsort($value);
            }
        }
    }

    /** @return array<string,mixed> a paid IPN for this payment, in NowPayments' field shape. */
    private function ipn(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'payment_id' => 5745459419,
            'parent_payment_id' => null,
            'invoice_id' => 4942043325,
            'payment_status' => 'finished',
            'pay_address' => 'TSyPz9dxfsPWmA3fVvzD3nvVXf9tRZDbnB',
            'price_amount' => 10.0,
            'price_currency' => 'usd',
            'pay_amount' => 10.02,
            'actually_paid' => 10.02,
            'pay_currency' => 'usdttrc20',
            'order_id' => (string) $payment->id,
            'order_description' => 'Order '.$payment->order_id,
            'purchase_id' => '4944531347',
            'outcome_amount' => 9.9,
            'outcome_currency' => 'usdttrc20',
        ], $overrides);
    }

    private function postIpn(Payment $payment, array $body, ?string $signature = null)
    {
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->call(
            'POST',
            "/payments/callback/nowpay/{$payment->id}",
            [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_NOWPAYMENTS_SIG' => $signature ?? $this->sign($body)],
            $raw,
        );
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_an_invoice_is_created_against_the_shops_own_key(): void
    {
        Http::fake(['*' => Http::response(['id' => '4942043325', 'invoice_url' => 'https://nowpayments.io/payment/?iid=4942043325'])]);
        [$tenant, , $payment] = $this->world();

        $invoice = app(NowPaymentsProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://nowpayments.io/payment/?iid=4942043325', $invoice->payUrl);
        $this->assertSame('4942043325', $payment->fresh()->external_ref);
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'ABCDEF-1234567890-GHIJKL')
            && str_starts_with($r->url(), NowPaymentsProvider::LIVE_BASE));
    }

    public function test_a_sandbox_shop_invoices_against_the_sandbox(): void
    {
        // The reason the toggle exists: a seller cannot rehearse a crypto rail with a small real
        // payment. If this flag did not move the invoice host too, «حالت تست» would be a label on a
        // screen and the invoice would still be real money on a real chain.
        Http::fake(['*' => Http::response(['id' => '1', 'invoice_url' => 'https://sandbox.example/pay'])]);
        [$tenant, $order, $payment] = $this->world(['sandbox' => true]);

        try {
            app(NowPaymentsProvider::class)->createInvoice($payment->fresh());
            $this->fail('a customer was sold for play money');
        } catch (RuntimeException) {
            Http::assertNothingSent();
        }

        $tenant->update(['branding' => ['admin_ids' => [(int) $order->botUser->telegram_id]]]);
        app(NowPaymentsProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(fn ($r) => str_starts_with($r->url(), NowPaymentsProvider::SANDBOX_BASE));
    }

    public function test_the_price_is_converted_at_the_shops_own_rate(): void
    {
        Http::fake(['*' => Http::response(['id' => '1', 'invoice_url' => 'https://x/pay'])]);
        [, , $payment] = $this->world(['usd_irt_rate' => '60000'], amount: 600000);

        app(NowPaymentsProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(fn ($r) => (float) ($r->data()['price_amount'] ?? 0) === 10.0);
    }

    public function test_a_refused_invoice_surfaces_the_reason_instead_of_a_broken_button(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid API key'], 403)]);
        [, , $payment] = $this->world();

        $this->expectExceptionMessage('Invalid API key');
        app(NowPaymentsProvider::class)->createInvoice($payment->fresh());
    }

    // ── Back: the IPN ───────────────────────────────────────────────────

    public function test_a_signed_paid_ipn_confirms_the_payment_and_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment))->assertOk();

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
        [, , $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment));

        $texts = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $body = TelegramRequests::decode($r['request']);
                $texts[] = (string) ($body['text'] ?? '');
            }
        }

        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'پرداخت شما تأیید شد')));
    }

    public function test_an_unsigned_claim_of_payment_confirms_nothing(): void
    {
        // The endpoint is public and the ids are sequential. Without the signature check this POST
        // is a way to give yourself a service for free.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment), signature: 'not-a-signature');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_signed_ipn_for_another_invoice_confirms_nothing(): void
    {
        // A valid HMAC authenticates NowPayments, not this payment. Replaying a cheap invoice's
        // signed body at an expensive payment id on the same shop used to confirm the expensive one.
        Queue::fake();
        [$tenant, , $cheap] = $this->world(amount: 60000);
        $user = BotUser::where('tenant_id', $tenant->id)->firstOrFail();
        $expensiveOrder = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 600000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $expensive = $expensiveOrder->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'nowpay', 'amount' => 600000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        $this->postIpn($expensive, $this->ipn($cheap));

        $this->assertSame('pending', $expensive->fresh()->status);
        $this->assertSame('pending', $expensiveOrder->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_body_edited_after_signing_confirms_nothing(): void
    {
        // The realistic attack on a webhook that is signed but whose body is replayable: take a
        // genuine IPN and point it at somebody else's payment.
        Queue::fake();
        [, , $victim] = $this->world();
        $genuine = $this->ipn($victim);
        $signature = $this->sign($genuine);

        $tampered = $this->ipn($victim, ['actually_paid' => 999.0]);

        $this->postIpn($victim, $tampered, signature: $signature);

        $this->assertSame('pending', $victim->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_signature_made_with_the_wrong_secret_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $body = $this->ipn($payment);
        $wrong = hash_hmac('sha512', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'somebody-elses-secret');

        $this->postIpn($payment, $body, signature: $wrong);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_underpayment_is_not_a_paid_order_but_lands_in_the_wallet(): void
    {
        // $4 of a $10.02 invoice: the order is not paid, but the money arrived and is the
        // customer's — it goes to the wallet, in proportion to the invoice's Toman price.
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment, ['actually_paid' => 4.0, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame((int) floor(600000 * 4.0 / 10.02), (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame(1, AuditLog::where('tenant_id', $tenant->id)->where('action', 'payment.underpaid_to_wallet')->count());
    }

    public function test_a_partially_paid_notice_credits_the_wallet_once_however_often_it_is_replayed(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $body = $this->ipn($payment, ['payment_status' => 'partially_paid', 'actually_paid' => 5.01, 'pay_amount' => 10.02]);

        $this->postIpn($payment, $body)->assertOk();
        $this->postIpn($payment, $body)->assertOk();
        $this->postIpn($payment, $body)->assertOk();

        $this->assertSame(300000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame(1, $order->botUser->walletTransactions()->count());
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_the_rest_sent_later_on_the_same_payment_credits_only_the_difference_and_never_fulfils(): void
    {
        // Half first (to the wallet), then the rest: the order must not now be fulfilled on top —
        // the first half already sits in the wallet, so it would be paid for twice over.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment, ['payment_status' => 'partially_paid', 'actually_paid' => 5.01, 'pay_amount' => 10.02]))->assertOk();
        $this->postIpn($payment, $this->ipn($payment, ['payment_status' => 'finished', 'actually_paid' => 10.02, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame(600000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame(2, $order->botUser->walletTransactions()->count());
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** @return list<string> every text the bot sent so far */
    private function sentTexts(): array
    {
        $texts = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $texts[] = (string) (TelegramRequests::decode($r['request'])['text'] ?? '');
            }
        }

        return $texts;
    }

    public function test_an_underpayment_arriving_after_the_order_was_paid_from_the_wallet_still_reaches_the_wallet(): void
    {
        // The customer paid the order from the wallet while the crypto was still on its way, which
        // marks this payment failed. The crypto that then arrives is still the customer's.
        Queue::fake();
        [, $order, $payment] = $this->world();
        $order->update(['status' => 'paid']);
        $payment->update(['status' => 'failed']);

        $this->postIpn($payment, $this->ipn($payment, ['payment_status' => 'partially_paid', 'actually_paid' => 5.01, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame(300000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertNotEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پیش‌تر به روش دیگری پرداخت شده بود')));
    }

    public function test_an_underpayment_on_a_confirmed_payment_credits_nothing(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['status' => 'confirmed']);

        $this->postIpn($payment, $this->ipn($payment, ['payment_status' => 'partially_paid', 'actually_paid' => 5.01, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame(0, (int) $order->botUser->fresh()->wallet_balance);
    }

    public function test_an_underpaid_order_tells_the_customer_to_buy_again_from_the_wallet(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment, ['actually_paid' => 4.0, 'pay_amount' => 10.02]))->assertOk();

        $texts = $this->sentTexts();
        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'این سفارش پرداخت‌شده حساب نمی‌شود')));
        $this->assertEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'باقی مبلغ')));
    }

    public function test_a_wallet_charge_paid_short_says_what_was_added(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $order->update(['type' => 'topup', 'meta' => ['wallet_topup' => true]]);

        $this->postIpn($payment, $this->ipn($payment, ['actually_paid' => 5.01, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame(300000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertNotEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'همان مبلغی که رسید به کیف پولتان اضافه شد')));
    }

    public function test_a_full_payment_read_while_a_partial_notice_was_being_credited_adds_only_the_difference(): void
    {
        // Two notices for the same payment, in flight together: the partial one is credited to the
        // wallet between this one being read (as paid in full) and being applied. The order must not
        // be fulfilled, and the half already in the wallet must not be credited a second time.
        Queue::fake();
        [, $order, $payment] = $this->world();
        $this->app->bind(NowPaymentsProvider::class, fn () => new class extends NowPaymentsProvider
        {
            public function verify(Payment $payment): PaymentResult
            {
                $verdict = parent::verify($payment);
                app(PaymentReviewService::class)->creditUnderpayment($payment, 'nowpay', '5745459419', 300000);

                return $verdict;
            }
        });

        $this->postIpn($payment, $this->ipn($payment, ['actually_paid' => 10.02, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame(600000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame(2, $order->botUser->walletTransactions()->count());
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_an_overpayment_fulfils_the_order_and_puts_the_extra_in_the_wallet_once(): void
    {
        // $20.04 on a $10.02 invoice: the order is done, and the other half is the customer's.
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $body = $this->ipn($payment, ['actually_paid' => 20.04, 'pay_amount' => 10.02]);

        $this->postIpn($payment, $body)->assertOk();
        $this->postIpn($payment, $body)->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(600000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertSame(1, AuditLog::where('tenant_id', $tenant->id)->where('action', 'payment.overpaid_to_wallet')->count());
    }

    public function test_an_overpayment_of_rounding_dust_is_not_credited(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->postIpn($payment, $this->ipn($payment, ['actually_paid' => 10.0201, 'pay_amount' => 10.02]))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(0, (int) $order->botUser->fresh()->wallet_balance);
    }

    public function test_an_unsigned_partial_notice_credits_nothing(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $body = $this->ipn($payment, ['payment_status' => 'partially_paid', 'actually_paid' => 5.01]);

        $this->postIpn($payment, $body, signature: str_repeat('0', 128))->assertOk();

        $this->assertSame(0, (int) $order->botUser->fresh()->wallet_balance);
    }

    public function test_a_payment_still_waiting_on_the_chain_is_not_confirmed(): void
    {
        // NowPayments sends an IPN at every state change, not only the last one. «waiting» and
        // «confirming» are the normal majority of them.
        Queue::fake();
        [, , $payment] = $this->world();

        foreach (['waiting', 'confirming', 'sending'] as $status) {
            $this->postIpn($payment, $this->ipn($payment, ['payment_status' => $status]))->assertOk();
            $this->assertSame('pending', $payment->fresh()->status, "«{$status}» must not confirm");
        }

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_retried_ipn_fulfils_once(): void
    {
        // NowPayments retries until it gets a 2xx, so a repeat is routine rather than an attack.
        Queue::fake();
        [$tenant, , $payment] = $this->world();
        $body = $this->ipn($payment);

        $this->postIpn($payment, $body)->assertOk();
        $this->postIpn($payment, $body)->assertOk();
        $this->postIpn($payment, $body)->assertOk();

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(
            1,
            AuditLog::where('tenant_id', $tenant->id)->where('action', 'payment.approved')->count(),
        );
    }

    public function test_an_ipn_cannot_be_pushed_through_another_rails_verifier(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();

        $this->call('POST', "/payments/callback/crypto/{$payment->id}", [], [], [],
            ['CONTENT_TYPE' => 'application/json'], json_encode($this->ipn($payment)))->assertNotFound();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_shop_with_no_ipn_secret_confirms_nothing(): void
    {
        // Without a secret there is nothing to verify against, and «no signature required» on a
        // public endpoint is the same as no endpoint security at all.
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);

        $this->postIpn($payment, $this->ipn($payment), signature: 'anything');

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── API key only, no IPN secret ─────────────────────────────────────

    /**
     * The shape Mirzabot and wizwiz ship: one field, the API key, and no IPN secret anywhere.
     *
     * NowPayments does not require a secret to issue invoices, so a second mandatory field reads to
     * a seller as this bot being awkward. It is not awkwardness — the callback is a public URL with
     * sequential ids on it — but the way out is to stop needing to trust the body rather than to
     * demand a secret. The webhook becomes a nudge; the answer is fetched over our own
     * authenticated call, where the attacker controls nothing.
     *
     * @param  array<string,mixed>  $lookup  what NowPayments answers for GET /v1/payment/{id}
     */
    private function fakeLookup(array $lookup, int $status = 200): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), '/payment/')
            ? Http::response($lookup, $status)
            : Http::response(['id' => '4942043325', 'invoice_url' => 'https://x/pay']));
    }

    private function lookupBody(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'payment_id' => 5745459419,
            'payment_status' => 'finished',
            'pay_amount' => 10.02,
            'actually_paid' => 10.02,
            'order_id' => (string) $payment->id,
            'invoice_id' => '4942043325',
        ], $overrides);
    }

    public function test_a_shop_with_only_an_api_key_still_gets_its_orders_confirmed(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world(['ipn_secret' => '']);
        $payment->update(['external_ref' => '4942043325']);
        $this->fakeLookup($this->lookupBody($payment));

        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_the_body_is_a_hint_and_the_answer_comes_from_nowpayments(): void
    {
        // The body says finished; NowPayments says still waiting. The body loses.
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);
        $this->fakeLookup($this->lookupBody($payment, ['payment_status' => 'waiting']));

        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_somebody_elses_paid_payment_cannot_confirm_this_order(): void
    {
        // The attack this path has to survive: pay a one-dollar invoice of your own, then post its
        // id at somebody else's order. The lookup is genuine and fully paid — and describes a
        // different order, which is the only thing that matters.
        Queue::fake();
        [, $order, $payment] = $this->world(['ipn_secret' => '']);
        $this->fakeLookup($this->lookupBody($payment, ['order_id' => '999999']));

        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_reply_about_a_different_invoice_is_refused_too(): void
    {
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);
        $payment->update(['external_ref' => '4942043325']);
        $this->fakeLookup($this->lookupBody($payment, ['invoice_id' => '1111111111']));

        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_underpayment_is_refused_on_this_route_as_well(): void
    {
        // The two routes must not drift into disagreeing about what «paid» means — a hole that
        // opened only for shops which configured the rail one particular way would be the worst
        // kind, because nobody would look for it.
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);
        $this->fakeLookup($this->lookupBody($payment, ['actually_paid' => 3.0]));

        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame((int) floor(600000 * 3.0 / 10.02), (int) $payment->order->botUser->fresh()->wallet_balance);
    }

    public function test_a_payment_id_that_is_not_a_number_is_never_put_in_a_url(): void
    {
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);
        $this->fakeLookup($this->lookupBody($payment));

        $this->postIpn($payment, $this->ipn($payment, ['payment_id' => '../../balance']), signature: '')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_an_unreadable_lookup_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world(['ipn_secret' => '']);
        $this->fakeLookup([], status: 502);

        // …and asks for the notice again: a finished payment sends it once, and a 200 threw it away.
        $this->postIpn($payment, $this->ipn($payment), signature: '')->assertStatus(503);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_shop_with_a_secret_is_not_sent_on_a_round_trip(): void
    {
        // The signature path is still the preferred one: it costs no extra call, which is the only
        // reason to type the second field at all.
        Queue::fake();
        [, , $payment] = $this->world();
        Http::fake(fn () => Http::response(['payment_status' => 'finished'], 200));

        $this->postIpn($payment, $this->ipn($payment))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    /** A mistyped or rotated secret used to leave every payment «pending» with the money taken: our own key asks instead. */
    public function test_a_paid_notice_whose_signature_does_not_match_is_settled_by_asking(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['external_ref' => '4942043325']);
        $this->fakeLookup($this->lookupBody($payment));

        $this->postIpn($payment, $this->ipn($payment), signature: str_repeat('0', 128))->assertOk();

        $this->assertSame('paid', $order->fresh()->status);
    }

    /** Coins sent again to a paid invoice arrive under a child payment; they are the customer's. */
    public function test_a_later_deposit_to_a_paid_invoice_goes_to_the_wallet_once(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['external_ref' => '4942043325']);
        $payment->recordForeignPrice(10.0, 'USD', 60000);
        $this->postIpn($payment, $this->ipn($payment))->assertOk();

        $child = ['payment_id' => 5745459500, 'parent_payment_id' => 5745459419, 'price_amount' => 10.0, 'price_currency' => 'usd', 'pay_amount' => 10.02, 'actually_paid' => 5.01];
        $this->fakeLookup($this->lookupBody($payment, $child));
        $this->postIpn($payment, $this->ipn($payment, $child))->assertOk();
        $this->postIpn($payment, $this->ipn($payment, $child))->assertOk();

        $this->assertEqualsWithDelta(300_000, (int) $order->botUser->fresh()->wallet_balance, 1);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }
}
