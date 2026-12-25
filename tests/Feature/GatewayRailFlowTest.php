<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\GatewayProvider;
use App\Support\PublicUrl;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Payment\Facade\Payment as Gateway;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * The Iranian gateway rail (shetabit/multipay) — invoice out, customer back, order settled.
 *
 * This is very likely the busiest rail an Iranian shop has, and until now the only thing tested
 * about it was a reflection over a constant: that each driver's credential is written to the key
 * that driver reads. Useful, and it says nothing about what happens when the customer comes back.
 *
 * Everything the rail actually decides lives in verify(), and every one of its answers is acted on
 * by somebody: `confirmed` provisions a service, `failed` tells the buyer their payment did not go
 * through, `pending` says nothing at all. Getting the middle one wrong closes a real payment;
 * getting the last one wrong strands one. None of that had a test.
 *
 * shetabit is stood in for rather than called: it talks to a bank over the network, and the thing
 * under test is our reading of what it replies. What is NOT covered here — and cannot be from a
 * suite — is whether zarinpal itself still returns what this fake returns.
 */
class GatewayRailFlowTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    private FakeShetabitGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();

        $this->gateway = new FakeShetabitGateway;
        Gateway::swap($this->gateway);
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_the_invoice_is_purchased_against_the_shops_own_driver_and_credential(): void
    {
        [, , $payment] = $this->world(['driver' => 'zibal', 'merchant_id' => 'zibal-merchant-77']);
        $this->gateway->issue = 'A-77';
        $this->gateway->payWith = new RedirectionForm('https://gateway.zibal.ir/start/A-77', [], 'GET');

        $invoice = app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('zibal', $this->gateway->driver);
        $this->assertSame('zibal-merchant-77', $this->gateway->config['merchantId'] ?? null);
        $this->assertSame('T', $this->gateway->config['currency'] ?? null, 'amounts are Toman, not Rial');
        $this->assertSame(600000, $this->gateway->amount);
        $this->assertSame('https://gateway.zibal.ir/start/A-77', $invoice->payUrl);
    }

    /** The bank is told where to send the buyer, and it has to be an address the internet can reach. */
    public function test_the_gateway_is_given_the_public_callback_url(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com/']);
        [, , $payment] = $this->world();
        $this->gateway->payWith = new RedirectionForm('https://x/pay', [], 'GET');

        app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame(
            PublicUrl::paymentCallback('gateway', $payment->id),
            $this->gateway->callbackUrl,
        );
    }

    /**
     * Without the stored transaction id there is nothing to verify later, and verify() falls back
     * to refusing outright — so losing it here is losing the payment.
     */
    public function test_the_transaction_id_the_gateway_issues_is_stored_on_the_payment(): void
    {
        [, , $payment] = $this->world();
        $this->gateway->issue = 'A00000000000000000000000000123456789';
        $this->gateway->payWith = new RedirectionForm('https://x/pay', [], 'GET');

        app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('A00000000000000000000000000123456789', $payment->fresh()->external_ref);
    }

    /**
     * A driver that hands back a GET form with fields has to become ONE url — the bot puts it on an
     * inline button, and a button cannot submit a form.
     */
    public function test_a_get_form_with_fields_becomes_one_tappable_url(): void
    {
        [, , $payment] = $this->world();
        $this->gateway->payWith = new RedirectionForm(
            'https://gateway.example.ir/pay',
            ['Authority' => 'A-1', 'Status' => 'OK'],
            'GET',
        );

        $invoice = app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://gateway.example.ir/pay?Authority=A-1&Status=OK', $invoice->payUrl);
    }

    /** An action that already carries a query string keeps it, and the fields are appended. */
    public function test_fields_are_appended_to_an_action_that_already_has_a_query(): void
    {
        [, , $payment] = $this->world();
        $this->gateway->payWith = new RedirectionForm(
            'https://gateway.example.ir/pay?lang=fa',
            ['Authority' => 'A-1'],
            'GET',
        );

        $invoice = app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://gateway.example.ir/pay?lang=fa&Authority=A-1', $invoice->payUrl);
    }

    /** Each driver reads its credential off a different key; the map is what makes the rail work. */
    public function test_the_credential_lands_on_the_key_the_chosen_driver_reads(): void
    {
        [, , $payment] = $this->world(['driver' => 'aqayepardakht', 'merchant_id' => 'pin-value-9']);
        $this->gateway->payWith = new RedirectionForm('https://x/pay', [], 'GET');

        app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('pin-value-9', $this->gateway->config['pin'] ?? null);
        $this->assertArrayNotHasKey('merchantId', $this->gateway->config);
    }

    /** A shop that predates the driver picker has its merchant id under the old key. */
    public function test_a_shop_on_the_legacy_zarinpal_key_still_sells(): void
    {
        [, , $payment] = $this->world(legacy: ['zarinpal_merchant_id' => 'old-merchant-id']);
        $this->gateway->payWith = new RedirectionForm('https://x/pay', [], 'GET');

        app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('zarinpal', $this->gateway->driver, 'zarinpal is the default driver');
        $this->assertSame('old-merchant-id', $this->gateway->config['merchantId'] ?? null);
    }

    // ── Back: the verdict ───────────────────────────────────────────────

    /**
     * A gateway return page is one refresh away from being opened twice, and most drivers answer a
     * second verify with an error. Our own record is authoritative once it says confirmed.
     */
    public function test_a_confirmed_payment_is_not_asked_about_again(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['status' => 'confirmed', 'external_ref' => 'A-1']);

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        $this->assertSame(0, $this->gateway->verifies, 'no round trip for a payment we already settled');
    }

    /**
     * SECURITY. Nothing was ever purchased, so there is nothing to verify — and without this the
     * driver looks the transaction up by the Authority in the query string, which is a value the
     * caller of a public, unauthenticated endpoint chooses.
     */
    public function test_a_payment_that_never_reached_the_gateway_is_never_looked_up(): void
    {
        [, , $payment] = $this->world();

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('failed', $result->status);
        $this->assertSame(0, $this->gateway->verifies);
    }

    public function test_a_verified_payment_is_confirmed_with_the_banks_reference(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new Receipt('zarinpal', '900900900');

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        $this->assertSame('900900900', $result->externalRef, 'the bank reference, not our own authority');
        $this->assertSame(600000, $result->paidAmount);
        $this->assertSame('A-1', $this->gateway->transactionId, 'asked about the transaction we stored');
        $this->assertSame(600000, $this->gateway->amount);
    }

    /**
     * «Already verified» from the gateway while our own record is still pending means the money WAS
     * taken and we lost the first confirmation. Confirming is the recovery; calling it failed would
     * strand a buyer who paid.
     */
    public function test_a_payment_the_gateway_already_verified_is_recovered_rather_than_failed(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new PreviouslyVerifiedException('This transaction has already been verified.');

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        $this->assertSame('A-1', $result->externalRef);
        $this->assertArrayHasKey('recovered', $result->raw ?? []);
    }

    /** A cancelled or declined payment is an ordinary outcome, and it IS terminal. */
    public function test_a_declined_payment_is_failed_and_carries_the_reason(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new InvalidPaymentException('کاربر از انجام تراکنش منصرف شده است.');

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('failed', $result->status);
        $this->assertSame('کاربر از انجام تراکنش منصرف شده است.', $result->raw['reason'] ?? null);
    }

    /**
     * An unreachable bank is not a refusal. Closing the payment here would bury a real one that a
     * retry — or the reconciliation sweep — could still confirm.
     */
    public function test_an_unreachable_gateway_leaves_the_payment_pending(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new \RuntimeException('cURL error 28: Operation timed out');

        $result = app(GatewayProvider::class)->verify($payment->fresh());

        $this->assertSame('pending', $result->status);
        $this->assertSame('pending', $payment->fresh()->status, 'the row is untouched — verify() only answers');
    }

    /**
     * SECURITY. Aqayepardakht's driver verifies the `transid` POSTed to the callback, not the one we
     * stored — so another payment's transid, posted to this payment's callback, would be checked
     * in its place. Only our own is sent to the gateway.
     */
    public function test_aqayepardakht_never_verifies_a_transid_that_is_not_this_payments(): void
    {
        [, , $payment] = $this->world(['driver' => 'aqayepardakht']);
        $payment->update(['external_ref' => 'TX-OURS']);
        Http::fake(['panel.aqayepardakht.ir/*' => Http::response(['status' => 'success', 'code' => 1])]);
        $post = $_POST;

        try {
            $_POST = ['transid' => 'TX-OTHER', 'tracking_number' => 'TRK-1'];
            $forged = app(GatewayProvider::class)->verify($payment->fresh());

            $_POST = ['transid' => 'TX-OURS', 'tracking_number' => 'TRK-1'];
            $own = app(GatewayProvider::class)->verify($payment->fresh());
        } finally {
            $_POST = $post;
        }

        $this->assertSame('pending', $forged->status, 'another payment\'s transid confirms nothing and tells nobody anything');
        $this->assertSame('confirmed', $own->status);
        $this->assertSame('TRK-1', $own->externalRef);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['transid'] === 'TX-OURS' && (int) $r['amount'] === (int) $payment->amount);
    }

    /** The customer paid and closed the page: the sweep has no browser POST, and must still find the money. */
    public function test_aqayepardakht_is_confirmed_by_the_sweep_with_no_return_at_all(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world(['driver' => 'aqayepardakht']);
        $payment->update(['external_ref' => 'TX-OURS']);
        Payment::whereKey($payment->id)->toBase()->update(['created_at' => now()->subMinutes(20)]);
        Http::fake(['panel.aqayepardakht.ir/*' => Http::sequence()->push(['status' => 'error', 'code' => 0])->push(['status' => 'success', 'code' => 1])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertSame('pending', $payment->fresh()->status, 'not paid yet');

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    /** shetabit's PayPing driver lower-cases the answer and then reads `paymentCode` from it: no invoice was ever drawn. */
    public function test_a_payping_invoice_is_drawn_from_its_own_answer(): void
    {
        [, , $payment] = $this->world(['driver' => 'payping', 'merchant_id' => 'token-123456']);
        Http::fake(['api.payping.ir/*' => Http::response(['paymentCode' => 'AbC-42'])]);

        $invoice = app(GatewayProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://api.payping.ir/v3/pay/start/AbC-42', $invoice->payUrl);
        $this->assertSame('AbC-42', $payment->fresh()->external_ref);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer token-123456') && (int) $r['amount'] === (int) $payment->amount);
    }

    /** An invoice opened at one gateway is verified there, with its key, after the shop moves to another. */
    public function test_an_open_invoice_is_verified_with_the_driver_it_was_drawn_with(): void
    {
        [$tenant, , $payment] = $this->world(['driver' => 'zarinpal', 'merchant_id' => 'zarin-key']);
        $payment->update(['external_ref' => 'A-1']);
        $pc = $tenant->payment_config;
        $pc['gateway'] = ['driver' => 'zibal', 'merchant_id' => 'zibal-key', 'keys' => ['zarinpal' => 'zarin-key', 'zibal' => 'zibal-key']];
        $tenant->update(['payment_config' => $pc]);
        $this->gateway->verifyWith = new Receipt('zarinpal', '900');

        app(GatewayProvider::class)->verify(Payment::find($payment->id));

        $this->assertSame('zarinpal', $this->gateway->driver);
        $this->assertSame('zarin-key', $this->gateway->config['merchantId'] ?? null);
    }

    // ── End to end, through the real route ──────────────────────────────

    public function test_a_verified_return_settles_the_order_and_sends_the_buyer_back_to_the_bot(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new Receipt('zarinpal', '900900900');

        $this->get("/payments/callback/gateway/{$payment->id}")
            ->assertRedirect('https://t.me/acmebot');

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('900900900', $payment->fresh()->payload['reference_id'] ?? null);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id,
        ]);
    }

    public function test_a_refreshed_return_page_fulfils_exactly_once(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new Receipt('zarinpal', '900900900');

        $this->get("/payments/callback/gateway/{$payment->id}");
        $this->get("/payments/callback/gateway/{$payment->id}");

        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(
            1,
            AuditLog::where('action', 'payment.approved')->where('subject_id', $payment->id)->count(),
        );
    }

    public function test_a_declined_return_tells_the_buyer_and_leaves_the_order_open(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new InvalidPaymentException('تراکنش ناموفق بود.');

        $this->get("/payments/callback/gateway/{$payment->id}")->assertRedirect('https://t.me/acmebot');

        $this->assertSame('pending', $payment->fresh()->status, 'left open so a late confirmation can still land');
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertNotEmpty(
            array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت آنلاین تکمیل نشد')),
            'the buyer hears that their payment did not complete',
        );
    }

    /** An unreachable bank must say nothing to the buyer — we do not know whether they paid. */
    public function test_an_unreachable_gateway_says_nothing_to_the_buyer(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();
        $payment->update(['external_ref' => 'A-1']);
        $this->gateway->verifyWith = new \RuntimeException('connection refused');

        $this->get("/payments/callback/gateway/{$payment->id}");

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame([], $this->sentTexts());
    }

    // ── PayPing v3: verified by us, not by shetabit's driver ───────────

    /** PayPing posts `status` and a `data` JSON back; the pair and OUR amount go to its verify. */
    public function test_payping_return_is_verified_with_its_own_code_and_our_amount(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world(['driver' => 'payping', 'merchant_id' => 'pp-token']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Http::fake(['api.payping.ir/*' => Http::response(['amount' => 600000, 'paymentRefId' => 777001, 'cardNumber' => '6037****1234'])]);

        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OURS', 777001))
            ->assertRedirect('https://t.me/acmebot');

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame('777001', $payment->fresh()->payload['reference_id'] ?? null);
        $this->assertSame(0, $this->gateway->verifies, 'shetabit\'s PayPing driver is never asked');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.payping.ir/v3/pay/verify'
            && $r->hasHeader('Authorization', 'Bearer pp-token')
            && $r['paymentCode'] === 'PC-OURS' && $r['paymentRefId'] === 777001 && $r['amount'] === 600000);
    }

    /** The old hole: a bare `refid` (what the driver read) or another payment's code confirms nothing. */
    public function test_payping_never_verifies_a_return_that_is_not_this_payments(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world(['driver' => 'payping']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Http::fake(['api.payping.ir/*' => Http::response(['amount' => 600000])]);

        $this->post("/payments/callback/gateway/{$payment->id}", ['refid' => '777001']);
        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OTHER', 777001));

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Http::assertNothingSent();
        $this->assertSame(0, $this->gateway->verifies, 'nothing reaches a verifier');
        $this->assertSame([], $this->sentTexts(), 'a forged return tells the buyer nothing');
    }

    /** A reference that already paid one of the shop's payments does not pay a second one. */
    public function test_payping_reference_already_used_by_another_payment_is_refused(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world(['driver' => 'payping']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'gateway', 'amount' => 1000,
            'currency' => 'IRT', 'status' => 'confirmed', 'external_ref' => 'PC-CHEAP', 'payload' => ['reference_id' => '777001'],
        ]);
        Http::fake(['api.payping.ir/*' => Http::response(['amount' => 600000])]);

        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OURS', 777001));

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
        $this->assertSame(0, $this->gateway->verifies);
    }

    public function test_payping_answer_for_another_amount_is_not_confirmed(): void
    {
        [, , $payment] = $this->world(['driver' => 'payping']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Http::fake(['api.payping.ir/*' => Http::response(['amount' => 1000, 'paymentRefId' => 777001])]);

        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OURS', 777001));

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_payping_already_verified_is_a_lost_confirmation_and_is_recovered(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world(['driver' => 'payping']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Http::fake(['api.payping.ir/*' => Http::response(['metaData' => ['code' => 110]], 409)]);

        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OURS', 777001));

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_payping_unpaid_return_tells_the_buyer_and_processing_says_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world(['driver' => 'payping']);
        $payment->update(['external_ref' => 'PC-OURS']);
        Http::fake(['api.payping.ir/*' => Http::response([], 202)]);

        $this->post("/payments/callback/gateway/{$payment->id}", $this->paypingReturn('PC-OURS', 777001));
        $this->assertSame([], $this->sentTexts(), 'still settling at PayPing: say nothing');

        $this->post("/payments/callback/gateway/{$payment->id}", ['status' => '0', 'data' => json_encode(['paymentCode' => 'PC-OURS'])]);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNotEmpty(array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت آنلاین تکمیل نشد')));
    }

    /** @return array<string,string> the form PayPing v3 posts to the return URL */
    private function paypingReturn(string $code, int $refId): array
    {
        return ['status' => '1', 'errorCode' => '', 'data' => json_encode([
            'paymentCode' => $code, 'paymentRefId' => $refId, 'clientRefId' => 'x', 'amount' => 600000, 'cardNumber' => '6037****1234',
        ])];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return list<string> every sendMessage text the bot produced */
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
     * @param  array<string,mixed>  $gateway  merged over the default merchant id
     * @param  array<string,mixed>|null  $legacy  the gateway block VERBATIM — for a shop whose
     *                                            config predates the `merchant_id` key entirely
     * @return array{Tenant, Order, Payment}
     */
    private function world(array $gateway = [], int $amount = 600000, ?array $legacy = null): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => ['gateway' => $legacy ?? ($gateway + ['merchant_id' => 'merchant-abc'])],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'gateway', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $order, $payment];
    }
}

/**
 * shetabit's payment manager, as much of it as this rail touches.
 *
 * Hand-written rather than mocked so the fluent chain reads like the real one and so the test can
 * say what the BANK did — issued this authority, threw that exception — instead of scripting which
 * methods our own code is expected to call. A mock that asserts the call sequence would pass on a
 * refactor that no longer takes any money.
 */
final class FakeShetabitGateway
{
    public ?string $driver = null;

    /** @var array<string,mixed> */
    public array $config = [];

    public ?string $callbackUrl = null;

    public ?int $amount = null;

    public ?string $transactionId = null;

    /** The transaction id the gateway hands back from purchase(). */
    public ?string $issue = 'A-DEFAULT';

    public ?RedirectionForm $payWith = null;

    /** A Receipt to return, or a Throwable to raise. */
    public mixed $verifyWith = null;

    public int $purchases = 0;

    public int $verifies = 0;

    public function via($driver): static
    {
        $this->driver = $driver;
        // The real one reloads the driver's settings here, which is what keeps one shop's merchant
        // id out of the next shop's payment.
        $this->config = [];

        return $this;
    }

    public function config($key, $value = null): static
    {
        foreach (is_array($key) ? $key : [$key => $value] as $k => $v) {
            $this->config[$k] = $v;
        }

        return $this;
    }

    public function callbackUrl($url = null): static
    {
        $this->callbackUrl = $url;

        return $this;
    }

    public function amount($amount): static
    {
        $this->amount = (int) $amount;

        return $this;
    }

    public function transactionId($id): static
    {
        $this->transactionId = (string) $id;

        return $this;
    }

    public function purchase(?Invoice $invoice = null, $finalizeCallback = null): static
    {
        $this->purchases++;
        if ($invoice) {
            $this->amount = (int) $invoice->getAmount();
        }
        if ($finalizeCallback) {
            $finalizeCallback($this, $this->issue);
        }

        return $this;
    }

    public function pay($initializeCallback = null): ?RedirectionForm
    {
        return $this->payWith;
    }

    public function verify($finalizeCallback = null): Receipt
    {
        $this->verifies++;

        if ($this->verifyWith instanceof Throwable) {
            throw $this->verifyWith;
        }

        return $this->verifyWith;
    }
}
