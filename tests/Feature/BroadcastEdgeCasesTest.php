<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\BroadcastScreen;
use App\Bot\Screens\ChannelPostScreen;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Broadcasts: the paths the feature tests had not walked — a schedule tapped twice, the custom hour
 * as typed, the scheduled broadcasts (now listable, viewable, editable and cancellable), an audience
 * of nobody, and an admin whose scope does not cover marketing.
 */
class BroadcastEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CLERK = 901;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->tenant = Tenant::create([
            'slug' => 'bcedge', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BCE', 'bot_username' => 'bcebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN, self::CLERK], 'admin_scopes' => [(string) self::CLERK => ['tickets']]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CLERK, 'first_name' => 'Clerk']);
        foreach (range(1, 3) as $i) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5000 + $i, 'first_name' => "C{$i}"]);
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function say(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** A composed broadcast to everybody, sitting on the confirm panel. */
    private function compose(string $text = 'سلام {name}'): void
    {
        $this->tap('bcseg:all');
        $this->say($text);
        $this->assertNotEmpty($this->admin()->meta['pending_broadcast'] ?? null);
    }

    private function broadcastRows()
    {
        return ScheduledBroadcast::where('tenant_id', $this->tenant->id)->whereNull('channels');
    }

    // ── scheduling ──────────────────────────────────────────────────────

    public function test_a_double_tapped_schedule_writes_one_row(): void
    {
        $this->compose();
        // The second worker of a double tap read the admin row BEFORE the first one committed.
        $stale = $this->admin();

        $this->tap('bcschedgo:1');
        app(BroadcastScreen::class)->store(new BotContext(Nutgram::fake(), $this->tenant->fresh()), $stale, 1);

        $this->assertSame(1, $this->broadcastRows()->count());
        $this->assertNull($this->admin()->meta['pending_broadcast'] ?? null);
    }

    public function test_scheduling_and_sending_the_same_draft_do_not_both_happen(): void
    {
        $this->compose();

        $this->tap('bcschedgo:6');
        $this->tap('bcsend');

        $this->assertSame(1, $this->broadcastRows()->count());
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_custom_delay_is_read_as_whole_hours(): void
    {
        $this->compose();
        $this->tap('bcsched');
        $this->tap('bcschedcustom');

        foreach (['1.5', '-3', '۲ روز', '0', '721'] as $typed) {
            $this->assertStringContainsString('عدد نامعتبر', $this->say($typed), "«{$typed}» was not refused");
        }
        $this->assertSame(0, $this->broadcastRows()->count());

        $this->say('۶');
        $row = $this->broadcastRows()->sole();
        $this->assertTrue($row->send_at->between(now()->addHours(6)->subMinute(), now()->addHours(6)->addMinute()));
    }

    // ── the scheduled broadcasts ────────────────────────────────────────

    public function test_scheduled_broadcasts_are_listed_without_the_channel_posts(): void
    {
        $this->compose('پیام شب یلدا');
        $this->tap('bcschedgo:12');
        ScheduledBroadcast::create(['tenant_id' => $this->tenant->id, 'segment' => 'channels', 'channels' => ['main'],
            'message' => 'پست کانال', 'send_at' => now()->addHour(), 'admin_chat_id' => self::ADMIN]);

        $index = $this->tap('admin:broadcast');
        $this->assertStringContainsString('پیام‌های زمان‌بندی‌شده (۱)', $index);

        $list = $this->tap('bcschlist');
        $row = $this->broadcastRows()->sole();
        $this->assertStringContainsString("bcschview:{$row->id}", $list);
        $this->assertStringContainsString('پیام شب یلدا', $list);
        $this->assertStringNotContainsString('پست کانال', $list);
    }

    public function test_a_scheduled_broadcast_is_viewed_previewed_and_cancelled_after_confirming(): void
    {
        $this->compose('یلدا مبارک {name}');
        $this->tap('bcschedgo:12');
        $row = $this->broadcastRows()->sole();

        $view = $this->tap("bcschview:{$row->id}");
        $this->assertStringContainsString('همه کاربران', $view);
        $this->assertStringContainsString("bcschcxask:{$row->id}", $view);

        $preview = $this->tap("bcschpv:{$row->id}");
        $this->assertStringContainsString('"text":"یلدا مبارک A"', $preview, 'the variables filled for the admin');

        $this->assertStringContainsString("bcschcx:{$row->id}", $this->tap("bcschcxask:{$row->id}"));
        $this->assertNotNull(ScheduledBroadcast::find($row->id), 'asked, not yet done');
        $this->tap("bcschcx:{$row->id}");
        $this->assertNull(ScheduledBroadcast::find($row->id));

        // Nothing goes out at the hour.
        $this->travel(13)->hours();
        Artisan::call('bot:scheduled-broadcasts');
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_broadcast_the_cron_already_claimed_cannot_be_cancelled_or_edited(): void
    {
        $this->compose();
        $this->tap('bcschedgo:1');
        $row = $this->broadcastRows()->sole();
        $row->update(['sent_at' => now()]);

        $this->assertStringContainsString('ارسال شده یا زمان‌بندی‌اش لغو شده', $this->tap("bcschcx:{$row->id}"));
        $this->assertStringContainsString('ارسال شده یا زمان‌بندی‌اش لغو شده', $this->tap("bcschedit:{$row->id}"));
        $this->assertNotNull(ScheduledBroadcast::find($row->id));
    }

    public function test_editing_a_scheduled_broadcast_brings_the_whole_draft_back(): void
    {
        $this->tap('bcseg:noactive');
        $this->say('پیام زمان‌بندی‌شده');
        $draft = $this->admin()->meta['pending_broadcast'];
        $draft['no_preview'] = true;
        $this->admin()->update(['meta' => array_merge($this->admin()->meta, ['pending_broadcast' => $draft])]);
        $this->tap('bcschedgo:24');
        $row = $this->broadcastRows()->sole();

        $out = $this->tap("bcschedit:{$row->id}");

        $this->assertNull(ScheduledBroadcast::find($row->id), 'off the queue');
        $back = $this->admin()->meta['pending_broadcast'];
        $this->assertSame('noactive', $back['seg']);
        $this->assertSame('پیام زمان‌بندی‌شده', $back['message']);
        $this->assertTrue($back['no_preview']);
        $this->assertStringContainsString('bcsend', $out, 'the confirm panel again');
    }

    /** The draft write failed after the row was deleted: the message was lost — off the queue and not on the desk. */
    public function test_an_edit_whose_draft_cannot_be_written_leaves_the_schedule_in_place(): void
    {
        $this->compose('بماند');
        $this->tap('bcschedgo:24');
        $row = $this->broadcastRows()->sole();
        $failed = false;
        BotUser::updating(function (BotUser $u) use (&$failed) {
            if (! $failed && ! empty($u->meta['pending_broadcast']) && (int) $u->telegram_id === self::ADMIN) {
                $failed = true;

                throw new \RuntimeException('lock wait timeout');
            }
        });

        try {
            $this->tap("bcschedit:{$row->id}");
        } catch (\Throwable) {
            // the failed write is the point
        }

        $this->assertTrue($failed);
        $this->assertNotNull(ScheduledBroadcast::find($row->id), 'still scheduled — nothing was lost');
        $this->assertEmpty($this->admin()->meta['pending_broadcast'] ?? null);
    }

    public function test_editing_does_not_overwrite_a_draft_in_progress(): void
    {
        $this->compose('اولی');
        $this->tap('bcschedgo:24');
        $row = $this->broadcastRows()->sole();
        $this->compose('دومی');

        $this->assertStringContainsString('پیش‌نویس در دست دارید', $this->tap("bcschedit:{$row->id}"));
        $this->assertNotNull(ScheduledBroadcast::find($row->id));
        $this->assertSame('دومی', $this->admin()->meta['pending_broadcast']['message']);
    }

    public function test_another_shops_scheduled_broadcast_is_out_of_reach(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '2:O', 'branding' => ['admin_ids' => [self::ADMIN]]]);
        $theirs = ScheduledBroadcast::create(['tenant_id' => $other->id, 'segment' => 'all', 'message' => 'theirs',
            'send_at' => now()->addHour(), 'admin_chat_id' => self::ADMIN]);

        $this->tap("bcschcx:{$theirs->id}");
        $this->assertStringNotContainsString('theirs', $this->tap("bcschview:{$theirs->id}"));

        $this->assertNotNull(ScheduledBroadcast::find($theirs->id));
    }

    // ── the audience ────────────────────────────────────────────────────

    public function test_an_audience_of_nobody_is_refused_before_anything_is_written(): void
    {
        // Nobody here has ever bought, so «⏳ منقضی‌شده» is empty.
        $broadcast = $this->tap('bcseg:expired');
        $forward = $this->tap('fwdseg:expired');

        $this->assertStringContainsString('هنوز کسی نیست', $broadcast);
        $this->assertStringContainsString('هنوز کسی نیست', $forward);
        $this->assertArrayNotHasKey('awaiting', array_filter($this->admin()->meta ?? []));
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_an_admin_without_marketing_cannot_compose_or_capture_a_forward(): void
    {
        $clerk = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::CLERK)->firstOrFail();
        $clerk->update(['meta' => ['awaiting' => 'broadcast:all']]);
        $this->say('پیام به همه', self::CLERK);
        $this->assertNull($clerk->fresh()->meta['pending_broadcast'] ?? null);

        $clerk->fresh()->update(['meta' => ['awaiting' => 'fwdcapture:all']]);
        $this->say('فوروارد به همه', self::CLERK);
        $this->assertNull($clerk->fresh()->meta['pending_forward'] ?? null);
    }

    // ── a channel post's schedule ───────────────────────────────────────

    public function test_a_double_tapped_channel_post_schedule_writes_one_row(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding ?? [], [
            'post_channels' => [['chat_id' => -1001234567890, 'title' => 'کانال اصلی']],
        ])]);
        $this->admin()->update(['meta' => ['pending_post' => ['targets' => ['c_-1001234567890'], 'message' => 'پست', 'button' => null]]]);
        $stale = $this->admin();

        $this->tap('cpschedgo:1');
        app(ChannelPostScreen::class)->saveDelay(new BotContext(Nutgram::fake(), $this->tenant->fresh()), $stale, '1');

        $this->assertSame(1, ScheduledBroadcast::where('segment', 'channels')->count());
    }
}
