<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\CleanupTrialsCommand;
use App\Console\Commands\PurgeCommand;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\CheckPanelHealthJob;
use App\Jobs\ShopExportJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\PanelHealth;
use App\Panels\PanelAdapterFactory;
use App\Services\ShopExport\ExportFiles;
use App\Services\ShopExport\ExportGate;
use App\Services\ShopExport\ExportPackager;
use App\Services\ShopExport\ShopExporter;
use App\Support\ExportSchedule;
use App\Support\NotificationChannels;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\HookedAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Edge cases of the scheduled sweeps and the panel jobs, each one a fix that used to fail quietly.
 *
 *  1. TelegramSender: a revoked bot TOKEN (401) is `failed`, not `skipped` — so a broadcast through a
 *     dead token no longer files every customer as «blocked the bot» — and a shop with no bot at all
 *     is `failed` too; only an empty chat id is `skipped`.
 *  2. ShopExportJob: an automatic backup whose first admin DM refuses falls through to the next
 *     admin; the schedule is paused only when the backups CHANNEL refuses, never because DMs did.
 *  3. Account::removeForSweep(): purge and trial cleanup keep the row while the panel refuses the
 *     delete (counted, three strikes), and the trial survey is asked only of a trial that really goes.
 *  4. SyncPanelAccountsJob: a panel-side extension re-arms the expiry reminders; «started» is claimed
 *     atomically in the database so two overlapping passes tell the customer once.
 *  5. CheckPanelHealthJob: a probe never re-enables a panel an admin disabled while it ran.
 *  6. bot:backup: a dump that throws leaves no partial file and fails the command.
 */
class ScheduledJobsPanelsEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 7001;

    private const PARTNER = 7003;

    private const CHANNEL = -1005550001;

    private ?Nutgram $fake = null;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        File::deleteDirectory(ExportFiles::root());
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function shop(array $attrs = [], array $branding = []): Tenant
    {
        $i = ++$this->n;

        return Tenant::create(array_merge([
            'slug' => 'sj'.$i, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SJ{$i}", 'bot_username' => "sjbot{$i}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::OWNER, self::PARTNER]], $branding),
        ], $attrs));
    }

    private function queue(int $status, ?string $description = null, array $result = ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']]): void
    {
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response($status, ['Content-Type' => 'application/json'], json_encode($status === 200
            ? ['ok' => true, 'result' => $result]
            : ['ok' => false, 'error_code' => $status, 'description' => $description])));
    }

    private function queueDocument(): void
    {
        $this->queue(200, null, [
            'message_id' => 31, 'date' => 1000, 'chat' => ['id' => self::OWNER, 'type' => 'private'],
            'document' => ['file_id' => 'DOC-FILE-ID', 'file_unique_id' => 'u'],
        ]);
    }

    /** @return list<array{method:string, body:string}> */
    private function calls(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = ['method' => basename($r['request']->getUri()->getPath()), 'body' => TelegramRequests::raw($r['request'])];
            }
        }

        return $out;
    }

    private function callsTo(string $method): array
    {
        return array_values(array_filter($this->calls(), fn (array $c) => $c['method'] === $method));
    }

    // ── 1. TelegramSender outcomes ──────────────────────────────────────

    /** A customer who blocked the bot is a skip, with the recipient as the reason — the case a broadcast files as «blocked». */
    public function test_a_blocked_customer_is_still_a_skipped_send(): void
    {
        $this->queue(403, 'Forbidden: bot was blocked by the user');

        [$outcome, , $why] = TelegramSender::send('sj', fn () => $this->fake->sendMessage(text: 'x', chat_id: 5));

        $this->assertSame('skipped', $outcome);
        $this->assertSame(TelegramSender::GONE_RECIPIENT, $why);
    }

    /** A «customer» that is another bot can never receive a broadcast: skipped, not a logged failure. */
    public function test_a_recipient_that_is_a_bot_is_a_skipped_send(): void
    {
        foreach ([[403, "Forbidden: the bot can't send messages to the bot"], [400, 'Bad Request: USER_BOT_TO_BOT_DISABLED']] as [$status, $description]) {
            $this->queue($status, $description);

            [$outcome, , $why] = TelegramSender::send('sj', fn () => $this->fake->sendMessage(text: 'x', chat_id: 5));

            $this->assertSame('skipped', $outcome, $description);
            $this->assertSame(TelegramSender::GONE_RECIPIENT, $why, $description);
        }
    }

    /**
     * The harm this fixes: the owner's token was revoked, the broadcast ran, and every recipient was
     * filed as having blocked the bot — so after pasting a new token the whole base was missing from
     * every audience.
     */
    public function test_a_broadcast_through_a_revoked_token_does_not_mark_anyone_as_blocked(): void
    {
        $tenant = $this->shop();
        $a = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'A']);
        $b = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);
        $this->queue(401, 'Unauthorized');
        $this->queue(401, 'Unauthorized');

        (new BroadcastMessageJob($tenant->id, [5001, 5002], 'سلام', null, 'batch-401'))->handle();

        $this->assertNull($a->fresh()->blocked_bot_at);
        $this->assertNull($b->fresh()->blocked_bot_at);
        $this->assertSame(0, (int) Cache::get('bcast:batch-401:blocked', 0), 'not counted as «blocked the bot»');
        $this->assertSame(0, (int) Cache::get('bcast:batch-401:sent', 0));
        $this->assertGreaterThan(0, (int) Cache::get('bcast:batch-401:failed', 0), 'reported as a failure instead');
    }

    // ── 2. automatic backup to admins' DMs ──────────────────────────────

    private function runAutomatic(Tenant $tenant, int $chatId, array $alsoTo = []): void
    {
        [$owner] = ExportGate::begin($tenant->id, cooldown: false);
        (new ShopExportJob($tenant->id, $chatId, null, $owner, null, null, $alsoTo, true))
            ->handle(app(ShopExporter::class), app(ExportPackager::class));
    }

    /** One admin who blocked the bot is one reader gone, not the backup lost: the next admin takes the upload. */
    public function test_a_backup_falls_through_to_the_next_admin_when_the_first_dm_is_blocked(): void
    {
        $tenant = $this->shop();
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $this->queue(403, 'Forbidden: bot was blocked by the user');
        $this->queueDocument();

        $this->runAutomatic($tenant, self::OWNER, [['chat_id' => self::PARTNER, 'thread_id' => null]]);

        $docs = $this->callsTo('sendDocument');
        $this->assertCount(2, $docs, 'the refused attempt, then the next admin\'s upload');
        $this->assertStringContainsString('name="chat_id"'."\r\n\r\n".self::OWNER, $docs[0]['body']);
        $this->assertStringContainsString('name="chat_id"'."\r\n\r\n".self::PARTNER, $docs[1]['body']);
        $this->assertSame([], $this->callsTo('sendMessage'), 'the run succeeded: nobody is told it failed');
        $this->assertTrue(ExportSchedule::forTenant($tenant->fresh())['enabled']);
        $this->assertFalse(ExportGate::running($tenant->id));
    }

    /** Every DM refusing is a failed run to try again — not a destination gone, so the schedule stays on. */
    public function test_a_backup_whose_every_dm_refuses_fails_without_switching_the_schedule_off(): void
    {
        $tenant = $this->shop();
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $this->queue(403, 'Forbidden: bot was blocked by the user');
        $this->queue(403, 'Forbidden: bot was blocked by the user');
        $this->queue(200);   // the «بکاپ خودکار ساخته نشد» notice
        $this->queue(200);

        $this->runAutomatic($tenant, self::OWNER, [['chat_id' => self::PARTNER, 'thread_id' => null]]);

        $this->assertCount(2, $this->callsTo('sendDocument'), 'both admins were tried');
        $this->assertTrue(ExportSchedule::forTenant($tenant->fresh())['enabled'], 'DMs refusing is not the channel refusing');
        $notices = implode("\n", array_column($this->callsTo('sendMessage'), 'body'));
        $this->assertStringContainsString('بکاپ خودکار ساخته نشد', $notices);
        $this->assertStringNotContainsString('بکاپ خودکار خاموش شد', $notices);
    }

    /** The backups CHANNEL refusing is the destination gone: paused, and never quietly redirected to DMs. */
    public function test_a_channel_that_refuses_pauses_the_schedule_and_does_not_fall_through_to_dms(): void
    {
        $tenant = $this->shop();
        NotificationChannels::put($tenant, 'backups', [
            'chat_id' => self::CHANNEL, 'title' => 'بکاپ‌ها', 'thread_id' => null,
            'topic_name' => null, 'is_forum' => false, 'staff_review' => false,
        ]);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $this->queue(403, 'Forbidden: bot was kicked from the channel chat');
        $this->queue(200);
        $this->queue(200);

        $this->runAutomatic($tenant, self::CHANNEL, [['chat_id' => self::PARTNER, 'thread_id' => null]]);

        $this->assertCount(1, $this->callsTo('sendDocument'), 'the file is not handed to a DM instead');
        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled']);
        $this->assertStringContainsString('بکاپ خودکار خاموش شد', implode("\n", array_column($this->callsTo('sendMessage'), 'body')));
    }

    // ── 3. removeForSweep: purge and trial cleanup ──────────────────────

    /** @return array{0:Account,1:Panel} a bot-built service on a panel; $trial adds the trial flag */
    private function service(Tenant $tenant, string $ext, bool $trial = false): array
    {
        $panel = Panel::where('tenant_id', $tenant->id)->first() ?? Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 4242], ['first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
            'meta' => $trial ? ['trial' => true] : [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => $ext, 'status' => 'expired',
            'expires_at' => now()->subDays(20), 'data_limit_gb' => 1,
            'meta' => $trial ? ['trial' => true] : [],
        ]);

        return [$account, $panel];
    }

    public function test_purge_keeps_an_expired_service_the_panel_refused_to_delete_and_counts_the_attempt(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'old-1');
        FakePanelAdapter::$failDelete = true;

        $this->artisan(PurgeCommand::class)->assertSuccessful();

        $kept = Account::find($account->id);
        $this->assertNotNull($kept, 'a client still on the panel must keep its owner record');
        $this->assertSame(1, $kept->meta['panel_delete_attempts']);
        $this->assertSame([], FakePanelAdapter::$deleted);
    }

    public function test_purge_lets_the_row_go_after_three_failed_attempts_over_a_day(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'old-2');
        FakePanelAdapter::$failDelete = true;

        $this->artisan(PurgeCommand::class);
        $this->artisan(PurgeCommand::class);
        $this->assertSame(Account::PANEL_DELETE_ATTEMPTS - 1, Account::find($account->id)->meta['panel_delete_attempts']);

        // Three refusals inside the hour are an outage, not a panel that is gone: still kept.
        $this->artisan(PurgeCommand::class)->assertSuccessful();
        $this->assertNotNull(Account::find($account->id), 'three tries in an hour is a panel down, not gone');

        $this->travel(Account::PANEL_DELETE_GRACE_HOURS + 1)->hours();
        $this->artisan(PurgeCommand::class)->assertSuccessful();

        $this->assertNull(Account::find($account->id), 'a panel that is gone for good cannot pin the row for ever');
    }

    /**
     * A refused delete is logged when it starts failing and when the row is let go — not on each of
     * the ~96 retries in between. Seen in production: one panel admin without `users.delete`,
     * hundreds of identical ERRORs a day from the fifteen-minute trial cleanup.
     */
    public function test_a_refused_delete_is_reported_once_not_on_every_retry(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'old-quiet');
        FakePanelAdapter::$failDelete = true;
        Exceptions::fake();

        $this->artisan(PurgeCommand::class);
        $this->artisan(PurgeCommand::class);

        $this->assertSame(Account::PANEL_DELETE_ATTEMPTS - 1, Account::find($account->id)->meta['panel_delete_attempts']);
        Exceptions::assertReportedCount(1);

        $this->travel(Account::PANEL_DELETE_GRACE_HOURS + 1)->hours();
        $this->artisan(PurgeCommand::class);

        $this->assertNull(Account::find($account->id));
        Exceptions::assertReportedCount(2);   // …and once more as the row goes, so the orphan is on record
    }

    public function test_purge_removes_the_row_at_once_when_the_panel_delete_works(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'old-3');

        $this->artisan(PurgeCommand::class)->assertSuccessful();

        $this->assertNull(Account::find($account->id));
        $this->assertSame(['old-3'], FakePanelAdapter::$deleted);
    }

    public function test_a_trial_the_panel_refuses_to_delete_is_kept_and_not_asked_for_feedback_yet(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'trial-1', trial: true);
        FakePanelAdapter::$failDelete = true;

        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNotNull(Account::find($account->id));
        $this->assertSame(1, Account::find($account->id)->meta['panel_delete_attempts']);
        $this->assertSame(0, Feedback::count(), 'the survey is for a trial that is really going');
        $this->assertSame([], $this->callsTo('sendMessage'));
    }

    public function test_the_trial_survey_is_asked_once_when_the_row_finally_goes(): void
    {
        $tenant = $this->shop();
        [$account] = $this->service($tenant, 'trial-2', trial: true);
        $account->forceFill(['meta' => ['trial' => true, 'panel_delete_attempts' => Account::PANEL_DELETE_ATTEMPTS - 1,
            'panel_delete_failing_since' => now()->subHours(Account::PANEL_DELETE_GRACE_HOURS + 1)->toIso8601String()]])->save();
        FakePanelAdapter::$failDelete = true;

        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNull(Account::find($account->id));
        $this->assertSame(1, Feedback::count());
        $this->assertCount(1, $this->callsTo('sendMessage'), 'the question goes out as the trial is removed');
    }

    /** One customer's failed survey must not stop every other trial's cleanup. */
    public function test_a_failing_survey_does_not_stop_the_other_trials_being_cleaned(): void
    {
        $tenant = $this->shop();
        [$first] = $this->service($tenant, 'trial-a', trial: true);
        [$second] = $this->service($tenant, 'trial-b', trial: true);
        $thrown = 0;
        Event::listen('eloquent.creating: '.Feedback::class, function () use (&$thrown) {
            if ($thrown++ === 0) {
                throw new RuntimeException('survey could not be built');
            }
        });

        try {
            $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();
        } finally {
            Event::forget('eloquent.creating: '.Feedback::class);
        }

        $this->assertSame(2, $thrown, 'both surveys were attempted; the first one blew up');
        $this->assertNull(Account::find($first->id), 'the trial whose survey failed is still removed');
        $this->assertNull(Account::find($second->id), 'and the next one is reached');
        $this->assertSame(1, Feedback::count());
    }

    // ── 4. SyncPanelAccountsJob ─────────────────────────────────────────

    /** A live service on an active panel, with the tenant's bot as the customer's. */
    private function syncService(array $accountAttrs = []): Account
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc-1', 'status' => 'active', 'expires_at' => now()->addDays(5),
            'data_limit_gb' => 10,
            'meta' => ['reminders_sent' => ['3d', '1d'], 'expiry_reminded' => true],
        ], $accountAttrs));
    }

    private function sync(Account $account): void
    {
        (new SyncPanelAccountsJob($account->panel_id))->handle(app(PanelAdapterFactory::class));
    }

    public function test_an_expiry_pushed_forward_on_the_panel_re_arms_the_reminders(): void
    {
        $account = $this->syncService();
        FakePanelAdapter::$expiries['acc-1'] = now()->addDays(35);

        $this->sync($account);

        $fresh = $account->fresh();
        $this->assertTrue($fresh->expires_at->gt(now()->addDays(30)), 'the panel\'s date was taken over');
        $this->assertSame([], $fresh->meta['reminders_sent'], 'the customer must hear «۳ روز / ۱ روز مانده» again');
        $this->assertFalse($fresh->meta['expiry_reminded']);
    }

    /** A panel that words the same moment a little differently is not an extension. */
    public function test_an_expiry_within_the_hour_of_the_stored_one_leaves_the_reminders_alone(): void
    {
        $account = $this->syncService();
        FakePanelAdapter::$expiries['acc-1'] = $account->expires_at->copy()->addMinutes(30);

        $this->sync($account);

        $meta = $account->fresh()->meta;
        $this->assertSame(['3d', '1d'], $meta['reminders_sent']);
        $this->assertTrue($meta['expiry_reminded']);
    }

    public function test_an_expiry_pulled_earlier_leaves_the_reminders_alone(): void
    {
        $account = $this->syncService();
        FakePanelAdapter::$expiries['acc-1'] = now()->addDays(2);

        $this->sync($account);

        $this->assertSame(['3d', '1d'], $account->fresh()->meta['reminders_sent']);
    }

    private function heldService(): Account
    {
        return $this->syncService([
            'expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30, 'meta' => [],
        ]);
    }

    /** Control: the pass that flips the flag is the one that tells the customer — exactly once. */
    public function test_the_started_notice_goes_out_once_and_the_flag_is_flipped(): void
    {
        $account = $this->heldService();
        FakePanelAdapter::$expiries['acc-1'] = now()->addDays(30);

        $this->sync($account);
        $this->sync($account);   // a second pass finds nothing to flip

        $this->assertFalse((bool) $account->fresh()->starts_on_first_use);
        $this->assertCount(1, $this->callsTo('sendMessage'));
    }

    /**
     * The held sweep and the full sweep both hold the account with the flag still set. The other one
     * has flipped it between this pass loading its copy and writing: nothing is left to claim.
     */
    public function test_no_started_notice_goes_out_when_another_pass_already_claimed_it(): void
    {
        $account = $this->heldService();
        FakePanelAdapter::$expiries['acc-1'] = now()->addDays(30);
        $this->app->instance(PanelAdapterFactory::class, new HookedAdapterFactory(
            // runs after the job loaded its copy (flag true) and before it writes
            getAccounts: fn () => Account::whereKey($account->id)->update(['starts_on_first_use' => false]),
        ));

        $this->sync($account);

        $this->assertSame([], $this->callsTo('sendMessage'), 'the other pass told the customer; this one stays quiet');
        $this->assertFalse((bool) $account->fresh()->starts_on_first_use);
    }

    /**
     * The claim went in and the write that goes with it failed: the claim is handed back, or the next
     * pass found the flag already off and the customer was never told their clock had started.
     */
    public function test_a_started_claim_whose_write_failed_is_handed_back_for_the_next_pass(): void
    {
        $account = $this->heldService();
        FakePanelAdapter::$expiries['acc-1'] = now()->addDays(30);
        $failed = false;
        Account::updating(function (Account $a) use ($account, &$failed) {
            if (! $failed && $a->id === $account->id) {
                $failed = true;

                throw new RuntimeException('deadlock');
            }
        });

        $this->sync($account);

        $this->assertTrue($failed);
        $this->assertTrue((bool) $account->fresh()->starts_on_first_use, 'the claim is back');
        $this->assertSame([], $this->callsTo('sendMessage'));

        $this->sync($account);

        $this->assertFalse((bool) $account->fresh()->starts_on_first_use);
        $this->assertCount(1, $this->callsTo('sendMessage'), 'told on the pass that did write it');
    }

    // ── 5. CheckPanelHealthJob ──────────────────────────────────────────

    public function test_a_panel_disabled_while_the_probe_ran_stays_disabled(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'DE', 'base_url' => 'https://p.test:8000',
            'username' => 'admin', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
            'health' => ['fails' => 1],
        ]);
        // The probe fails (a second failure in a row would move it to `unreachable`) and, while it
        // is in flight, an admin switches the panel off.
        $factory = new HookedAdapterFactory(health: function () use ($panel) {
            Panel::whereKey($panel->id)->update(['status' => 'disabled']);

            return new PanelHealth(reachable: false, error: 'cURL error 28');
        });

        (new CheckPanelHealthJob($panel->id))->handle($factory);

        $fresh = $panel->fresh();
        $this->assertSame('disabled', $fresh->status, 'the late write must not override the admin');
        $this->assertSame(1, $fresh->health['fails'], 'and the stale reading is not written either');
    }

    /** A cURL message cut mid-character is invalid UTF-8; the reading is still written, the bad byte substituted. */
    public function test_a_probe_error_with_broken_utf8_is_still_recorded(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'DE', 'base_url' => 'https://p.test:8000',
            'username' => 'admin', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
            'health' => ['fails' => 0],
        ]);
        $factory = new HookedAdapterFactory(health: fn () => new PanelHealth(reachable: false, error: "cURL error 28: \xE2\x80"));

        (new CheckPanelHealthJob($panel->id))->handle($factory);

        $health = $panel->fresh()->health;
        $this->assertIsArray($health);
        $this->assertSame(1, $health['fails']);
        $this->assertStringStartsWith('cURL error 28', $health['error']);
    }

    public function test_a_probe_that_finds_the_panel_up_still_writes_its_reading(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'DE', 'base_url' => 'https://p.test:8000',
            'username' => 'admin', 'password' => 'pw', 'status' => 'unreachable', 'audience' => 'all',
            'health' => ['fails' => 3],
        ]);
        $factory = new HookedAdapterFactory(health: fn () => new PanelHealth(reachable: true, version: '1.2', latencyMs: 9));

        (new CheckPanelHealthJob($panel->id))->handle($factory);

        $fresh = $panel->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame(0, $fresh->health['fails']);
        $this->assertSame('1.2', $fresh->health['version']);
        $this->assertNotNull($fresh->last_health_at);
    }

    // ── 6. bot:backup ───────────────────────────────────────────────────

    /**
     * The dump cannot be made to throw on sqlite after the file exists, so what is pinned is the
     * command's contract: a throwing dump is FAILURE with no file left, not an uncaught exception.
     * (The driver check is spoofed to reach the dump; the backups directory is a plain file, so
     * DatabaseDumper's mkdir throws.)
     */
    public function test_a_dump_that_throws_fails_the_command_and_leaves_no_file_behind(): void
    {
        Storage::fake('local');
        $root = Storage::disk('local')->path('');
        File::ensureDirectoryExists($root);
        file_put_contents($root.'backups', 'not a directory');
        DB::partialMock()->shouldReceive('getDriverName')->andReturn('mysql');

        $this->artisan('bot:backup')->assertFailed();

        $this->assertSame([], glob($root.'backups/*.sql.gz') ?: []);
    }
}
