<?php

namespace Tests\Feature;

use App\Jobs\BroadcastMessageJob;
use App\Jobs\BulkServiceGiftJob;
use App\Jobs\MassWalletCreditJob;
use App\Jobs\SendExpiryRemindersJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\LocationSelector;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Scale behaviour of the bulk operations. These assert the SHAPE of the work (queries that stay
 * flat as the dataset grows, recipients that survive a rate-limit) rather than wall-clock, which
 * is dominated by Telegram's own ~30 msg/s ceiling and cannot be asserted reliably.
 */
class BulkThroughputTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => null, 'status' => 'active', 'branding' => ['admin_ids' => [7]],
        ]);
    }

    private function shopWith(Tenant $tenant, int $accounts): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);

        for ($i = 0; $i < $accounts; $i++) {
            $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1000 + $i]);
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
                'order_id' => $order->id, 'external_id' => "u{$i}", 'data_limit_gb' => 50,
                'expires_at' => now()->addDays(20), 'status' => 'active',
            ]);
        }

        return $panel;
    }

    /** @return array{0:int,1:array<int,string>} query count and the SQL of every query run */
    private function countQueries(callable $fn): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        // Identifiers normalised to sqlite's double quotes: MySQL's grammar wraps them in backticks,
        // and the assertions below match on `from "accounts"` whichever database the suite runs on.
        return [count($log), array_map(fn (string $q) => str_replace('`', '"', $q), array_column($log, 'query'))];
    }

    /**
     * Regression: resume-safety cost one un-indexable `meta->…` query per service, so the query
     * count — and with it a full scan of the orders table — grew linearly with the shop's size.
     * Doubling the number of services must not double the queries.
     */
    public function test_bulk_gift_query_cost_does_not_grow_with_the_number_of_services(): void
    {
        Queue::fake();

        $small = $this->tenant();
        $this->shopWith($small, 5);
        [$smallCount, $smallSql] = $this->countQueries(
            fn () => (new BulkServiceGiftJob($small->id, 'all', 'gb', 10, null, 'batch-a'))->handle()
        );

        $big = Tenant::create([
            'slug' => 'big', 'name' => 'Big', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => null, 'status' => 'active', 'branding' => ['admin_ids' => [7]],
        ]);
        $this->shopWith($big, 20);
        [$bigCount, $bigSql] = $this->countQueries(
            fn () => (new BulkServiceGiftJob($big->id, 'all', 'gb', 10, null, 'batch-b'))->handle()
        );

        $this->assertSame(20, Order::where('tenant_id', $big->id)->where('meta->bulk_gift', true)->count());

        // The un-indexable JSON dedup lookup must run ONCE per batch, whatever the shop's size.
        $dedup = fn (array $sql) => count(array_filter($sql, fn ($q) => str_contains($q, 'bulk_gift_batch')));
        $this->assertSame(1, $dedup($smallSql), '5 services');
        $this->assertSame(1, $dedup($bigSql), '20 services — was one full scan per service');

        // Everything left is the unavoidable per-order cost: the tracking-number uniqueness
        // check + the INSERT. Nothing else may scale with the number of services.
        $this->assertLessThanOrEqual(2 * 5 + 4, $smallCount, "5 services took {$smallCount} queries");
        $this->assertLessThanOrEqual(2 * 20 + 4, $bigCount, "20 services took {$bigCount} queries");
    }

    /** A resumed batch must still skip what it already gifted — the fast path must stay correct. */
    public function test_bulk_gift_resume_skips_already_gifted_services(): void
    {
        Queue::fake();
        $t = $this->tenant();
        $this->shopWith($t, 6);

        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, null, 'batch-x'))->handle();
        $this->assertSame(6, Order::where('meta->bulk_gift_batch', 'batch-x')->count());

        // Same batch id = the interrupted run resuming. Nothing may be gifted twice.
        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, null, 'batch-x'))->handle();
        $this->assertSame(6, Order::where('meta->bulk_gift_batch', 'batch-x')->count());

        // A different batch id is a NEW campaign and does gift again.
        (new BulkServiceGiftJob($t->id, 'all', 'gb', 10, null, 'batch-y'))->handle();
        $this->assertSame(6, Order::where('meta->bulk_gift_batch', 'batch-y')->count());
    }

            /**
     * The root fan-out gets ONE attempt.
     *
     * fanOut() mints a fresh batch id and re-pages the segment from the beginning with no memory of
     * what it already queued, so a root that died after dispatching most of its chunks would, on
     * retry, send the broadcast to those recipients a second time and report two summaries. A
     * fan-out that fails loudly is far cheaper than one that partly duplicates.
     */
    public function test_the_broadcast_root_is_never_retried_into_a_duplicate_send(): void
    {
        $root = new BroadcastMessageJob(1, [], 'hi', segment: 'all');
        $chunk = new BroadcastMessageJob(1, [1, 2], 'hi', batchId: 'b1');

        $this->assertSame(1, $root->tries, 'a retried root re-sends to everyone it already queued');
        $this->assertSame(0, $chunk->tries, 'chunks retry until retryUntil(); mutex deferrals eat attempts');
    }

    /**
     * A chunk that dies for good must still report in. The admin's completion summary fires on
     * done == dispatched, so a chunk that never increments `done` does not just lose its own
     * recipients — it suppresses the summary for the entire broadcast.
     */
    public function test_a_dead_chunk_still_lets_the_completion_summary_fire(): void
    {
        Cache::flush();
        $batch = 'b-dead';
        foreach (['sent', 'failed', 'done'] as $k) {
            Cache::put("bcast:{$batch}:{$k}", 0, now()->addHour());
        }
        Cache::put("bcast:{$batch}:dispatched", 1, now()->addHour());
        Cache::put("bcast:{$batch}:sealed", true, now()->addHour());

        (new BroadcastMessageJob(1, [10, 11], 'hi', batchId: $batch))->failed(new \RuntimeException('gone'));

        // The batch completes even with no admin chat to summarise to (it has to, to free the shop's
        // turn for the next broadcast), and completing cleans its counters up — so the proof that the
        // dead chunk reported in is the completion itself. The failed count reaching the summary is
        // BroadcastChainTest::test_a_dead_link_still_hands_on_and_the_summary_still_arrives.
        $this->assertTrue(Cache::has("bcast:{$batch}:reported"), 'the dead chunk reported in, and the batch completed');
        $this->assertFalse(Cache::has("bcast:{$batch}:done"), 'and was cleaned up');
    }

        // ── the send path ───────────────────────────────────────────────────

    /** A 429 is "come back in N seconds", not a dead recipient: it must be retried, not dropped. */
    public function test_a_rate_limited_send_is_retried_rather_than_silently_dropped(): void
    {
        $attempts = 0;
        [$outcome] = TelegramSender::send('t1', function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new TelegramException('Too Many Requests: retry after 1', 429, null, ['retry_after' => 1]);
            }

            return true;
        });

        $this->assertSame('sent', $outcome);
        $this->assertSame(2, $attempts, 'the recipient was retried after the back-off');
    }

    /** Someone who blocked the bot is genuinely undeliverable — skip them without burning retries. */
    public function test_a_blocked_recipient_is_skipped_immediately(): void
    {
        $attempts = 0;
        [$outcome] = TelegramSender::send('t1', function () use (&$attempts) {
            $attempts++;
            throw new TelegramException('Forbidden: bot was blocked by the user', 403);
        });

        $this->assertSame('skipped', $outcome);
        $this->assertSame(1, $attempts, 'no point retrying a blocked user');
    }

    /**
     * A revoked bot token is permanent, and must not be reported once per undeliverable message.
     *
     * Telegram answers 401 for every send a deleted bot makes, so a shop whose owner removed their
     * bot produced a steady stream of identical exceptions — 156 log lines a day on one server —
     * each buying a retry that cannot work. The fact is surfaced where it can be acted on instead:
     * the deploy's per-tenant webhook check reports «unreachable: Unauthorized».
     */
    public function test_a_revoked_bot_token_is_permanent_and_not_logged_per_message(): void
    {
        Exceptions::fake();

        $attempts = 0;
        [$outcome] = TelegramSender::send('t13', function () use (&$attempts) {
            $attempts++;

            throw new TelegramException('Unauthorized', 401);
        });

        $this->assertSame('skipped', $outcome, 'nothing will ever be delivered through a revoked token');
        $this->assertSame(1, $attempts, 'and retrying cannot make it work');
        Exceptions::assertNothingReported();
    }

    /** Anything else transient is reported as failed, so the admin summary can surface it. */
    public function test_an_unexpected_error_is_reported_as_failed_not_as_delivered(): void
    {
        [$outcome] = TelegramSender::send('t1', fn () => throw new TelegramException('Bad Gateway', 502));

        $this->assertSame('failed', $outcome);
    }

    /** The pace is a shared per-second budget, so extra workers cannot multiply the send rate. */
    public function test_the_rate_gate_is_shared_across_workers(): void
    {
        config(['services.telegram.broadcast_rate' => 3]);
        Cache::flush();

        $second = (int) floor(microtime(true));
        for ($i = 0; $i < 3; $i++) {
            TelegramSender::gate('t9');
        }

        // The budget for this second is spent; a fourth send must land in a later second.
        TelegramSender::gate('t9');
        $this->assertGreaterThan($second, (int) floor(microtime(true)), 'the gate did not hold the fourth send back');
    }

    /**
     * The gate's bucket is a wall-clock second. Spent at xx.80, a 0.3s budget reaches xx+1.00 and a
     * fresh slot — the refusal these two tests assert never happens, and the test reads the clock as
     * a regression (it did, in parallel runs, where it lands late in a second more often). So the
     * slot is spent early in a second, where the budget cannot cross the edge.
     */
    private static function earlyInTheSecond(): void
    {
        while (fmod(microtime(true), 1.0) > 0.5) {
            usleep(20_000);
        }
    }

    /**
     * Regression (outage): a send inside a web request must give up rather than hold the worker.
     *
     * Octane serves requests from a small fixed worker pool, so a request that sleeps on a
     * saturated rate bucket occupies one worker for the whole sleep. Enough of them and the bot
     * answers nobody on any tenant, while every container still reports healthy and the queues
     * read empty — which is precisely how this presented in production.
     */
    public function test_the_gate_gives_up_instead_of_blocking_past_its_wait_budget(): void
    {
        config(['services.telegram.broadcast_rate' => 1, 'services.telegram.wait_budget' => 0.3]);
        Cache::flush();
        self::earlyInTheSecond();

        $this->assertTrue(TelegramSender::gate('t10'), 'the first send owns this second');

        // The bucket is now spent, and a fresh slot is a whole second away — further than the
        // budget allows us to wait for it.
        $started = microtime(true);
        $allowed = TelegramSender::gate('t10');
        $waited = microtime(true) - $started;

        $this->assertFalse($allowed, 'the gate must refuse rather than wait out a spent second');
        $this->assertLessThan(1.0, $waited, "the gate blocked for {$waited}s, past its 0.3s budget");
    }

    /** A refused gate is reported as 'failed' and never sends — the budget is the rate limit. */
    public function test_a_send_that_cannot_get_a_slot_reports_failed_without_sending(): void
    {
        config(['services.telegram.broadcast_rate' => 1, 'services.telegram.wait_budget' => 0.3]);
        Cache::flush();
        self::earlyInTheSecond();

        TelegramSender::gate('t11'); // spend this second's only slot

        $sent = false;
        [$outcome] = TelegramSender::send('t11', function () use (&$sent) {
            $sent = true;

            return true;
        });

        $this->assertSame('failed', $outcome);
        $this->assertFalse($sent, 'sending anyway would breach the ceiling the gate exists to hold');
    }

    /**
     * A 429 still burns the shared budget even when this caller is too short on time to wait it
     * out — the burn is what makes sibling workers back off, so giving up must not skip it.
     */
    public function test_a_429_backs_the_fleet_off_even_when_this_caller_gives_up(): void
    {
        config(['services.telegram.broadcast_rate' => 28, 'services.telegram.wait_budget' => 0.3]);
        Cache::flush();

        $attempts = 0;
        [$outcome] = TelegramSender::send('t12', function () use (&$attempts) {
            $attempts++;

            throw new TelegramException('Too Many Requests: retry after 20', 429, null, ['retry_after' => 20]);
        });

        $this->assertSame('failed', $outcome);
        $this->assertSame(1, $attempts, 'a 20s retry_after cannot be waited out on a 0.3s budget');

        // The next second is marked spent, so a sibling worker backs off instead of piling on.
        $next = (int) floor(microtime(true)) + 1;
        $this->assertGreaterThan(28, (int) Cache::get("tgrate:t12:{$next}"), 'the fleet was not backed off');
    }

    // ── scheduled fan-outs ──────────────────────────────────────────────

    /**
     * Regression: the hourly expiry sweep hydrated EVERY service expiring in the next three days
     * with a single get(). Memory has to stay flat as the shop grows.
     *
     * The command is now a dispatcher, so "flat" means two separate things and both are asserted:
     * the command itself must only ever read tenant IDS (one row per shop, never a service), and
     * the per-tenant job that does the sending must page.
     */
    public function test_expiry_reminders_page_through_instead_of_loading_every_service(): void
    {
        // A token-bearing shop: the job declines to sweep a tenant that has no bot to send with.
        $t = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => '1:TEST', 'status' => 'active', 'branding' => ['admin_ids' => [7]],
        ]);
        $this->shopWith($t, 30);
        Account::query()->update(['expires_at' => now()->addDay(), 'status' => 'active']);

        // The dispatcher on its own: it may scan accounts, but only to collect tenant ids.
        Queue::fake();
        [, $dispatchSql] = $this->countQueries(fn () => $this->artisan('bot:expiry-reminders')->run());

        $accountReads = array_values(array_filter($dispatchSql, fn ($q) => str_contains($q, 'from "accounts"')));
        $this->assertNotEmpty($accountReads);
        foreach ($accountReads as $q) {
            $this->assertStringContainsString(
                'distinct "tenant_id"',
                $q,
                'the dispatcher must read tenant ids, never hydrate services',
            );
        }
        Queue::assertPushed(SendExpiryRemindersJob::class, 1);

        // The job that actually sends: every read of the service table has to be bounded.
        [, $jobSql] = $this->countQueries(fn () => (new SendExpiryRemindersJob($t->id))->handle());

        $selects = array_values(array_filter(
            $jobSql,
            fn ($q) => str_contains($q, 'from "accounts"') && str_starts_with($q, 'select'),
        ));
        $this->assertNotEmpty($selects);
        foreach ($selects as $q) {
            $this->assertStringContainsString('limit', $q, 'the account sweep must be paged, not unbounded');
        }
    }

    /**
     * Telegram's send budget is per BOT, so reminding shop after shop in one serial loop capped the
     * whole install at a single tenant's ~28 msg/s. One job per tenant is what lets the shops
     * remind concurrently, each against its own budget.
     */
    public function test_expiry_reminders_dispatch_one_job_per_tenant(): void
    {
        Queue::fake();

        foreach (['a', 'b', 'c'] as $i => $slug) {
            $t = Tenant::create([
                'slug' => "shop-{$slug}", 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT',
                'bot_token' => '1:T', 'status' => 'active',
            ]);
            $this->shopWith($t, 2);
            Account::where('tenant_id', $t->id)->update(['expires_at' => now()->addDay(), 'status' => 'active']);
        }

        $this->artisan('bot:expiry-reminders')->assertSuccessful();

        Queue::assertPushed(SendExpiryRemindersJob::class, 3);
        // Behind the customer-facing work, never in front of it.
        Queue::assertPushed(SendExpiryRemindersJob::class, fn ($job) => $job->queue === 'bulk');
    }

    /** --limit must actually bound the work, not just trim an already-hydrated collection. */
    public function test_auto_renew_limit_bounds_the_rows_it_loads(): void
    {
        $t = $this->tenant();
        $this->shopWith($t, 25);
        Account::query()->update([
            'expires_at' => now()->addHours(6),
            'status' => 'active',
            'meta' => json_encode(['auto_renew' => true]),
        ]);

        [, $sql] = $this->countQueries(fn () => $this->artisan('bot:auto-renew', ['--limit' => 5])->run());

        $selects = array_values(array_filter($sql, fn ($q) => str_contains($q, 'from "accounts"')));
        $this->assertNotEmpty($selects);
        foreach ($selects as $q) {
            $this->assertStringContainsString('limit', $q, '--limit must reach the query');
        }
    }

    /**
     * The account sync fans out one job per panel so panels are polled concurrently. Inline, a
     * 10 000-service shop needed 25 hours of half-hourly runs for a single full pass.
     */
    public function test_account_sync_fans_out_one_job_per_active_panel(): void
    {
        Queue::fake();
        $t = $this->tenant();

        foreach (['P1', 'P2', 'P3'] as $i => $name) {
            Panel::create([
                'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => $name,
                'base_url' => "http://p{$i}.test", 'token' => 'k',
                'status' => $name === 'P3' ? 'disabled' : 'active', 'audience' => 'all',
            ]);
        }

        $this->artisan('bot:sync-accounts')->assertSuccessful();

        // Two active panels → two jobs; the disabled one is not polled.
        Queue::assertPushed(SyncPanelAccountsJob::class, 2);
        // On its own queue: behind a large broadcast on `bulk`, every sync used to wait.
        Queue::assertPushed(fn (SyncPanelAccountsJob $j) => $j->queue === 'sync');
    }

    /**
     * A suspended shop's panels are not polled at all.
     *
     * These are servers the tenant already walked away from: the DNS record is usually gone, so
     * every request waits out a resolve/connect timeout on the bulk queue, and the notification
     * the job ends with goes through a bot token the tenant revoked on the way out — one logged
     * 401 per attempt. Half-hourly, forever, for shops that stopped paying. The panel's own
     * status stays 'active' when a tenant is suspended, so filtering on that is not enough.
     */
    public function test_account_sync_skips_panels_belonging_to_suspended_tenants(): void
    {
        Queue::fake();

        $live = $this->tenant();
        $gone = Tenant::create([
            'slug' => 'lapsed', 'name' => 'Lapsed', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => null, 'status' => 'suspended', 'branding' => ['admin_ids' => [8]],
        ]);

        foreach ([$live, $gone] as $owner) {
            Panel::create([
                'tenant_id' => $owner->id, 'type' => '3x-ui', 'name' => "P{$owner->id}",
                'base_url' => "http://p{$owner->id}.test", 'token' => 'k',
                'status' => 'active', 'audience' => 'all',
            ]);
        }

        $this->artisan('bot:sync-accounts')->assertSuccessful();

        Queue::assertPushed(SyncPanelAccountsJob::class, 1);
        Queue::assertPushed(
            fn (SyncPanelAccountsJob $j) => $j->panelId === Panel::where('tenant_id', $live->id)->value('id'),
        );
    }

    /**
     * A sync pass must read its page in ONE bulk call, not one call per account.
     *
     * getAccount() per account was the hard ceiling on usage freshness: two HTTP round-trips each on
     * 3x-ui, so a 500-account page meant 1 000 sequential requests and a 10 000-account panel needed
     * ten hours of half-hourly runs for a single full pass. Traffic figures and the 80/95/100% quota
     * warnings ran up to a day behind on the busiest panels.
     */
    public function test_account_sync_reads_its_page_in_one_bulk_call(): void
    {
        FakePanelAdapter::$getAccountCalls = [];
        FakePanelAdapter::$getAccountsBatches = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $t = $this->tenant();
        $panel = $this->shopWith($t, 12);

        (new SyncPanelAccountsJob($panel->id))->handle(app(PanelAdapterFactory::class));

        $this->assertCount(1, FakePanelAdapter::$getAccountsBatches, 'the page must be one request');
        $this->assertCount(12, FakePanelAdapter::$getAccountsBatches[0]);
        $this->assertSame([], FakePanelAdapter::$getAccountCalls, 'no per-account fallback was needed');
    }

    /** An account the panel no longer knows about is skipped, not zeroed out. */
    public function test_a_sync_leaves_an_account_the_panel_does_not_return_untouched(): void
    {
        FakePanelAdapter::$getAccountsBatches = [];
        $this->app->instance(PanelAdapterFactory::class, new UnknownAccountPanelAdapterFactory);

        $t = $this->tenant();
        $panel = $this->shopWith($t, 2);
        Account::query()->update(['used_traffic_bytes' => 999, 'status' => 'active']);

        (new SyncPanelAccountsJob($panel->id))->handle(app(PanelAdapterFactory::class));

        // The adapter returns nothing for anyone; usage must survive rather than reset to 0.
        foreach (Account::all() as $account) {
            $this->assertSame(999, (int) $account->used_traffic_bytes);
            $this->assertNull($account->last_sync_at, 'an unknown account was not synced');
        }
    }

    /**
     * Guard for the whole class of bug: a scheduled command that DMs customers must go through
     * TelegramSender, which shares the fleet-wide send budget and waits out a 429 instead of
     * discarding the recipient as "blocked". Calling BotFactory in a fan-out loop is what made
     * every one of these silently lose customers on a busy queue.
     */
    public function test_no_scheduled_command_sends_to_customers_outside_the_rate_gate(): void
    {
        // Single-recipient utilities: one bot, one chat, no fan-out to pace. TelegramSender is the
        // sanctioned home of the call — it is what owns the cache and the gate.
        $exempt = [
            'PollBotCommand', 'SetWebhookCommand', 'BackupDatabaseCommand', 'BackupPanelsCommand',
            'TelegramSender',
            // Sends to nobody: one setChatMenuButton call against the bot itself, on a fresh bot
            // BECAUSE it must have no update in flight (otherwise the button is set for one chat
            // instead of the bot's default). No recipient, no fan-out, nothing to pace.
            'BotMenuButton',
            // Asks, never tells: one getMe() per shop, carrying no chat_id and no text. There is no
            // recipient to lose to a 429 and nothing for the fleet budget to pace — the per-bot
            // limit it counts against belongs to that shop's own token, once a day.
            'RefreshBotIdentityCommand',
        ];
        $offenders = [];

        // Jobs and Support are swept too, not just commands: AdminNotifier lived in Support and
        // built a fresh Nutgram per alert, ungated — on the paid-order path, sharing the tenant's
        // bot token (and therefore its send budget) with the customer's own config delivery.
        $files = [
            ...glob(app_path('Console/Commands/*.php')),
            ...glob(app_path('Jobs/*.php')),
            ...glob(app_path('Support/*.php')),
        ];

        foreach ($files as $file) {
            $name = basename($file, '.php');
            if (in_array($name, $exempt, true)) {
                continue;
            }
            $src = file_get_contents($file);
            if (preg_match('/BotFactory::make\s*\(/', $src)) {
                $offenders[] = $name;
            }
        }

        $this->assertSame([], $offenders, 'these still send outside the rate gate: '.implode(', ', $offenders));
    }

    // ── scale shape of the checkout + broadcast paths ───────────────────

    /**
     * Regression: node selection ran one COUNT with a correlated `orders.meta->location_id`
     * subquery PER candidate node, on every purchase. Adding nodes must not add queries.
     */
    public function test_node_selection_cost_does_not_grow_with_the_number_of_nodes(): void
    {
        $t = $this->tenant();
        $panel = Panel::create([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $cat = Category::create(['tenant_id' => $t->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $cat->id, 'name' => 'p', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        // `$from` keeps every ref distinct across the two calls. Without it the second batch
        // restarted at 0 and re-created inbounds 0 and 1, which one panel cannot have twice — the
        // test wanted 2 nodes then 12, and was silently building 2 then 10-plus-2-duplicates.
        $attach = function (int $n, int $from) use ($t, $panel, $plan) {
            for ($i = $from; $i < $from + $n; $i++) {
                $loc = Location::create([
                    'tenant_id' => $t->id, 'panel_id' => $panel->id, 'name' => "L{$i}",
                    'external_ref' => (string) $i, 'sale_enabled' => true, 'capacity' => 100,
                ]);
                $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);
            }
        };

        $attach(2, 0);
        [$few] = $this->countQueries(fn () => app(LocationSelector::class)->candidates($plan->fresh()));

        $attach(10, 2);
        [$many] = $this->countQueries(fn () => app(LocationSelector::class)->candidates($plan->fresh()));

        // 6× the nodes, same query count: the per-node COUNT is now one group-by.
        $this->assertSame($few, $many, "2 nodes: {$few} queries, 12 nodes: {$many}");
    }

    /** With no capacity configured the counts only feed a tie-break, so the query is skipped. */
    public function test_node_selection_skips_the_load_query_when_no_capacity_is_set(): void
    {
        $t = $this->tenant();
        $panel = Panel::create([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $cat = Category::create(['tenant_id' => $t->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $cat->id, 'name' => 'p', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        foreach (range(0, 3) as $i) {
            $loc = Location::create([
                'tenant_id' => $t->id, 'panel_id' => $panel->id, 'name' => "L{$i}",
                'external_ref' => (string) $i, 'sale_enabled' => true, 'capacity' => null,
            ]);
            $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);
        }

        [, $sql] = $this->countQueries(fn () => app(LocationSelector::class)->candidates($plan->fresh()));

        $this->assertEmpty(
            array_filter($sql, fn ($q) => str_contains($q, 'count(*)') && str_contains($q, 'location_id')),
            'no capacity anywhere → no load query needed',
        );
    }

    /**
     * Regression: the recipient list was plucked at the call site and shipped in the job payload.
     * A shop-sized broadcast has to leave the dispatching request with O(1) rows.
     */
    public function test_broadcast_dispatch_does_not_materialise_recipients(): void
    {
        Queue::fake();
        $t = $this->tenant();
        for ($i = 0; $i < 40; $i++) {
            BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5000 + $i]);
        }

        BroadcastMessageJob::dispatch($t->id, [], 'hi', segment: 'all');

        Queue::assertPushed(
            BroadcastMessageJob::class,
            fn (BroadcastMessageJob $j) => $j->telegramIds === [] && $j->segment === 'all',
        );
    }

    /** The root job pages the segment into chunk jobs and every recipient is covered exactly once. */
    public function test_broadcast_root_job_pages_the_segment_into_chunks(): void
    {
        // Needs a live token: the root job bails out for a tenant with no bot.
        $t = Tenant::create([
            'slug' => 'paged', 'name' => 'Paged', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => '123:TEST', 'status' => 'active', 'branding' => ['admin_ids' => [7]],
        ]);
        for ($i = 0; $i < 40; $i++) {
            BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 6000 + $i]);
        }

        Queue::fake();
        (new BroadcastMessageJob($t->id, [], 'hi', null, null, 0, null, null, false, null, false, 'all'))->handle();

        $seen = [];
        Queue::assertPushed(BroadcastMessageJob::class, function ($job) use (&$seen) {
            $this->assertNotNull($job->batchId, 'chunk jobs carry a batch id');
            $seen = array_merge($seen, $job->telegramIds);

            return true;
        });

        sort($seen);
        $this->assertSame(range(6000, 6039), $seen, 'every recipient reached exactly one chunk');
    }
}

/** A panel that knows none of the accounts we ask about — an id deleted panel-side. */
class UnknownAccountPanelAdapter extends FakePanelAdapter
{
    public function getAccounts(array $externalIds): array
    {
        return [];
    }
}

class UnknownAccountPanelAdapterFactory extends PanelAdapterFactory
{
    public function make(Panel $panel): PanelAdapter
    {
        return new UnknownAccountPanelAdapter;
    }

    /**
     * Regression: the resume check ran one SELECT per user, so a 10 000-user segment issued 10 000
     * queries against a ledger that only grows. It is now one per chunk.
     */
    public function test_mass_credit_resume_check_is_one_query_per_chunk(): void
    {
        $t = $this->tenant();
        for ($i = 0; $i < 12; $i++) {
            BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 2000 + $i]);
        }

        (new MassWalletCreditJob($t->id, 'all', 5000, null, 'mc-1'))->handle(app(WalletService::class));
        $this->assertSame(12, BotUser::where('tenant_id', $t->id)->where('wallet_balance', 5000)->count());

        // Re-running the same batch must credit nobody a second time...
        [$queries] = $this->countQueries(
            fn () => (new MassWalletCreditJob($t->id, 'all', 5000, null, 'mc-1'))->handle(app(WalletService::class))
        );
        $this->assertSame(12, BotUser::where('tenant_id', $t->id)->where('wallet_balance', 5000)->count());

        // ...and the no-op pass must be a handful of queries, not one per user.
        $this->assertLessThan(12, $queries, "a fully-resumed pass took {$queries} queries for 12 users");
    }

    /**
     * Mass credit must fan out into chunk-jobs rather than walk the whole segment in one job.
     *
     * As a single job it ran at Telegram's ~28 notifies/second — about 100 000 users an hour — so
     * anything larger blew past `timeout`, was SIGKILLed mid-run, and with tries = 1 was never
     * resumed. The batch-marker idempotency existed precisely to make a resume safe and could never
     * be reached, so a big shop's mass credit silently half-completed.
     */
    public function test_mass_credit_fans_out_into_chunk_jobs(): void
    {
        Queue::fake();
        $t = $this->tenant();
        for ($i = 0; $i < 5; $i++) {
            BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 3000 + $i]);
        }

        // The root job pages the segment and dispatches; it must credit nobody itself.
        (new MassWalletCreditJob($t->id, 'all', 5000, null, 'mc-fan'))->handle(app(WalletService::class));

        $this->assertSame(0, BotUser::where('tenant_id', $t->id)->where('wallet_balance', 5000)->count());
        Queue::assertPushed(
            MassWalletCreditJob::class,
            fn (MassWalletCreditJob $j) => $j->userIds !== [] && $j->userIds !== null && $j->queue === 'bulk',
        );
    }

    /** Every user in the segment lands in exactly one chunk — nobody credited twice, nobody missed. */
    public function test_every_user_in_a_mass_credit_lands_in_exactly_one_chunk(): void
    {
        Queue::fake();
        $t = $this->tenant();
        $expected = [];
        for ($i = 0; $i < 7; $i++) {
            $expected[] = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 4000 + $i])->id;
        }

        (new MassWalletCreditJob($t->id, 'all', 1000, null, 'mc-cover'))->handle(app(WalletService::class));

        $seen = [];
        foreach (Queue::pushed(MassWalletCreditJob::class) as $job) {
            if ($job->userIds !== null) {
                $seen = [...$seen, ...$job->userIds];
            }
        }

        sort($seen);
        sort($expected);
        $this->assertSame($expected, $seen, 'every user reached exactly one chunk');
    }
}
