<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\StarsScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Support\Stars;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The Telegram Stars handshake — the two updates that turn a tap into a sale.
 *
 * This rail had no test of the sale at all. What was covered was the arithmetic (what a Toman price
 * is in stars, and that an order too big for one invoice is not offered); what was not covered was
 * everything that happens after the customer taps «Pay».
 *
 * That gap matters more here than on any other rail, because of the shape of the protocol. Telegram
 * asks `pre_checkout_query` — «may this go ahead?» — and gives the bot ten seconds. Answer true and
 * the stars are GONE before `successful_payment` arrives. So pre-checkout is the only place a refusal
 * is possible, every reason to refuse has to be found there, and there is no undo: nothing in this
 * codebase calls refundStarPayment. A wrong «yes» is a customer whose stars are spent, and a wrong
 * «no» after the fact is a bug that keeps their money.
 *
 * Both updates are driven here the way BotHandlers routes them, against a hydrated Telegram update.
 */
class StarsSaleTest extends TestCase
{
    use RefreshDatabase;

    private const RATE = 15000;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
    }

    // ── pre-checkout: the only place a shop may say no ──────────────────

    public function test_a_genuine_invoice_is_approved(): void
    {
        [$tenant, , $payment] = $this->world();

        $bot = $this->preCheckout($tenant, $payment, 40);

        $this->assertSame([true, null], $this->preCheckoutAnswer($bot));
    }

    public function test_an_invoice_payload_that_is_not_ours_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();

        $bot = $this->preCheckout($tenant, $payment, 40, payload: 'stars:x:y');

        $this->assertSame(false, $this->preCheckoutAnswer($bot)[0]);
    }

    /**
     * The tenant id travels in the payload because one bot token can serve a reseller's shop as well
     * as its owner's, and a payment id is unique only within this database.
     */
    public function test_an_invoice_issued_by_another_shop_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();
        $other = $this->shop('other');

        $bot = $this->preCheckout($tenant, $payment, 40, payload: Stars::payload($other->id, $payment->id));

        $this->assertSame(false, $this->preCheckoutAnswer($bot)[0]);
    }

    public function test_an_invoice_for_a_payment_that_no_longer_exists_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();
        $id = $payment->id;
        $payment->delete();

        $bot = $this->preCheckout($tenant, $payment, 40, payload: Stars::payload($tenant->id, $id));

        $this->assertSame(false, $this->preCheckoutAnswer($bot)[0]);
    }

    /** A Stars payload must not be able to drive a payment taken on some other rail. */
    public function test_a_payment_on_another_rail_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();
        $payment->update(['rail' => 'card']);

        $bot = $this->preCheckout($tenant, $payment, 40);

        $this->assertSame(false, $this->preCheckoutAnswer($bot)[0]);
    }

    /** Paying the same invoice twice is refused while it can still be refused — for free. */
    public function test_an_already_settled_payment_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();
        $payment->update(['status' => 'confirmed']);

        $bot = $this->preCheckout($tenant, $payment, 40);

        [$ok, $why] = $this->preCheckoutAnswer($bot);
        $this->assertFalse($ok);
        $this->assertStringContainsString('قبلاً پرداخت شده', (string) $why);
    }

    public function test_an_order_that_is_no_longer_open_is_refused(): void
    {
        [$tenant, $order, $payment] = $this->world();
        $order->update(['status' => 'canceled']);

        $bot = $this->preCheckout($tenant, $payment, 40);

        $this->assertSame(false, $this->preCheckoutAnswer($bot)[0]);
    }

    /**
     * The customer pays the invoice they were SHOWN. A seller who changes the rate between the
     * invoice being posted and the tap must not be able to take a different number of stars.
     */
    public function test_a_total_that_does_not_match_the_quoted_invoice_is_refused(): void
    {
        [$tenant, , $payment] = $this->world();

        $bot = $this->preCheckout($tenant, $payment, 39);

        [$ok, $why] = $this->preCheckoutAnswer($bot);
        $this->assertFalse($ok);
        $this->assertStringContainsString('تغییر کرده', (string) $why);
    }

    /** The order's total went up after the invoice was drawn (a bump, a code taken off): refused here, for free. */
    public function test_an_invoice_its_order_outgrew_is_refused(): void
    {
        [$tenant, $order, $payment] = $this->world();
        $order->update(['amount' => 700000]);

        $bot = $this->preCheckout($tenant, $payment, 40);

        [$ok, $why] = $this->preCheckoutAnswer($bot);
        $this->assertFalse($ok);
        $this->assertStringContainsString('تغییر کرده', (string) $why);
    }

    /** …and stars spent on one anyway build nothing at the old figure. */
    public function test_stars_paid_on_an_invoice_its_order_outgrew_fulfil_nothing(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $order->update(['amount' => 700000]);

        $bot = $this->paid($tenant, $payment, 40, charge: 'tg-charge-stale');

        $this->assertSame('pending', $order->fresh()->status, 'sold at 600,000 for a 700,000 order');
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $texts = $this->sentTexts($bot);
        $this->assertEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'به‌زودی فعال')));

        // The stars are spent: their Toman is the customer's wallet money, and the shop hears it once —
        // not «credit the wallet» beside «not confirmed» with a retry that would refuse.
        $this->assertSame(600000, (int) $order->botUser->fresh()->wallet_balance);
        $this->assertCount(1, array_filter($texts, fn (string $t) => str_contains($t, 'به کیف پول شما اضافه شد')));
        $this->assertCount(1, array_filter($texts, fn (string $t) => str_contains($t, 'فاکتور کنارگذاشته')));
        $this->assertEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'پرداخت استارز تأیید نشد')));
    }

    /** Stars spent on a payment retired after pre-checkout: nothing to deliver, so no «🔄 تلاش مجدد». */
    public function test_stars_on_an_order_that_cannot_be_retried_offer_no_retry(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $payment->update(['status' => 'failed']);

        $bot = $this->paid($tenant, $payment, 40, charge: 'tg-charge-retired');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNotEmpty(array_filter($this->sentTexts($bot), fn (string $t) => str_contains($t, 'پرداخت استارز تأیید نشد')));
        foreach ($bot->getRequestHistory() as $r) {
            $this->assertStringNotContainsString('provretry', urldecode(TelegramRequests::raw($r['request'] ?? null)));
        }
    }

    /** Whatever the reason, the query is ANSWERED — an unanswered one is a ten-second spinner. */
    public function test_every_refusal_still_answers_within_the_one_call(): void
    {
        [$tenant, $order, $payment] = $this->world();
        $order->update(['status' => 'canceled']);

        $bot = $this->preCheckout($tenant, $payment, 40);

        $this->assertNotNull($this->preCheckoutAnswer($bot), 'answerPreCheckoutQuery was never called');
    }

    // ── successful_payment: the stars are already spent ─────────────────

    public function test_a_paid_invoice_confirms_the_payment_and_fulfils_the_order(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id,
        ]);
    }

    /**
     * `telegram_payment_charge_id` is the ONLY handle that can ever refund a Stars payment —
     * refundStarPayment takes it and nothing else — so losing it loses the ability to undo the sale.
     */
    public function test_the_charge_id_is_kept_as_the_payments_reference(): void
    {
        Queue::fake();
        [$tenant, , $payment] = $this->world();

        $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');

        $fresh = $payment->fresh();
        $this->assertSame('tg-charge-1', $fresh->external_ref);
        $this->assertSame('tg-charge-1', $fresh->payload['reference_id'] ?? null);
    }

    public function test_the_buyer_is_told_and_offered_their_services(): void
    {
        Queue::fake();
        [$tenant, , $payment] = $this->world();

        $bot = $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');

        $texts = $this->sentTexts($bot);
        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'پرداخت با استارز انجام شد')));
        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'به‌زودی فعال')));
    }

    /** Telegram re-delivers updates; the sale has to happen exactly once. */
    public function test_a_redelivered_payment_fulfils_once(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');
        $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');

        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(
            1,
            AuditLog::where('action', 'payment.approved')->where('subject_id', $payment->id)->count(),
        );
    }

    /**
     * Stars spent on an order that was settled another way between pre-checkout and the payment
     * (the wallet, a second Stars invoice). Nothing confirms this payment, so «سرویس شما به‌زودی فعال
     * می‌شود» is a promise about nothing and the shop — the only one who can hand the stars back —
     * must hear about it.
     */
    public function test_stars_paid_onto_an_already_settled_order_alert_the_shop(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $order->update(['status' => 'paid']);

        $bot = $this->paid($tenant, $payment, 40, charge: 'tg-charge-9');

        $this->assertSame('pending', $payment->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $texts = $this->sentTexts($bot);
        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'پرداخت استارز تأیید نشد')));
        $this->assertEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'به‌زودی فعال')));
        // Nothing is left to deliver on a settled order: the shop is told to give the stars back,
        // not offered a «🔄 تلاش مجدد برای تحویل» that would only re-run the order already paid.
        $this->assertNotEmpty(array_filter($texts, fn (string $t) => str_contains($t, 'از راه دیگری پرداخت شده')));
        foreach ($bot->getRequestHistory() as $r) {
            $this->assertStringNotContainsString('provretry', urldecode(TelegramRequests::raw($r['request'] ?? null)));
        }
    }

    /**
     * Stars that do not match the invoice. The money is already gone, so this cannot be a silent
     * drop: the shop has to be told, because nothing else will ever notice.
     */
    public function test_a_total_that_does_not_match_the_invoice_alerts_the_shop_and_confirms_nothing(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $bot = $this->paid($tenant, $payment, 5, charge: 'tg-charge-1');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertNotEmpty(
            array_filter($this->sentTexts($bot), fn (string $t) => str_contains($t, 'پرداخت استارز تأیید نشد')),
            'the admins hear about stars that were spent without a sale',
        );
    }

    /** The invoice message can be paid twice. The first charge keeps its refund handle; the second goes straight back. */
    public function test_a_second_charge_on_a_paid_invoice_is_handed_back_and_never_replaces_the_first(): void
    {
        Queue::fake();
        [$tenant, , $payment] = $this->world();
        $this->paid($tenant, $payment, 40, charge: 'tg-charge-1');

        $bot = $this->paid($tenant, $payment, 40, charge: 'tg-charge-2', telegramSays: true);
        $again = $this->paid($tenant, $payment, 40, charge: 'tg-charge-2');

        $this->assertSame('tg-charge-1', $payment->fresh()->external_ref);
        $this->assertSame(['tg-charge-2'], $this->refunds($bot));
        $this->assertSame([], $this->refunds($again), 'a redelivered update refunds nothing more');
        $this->assertSame('confirmed', $payment->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_stars_that_bought_nothing_are_handed_back_by_an_admin_once(): void
    {
        Queue::fake();
        [$tenant, , $payment] = $this->world();
        $alert = $this->paid($tenant, $payment, 5, charge: 'tg-charge-1');
        $this->assertStringContainsString("starback:{$payment->id}", $this->raw($alert));

        $customer = $this->botFor(['update_id' => 3, 'callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => 'x', 'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 555, 'type' => 'private']]]]);
        $this->onScreen(StarsScreen::class, 'starsBack', $customer, $tenant, $payment->id);
        $this->assertSame([], $this->refunds($customer), 'a customer cannot press it');

        $press = fn (): Nutgram => $this->botFor(['update_id' => 4, 'callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => 'x', 'from' => ['id' => 9001, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 9001, 'type' => 'private']]]]);
        $admin = $press();
        $this->onScreen(StarsScreen::class, 'askStarsBack', $admin, $tenant, $payment->id);
        $this->assertStringContainsString("starbackok:{$payment->id}", $this->raw($admin));
        $this->assertSame([], $this->refunds($admin), 'asking moves nothing');

        $refused = $press()->willReceive([], ok: false);
        $this->onScreen(StarsScreen::class, 'starsBack', $refused, $tenant, $payment->id);
        $this->assertSame('pending', $payment->fresh()->status, 'Telegram refused: they can still be handed back');

        $done = $press()->willReceive(true);
        $this->onScreen(StarsScreen::class, 'starsBack', $done, $tenant, $payment->id);
        $this->onScreen(StarsScreen::class, 'starsBack', $done, $tenant, $payment->id);

        $this->assertSame(['tg-charge-1'], $this->refunds($done), 'once, however often it is pressed');
        $this->assertSame('failed', $payment->fresh()->status, 'nothing is left behind the invoice to approve');
        $this->assertSame(1, AuditLog::where('action', 'stars.returned')->count());
    }

    /** @return list<string> the charges Telegram was asked to refund */
    private function refunds(Nutgram $bot): array
    {
        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'refundStarPayment')) {
                $out[] = (string) (TelegramRequests::decode($r['request'])['telegram_payment_charge_id'] ?? '');
            }
        }

        return $out;
    }

    private function raw(Nutgram $bot): string
    {
        return implode("\n", array_map(fn ($r) => isset($r['request']) ? urldecode(TelegramRequests::raw($r['request'])) : '', $bot->getRequestHistory()));
    }

    /** A payload for another shop's payment must not settle anything here either. */
    public function test_a_payment_from_another_shop_settles_nothing(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();
        $other = $this->shop('other');

        $this->paid($tenant, $payment, 40, charge: 'c', payload: Stars::payload($other->id, $payment->id));

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    /** A successful_payment with no charge id is not a confirmation. */
    public function test_a_payment_with_no_charge_id_confirms_nothing(): void
    {
        Queue::fake();
        [$tenant, $order, $payment] = $this->world();

        $bot = $this->paid($tenant, $payment, 40, charge: '');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNotEmpty(
            array_filter($this->sentTexts($bot), fn (string $t) => str_contains($t, 'پرداخت استارز تأیید نشد')),
        );
    }

    // ── the provider's own reading of the update ────────────────────────

    public function test_the_provider_prices_the_order_and_stamps_the_rate_it_used(): void
    {
        [$tenant, , $payment] = $this->world(amount: 600000);
        $payment->update(['payload' => []]);

        $invoice = app(PaymentManager::class)->forRail('stars')->createInvoice($payment->fresh());

        $fresh = $payment->fresh();
        $this->assertSame(40, $fresh->payload['stars']);
        $this->assertSame(self::RATE, $fresh->payload['stars_rate']);
        $this->assertSame(40.0, (float) $fresh->foreign_amount, 'the reports need the star figure too');
        $this->assertSame('XTR', $fresh->foreign_currency);
        $this->assertSame(self::RATE, (int) $fresh->fx_rate);
        $this->assertSame(Stars::payload($tenant->id, $payment->id), $invoice->raw['payload']);
    }

    /** A shop that never priced a star cannot be paid in them, and says so rather than charging 0. */
    public function test_an_unpriced_shop_produces_no_stars_invoice(): void
    {
        [$tenant, , $payment] = $this->world();
        Stars::setRate($tenant, 0);

        $invoice = app(PaymentManager::class)->forRail('stars')->createInvoice($payment->fresh());

        $this->assertNull($invoice->raw['stars'] ?? null);
        $this->assertStringContainsString('در دسترس نیست', (string) $invoice->instructions);
    }

    /** There is nothing to poll: Telegram tells us once, and that is the whole protocol. */
    public function test_verify_reports_the_rows_own_state_rather_than_inventing_one(): void
    {
        [, , $payment] = $this->world();
        $payment->update(['status' => 'confirmed', 'external_ref' => 'tg-charge-1']);

        $result = app(PaymentManager::class)->forRail('stars')->verify($payment->fresh());

        $this->assertSame('confirmed', $result->status);
        $this->assertSame('tg-charge-1', $result->externalRef);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * Run a pre_checkout_query through the screen and hand back the bot that answered it.
     */
    private function preCheckout(Tenant $tenant, Payment $payment, int $stars, ?string $payload = null): Nutgram
    {
        $bot = $this->botFor([
            'update_id' => 1,
            'pre_checkout_query' => [
                'id' => 'pcq-1',
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'B'],
                'currency' => Stars::CURRENCY,
                'total_amount' => $stars,
                'invoice_payload' => $payload ?? Stars::payload($tenant->id, $payment->id),
            ],
        ]);

        $this->onScreen(StarsScreen::class, 'preCheckout', $bot, $tenant);

        return $bot;
    }

    /** Run a successful_payment through the screen and hand back the bot that handled it. */
    private function paid(Tenant $tenant, Payment $payment, int $stars, string $charge, ?string $payload = null, bool $telegramSays = false): Nutgram
    {
        $bot = $this->botFor([
            'update_id' => 2,
            'message' => [
                'message_id' => 10,
                'date' => time(),
                'chat' => ['id' => 555, 'type' => 'private'],
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'B'],
                'successful_payment' => [
                    'currency' => Stars::CURRENCY,
                    'total_amount' => $stars,
                    'invoice_payload' => $payload ?? Stars::payload($tenant->id, $payment->id),
                    'telegram_payment_charge_id' => $charge,
                    'provider_payment_charge_id' => '',
                ],
            ],
        ]);

        // Its first answer, which is the refund's; without it the fake answers a random yes or no.
        if ($telegramSays) {
            $bot->willReceive(true);
        }
        $this->onScreen(StarsScreen::class, 'paid', $bot, $tenant);

        return $bot;
    }

    /**
     * One fake bot with the update actually running on it.
     *
     * `Nutgram::fake($update)` only ARMS the update — it becomes the bot's current update when the
     * bot runs, and until then `$bot->preCheckoutQuery()` is null. A screen driven without this
     * takes its «nothing to do here» exit and the test passes on an empty run.
     */
    private function botFor(array $update): Nutgram
    {
        $bot = Nutgram::fake($update);
        $bot->run();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();

        return $bot;
    }

    /**
     * What the shop answered Telegram's «may this go ahead?».
     *
     * @return array{0:bool,1:?string}|null null when the query was never answered at all
     */
    private function preCheckoutAnswer(Nutgram $bot): ?array
    {
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'answerPreCheckoutQuery')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);

            return [(bool) ($body['ok'] ?? false), $body['error_message'] ?? null];
        }

        return null;
    }

    /** @return list<string> */
    private function sentTexts(Nutgram $bot): array
    {
        $texts = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $texts[] = (string) (is_array($body) ? ($body['text'] ?? '') : '');
        }

        return $texts;
    }

    private function shop(string $slug): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => ucfirst($slug), 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok-'.$slug, 'bot_username' => $slug.'bot',
            'branding' => ['admin_ids' => [9001]],
            'payment_config' => ['stars' => ['rate' => self::RATE]],
        ]);
    }

    /**
     * A shop, a pending order, and a Stars payment already priced the way the invoice priced it.
     *
     * @return array{Tenant, Order, Payment}
     */
    private function world(int $amount = 600000): array
    {
        $tenant = $this->shop('acme');
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'stars', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending',
            'payload' => ['stars' => Stars::forToman($tenant, $amount), 'stars_rate' => self::RATE],
        ]);

        return [$tenant, $order, $payment];
    }
}
