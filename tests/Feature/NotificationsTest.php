<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\UserAdminScreen;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use App\Support\AdminNotifier;
use App\Support\EmergencyConfig;
use App\Support\MaintenanceSettings;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\Segment;
use App\Support\TransferLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Notification & alert suite: outage/status/maintenance, usage digest, IP-limit alert,
 * anniversary, low-stock, ops-alerts (ticket SLA + provisioning-failure burst), report-a-problem.
 */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$onlineIpCounts = [];
        // One shared fake bot so getRequestHistory() accumulates every DM across the test.
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        FakePanelAdapter::$onlineIpCounts = [];
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'testbot',
            'branding' => ['admin_ids' => []],
        ], $attrs));
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function user(Tenant $tenant, int $tid, array $attrs = []): BotUser
    {
        return BotUser::create(array_merge(['tenant_id' => $tenant->id, 'telegram_id' => $tid], $attrs));
    }

    private function account(Tenant $tenant, Panel $panel, BotUser $user, array $attrs): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'acc-'.uniqid(), 'used_traffic_bytes' => 0,
        ], $attrs));
    }

    private function location(Tenant $tenant, Panel $panel): Location
    {
        return Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
    }

    /** How many sendMessage HTTP calls the shared fake bot has recorded. */
    private function dmCount(): int
    {
        return count(array_filter(
            $this->fakeBot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage'),
        ));
    }

    // ── Support units ───────────────────────────────────────────────────

    public function test_notification_settings_are_clamped(): void
    {
        $t = $this->tenant();
        NotificationSettings::save($t, ['low_stock_threshold' => 99999, 'capacity_threshold' => 10, 'ticket_sla_hours' => 0]);
        $s = NotificationSettings::forTenant($t->fresh());
        $this->assertSame(1000, $s['low_stock_threshold']);
        $this->assertSame(50, $s['capacity_threshold']);
        $this->assertSame(1, $s['ticket_sla_hours']);
    }

    public function test_maintenance_window_detection_and_clear(): void
    {
        $t = $this->tenant();
        MaintenanceSettings::save($t, ['active' => true, 'starts_at' => now()->subMinute()->toDateTimeString(), 'ends_at' => now()->addHour()->toDateTimeString()]);
        $this->assertTrue(MaintenanceSettings::inWindow(MaintenanceSettings::forTenant($t->fresh())));
        MaintenanceSettings::clear($t);
        $this->assertFalse(MaintenanceSettings::forTenant($t->fresh())['active']);
    }

    public function test_admin_notifier_dms_every_admin(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [111, 222]]]);
        $count = AdminNotifier::send($t, 'سلام');
        $this->assertSame(2, $count);
        $this->assertSame(2, $this->dmCount());
    }

    // ── #4 Outage user notifications ────────────────────────────────────

    public function test_outage_recovery_dms_affected_customers_only_when_enabled(): void
    {
        // A: outage notify ON — its customer is told the server recovered.
        $on = $this->tenant(['switches' => ['notify_outage' => true]]);
        $panelOn = $this->panel($on, ['status' => 'unreachable']);
        $this->account($on, $panelOn, $this->user($on, 1001), ['status' => 'active']);

        // B: outage notify OFF (default) — silent.
        $off = $this->tenant();
        $panelOff = $this->panel($off, ['status' => 'unreachable']);
        $this->account($off, $panelOff, $this->user($off, 1002), ['status' => 'active']);

        $this->artisan('bot:monitor-panels')->assertSuccessful();

        $this->assertSame('active', $panelOn->fresh()->status); // recovered (fake health = reachable)
        $this->assertSame(1, $this->dmCount());                 // exactly A's one customer
    }

    /**
     * The outage fan-out must be QUEUED, not sent from the scheduler. Inline it held the cron tier
     * for the whole run — at ~28 msg/s a 5 000-customer panel is three minutes inside a command
     * that runs every five, so two panels failing together overran the tick.
     */
    public function test_outage_notice_is_queued_as_a_panel_segment_broadcast(): void
    {
        Bus::fake([BroadcastMessageJob::class]);

        $t = $this->tenant(['switches' => ['notify_outage' => true]]);
        $panel = $this->panel($t, ['status' => 'unreachable']);
        $this->account($t, $panel, $this->user($t, 1001), ['status' => 'active']);

        $this->artisan('bot:monitor-panels')->assertSuccessful();

        Bus::assertDispatched(
            BroadcastMessageJob::class,
            fn (BroadcastMessageJob $job) => $job->segment === "panel:{$panel->id}"
                && $job->telegramIds === []          // nothing materialised at the call site
                && $job->queue === 'bulk',
        );
    }

    /** A customer with several services on the downed panel is told once, not once per service. */
    public function test_the_panel_segment_tells_each_affected_customer_exactly_once(): void
    {
        $t = $this->tenant();
        $panel = $this->panel($t);
        $other = $this->panel($t);

        $twoServices = $this->user($t, 2001);
        $this->account($t, $panel, $twoServices, ['status' => 'active']);
        $this->account($t, $panel, $twoServices, ['status' => 'active']);

        // Not on this panel, and expired on this panel → both outside the segment.
        $this->account($t, $other, $this->user($t, 2002), ['status' => 'active']);
        $this->account($t, $panel, $this->user($t, 2003), ['status' => 'expired']);

        $recipients = Segment::users($t, "panel:{$panel->id}")->pluck('telegram_id')->all();

        $this->assertSame([2001], array_map('intval', $recipients));
    }

    // ── #5 Monthly usage digest ─────────────────────────────────────────

    public function test_usage_digest_sends_once_per_month_when_enabled(): void
    {
        // The digest goes out in the first days of a month.
        $this->travelTo(now()->startOfMonth()->setTime(10, 0));

        $t = $this->tenant(['switches' => ['notify_usage_digest' => true]]);
        $panel = $this->panel($t);
        $acct = $this->account($t, $panel, $this->user($t, 3001), [
            'status' => 'active', 'expires_at' => now()->addDays(20), 'data_limit_gb' => 50,
            'used_traffic_bytes' => (int) (10 * 1073741824),
        ]);

        $this->artisan('bot:usage-digest')->assertSuccessful();
        $this->assertSame(now()->format('Y-m'), $acct->fresh()->usage_digest_month);

        $before = $this->dmCount();
        $this->artisan('bot:usage-digest')->assertSuccessful(); // same month → no re-send
        $this->assertSame($before, $this->dmCount());
    }

    // ── Purchase anniversary ────────────────────────────────────────────

    // ── Low-stock: stock decrements on a real sale ──────────────────────

    public function test_finite_stock_decrements_once_per_sale(): void
    {
        $t = $this->tenant();
        $panel = $this->panel($t);
        $location = Location::create(['tenant_id' => $t->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $t->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $category->id, 'name' => '100GB', 'duration_days' => 30,
            'data_limit_gb' => 100, 'protocols' => ['vless'], 'price_retail' => 200000, 'visibility' => 'public',
            'is_active' => true, 'stock' => 3,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $u = $this->user($t, 5001);

        $order = app(OrderService::class)->createNew($u, $plan, $location);
        app(OrderService::class)->markPaid($order); // sync queue → provision → decrement

        $this->assertSame(2, (int) $plan->fresh()->stock);
        $this->assertTrue((bool) ($order->fresh()->meta['stock_decremented'] ?? false));
    }

    // ── Admin ops alerts ────────────────────────────────────────────────

    public function test_stale_ticket_alert_fires_once(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [999]]]);
        $u = $this->user($t, 6001, ['first_name' => 'Ali']);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'help',
            'status' => 'open', 'last_message_at' => now()->subHours(10),
        ]);

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->assertNotNull($ticket->fresh()->meta['sla_alerted_at'] ?? null);

        $before = $this->dmCount();
        $this->artisan('bot:ops-alerts')->assertSuccessful(); // already alerted
        $this->assertSame($before, $this->dmCount());
    }

    public function test_provisioning_failure_burst_alert(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [999]]]);
        $u = $this->user($t, 7001);
        for ($i = 0; $i < 3; $i++) {
            Order::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'failed', 'amount' => 100000]);
        }

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->assertNotNull($t->fresh()->branding['notify']['panel_fail_at'] ?? null);
    }

    // ── Planned maintenance ─────────────────────────────────────────────

    public function test_maintenance_start_announced_once(): void
    {
        Bus::fake();
        $t = $this->tenant();
        $this->user($t, 8001);
        MaintenanceSettings::save($t, [
            'active' => true, 'starts_at' => now()->subMinute()->toDateTimeString(),
            'ends_at' => now()->addHour()->toDateTimeString(), 'message' => 'تعمیرات شبانه',
        ]);

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        $this->assertTrue(MaintenanceSettings::forTenant($t->fresh())['announced_start']);
        Bus::assertDispatched(BroadcastMessageJob::class);
    }

    // ── Coverage gaps: movements the recipient could not discover on their own ───

    /** Every text the shared fake bot has sent, in order. */
    private function sentTexts(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $out[] = (string) ($body['text'] ?? '');
        }

        return $out;
    }

    private function assertSomeMessageContains(string $needle): void
    {
        $texts = $this->sentTexts();
        $this->assertTrue(
            (bool) array_filter($texts, fn ($t) => str_contains($t, $needle)),
            "No sent message contained [{$needle}]. Sent: ".json_encode($texts, JSON_UNESCAPED_UNICODE),
        );
    }

    /** @return list<array{text:string, buttons:list<string>}> */
    private function sentMessages(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $markup = $body['reply_markup'] ?? null;
            if (is_string($markup)) {
                $markup = json_decode($markup, true);
            }
            $buttons = [];
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $buttons[] = (string) ($button['callback_data'] ?? '');
                }
            }
            $out[] = ['text' => (string) ($body['text'] ?? ''), 'buttons' => $buttons];
        }

        return $out;
    }

    public function test_expiry_reminder_can_be_renewed_from_the_message_itself(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 640]);
        $a = $this->account($t, $p, $u, [
            'external_id' => 'u1o1', 'status' => 'active',
            'expires_at' => now()->addDay()->addHours(2), 'meta' => ['label' => 'کانفیگ خانه'],
        ]);

        $this->artisan('bot:expiry-reminders')->assertSuccessful();

        $reminders = array_values(array_filter($this->sentMessages(), fn ($m) => str_contains($m['text'], 'منقضی می‌شود')));
        $this->assertCount(1, $reminders);
        // Naming the service and telling the customer to "go to سرویس‌های من" made them hunt for
        // the right config; renewing is the whole point of the reminder, so it gets a button.
        $this->assertStringContainsString('کانفیگ خانه', $reminders[0]['text']);

        // The TARGETS, and separately the fact that each one is wrapped: a reminder is a message the
        // customer keeps, and a raw `svc:` here would have the service screen drawn over the top of
        // it — the reminder replaced by a screen, which is what «کلا پیام از بین میره» was.
        $this->assertSame(
            ["svcrenew:{$a->id}", "svc:{$a->id}", "svclink:{$a->id}"],
            array_map(fn (string $d) => (string) NoticeAction::target($d), $reminders[0]['buttons']),
        );
        foreach ($reminders[0]['buttons'] as $data) {
            $this->assertStringStartsWith(NoticeAction::PREFIX, $data);
        }
    }

    /**
     * A renewal notice has to carry the two facts the decision is made on.
     *
     * The date alone says «when», and a customer reading it still has to open the bot to find out
     * how much volume is left — a service with 40 GB spare and one that ran out last week are not
     * the same renewal — and whether being a day late costs them the service. Both are known where
     * the message is built, and the grace window is the shop's own setting, so neither is a guess.
     */
    public function test_the_expiry_reminder_says_what_is_left_and_what_happens_if_they_are_late(): void
    {
        $t = $this->tenant(['branding' => ['grace_days' => 3]]);
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 641]);
        $this->account($t, $p, $u, [
            'external_id' => 'u2o1', 'status' => 'active', 'expires_at' => now()->addDay()->addHours(2),
            'data_limit_gb' => 50, 'used_traffic_bytes' => (int) (38 * 1073741824),
        ]);

        $this->artisan('bot:expiry-reminders')->assertSuccessful();

        $text = array_values(array_filter($this->sentMessages(), fn ($m) => str_contains($m['text'], 'منقضی می‌شود')))[0]['text'];
        $this->assertStringContainsString('حجم باقی‌مانده: 12 گیگ از 50', $text);
        $this->assertStringContainsString('۳ روز مهلت تمدید دارید', str_replace('3', '۳', $text));
    }

    /** With no grace window configured, the notice says so rather than leaving it unsaid. */
    public function test_the_expiry_reminder_is_blunt_about_a_shop_with_no_grace_window(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 642]);
        // Unlimited: the volume line is omitted rather than reading «باقی‌مانده: نامحدود».
        $this->account($t, $p, $u, [
            'external_id' => 'u3o1', 'status' => 'active',
            'expires_at' => now()->addDay()->addHours(2), 'data_limit_gb' => 0,
        ]);

        $this->artisan('bot:expiry-reminders')->assertSuccessful();

        $text = array_values(array_filter($this->sentMessages(), fn ($m) => str_contains($m['text'], 'منقضی می‌شود')))[0]['text'];
        $this->assertStringContainsString('بلافاصله قطع می‌شود', $text);
        $this->assertStringNotContainsString('حجم باقی‌مانده', $text);
    }

    public function test_wallet_transfer_tells_the_recipient_money_arrived(): void
    {
        $t = $this->tenant();
        TransferLimits::save($t, ['enabled' => true]);
        $from = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 601]);
        $to = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 602]);
        // wallet_balance is guarded — fund the sender through the ledger, like production does.
        app(WalletService::class)->credit($from, 50000, 'topup', 'seed');

        app(WalletService::class)->transfer($from, $to, 20000);

        $this->assertSame(20000, (int) $to->fresh()->wallet_balance);
        // Lives in WalletService, so the mini-app's transfer endpoint is covered too — it used
        // to move the money without ever telling the person who received it.
        $this->assertSomeMessageContains('به کیف پول شما افزوده شد');
    }

    public function test_admin_wallet_credit_tells_the_customer(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001]]]);
        $admin = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 9001]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 610]);

        $this->onScreen(UserAdminScreen::class, 'saveWallet', $this->fakeBot, $t, $admin, $u->id, '25000');

        $this->assertSame(25000, (int) $u->fresh()->wallet_balance);
        $this->assertSomeMessageContains('به کیف پول شما افزوده شد');
    }

    public function test_reseller_is_told_when_their_store_is_suspended_for_debt(): void
    {
        $parent = $this->tenant(['branding' => ['admin_ids' => [9001]]]);
        $sub = Tenant::create([
            'slug' => 'sub-notify', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '123456:SUB',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 620]);
        Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'normal', 'discount_percent' => 0, 'credit' => 1000,
        ]);

        $category = Category::create(['tenant_id' => $parent->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 200000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 621]);
        $order = app(OrderService::class)->createNew($customer, $plan);

        Bus::fake(); // the sale itself has no location to provision on; only the charge matters here
        app(OrderService::class)->markPaid($order);

        // Their own shop just stopped selling; only the parent used to hear about it.
        $this->assertSame('suspended', Reseller::where('tenant_id', $sub->id)->first()->status);
        $this->assertSomeMessageContains('فروشگاه شما موقتاً تعلیق شد');
    }

    public function test_admins_are_warned_before_the_ready_config_pool_runs_dry(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001]]]);
        NotificationSettings::save($t, ['low_stock_threshold' => 1]);
        $category = Category::create(['tenant_id' => $t->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $category->id, 'name' => 'آماده',
            'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        foreach (['a', 'b'] as $cfg) {
            ManualConfig::create(['tenant_id' => $t->id, 'plan_id' => $plan->id, 'config' => "vless://{$cfg}"]);
        }
        $buyer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 630]);

        // Second-to-last config sold → low-pool warning (a manual plan has no `stock` column, so
        // decrementStock never covered it; the seller's first warning used to be a failed order).
        $first = Order::create(['tenant_id' => $t->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => []]);
        (new ProvisionAccountJob($first->id))->handle(app(ProvisioningService::class));
        $this->assertSomeMessageContains('رو به اتمام');

        // Last one sold → pool empty.
        $second = Order::create(['tenant_id' => $t->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => []]);
        (new ProvisionAccountJob($second->id))->handle(app(ProvisioningService::class));
        $this->assertSomeMessageContains('اتمام موجودی');
    }

    public function test_emergency_config_is_issued_then_blocked_by_cooldown(): void
    {
        $t = $this->tenant();
        $panel = $this->panel($t);
        $this->location($t, $panel);
        EmergencyConfig::save($t, ['enabled' => true, 'gb' => 0.5, 'hours' => 8, 'cooldown_days' => 7]);
        $u = $this->user($t, 5101);

        $this->assertSame('ok', EmergencyConfig::issue($t->fresh(), $u)); // sync queue → provisions

        $emergency = Account::where('bot_user_id', $u->id)->get()
            ->first(fn (Account $a) => (bool) ($a->meta['emergency'] ?? false));
        $this->assertNotNull($emergency, 'an emergency account was provisioned');
        $this->assertNotNull($emergency->expires_at);
        $this->assertTrue($emergency->expires_at->lte(now()->addHours(9))); // short-lived
        $this->assertNotNull($u->fresh()->meta['emergency_last_at'] ?? null);

        // Within the cooldown window a second request is refused.
        $this->assertSame('cooldown', EmergencyConfig::issue($t->fresh(), $u->fresh()));
        $this->assertSame(1, Account::where('bot_user_id', $u->id)->get()
            ->filter(fn (Account $a) => (bool) ($a->meta['emergency'] ?? false))->count());
    }

    public function test_failed_emergency_config_clears_cooldown(): void
    {
        $t = $this->tenant();
        $u = $this->user($t, 5401);
        $u->update(['meta' => ['emergency_last_at' => now()->toIso8601String()]]);
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'provisioning',
            'amount' => 0, 'meta' => ['emergency' => true],
        ]);

        (new ProvisionAccountJob($order->id))->failed(new \RuntimeException('boom'));

        $this->assertArrayNotHasKey('emergency_last_at', $u->fresh()->meta ?? []);
    }

    public function test_emergency_config_disabled_and_unavailable_states(): void
    {
        $t = $this->tenant(); // emergency disabled by default
        $u = $this->user($t, 5201);
        $this->assertSame('disabled', EmergencyConfig::issue($t, $u));

        // Enabled but no sellable/healthy location → unavailable.
        EmergencyConfig::save($t, ['enabled' => true]);
        $this->assertSame('unavailable', EmergencyConfig::issue($t->fresh(), $u));
    }

    public function test_emergency_command_targets_recently_expired_users_without_active_service(): void
    {
        $t = $this->tenant();
        $panel = $this->panel($t);
        $this->location($t, $panel);
        EmergencyConfig::save($t, ['enabled' => true, 'auto_on_expiry' => true]);

        $lapsed = $this->user($t, 5301);
        $expired = $this->account($t, $panel, $lapsed, ['status' => 'expired', 'expires_at' => now()->subHour()]);

        $this->artisan('bot:emergency-configs')->assertSuccessful();

        $this->assertTrue((bool) ($expired->fresh()->meta['emergency_offered'] ?? false));
        $this->assertSame(1, Account::where('bot_user_id', $lapsed->id)->get()
            ->filter(fn (Account $a) => (bool) ($a->meta['emergency'] ?? false))->count());

        // Idempotent: a second run does not offer again.
        $this->artisan('bot:emergency-configs')->assertSuccessful();
        $this->assertSame(1, Account::where('bot_user_id', $lapsed->id)->get()
            ->filter(fn (Account $a) => (bool) ($a->meta['emergency'] ?? false))->count());
    }
}
