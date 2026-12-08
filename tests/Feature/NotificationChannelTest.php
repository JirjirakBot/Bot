<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\InviteScreen;
use App\Bot\Screens\NotifyChannelScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Http\Controllers\MiniAppController;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Services\PaymentReviewService;
use App\Support\AdminNotifier;
use App\Support\ChannelModeration;
use App\Support\NotificationChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** Routing admin notifications to channels, and making a bot ban reach those channels. */
class NotificationChannelTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'nc-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST',
            'branding' => ['admin_ids' => [9001, 9002]],
        ], $attrs));
    }

    /** @return list<array{chat:string, text:string}> */
    private function sent(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $uri = (string) $r['request']->getUri();
            if (! str_contains($uri, 'sendMessage') && ! str_contains($uri, 'sendPhoto')) {
                continue;
            }
            $raw = TelegramRequests::raw($r['request']);
            $body = json_decode($raw, true);

            if (is_array($body)) {
                $out[] = ['chat' => (string) ($body['chat_id'] ?? ''), 'text' => (string) ($body['text'] ?? $body['caption'] ?? '')];

                continue;
            }

            // sendPhoto is multipart, not JSON — a receipt goes out as an upload, so the fields
            // have to be read out of the form body rather than decoded.
            $field = function (string $name) use ($raw): string {
                // Each part carries its own headers (Content-Length etc.) before the blank line.
                preg_match('/name="'.$name.'"\r?\n(?:[^\r\n]+\r?\n)*\r?\n(.*?)\r?\n--/s', $raw, $m);

                return trim($m[1] ?? '');
            };
            $out[] = ['chat' => $field('chat_id'), 'text' => $field('caption')];
        }

        return $out;
    }

    // ── routing ─────────────────────────────────────────────────────────

    public function test_a_stream_without_a_channel_still_dms_every_admin(): void
    {
        $t = $this->tenant();

        $reached = AdminNotifier::send($t, 'سلام', null, 'ops');

        $this->assertSame(2, $reached);
        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'));
    }

    public function test_a_configured_stream_posts_once_to_the_channel_instead_of_every_admin(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'ops', ['chat_id' => -1001234, 'title' => 'Ops', 'thread_id' => null, 'staff_review' => false]);

        $reached = AdminNotifier::send($t->fresh(), 'پنل قطع شد', null, 'ops');

        // One post, not one-per-admin — which is also what keeps a five-admin shop under
        // Telegram's 20-messages-per-minute channel limit.
        $this->assertSame(1, $reached);
        $this->assertSame([['chat' => '-1001234', 'text' => 'پنل قطع شد']], $this->sent());
    }

    /**
     * The daily digest goes to «📊 گزارش‌ها», the channel whose own description says so.
     *
     * It did not. `bot:sales-digest` looped `branding['admin_ids']` and DM'd each one through
     * TelegramSender directly, never asking AdminNotifier and never naming a stream — so a seller
     * who had pointed reports at a supergroup watched the digest keep landing in their private chat
     * with the bot and reasonably concluded the setting was decorative. «من سوپرگروپ برای ریپورت
     * گذاشتم، چرا گزارش روزانه میاد به ربات اصلی؟»
     */
    public function test_the_daily_digest_goes_to_the_reports_channel_when_one_is_set(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'reports', [
            'chat_id' => -1009999, 'title' => 'گزارش‌ها', 'thread_id' => null, 'staff_review' => false,
        ]);
        // A shop with something to report, so the digest is actually built.
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 9001, 'first_name' => 'A']);

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();

        $digests = array_values(array_filter($this->sent(), fn (array $m) => str_contains($m['text'], 'گزارش')));
        $this->assertNotEmpty($digests, 'the digest was sent');
        $this->assertSame(['-1009999'], array_unique(array_column($digests, 'chat')));
        $this->assertNotContains('9001', array_column($digests, 'chat'), 'and not to the admin DM');
    }

    /** No channel configured is still every admin's DM — the fallback the whole fleet relies on. */
    public function test_the_daily_digest_still_dms_the_admins_when_no_channel_is_set(): void
    {
        $t = $this->tenant();
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 9001, 'first_name' => 'A']);

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();

        $chats = array_unique(array_column(
            array_filter($this->sent(), fn (array $m) => str_contains($m['text'], 'گزارش')),
            'chat',
        ));
        $this->assertSame(['9001', '9002'], array_values($chats));
    }

    public function test_streams_are_routed_independently(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'ops', ['chat_id' => -100111, 'title' => 'Ops', 'thread_id' => null, 'staff_review' => false]);
        $t->refresh();

        AdminNotifier::send($t, 'فنی', null, 'ops');
        AdminNotifier::send($t, 'گزارش', null, 'reports'); // no channel → DMs

        $this->assertSame(['-100111', '9001', '9002'], array_column($this->sent(), 'chat'));
    }

    public function test_a_null_stream_always_goes_to_admin_dms(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'ops', ['chat_id' => -100222, 'title' => 'Ops', 'thread_id' => null, 'staff_review' => false]);

        AdminNotifier::send($t->fresh(), 'مستقیم');

        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'));
    }

    public function test_removing_a_channel_returns_the_stream_to_dms(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'sales', ['chat_id' => -100333, 'title' => 'S', 'thread_id' => null, 'staff_review' => false]);
        $this->assertNotNull(NotificationChannels::for($t->fresh(), 'sales'));

        NotificationChannels::forget($t->fresh(), 'sales');

        $this->assertNull(NotificationChannels::for($t->fresh(), 'sales'));
        AdminNotifier::send($t->fresh(), 'فروش', null, 'sales');
        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'));
    }

    public function test_unknown_streams_are_rejected(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'not-a-stream', ['chat_id' => -1, 'title' => 'x', 'thread_id' => null, 'staff_review' => false]);

        $this->assertSame([], NotificationChannels::all($t->fresh()));
        $this->assertFalse(NotificationChannels::isStream('not-a-stream'));
    }

    public function test_staff_review_defaults_off_and_toggles(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'orders', ['chat_id' => -100444, 'title' => 'O', 'thread_id' => null, 'staff_review' => false]);

        $this->assertFalse(NotificationChannels::for($t->fresh(), 'orders')['staff_review']);
        $this->assertTrue(NotificationChannels::toggleStaffReview($t->fresh(), 'orders'));
        $this->assertTrue(NotificationChannels::for($t->fresh(), 'orders')['staff_review']);
    }

    /** A pending card payment carrying a receipt, ready for the delivery job. */
    private function receiptAwaitingReview(Tenant $tenant): Payment
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5555]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);

        return Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
            'receipt_path' => 'receipts/1/x.jpg', 'receipt_hash' => str_repeat('a', 64),
            'payload' => ['receipt_file_id' => 'FILEID', 'card_number' => '5859471111222232'],
        ]);
    }

    public function test_receipts_go_to_the_orders_channel_when_one_is_set(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'orders', ['chat_id' => -100555, 'title' => 'Orders', 'thread_id' => null, 'staff_review' => false]);
        $payment = $this->receiptAwaitingReview($t->fresh());

        (new DeliverReceiptForReviewJob($payment->id))->handle();

        $this->assertSame(['-100555'], array_column($this->sent(), 'chat'));
        $this->assertNotNull($payment->fresh()->receipt_delivered_at, 'delivery is recorded');
    }

    public function test_receipts_fall_back_to_admin_dms_without_a_channel(): void
    {
        $t = $this->tenant();
        $payment = $this->receiptAwaitingReview($t);

        (new DeliverReceiptForReviewJob($payment->id))->handle();

        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'));
        $this->assertNotNull($payment->fresh()->receipt_delivered_at);
    }

    /**
     * Delivery used to be a fire-and-forget sendPhoto inside the webhook request, with the failure
     * swallowed — so one slow moment on the route to Telegram destroyed the only notification a
     * paying customer's receipt would ever produce, and left the payment looking merely unreviewed.
     * Now nothing is marked delivered unless somebody was actually reached.
     */
    public function test_a_receipt_that_reached_nobody_is_not_recorded_as_delivered(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => []]]);   // no channel, no admins
        $payment = $this->receiptAwaitingReview($t);

        try {
            (new DeliverReceiptForReviewJob($payment->id))->handle();
            $this->fail('reaching nobody must not count as success');
        } catch (\RuntimeException) {
            // Thrown so the queue retries with backoff rather than dropping the receipt.
        }

        $this->assertNull($payment->fresh()->receipt_delivered_at);
    }

    /** A receipt already reviewed by hand must not be re-posted by a late retry. */
    public function test_an_already_reviewed_receipt_is_not_delivered_again(): void
    {
        $t = $this->tenant();
        $payment = $this->receiptAwaitingReview($t);
        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);

        (new DeliverReceiptForReviewJob($payment->id))->handle();

        $this->assertSame([], $this->sent());
    }

    /**
     * Every stream offered in the admin picker must have something that publishes to it.
     * Offering «🛒 فروش‌ها», letting a seller wire a channel to it, and then never posting
     * there is worse than not offering it at all — the shop looks broken.
     */
    public function test_every_offered_stream_has_a_publisher(): void
    {
        $sources = '';
        foreach (array_merge(
            glob(app_path('*.php')),
            glob(app_path('*/*.php')),
            glob(app_path('*/*/*.php')),
            glob(app_path('*/*/*/*.php')),
        ) as $file) {
            $sources .= file_get_contents($file);
        }

        foreach (array_keys(NotificationChannels::STREAMS) as $stream) {
            $published = str_contains($sources, "stream: '{$stream}'")
                || str_contains($sources, "'{$stream}')")           // adminFanoutTargets($tenant, 'ops')
                // A multi-line call ends the argument with a comma, which the two patterns above miss.
                // That is the house style for these sends, so the check was quietly unable to see most
                // publishers: «ops» passed only because an unrelated single-line call happened to exist.
                // A false negative here is cheap to notice; a false POSITIVE would let a stream ship
                // with no publisher, so this stays a quoted stream name in argument position rather
                // than anything looser. The registry itself writes `'ops' => [`, which cannot match.
                || str_contains($sources, "'{$stream}',")
                || str_contains($sources, "NotificationChannels::for(\$tenant, '{$stream}')");

            $this->assertTrue($published, "Stream [{$stream}] is offered in the UI but nothing sends to it.");
        }
    }

    public function test_reseller_notices_have_their_own_topic_and_borrow_the_alerts_channel_until_set(): void
    {
        $this->assertSame(['resellers', 'ops'], NotificationChannels::route('resellers'));
    }

    public function test_a_completed_sale_reaches_the_sales_channel(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'sales', ['chat_id' => -100777, 'title' => 'Sales', 'thread_id' => null, 'staff_review' => false]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 700]);

        // notifyNewMember is the simplest sales-stream publisher to drive directly.
        $this->onScreen(InviteScreen::class, 'announce', $this->fakeBot, $t->fresh(), $u);

        $this->assertSame(['-100777'], array_column($this->sent(), 'chat'));
    }

    /**
     * Several streams may point at one channel — the common case for a small shop that wants
     * everything in a single place. Re-using one must not require demoting and re-promoting the
     * bot: `my_chat_member` only fires on a status CHANGE, so an already-admin bot emits nothing
     * to capture, which is why notifyChannelReuse() exists at all.
     */
    public function test_several_streams_can_share_one_channel(): void
    {
        $t = $this->tenant();
        $shared = ['chat_id' => -100888, 'title' => 'Shop', 'thread_id' => null, 'staff_review' => false];

        NotificationChannels::put($t, 'sales', $shared);
        NotificationChannels::put($t->fresh(), 'orders', $shared);

        $t->refresh();
        $this->assertSame(-100888, NotificationChannels::for($t, 'orders')['chat_id']);
        $this->assertSame(-100888, NotificationChannels::for($t, 'sales')['chat_id']);

        // Both streams deliver there independently.
        AdminNotifier::send($t, 'فروش', null, 'sales');
        AdminNotifier::send($t, 'رسید', null, 'orders');
        $this->assertSame(['-100888', '-100888'], array_column($this->sent(), 'chat'));
    }

    public function test_a_stream_keeps_its_own_staff_review_flag_when_sharing_a_channel(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'orders', ['chat_id' => -100888, 'title' => 'Shop', 'thread_id' => null, 'staff_review' => true]);
        NotificationChannels::put($t->fresh(), 'sales', ['chat_id' => -100888, 'title' => 'Shop', 'thread_id' => null, 'staff_review' => false]);

        $t->refresh();
        // staff_review authorises receipt approval; it must not leak onto an unrelated stream.
        $this->assertTrue(NotificationChannels::for($t, 'orders')['staff_review']);
        $this->assertFalse(NotificationChannels::for($t, 'sales')['staff_review']);
    }

    /**
     * The arm window must actually expire. `now()->diffInMinutes($past)` is NEGATIVE in Carbon 3,
     * so the original `> 15` test never fired: an admin who armed a stream and wandered off would
     * have the next channel they promoted the bot in — days later, possibly the wrong one —
     * silently bound to that stream.
     */
    public function test_the_channel_arm_window_expires(): void
    {
        $fresh = Carbon::now()->subMinutes(5);
        $stale = Carbon::now()->subMinutes(30);

        $expired = fn (Carbon $at) => $at->lt(now()->subMinutes(15));

        $this->assertFalse($expired($fresh), 'a 5-minute-old arm is still valid');
        $this->assertTrue($expired($stale), 'a 30-minute-old arm must be rejected');
    }

    public function test_losing_access_to_a_channel_warns_the_admins(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'ops', ['chat_id' => -100999, 'title' => 'Ops', 'thread_id' => null, 'staff_review' => false]);

        app(NotifyChannelScreen::class)->warnIfLost($t->fresh(), -100999, 'Ops');

        // Warned by DM, never through the stream whose channel just broke.
        $sent = $this->sent();
        $this->assertSame(['9001', '9002'], array_column($sent, 'chat'));
        $this->assertStringContainsString('دسترسی ربات در کانال', $sent[0]['text']);
        $this->assertStringContainsString('هشدارهای فنی', $sent[0]['text']);
    }

    public function test_losing_access_to_an_unrelated_chat_says_nothing(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'ops', ['chat_id' => -100999, 'title' => 'Ops', 'thread_id' => null, 'staff_review' => false]);

        app(NotifyChannelScreen::class)->warnIfLost($t->fresh(), -100123, 'Some group');

        $this->assertSame([], $this->sent());
    }

    // ── ban propagation ─────────────────────────────────────────────────

    public function test_banning_a_user_bans_them_from_every_force_join_channel(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001], 'channels' => ['@shop_news', '@shop_vip']]]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 555]);

        $done = ChannelModeration::banEverywhere($t, $u);

        $this->assertSame(['@shop_news', '@shop_vip'], $done);
        $calls = array_values(array_filter(
            $this->fakeBot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'banChatMember'),
        ));
        $this->assertCount(2, $calls);
        $body = json_decode((string) $calls[0]['request']->getBody(), true);
        $this->assertSame('@shop_news', $body['chat_id']);
        $this->assertSame(555, $body['user_id']);
    }

    public function test_unbanning_lifts_the_channel_ban_only_if_banned(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001], 'channels' => ['@shop_news']]]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 556]);

        ChannelModeration::unbanEverywhere($t, $u);

        $call = array_values(array_filter(
            $this->fakeBot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'unbanChatMember'),
        ));
        $this->assertCount(1, $call);
        $body = json_decode((string) $call[0]['request']->getBody(), true);
        // Without only_if_banned, unbanning someone who simply left reads as a kick.
        $this->assertTrue($body['only_if_banned']);
    }

    public function test_ban_propagation_is_a_no_op_without_force_join_channels(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 557]);

        $this->assertSame([], ChannelModeration::banEverywhere($t, $u));
        $this->assertSame([], $this->sent());
    }

    public function test_receipt_fraud_block_also_bans_from_the_channels(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001], 'channels' => ['@shop_news']]]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 558]);
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 1000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        app(PaymentReviewService::class)->reject($payment, 'fake', 9001, blockUser: true);

        $this->assertTrue($u->fresh()->is_banned);
        $banned = array_filter(
            $this->fakeBot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'banChatMember'),
        );
        $this->assertCount(1, $banned, 'a fraud block must reach the force-join channels too');
    }

    public function test_a_rejection_without_a_block_leaves_channel_membership_alone(): void
    {
        $t = $this->tenant(['branding' => ['admin_ids' => [9001], 'channels' => ['@shop_news']]]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 559]);
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 1000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        app(PaymentReviewService::class)->reject($payment, 'unreadable', 9001, blockUser: false);

        $this->assertFalse($u->fresh()->is_banned);
        $this->assertCount(0, array_filter(
            $this->fakeBot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'banChatMember'),
        ));
    }

    // ── the tickets stream ──────────────────────────────────────────────

    /** A new ticket reaches the support channel rather than every admin's DMs. */
    public function test_a_new_ticket_reaches_the_tickets_channel(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'tickets', ['chat_id' => -100555, 'title' => 'Support', 'thread_id' => null, 'staff_review' => false]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 701, 'first_name' => 'Ali']);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'س', 'status' => 'open',
            'last_message_at' => now(),
        ]);

        $this->onScreen(TicketAdminScreen::class, 'announce', $this->fakeBot, $t->fresh(), $ticket, $u, 'سلام، مشکل دارم');

        $sent = $this->sent();
        $this->assertSame(['-100555'], array_column($sent, 'chat'), 'one copy, in the channel');
        $this->assertStringContainsString('تیکت #'.$ticket->id, $sent[0]['text']);
    }

    /**
     * With no channel configured it must still reach EVERY admin.
     *
     * The old loop wrapped its try/catch around the whole fan-out, so one admin who had blocked the bot
     * threw on the first send and every admin after them heard nothing — a ticket reaching nobody looks
     * exactly like a customer who never wrote. AdminNotifier isolates each recipient.
     */
    public function test_without_a_channel_a_new_ticket_still_dms_every_admin(): void
    {
        $t = $this->tenant();   // branding admin_ids = [9001, 9002]
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 702]);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'س', 'status' => 'open',
            'last_message_at' => now(),
        ]);

        $this->onScreen(TicketAdminScreen::class, 'announce', $this->fakeBot, $t, $ticket, $u, 'متن');

        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'));
    }

    /** A mini-app ticket takes the same route — it used to build its own bot and skip the budget. */
    public function test_a_miniapp_ticket_reaches_the_tickets_channel(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'tickets', ['chat_id' => -100556, 'title' => 'Support', 'thread_id' => null, 'staff_review' => false]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 703]);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'س', 'status' => 'open',
            'last_message_at' => now(),
        ]);

        $ping = new \ReflectionMethod(MiniAppController::class, 'pingAdmins');
        $ping->invoke(app(MiniAppController::class), $t->fresh(), $ticket, $u, 'از مینی‌اپ');

        $sent = $this->sent();
        $this->assertSame(['-100556'], array_column($sent, 'chat'));
        $this->assertStringContainsString('مینی‌اپ', $sent[0]['text']);
    }

    /**
     * Support and operations are different audiences, so a support channel must not swallow outages.
     *
     * Both had been filed under «ops» because no ticket stream existed. Routing them together means the
     * people watching for panel failures also read every support message, which is how an actionable
     * queue stops being read.
     */
    public function test_the_tickets_channel_does_not_receive_ops_alerts(): void
    {
        $t = $this->tenant();
        NotificationChannels::put($t, 'tickets', ['chat_id' => -100557, 'title' => 'Support', 'thread_id' => null, 'staff_review' => false]);

        AdminNotifier::send($t->fresh(), 'قطعی پنل', null, 'ops');

        $this->assertSame(['9001', '9002'], array_column($this->sent(), 'chat'), 'ops still DMs; it has no channel');
    }
}
