<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Support\Stars;
use App\Support\StarSubscriptions;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⭐ تمدید ماهانه خودکار با استارز» — a Telegram Stars subscription renewing one service every 30
 * days. Driven through BotHandlers the way Telegram's updates arrive: the offer, pre-checkout, every
 * monthly `successful_payment`, the `subscription` update, and the customer's own cancel.
 */
class StarSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9001;

    private const BUYER = 555;

    private const RATE = 15000;

    private Tenant $tenant;

    private Plan $plan;

    private Account $account;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'subs', 'name' => 'Subs', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => '1:SUBS', 'bot_username' => 'subsbot',
            'branding' => ['name' => 'Subs', 'admin_ids' => [self::ADMIN]],
            'payment_config' => ['stars' => ['rate' => self::RATE]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 300000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $this->plan->locations()->attach($location->id);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 300000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $order->id, 'external_id' => 'b_1',
            'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 50,
            'expires_at' => now()->addDays(5), 'status' => 'active',
        ]);
    }

    /** 300,000 Toman at 15,000 a star. */
    private const STARS = 20;

    // ── the offer ───────────────────────────────────────────────────────

    public function test_a_thirty_day_service_is_offered_the_subscription_and_a_ninety_day_one_is_not(): void
    {
        $card = $this->text($this->tap("svcmore:{$this->account->id}"));
        $this->assertStringContainsString("svcstarsub:{$this->account->id}", $card);

        $this->plan->update(['duration_days' => 90]);
        $this->assertStringNotContainsString("svcstarsub:{$this->account->id}", $this->text($this->tap("svcmore:{$this->account->id}")),
            'a 30-day charge cannot honestly renew a 90-day plan');

        $this->plan->update(['duration_days' => 30]);
        $this->tenant->update(['payment_config' => []]);
        $this->assertStringNotContainsString("svcstarsub:{$this->account->id}", $this->text($this->tap("svcmore:{$this->account->id}")),
            'not without a Stars rate');
    }

    public function test_the_offer_makes_a_thirty_day_subscription_link_at_the_renewal_price(): void
    {
        $calls = $this->tap("svcstarsub:{$this->account->id}");

        $link = $this->sent($calls, 'createInvoiceLink');
        $this->assertNotNull($link, 'a subscription is only possible through an invoice link');
        $this->assertSame(StarSubscriptions::PERIOD, (int) $link['subscription_period']);
        $this->assertSame(Stars::CURRENCY, $link['currency']);
        $this->assertSame(self::STARS, (int) $link['prices'][0]['amount']);
        $this->assertSame(StarSubscriptions::payload($this->tenant->id, $this->account->id), $link['payload']);

        $this->assertSame(self::STARS, (int) StarSubscriptions::of($this->account->fresh())['quote']['stars'], 'the quote pre-checkout will hold it to');
        $this->assertStringContainsString('"url"', $this->text($calls), 'the screen carries the link as a button');
    }

    // ── pre-checkout ────────────────────────────────────────────────────

    public function test_pre_checkout_holds_the_first_payment_to_the_quote(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");

        $this->assertSame([true, null], $this->preCheckout(self::STARS));
        $this->assertFalse($this->preCheckout(self::STARS + 5)[0], 'a different amount is refused');

        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'O']);
        $this->assertFalse($this->preCheckout(self::STARS, from: (int) $other->telegram_id)[0], 'somebody else\'s service is refused');
    }

    // ── the charges ─────────────────────────────────────────────────────

    public function test_the_first_charge_renews_the_service_and_records_the_subscription(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->account->update(['meta' => array_merge($this->account->fresh()->meta ?? [], ['auto_renew' => true])]);

        $calls = $this->charge('ch-1', first: true);

        $order = Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->sole();
        $this->assertNotSame('pending', $order->status, 'the renewal went forward');
        $payment = Payment::where('external_ref', 'ch-1')->sole();
        $this->assertSame('stars', $payment->rail);
        $this->assertSame('confirmed', $payment->status);
        $this->assertSame(300000, (int) $payment->amount, 'the books record the quoted price');

        $sub = StarSubscriptions::of($this->account->fresh());
        $this->assertSame(StarSubscriptions::ACTIVE, $sub['state']);
        $this->assertSame('ch-1', $sub['charge']);
        $this->assertFalse((bool) ($this->account->fresh()->meta['auto_renew'] ?? false), 'wallet auto-renew is off: one renewal path at a time');
        $this->assertStringContainsString('اشتراک ماهانه فعال شد', $this->text($calls));
    }

    public function test_a_redelivered_charge_renews_once_and_each_month_renews_again(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");

        $this->charge('ch-1', first: true);
        $this->charge('ch-1', first: true);
        $this->assertSame(1, Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->count(), 'one charge, one renewal');

        $this->charge('ch-2', first: false);
        $this->assertSame(2, Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->count(), 'next month renews again');
        $this->assertSame('ch-1', StarSubscriptions::of($this->account->fresh())['charge'], 'the subscription keeps the id Telegram knows it by');
    }

    /**
     * Last month's renewal is still queued when this month's charge lands. The stars are already taken
     * and the subscription is the service's one renewal path, so it renews — confirmed, not built
     * through a back door with its payment left pending for ever.
     */
    public function test_a_charge_while_last_months_renewal_is_still_queued_confirms_and_renews(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);
        $this->assertSame('paid', Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->sole()->status, 'queued');

        $this->charge('ch-2', first: false);

        $payment = Payment::where('external_ref', 'ch-2')->sole();
        $this->assertSame('confirmed', $payment->status);
        $this->assertNotSame('pending', $payment->order->status);
    }

    /** Whatever approve() refuses is not built behind its back. */
    public function test_a_charge_approve_refuses_is_not_built(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->mock(PaymentReviewService::class)->shouldReceive('approve')
            ->andReturnUsing(fn (Payment $p) => ['processed' => false, 'payment' => $p, 'order' => $p->order, 'topup' => false, 'cashback' => null, 'order_settled' => true]);

        $text = $this->text($this->charge('ch-1', first: true));

        $this->assertSame('pending', Payment::where('external_ref', 'ch-1')->sole()->order->status);
        $this->assertStringNotContainsString('تمدید شد', $text, 'no renewal promised that nobody is building');
        $this->assertStringContainsString('تمدید هنوز ثبت نشده', $text);
    }

    /** A month charged for a service that can no longer be renewed: the Stars go back, the subscription ends. */
    public function test_a_charge_for_a_service_that_cannot_be_renewed_is_refunded_and_cancelled(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);
        $this->account->update(['status' => 'disabled']);

        $calls = $this->charge('ch-2', first: false);

        $refund = $this->sent($calls, 'refundStarPayment');
        $this->assertSame('ch-2', $refund['telegram_payment_charge_id'] ?? null);
        $cancel = $this->sent($calls, 'editUserStarSubscription');
        $this->assertSame('ch-1', $cancel['telegram_payment_charge_id'] ?? null);
        $this->assertTrue((bool) $cancel['is_canceled']);
        $this->assertSame(1, Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->count(), 'no renewal for it');
    }

    /** A shop that stops offering Stars for NEW sales has not withdrawn the subscriptions already held. */
    public function test_switching_stars_off_for_new_sales_keeps_renewing_existing_subscribers(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);
        $this->tenant->update(['switches' => ['payment_stars' => false]]);

        $calls = $this->charge('ch-2', first: false);

        $this->assertNull($this->sent($calls, 'refundStarPayment'));
        $this->assertSame(2, Order::where('meta->account_id', $this->account->id)->where('type', 'renew')->count());
    }

    // ── cancelling ──────────────────────────────────────────────────────

    public function test_the_customer_cancels_from_the_card_and_can_take_it_back(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);

        // The state is a line of the card; the way to cancel is in «⚙️ مدیریت سرویس».
        $this->assertStringContainsString("svcstarsubx:{$this->account->id}", $this->text($this->tap("svcmore:{$this->account->id}")));
        $this->assertStringContainsString('اشتراک ماهانه استارز: فعال', $this->text($this->tap("svc:{$this->account->id}")));

        $calls = $this->tap("svcstarsubxok:{$this->account->id}");
        $cancel = $this->sent($calls, 'editUserStarSubscription');
        $this->assertSame('ch-1', $cancel['telegram_payment_charge_id']);
        $this->assertTrue((bool) $cancel['is_canceled']);
        $this->assertSame(StarSubscriptions::CANCELED, StarSubscriptions::of($this->account->fresh())['state']);

        $this->assertStringContainsString("svcstarsubon:{$this->account->id}", $this->text($this->tap("svcmore:{$this->account->id}")));
        $resume = $this->sent($this->tap("svcstarsubon:{$this->account->id}"), 'editUserStarSubscription');
        $this->assertFalse((bool) $resume['is_canceled']);
        $this->assertTrue(StarSubscriptions::active($this->account->fresh()));
    }

    /** Cancelled in Telegram's own settings, or a charge that failed: recorded and said. */
    public function test_telegrams_subscription_update_is_recorded_and_told(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);

        $calls = $this->subscriptionUpdate('failed');
        $this->assertSame(StarSubscriptions::FAILED, StarSubscriptions::of($this->account->fresh())['state']);
        $this->assertStringContainsString('انجام نشد', $this->text($calls));

        $this->subscriptionUpdate('canceled');
        $this->assertSame(StarSubscriptions::CANCELED, StarSubscriptions::of($this->account->fresh())['state']);
    }

    public function test_wallet_auto_renew_cannot_be_switched_on_beside_an_active_subscription(): void
    {
        $this->tap("svcstarsub:{$this->account->id}");
        $this->charge('ch-1', first: true);

        $this->tap("svcauto:{$this->account->id}");

        $this->assertFalse((bool) ($this->account->fresh()->meta['auto_renew'] ?? false));
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /** @return list<array{method:string, body:array}> */
    private function fire(array $update): array
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $update, Update::class));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = ['method' => basename((string) $r['request']->getUri()), 'body' => TelegramRequests::decode($r['request']) ?: []];
            }
        }
        BotFactory::fakeUsing(null);

        return $calls;
    }

    private function tap(string $data, int $from = self::BUYER): array
    {
        return $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'B'],
            'message' => ['message_id' => 9, 'date' => 1000, 'text' => 'x', 'chat' => ['id' => $from, 'type' => 'private']],
        ]]);
    }

    /** @return array{0:bool,1:?string} */
    private function preCheckout(int $stars, int $from = self::BUYER): array
    {
        $calls = $this->fire(['pre_checkout_query' => [
            'id' => 'pcq', 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'B'],
            'currency' => Stars::CURRENCY, 'total_amount' => $stars,
            'invoice_payload' => StarSubscriptions::payload($this->tenant->id, $this->account->id),
        ]]);
        $answer = $this->sent($calls, 'answerPreCheckoutQuery');

        return [(bool) ($answer['ok'] ?? false), $answer['error_message'] ?? null];
    }

    private function charge(string $charge, bool $first): array
    {
        return $this->fire(['message' => [
            'message_id' => random_int(10, 9999), 'date' => time(),
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
            'successful_payment' => [
                'currency' => Stars::CURRENCY, 'total_amount' => self::STARS,
                'invoice_payload' => StarSubscriptions::payload($this->tenant->id, $this->account->id),
                'telegram_payment_charge_id' => $charge, 'provider_payment_charge_id' => '',
                'subscription_expiration_date' => now()->addDays(30)->getTimestamp(),
                'is_recurring' => true, 'is_first_recurring' => $first,
            ],
        ]]);
    }

    private function subscriptionUpdate(string $state): array
    {
        return $this->fire(['subscription' => [
            'user' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
            'invoice_payload' => StarSubscriptions::payload($this->tenant->id, $this->account->id),
            'state' => $state,
        ]]);
    }

    private function sent(array $calls, string $method): ?array
    {
        foreach ($calls as $c) {
            if ($c['method'] === $method) {
                return $c['body'];
            }
        }

        return null;
    }

    private function text(array $calls): string
    {
        return json_encode($calls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
