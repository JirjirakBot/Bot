<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Http\Controllers\MiniAppController;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\TelegramSender;
use App\Support\TicketAttachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * A customer's photo, file or voice note while writing to support belongs to the ticket — and only
 * then. Everywhere else a photo is still what it always was: a card receipt.
 *
 * Before this, customer→support in the bot was text only: a screenshot sent on the «تیکت جدید» step
 * fell through to the receipt queue (filed as payment proof, or answered «منتظر رسید پرداختی از شما
 * نیستیم»), and a voice note reached nothing at all.
 */
class TicketMediaInBotTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9001;

    private const CUSTOMER = 5001;

    /** The bot AdminNotifier reaches through TelegramSender — where the staff alert goes. */
    private ?Nutgram $staffBot = null;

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

    private function shop(array $switches = []): Tenant
    {
        $t = Tenant::create([
            'slug' => 'media-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:MEDIA', 'bot_username' => 'mediabot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $t;
    }

    private function customer(Tenant $t, array $meta = []): BotUser
    {
        return BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Sara', 'meta' => $meta]);
    }

    private function message(int $from, array $media, ?string $caption = null, ?string $group = null): array
    {
        return $this->dispatchUpdate($this->tenant, ['message' => array_filter([
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
            'caption' => $caption,
            'media_group_id' => $group,
        ] + $media, fn ($v) => $v !== null)]);
    }

    private Tenant $tenant;

    private function photo(int $from, ?string $caption = null, ?string $group = null, string $big = 'PHOTO-BIG'): array
    {
        return $this->message($from, ['photo' => [
            ['file_id' => 'PHOTO-SMALL', 'file_unique_id' => 's', 'width' => 90, 'height' => 90, 'file_size' => 900],
            ['file_id' => $big, 'file_unique_id' => 'b'.$big, 'width' => 900, 'height' => 900, 'file_size' => 90000],
        ]], $caption, $group);
    }

    private function voice(int $from, int $size = 12000, ?string $caption = null): array
    {
        return $this->message($from, ['voice' => [
            'file_id' => 'VOICE-1', 'file_unique_id' => 'v1', 'duration' => 7, 'mime_type' => 'audio/ogg', 'file_size' => $size,
        ]], $caption);
    }

    private function document(int $from, string $name, string $mime, int $size = 2000): array
    {
        return $this->message($from, ['document' => [
            'file_id' => 'DOC-1', 'file_unique_id' => 'd1', 'file_name' => $name, 'mime_type' => $mime, 'file_size' => $size,
        ]]);
    }

    /** @return list<string> Telegram methods the STAFF bot called (the ticket alert) */
    private function staffMethods(): array
    {
        $out = [];
        foreach ($this->staffBot?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out[] = basename($r['request']->getUri()->getPath());
            }
        }

        return $out;
    }

    private function staffRaw(): string
    {
        $out = '';
        foreach ($this->staffBot?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** A card order the customer was told to pay, so a photo outside a ticket step IS its receipt. */
    private function promptedPayment(Tenant $t, BotUser $u): Payment
    {
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $u->update(['meta' => array_merge($u->fresh()->meta ?? [], ['awaiting_payment' => $payment->id])]);

        return $payment;
    }

    // ── customer → support ───────────────────────────────────────────

    public function test_a_photo_on_the_new_ticket_step_opens_the_ticket_and_is_not_a_receipt(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $payment = $this->promptedPayment($this->tenant, $u);

        $this->tap($this->tenant, 'ticketnew', self::CUSTOMER);
        $this->assertStringContainsString('📎', $this->screenText(), 'the prompt does not say a file is welcome');
        $this->photo(self::CUSTOMER, 'این خطا را می‌دهد');

        $ticket = Ticket::where('bot_user_id', $u->id)->firstOrFail();
        $m = $ticket->messages()->firstOrFail();
        $this->assertSame('photo', $m->attachment_type);
        $this->assertSame('PHOTO-BIG', $m->attachment_file_id, 'the largest size is the one kept');
        $this->assertSame('این خطا را می‌دهد', $m->body);
        $this->assertSame('این خطا را می‌دهد', $ticket->subject);
        $this->assertStringContainsString("تیکت #{$ticket->id} ثبت شد", $this->everything());

        $this->assertNull($payment->fresh()->receipt_path, 'the ticket screenshot was filed as the payment receipt');
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
        $this->assertNull($u->fresh()->meta['awaiting'] ?? null, 'the ticket step stayed armed');

        // The staff are sent the photo itself, captioned with the ticket header and buttons.
        $this->assertContains('sendPhoto', $this->staffMethods());
        $this->assertNotContains('sendMessage', $this->staffMethods(), 'the photo IS the alert — no second text ping');
        $raw = $this->staffRaw();
        $this->assertStringContainsString("تیکت #{$ticket->id}", $raw);
        $this->assertStringContainsString("notice:aticket:{$ticket->id}", $raw);
    }

    public function test_the_same_photo_outside_a_ticket_step_still_reaches_the_receipt_queue(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $payment = $this->promptedPayment($this->tenant, $u);

        $this->photo(self::CUSTOMER);

        $this->assertSame('PHOTO-BIG', $payment->fresh()->receipt_path, 'a receipt photo was swallowed');
        Queue::assertPushed(DeliverReceiptForReviewJob::class);
        $this->assertSame(0, Ticket::count());
    }

    public function test_an_expired_ticket_step_hands_the_photo_back_to_the_receipt_it_was_asked_for(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $payment = $this->promptedPayment($this->tenant, $u);
        $u->update(['meta' => array_merge($u->fresh()->meta, ['awaiting' => 'support'])]);
        $u->update(['meta' => array_merge($u->fresh()->meta, ['awaiting_at' => now()->subHours(2)->toIso8601String()])]);

        $this->photo(self::CUSTOMER);

        $this->assertSame(0, Ticket::count());
        $this->assertSame('PHOTO-BIG', $payment->fresh()->receipt_path);
    }

    public function test_a_voice_note_replying_to_a_ticket_is_attached_and_played_to_the_staff(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'pending', 'last_message_at' => now()]);
        $ticket->post('user', 'وصل نمی‌شود');

        $this->tap($this->tenant, "utreply:{$ticket->id}", self::CUSTOMER);
        $this->voice(self::CUSTOMER);

        $m = $ticket->messages()->get()->last();
        $this->assertSame('voice', $m->attachment_type);
        $this->assertSame('VOICE-1', $m->attachment_file_id);
        $this->assertSame('audio/ogg', $m->attachment_mime);
        $this->assertSame('🎤 پیام صوتی', $m->attachmentLabel());
        $this->assertSame('open', $ticket->fresh()->status, 'a customer message re-opens the ticket');
        $this->assertStringContainsString('پاسخ شما ثبت شد', $this->everything());
        $this->assertContains('sendVoice', $this->staffMethods(), 'the staff were not sent the voice note');
    }

    public function test_an_oversized_or_unsupported_file_is_refused_politely_and_the_step_waits(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $this->tap($this->tenant, 'ticketnew', self::CUSTOMER);

        $this->voice(self::CUSTOMER, TicketAttachments::MAX_KB * 1024 + 1);
        $this->assertStringContainsString('۱۰ مگابایت', $this->everything());

        $this->document(self::CUSTOMER, 'setup.exe', 'application/x-msdownload');
        $this->assertStringContainsString('این نوع فایل پشتیبانی نمی‌شود', $this->everything());

        $this->assertSame(0, Ticket::count(), 'a refused file opened a ticket');
        $this->assertArmed($u, 'support', 'the step was dropped with the refusal');
        $this->assertSame([], $this->staffMethods());

        // …and the step still takes the words.
        $this->say($this->tenant, 'پس متنی می‌نویسم', self::CUSTOMER);
        $this->assertSame(1, Ticket::count());
    }

    public function test_an_album_on_the_new_ticket_step_is_one_ticket_not_a_ticket_and_a_receipt(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $payment = $this->promptedPayment($this->tenant, $u);
        $this->tap($this->tenant, 'ticketnew', self::CUSTOMER);

        $this->photo(self::CUSTOMER, 'سه عکس', 'ALBUM1', 'P1');
        $this->photo(self::CUSTOMER, null, 'ALBUM1', 'P2');
        $this->assertStringNotContainsString('ثبت شد', $this->everything(), 'one confirmation per album, not per photo');
        $this->photo(self::CUSTOMER, null, 'ALBUM1', 'P3');

        $this->assertSame(1, Ticket::count());
        $this->assertSame(['P1', 'P2', 'P3'], Ticket::first()->messages()->pluck('attachment_file_id')->all());
        $this->assertNull($payment->fresh()->receipt_path, 'the second photo of the album became a receipt');
    }

    public function test_a_voice_note_outside_any_step_opens_nothing(): void
    {
        $this->tenant = $this->shop();
        $this->customer($this->tenant);

        $this->voice(self::CUSTOMER);

        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, TicketMessage::count());
        $this->assertStringContainsString('/start', $this->everything());
    }

    public function test_tickets_switched_off_turn_a_stale_ticket_step_into_a_refusal(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant, ['awaiting' => 'support']);
        $this->tenant->update(['switches' => ['support_tickets' => false]]);

        $this->photo(self::CUSTOMER);

        $this->assertSame(0, Ticket::count());
        $this->assertStringContainsString('غیرفعال', $this->everything());
        $this->assertNull($u->fresh()->meta['awaiting'] ?? null);
    }

    // ── support → customer ───────────────────────────────────────────

    public function test_an_admin_voice_reply_is_delivered_with_send_voice(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);
        $ticket->post('user', 'سلام');

        $this->tap($this->tenant, "treply:{$ticket->id}", self::ADMIN);
        $this->voice(self::ADMIN, 30000, 'گوش کنید');

        $m = $ticket->messages()->get()->last();
        $this->assertSame('admin', $m->sender);
        $this->assertSame('voice', $m->attachment_type);
        $toCustomer = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendVoice'
            && (string) ($c['params']['chat_id'] ?? '') === (string) self::CUSTOMER));
        $this->assertCount(1, $toCustomer, 'the customer was not sent the voice note');
        $this->assertSame('VOICE-1', $toCustomer[0]['params']['voice']);
        $this->assertStringContainsString('گوش کنید', (string) $toCustomer[0]['params']['caption']);
        $this->assertStringContainsString("uticket:{$ticket->id}", json_encode($toCustomer[0]['params']['reply_markup']));
    }

    public function test_an_admins_album_reply_reaches_the_customer_whole(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);

        $this->tap($this->tenant, "treply:{$ticket->id}", self::ADMIN);
        $this->photo(self::ADMIN, 'مرحله ۱ و ۲', 'ADMINALBUM', 'A1');
        $this->photo(self::ADMIN, null, 'ADMINALBUM', 'A2');

        $this->assertSame(['A1', 'A2'], $ticket->messages()->pluck('attachment_file_id')->all());
        $this->assertSame(['admin', 'admin'], $ticket->messages()->pluck('sender')->all());
        $this->assertStringNotContainsString('رسید', $this->everything(), 'the second photo went to the receipt queue');
    }

    public function test_a_round_video_reply_sends_the_words_first_since_it_cannot_carry_a_caption(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);

        $this->tap($this->tenant, "treply:{$ticket->id}", self::ADMIN);
        $this->message(self::ADMIN, ['video_note' => ['file_id' => 'VN-1', 'file_unique_id' => 'vn', 'length' => 240, 'duration' => 5, 'file_size' => 50000]]);

        $methods = array_column($this->calls, 'method');
        $this->assertContains('sendVideoNote', $methods);
        $note = array_search('sendVideoNote', $methods, true);
        $header = array_search('sendMessage', $methods, true);
        $this->assertNotFalse($header);
        $this->assertLessThan($note, $header, 'the reply header must come before the round video');
        $this->assertSame('video_note', $ticket->messages()->get()->last()->attachment_type);
    }

    // ── where it is seen afterwards ──────────────────────────────────

    public function test_the_mini_app_gets_a_playable_link_and_the_proxy_streams_ranges(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);
        $m = $ticket->post('admin', '', [
            'attachment_type' => 'voice', 'attachment_file_id' => 'VOICE-1', 'attachment_name' => 'voice.ogg',
            'attachment_mime' => 'audio/ogg', 'attachment_size' => 10,
        ]);

        $payload = TicketAttachments::payload($this->tenant, $u, $m);
        $this->assertSame('audio', $payload['media']);
        $this->assertSame('voice', $payload['kind']);
        $this->assertFalse($payload['image']);

        // One getFile per request the test makes.
        foreach (range(1, 3) as $_) {
            $this->staffBot->willReceivePartial(['file_id' => 'VOICE-1', 'file_unique_id' => 'v', 'file_path' => 'voice/file_1.oga']);
        }
        Http::fake(['*' => Http::response('OGGBYTES12', 200)]);

        $whole = $this->get($payload['url'])->assertOk();
        $this->assertSame('audio/ogg', $whole->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', (string) $whole->headers->get('Content-Disposition'));
        $this->assertSame('bytes', $whole->headers->get('Accept-Ranges'));

        $part = $this->get($payload['url'], ['Range' => 'bytes=0-1'])->assertStatus(206);
        $this->assertSame('OG', $part->getContent());
        $this->assertSame('bytes 0-1/10', $part->headers->get('Content-Range'));
    }

    public function test_byte_ranges_are_clamped_and_nonsense_is_ignored(): void
    {
        $range = fn (string $h) => MiniAppController::byteRange($h, 10);

        $this->assertSame([0, 9], $range('bytes=0-'));
        $this->assertSame([7, 9], $range('bytes=-3'));
        $this->assertSame([2, 9], $range('bytes=2-500'));
        $this->assertNull($range('bytes=20-30'));
        $this->assertNull($range('bytes=0-1,4-5'));
        $this->assertNull($range(''));
    }

    public function test_the_admin_thread_names_a_voice_note_and_the_attachment_list_resends_it(): void
    {
        $this->tenant = $this->shop();
        $u = $this->customer($this->tenant);
        $ticket = Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);
        $m = $ticket->post('user', '', [
            'attachment_type' => 'voice', 'attachment_file_id' => 'VOICE-1', 'attachment_name' => 'voice.ogg',
            'attachment_mime' => 'audio/ogg', 'attachment_size' => 10,
        ]);

        $this->tap($this->tenant, "aticket:{$ticket->id}", self::ADMIN);
        $this->assertStringContainsString('🎤 پیام صوتی', $this->screenText());

        $this->tap($this->tenant, "tatt:{$m->id}", self::ADMIN);
        $sent = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendVoice'));
        $this->assertCount(1, $sent);
        $this->assertSame('VOICE-1', $sent[0]['params']['voice']);
    }
}
