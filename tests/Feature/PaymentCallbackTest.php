<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\CustomGatewayScreen;
use App\Bot\Screens\GatewayScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Payments\Providers\GatewayProvider;
use App\Support\CustomGateways;
use App\Support\PublicUrl;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The online-payment return path: /payments/callback/{rail}/{payment}.
 *
 * This suite exists because the endpoint had no happy-path coverage at all. The one test that
 * touched it asserted a 404 for a rail mismatch — which it got, but for the wrong reason: the route
 * is registered outside every middleware group, so route-model binding never ran, `$payment` was an
 * empty model, and EVERY callback 404'd. No online payment on any rail could be confirmed, and the
 * only test in the area was green.
 */
class PaymentCallbackTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        // One shared fake bot so the messages the callback sends the customer are assertable.
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        TelegramSender::flushBots();
    }

    // ── the binding that made every callback 404 ────────────────────────

    /**
     * The regression guard for the whole endpoint. A callback that verifies successfully has to
     * actually reach the payment it names; if binding is not substituted the controller receives a
     * blank model and answers 404 forever.
     */
    public function test_the_callback_route_resolves_the_payment_model(): void
    {
        Queue::fake();
        [$tenant, , $order, $payment] = $this->world();

        $this->returnUrl($payment)->assertRedirect('https://t.me/acmebot');

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame($tenant->id, $payment->fresh()->tenant_id);
    }

    /**
     * Belt and braces on the same failure: the middleware has to be on the route, because nothing
     * else in the request pipeline will put it there.
     */
    public function test_the_callback_route_declares_the_bindings_middleware(): void
    {
        $route = collect(Route::getRoutes())->first(fn ($r) => $r->getName() === 'payments.callback');

        $this->assertNotNull($route);
        $this->assertContains(SubstituteBindings::class, $route->gatherMiddleware());
    }

    public function test_an_unknown_payment_id_is_not_found(): void
    {
        $this->get('/payments/callback/customgw/999999')->assertNotFound();
    }

    // ── confirmation goes through the shared approval path ──────────────

    /**
     * An online sale used to flip the status inside the provider and call markPaid() straight from
     * the controller — so it produced no audit entry and told the buyer nothing, while the identical
     * card sale produced both. "Who confirmed this payment?" has to be answerable for every rail.
     */
    public function test_a_confirmed_callback_audits_the_rail_and_tells_the_buyer(): void
    {
        Queue::fake();
        [$tenant, , , $payment] = $this->world();

        $this->returnUrl($payment);

        $payload = $payment->fresh()->payload;
        $this->assertSame('customgw', $payload['approved_via'], 'the rail that verified it is recorded');
        $this->assertNull($payload['approved_by'], 'no human approved an online payment');
        $this->assertSame(50000, $payload['verified_amount']);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id,
        ]);
        $this->assertNotEmpty(
            array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت شما تأیید شد')),
            'the buyer is told their payment was accepted',
        );
    }

    public function test_a_confirmed_callback_dispatches_provisioning_once_even_when_replayed(): void
    {
        Queue::fake();
        [$tenant, , $order, $payment] = $this->world();

        $this->returnUrl($payment)->assertRedirect('https://t.me/acmebot');
        $this->returnUrl($payment)->assertRedirect('https://t.me/acmebot');
        $this->returnUrl($payment)->assertRedirect('https://t.me/acmebot');

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(
            1,
            AuditLog::where('tenant_id', $tenant->id)->where('action', 'payment.approved')->count(),
            'a replayed callback must not audit a second approval',
        );
    }

    /**
     * The recovery case: the payment was confirmed by an earlier attempt but its fulfilment never
     * ran (process killed between the two). A later callback has to finish the job rather than
     * shrug — the customer has paid and has nothing.
     */
    public function test_a_callback_finishes_a_confirmed_payment_whose_order_was_never_paid(): void
    {
        Queue::fake();
        [, , $order, $payment] = $this->world();
        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);

        $this->returnUrl($payment);

        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    // ── declines ────────────────────────────────────────────────────────

    /**
     * A buyer bounced back from a payment they abandoned has to be told something — without it they
     * land in the bot facing the old "tap here to pay" message with no idea what happened.
     */
    public function test_a_declined_payment_tells_the_buyer_and_leaves_their_order_open(): void
    {
        Queue::fake();
        [$tenant, , $order, $payment] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        // The seller's own server — the only thing entitled to a verdict here — says it is not paid.
        Http::fake(['pay.test/*' => Http::response(['status' => 'unpaid'])]);

        $this->get("/payments/callback/customgw/{$payment->id}")->assertRedirect('https://t.me/acmebot');

        $this->assertSame('pending', $order->fresh()->status, 'the buyer can still pay another way');
        $this->assertSame('customgw', $payment->fresh()->payload['incomplete_via']);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.online_incomplete', 'subject_id' => $payment->id,
        ]);
        $this->assertNotEmpty(
            array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت آنلاین تکمیل نشد')),
            'the buyer is told the payment did not go through',
        );
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * A declined payment stays PENDING, and this is the reason.
     *
     * "The provider does not show this as paid" is not "this will never be paid". Closing the payment
     * on that verdict means a buyer who is still on the bank's card page — or whose confirmation is
     * merely a minute behind — has their attempt shut, and approve() only ever claims a pending
     * payment, so the real confirmation is then refused. Paid customer, no service.
     */
    public function test_a_declined_payment_can_still_be_confirmed_when_the_money_turns_up(): void
    {
        Queue::fake();
        [$tenant, , $order, $payment] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t', 'verify_url' => 'https://pay.test/verify',
        ]]]);

        // First the seller says not paid; then the buyer finishes and it comes back paid.
        Http::fake(['pay.test/*' => Http::sequence()
            ->push(['status' => 'unpaid'])
            ->push(['status' => 'paid']),
        ]);

        $this->get("/payments/callback/customgw/{$payment->id}");
        $this->assertSame('pending', $payment->fresh()->status, 'not closed');

        $this->get("/payments/callback/customgw/{$payment->id}");

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    /**
     * SECURITY: this endpoint is unauthenticated and payment ids are sequential, so anyone can fire a
     * callback at a stranger's pending payment. A request that cannot be authenticated — no token, a
     * forged token, an unsigned IPN — must therefore carry NO verdict: it can neither confirm the
     * payment nor be treated as a decline that acts on it.
     */
    public function test_an_unauthenticated_callback_carries_no_verdict_at_all(): void
    {
        Queue::fake();
        [, , $order, $payment] = $this->world();

        $this->get("/payments/callback/customgw/{$payment->id}?token=deadbeef");

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertArrayNotHasKey(
            'incomplete_notified_at',
            $payment->fresh()->payload,
            'a stranger must not be able to trigger the failure notice on someone else’s payment',
        );
        $this->assertSame([], $this->sentTexts());
    }

    /** The buyer refreshing the return page must not get the same bad news over and over. */
    public function test_the_incomplete_notice_is_sent_only_once(): void
    {
        Queue::fake();
        [$tenant, , , $payment] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'unpaid'])]);

        $this->get("/payments/callback/customgw/{$payment->id}");
        $this->get("/payments/callback/customgw/{$payment->id}");
        $this->get("/payments/callback/customgw/{$payment->id}");

        $this->assertCount(
            1,
            array_filter($this->sentTexts(), fn (string $t) => str_contains($t, 'پرداخت آنلاین تکمیل نشد')),
        );
    }

    /**
     * "We could not reach the gateway" is NOT "you did not pay". An indeterminate result has to
     * leave the payment open, or an outage on the seller's verify endpoint closes real payments.
     */
    public function test_an_unreachable_verify_endpoint_leaves_the_payment_pending(): void
    {
        Queue::fake();
        [$tenant, , $order, $payment] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        Http::fake(['pay.test/*' => fn () => throw new \RuntimeException('connection refused')]);

        $this->returnUrl($payment);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    /** A bare visit to the return URL carries no verdict at all, so it must change nothing. */
    public function test_a_bare_visit_to_the_return_url_changes_nothing(): void
    {
        Queue::fake();
        [, , $order, $payment] = $this->world();

        $this->get("/payments/callback/customgw/{$payment->id}");

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame([], $this->sentTexts(), 'nothing happened, so the buyer hears nothing');
    }

    // ── rail binding ────────────────────────────────────────────────────

    /** A payment may only ever be verified by its OWN rail's provider. */
    public function test_a_payment_cannot_be_pushed_through_another_rails_verifier(): void
    {
        [$tenant, , $order] = $this->world();
        $card = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
        $token = hash_hmac('sha256', $card->id.':50000', 's3cr3t');

        $this->get("/payments/callback/customgw/{$card->id}?token={$token}")->assertNotFound();

        $this->assertSame('pending', $card->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    // ── webhook rails answer webhooks, not browsers ─────────────────────

    /**
     * Cryptomus and NowPayments retry an IPN until they get a 2xx. Handing them the browser
     * redirect meant NowPayments read a delivered, correct callback as a failed one.
     */
    public function test_webhook_rails_get_a_json_2xx_rather_than_a_redirect(): void
    {
        [$tenant, , $order] = $this->world();

        foreach (['crypto', 'nowpay'] as $rail) {
            $payment = $order->payments()->create([
                'tenant_id' => $tenant->id, 'rail' => $rail, 'amount' => 50000,
                'currency' => 'IRT', 'status' => 'pending',
            ]);

            $this->post("/payments/callback/{$rail}/{$payment->id}")
                ->assertOk()
                ->assertJson(['ok' => true]);
        }
    }

    // ── the shetabit driver credential mapping ──────────────────────────

    /**
     * Each offered driver takes one credential, and the key it has to be written to is whatever
     * shetabit's own driver reads off its settings — NOT what the gateway's API calls the field on
     * the wire. nextpay and payping were mapped to `api_key` and `token` (their API field names)
     * while both drivers read `merchantId`, so the override landed on a key nothing reads: the
     * merchant id stayed empty and every payment through either driver failed. Pinned against the
     * package's own config so the next driver added cannot repeat it.
     */
    public function test_every_offered_driver_credential_key_exists_in_the_shetabit_config(): void
    {
        $keys = (new ReflectionClass(GatewayProvider::class))->getConstant('CREDENTIAL_KEY');
        $drivers = require base_path('vendor/shetabit/multipay/config/payment.php');

        foreach ($keys as $driver => $key) {
            $this->assertArrayHasKey($driver, $drivers['drivers'], "unknown shetabit driver [$driver]");
            $this->assertArrayHasKey(
                $key,
                $drivers['drivers'][$driver],
                "[$driver] has no config key [$key] — the credential would be written where the driver never looks",
            );
        }
    }

    /** Every driver the admin panel offers must have a credential mapping, or its payments break. */
    public function test_every_driver_offered_in_the_admin_panel_has_a_credential_mapping(): void
    {
        $keys = (new ReflectionClass(GatewayProvider::class))->getConstant('CREDENTIAL_KEY');
        $method = new ReflectionMethod(GatewayScreen::class, 'drivers');
        $offered = array_keys($method->invoke(app(GatewayScreen::class)));

        $this->assertSame([], array_diff($offered, array_keys($keys)));
    }

    // ── the callback URL handed to the provider ─────────────────────────

    /**
     * The URL a gateway is told to send the buyer back to has to be reachable FROM THE INTERNET.
     *
     * These were built with `route()`, which uses APP_URL — on this stack the container's own
     * address, `http://localhost:8091`. So every provider was handed a localhost callback: the buyer
     * paid, was redirected to a dead address, and no confirmation ever arrived. Every other
     * outward-facing URL in the app (the Telegram webhook, the bank-SMS ingress, the admin link) is
     * already built from the public base URL; payment callbacks were the one place that was not.
     */
    public function test_the_provider_callback_url_uses_the_public_host_not_app_url(): void
    {
        config([
            'app.url' => 'http://localhost:8091',
            'services.telegram.webhook_base_url' => 'https://shop.example.com/',
        ]);

        $this->assertSame(
            'https://shop.example.com/payments/callback/gateway/42',
            PublicUrl::paymentCallback('gateway', 42),
        );
    }

    /** A deployment where APP_URL *is* the public host must keep working with nothing configured. */
    public function test_the_callback_url_falls_back_to_the_route_when_no_public_host_is_set(): void
    {
        config(['services.telegram.webhook_base_url' => '']);

        $this->assertSame(
            route('payments.callback', ['rail' => 'gateway', 'payment' => 42]),
            PublicUrl::paymentCallback('gateway', 42),
        );
    }

    /** The custom gateway's `{callback}` placeholder is the same URL, url-encoded into the pay link. */
    public function test_the_custom_gateway_pay_url_carries_the_public_callback(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);
        [$tenant, , , $payment] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/?cb={callback}']]]);

        $invoice = app(PaymentManager::class)->forRail('customgw')->createInvoice($payment->fresh());

        $this->assertStringContainsString(
            urlencode("https://shop.example.com/payments/callback/customgw/{$payment->id}"),
            (string) $invoice->payUrl,
        );
    }

    // ── the two URLs the custom gateway is configured with ──────────────

    /**
     * Both of a custom gateway's URLs are validated before they are stored, for different reasons,
     * and neither was.
     *
     * `pay_url` goes straight onto a Telegram inline button, and Telegram rejects the WHOLE message
     * for a malformed url — so a typo here broke the buy screen for every customer of the shop, not
     * just the admin who typed it. `verify_url` is fetched by this server with the tenant's secret
     * in the body, and a shop admin is not the server operator: pointing it at an internal address
     * turned the payment settings into an SSRF primitive.
     */
    public function test_a_malformed_custom_gateway_url_is_refused_instead_of_stored(): void
    {
        [$tenant] = $this->world();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001]);
        $tenant->update(['branding' => ['admin_ids' => [9001]]]);

        $gw = $this->customGateway($tenant->fresh());

        foreach (['pay_url', 'verify_url'] as $field) {
            $before = $this->gatewayField($tenant, $gw, $field);

            $this->setCustomGwField($tenant->fresh(), $admin, $gw, $field, 'pay.example.com/start');

            $this->assertSame(
                $before,
                $this->gatewayField($tenant, $gw, $field),
                "[$field] must be left untouched, not overwritten with a URL that has no scheme",
            );
            $this->assertSame(
                "cgfield:{$field}:{$gw}",
                $admin->fresh()->meta['awaiting'],
                'the wizard re-prompts rather than dropping the admin back to a dead end',
            );
        }
    }

    public function test_a_valid_custom_gateway_url_with_placeholders_is_accepted(): void
    {
        [$tenant] = $this->world();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001]);
        $tenant->update(['branding' => ['admin_ids' => [9001]]]);
        $url = 'https://pay.example.com/start?amount={amount}&order={order}&callback={callback}';
        $gw = $this->customGateway($tenant->fresh());

        $this->setCustomGwField($tenant->fresh(), $admin, $gw, 'pay_url', $url);

        // Stored verbatim — the placeholders are only substituted for the validity check.
        $this->assertSame($url, $this->gatewayField($tenant, $gw, 'pay_url'));
        $this->assertArrayNotHasKey('awaiting', $admin->fresh()->meta ?? []);
    }

    /** «-» still clears an optional URL — validation must not trap an admin into keeping one. */
    public function test_a_custom_gateway_url_can_still_be_cleared(): void
    {
        [$tenant] = $this->world();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001]);
        $tenant->update(['branding' => ['admin_ids' => [9001]]]);

        $gw = $this->customGateway($tenant->fresh());

        $this->setCustomGwField($tenant->fresh(), $admin, $gw, 'verify_url', 'https://pay.example.com/v');
        $this->setCustomGwField($tenant->fresh(), $admin, $gw, 'verify_url', '-');

        $this->assertSame('', $this->gatewayField($tenant, $gw, 'verify_url'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** A shop with one custom gateway on it, returning the gateway's id. */
    private function customGateway(Tenant $tenant, array $over = []): int
    {
        return CustomGateways::add($tenant, $over + ['name' => 'GW', 'pay_url' => 'https://pay.test/go']);
    }

    /** One field of one gateway, read back through the same class the bot reads it through. */
    private function gatewayField(Tenant $tenant, int $gateway, string $field): string
    {
        return (string) (CustomGateways::find($tenant->fresh(), $gateway)[$field] ?? '');
    }

    /**
     * Drive one step of the custom-gateway wizard the way handleFallback does.
     *
     * The payload carries the field AND the gateway, because a shop now has a list of them —
     * `cgfield:pay_url:3` rather than `cgfield:pay_url`.
     */
    private function setCustomGwField(Tenant $tenant, BotUser $admin, int $gateway, string $field, string $value): void
    {
        $this->onScreen(CustomGatewayScreen::class, 'saveField', $this->bot, $tenant, $admin, "{$field}:{$gateway}", $value);
    }

    /**
     * Every sendMessage text the callback produced.
     *
     * @return list<string>
     */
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

    /** A valid custom-gateway return: the payment-bound HMAC the seller computes server-side. */
    private function returnUrl(Payment $payment)
    {
        $token = hash_hmac('sha256', $payment->id.':'.(int) $payment->amount, 's3cr3t');

        return $this->get("/payments/callback/{$payment->rail}/{$payment->id}?token={$token}");
    }

    /** @return array{Tenant, BotUser, Order, Payment} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'secret' => 's3cr3t']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $user, $order, $payment];
    }
}
