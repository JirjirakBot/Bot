<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\OutboundUrl;
use App\Support\StaffQuietHours;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Edge cases of the scheduled jobs and ops paths, each one a fix that has to stay fixed:
 *
 *  - OutboundUrl refuses every spelling of «this server» — `.localhost`, `localhost.`, upper case, and
 *    the numeric/hex/octal IPv4 forms curl reads as 127.0.0.1 — while a public host still passes.
 *  - A customer's reply to a ticket re-arms the «تیکت بی‌پاسخ» alert; an admin's reply does not.
 *  - bot:ops-alerts stamps «alerted» only when an admin was actually reached, and one shop throwing
 *    does not cost the next shop its alerts.
 *  - bot:sales-digest likewise survives one shop throwing.
 *  - bot:reseller-application-reminders stamps only when somebody was told.
 *  - bot:auto-renew tells the SECOND of a customer's services when the wallet only covered the first,
 *    and gives the customer the length of its own pre-charge notice before charging.
 */
class ScheduledJobsOpsEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $admins = [900], array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'e'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '111:T', 'bot_username' => 'edgebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => $admins],
        ], $attrs));
    }

    private function customer(Tenant $tenant, int $telegramId = 5001): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C']);
    }

    /** @return list<array<string,mixed>> every sendMessage that reached Telegram, decoded */
    private function messages(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $entry) {
            if (isset($entry['request']) && str_contains((string) $entry['request']->getUri(), 'sendMessage')) {
                $out[] = TelegramRequests::decode($entry['request']);
            }
        }

        return $out;
    }

    private function textTo(int $chatId): string
    {
        return collect($this->messages())->filter(fn ($m) => (int) $m['chat_id'] === $chatId)->pluck('text')->implode("\n");
    }

    // ── 1. OutboundUrl ──────────────────────────────────────────────────

    public function test_every_spelling_of_this_server_is_refused_as_a_supplier_url(): void
    {
        $spellings = [
            'http://foo.localhost/api', 'http://localhost./api', 'http://LOCALHOST/api', 'http://LocalHost./api',
            'http://2130706433/api', 'http://0x7f000001/api', 'http://0177.0.0.1/api', 'http://127.1/api',
            'http://0x7f.1/api', 'http://[::1]/api',
        ];
        foreach ($spellings as $url) {
            [$normalised, $error] = OutboundUrl::normalise($url);
            $this->assertNull($normalised, "{$url} must not be accepted");
            $this->assertNotNull($error, "{$url} must say why");
            $this->assertFalse(OutboundUrl::isAllowed($url), "{$url} must not be allowed before a call");
        }
    }

    public function test_a_public_supplier_host_still_passes_and_a_name_merely_containing_localhost_does_too(): void
    {
        foreach (['https://panel.example.com/api', 'https://localhost.example.com', 'http://93.184.216.34:8080/x'] as $url) {
            [$normalised, $error] = OutboundUrl::normalise($url);
            $this->assertNull($error, $url);
            $this->assertNotNull($normalised, $url);
            $this->assertTrue(OutboundUrl::isAllowed($url), $url);
        }
    }

    // ── 2. Ticket::post() and the SLA stamp ─────────────────────────────

    private function ticket(Tenant $tenant, BotUser $user, array $meta = []): Ticket
    {
        return Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'status' => 'open',
            'last_message_at' => now()->subDays(2), 'meta' => $meta,
        ]);
    }

    public function test_a_customer_reply_re_arms_the_sla_alert(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, $this->customer($tenant), ['sla_alerted_at' => now()->subDay()->toIso8601String(), 'keep' => 'me']);

        $ticket->post('user', 'any news?');

        $meta = $ticket->fresh()->meta;
        $this->assertArrayNotHasKey('sla_alerted_at', $meta, 'a new wait gets its own alert');
        $this->assertSame('me', $meta['keep'], 'other meta survives');
        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_an_admin_reply_leaves_the_sla_stamp_alone(): void
    {
        $tenant = $this->shop();
        $stamp = now()->subDay()->toIso8601String();
        $ticket = $this->ticket($tenant, $this->customer($tenant), ['sla_alerted_at' => $stamp]);

        $ticket->post('admin', 'working on it');

        $this->assertSame($stamp, $ticket->fresh()->meta['sla_alerted_at']);
        $this->assertSame('pending', $ticket->fresh()->status);
    }

    // ── 3. bot:ops-alerts ───────────────────────────────────────────────

    public function test_an_sla_alert_nobody_received_is_not_marked_done_and_is_retried(): void
    {
        // No admin to DM and no channel: AdminNotifier reaches nobody.
        $tenant = $this->shop(admins: []);
        $ticket = $this->ticket($tenant, $this->customer($tenant));

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->assertArrayNotHasKey('sla_alerted_at', $ticket->fresh()->meta ?? [], 'nobody was told, so it is still owed');

        // An admin appears; the next hourly pass delivers it and only then stamps it.
        $tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertNotNull($ticket->fresh()->meta['sla_alerted_at'] ?? null);
        $this->assertStringContainsString('تیکت بی‌پاسخ', $this->textTo(900));
    }

    public function test_a_burst_alert_held_by_quiet_hours_does_not_start_the_three_hour_throttle(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true]); // 23 → 9
        $customer = $this->customer($tenant);
        foreach (range(1, 3) as $_) {
            Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
                'status' => 'failed', 'amount' => 1000, 'currency' => 'IRT',
            ]);
        }

        $night = Carbon::parse('2026-10-26 03:00:00', config('app.timezone'));
        $this->travelTo($night);
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertNull($tenant->fresh()->branding['notify']['panel_fail_at'] ?? null, 'held, not delivered');
        $this->assertSame('', $this->textTo(900));

        // Morning, an hour later by the clock the throttle would have used: the alert goes out.
        $this->travelTo($night->copy()->addHours(7)); // 10:00, failures still within... refresh them
        Order::where('status', 'failed')->update(['updated_at' => now()]);
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertStringContainsString('هشدار تحویل سرویس', $this->textTo(900));
        $this->assertNotNull($tenant->fresh()->branding['notify']['panel_fail_at'] ?? null);
    }

    public function test_the_stalled_queue_alert_held_by_quiet_hours_is_sent_in_the_morning(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true]);
        $customer = $this->customer($tenant);
        foreach (range(1, 3) as $_) {
            Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
                'status' => 'failed', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            $stuck = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
                'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            Order::whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);
        }
        $this->travelTo(Carbon::parse('2026-10-26 03:00:00', config('app.timezone')));
        Order::where('status', 'failed')->update(['updated_at' => now()]);
        Order::where('status', 'paid')->update(['updated_at' => now()->subHour()]);

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        // Neither alert reached anyone at three in the morning, so neither starts its three-hour silence.
        $this->assertNull($tenant->fresh()->branding['notify']['panel_fail_at'] ?? null);
        $this->assertNull($tenant->fresh()->branding['notify']['queue_stalled_at'] ?? null);

        // The orders are still waiting at ten: the stalled-queue check runs (after the burst one, in
        // the same shop loop) and this time somebody hears it.
        $this->travelTo(Carbon::parse('2026-10-26 10:00:00', config('app.timezone')));
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertNotNull($tenant->fresh()->branding['notify']['queue_stalled_at'] ?? null);
    }

    /**
     * The customer wrote again between the sweep reading the ticket and stamping it: that started a new
     * wait (Ticket::post cleared the stamp), and writing the sweep's stale copy back put the old stamp
     * on it — the new wait was never alerted.
     */
    public function test_a_customer_reply_during_the_sweep_is_not_stamped_over(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, $this->customer($tenant));
        $replied = false;
        Ticket::retrieved(function (Ticket $t) use ($ticket, &$replied) {
            if (! $replied && $t->id === $ticket->id) {
                $replied = true;
                Ticket::whereKey($t->id)->update(['last_message_at' => now()]);
            }
        });

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertTrue($replied);
        $this->assertArrayNotHasKey('sla_alerted_at', $ticket->fresh()->meta ?? [], 'the new wait is still owed its alert');
    }

    public function test_one_shop_throwing_does_not_stop_the_next_shops_ops_alerts(): void
    {
        // Ids no other bound value (booleans, limits) can equal, so only the bad shop's queries trip.
        $bad = $this->shop([901], ['id' => 777]);
        $good = $this->shop([902], ['id' => 778]);
        $this->ticket($bad, $this->customer($bad, 5101));
        $stale = $this->ticket($good, $this->customer($good, 5102));

        // The first shop's ticket query blows up, as a malformed setting or a bad row would.
        DB::listen(function ($query) use ($bad) {
            if (str_contains($query->sql, 'from "tickets"') && in_array($bad->id, $query->bindings, true)) {
                throw new RuntimeException('boom');
            }
        });

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertNotNull($stale->fresh()->meta['sla_alerted_at'] ?? null, 'the second shop was still served');
        $this->assertStringContainsString('تیکت بی‌پاسخ', $this->textTo(902));
        $this->assertSame('', $this->textTo(901));
    }

    // ── 4. bot:sales-digest ─────────────────────────────────────────────

    public function test_one_shop_throwing_does_not_stop_the_other_shops_sales_digests(): void
    {
        // Ids no other bound value (booleans, limits) can equal, so only the bad shop's queries trip.
        $bad = $this->shop([901], ['id' => 777]);
        $good = $this->shop([902], ['id' => 778]);

        DB::listen(function ($query) use ($bad) {
            if (str_contains($query->sql, 'from "orders"') && in_array($bad->id, $query->bindings, true)) {
                throw new RuntimeException('boom');
            }
        });

        $this->artisan('bot:sales-digest')->assertSuccessful();

        $this->assertNotSame('', $this->textTo(902), 'the shop after the failing one got its digest');
        $this->assertSame('', $this->textTo(901));
    }

    // ── 5. bot:reseller-application-reminders ───────────────────────────

    public function test_a_reseller_application_reminder_nobody_received_is_not_stamped(): void
    {
        $tenant = $this->shop(admins: []); // nobody to DM, no channel
        $person = $this->customer($tenant);
        Reseller::create(['bot_user_id' => $person->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'bronze', 'status' => 'pending', 'credit' => 0, 'discount_percent' => 0]);

        $this->travel(25)->hours();
        $this->artisan('bot:reseller-application-reminders')->assertSuccessful()
            ->expectsOutputToContain('reseller application reminders sent: 0');

        $app = ResellerApplication::firstOrFail(); // adopted by the command itself
        $this->assertNull($app->reminded_at, 'nobody was told, so the reminder is still owed');

        // An admin is added: the very next run reminds and stamps.
        $tenant->update(['branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        $this->artisan('bot:reseller-application-reminders')->assertSuccessful()
            ->expectsOutputToContain('reseller application reminders sent: 1');

        $this->assertNotNull($app->fresh()->reminded_at);
    }

    // ── 6. bot:auto-renew ───────────────────────────────────────────────

    /** @return array{tenant:Tenant,user:BotUser,account:Account,plan:Plan,order:Order,panel:Panel} */
    private function renewWorld(int $expiresInHours = 5, int $wallet = 500000): array
    {
        $tenant = $this->shop([999]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all', 'meta' => [],
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($user, $wallet, 'topup', 'seed');

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = $this->account($tenant, $user, $panel, $order, 'acc-1', $expiresInHours);

        return compact('tenant', 'user', 'account', 'plan', 'order', 'panel');
    }

    private function account(Tenant $tenant, BotUser $user, Panel $panel, Order $order, string $ref, int $expiresInHours, array $meta = []): Account
    {
        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => $ref, 'status' => 'active',
            'expires_at' => now()->addHours($expiresInHours), 'data_limit_gb' => 50,
            'meta' => ['auto_renew' => true] + $meta,
        ]);
    }

    public function test_the_second_of_two_services_is_told_the_wallet_ran_short(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'order' => $order, 'panel' => $panel, 'account' => $first] = $this->renewWorld(wallet: 150000);
        $second = $this->account($tenant, $user, $panel, $order, 'acc-2', 5);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count(), 'money for one only');
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
        $this->assertTrue((bool) ($second->fresh()->meta['auto_renew_warned'] ?? false), 'the one left behind is warned');
        $this->assertFalse((bool) ($first->fresh()->meta['auto_renew_warned'] ?? false));

        $warning = collect($this->messages())->pluck('text')->first(fn ($t) => str_contains((string) $t, 'موجودی کافی نیست'));
        $this->assertNotNull($warning, 'the customer is told, not left to lapse in silence');
        $this->assertStringContainsString('50,000', $warning, 'with the balance as it is after the first debit');
        $this->assertStringContainsString('50,000', explode('کسری', $warning)[1], 'and the real shortfall');
    }

    private function stampNotice(Account $account, string $at, bool $withTime = true): void
    {
        $account->stampMeta(array_filter([
            'auto_renew_notified_for' => $account->expires_at->toIso8601String(),
            'auto_renew_notified_at' => $withTime ? Carbon::parse($at)->toIso8601String() : null,
        ]));
    }

    public function test_the_next_hourly_run_does_not_charge_inside_the_notice_period(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['user' => $user, 'account' => $account] = $this->renewWorld(expiresInHours: 20);
        $this->stampNotice($account, now()->subHour()->toIso8601String());

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'notice is an hour old, expiry is 20h away');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance);
    }

    public function test_it_charges_once_the_notice_is_old_enough(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['user' => $user, 'account' => $account] = $this->renewWorld(expiresInHours: 20);
        $this->stampNotice($account, now()->subHours(7)->toIso8601String());

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    public function test_it_charges_when_expiry_enters_the_notice_window_even_if_the_notice_is_young(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['user' => $user, 'account' => $account] = $this->renewWorld(expiresInHours: 5);
        $this->stampNotice($account, now()->subHour()->toIso8601String());

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count(), 'waiting longer would risk the lapse');
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_legacy_notice_stamp_without_a_time_does_not_wait(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['user' => $user, 'account' => $account] = $this->renewWorld(expiresInHours: 20);
        $this->stampNotice($account, '', withTime: false);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    /** The wait after the notice must not hold back «کسری»: a short wallet is told at once, while there is time to top up. */
    public function test_a_short_wallet_is_warned_inside_the_notice_period(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['account' => $account] = $this->renewWorld(expiresInHours: 20, wallet: 30000);
        $this->stampNotice($account, now()->subHour()->toIso8601String());

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew_warned'] ?? false));
        $this->assertStringContainsString('موجودی کافی نیست', $this->textTo(4242));
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_the_pre_charge_notice_records_when_it_was_sent(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00', config('app.timezone')));
        ['account' => $account] = $this->renewWorld(expiresInHours: 20);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $meta = $account->fresh()->meta;
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'the first run only warns');
        $this->assertNotNull($meta['auto_renew_notified_at'] ?? null);
        $this->assertTrue(Carbon::parse($meta['auto_renew_notified_at'])->equalTo(now()));
    }
}
