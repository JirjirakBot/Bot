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
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Grace period (#4), referral-as-free-days (#9), gift-a-service (#7), family bundle (#8),
 * plus the wallet-debit customer notification and the family/gift admin-alert fixes.
 */
class GiftFamilyGraceTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        // One shared fake bot so getRequestHistory() accumulates every DM across the test.
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{tenant:Tenant,panel:Panel,plan:Plan,location:Location,user:BotUser} */
    private function world(array $branding = [], array $planAttrs = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'testbot',
            'branding' => array_merge(['admin_ids' => [999]], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);

        return compact('tenant', 'panel', 'plan', 'location', 'user');
    }

    private function liveAccount(Tenant $tenant, Panel $panel, BotUser $user, array $attrs = []): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 90000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'acc-'.uniqid(), 'used_traffic_bytes' => 0,
            'status' => 'active', 'expires_at' => now()->addDays(10),
        ], $attrs));
    }

    /** @return list<string> bodies of every sendMessage the shared fake bot recorded */
    private function sentMessages(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out[] = TelegramRequests::raw($r['request']);
            }
        }

        return $out;
    }

    /** Give the shared fake bot an incoming update from $telegramId so self::user() resolves. */
    private function actAs(int $telegramId): void
    {
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->fakeBot);
        $update = $hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'R'],
                'text' => '/start',
            ],
        ], Update::class);
        (new ReflectionProperty($this->fakeBot, 'update'))->setValue($this->fakeBot, $update);
    }

    // ── #4 Grace period ─────────────────────────────────────────────────

    public function test_grace_extends_just_expired_account(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u] = $this->world(['grace_days' => 2]);
        $acc = $this->liveAccount($t, $p, $u, ['status' => 'expired', 'expires_at' => now()->subHour()]);

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $acc->refresh();
        $this->assertSame('active', $acc->status);
        $this->assertTrue((bool) ($acc->meta['grace_granted'] ?? false));
        // Extended to ~2 days past the original (now-1h) expiry.
        $this->assertEqualsWithDelta(2, now()->diffInDays($acc->expires_at, false), 1);
    }

    /**
     * A shop's «۲ روز مهلت» is a courtesy sized for month-long services. Handed whole to a «۱۲ ساعته»
     * plan it is four times what was bought, and every lapse of a new cheap hourly service earned
     * another two days free. Grace never runs longer than the plan itself; a month-long plan still
     * gets the shop's full window.
     */
    public function test_grace_on_an_hourly_plan_is_no_longer_than_the_plan_itself(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u, 'plan' => $plan] = $this->world(['grace_days' => 2], ['duration_days' => 0, 'duration_hours' => 12]);
        $acc = $this->liveAccount($t, $p, $u, ['status' => 'expired', 'expires_at' => now()->subHour()]);
        $acc->order->update(['plan_id' => $plan->id]);

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $acc->refresh();
        $this->assertTrue((bool) ($acc->meta['grace_granted'] ?? false));
        $this->assertEqualsWithDelta(11 * 60, now()->diffInMinutes($acc->expires_at, false), 2, 'twelve hours past the lapse, not two days');
        $sent = collect($this->fakeBot->getRequestHistory())
            ->map(fn ($r) => isset($r['request']) ? TelegramRequests::decode($r['request'])['text'] ?? '' : '')
            ->implode("\n");
        $this->assertStringContainsString('(۱۲ ساعت)', $sent);
        $this->assertStringNotContainsString('2 روز', $sent);
    }

    public function test_grace_on_a_month_long_plan_is_the_shops_full_window(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u, 'plan' => $plan] = $this->world(['grace_days' => 2]);
        $acc = $this->liveAccount($t, $p, $u, ['status' => 'expired', 'expires_at' => now()->subHour()]);
        $acc->order->update(['plan_id' => $plan->id]);

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $this->assertEqualsWithDelta(47 * 60, now()->diffInMinutes($acc->fresh()->expires_at, false), 2);
    }

    public function test_grace_disabled_when_grace_days_zero(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u] = $this->world(['grace_days' => 0]);
        $acc = $this->liveAccount($t, $p, $u, ['status' => 'expired', 'expires_at' => now()->subHour()]);

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $acc->refresh();
        $this->assertSame('expired', $acc->status);
        $this->assertFalse((bool) ($acc->meta['grace_granted'] ?? false));
    }

    public function test_grace_not_regranted_when_already_granted(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u] = $this->world(['grace_days' => 2]);
        $acc = $this->liveAccount($t, $p, $u, [
            'status' => 'expired', 'expires_at' => now()->subHour(),
            'meta' => ['grace_granted' => true, 'grace_until' => now()->subHour()->toDateTimeString()],
        ]);
        $before = $acc->expires_at->toDateTimeString();

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $this->assertSame($before, $acc->fresh()->expires_at->toDateTimeString());
    }

    /**
     * An account that has ALREADY been graced must not occupy the sweep's page.
     *
     * `grace_granted` stays set until the customer renews, so already-graced accounts pile up in
     * exactly the two-day window this command reads — and `orderBy('id')` gives them the page
     * first. Skipped in PHP after the fetch they still consumed the `--limit`, so a shop with more
     * expiries than the limit granted grace to nobody new, every fifteen minutes, in silence.
     *
     * The limit here is the number of already-graced decoys, so the fresh account is only reachable
     * if the flag is excluded in SQL.
     */
    public function test_already_graced_accounts_do_not_crowd_out_a_freshly_lapsed_one(): void
    {
        ['tenant' => $t, 'panel' => $p, 'user' => $u] = $this->world(['grace_days' => 2]);

        for ($i = 0; $i < 3; $i++) {
            $this->liveAccount($t, $p, $u, [
                'status' => 'expired', 'expires_at' => now()->subHours(2),
                'meta' => ['grace_granted' => true],
            ]);
        }

        // Created last → highest id → the far end of a page the decoys would fill.
        $fresh = $this->liveAccount($t, $p, $u, ['status' => 'expired', 'expires_at' => now()->subHour()]);

        $this->artisan('bot:apply-grace', ['--limit' => 3])->assertExitCode(0);

        $this->assertTrue((bool) ($fresh->fresh()->meta['grace_granted'] ?? false));
    }

    public function test_renew_from_grace_bases_from_now_and_clears_flags(): void
    {
        ['tenant' => $t, 'panel' => $p, 'plan' => $plan, 'user' => $u] = $this->world();
        // In grace: expires_at is future (grace window) but grace_granted is set.
        $acc = $this->liveAccount($t, $p, $u, [
            'expires_at' => now()->addDay(),
            'meta' => ['grace_granted' => true, 'grace_until' => now()->addDay()->toDateTimeString()],
        ]);
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'plan_id' => $plan->id, 'type' => 'renew',
            'status' => 'paid', 'amount' => 90000, 'meta' => ['account_id' => $acc->id],
        ]);

        app(ProvisioningService::class)->renew($order);

        $acc->refresh();
        // Based from now() (not the +1d grace expiry), so ~30 days out — not 31.
        $this->assertEqualsWithDelta(30, now()->diffInDays($acc->expires_at, false), 1);
        $this->assertFalse((bool) ($acc->meta['grace_granted'] ?? false));
    }

    // ── #9 Referral = free days ─────────────────────────────────────────

    public function test_referral_reward_as_days_extends_referrer_account(): void
    {
        ['tenant' => $t, 'panel' => $p, 'plan' => $plan, 'location' => $loc] = $this->world([
            'referral_reward_mode' => 'days', 'referral_reward_days' => 5, 'referral_reward' => 20000,
        ]);
        $referrer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 111]);
        $refAcc = $this->liveAccount($t, $p, $referrer, ['expires_at' => now()->addDays(10)]);
        $buyer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 222, 'referrer_id' => $referrer->id]);

        $order = app(OrderService::class)->createNew($buyer, $plan, $loc);
        app(OrderService::class)->markPaid($order);

        // Referrer's live service extended by 5 days (10 -> 15).
        $this->assertEqualsWithDelta(15, now()->diffInDays($refAcc->fresh()->expires_at, false), 1);
        $this->assertDatabaseHas('orders', ['bot_user_id' => $referrer->id, 'type' => 'topup', 'amount' => 0]);
        $this->assertSame(0, (int) $referrer->fresh()->wallet_balance, 'paid in days, not cash');
    }

    public function test_referral_days_falls_back_to_wallet_without_account(): void
    {
        ['tenant' => $t, 'plan' => $plan, 'location' => $loc] = $this->world([
            'referral_reward_mode' => 'days', 'referral_reward_days' => 5, 'referral_reward' => 20000,
        ]);
        $referrer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 111]); // no live account
        $buyer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 222, 'referrer_id' => $referrer->id]);

        $order = app(OrderService::class)->createNew($buyer, $plan, $loc);
        app(OrderService::class)->markPaid($order);

        $this->assertSame(20000, (int) $referrer->fresh()->wallet_balance, 'fell back to cash reward');
    }

    public function test_referred_buyer_gets_bonus_days(): void
    {
        ['tenant' => $t, 'plan' => $plan, 'location' => $loc] = $this->world([
            'referral_reward_mode' => 'days', 'referral_reward_days' => 5,
        ]);
        $referrer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 111]);
        $buyer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 222, 'referrer_id' => $referrer->id]);

        $order = app(OrderService::class)->createNew($buyer, $plan, $loc);
        app(OrderService::class)->markPaid($order);

        $acc = Account::where('bot_user_id', $buyer->id)->firstOrFail();
        // Plan 30 days + 5 bonus days = 35.
        $this->assertEqualsWithDelta(35, now()->diffInDays($acc->expires_at, false), 1);
    }

    // ── #7 Gift a service ───────────────────────────────────────────────

    public function test_own_referral_deeplink_gives_feedback(): void
    {
        // Also proves deep-link payloads reach start() (bare + {payload} both registered).
        ['tenant' => $t] = $this->world();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $t);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => 555000, 'type' => 'private'],
                'from' => ['id' => 555000, 'is_bot' => false, 'first_name' => 'X'],
                'text' => '/start 555000',
            ],
        ], Update::class);
        $bot->processUpdate($update);

        $sent = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $sent[] = TelegramRequests::raw($r['request']);
            }
        }
        $this->assertTrue(collect($sent)->contains(fn ($b) => str_contains($b, 'دعوت خودتان')));
    }

    public function test_fulfilment_refund_credits_wallet_and_marks_refunded(): void
    {
        ['plan' => $plan, 'location' => $loc, 'user' => $buyer] = $this->world();
        $order = app(OrderService::class)->createNew($buyer, $plan, $loc); // amount 90000
        $order->update(['status' => 'paid', 'meta' => array_merge($order->meta ?? [], ['gift' => true])]);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order->fresh()));
        $this->assertSame(90000, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame('refunded', $order->fresh()->status);
        // No double refund.
        $this->assertFalse(app(OrderService::class)->refundToWallet($order->fresh()));
        $this->assertSame(90000, (int) $buyer->fresh()->wallet_balance);
    }

    // ── #8 Family bundle ────────────────────────────────────────────────

    // ── Wallet-debit customer notification ──────────────────────────────

    public function test_wallet_debit_notifies_customer_with_new_balance(): void
    {
        ['tenant' => $t, 'user' => $u] = $this->world();
        app(WalletService::class)->credit($u, 100000, 'topup');

        app(WalletService::class)->debit($u->fresh(), 30000, 'purchase');

        $debitDms = array_filter($this->sentMessages(), fn ($b) => str_contains($b, 'کسر') && str_contains($b, '70,000'));
        $this->assertCount(1, $debitDms);
    }

    public function test_wallet_credit_does_not_notify_of_a_debit(): void
    {
        ['user' => $u] = $this->world();

        app(WalletService::class)->credit($u, 5000, 'topup');

        $this->assertEmpty(array_filter($this->sentMessages(), fn ($b) => str_contains($b, 'کسر')));
    }

    public function test_wallet_debit_notification_respects_switch(): void
    {
        ['tenant' => $t, 'user' => $u] = $this->world();
        $t->update(['switches' => ['notify_wallet' => false]]);
        app(WalletService::class)->credit($u, 100000, 'topup');

        app(WalletService::class)->debit($u->fresh(), 30000, 'purchase');

        $this->assertEmpty(array_filter($this->sentMessages(), fn ($b) => str_contains($b, 'کسر')));
    }

    public function test_wallet_topup_confirmation_reaches_the_customer_with_automatic_wallet_notices_off(): void
    {
        ['tenant' => $t, 'user' => $u] = $this->world();
        $t->update(['switches' => ['notify_wallet' => false, 'bot' => true]]);

        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);
        $order->payments()->create([
            'tenant_id' => $t->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        $this->assertSame(50000, (int) $u->fresh()->wallet_balance);
        // «👛 اطلاع خودکار تغییرات کیف پول» is for movements the customer did not ask about. A top-up
        // is the answer to their own payment, so they are told even with it off.
        $toCustomer = array_filter($this->sentMessages(), fn ($b) => str_contains($b, 'شارژ')
            && (str_contains($b, '"chat_id":'.$u->telegram_id) || str_contains($b, 'chat_id='.$u->telegram_id)));
        $this->assertCount(1, $toCustomer);
    }

    public function test_a_wallet_purchase_does_not_send_a_debit_dm(): void
    {
        ['tenant' => $t, 'plan' => $plan, 'location' => $loc, 'user' => $u] = $this->world();
        app(WalletService::class)->credit($u, 200000, 'topup');

        $order = app(OrderService::class)->createNew($u->fresh(), $plan, $loc);
        $payment = $order->payments()->create([
            'tenant_id' => $t->id, 'rail' => 'wallet', 'amount' => $order->amount,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
        app(PaymentManager::class)->forRail('wallet')->createInvoice($payment);

        $this->assertEmpty(array_filter($this->sentMessages(), fn ($b) => str_contains($b, 'کسر')));
    }
}
