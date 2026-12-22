<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Http\Controllers\MiniAppController;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\DirectMessage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\TelegramSender;
use App\Support\TicketAttachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The corners of tickets-with-media that the happy-path suite (TicketMediaInBotTest,
 * DirectMessageReplyTest) does not walk: albums whose first item was refused, a step answered in a
 * group, other wizards holding the photo, a ticket gone between prompt and file, the proxy's range
 * edge cases, a decision redrawing every copy of a receipt, and the migration's way back.
 */
class TicketMediaEdgeCasesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9001;

    private const CUSTOMER = 5001;

    private const GROUP = -100777;

    private ?Nutgram $staffBot = null;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->staffBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->staffBot);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $extra = []): Tenant
    {
        $t = Tenant::create(array_merge([
            'slug' => 'edge-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:EDGE', 'bot_username' => 'edgebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ], $extra));
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $t;
    }

    private function customer(Tenant $t, array $meta = []): BotUser
    {
        return BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Sara', 'meta' => $meta]);
    }

    /** «تیکت جدید» armed two hours ago — the stamp has to follow the arm, which re-stamps it. */
    private function expiredSupportStep(BotUser $u): BotUser
    {
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => 'support'])]);
        $u->update(['meta' => array_merge($u->fresh()->meta, ['awaiting_at' => now()->subHours(2)->toIso8601String()])]);

        return $u->fresh();
    }

    private function photo(int $from, ?string $caption = null, ?string $group = null, string $big = 'PHOTO-BIG', ?int $chat = null): array
    {
        $chat ??= $from;

        return $this->dispatchUpdate($this->tenant, ['message' => array_filter([
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => $chat === $from ? ['id' => $chat, 'type' => 'private'] : ['id' => $chat, 'type' => 'supergroup', 'title' => 'Shop group'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
            'caption' => $caption,
            'media_group_id' => $group,
            'photo' => [
                ['file_id' => 'PHOTO-SMALL', 'file_unique_id' => 's', 'width' => 90, 'height' => 90, 'file_size' => 900],
                ['file_id' => $big, 'file_unique_id' => 'b'.$big, 'width' => 900, 'height' => 900, 'file_size' => 90000],
            ],
        ], fn ($v) => $v !== null)]);
    }

    private function voice(int $from): array
    {
        return $this->dispatchUpdate($this->tenant, ['message' => [
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
            'voice' => ['file_id' => 'VOICE-1', 'file_unique_id' => 'v1', 'duration' => 7, 'mime_type' => 'audio/ogg', 'file_size' => 12000],
        ]]);
    }

    /** A pending card order the customer was NOT prompted for, young enough to catch a stray photo. */
    private function unpromptedPayment(Tenant $t, BotUser $u): Payment
    {
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
    }

    private function ticket(BotUser $u, string $status = 'open'): Ticket
    {
        return Ticket::create(['tenant_id' => $u->tenant_id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => $status, 'last_message_at' => now()]);
    }

    // ── albums whose first item was answered without a ticket ────────────────

    /**
     * The first photo of an album finds an expired «تیکت جدید» and is told so. The rest of the album
     * used to find no step at all and fall to the receipt queue: «منتظر رسید نیستیم» once per photo —
     * or, with a young unpaid card order on file, photo #2 filed as that order's payment proof while
     * photo #1 had just been told nothing was recorded.
     */
    public function test_the_rest_of_an_album_on_an_expired_step_is_not_filed_as_a_receipt(): void
    {
        $this->tenant = $this->shop();
        $u = $this->expiredSupportStep($this->customer($this->tenant));
        $payment = $this->unpromptedPayment($this->tenant, $u);

        $this->photo(self::CUSTOMER, 'خطا', 'EXPALBUM', 'E1');
        $this->assertStringContainsString('منقضی', $this->everything());

        $this->photo(self::CUSTOMER, null, 'EXPALBUM', 'E2');
        $this->assertSame([], $this->calls, 'the second photo of the album was answered separately');
        $this->photo(self::CUSTOMER, null, 'EXPALBUM', 'E3');
        $this->assertSame([], $this->calls);

        $this->assertNull($payment->fresh()->receipt_path, 'half of a support album became a payment receipt');
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
        $this->assertSame(0, Ticket::count());
    }

    public function test_an_album_replying_to_a_closed_ticket_is_refused_once(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = $this->ticket($u);
        $this->tap($this->tenant, "utreply:{$ticket->id}", self::CUSTOMER);
        $ticket->update(['status' => 'closed']);

        $this->photo(self::CUSTOMER, null, 'CLOSEDALBUM', 'C1');
        $this->assertStringContainsString('قابل پاسخ نیست', $this->everything());
        $this->photo(self::CUSTOMER, null, 'CLOSEDALBUM', 'C2');

        $this->assertSame([], $this->calls, 'the rest of the album reached the receipt queue');
        $this->assertSame(0, TicketMessage::count());
    }

    public function test_the_rest_of_an_admins_album_on_an_expired_reply_step_is_not_answered_per_photo(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = $this->ticket($u);
        $admin = BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
        $admin->update(['meta' => ['awaiting' => "treply:{$ticket->id}"]]);
        $admin->update(['meta' => array_merge($admin->fresh()->meta, ['awaiting_at' => now()->subHours(2)->toIso8601String()])]);

        $this->photo(self::ADMIN, null, 'ADMEXP', 'X1');
        $this->assertStringContainsString('منقضی', $this->everything());
        $this->photo(self::ADMIN, null, 'ADMEXP', 'X2');

        $this->assertSame([], $this->calls, 'the second photo of the admin\'s album went to the receipt queue');
        $this->assertSame(0, $ticket->messages()->count());
    }

    /** The next album — a different media_group_id — is judged afresh, not swallowed. */
    public function test_a_swallowed_album_does_not_swallow_the_next_photo(): void
    {
        $this->tenant = $this->shop();
        $u = $this->expiredSupportStep($this->customer($this->tenant));

        $this->photo(self::CUSTOMER, null, 'OLD', 'O1');
        $this->photo(self::CUSTOMER, null, 'NEW', 'N1');

        $this->assertNotSame([], $this->calls, 'a photo of another album was swallowed');
    }

    // ── interleaving and timing ──────────────────────────────────────────────

    public function test_text_arriving_between_album_items_does_not_split_the_album(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $this->tap($this->tenant, 'ticketnew', self::CUSTOMER);

        $this->photo(self::CUSTOMER, 'دو عکس', 'MIXED', 'M1');
        $this->say($this->tenant, 'یک چیز دیگر', self::CUSTOMER);
        $this->photo(self::CUSTOMER, null, 'MIXED', 'M2');

        $this->assertSame(1, Ticket::count());
        $this->assertSame(['M1', 'M2'], Ticket::first()->messages()->pluck('attachment_file_id')->all());
    }

    public function test_a_voice_note_for_a_ticket_deleted_after_the_prompt_is_refused_and_files_nothing(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = $this->ticket($u, 'pending');
        $this->tap($this->tenant, "utreply:{$ticket->id}", self::CUSTOMER);
        $ticket->delete();

        $this->voice(self::CUSTOMER);

        $this->assertStringContainsString('قابل پاسخ نیست', $this->everything());
        $this->assertSame(0, TicketMessage::count());
        $this->assertSame([], array_filter(array_map(fn ($r) => $r['request'] ?? null, $this->staffBot->getRequestHistory())), 'the staff were alerted about nothing');
    }

    public function test_a_voice_note_on_a_closed_ticket_reply_step_does_not_reopen_it(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = $this->ticket($u, 'pending');
        $this->tap($this->tenant, "utreply:{$ticket->id}", self::CUSTOMER);
        $ticket->update(['status' => 'closed']);

        $this->voice(self::CUSTOMER);

        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame(0, $ticket->messages()->count());
    }

    // ── where the photo belongs instead ──────────────────────────────────────

    /** Another wizard's armed step owns its own input; a ticket is never the catch-all for a photo. */
    public function test_a_photo_sent_mid_another_wizard_never_becomes_a_ticket(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);

        foreach (['customname', 'giftmsg:1', 'giftrecip:1', 'support_x', 'utreplyx:1'] as $step) {
            $u->update(['meta' => ['awaiting' => $step]]);
            $this->photo(self::CUSTOMER);
            $this->voice(self::CUSTOMER);
        }

        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, TicketMessage::count());
    }

    /**
     * A customer who tapped «تیکت جدید» in private and then posted a picture in the shop's group was
     * having that picture filed on a support ticket — and «✅ تیکت ثبت شد» announced to the group.
     */
    public function test_a_photo_posted_in_a_group_is_not_filed_on_the_private_ticket_step(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $this->tap($this->tenant, 'ticketnew', self::CUSTOMER);

        $this->photo(self::CUSTOMER, 'meme', chat: self::GROUP);

        $this->assertSame(0, Ticket::count(), 'a group photo was filed on the customer\'s ticket step');
        $this->assertStringNotContainsString('تیکت', $this->everything());
        $this->assertArmed($u, 'support', 'the private step was spent by a group message');

        // …and the private photo after it still lands.
        $this->photo(self::CUSTOMER, 'این یکی');
        $this->assertSame(1, Ticket::count());
    }

    public function test_a_banned_customer_neither_files_media_nor_answers_a_dm(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant, ['awaiting' => 'support']);
        $dm = DirectMessage::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'author_id' => self::ADMIN, 'body' => 'hi']);
        $u->forceFill(['is_banned' => true])->save();

        $this->photo(self::CUSTOMER);
        $this->voice(self::CUSTOMER);
        $this->tap($this->tenant, "dmreply:{$dm->id}", self::CUSTOMER);

        $this->assertSame(0, Ticket::count());
        $this->assertNull($dm->fresh()->ticket_id);
        $this->assertArmed($u, 'support');
    }

    public function test_a_dm_answer_after_the_ticket_was_closed_opens_a_fresh_ticket(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $old = $this->ticket($u, 'closed');
        $dm = DirectMessage::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'author_id' => self::ADMIN, 'body' => 'سؤال', 'ticket_id' => $old->id]);

        $this->tap($this->tenant, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->assertArmed($u, "dmreply:{$dm->id}", 'a closed ticket was offered for continuing');
        $this->say($this->tenant, 'جواب', self::CUSTOMER);

        $this->assertSame(2, Ticket::count());
        $new = Ticket::where('id', '!=', $old->id)->firstOrFail();
        $this->assertSame($new->id, $dm->fresh()->ticket_id);
        $this->assertSame('closed', $old->fresh()->status, 'the closed ticket was reopened behind the customer\'s back');
    }

    public function test_a_dm_answered_as_an_album_is_one_ticket(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $dm = DirectMessage::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'author_id' => self::ADMIN, 'body' => 'عکس بفرستید']);
        $this->tap($this->tenant, "dmreply:{$dm->id}", self::CUSTOMER);

        $this->photo(self::CUSTOMER, 'این‌ها', 'DMALBUM', 'D1');
        $this->photo(self::CUSTOMER, null, 'DMALBUM', 'D2');

        $this->assertSame(1, Ticket::count());
        $ticket = Ticket::firstOrFail();
        $this->assertSame(['admin', 'user', 'user'], $ticket->messages()->pluck('sender')->all());
        $this->assertSame([null, 'D1', 'D2'], $ticket->messages()->pluck('attachment_file_id')->all());
        $this->assertSame($ticket->id, $dm->fresh()->ticket_id);
    }

    /**
     * A round video's words went out as their own message; the id kept is the video's, which has no
     * caption to edit. Editing the reply must say so, not fail with Telegram's English.
     */
    public function test_correcting_a_round_video_reply_says_why_the_customers_copy_stays(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = $this->ticket($u);
        $m = $ticket->post('admin', 'متن اول', [
            'attachment_type' => 'video_note', 'attachment_file_id' => 'VN-1', 'attachment_name' => 'video_note.mp4',
            'attachment_mime' => 'video/mp4', 'attachment_size' => 500,
        ], self::ADMIN);
        $m->update(['delivered_message_id' => 321]);

        $this->tap($this->tenant, "tedit:{$m->id}", self::ADMIN);
        $this->say($this->tenant, 'متن درست', self::ADMIN);

        $this->assertSame('متن درست', $m->fresh()->body);
        $this->assertNotContains('editMessageCaption', array_column($this->calls, 'method'));
        $this->assertStringContainsString('ویدیو مسیج', $this->everything());
        $this->assertStringNotContainsString('خطای تلگرام', $this->everything());
    }

    // ── the receipt card's customer row ──────────────────────────────────────

    /** Every OTHER copy of the receipt (channel post, each reviewer's DM) keeps «👤 مشتری» too. */
    public function test_a_decision_redraws_the_other_copies_with_only_the_customer_row(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $payment = $this->unpromptedPayment($this->tenant, $u);
        $payment->update(['receipt_path' => 'RCPT', 'payload' => ['review_copies' => [
            ['chat_id' => self::ADMIN, 'message_id' => 1],
            ['chat_id' => -100555, 'message_id' => 42],
        ]]]);

        $this->tap($this->tenant, "prej:{$payment->id}:amount", self::ADMIN);

        $other = collect($this->calls)->first(fn ($c) => in_array($c['method'], ['editMessageCaption', 'editMessageText'], true)
            && (string) ($c['params']['chat_id'] ?? '') === '-100555');
        $this->assertNotNull($other, 'the channel copy was not redrawn');
        $this->assertSame(["notice:auser:{$u->id}"], $this->callbacks($other['params']));
    }

    public function test_a_reseller_reviewing_in_their_own_bot_keeps_their_customer_row_and_can_open_it(): void
    {
        $parent = $this->shop();
        $resUser = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 7001, 'first_name' => 'Res', 'role' => 'reseller']);
        $reseller = Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $resUser->id, 'status' => 'active', 'discount_percent' => 10, 'credit' => 0, 'max_bots' => 1]);
        $this->tenant = Tenant::create([
            'slug' => 'edge-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:SUB', 'bot_username' => 'subbot', 'branding' => ['name' => 'Sub', 'admin_ids' => [7001]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7001, 'first_name' => 'Res']);
        $u = $this->customer($this->tenant);
        $payment = $this->unpromptedPayment($this->tenant, $u);
        $payment->update(['receipt_path' => 'RCPT']);

        $this->tap($this->tenant, "prej:{$payment->id}:amount", 7001);
        $edit = collect($this->calls)->first(fn ($c) => in_array($c['method'], ['editMessageCaption', 'editMessageText'], true));
        $this->assertNotNull($edit);
        $this->assertSame(["notice:rcuu:{$u->id}"], $this->callbacks($edit['params']));

        $this->tap($this->tenant, "rcuu:{$u->id}", 7001);
        $this->assertStringContainsString('Sara', $this->screenText(), 'the reseller could not open their own customer');
    }

    public function test_an_admin_without_the_users_scope_cannot_open_the_customer_from_the_receipt(): void
    {
        $this->tenant = $this->shop(['branding' => [
            'name' => 'Shop', 'admin_ids' => [self::ADMIN, 9002],
            'admin_scopes' => ['9002' => ['finance']],
        ]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9002, 'first_name' => 'Cashier']);
        $u = $this->customer($this->tenant);
        $u->update(['phone' => '09120000000']);

        $this->tap($this->tenant, "auser:{$u->id}", 9002);

        $this->assertStringNotContainsString('09120000000', $this->everything());
        $this->assertStringNotContainsString('Sara', $this->everything());
    }

    // ── the file proxy ───────────────────────────────────────────────────────

    /** @return array{0: string, 1: TicketMessage} a signed link to a 10-byte voice note */
    private function proxied(string $mime = 'audio/ogg', string $type = 'voice'): array
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $m = $this->ticket($u)->post('admin', '', [
            'attachment_type' => $type, 'attachment_file_id' => 'F-1', 'attachment_name' => 'f.bin',
            'attachment_mime' => $mime, 'attachment_size' => 10,
        ]);
        // One getFile per request the test makes.
        foreach (range(1, 3) as $_) {
            $this->staffBot->willReceivePartial(['file_id' => 'F-1', 'file_unique_id' => 'f', 'file_path' => 'x/file_1']);
        }
        Http::fake(['*' => Http::response('0123456789', 200)]);

        return [TicketAttachments::url($this->tenant, $u, $m), $m];
    }

    public function test_an_unsatisfiable_range_is_answered_416_with_the_length(): void
    {
        [$url] = $this->proxied();

        $res = $this->get($url, ['Range' => 'bytes=20-30'])->assertStatus(416);
        $this->assertSame('bytes */10', $res->headers->get('Content-Range'));
        $this->assertSame('', $res->getContent());
    }

    public function test_range_edge_cases(): void
    {
        $range = fn (string $h) => MiniAppController::byteRange($h, 10);

        $this->assertSame([0, 0], $range('bytes=0-0'));
        $this->assertSame([9, 9], $range('bytes=9-'));
        $this->assertSame([0, 9], $range('bytes=-500'), 'a suffix longer than the file is the whole file');
        $this->assertSame([3, 4], $range('Bytes=3-4'), 'the range unit is case-insensitive');
        $this->assertSame([3, 4], $range(' bytes=3-4 '));
        $this->assertNull($range('bytes=5-2'), 'last before first is no range at all');
        $this->assertNull($range('items=0-1'));
        $this->assertNull($range('bytes=-'));
        $this->assertNull($range('bytes=abc'));
        $this->assertSame([0, 9], $range('bytes=0-99999999999999999999999'));
        $this->assertNull(MiniAppController::byteRange('bytes=0-1', 0), 'an empty file has no ranges');

        $this->assertTrue(MiniAppController::unsatisfiableRange('bytes=10-', 10));
        $this->assertTrue(MiniAppController::unsatisfiableRange('bytes=-0', 10));
        $this->assertTrue(MiniAppController::unsatisfiableRange('bytes=99999999999999999999-', 10));
        $this->assertFalse(MiniAppController::unsatisfiableRange('bytes=9-', 10));
        $this->assertFalse(MiniAppController::unsatisfiableRange('bytes=0-1,4-5', 10), 'a multi-range is ignored, not refused');
        $this->assertFalse(MiniAppController::unsatisfiableRange('', 10));
        $this->assertFalse(MiniAppController::unsatisfiableRange('bytes=5-2', 10));
    }

    public function test_suffix_and_open_ranges_through_the_proxy(): void
    {
        [$url] = $this->proxied();

        $tail = $this->get($url, ['Range' => 'bytes=-3'])->assertStatus(206);
        $this->assertSame('789', $tail->getContent());
        $this->assertSame('bytes 7-9/10', $tail->headers->get('Content-Range'));

        $open = $this->get($url, ['Range' => 'bytes=4-'])->assertStatus(206);
        $this->assertSame('456789', $open->getContent());

        $multi = $this->get($url, ['Range' => 'bytes=0-1,4-5'])->assertOk();
        $this->assertSame('0123456789', $multi->getContent(), 'a multi-range is answered with the whole file');
    }

    public function test_head_answers_the_headers_without_a_body(): void
    {
        [$url] = $this->proxied();

        $res = $this->call('HEAD', $url);

        $res->assertOk();
        $this->assertSame('audio/ogg', $res->headers->get('Content-Type'));
        $this->assertSame('bytes', $res->headers->get('Accept-Ranges'));
        $this->assertSame('', $res->getContent());
    }

    /** A type the browser could run (HTML, SVG) is never served as itself, inline, on our origin. */
    public function test_a_dangerous_declared_type_is_served_as_a_download(): void
    {
        foreach (['text/html', 'image/svg+xml', 'application/javascript'] as $mime) {
            [$url] = $this->proxied($mime, 'document');
            $res = $this->get($url)->assertOk();
            $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'), $mime);
            $this->assertStringStartsWith('attachment;', (string) $res->headers->get('Content-Disposition'), $mime);
            $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        }
    }

    /** What the thread offers to play is what the proxy serves as playable — or the player breaks. */
    public function test_every_type_the_thread_would_play_is_served_inline(): void
    {
        foreach (['audio/x-wav', 'audio/opus', 'audio/webm', 'video/webm', 'audio/aac'] as $mime) {
            [$url, $m] = $this->proxied($mime, 'document');
            $this->assertNotNull($m->playableAs(), $mime);
            $res = $this->get($url)->assertOk();
            $this->assertStringStartsWith('inline;', (string) $res->headers->get('Content-Disposition'), "{$mime} is offered as a player but served as a download");
            $this->assertNotSame('application/octet-stream', $res->headers->get('Content-Type'), $mime);
        }
    }

    // ── the migration ────────────────────────────────────────────────────────

    /** A ticket deleted under a DM leaves the DM answerable — into a new ticket. */
    public function test_deleting_the_ticket_a_dm_opened_releases_the_dm(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $t = $this->ticket($u);
        $dm = DirectMessage::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'author_id' => self::ADMIN, 'body' => 'x', 'ticket_id' => $t->id]);

        $t->delete();

        $this->assertNull($dm->fresh()->ticket_id);
    }
}
