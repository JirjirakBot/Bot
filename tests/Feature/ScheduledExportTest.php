<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\NotifyChannelScreen;
use App\Jobs\ShopExportJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Services\ShopExport\ExportFiles;
use App\Services\ShopExport\ExportGate;
use App\Services\ShopExport\ExportPackager;
use App\Services\ShopExport\ShopExporter;
use App\Support\ExportSchedule;
use App\Support\NotificationChannels;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⏱ بکاپ خودکار» — the shop export on a timer, to the «💾 بکاپ اطلاعات» channel.
 *
 * What is pinned here is what goes wrong quietly with a timer that ships every customer's details:
 * a copy landing somewhere the owner did not choose (a scoped admin's channel, a scoped admin's DM),
 * a schedule that fires twice or never, a backup that stops without anybody being told, and a
 * schedule that eats the owner's own hourly export.
 */
class ScheduledExportTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 7001;

    private const SCOPED = 7002;

    private const PARTNER = 7003;

    private const CHANNEL = -1005550001;

    private ?Nutgram $sender = null;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        File::deleteDirectory(ExportFiles::root());
        parent::tearDown();
    }

    /** An owner, a second full admin, and an admin scoped to «settings» only. */
    private function shop(array $branding = []): Tenant
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "sx{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SX{$i}", 'bot_username' => "sxbot{$i}",
            'branding' => array_merge([
                'name' => 'فروشگاه',
                'admin_ids' => [self::OWNER, self::PARTNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['settings']],
            ], $branding),
        ]);
        foreach ([self::OWNER, self::PARTNER, self::SCOPED] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    private function withChannel(Tenant $tenant, ?int $thread = null): void
    {
        NotificationChannels::put($tenant, 'backups', [
            'chat_id' => self::CHANNEL, 'title' => 'بکاپ‌ها', 'thread_id' => $thread,
            'topic_name' => $thread ? 'بکاپ' : null, 'is_forum' => $thread !== null, 'staff_review' => false,
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the setting ─────────────────────────────────────────────────────

    public function test_the_owner_picks_an_interval_and_can_switch_it_off(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('dxauto', $this->tap($tenant, 'admin:dataexport'));
        $menu = $this->tap($tenant, 'dxauto');
        $this->assertStringContainsString('dxautoset:2', $menu);
        $this->assertStringContainsString('ncstream:backups', $menu, 'the destination is one tap away');

        $this->tap($tenant, 'dxautoset:6');
        $s = ExportSchedule::forTenant($tenant->fresh());
        $this->assertTrue($s['enabled']);
        $this->assertSame(6, $s['every_hours']);

        $this->tap($tenant, 'dxautooff');
        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled']);
    }

    public function test_an_interval_that_is_not_offered_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'dxautoset:1');

        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled'], 'one hour is not on the list');
    }

    public function test_a_scoped_admin_cannot_switch_backups_on(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'dxautoset:2', self::SCOPED);

        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled']);
    }

    // ── where it may go ─────────────────────────────────────────────────

    public function test_the_backup_stream_is_listed_among_the_notification_channels(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('ncstream:backups', $this->tap($tenant, 'admin:notifychannels'));
        $this->assertStringContainsString('ncarm:backups', $this->tap($tenant, 'ncstream:backups'));
    }

    /**
     * The point of OWNER_ONLY: a «settings» admin may route every other stream, and routing this one
     * to a channel of their own would hand them the customer list every few hours.
     */
    public function test_a_scoped_settings_admin_cannot_point_the_backup_stream_anywhere(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'ncarm:backups', self::SCOPED);
        $this->assertNull(BotUser::where('telegram_id', self::SCOPED)->first()->meta['nc_arm'] ?? null, 'nothing armed');

        // …while the same admin may still route an ordinary stream.
        $this->tap($tenant, 'ncarm:sales', self::SCOPED);
        $this->assertNotNull(BotUser::where('telegram_id', self::SCOPED)->first()->meta['nc_arm'] ?? null);
    }

    public function test_a_scoped_admin_cannot_disconnect_the_backup_channel_either(): void
    {
        $tenant = $this->shop();
        $this->withChannel($tenant);

        $this->tap($tenant, 'ncdel:backups', self::SCOPED);

        $this->assertNotNull(NotificationChannels::for($tenant->fresh(), 'backups'));
    }

    public function test_without_a_channel_the_backup_goes_to_full_admins_only(): void
    {
        $tenant = $this->shop();

        $to = array_column(ExportSchedule::destinations($tenant), 'chat_id');

        $this->assertSame([self::OWNER, self::PARTNER], $to, 'never the scoped admin');
    }

    // ── the cron ────────────────────────────────────────────────────────

    public function test_a_due_backup_is_queued_to_the_channel_and_its_topic_once(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant, thread: 44);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 6]);

        $this->artisan('bot:scheduled-exports')->assertExitCode(0);
        $this->artisan('bot:scheduled-exports')->assertExitCode(0);

        Queue::assertPushed(ShopExportJob::class, 1);
        Queue::assertPushed(ShopExportJob::class, fn (ShopExportJob $job) => $job->chatId === self::CHANNEL
            && $job->threadId === 44 && $job->alsoTo === [] && $job->automatic && $job->statusMessageId === null);
        $this->assertNotNull(ExportSchedule::lastRun($tenant->fresh()));
    }

    public function test_the_interval_is_honoured(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 6, 'last_run_at' => now()->subHours(2)->toIso8601String()]);

        $this->artisan('bot:scheduled-exports');
        Queue::assertNothingPushed();

        ExportSchedule::save($tenant->fresh(), ['last_run_at' => now()->subHours(6)->toIso8601String()]);
        $this->artisan('bot:scheduled-exports');
        Queue::assertPushed(ShopExportJob::class, 1);
    }

    public function test_switched_off_means_nothing_is_built(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => false, 'every_hours' => 2]);

        $this->artisan('bot:scheduled-exports');

        Queue::assertNothingPushed();
    }

    public function test_a_suspended_shop_is_not_backed_up(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $tenant->update(['status' => 'suspended']);

        $this->artisan('bot:scheduled-exports');

        Queue::assertNothingPushed();
    }

    public function test_with_no_channel_the_first_full_admin_uploads_and_the_others_get_copies(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);

        $this->artisan('bot:scheduled-exports');

        Queue::assertPushed(ShopExportJob::class, fn (ShopExportJob $job) => $job->chatId === self::OWNER
            && $job->alsoTo === [['chat_id' => self::PARTNER, 'thread_id' => null]]);
    }

    /** A running export is waited for — and the schedule is not marked, so it fires on the next tick. */
    public function test_a_running_export_defers_the_backup_without_spending_it(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        [$held] = ExportGate::begin($tenant->id);

        $this->artisan('bot:scheduled-exports');

        Queue::assertNothingPushed();
        $this->assertNull(ExportSchedule::lastRun($tenant->fresh()));
        ExportGate::release($tenant->id, $held);
    }

    /** The owner's hourly allowance is for taps; a backup must not use it up. */
    public function test_a_backup_leaves_the_owners_own_export_available(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);

        $this->artisan('bot:scheduled-exports');

        $this->assertSame(0, ExportGate::cooldownLeft($tenant->id));
    }

    // ── the job, run automatically ──────────────────────────────────────

    private function fakeSender(array $responses = []): Nutgram
    {
        $this->sender = Nutgram::fake(responses: $responses);
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();

        return $this->sender;
    }

    /** @return list<array{method:string, body:string}> */
    private function calls(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = ['method' => basename($r['request']->getUri()->getPath()), 'body' => TelegramRequests::raw($r['request'])];
            }
        }

        return $out;
    }

    private function documentSent(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'message_id' => 31, 'date' => 1000, 'chat' => ['id' => self::CHANNEL, 'type' => 'channel'],
            'document' => ['file_id' => 'DOC-FILE-ID', 'file_unique_id' => 'u'],
        ]]));
    }

    private function runAutomatic(Tenant $tenant, int $chatId, ?int $thread = null, array $alsoTo = []): void
    {
        [$owner] = ExportGate::begin($tenant->id, cooldown: false);
        (new ShopExportJob($tenant->id, $chatId, null, $owner, null, $thread, $alsoTo, true))
            ->handle(app(ShopExporter::class), app(ExportPackager::class));
    }

    public function test_an_automatic_backup_lands_in_the_topic_with_no_status_message(): void
    {
        $tenant = $this->shop();
        $this->fakeSender([$this->documentSent()]);

        $this->runAutomatic($tenant, self::CHANNEL, 44);

        $calls = $this->calls();
        $this->assertSame(['sendDocument'], array_column($calls, 'method'), 'the file and nothing else');
        $this->assertStringContainsString('name="message_thread_id"'."\r\n\r\n44", $calls[0]['body']);
        $this->assertStringContainsString('بکاپ خودکار', $calls[0]['body'], 'the caption says what it is');
        $this->assertFalse(ExportGate::running($tenant->id), 'the lock is released');
    }

    /**
     * The backup channel is where the file went, not who made it. Logged as the actor, its -100… id
     * overflowed the unsigned `actor_id` on MySQL and every automatic backup's audit row was lost.
     */
    public function test_an_automatic_backup_is_audited_with_no_actor_and_the_channel_it_went_to(): void
    {
        $tenant = $this->shop();
        $this->fakeSender([$this->documentSent()]);

        $this->runAutomatic($tenant, self::CHANNEL, 44);

        $row = AuditLog::where('action', 'shop.export')->sole();
        $this->assertNull($row->actor_id);
        $this->assertSame(self::CHANNEL, $row->changes['chat_id']);
        $this->assertTrue($row->changes['automatic']);
    }

    /** …and no caller can lose a row that way: a chat id is moved out of `actor_id`, never stored in it. */
    public function test_a_chat_id_passed_as_the_actor_is_kept_in_the_changes_instead(): void
    {
        $tenant = $this->shop();

        AuditLog::record($tenant->id, 'something.in.a.channel', self::CHANNEL, null, ['k' => 1]);
        AuditLog::record($tenant->id, 'something.by.a.person', 555000111);

        $chat = AuditLog::where('action', 'something.in.a.channel')->sole();
        $this->assertNull($chat->actor_id);
        $this->assertNull($chat->actor_type);
        $this->assertSame(['k' => 1, 'actor_chat_id' => self::CHANNEL], $chat->changes);
        $this->assertSame(555000111, (int) AuditLog::where('action', 'something.by.a.person')->sole()->actor_id);
    }

    public function test_the_other_full_admins_get_the_same_file_without_a_second_upload(): void
    {
        $tenant = $this->shop();
        $this->fakeSender([$this->documentSent()]);

        $this->runAutomatic($tenant, self::OWNER, null, [['chat_id' => self::PARTNER, 'thread_id' => null]]);

        $calls = $this->calls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('name="document"'."\r\n\r\nDOC-FILE-ID", $calls[1]['body'], 'the file_id, not the bytes again');
        $this->assertStringContainsString('name="chat_id"'."\r\n\r\n".self::PARTNER, $calls[1]['body']);
    }

    /** A backup that silently stops is found on the day it is needed; this one says so. */
    public function test_a_failed_automatic_backup_is_reported_on_the_ops_stream(): void
    {
        $tenant = $this->shop();
        // Telegram having a bad minute — not a refusal of the chat, which is the next test.
        $down = new Response(500, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error']));
        $this->fakeSender([$down, $this->messageSent(), $this->messageSent(), $this->messageSent()]);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);

        $this->runAutomatic($tenant, self::CHANNEL);

        $notice = collect($this->calls())->firstWhere('method', 'sendMessage');
        $this->assertNotNull($notice, 'somebody is told');
        $this->assertStringContainsString('بکاپ خودکار ساخته نشد', $notice['body']);
        $this->assertFalse(ExportGate::running($tenant->id));
        $this->assertTrue(ExportSchedule::forTenant($tenant->fresh())['enabled'], 'a bad minute does not switch the schedule off');
    }

    private function messageSent(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::OWNER, 'type' => 'private'], 'text' => 'x',
        ]]));
    }

    // ── the channel refuses the bot for good ────────────────────────────

    public function test_a_channel_that_threw_the_bot_out_switches_the_schedule_off_and_tells_the_owners(): void
    {
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $kicked = new Response(403, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked from the channel chat']));
        $this->fakeSender([$kicked, $this->messageSent(), $this->messageSent()]);

        $this->runAutomatic($tenant, self::CHANNEL);

        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled'], 'switched off — not rebuilt and refused every two hours for ever');
        $told = collect($this->calls())->where('method', 'sendMessage');
        $this->assertEqualsCanonicalizing([self::OWNER, self::PARTNER], $told->map(fn (array $t) => (int) json_decode($t['body'], true)['chat_id'])->values()->all(), 'the owner and the other full admin, in private; never the scoped admin');
        foreach ($told as $t) {
            $this->assertStringContainsString('بکاپ خودکار خاموش شد', $t['body']);
        }
        $this->assertTrue(AuditLog::where('action', 'shop.export.schedule_paused')->exists());
        $this->assertFalse(ExportGate::running($tenant->id));

        Queue::fake();
        $this->artisan('bot:scheduled-exports');
        Queue::assertNothingPushed();
    }

    public function test_losing_the_backup_channel_pauses_the_schedule_at_once(): void
    {
        $tenant = $this->shop();
        $this->withChannel($tenant);
        ExportSchedule::save($tenant, ['enabled' => true, 'every_hours' => 2]);
        $this->fakeSender([$this->messageSent(), $this->messageSent(), $this->messageSent()]);

        app(NotifyChannelScreen::class)->warnIfLost($tenant, self::CHANNEL, 'بکاپ‌ها');

        $this->assertFalse(ExportSchedule::forTenant($tenant->fresh())['enabled']);
        $text = implode("\n", array_column($this->calls(), 'body'));
        $this->assertStringContainsString('بکاپ خودکار خاموش شد', $text);
        $this->assertStringNotContainsString('به پیوی ادمین‌ها ارسال می‌شوند', $text, 'a backup is never quietly redirected to a private chat');
    }

    // ── the job re-asks whether the shop is trading, and whether the lock is still its own ──

    public function test_a_shop_suspended_while_its_backup_waited_in_the_queue_is_not_exported(): void
    {
        $tenant = $this->shop();
        $this->withChannel($tenant);
        $this->fakeSender();
        [$owner] = ExportGate::begin($tenant->id, cooldown: false);
        $tenant->update(['status' => 'suspended']);

        (new ShopExportJob($tenant->id, self::CHANNEL, null, $owner, null, null, [], true))
            ->handle(app(ShopExporter::class), app(ExportPackager::class));

        $this->assertSame([], $this->calls(), 'nothing built, nothing sent');
        $this->assertFalse(ExportGate::running($tenant->id), 'and the lock is given back');
    }

    public function test_a_resellers_bot_whose_seller_was_suspended_is_not_exported_either(): void
    {
        $parent = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sxsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SXSUB', 'bot_username' => 'sxsubbot', 'parent_tenant_id' => $parent->id,
            'branding' => ['name' => 'نماینده', 'admin_ids' => [self::OWNER]],
        ]);
        $this->fakeSender();
        [$owner] = ExportGate::begin($sub->id, cooldown: false);
        $parent->update(['status' => 'suspended']);

        (new ShopExportJob($sub->id, self::OWNER, null, $owner, null, null, [], true))
            ->handle(app(ShopExporter::class), app(ExportPackager::class));

        $this->assertSame([], $this->calls());
        $this->assertFalse(ExportGate::running($sub->id));
    }

    public function test_a_run_whose_lock_expired_leaves_the_shop_to_the_run_that_took_it(): void
    {
        $tenant = $this->shop();
        $this->withChannel($tenant);
        $this->fakeSender();
        [$stale] = ExportGate::begin($tenant->id, cooldown: false);
        ExportGate::release($tenant->id, $stale);   // the hour passed on the bulk queue; the lock is gone
        [$fresh] = ExportGate::begin($tenant->id, cooldown: false);   // …and the next tick's run holds it

        (new ShopExportJob($tenant->id, self::CHANNEL, null, $stale, null, null, [], true))
            ->handle(app(ShopExporter::class), app(ExportPackager::class));

        $this->assertSame([], $this->calls(), 'the older run builds nothing');
        $this->assertTrue(ExportGate::stillHeld($tenant->id, $fresh), 'and does not release a lock that is not its own');
    }

    public function test_the_owners_hour_survives_a_failed_automatic_run(): void
    {
        $tenant = $this->shop();
        [$manual] = ExportGate::begin($tenant->id);   // the owner's own export: the lock AND the hour
        ExportGate::release($tenant->id, $manual);
        $this->assertGreaterThan(0, ExportGate::cooldownLeft($tenant->id));
        $down = new Response(500, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error']));
        $this->fakeSender([$down, $this->messageSent(), $this->messageSent(), $this->messageSent()]);

        $this->runAutomatic($tenant, self::CHANNEL);

        $this->assertGreaterThan(0, ExportGate::cooldownLeft($tenant->id), 'a scheduled run never started the hour, so it does not end it');
    }

    // ── the tick ────────────────────────────────────────────────────────

    public function test_one_shop_that_throws_does_not_stop_the_others_backups(): void
    {
        Queue::fake();
        $first = $this->shop();
        $second = $this->shop();
        foreach ([$first, $second] as $t) {
            $this->withChannel($t);
            ExportSchedule::save($t, ['enabled' => true, 'every_hours' => 2]);
        }
        $boom = true;
        Tenant::updating(function (Tenant $t) use (&$boom, $first) {
            if ($boom && (int) $t->id === (int) $first->id) {
                throw new \RuntimeException('branding row refused');
            }
        });

        try {
            $this->artisan('bot:scheduled-exports')->assertExitCode(0);
        } finally {
            $boom = false;
        }

        Queue::assertPushed(ShopExportJob::class, 1);
        Queue::assertPushed(ShopExportJob::class, fn (ShopExportJob $job) => $job->tenantId === $second->id);
        $this->assertFalse(ExportGate::running($first->id), 'the shop that failed is not left locked');
    }

    // ── the owner-only stream, from the side doors ──────────────────────

    public function test_a_scoped_admin_building_topics_leaves_the_backup_stream_where_it_was(): void
    {
        $tenant = $this->shop();
        $forum = -1006660001;
        foreach (['backups', 'orders'] as $stream) {
            NotificationChannels::put($tenant, $stream, ['chat_id' => $forum, 'title' => 'گروه', 'thread_id' => null, 'topic_name' => null, 'is_forum' => true, 'staff_review' => false]);
        }
        $topic = new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => ['message_thread_id' => 77, 'name' => 'x', 'icon_color' => 7322096]]));

        $this->tap($tenant, 'ncforumbuild', self::SCOPED, [$topic]);   // one topic made: «orders»; the backup stream is skipped

        $this->assertNull(NotificationChannels::for($tenant->fresh(), 'backups')['thread_id'], 'the owner-only stream was not moved');
        $this->assertSame(77, NotificationChannels::for($tenant->fresh(), 'orders')['thread_id']);
    }

    public function test_the_backup_stream_is_not_listed_for_an_admin_who_cannot_set_it(): void
    {
        $tenant = $this->shop();

        $this->assertStringNotContainsString('ncstream:backups', $this->tap($tenant, 'admin:notifychannels', self::SCOPED));
        $this->assertStringContainsString('ncstream:backups', $this->tap($tenant, 'admin:notifychannels', self::OWNER));
    }
}
