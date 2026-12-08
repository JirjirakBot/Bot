<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «این سری ساخته میشه ولی ارسال نمیشه برای کاربر» — a seller, about the free-service referral reward.
 *
 * The service WAS built and the referrer WAS sent something; what they were sent was
 * «✅ سرویس شما با موفقیت فعال شد» — the purchase-activation text, for a purchase they never made.
 * Nothing in it said they had been rewarded, what for, or that it was free. The two other payout
 * modes have said so since they shipped («🎁 پاداش معرفی دوستان», on the volume and days branches of
 * ProvisionAccountJob::notifyCustomer); the mode that hands over a whole service — the largest of
 * the three — had no branch at all, so from the seller's side it was indistinguishable from a reward
 * that never arrived.
 *
 * The file pins the whole payout, end to end, because the parts that were already right had no test
 * either: the referrer is the recipient, it is THEIR config that is delivered, and the shop is not
 * told it made a zero-Toman sale.
 */
class ReferralServiceRewardDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4100;

    private const REFERRER = 4101;

    private const BUYER = 4102;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function bot(): Nutgram
    {
        return $this->fakeBot;
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,panel:Panel,referrer:BotUser,buyer:BotUser} */
    private function world(array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'rsr', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RSR', 'bot_username' => 'rsrbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۱۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'Reza']);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Bahar',
            'referrer_id' => $referrer->id,
        ]);

        return compact('tenant', 'plan', 'location', 'panel', 'referrer', 'buyer');
    }

    /** The shop pays its referrers with a whole free service, as the seller configured it. */
    private function payingInServices(array $over = []): array
    {
        $w = $this->world(['referral_reward_mode' => 'config']);
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, array_merge([
            'referral_reward_plan_id' => $w['plan']->id,
        ], $over))]);
        $w['tenant']->refresh();

        return $w;
    }

    /** The referred friend's first purchase — the event the whole reward hangs off. */
    private function friendBuys(array $w): void
    {
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'tracking_number' => 'TRK-RSR', 'meta' => ['location_id' => $w['location']->id],
        ]);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 200000, 'currency' => 'IRT',
        ]);
        app(OrderService::class)->markPaid($order);
    }

    private function rewardOrder(array $w): ?Order
    {
        return Order::where('bot_user_id', $w['referrer']->id)->get()
            ->first(fn (Order $o): bool => (bool) ($o->meta['referral_config'] ?? false));
    }

    /** Every request the shop's bot was asked to make, as one string. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->bot()->getRequestHistory() as $h) {
            $req = $h['request'] ?? null;
            if (! $req) {
                continue;
            }
            $body = $req->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $out .= (string) $body."\n";
        }

        return $out;
    }

    /** The bodies of every request addressed to one chat. */
    private function sentTo(int $telegramId): string
    {
        $out = '';
        foreach ($this->bot()->getRequestHistory() as $h) {
            $req = $h['request'] ?? null;
            if (! $req) {
                continue;
            }
            $body = $req->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $raw = (string) $body;
            if (preg_match('/"chat_id":\s*"?'.$telegramId.'\b/', $raw) === 1
                || preg_match('/name="chat_id"\r?\n\r?\n'.$telegramId.'\r?\n/', $raw) === 1) {
                $out .= $raw."\n";
            }
        }

        return $out;
    }

    // ── what the referrer is told ───────────────────────────────────────

    /**
     * The message that was missing. A referrer who bought nothing was handed a purchase
     * confirmation and a config, and was never told either fact: that it was a reward, or that a
     * friend's purchase had earned it.
     */
    public function test_the_referrer_is_told_the_service_is_a_reward_and_not_a_purchase(): void
    {
        $w = $this->payingInServices();

        $this->friendBuys($w);

        $mine = $this->sentTo(self::REFERRER);
        $this->assertStringContainsString('پاداش معرفی دوستان', $mine, 'nothing said what this service was for');
        $this->assertStringContainsString('رایگان', $mine, 'nor that they owe nothing for it');
        $this->assertStringNotContainsString(
            'سرویس شما با موفقیت فعال شد',
            $mine,
            'the purchase-activation text is for somebody who bought something',
        );
    }

    /** …and the config itself still arrives, which is the half that was already right. */
    public function test_the_referrer_receives_their_own_configuration(): void
    {
        $w = $this->payingInServices();

        $this->friendBuys($w);

        $account = Account::where('bot_user_id', $w['referrer']->id)->first();
        $this->assertNotNull($account, 'the reward built no service at all');

        $mine = $this->sentTo(self::REFERRER);
        $this->assertStringContainsString((string) $account->subscription_url, $mine, 'their own link, not the buyer\'s');
        $this->assertStringContainsString('لینک اشتراک', $mine);
    }

    /** The buyer's own delivery is untouched: they bought, so they get the purchase text. */
    public function test_the_friend_who_actually_bought_still_gets_the_purchase_message(): void
    {
        $w = $this->payingInServices();

        $this->friendBuys($w);

        $theirs = $this->sentTo(self::BUYER);
        $this->assertStringContainsString('سرویس شما با موفقیت فعال شد', $theirs);
        $this->assertStringNotContainsString('پاداش معرفی', $theirs);
    }

    /**
     * A giveaway is not a sale. Without its own branch the shop was told «🛒 خرید جدید · ۰ تومان»
     * about a service nobody bought — the same reason the two gift shapes beside it are excluded.
     */
    public function test_the_shop_is_not_told_it_made_a_zero_toman_sale(): void
    {
        $w = $this->payingInServices();

        $this->friendBuys($w);

        $admin = $this->sentTo(self::ADMIN);
        // The friend's real purchase is still announced — once, for the one sale that happened.
        $this->assertStringContainsString('خرید جدید', $admin);
        $this->assertSame(1, substr_count($admin, 'خرید جدید'), 'one sale happened, so one alert');
        $this->assertStringNotContainsString('مبلغ پرداختی: <b>0</b>', $admin, 'nobody paid zero for anything');
        $this->assertStringNotContainsString('روش پرداخت: —', $admin);
    }

    // ── the cash figure is a fallback, not a gate ───────────────────────

    /**
     * A shop paying in services has no reason to keep a Toman figure, and zeroes it. That zero used
     * to switch off the entire referral programme before the configured mode was ever reached.
     */
    public function test_a_zero_cash_amount_does_not_switch_off_the_service_reward(): void
    {
        $w = $this->payingInServices(['referral_reward' => 0, 'referral_percent' => 0]);

        $this->friendBuys($w);

        $this->assertNotNull($this->rewardOrder($w), 'the reward was never created');
        $this->assertNotNull(
            Account::where('bot_user_id', $w['referrer']->id)->first(),
            'the referrer earned a service and got nothing',
        );
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance, 'they were paid in service, not cash');
    }

    /** Cash mode with no amount set is still «nothing to pay», and must not burn the one-time claim. */
    public function test_cash_mode_with_no_amount_pays_nothing_and_keeps_the_claim(): void
    {
        $w = $this->world(['referral_reward' => 0, 'referral_percent' => 0]);

        $this->friendBuys($w);

        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);
        $this->assertFalse(
            (bool) ($w['buyer']->fresh()->meta['referral_rewarded'] ?? false),
            'nothing was paid, so nothing should have been claimed',
        );
    }

    /**
     * Nothing deliverable and no cash floor: the claim is handed back rather than burnt.
     *
     * The flag exists to stop a referrer being paid twice, and nobody has been paid once. Left
     * burnt, the seller fixes their settings and the reward they owed is gone for good.
     */
    public function test_an_undeliverable_reward_with_no_cash_floor_returns_the_claim_and_warns_the_shop(): void
    {
        $w = $this->payingInServices(['referral_reward' => 0, 'referral_percent' => 0]);
        $w['plan']->update(['is_active' => false]);   // the gift plan the seller switched off

        $this->friendBuys($w);

        $this->assertNull($this->rewardOrder($w));
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);
        $this->assertFalse(
            (bool) ($w['buyer']->fresh()->meta['referral_rewarded'] ?? false),
            'the claim must come back when nobody was paid',
        );

        $admin = $this->sentTo(self::ADMIN);
        $this->assertStringContainsString('پاداش معرفی پرداخت نشد', $admin);
        $this->assertStringContainsString('admin:refreward', $admin, 'and the way to fix it');
    }

    /** With a cash floor, an undeliverable reward still pays — unchanged, and still claimed once. */
    public function test_an_undeliverable_reward_still_falls_back_to_cash(): void
    {
        $w = $this->payingInServices(['referral_reward' => 15000, 'referral_percent' => 0]);
        $w['plan']->update(['is_active' => false]);

        $this->friendBuys($w);

        $this->assertSame(15000, (int) $w['referrer']->fresh()->wallet_balance);
        $this->assertTrue((bool) ($w['buyer']->fresh()->meta['referral_rewarded'] ?? false));
        $this->assertStringNotContainsString('پاداش معرفی پرداخت نشد', $this->sent());
    }

    // ── delivery is not provisioning ────────────────────────────────────

    /**
     * The mechanism behind «ساخته میشه ولی ارسال نمیشه», and behind the duplicate accounts that
     * came with it.
     *
     * The three notifications used to sit inside the try that wraps provisioning. Any throw from
     * one of them marked a LIVE order `failed` and re-threw, so the queue ran provision() again
     * against the panel — which on a panel that mints a fresh credential per create hands the
     * customer a config that has already stopped working. Here the delivery is made impossible
     * (the bot's token is pulled out from under it) and the order must still be `active`.
     */
    public function test_a_delivery_that_cannot_be_made_does_not_fail_a_service_that_exists(): void
    {
        $w = $this->payingInServices();
        $reward = $this->rewardFor($w);

        // The referrer has blocked the bot — the ordinary way a delivery fails, and the one the
        // shop cannot see from anywhere.
        $this->refuseNextSends();

        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));

        $fresh = $reward->fresh();
        $this->assertSame('active', $fresh->status, 'the service exists; the order is not a failure');
        $this->assertNotNull(Account::where('order_id', $reward->id)->first());
    }

    /**
     * …and the shop is told, because nothing else in the panel can say it.
     *
     * The order reads «فعال» and the service reads «active» on every screen the seller has, so
     * «مشتری می‌گوید چیزی دریافت نکرده» had no answer anywhere: the config sat in the database and
     * nobody knew it had never left.
     */
    public function test_an_undelivered_config_is_recorded_and_reported_to_the_shop(): void
    {
        $w = $this->payingInServices();
        $reward = $this->rewardFor($w);

        $this->refuseNextSends();
        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));

        $failure = $reward->fresh()->meta['delivery_failed'] ?? null;
        $this->assertIsArray($failure, 'nothing recorded that the customer was never reached');
        $this->assertSame('customer', $failure['step']);

        $account = Account::where('order_id', $reward->id)->firstOrFail();
        $alert = $this->sentTo(self::ADMIN);
        $this->assertStringContainsString('ساخته شد ولی تحویل نشد', $alert);
        $this->assertStringContainsString("asvcsend:{$account->id}", $alert, 'and the ADMIN\'s resend, not the customer-scoped one');
        $this->assertStringNotContainsString("svclink:{$account->id}", $alert, 'that button does nothing for an operator');
    }

    /**
     * Telegram refuses the next several sends — «Forbidden: bot was blocked by the user».
     *
     * A refusal, not an exception: this is what a blocked bot, a stale chat id or an exhausted rate
     * budget all look like from inside the application, and it is the shape the delivery used to
     * report as success.
     */
    private function refuseNextSends(int $n = 20): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->fakeBot->willReceive(['error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], ok: false);
        }
    }

    /** Tap a button as somebody, through the real handler table. */
    private function tap(Tenant $tenant, string $data, int $from, bool $refuse = false): string
    {
        $bot = Nutgram::fake();
        if ($refuse) {
            for ($i = 0; $i < 20; $i++) {
                $bot->willReceive(['error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], ok: false);
            }
        }
        BotFactory::fakeUsing(fn () => $bot);
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        try {
            $bot->processUpdate($hydrator->hydrate([
                'update_id' => random_int(1000, 99999),
                'callback_query' => [
                    'id' => '1', 'chat_instance' => '1', 'data' => $data,
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                    'message' => [
                        'message_id' => 1, 'date' => 1000,
                        'chat' => ['id' => $from, 'type' => 'private'],
                        'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                    ],
                ],
            ], Update::class));
        } catch (\Throwable $e) {
            // With `$refuse` on, the fake refuses EVERY call — answerCallbackQuery included, and
            // that one does not go through TelegramSender, so it is not caught. A property of the
            // fake, not of the screen: what the screen did is in the history and the audit log.
            if (! $refuse) {
                throw $e;
            }
        }
        BotFactory::fakeUsing(fn () => $this->fakeBot);

        $out = '';
        foreach ($bot->getRequestHistory() as $h) {
            $req = $h['request'] ?? null;
            if (! $req) {
                continue;
            }
            $body = $req->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $out .= (string) $body."\n";
        }

        return $out;
    }

    /** A reward order in the shape grantFreeService() writes it, ready to provision. */
    private function rewardFor(array $w): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['referrer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['referral_config' => true, 'location_id' => $w['location']->id],
        ]);
    }

    // ── the tool the alert is worth nothing without ─────────────────────

    /**
     * «📤 ارسال دوبارهٔ کانفیگ به مشتری» — the admin's own resend.
     *
     * Telling the shop a config never arrived is only half a feature; the other half is being able
     * to do something about it. The customer's «🔗 لینک و QR» cannot be it: `ServiceScreen::account()`
     * scopes to the REQUESTING customer on purpose, because the id in a callback is whatever the
     * sender typed — so an operator tapping it gets nothing at all.
     */
    public function test_an_admin_can_send_the_config_to_the_customer_again(): void
    {
        $w = $this->payingInServices();
        $this->friendBuys($w);
        $account = Account::where('bot_user_id', $w['referrer']->id)->firstOrFail();

        $body = $this->tap($w['tenant'], "asvcsend:{$account->id}", from: self::ADMIN);

        $this->assertStringContainsString('فرستاده شد', $body);
        $this->assertStringContainsString('"chat_id":'.self::REFERRER, $this->sentTo(self::REFERRER).$body);
        $this->assertNotNull(
            AuditLog::where('tenant_id', $w['tenant']->id)->where('action', 'service.config_resent')->first(),
            'a resend is a thing that happened to somebody\'s service',
        );
    }

    /** It goes to the OWNER, never to whoever tapped it. */
    public function test_the_resend_reaches_the_owner_and_not_the_operator(): void
    {
        $w = $this->payingInServices();
        $this->friendBuys($w);
        $account = Account::where('bot_user_id', $w['referrer']->id)->firstOrFail();

        $this->tap($w['tenant'], "asvcsend:{$account->id}", from: self::ADMIN);

        $this->assertStringContainsString((string) $account->subscription_url, $this->sentTo(self::REFERRER));
        $this->assertStringNotContainsString((string) $account->subscription_url, $this->sentTo(self::ADMIN));
    }

    /** A resend that Telegram refuses says so, rather than reporting a delivery that did not happen. */
    public function test_a_refused_resend_is_reported_as_refused(): void
    {
        $w = $this->payingInServices();
        $this->friendBuys($w);
        $account = Account::where('bot_user_id', $w['referrer']->id)->firstOrFail();

        $this->tap($w['tenant'], "asvcsend:{$account->id}", from: self::ADMIN, refuse: true);

        // The audit row is the durable record, written from the SAME outcome the operator is
        // shown — so pinning it pins both.
        $log = AuditLog::where('tenant_id', $w['tenant']->id)
            ->where('action', 'service.config_resent')->latest('id')->firstOrFail();
        $this->assertFalse((bool) $log->changes['delivered'], 'a refused send must not be recorded as delivered');
    }

    /** …and a resend that lands clears the «تحویل نشد» flag, so the record is not left lying. */
    public function test_a_successful_resend_clears_the_undelivered_flag(): void
    {
        $w = $this->payingInServices();
        $reward = $this->rewardFor($w);
        $this->refuseNextSends();
        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));
        $this->assertIsArray($reward->fresh()->meta['delivery_failed'] ?? null);

        $account = Account::where('order_id', $reward->id)->firstOrFail();
        $this->tap($w['tenant'], "asvcsend:{$account->id}", from: self::ADMIN);

        $this->assertNull($reward->fresh()->meta['delivery_failed'] ?? null);
    }

    /** A customer cannot use the admin's resend to push a config into somebody else's chat. */
    public function test_a_customer_cannot_use_the_admin_resend(): void
    {
        $w = $this->payingInServices();
        $this->friendBuys($w);
        $account = Account::where('bot_user_id', $w['referrer']->id)->firstOrFail();
        $before = strlen($this->sent());

        $this->tap($w['tenant'], "asvcsend:{$account->id}", from: self::BUYER);

        $this->assertStringNotContainsString('فرستاده شد ✅', substr($this->sent(), $before));
    }

    /** A second run over a finished order is a no-op, so a retry can never rebuild the account. */
    public function test_a_replayed_job_does_not_rebuild_a_finished_order(): void
    {
        $w = $this->payingInServices();
        $this->friendBuys($w);
        $reward = $this->rewardOrder($w);
        $before = Account::where('order_id', $reward->id)->firstOrFail();

        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));

        $this->assertSame(1, Account::where('order_id', $reward->id)->count(), 'one order, one service');
        $this->assertSame($before->external_id, Account::where('order_id', $reward->id)->first()->external_id);
    }
}
