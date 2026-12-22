<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ChannelPostJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Support\BroadcastButton;
use App\Support\Jalali;
use App\Support\PostChannels;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramAnswers;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📮 پست در کانال» — publishing to the shop's channels, and the test send that precedes it.
 *
 * Two things carry the weight here. A channel post is composed once and then edited by tapping
 * buttons (a button under it, link previews off, pinning on), so the preview and the published post
 * are drawn hours apart from the same draft — they must not be able to diverge. And a channel post's
 * menu button cannot be `callback_data`: the follower who taps it has never spoken to the bot, so a
 * callback goes nowhere and the shop's «خرید» is dead in front of its whole audience.
 */
class ChannelPostTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CHANNEL = -1001234567890;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /** A shop with one channel already connected for posting, and it ticked. */
    private function shopWithChannel(): Tenant
    {
        $tenant = $this->shop(['post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']]]);
        $this->admin()->update(['meta' => ['post_targets' => ['c_'.self::CHANNEL]]]);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── composing, previewing, publishing ───────────────────────────────

    public function test_writing_a_post_only_previews_it(): void
    {
        // The same safety as a broadcast: the text step must never be the publish.
        $tenant = $this->shopWithChannel();

        $this->tap($tenant, 'cpwrite');
        $body = $this->type($tenant, "سلام\n\nتخفیف امروز");

        Queue::assertNotPushed(ChannelPostJob::class);
        $this->assertStringContainsString('cpsend', $body, 'a confirm button is offered instead');
        $this->assertSame("سلام\n\nتخفیف امروز", $this->admin()->meta['pending_post']['message'], 'blank lines are the layout, so nothing is trimmed');
    }

    public function test_publishing_dispatches_the_job_to_the_selected_channels_and_clears_the_draft(): void
    {
        $tenant = $this->shopWithChannel();

        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'cpsend');

        Queue::assertPushed(ChannelPostJob::class, fn (ChannelPostJob $job) => $job->targets === [['id' => self::CHANNEL, 'title' => 'کانال اصلی']]
            && $job->message === 'سلام');
        $this->assertNull($this->admin()->meta['pending_post'], 'so a second tap cannot publish it twice');
    }

    public function test_a_post_with_no_channel_selected_is_refused(): void
    {
        $tenant = $this->shop(['post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال']]]);

        // A draft exists but every channel has been un-ticked since it was written.
        $this->admin()->update(['meta' => [
            'post_targets' => [],
            'pending_post' => ['targets' => [], 'message' => 'سلام'],
        ]]);
        $this->tap($tenant, 'cpsend');

        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_un_ticking_a_channel_also_takes_it_off_a_draft_already_written(): void
    {
        // The picker is reachable FROM the preview, so a draft that keeps its own stale audience
        // would publish to a channel the admin had just removed.
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');

        $this->tap($tenant, 'cptg:c_'.self::CHANNEL);

        $this->assertSame([], $this->admin()->meta['pending_post']['targets']);
    }

    public function test_a_channel_that_is_gone_drops_out_of_the_draft(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');

        PostChannels::forget($tenant->fresh(), self::CHANNEL);
        $this->tap($tenant->fresh(), 'cpsend');

        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_cancelling_leaves_nothing_to_publish(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'cpcancel');

        $this->assertNull($this->admin()->meta['pending_post']);
        $this->tap($tenant, 'cpsend');
        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_an_empty_post_is_refused_rather_than_published(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, '   ');

        $this->assertNull($this->admin()->meta['pending_post'] ?? null);
        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_pinning_is_part_of_the_draft_so_a_scheduled_post_can_carry_it(): void
    {
        // Pin used to be a second «send + pin» BUTTON, which a scheduled post could not carry: the
        // choice would have been silently dropped an hour later.
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');

        $this->tap($tenant, 'cppin');
        $this->assertTrue($this->admin()->meta['pending_post']['pin']);

        $this->tap($tenant, 'cpsend');
        Queue::assertPushed(ChannelPostJob::class, fn (ChannelPostJob $job) => $job->pin === true);
    }

    // ── the test send ───────────────────────────────────────────────────

    public function test_the_test_send_delivers_the_post_to_the_admin_and_publishes_nothing(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'متن پست');

        $body = $this->tap($tenant, 'cptest');

        Queue::assertNotPushed(ChannelPostJob::class);
        $this->assertStringContainsString('متن پست', $body, 'the post itself is sent, not a description of it');
        $this->assertStringContainsString((string) self::ADMIN, $body, 'and it goes to the admin');
        $this->assertNotNull($this->admin()->meta['pending_post'], 'the draft survives a test send');
    }

    public function test_a_test_send_with_nothing_composed_says_so(): void
    {
        $tenant = $this->shopWithChannel();
        $body = $this->tap($tenant, 'cptest');

        $this->assertStringContainsString('پستی برای ارسال آزمایشی نیست', $body);
        Queue::assertNotPushed(ChannelPostJob::class);
    }

    // ── the button under the post ───────────────────────────────────────

    public function test_a_menu_button_under_a_channel_post_is_a_deep_link_not_a_callback(): void
    {
        // The whole reason this screen cannot reuse the broadcast's button as-is. A `callback_data`
        // button tapped by a channel follower produces a query the bot cannot answer into any chat:
        // the person sees a spinner, and the shop's «خرید» is dead in front of its whole audience.
        $button = BroadcastButton::make(['kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید'], 'shopbot1');

        $this->assertSame('https://t.me/shopbot1?start=menu_buy', $button->url);
        $this->assertNull($button->callback_data);
    }

    public function test_the_same_button_inside_the_bot_stays_a_callback(): void
    {
        $button = BroadcastButton::make(['kind' => 'menu', 'id' => 'buy', 'label' => '🛒 خرید']);

        $this->assertSame('menu:buy', $button->callback_data);
    }

    public function test_a_menu_deep_link_opens_that_menu_screen(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $body = $this->type($tenant, '/start menu_wallet', 5001);

        // The wallet screen itself, not the shop's front door: a deep link that quietly fell back to
        // the main menu is the failure mode this route exists to prevent.
        $this->assertStringContainsString('کیف پول', $body);
        $this->assertStringContainsString('wallet:topup', $body);
    }

    public function test_an_unknown_deep_link_payload_opens_the_front_door(): void
    {
        // A menu the shop has since hidden must not tell somebody about a section that is gone.
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'C']);

        $body = $this->type($tenant, '/start menu_notathing', 5002);

        $this->assertStringContainsString('menu:buy', $body, 'the main menu, rather than an error about a section that is gone');
    }

    // ── scheduling ──────────────────────────────────────────────────────

    public function test_a_scheduled_post_is_a_row_that_names_its_channels_by_key(): void
    {
        // Keys, not resolved ids: the post fires tomorrow, and a channel disconnected tonight must
        // drop out of the send rather than be posted to by an id nobody can see any more.
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'cpschedgo:6');

        $row = ScheduledBroadcast::firstOrFail();
        $this->assertSame('channels', $row->segment);
        $this->assertSame(['c_'.self::CHANNEL], $row->channels);
        $this->assertNull($this->admin()->meta['pending_post']);
        Queue::assertNotPushed(ChannelPostJob::class, 'a schedule is held, not sent');
    }

    public function test_the_cron_fires_a_scheduled_post_at_the_channels_it_still_has(): void
    {
        $tenant = $this->shopWithChannel();
        ScheduledBroadcast::create([
            'tenant_id' => $tenant->id, 'segment' => 'channels', 'channels' => ['c_'.self::CHANNEL],
            'message' => 'سلام', 'send_at' => now()->subMinute(), 'admin_chat_id' => self::ADMIN,
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertExitCode(0);

        Queue::assertPushed(ChannelPostJob::class, fn (ChannelPostJob $job) => $job->targets === [['id' => self::CHANNEL, 'title' => 'کانال اصلی']]);
        $this->assertNotNull(ScheduledBroadcast::firstOrFail()->sent_at, 'claimed, so an overlapping run cannot post it twice');
    }

    public function test_a_scheduled_post_whose_channels_are_all_gone_is_not_sent_anywhere(): void
    {
        $tenant = $this->shop();
        ScheduledBroadcast::create([
            'tenant_id' => $tenant->id, 'segment' => 'channels', 'channels' => ['c_-100999'],
            'message' => 'سلام', 'send_at' => now()->subMinute(), 'admin_chat_id' => self::ADMIN,
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertExitCode(0);

        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_a_custom_delay_that_is_not_a_number_is_refused(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');
        $this->tap($tenant, 'cpschedcustom');
        $this->type($tenant, 'فردا');

        $this->assertSame(0, ScheduledBroadcast::count());
        $this->assertNotNull($this->admin()->meta['pending_post'], 'the post is still there to be scheduled properly');
    }

    // ── who may do this ─────────────────────────────────────────────────

    public function test_a_stranger_cannot_compose_or_publish(): void
    {
        $tenant = $this->shopWithChannel();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5003, 'first_name' => 'X']);

        $this->tap($tenant, 'cpwrite', 5003);
        $this->tap($tenant, 'cpsend', 5003);

        Queue::assertNotPushed(ChannelPostJob::class);
        $this->assertNull(BotUser::where('telegram_id', 5003)->firstOrFail()->meta['pending_post'] ?? null);
    }

    // ── connecting a channel ────────────────────────────────────────────

    /** A forward from the channel connects it — and only if the bot can actually post there. */
    public function test_a_forwarded_channel_message_connects_that_channel(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');

        $this->forwardFromChannel($tenant, [$this->me(), $this->adminMember(true)]);

        $this->assertSame(
            [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
            PostChannels::saved($tenant->fresh()),
        );
        // Connected AND ticked: a channel added in the middle of writing a post is one the admin
        // means to post in, and a separate tick is a step that exists only to be forgotten.
        $this->assertSame(['c_'.self::CHANNEL], $this->admin()->meta['post_targets']);
    }

    public function test_a_channel_the_bot_is_not_admin_of_is_not_connected(): void
    {
        // Otherwise the seller is told «✅ وصل شد» and finds out at publish time, in front of the
        // audience, that nothing can be posted.
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');

        $body = $this->forwardFromChannel($tenant, [
            $this->me(),
            $this->ok(['status' => 'member', 'user' => ['id' => 777, 'is_bot' => true, 'first_name' => 'Bot']]),
        ]);

        $this->assertSame([], PostChannels::saved($tenant->fresh()));
        $this->assertStringContainsString('ادمین نیست', $body);
    }

    public function test_an_admin_bot_without_permission_to_post_is_not_connected_either(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');

        $body = $this->forwardFromChannel($tenant, [$this->me(), $this->adminMember(false)]);

        $this->assertSame([], PostChannels::saved($tenant->fresh()));
        $this->assertStringContainsString('ارسال پیام', $body);
    }

    public function test_a_message_that_is_not_from_a_channel_is_refused(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');

        $body = $this->type($tenant, 'اینجا');

        $this->assertSame([], PostChannels::saved($tenant->fresh()));
        $this->assertStringContainsString('فوروارد', $body);
    }

    /** @param  list<mixed>  $responses */
    private function forwardFromChannel(Tenant $tenant, array $responses): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => 'پست قبلی',
            'forward_origin' => [
                'type' => 'channel', 'date' => 1000, 'message_id' => 12,
                'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'کانال اصلی'],
            ],
        ]], $responses);
    }

    private function me(): Response
    {
        return $this->ok(TelegramAnswers::getMe(['id' => 777, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'shopbot1']));
    }

    /** getChatMember answering «the bot is an administrator here», with every field Telegram sends. */
    private function adminMember(bool $canPost): Response
    {
        return $this->ok([
            'status' => 'administrator',
            'user' => ['id' => 777, 'is_bot' => true, 'first_name' => 'Bot'],
            'can_be_edited' => false, 'is_anonymous' => false, 'can_manage_chat' => true,
            'can_delete_messages' => true, 'can_manage_video_chats' => true,
            'can_restrict_members' => true, 'can_promote_members' => false,
            'can_change_info' => true, 'can_invite_users' => true,
            'can_send_welcome_messages' => false,
            'can_post_messages' => $canPost,
        ]);
    }

    private function ok(array $result): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => $result]));
    }

    // ── the channel list ────────────────────────────────────────────────

    public function test_the_picker_offers_force_join_and_notification_channels_too(): void
    {
        // A seller who connected their channel once should not have to connect it again per feature.
        $tenant = $this->shop([
            'channels' => ['@myshop'],
            'notify_channels' => ['sales' => ['chat_id' => -100555, 'title' => 'فروش‌ها']],
            'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
        ]);

        $keys = array_keys(PostChannels::targets($tenant));

        $this->assertSame(['c_'.self::CHANNEL, 'c_-100555', 'u_myshop'], $keys);
    }

    public function test_one_channel_bound_twice_is_offered_once(): void
    {
        $tenant = $this->shop([
            'notify_channels' => [
                'sales' => ['chat_id' => self::CHANNEL, 'title' => 'کانال'],
                'ops' => ['chat_id' => self::CHANNEL, 'title' => 'کانال'],
            ],
            'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
        ]);

        $targets = PostChannels::targets($tenant);

        $this->assertCount(1, $targets);
        $this->assertSame('post', $targets['c_'.self::CHANNEL]['source'], 'the one added FOR posting names it');
    }

    public function test_only_channels_added_here_can_be_deleted_here(): void
    {
        // Removing a force-join channel from this picker would silently stop it gating sales, and a
        // notification stream removed from it would silently stop delivering receipts.
        $tenant = $this->shop([
            'channels' => ['@myshop'],
            'notify_channels' => ['sales' => ['chat_id' => -100555, 'title' => 'فروش‌ها']],
            'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
        ]);

        $targets = PostChannels::targets($tenant);

        $this->assertTrue($targets['c_'.self::CHANNEL]['removable']);
        $this->assertFalse($targets['c_-100555']['removable']);
        $this->assertFalse($targets['u_myshop']['removable']);
    }

    public function test_a_channel_is_not_disconnected_on_one_tap(): void
    {
        // Re-connecting means going back to Telegram and forwarding a message out of the channel, so
        // a mis-tap here costs more than the row it removed.
        $tenant = $this->shopWithChannel();

        $body = $this->tap($tenant, 'cpdelask:'.self::CHANNEL);

        $this->assertNotSame([], PostChannels::saved($tenant->fresh()));
        $this->assertStringContainsString('cpdel:'.self::CHANNEL, $body, 'the confirm is offered instead');
    }

    public function test_deleting_a_channel_removes_it_from_the_selection_as_well(): void
    {
        $tenant = $this->shopWithChannel();

        $this->tap($tenant, 'cpdel:'.self::CHANNEL);

        $this->assertSame([], PostChannels::saved($tenant->fresh()));
        $this->assertSame([], $this->admin()->meta['post_targets']);
    }

    // ── publishing exactly once ──────────────────────────────────────────

    /**
     * Two «✅ انتشار» taps arriving together each loaded the admin with the draft still in it, and
     * both dispatched. Modelled here by spending the draft in the database right after this update
     * loaded its copy — which is what the other, concurrent request does.
     */
    public function test_a_draft_spent_by_a_concurrent_tap_is_not_published_again(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');
        $this->type($tenant, 'سلام');

        $spent = false;
        BotUser::retrieved(function (BotUser $u) use (&$spent) {
            if (! $spent && (int) $u->telegram_id === self::ADMIN && ! empty($u->meta['pending_post'])) {
                $spent = true;
                $meta = $u->meta;
                $meta['pending_post'] = null;
                BotUser::whereKey($u->id)->update(['meta' => json_encode($meta)]);
            }
        });

        $this->tap($tenant, 'cpsend');

        Queue::assertNotPushed(ChannelPostJob::class);
    }

    // ── the photo and the caption limit ─────────────────────────────────

    /**
     * A photo goes through the whole pipeline: the post's photo captures live in the global
     * middleware preflight() attaches, which a bare processUpdate() skips — the photo would fall to
     * the card-receipt handler instead, exactly what the capture exists to prevent.
     */
    private function sendPhoto(Tenant $tenant): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 4, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'photo' => [['file_id' => 'PHOTO-1', 'file_unique_id' => 'u1', 'width' => 800, 'height' => 600]],
        ]]);
    }

    /**
     * One update through the WHOLE pipeline. The post's photo captures and the «post inside the
     * group» capture live in the global middleware preflight() attaches, which a bare processUpdate()
     * skips — the photo would fall to the card-receipt handler instead, which is exactly what those
     * captures exist to prevent.
     */
    private function pipeline(Tenant $tenant, array $payload, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);
        (new \ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, array_merge(['update_id' => random_int(1000, 99999)], $payload)));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $draft */
    private function withDraft(Tenant $tenant, array $draft): void
    {
        $this->admin()->update(['meta' => array_merge($this->admin()->meta ?? [], [
            'pending_post' => array_merge(['targets' => ['c_'.self::CHANNEL], 'message' => 'سلام'], $draft),
        ])]);
    }

    public function test_a_photo_added_to_a_written_post_is_kept_and_can_be_removed(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, []);

        $this->tap($tenant, 'cpphoto');
        $this->sendPhoto($tenant);
        $this->assertSame('PHOTO-1', $this->admin()->meta['pending_post']['photo']);

        $this->tap($tenant, 'cpnophoto');
        $this->assertNull($this->admin()->meta['pending_post']['photo']);
        $this->assertSame('سلام', $this->admin()->meta['pending_post']['message'], 'the words stay');
    }

    /**
     * A picture sent «as a file» (Telegram Desktop with «Compress images» off) is told how to send it
     * as a photo; a real file still gets the general refusal. Either way the step stays armed.
     */
    public function test_a_picture_sent_as_a_file_is_told_to_send_it_compressed(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, []);
        $this->tap($tenant, 'cpphoto');

        $document = fn (string $mime) => ['message' => [
            'message_id' => 5, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'document' => ['file_id' => 'DOC-1', 'file_unique_id' => 'd1', 'mime_type' => $mime, 'file_name' => 'x'],
        ]];

        $this->assertStringContainsString('فشرده‌سازی تصویر', $this->unicode($this->pipeline($tenant, $document('image/png'))));
        $this->assertStringContainsString('فقط «عکس» می‌پذیرد', $this->unicode($this->pipeline($tenant, $document('application/pdf'))));
        $this->assertSame('cpphoto', $this->admin()->meta['awaiting']);
        $this->assertArrayNotHasKey('photo', array_filter($this->admin()->meta['pending_post']));
    }

    /** Telegram counts a caption's TEXT; tags are formatting, and counting them warned for nothing. */
    public function test_formatting_does_not_count_toward_the_caption_limit(): void
    {
        $tenant = $this->shopWithChannel();
        $html = str_repeat('<b>سلام</b> ', 120);   // 720 visible characters, 1 560 with the tags
        $this->withDraft($tenant, ['message' => $html, 'parse_mode' => 'HTML']);

        $this->tap($tenant, 'cpphoto');
        $out = $this->sendPhoto($tenant);

        $this->assertStringNotContainsString('1024', $out);
        $this->assertStringNotContainsString('۱۰۲۴', $out);
    }

    public function test_a_caption_really_over_the_limit_is_warned_about(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['message' => str_repeat('ا', 1100)]);

        $this->tap($tenant, 'cpphoto');

        $this->assertStringContainsString('بلندتر از', $this->unicode($this->sendPhoto($tenant)));
    }

    private function unicode(string $raw): string
    {
        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $raw);
    }

    // ── the controls on the preview ─────────────────────────────────────

    public function test_the_link_preview_switch_flips_and_is_carried_to_the_send(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, []);

        $this->tap($tenant, 'cplink');
        $this->assertTrue($this->admin()->meta['pending_post']['no_preview']);

        $this->tap($tenant, 'cpsend');
        Queue::assertPushed(ChannelPostJob::class, fn (ChannelPostJob $job) => $job->noPreview === true);
    }

    public function test_select_all_and_clear_selection_drive_the_draft_audience(): void
    {
        $tenant = $this->shop(['post_channels' => [
            ['chat_id' => self::CHANNEL, 'title' => 'یک'],
            ['chat_id' => -1009, 'title' => 'دو'],
        ]]);
        $this->withDraft($tenant, ['targets' => []]);

        $this->tap($tenant, 'cpall');
        $this->assertSame(['c_'.self::CHANNEL, 'c_-1009'], $this->admin()->meta['pending_post']['targets']);

        $this->tap($tenant, 'cpnone');
        $this->assertSame([], $this->admin()->meta['pending_post']['targets'], 'un-ticking reaches a draft already written');
    }

    public function test_scheduling_with_nothing_written_is_refused(): void
    {
        $tenant = $this->shopWithChannel();

        $out = $this->tap($tenant, 'cpsched');

        $this->assertStringNotContainsString('cpschedgo', $out);
        $this->assertSame(0, ScheduledBroadcast::count());
    }

    // ── connecting a group by posting in it ─────────────────────────────

    private function postInGroup(Tenant $tenant, array $responses = []): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 5, 'date' => 1000,
            'chat' => ['id' => -1004444, 'type' => 'supergroup', 'title' => 'گروه فروش'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => 'اینجا',
        ]], $responses);
    }

    public function test_a_message_posted_in_a_group_while_armed_connects_it(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');

        $this->postInGroup($tenant, [$this->me(), $this->adminMember(true), $this->sentMessage()]);

        $this->assertSame([['chat_id' => -1004444, 'title' => 'گروه فروش']], PostChannels::saved($tenant->fresh()));
    }

    public function test_an_arm_older_than_fifteen_minutes_connects_nothing(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'cpadd');
        $this->admin()->update(['meta' => array_merge($this->admin()->meta, ['cp_arm' => now()->subMinutes(16)->toIso8601String()])]);

        $this->postInGroup($tenant, [$this->me(), $this->adminMember(true), $this->sentMessage()]);

        $this->assertSame([], PostChannels::saved($tenant->fresh()));
    }

    // ── the job's report ────────────────────────────────────────────────

    /** @return list<array<string,mixed>> request bodies the job sent */
    private function runPostJob(Tenant $tenant, ChannelPostJob $job, array $responses): array
    {
        $bot = Nutgram::fake(responses: $responses);
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
        try {
            $job->handle();
        } finally {
            BotFactory::fakeUsing(null);
        }

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            $calls[] = ['uri' => (string) $r['request']->getUri(), 'body' => TelegramRequests::raw($r['request'])];
        }

        return $calls;
    }

    private function sentMessage(): Response
    {
        return $this->ok(['message_id' => 77, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'ok']);
    }

    private function postedMessage(): Response
    {
        return $this->ok(['message_id' => 42, 'date' => 1000, 'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'کانال اصلی'], 'text' => 'سلام']);
    }

    public function test_the_report_links_each_post_in_a_channel_connected_by_id(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'کانال اصلی']], 'سلام', adminChatId: self::ADMIN);

        $calls = $this->runPostJob($tenant, $job, [$this->postedMessage(), $this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $report = $this->unicode(end($calls)['body']);
        $this->assertStringContainsString('https://t.me/c/1234567890/42', $report);
    }

    public function test_pinning_is_done_and_a_refused_pin_is_named(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'کانال اصلی']], 'سلام', pin: true, adminChatId: self::ADMIN);

        $refused = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: not enough rights to manage pinned messages in the chat']));
        $calls = $this->runPostJob($tenant, $job, [$this->postedMessage(), $refused, $this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $this->assertStringContainsString('pinChatMessage', $calls[1]['uri']);
        $this->assertStringContainsString('سنجاق نشد', $this->unicode(end($calls)['body']));
    }

    public function test_a_caption_telegram_refuses_as_too_long_is_explained(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'کانال اصلی']], str_repeat('ا', 1100), photo: 'PHOTO-1', adminChatId: self::ADMIN);

        $tooLong = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message caption is too long']));
        $calls = $this->runPostJob($tenant, $job, [$tooLong, $this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $this->assertStringContainsString('۱۰۲۴', $this->unicode(end($calls)['body']));
    }

    // ── scheduled posts: seen, previewed, cancelled ─────────────────────

    private function scheduled(Tenant $tenant, array $attrs = []): ScheduledBroadcast
    {
        return ScheduledBroadcast::create(array_merge([
            'tenant_id' => $tenant->id, 'segment' => 'channels', 'channels' => ['c_'.self::CHANNEL],
            'message' => 'تخفیف آخر هفته', 'send_at' => now()->addHours(5), 'admin_chat_id' => self::ADMIN,
        ], $attrs));
    }

    public function test_scheduling_says_the_exact_time_and_leads_to_the_list(): void
    {
        $this->travelTo(now());   // the minute must not roll over between the tap and the assertion
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, []);

        $out = $this->unicode($this->tap($tenant, 'cpschedgo:6'));

        $this->assertStringContainsString(Jalali::dateTime(now()->addHours(6)), $out);
        $this->assertStringContainsString('cpschlist', $out);
    }

    public function test_the_menu_and_the_list_show_what_is_waiting(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant);

        $this->assertStringContainsString('cpschlist', $this->tap($tenant, 'admin:chanpost'));
        $list = $this->unicode($this->tap($tenant, 'cpschlist'));
        $this->assertStringContainsString("cpschview:{$row->id}", $list);
        $this->assertStringContainsString("cpschcxask:{$row->id}", $list);
        $this->assertStringContainsString('تخفیف آخر هفته', $list);

        $view = $this->unicode($this->tap($tenant, "cpschview:{$row->id}"));
        $this->assertStringContainsString('کانال اصلی', $view);
        $this->assertStringContainsString("cpschpv:{$row->id}", $view);
    }

    public function test_a_scheduled_post_can_be_previewed_to_the_admin_only(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant);

        $out = $this->tap($tenant, "cpschpv:{$row->id}");

        $this->assertStringContainsString('"chat_id":'.self::ADMIN, $out);
        $this->assertStringNotContainsString((string) self::CHANNEL, $out, 'nothing goes to the channel');
        $this->assertNull($row->fresh()->sent_at);
    }

    public function test_a_scheduled_post_is_cancelled_after_a_second_tap_and_audited(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant);

        $this->tap($tenant, "cpschcxask:{$row->id}");
        $this->assertNotNull($row->fresh(), 'the first tap only asks');

        $this->tap($tenant, "cpschcx:{$row->id}");
        $this->assertNull($row->fresh());
        $this->assertTrue(AuditLog::where('action', 'channel_post.schedule_cancelled')->exists());

        $this->artisan('bot:scheduled-broadcasts')->assertExitCode(0);
        Queue::assertNotPushed(ChannelPostJob::class);
    }

    public function test_a_post_the_cron_already_claimed_cannot_be_cancelled(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant, ['sent_at' => now()]);

        $out = $this->unicode($this->tap($tenant, "cpschcx:{$row->id}"));

        $this->assertNotNull($row->fresh(), 'it is going out — nothing to cancel');
        $this->assertStringContainsString('منتشر شده', $out);
    }

    public function test_another_shops_scheduled_post_is_out_of_reach(): void
    {
        $mine = $this->shopWithChannel();
        $other = $this->shop();
        $theirs = $this->scheduled($other);

        $this->assertStringNotContainsString("cpschview:{$theirs->id}", $this->tap($mine, 'cpschlist'));
        $this->tap($mine, "cpschcx:{$theirs->id}");
        $this->assertNotNull($theirs->fresh());
    }

    // ── the draft survives a queue that will not take it ────────────────

    public function test_a_publish_the_queue_refuses_keeps_the_draft(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['message' => 'حراج']);
        // The real queue manager, pointed at a connection nothing can open: dispatch() throws.
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstances();
        config(['queue.default' => 'boom', 'queue.connections.boom' => ['driver' => 'nope']]);

        $out = $this->unicode($this->tap($tenant, 'cpsend'));

        $this->assertSame('حراج', $this->admin()->fresh()->meta['pending_post']['message'] ?? null, 'the draft is back where it was');
        $this->assertStringContainsString('پیش‌نویس حفظ شد', $out);
    }

    // ── a waiting post goes back to the composer ────────────────────────

    public function test_a_scheduled_post_can_be_taken_back_to_the_draft_for_editing(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant, ['message' => '<b>حراج</b> آخر هفته', 'parse_mode' => 'HTML', 'pin' => true]);

        $out = $this->unicode($this->tap($tenant, "cpschedit:{$row->id}"));

        $this->assertNull($row->fresh(), 'no longer waiting to go out');
        $draft = $this->admin()->fresh()->meta['pending_post'];
        $this->assertSame('<b>حراج</b> آخر هفته', $draft['message']);
        $this->assertSame('HTML', $draft['parse_mode']);
        $this->assertTrue($draft['pin']);
        $this->assertSame(['c_'.self::CHANNEL], $draft['targets']);
        $this->assertStringContainsString('cpsend', $out, 'the composer is open on it');
        $this->assertTrue(AuditLog::where('action', 'channel_post.unscheduled')->exists());
    }

    public function test_a_draft_in_progress_is_not_overwritten_by_taking_a_post_back(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['message' => 'در دست نوشتن']);
        $row = $this->scheduled($tenant);

        $out = $this->unicode($this->tap($tenant, "cpschedit:{$row->id}"));

        $this->assertNotNull($row->fresh());
        $this->assertSame('در دست نوشتن', $this->admin()->fresh()->meta['pending_post']['message']);
        $this->assertStringContainsString('پیش‌نویس در دست دارید', $out);
    }

    public function test_another_shops_post_cannot_be_taken_back_either(): void
    {
        $mine = $this->shopWithChannel();
        $theirs = $this->scheduled($this->shop());

        $this->tap($mine, "cpschedit:{$theirs->id}");

        $this->assertNotNull($theirs->fresh());
        $this->assertArrayNotHasKey('pending_post', $this->admin()->fresh()->meta ?? []);
    }

    // ── the list reaches every post ─────────────────────────────────────

    public function test_the_scheduled_list_is_paged_so_every_post_can_be_reached(): void
    {
        $tenant = $this->shopWithChannel();
        $rows = collect(range(1, 12))->map(fn (int $i) => $this->scheduled($tenant, ['message' => "پست {$i}", 'send_at' => now()->addHours($i)]));

        $first = $this->tap($tenant, 'cpschlist');
        $this->assertSame(10, substr_count($first, 'cpschview:'));
        $this->assertStringContainsString('cpschpg:1', $first);

        $second = $this->tap($tenant, 'cpschpg:1');
        $this->assertSame(2, substr_count($second, 'cpschview:'));
        $this->assertStringContainsString("cpschview:{$rows->last()->id}", $second);
        $this->assertStringContainsString('cpschpg:0', $second);
    }

    public function test_a_plain_post_with_an_angle_bracket_keeps_its_text_in_the_list(): void
    {
        $tenant = $this->shopWithChannel();
        $this->scheduled($tenant, ['message' => 'قیمت <۵۰ هزار تومان']);

        $this->assertStringContainsString('<۵۰ هزار', $this->unicode($this->tap($tenant, 'cpschlist')));
    }

    // ── gaps found in an audit ───────────────────────────────────

    private function message(Tenant $tenant, array $fields): string
    {
        return $this->pipeline($tenant, ['message' => array_merge([
            'message_id' => 5, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ], $fields)]);
    }

    public function test_the_photo_of_a_photo_only_post_cannot_be_removed(): void
    {
        // Removing it left an empty draft: previewed as nothing, published as nothing, and still
        // reported «✅» for every channel.
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['message' => '', 'photo' => 'PHOTO-1']);

        $out = $this->unicode($this->tap($tenant, 'cpnophoto'));

        $this->assertSame('PHOTO-1', $this->admin()->meta['pending_post']['photo']);
        $this->assertStringContainsString('فقط همین عکس', $out);
    }

    public function test_an_empty_draft_is_not_published(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['message' => '', 'photo' => null]);

        $out = $this->unicode($this->tap($tenant, 'cpsend'));

        Queue::assertNotPushed(ChannelPostJob::class);
        $this->assertStringContainsString('نه متن دارد نه عکس', $out);
        $this->assertNotNull($this->admin()->fresh()->meta['pending_post'], 'nothing was claimed');
    }

    public function test_an_empty_post_is_reported_as_not_sent(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'کانال اصلی']], '', adminChatId: self::ADMIN);

        $calls = $this->runPostJob($tenant, $job, [$this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $this->assertCount(1, $calls, 'nothing was sent to the channel, only the report');
        $report = $this->unicode($calls[0]['body']);
        $this->assertStringContainsString('0 از 1', $report);
        $this->assertStringContainsString('❌ کانال اصلی', $report);
    }

    public function test_text_at_the_photo_step_asks_for_a_photo_again(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, []);
        $this->tap($tenant, 'cpphoto');

        $out = $this->unicode($this->type($tenant, 'این متن است'));

        $this->assertStringContainsString('منتظر یک «عکس»', $out);
        $this->assertSame('cpphoto', $this->admin()->fresh()->meta['awaiting'], 'the step is still armed');
        $this->assertSame('سلام', $this->admin()->fresh()->meta['pending_post']['message'], 'the post is untouched');
    }

    public function test_a_video_where_a_post_is_expected_is_answered_and_the_step_kept(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');

        $out = $this->unicode($this->message($tenant, [
            'video' => ['file_id' => 'V1', 'file_unique_id' => 'v1', 'width' => 1, 'height' => 1, 'duration' => 1],
        ]));

        $this->assertStringContainsString('فقط می‌تواند «متن» یا «عکس همراه کپشن»', $out);
        $this->assertSame('chanpost', $this->admin()->fresh()->meta['awaiting']);
    }

    public function test_rewriting_the_words_keeps_the_photo(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['photo' => 'PHOTO-1', 'pin' => true]);
        $this->tap($tenant, 'cpwrite');

        $this->type($tenant, 'متن تازه');

        $draft = $this->admin()->fresh()->meta['pending_post'];
        $this->assertSame('متن تازه', $draft['message']);
        $this->assertSame('PHOTO-1', $draft['photo'], 'kept, like the pin and the buttons');
        $this->assertTrue($draft['pin']);
    }

    public function test_a_long_caption_sent_with_its_photo_is_warned_about(): void
    {
        $tenant = $this->shopWithChannel();
        $this->tap($tenant, 'cpwrite');

        $out = $this->unicode($this->message($tenant, [
            'caption' => str_repeat('ا', 1100),
            'photo' => [['file_id' => 'PHOTO-1', 'file_unique_id' => 'u1', 'width' => 800, 'height' => 600]],
        ]));

        $this->assertStringContainsString('۱۰۲۴', $out);
    }

    public function test_taking_a_post_back_shows_the_post_itself_above_the_controls(): void
    {
        $tenant = $this->shopWithChannel();
        $row = $this->scheduled($tenant, ['message' => 'حراج یلدا']);

        $out = $this->unicode($this->tap($tenant, "cpschedit:{$row->id}"));

        $this->assertStringContainsString('حراج یلدا', $out, 'the post is sent for the admin to see');
        $this->assertStringContainsString('cpsend', $out);
    }

    public function test_a_schedule_whose_channels_are_all_gone_is_refused_at_once(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['targets' => ['c_-100999']]);

        $out = $this->unicode($this->tap($tenant, 'cpschedgo:2'));

        $this->assertSame(0, ScheduledBroadcast::count());
        $this->assertStringContainsString('هیچ کانال معتبری', $out);
        $this->assertNotNull($this->admin()->fresh()->meta['pending_post'], 'the draft is kept');
    }

    public function test_a_schedule_counts_only_channels_that_still_exist(): void
    {
        $tenant = $this->shopWithChannel();
        $this->withDraft($tenant, ['targets' => ['c_'.self::CHANNEL, 'c_-100999']]);

        $this->tap($tenant, 'cpschedgo:2');

        $this->assertSame(['c_'.self::CHANNEL], ScheduledBroadcast::firstOrFail()->channels);
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function refusals(): array
    {
        return [
            'not a member' => ['Forbidden: bot is not a member of the channel chat', 'ربات از کانال حذف شده'],
            'no rights to send' => ['Bad Request: have no rights to send a message', 'اجازهٔ «ارسال پیام»'],
            'bad button url' => ['Bad Request: BUTTON_URL_INVALID', 'لینک یکی از دکمه‌ها'],
            'chat not found' => ['Bad Request: chat not found', 'کانال پیدا نشد'],
            'kicked' => ['Forbidden: bot was kicked from the channel chat', 'ربات از کانال حذف شده'],
            'parse' => ['Bad Request: can\'t parse entities: unclosed tag', 'قالب‌بندی متن'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_each_refusal_is_named_in_the_report(string $description, string $expected): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'کانال اصلی']], 'سلام', adminChatId: self::ADMIN);

        $refused = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => $description]));
        $calls = $this->runPostJob($tenant, $job, [$refused, $this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $this->assertStringContainsString($expected, $this->unicode(end($calls)['body']));
    }

    public function test_one_refusing_channel_does_not_stop_the_others(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [
            ['id' => -100111, 'title' => 'اول'],
            ['id' => self::CHANNEL, 'title' => 'دوم'],
        ], 'سلام', adminChatId: self::ADMIN);

        $refused = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']));
        $calls = $this->runPostJob($tenant, $job, [$refused, $this->postedMessage(), $this->ok(['message_id' => 9, 'date' => 1, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'text' => 'r'])]);

        $report = $this->unicode(end($calls)['body']);
        $this->assertStringContainsString('1 از 2', $report);
        $this->assertStringContainsString('❌ اول', $report);
        $this->assertStringContainsString('✅ دوم', $report);
    }

    public function test_a_plain_post_with_html_characters_goes_out_as_written(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'ک']], 'A & B <۵۰ تومان>');

        $calls = $this->runPostJob($tenant, $job, [$this->postedMessage()]);

        $this->assertStringContainsString('A & B <۵۰ تومان>', $this->unicode(str_replace('\/', '/', $calls[0]['body'])));
        $this->assertStringNotContainsString('parse_mode', $calls[0]['body'], 'not read as HTML');
    }

    public function test_url_and_menu_buttons_under_a_published_post(): void
    {
        $tenant = $this->shopWithChannel();
        $job = new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'ک']], 'سلام', button: [
            ['kind' => 'url', 'label' => 'سایت', 'url' => 'https://example.com'],
            ['kind' => 'menu', 'id' => 'buy', 'label' => 'خرید'],
        ]);

        $calls = $this->runPostJob($tenant, $job, [$this->postedMessage()]);

        $raw = str_replace('\/', '/', $calls[0]['body']);
        $this->assertStringContainsString('https://example.com', $raw);
        $this->assertStringContainsString('https://t.me/'.$tenant->bot_username.'?start=menu_buy', $raw);
        $this->assertStringNotContainsString('callback_data', $raw, 'a channel follower cannot answer a callback');
    }
}
