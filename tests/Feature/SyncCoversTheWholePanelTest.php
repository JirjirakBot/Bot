<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAccountsCommand;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «کرون جاب خیلی دیر زده میشه. کاربرم حجم تمام کرده ولی توی ربات براش زده دو گیگ داره. حتی از سرور
 * هم حذف شده بود اشتراک اما توی ربات زده بود فعال.»
 *
 * One 500-account page per panel per half hour: on a large production panel, most
 * services were more than an hour behind — a full pass took three and a half hours, and a service deleted
 * on the panel needed three passes (over ten hours) to be noticed. A run now covers the whole panel.
 */
class SyncCoversTheWholePanelTest extends TestCase
{
    use RefreshDatabase;

    private Panel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$getAccountsBatches = [];
        FakePanelAdapter::$goneIds = [];
        FakePanelAdapter::$unreadableIds = [];

        $tenant = Tenant::create([
            'slug' => 'sync'.Str::random(4), 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SYNC', 'branding' => ['admin_ids' => [900]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6100, 'first_name' => 'C']);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);

        foreach (range(1, 8) as $i) {
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $this->panel->id,
                'order_id' => $order->id, 'external_id' => "u{$i}", 'data_limit_gb' => 50,
                'expires_at' => now()->addDays(20), 'status' => 'active', 'last_sync_at' => now()->subHours(3),
            ]);
        }
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$goneIds = [];
        FakePanelAdapter::$expiries = [];
        FakePanelAdapter::$statuses = [];
        parent::tearDown();
    }

    private function sync(int $limit): void
    {
        (new SyncPanelAccountsJob($this->panel->id, $limit))->handle(app(PanelAdapterFactory::class));
    }

    public function test_one_run_reaches_every_account_not_just_the_first_page(): void
    {
        $this->sync(3);

        $this->assertSame(0, Account::where('last_sync_at', '<', now()->subHour())->count(), 'nobody left hours behind');
        $this->assertSame([3, 3, 2], array_map('count', FakePanelAdapter::$getAccountsBatches), 'paged, three at a time');
    }

    public function test_no_account_is_asked_about_twice_in_one_run(): void
    {
        $this->sync(3);

        $asked = array_merge(...FakePanelAdapter::$getAccountsBatches);
        $this->assertCount(8, $asked);
        $this->assertCount(8, array_unique($asked));
    }

    public function test_an_account_gone_from_the_panel_gets_one_strike_per_run_not_one_per_page(): void
    {
        // It keeps its old last_sync_at, so without the in-run exclusion it would head every page
        // and collect three strikes — «vanished» — in a single run.
        FakePanelAdapter::$goneIds = ['u1'];

        $this->sync(3);

        $this->assertSame(1, (int) Account::where('external_id', 'u1')->value('missing_strikes'));
    }

    public function test_a_service_renewed_in_the_panel_itself_comes_back_to_life_in_the_bot(): void
    {
        // Expired or switched off in the bot, then extended or topped up by the seller in the panel's
        // own UI. Both were left out of the sweep, so the bot said «منقضی» / «غیرفعال» for ever.
        Account::where('external_id', 'u1')->update(['status' => 'expired', 'expires_at' => now()->subDays(2)]);
        Account::where('external_id', 'u2')->update(['status' => 'disabled']);
        FakePanelAdapter::$expiries = ['u1' => now()->addDays(20)];

        try {
            $this->sync(10);
        } finally {
            FakePanelAdapter::$expiries = [];
        }

        $this->assertSame('active', Account::where('external_id', 'u1')->value('status'));
        $this->assertSame('active', Account::where('external_id', 'u2')->value('status'));
    }

    public function test_an_expired_service_the_panel_still_calls_active_stays_expired(): void
    {
        // Past its date on the panel too — the panel's own job simply has not run yet. Believing
        // «active» would flip it here, and the auto-expire would flip it back, every run.
        Account::where('external_id', 'u1')->update(['status' => 'expired', 'expires_at' => now()->subDays(2)]);
        Account::where('external_id', 'u3')->update(['status' => 'expired', 'expires_at' => now()->subDays(2)]);
        FakePanelAdapter::$expiries = ['u1' => now()->subDays(2), 'u3' => now()->addDays(9)];
        FakePanelAdapter::$statuses = ['u3' => 'disabled'];

        try {
            $this->sync(10);
        } finally {
            FakePanelAdapter::$expiries = [];
            FakePanelAdapter::$statuses = [];
        }

        $this->assertSame('expired', Account::where('external_id', 'u1')->value('status'));
        $this->assertSame('expired', Account::where('external_id', 'u3')->value('status'),
            'x-ui switches an expired client off; that is not the customer pausing it');
    }

    public function test_a_long_expired_service_is_not_swept_and_a_gone_expired_one_is_not_accused(): void
    {
        Account::where('external_id', 'u1')->update(['status' => 'expired', 'expires_at' => now()->subDays(60)]);
        Account::where('external_id', 'u2')->update(['status' => 'expired', 'expires_at' => now()->subDays(2)]);
        FakePanelAdapter::$goneIds = ['u2'];   // the cleanup cron removed it from the panel

        $this->sync(10);

        $asked = array_merge(...FakePanelAdapter::$getAccountsBatches);
        $this->assertNotContains('u1', $asked, 'older than the sweep window');
        $this->assertSame(0, (int) Account::where('external_id', 'u2')->value('missing_strikes'), 'not «👻 vanished»');
    }

    public function test_a_disabled_or_expired_service_gets_no_usage_warning(): void
    {
        // Warnings, metered billing and sharing checks were only ever for live services.
        Account::where('external_id', 'u1')->update(['status' => 'disabled', 'used_traffic_bytes' => 0]);
        FakePanelAdapter::$usedBytes = ['u1' => 10 * 1073741824];   // 100% of its 10 GB cap
        FakePanelAdapter::$statuses = ['u1' => 'disabled'];

        try {
            $this->sync(10);
        } finally {
            FakePanelAdapter::$usedBytes = [];
            FakePanelAdapter::$statuses = [];
        }

        $this->assertEmpty((array) (Account::where('external_id', 'u1')->first()->meta['traffic_alerts'] ?? []));
    }

    public function test_the_full_sweep_has_its_own_queue_and_the_held_check_does_not_wait_behind_it(): void
    {
        // `bulk` is shared with broadcasts; a big campaign kept every sync waiting. And the held check
        // runs every two minutes — behind a ten-minute full pass on `sync` it would lose its point.
        $this->assertSame('sync', (new SyncPanelAccountsJob(1))->queue);
        $this->assertSame('default', (new SyncPanelAccountsJob(1, heldOnly: true))->queue);
        $this->assertArrayHasKey('sync', config('horizon.defaults'), 'and a supervisor works that queue');
    }

    /** A customer's service card shows what the last pass stored, so this cadence is their freshness. */
    public function test_the_sweep_runs_every_minute_spread_over_a_ten_minute_cycle(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'bot:sync-accounts'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertStringContainsString('--spread', (string) $event->command);
        $this->assertSame(10, SyncAccountsCommand::CYCLE_MINUTES);
    }

    public function test_pasarguards_bulk_read_asks_for_no_per_user_links_and_lists_users_once(): void
    {
        // toResult() fetches `/links` once PER USER for the config URIs — 3 500 requests a pass on
        // a big panel. The sync keeps the configs it holds, so the bulk path does not ask.
        $users = array_map(fn (int $i) => [
            'username' => "pg{$i}", 'status' => 'active', 'used_traffic' => $i, 'data_limit' => 0,
            'subscription_url' => "/sub/tok{$i}",
        ], range(1, 4));
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/users*' => Http::response(['users' => $users, 'total' => 4]),
            'pg.test/sub/*' => Http::response(['vless://x']),
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->panel->tenant_id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'http://pg.test', 'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all',
        ]);
        $adapter = (new PanelAdapterFactory)->make($panel);

        $first = $adapter->getAccounts(['pg1', 'pg2']);
        $second = $adapter->getAccounts(['pg3', 'pg4']);

        $this->assertSame(['pg1', 'pg2'], array_keys($first));
        $this->assertSame(4, $second['pg4']->usedTrafficBytes);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sub/'));
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/api/users')), 'one list read for the whole run');
    }

    private function pasarguard(): Panel
    {
        return Panel::create([
            'tenant_id' => $this->panel->tenant_id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'http://pg.test', 'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /**
     * A list read to its end is the panel's answer. Seen in production: 500 accounts a panel no
     * longer had were re-asked one by one on every pass — two requests each, minutes a run.
     */
    public function test_an_account_absent_from_a_complete_list_is_not_asked_for_one_by_one(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            // PasarGuard 5.5: the role's `is_owner` — what the panel itself skips scoping on.
            'pg.test/api/admin' => Http::response(['username' => 'boss', 'role' => ['id' => 1, 'name' => 'owner', 'is_owner' => true]]),
            'pg.test/api/users*' => Http::response(['users' => [
                ['username' => 'pg1', 'status' => 'active', 'used_traffic' => 1, 'data_limit' => 0],
            ], 'total' => 1]),
            'pg.test/api/user/*' => Http::response(['detail' => 'User not found'], 404),
        ]);

        $read = (new PanelAdapterFactory)->make($this->pasarguard())->getAccounts(['pg1', 'gone']);

        $this->assertSame(['pg1'], array_keys($read), 'absent is absent');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/user/'));
    }

    /**
     * A restricted admin's list holds only their own users, and another admin's user answers 403 —
     * «could not read». Trusting the list there would strike every older service as vanished.
     */
    public function test_a_restricted_admins_list_is_not_taken_as_the_whole_panel(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/admin' => Http::response(['username' => 'op', 'role' => ['id' => 3, 'name' => 'operator', 'is_owner' => false]]),
            'pg.test/api/users*' => Http::response(['users' => [
                ['username' => 'pg1', 'status' => 'active', 'used_traffic' => 1, 'data_limit' => 0],
            ], 'total' => 1]),
            'pg.test/api/user/*' => Http::response(['detail' => "You're not allowed"], 403),
        ]);
        $adapter = (new PanelAdapterFactory)->make($this->pasarguard());

        $read = $adapter->getAccounts(['pg1', 'someone_elses']);

        $this->assertSame(['pg1'], array_keys($read));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/user/') && str_contains($r->url(), 'someone_elses'));
        $this->assertSame(['someone_elses'], $adapter->unreadable(), 'unreadable, never «deleted»');
    }

    /**
     * An API key made with its own permissions reports the role NAME «owner» but `is_owner: false`,
     * and lists only its own users. The name must never be what decides.
     */
    public function test_an_owner_named_key_without_is_owner_is_not_trusted_with_absences(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/admin' => Http::response(['username' => 'key', 'role' => ['id' => 1, 'name' => 'owner', 'is_owner' => false]]),
            'pg.test/api/users*' => Http::response(['users' => [
                ['username' => 'pg1', 'status' => 'active', 'used_traffic' => 1, 'data_limit' => 0],
            ], 'total' => 1]),
            'pg.test/api/user/*' => Http::response(['detail' => "You're not allowed"], 403),
        ]);
        $adapter = (new PanelAdapterFactory)->make($this->pasarguard());

        $adapter->getAccounts(['pg1', 'someone_elses']);

        $this->assertSame(['someone_elses'], $adapter->unreadable());
    }

    /**
     * A list with no `total` stops after one full page and is NOT the whole panel — the walk used to
     * end there and call it complete, and every user past the first two hundred would be «absent».
     */
    public function test_a_list_without_a_total_is_never_taken_as_complete(): void
    {
        $page = array_map(fn (int $i) => ['username' => "pg{$i}", 'status' => 'active', 'used_traffic' => $i, 'data_limit' => 0], range(1, 200));
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/admin' => Http::response(['username' => 'boss', 'role' => ['id' => 1, 'name' => 'owner', 'is_owner' => true]]),
            'pg.test/api/users*' => Http::response(['users' => $page]),
            'pg.test/api/user/*' => Http::response(['username' => 'pg900', 'status' => 'active', 'used_traffic' => 9, 'data_limit' => 0]),
        ]);

        $read = (new PanelAdapterFactory)->make($this->pasarguard())->getAccounts(['pg1', 'pg900']);

        $this->assertArrayHasKey('pg900', $read, 'asked for, not assumed gone');
    }

    /** …but a list that may have been cut short still asks, so a cut is never read as «deleted». */
    public function test_a_list_that_may_be_partial_still_asks_for_the_absent_ones(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            // A bare list with no `total`: nothing says it is the whole panel.
            'pg.test/api/users*' => Http::response([
                ['username' => 'pg1', 'status' => 'active', 'used_traffic' => 1, 'data_limit' => 0],
            ]),
            'pg.test/api/user/*' => Http::response(['username' => 'pg2', 'status' => 'active', 'used_traffic' => 2, 'data_limit' => 0]),
        ]);

        $read = (new PanelAdapterFactory)->make($this->pasarguard())->getAccounts(['pg1', 'pg2']);

        $this->assertSame(['pg1', 'pg2'], array_keys($read));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/user/') && str_contains($r->url(), 'pg2'));
    }

    /** The sync asks who is online first and reads accounts right after — from ONE download of the list. */
    public function test_the_online_list_and_the_bulk_read_share_one_download(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/users*' => Http::response(['users' => [
                ['username' => 'pg1', 'status' => 'active', 'used_traffic' => 1, 'data_limit' => 0, 'online_at' => now('UTC')->format('Y-m-d\TH:i:s')],
            ], 'total' => 1]),
        ]);
        $adapter = (new PanelAdapterFactory)->make($this->pasarguard());

        $online = $adapter->listOnline();
        $read = $adapter->getAccounts(['pg1']);

        $this->assertSame(['pg1'], $online);
        $this->assertArrayHasKey('pg1', $read);
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/api/users')));
    }

    /**
     * Every panel used to start in the same second: a load spike every cycle (4.27 on two cores).
     * Run every minute, each panel is dispatched in its OWN minute — and exactly once per cycle, in
     * the same minute every cycle, so it is never longer than ten minutes since its last sweep.
     */
    public function test_each_panel_is_swept_once_per_cycle_in_its_own_minute(): void
    {
        Queue::fake();
        $panels = collect(range(1, 6))->map(fn () => Panel::create([
            'tenant_id' => $this->panel->tenant_id, 'type' => '3x-ui', 'name' => 'P'.Str::random(4),
            'base_url' => 'http://x.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]))->push($this->panel);

        // Two whole cycles, minute by minute.
        $start = now()->startOfHour();
        $minutesOf = [];
        for ($m = 0; $m < 2 * SyncAccountsCommand::CYCLE_MINUTES; $m++) {
            $this->travelTo($start->copy()->addMinutes($m));
            $before = Queue::pushed(SyncPanelAccountsJob::class)->count();
            $this->artisan('bot:sync-accounts', ['--spread' => true])->assertSuccessful();
            foreach (Queue::pushed(SyncPanelAccountsJob::class)->slice($before) as $job) {
                $minutesOf[$job->panelId][] = $m;
                $this->assertNull($job->delay, 'on the ready list, where the autoscaler sees it');
            }
        }

        foreach ($panels as $panel) {
            $slot = SyncAccountsCommand::cycleSlot((int) $panel->id);
            $this->assertLessThan(SyncAccountsCommand::SPREAD_MINUTES, $slot);
            $this->assertSame([$slot, $slot + 10], $minutesOf[(int) $panel->id] ?? [], "panel {$panel->id}: once per cycle, ten minutes apart");
        }
        $this->assertGreaterThan(1, count(array_unique(array_map(fn ($ms) => $ms[0], $minutesOf))), 'not all in the same minute');
    }

    /** One panel synced by hand is wanted now, whatever the minute. */
    public function test_a_single_panel_synced_by_hand_starts_at_once(): void
    {
        Queue::fake();
        $this->travelTo(now()->startOfHour()->addMinutes(7));   // a minute no panel's slot falls in

        $this->artisan('bot:sync-accounts', ['--panel' => $this->panel->id, '--spread' => true])->assertSuccessful();

        Queue::assertPushed(SyncPanelAccountsJob::class, fn (SyncPanelAccountsJob $job) => $job->panelId === (int) $this->panel->id);
    }

    /** By hand without --spread: every panel, now (what an operator or a test running the command expects). */
    public function test_a_run_by_hand_dispatches_every_panel(): void
    {
        Queue::fake();
        $this->travelTo(now()->startOfHour()->addMinutes(7));
        $other = Panel::create([
            'tenant_id' => $this->panel->tenant_id, 'type' => '3x-ui', 'name' => 'Other',
            'base_url' => 'http://y.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->artisan('bot:sync-accounts')->assertSuccessful();

        Queue::assertPushed(SyncPanelAccountsJob::class, fn (SyncPanelAccountsJob $job) => $job->panelId === (int) $this->panel->id);
        Queue::assertPushed(SyncPanelAccountsJob::class, fn (SyncPanelAccountsJob $job) => $job->panelId === (int) $other->id);
    }

    /** Horizon's dashboard figures exist only as snapshots; nothing took one, so they summed since day one. */
    public function test_horizon_takes_its_metrics_snapshot(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'horizon:snapshot'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }
}
