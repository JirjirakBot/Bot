<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\PlisioProvider;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The whole Plisio round trip: invoice out, signed callback back, order fulfilled.
 *
 * The callback lands on a PUBLIC url with sequential payment ids in it, and the only thing between
 * «Plisio says this is paid» and «anybody says this is paid» is an HMAC-SHA1 over the key-sorted,
 * PHP-serialized POST. So the signature here is computed the way PLISIO computes it — from their own
 * published PHP, written out independently of the code under test — and the request goes through the
 * real route, the real middleware and the real controller. A test that signed with the provider's own
 * helper would pass just as happily if both sides hashed the wrong thing, which is the one failure
 * this file exists to catch.
 *
 * What is NOT covered, and cannot be from a test suite, is Plisio's own behaviour: that it really
 * posts these field names and signs them this way. That needs a real key and one real invoice, which
 * is what «🩺 تست اتصال» and a small first sale are for.
 */
class PlisioFlowTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    private const SECRET = 'plisio-secret-key-1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    /** @return array{Tenant, Order, Payment} */
    private function world(array $plisio = [], int $amount = 600000): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => ['plisio' => array_merge([
                'api_key' => self::SECRET,
                'usd_irt_rate' => '60000',
            ], $plisio)],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'plisio', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            'external_ref' => '5ee0e502283675293c450d0e',
        ]);

        return [$tenant, $order, $payment];
    }

    /**
     * Plisio's own signing rule, from the PHP they publish beside the callback documentation.
     *
     * Deliberately a transcription and not a call into the provider: if both sides serialized the
     * wrong array this would still agree with itself, which is the one thing never in doubt.
     */
    private function sign(array $post): string
    {
        unset($post['verify_hash']);
        ksort($post);

        if (isset($post['expire_utc'])) {
            $post['expire_utc'] = (string) $post['expire_utc'];
        }
        if (isset($post['tx_urls'])) {
            $post['tx_urls'] = html_entity_decode($post['tx_urls']);
        }

        return hash_hmac('sha1', serialize($post), self::SECRET);
    }

    /** @return array<string,string> a paid callback for this payment, in Plisio's field shape. */
    private function hook(Payment $payment, array $overrides = []): array
    {
        // Every value a STRING, because that is what a form-encoded POST is and serialize() is exact
        // about the difference.
        return array_map('strval', array_merge([
            'txn_id' => '5ee0e502283675293c450d0e',
            'ipn_type' => 'invoice',
            'merchant' => 'Acme',
            'merchant_id' => '5ee0e4f8283675293c450d0a',
            'amount' => '10.02000000',
            'currency' => 'USDT_TRX',
            'order_number' => (string) $payment->id,
            'order_name' => 'Acme #'.$payment->id,
            'confirmations' => '3',
            'status' => 'completed',
            'source_currency' => 'USD',
            'source_amount' => '10.00',
            'source_rate' => '1.00000000',
            'comment' => '',
            'invoice_commission' => '0.05000000',
            'invoice_sum' => '9.97000000',
            'invoice_total_sum' => '10.02000000',
        ], $overrides));
    }

    private function ipn(Payment $payment, array $body, ?string $signature = null)
    {
        $body['verify_hash'] = $signature ?? $this->sign($body);

        return $this->call(
            'POST',
            "/payments/callback/plisio/{$payment->id}",
            $body,
            [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($body),
        );
    }

    /** Was the buyer told their online payment did not complete? Read from the audit trail rather
     *  than by matching message text, which is wording that changes and assertions that rot. */
    private function buyerToldIncomplete(Payment $payment): bool
    {
        return AuditLog::where('action', 'payment.online_incomplete')
            ->where('subject_id', $payment->id)
            ->exists();
    }

    // ── Out: the invoice ────────────────────────────────────────────────

    public function test_an_invoice_is_created_against_the_shops_own_key(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 'success',
            'data' => ['txn_id' => '5f3268bcb7a85576c50d6307', 'invoice_url' => 'https://plisio.net/invoice/5f3268bcb7a85576c50d6307'],
        ])]);
        [, , $payment] = $this->world();

        $invoice = app(PlisioProvider::class)->createInvoice($payment->fresh());

        $this->assertSame('https://plisio.net/invoice/5f3268bcb7a85576c50d6307', $invoice->payUrl);
        $this->assertSame('5f3268bcb7a85576c50d6307', $payment->fresh()->external_ref);
        Http::assertSent(function ($request) use ($payment) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return str_starts_with($request->url(), PlisioProvider::BASE.'/invoices/new')
                && $q['api_key'] === self::SECRET
                && $q['order_number'] === (string) $payment->id
                && $q['source_currency'] === 'USD';
        });
    }

    public function test_the_stored_invoice_does_not_carry_plisios_qr_image(): void
    {
        // A white-label shop's response embeds the QR as a base64 PNG. Nothing reads it back — the
        // customer scans the one on Plisio's own page — so keeping it would put tens of kilobytes on
        // every payment row of this rail for no purpose.
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => [
            'txn_id' => '5f3268bcb7a85576c50d6307',
            'invoice_url' => 'https://plisio.net/invoice/5f3268bcb7a85576c50d6307',
            'qr_code' => 'data:image/png;base64,'.str_repeat('A', 20000),
            'wallet_hash' => '2Mvt2KbPfF7SFsVrPe7wqbcWKiJx6DmXKQM',
        ]])]);
        [, , $payment] = $this->world();

        app(PlisioProvider::class)->createInvoice($payment->fresh());

        $stored = $payment->fresh()->payload;
        $this->assertArrayNotHasKey('qr_code', $stored['data']);
        // …and the rest of the reply survives, because that is what a sale gets debugged from.
        $this->assertSame('2Mvt2KbPfF7SFsVrPe7wqbcWKiJx6DmXKQM', $stored['data']['wallet_hash']);
    }

    public function test_the_price_is_converted_at_the_shops_own_rate(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://x/pay']])]);
        [, , $payment] = $this->world(['usd_irt_rate' => '60000'], amount: 600000);

        app(PlisioProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return (float) $q['source_amount'] === 10.0;
        });
    }

    public function test_the_buyer_is_given_a_way_back_to_the_bot(): void
    {
        // Plisio's invoice page is a browser tab that is not Telegram. Without these the customer's
        // only route back is remembering which chat they came from.
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://x/pay']])]);
        [, , $payment] = $this->world();

        app(PlisioProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return ($q['success_invoice_url'] ?? '') === 'https://t.me/acmebot';
        });
    }

    public function test_an_expiry_the_shop_set_is_sent_and_one_it_did_not_is_left_to_plisio(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://x/pay']])]);

        [, , $withExpiry] = $this->world(['expire_min' => '90']);
        app(PlisioProvider::class)->createInvoice($withExpiry->fresh());

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return ($q['expire_min'] ?? null) === '90';
        });

        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://x/pay']])]);
        $bare = Tenant::create([
            'slug' => 'bare', 'name' => 'Bare', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => 't2', 'bot_username' => 'b2', 'payment_config' => ['plisio' => ['api_key' => self::SECRET, 'usd_irt_rate' => '60000']],
        ]);
        $user = BotUser::create(['tenant_id' => $bare->id, 'telegram_id' => 556]);
        $order = Order::create(['tenant_id' => $bare->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 600000, 'currency' => 'IRT', 'meta' => []]);
        $payment = $order->payments()->create(['tenant_id' => $bare->id, 'rail' => 'plisio',
            'amount' => 600000, 'currency' => 'IRT', 'status' => 'pending']);

        app(PlisioProvider::class)->createInvoice($payment->fresh());

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return ! array_key_exists('expire_min', $q);
        });
    }

    public function test_a_refused_invoice_surfaces_plisios_reason_instead_of_a_broken_button(): void
    {
        // The usual cause is an amount below the coin's minimum, which a seller fixes in ten seconds
        // once told and cannot fix at all from «unknown error».
        Http::fake(['*' => Http::response([
            'status' => 'error',
            'data' => ['name' => 'Bad Request', 'message' => 'Amount is less than the minimum', 'code' => 103],
        ], 400)]);
        [, , $payment] = $this->world();

        $this->expectExceptionMessage('Amount is less than the minimum');
        app(PlisioProvider::class)->createInvoice($payment->fresh());
    }

    // ── Back: the callback ──────────────────────────────────────────────

    public function test_a_signed_completed_callback_confirms_the_payment_and_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment))->assertOk();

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

        $this->ipn($payment, $this->hook($payment));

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
        // The endpoint is public and the ids are sequential. Without the signature check this POST is
        // a way to give yourself a service for free.
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);   // the ask-fallback must not rescue it either
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment), signature: 'not-a-signature');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_body_edited_after_signing_confirms_nothing(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);
        [, , $payment] = $this->world();
        $signature = $this->sign($this->hook($payment));

        $this->ipn($payment, $this->hook($payment, ['amount' => '999.0']), signature: $signature);

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_a_signature_made_with_another_shops_secret_confirms_nothing(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);
        [, , $payment] = $this->world();
        $body = $this->hook($payment);
        ksort($body);
        $wrong = hash_hmac('sha1', serialize($body), 'somebody-elses-secret');

        $this->ipn($payment, $body, signature: $wrong);

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_somebody_elses_paid_invoice_cannot_confirm_this_order(): void
    {
        // The realistic attack on a correctly-signed webhook: a shop's own key signs the attacker's
        // one-dollar order just as faithfully. Replay that genuine callback at somebody else's
        // payment id and only the order_number binding stands in the way.
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);
        [, $order, $victim] = $this->world();

        $this->ipn($victim, $this->hook($victim, ['order_number' => '999999']))->assertOk();

        $this->assertSame('pending', $victim->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_an_underpayment_is_not_a_paid_order(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'mismatch', 'amount' => '4.00000000']));

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_plisios_own_verdict_of_paid_in_full_is_not_second_guessed_by_arithmetic(): void
    {
        // The dangerous version of this rail is the over-careful one. «completed» is Plisio's own
        // adjudication, arriving over a signature only this shop's key could make; the two figures
        // beside it are ours to interpret, and their accounting (gross or net of commission, and who
        // pays it) is documented nowhere. If we made the sale conditional on that arithmetic and read
        // it wrong, EVERY sale on this rail would hang at «pending» — for every shop, silently, with
        // the money already in the seller's balance.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['amount' => '9.97000000']))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_a_completed_invoice_that_still_reports_money_owing_is_not_acted_on(): void
    {
        // The one field Plisio states plainly — «the remaining amount to be paid». A body claiming
        // both «completed» and «still owed» contradicts itself, and a contradiction is not something
        // to act on in either direction.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['pending_amount' => '6.00000000']))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_overpayment_is_still_a_sale(): void
    {
        // Plisio calls this «mismatch» whichever direction it went, and refusing an overpayment
        // would leave a customer who paid MORE than we asked with no service at all.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'mismatch', 'amount' => '20.00000000']))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_an_expired_invoice_that_was_actually_paid_in_full_is_honoured(): void
    {
        // Plisio's own documentation, of this exact status: «look for the amount field to verify
        // payment. The full amount may not have been paid.» Coins that land after the clock ran out
        // are already in the shop's balance; refusing them is refusing the customer's money.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'expired']))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_an_expired_invoice_nobody_paid_is_not_reported_as_a_failed_payment(): void
    {
        // An abandoned checkout is not «your payment failed». Telling a buyer that about a payment
        // they never made is how a shop teaches its customers to distrust its messages.
        Queue::fake();
        [, , $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'expired', 'amount' => '0.00000000']))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertFalse($this->buyerToldIncomplete($payment));
    }

    public function test_an_invoice_still_waiting_on_the_chain_is_not_confirmed(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();

        foreach (['new', 'pending', 'pending internal'] as $status) {
            $this->ipn($payment, $this->hook($payment, ['status' => $status]))->assertOk();
            $this->assertSame('pending', $payment->fresh()->status, "«{$status}» must not confirm");
        }

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_switching_coin_mid_payment_does_not_read_as_a_failure(): void
    {
        // Changing currency on the Plisio page retires the first invoice as «cancelled duplicate»
        // and opens a new one under the SAME order number. Reading that as a failure would tell the
        // buyer their payment did not go through at the moment they are making it — and binding on
        // txn_id would then reject the callback that says they did.
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'cancelled duplicate']))->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);

        $this->ipn($payment, $this->hook($payment, ['txn_id' => '60a1b2c3d4e5f60718293a4b']))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        // The transaction that actually paid is the one recorded against the sale — not the invoice
        // the customer walked away from. verify() writes nothing itself, so this arrives through
        // approve(), the same route a manually approved receipt takes.
        $this->assertSame('60a1b2c3d4e5f60718293a4b', $payment->fresh()->payload['reference_id'] ?? null);
    }

    public function test_a_cancelled_invoice_tells_the_buyer_and_leaves_the_order_open(): void
    {
        Queue::fake();
        [, $order, $payment] = $this->world();

        $this->ipn($payment, $this->hook($payment, ['status' => 'cancelled', 'amount' => '0.00000000']))->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_retried_callback_fulfils_once(): void
    {
        Queue::fake();
        [$tenant, , $payment] = $this->world();
        $body = $this->hook($payment);

        $this->ipn($payment, $body)->assertOk();
        $this->ipn($payment, $body)->assertOk();
        $this->ipn($payment, $body)->assertOk();

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(
            1,
            AuditLog::where('tenant_id', $tenant->id)->where('action', 'payment.approved')->count(),
        );
    }

    public function test_a_callback_cannot_be_pushed_through_another_rails_verifier(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();

        $this->ipn(
            tap($payment)->setAttribute('id', $payment->id),
            $this->hook($payment),
        );

        $this->call('POST', "/payments/callback/nowpay/{$payment->id}", $this->hook($payment))
            ->assertNotFound();
    }

    // ── A body that is not the shape we assumed ─────────────────────────

    public function test_a_malformed_field_is_refused_rather_than_crashing_the_endpoint(): void
    {
        // `verify_hash[]=a` on a form POST makes that key an ARRAY, and `(string)` on an array is a
        // PHP warning this application raises as an exception — thrown from verify(), which the
        // callback controller calls OUTSIDE its try/catch. So one malformed field was a 500 that
        // anybody holding a payment id could fire at will: no money reachable, but it breaks the
        // «a webhook always gets a 2xx» rule this rail depends on, and spends the payment's whole
        // rate-limit budget getting there.
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);
        [, , $payment] = $this->world();

        $body = $this->hook($payment);
        $body['verify_hash'] = ['a'];

        $this->call(
            'POST',
            "/payments/callback/plisio/{$payment->id}",
            $body,
            [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($body),
        )->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_array_where_a_status_should_be_confirms_nothing(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response([], 502)]);
        [, , $payment] = $this->world();

        $body = $this->hook($payment);
        $body['status'] = ['completed'];
        $body['amount'] = ['10.02'];

        $this->ipn($payment, $body)->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    // ── Secrets never reach the log ─────────────────────────────────────

    public function test_a_network_failure_does_not_put_the_shops_key_in_the_error(): void
    {
        // Plisio authenticates by QUERY PARAMETER, and Guzzle quotes the whole request URI in a
        // connection error. Whatever this throws is what the caller hands to report(), so an
        // unredacted message writes the tenant's secret key into the log file and the error tracker
        // in cleartext — one Plisio outage, every affected shop.
        [, , $payment] = $this->world();
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out for '.PlisioProvider::BASE.'/invoices/new?api_key='.self::SECRET.'&order_number=7'
        ));

        try {
            app(PlisioProvider::class)->createInvoice($payment->fresh());
            $this->fail('the invoice should not have been created');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringContainsString('***', $e->getMessage());
            // …and it still says enough to be worth reporting.
            $this->assertStringContainsString('timed out', $e->getMessage());
        }
    }

    public function test_the_health_check_does_not_leak_the_key_either(): void
    {
        $tenant = Tenant::create([
            'slug' => 'health', 'name' => 'H', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => 't3', 'bot_username' => 'b3',
            'payment_config' => ['plisio' => ['api_key' => self::SECRET]],
        ]);
        Http::fake(fn () => throw new ConnectionException(
            'failed for '.PlisioProvider::BASE.'/currencies/USD?api_key='.self::SECRET
        ));

        $h = app(PlisioProvider::class)->health($tenant);

        $this->assertFalse($h['ok']);
        $this->assertStringNotContainsString(self::SECRET, $h['message']);
    }

    // ── The fallback: asking Plisio ─────────────────────────────────────

    /** @return array<string,mixed> what Plisio answers for GET /operations/{id}. */
    private function operation(Payment $payment, array $overrides = []): array
    {
        return ['status' => 'success', 'data' => array_merge([
            'id' => '5ee0e502283675293c450d0e',
            'type' => 'invoice',
            'status' => 'completed',
            'amount' => '10.02000000',
            'pending_sum' => '0.00000000',
            'source_currency' => 'USD',
            'source_amount' => '10.00',
            'params' => ['order_number' => (string) $payment->id, 'order_name' => 'Acme'],
        ], $overrides)];
    }

    public function test_a_callback_we_cannot_verify_is_settled_by_asking_plisio(): void
    {
        // serialize()-based signing is exact and therefore brittle: a body shape we did not
        // anticipate must not mean a rail that silently never confirms. The body is still not
        // trusted — it only names which transaction to ask about.
        Queue::fake();
        [, $order, $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment))]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), PlisioProvider::BASE.'/operations/5ee0e502283675293c450d0e'));
    }

    public function test_the_asked_route_is_bound_to_this_order_too(): void
    {
        // A genuine, fully-paid transaction that belongs to a different sale. Both halves of the
        // answer come from the authenticated reply, so neither is the attacker's to choose — and the
        // order number is what says whose sale it was.
        Queue::fake();
        [, $order, $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment, ['params' => ['order_number' => '999999']]))]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_underpayment_is_refused_on_the_asked_route_as_well(): void
    {
        // The two routes must not drift into disagreeing about what «paid» means: a hole that opens
        // only for the shops whose callbacks happen not to verify is the worst kind, because nobody
        // would look for it.
        Queue::fake();
        [, , $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment, ['pending_sum' => '4.00000000']))]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_late_but_full_payment_is_not_called_incomplete_just_because_we_had_to_ask(): void
    {
        // The signed route confirms this exact invoice, because there the callback prices it. The
        // asked route never learns what the invoice cost — Plisio's `sum` is invoice plus commission,
        // which is not the figure the customer was asked for — so its only shortfall evidence is
        // `pending_sum`. Without one, «cannot tell» must not be reported as «you did not pay»: that
        // reaches a buyer who paid in full, late, as «پرداخت شما ناتمام ماند», with no way to argue.
        Queue::fake();
        [, $order, $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment, [
            'status' => 'expired',
            'amount' => '10.02000000',
            'pending_sum' => null,
        ]))]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertFalse($this->buyerToldIncomplete($payment), 'a buyer who paid in full must not be told otherwise');
    }

    public function test_a_shortfall_the_lookup_actually_shows_is_still_reported(): void
    {
        // The other half: silence is for «we could not tell», not for «Plisio says money is owing».
        Queue::fake();
        [, , $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment, [
            'status' => 'expired',
            'amount' => '4.00000000',
            'pending_sum' => '6.02000000',
        ]))]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        // Not only told: the coins are in the shop's balance, so their share is in the buyer's wallet.
        $this->assertNotEmpty($payment->fresh()->payload['underpaid_to_wallet'] ?? []);
    }

    public function test_a_transaction_id_that_is_not_one_never_becomes_a_url(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        $payment->update(['external_ref' => '']);
        Http::fake(['*' => Http::response($this->operation($payment))]);

        $this->ipn($payment, $this->hook($payment, ['txn_id' => '../../balances']), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_an_unreadable_lookup_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world();
        Http::fake(['*' => Http::response([], 502)]);

        $this->ipn($payment, $this->hook($payment), signature: 'unreproducible')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_a_verified_callback_is_not_sent_on_a_round_trip(): void
    {
        // The signature path is the cheap one, and the whole reason to reproduce Plisio's hashing
        // rather than simply ask every time.
        Queue::fake();
        [, , $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment))]);

        $this->ipn($payment, $this->hook($payment))->assertOk();

        $this->assertSame('confirmed', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_shop_with_no_key_confirms_nothing(): void
    {
        Queue::fake();
        [, , $payment] = $this->world(['api_key' => '']);
        Http::fake(['*' => Http::response($this->operation($payment))]);

        $this->ipn($payment, $this->hook($payment), signature: 'anything')->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    // ── Reconciliation, with no callback at all ─────────────────────────

    public function test_a_payment_whose_callback_never_arrived_can_still_be_found(): void
    {
        // bot:recover-orders runs from the console: no request, no body, nothing to verify. The rail
        // is reconcilable anyway because the stored transaction id is enough to ask about.
        Queue::fake();
        [, $order, $payment] = $this->world();
        Http::fake(['*' => Http::response($this->operation($payment))]);

        $result = app(PlisioProvider::class)->verify($payment->fresh());

        $this->assertTrue($result->isConfirmed());
        $this->assertSame('pending', $order->fresh()->status, 'verify() must not write — approve() does');
    }
}
