<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Correcting a message after it was sent.
 *
 * The customer: their OWN message, within 48 hours, on an open ticket, and only until support has
 * answered after it — past that point the reply was written against those words. The admin: their
 * OWN reply, any time, and the copy already sitting in the customer's chat is corrected with it.
 * Both say «ویرایش شد».
 */
class TicketMessageEditTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const TOKEN = '123456:TEST_TOKEN';

    private const ADMIN = 701;

    private const COLLEAGUE = 702;

    private const CUSTOMER = 7090;

    private ?Nutgram $fake = null;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        $t = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [self::ADMIN, self::COLLEAGUE]],
        ]);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::COLLEAGUE, 'first_name' => 'Col']);

        return $t;
    }

    private function fakeBot(): Nutgram
    {
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        return $this->fake;
    }

    private function customer(Tenant $t, int $tid = self::CUSTOMER): BotUser
    {
        return BotUser::create(['tenant_id' => $t->id, 'telegram_id' => $tid, 'first_name' => 'Ali']);
    }

    private function ticket(Tenant $t, BotUser $u): Ticket
    {
        return Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 's',
            'status' => 'open', 'last_message_at' => now(),
        ]);
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    private function edit(Tenant $t, BotUser $u, TicketMessage $m, string $body)
    {
        return $this->postJson("/app/{$t->slug}/api/ticketEdit", ['initData' => $this->initData($u), 'message' => $m->id, 'body' => $body]);
    }

    // ── the customer ─────────────────────────────────────────────────

    public function test_a_customer_corrects_their_own_unanswered_message_and_the_shop_is_told(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سرور آلمان کار نمیکند');
        $this->fakeBot();

        $this->edit($t, $u, $m, 'سرور هلند کار نمی‌کند')->assertOk()
            ->assertJsonPath('message.body', 'سرور هلند کار نمی‌کند')
            ->assertJsonPath('message.edited', true);

        $m->refresh();
        $this->assertSame('سرور هلند کار نمی‌کند', $m->body);
        $this->assertNotNull($m->edited_at);
        $this->assertTrue(AuditLog::where('action', 'ticket.message_edited')->exists(), 'the old text is not kept anywhere');

        $texts = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            $texts[] = TelegramRequests::raw($r['request']);
        }
        $this->assertStringContainsString('سرور هلند', urldecode(implode("\n", $texts)), 'the shop was not told the new text');
    }

    public function test_once_support_has_answered_the_message_is_no_longer_editable(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سؤال');
        $ticket->post('admin', 'جواب', [], self::ADMIN);

        $this->edit($t, $u, $m, 'سؤال دیگر')->assertStatus(422);
        $this->assertSame('سؤال', $m->fresh()->body);

        // …and the thread says so, rather than offering a ✏️ that is refused.
        $json = $this->postJson("/app/{$t->slug}/api/ticket", ['initData' => $this->initData($u), 'id' => $ticket->id])->assertOk();
        $this->assertFalse($json->json('messages.0.editable'));
    }

    public function test_an_internal_note_after_the_message_does_not_count_as_an_answer(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سؤال');
        $ticket->note(self::ADMIN, 'بررسی می‌کنم');

        $this->edit($t, $u, $m, 'سؤال اصلاح‌شده')->assertOk();
    }

    public function test_the_edit_window_closes_after_48_hours(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $m = $this->ticket($t, $u)->post('user', 'قدیمی');
        $m->forceFill(['created_at' => now()->subHours(49)])->save();

        $this->edit($t, $u, $m, 'تازه')->assertStatus(422);
        $this->assertSame('قدیمی', $m->fresh()->body);
    }

    public function test_a_closed_ticket_cannot_be_edited(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'x');
        $ticket->update(['status' => 'closed']);

        $this->edit($t, $u, $m, 'y')->assertStatus(422);
    }

    /** Same shop, so the ownership line is what stops it — not the tenant scope. */
    public function test_a_customer_cannot_edit_someone_elses_message(): void
    {
        $t = $this->tenant();
        $owner = $this->customer($t);
        $stranger = $this->customer($t, 7091);
        $m = $this->ticket($t, $owner)->post('user', 'مال من');

        $this->edit($t, $stranger, $m, 'دستکاری')->assertNotFound();
        $this->assertSame('مال من', $m->fresh()->body);
    }

    public function test_a_customer_cannot_edit_the_admins_reply_on_their_own_ticket(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $reply = $this->ticket($t, $u)->post('admin', 'قیمت ۱۰۰ است', [], self::ADMIN);

        $this->edit($t, $u, $reply, 'قیمت ۱ است')->assertStatus(422);
        $this->assertSame('قیمت ۱۰۰ است', $reply->fresh()->body);
    }

    // ── the admin ────────────────────────────────────────────────────

    public function test_an_admin_corrects_their_reply_and_the_customers_copy_is_edited_too(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $ticket->post('user', 'قیمت؟');

        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $this->say($t, 'قیمت ۱۰۰ تومان است', self::ADMIN);
        $reply = TicketMessage::where('sender', 'admin')->firstOrFail();
        $this->assertSame(self::ADMIN, $reply->author_id);
        $this->assertNotNull($reply->delivered_message_id, 'the id of the customer\'s copy was not kept');

        $this->tap($t, "aticket:{$ticket->id}", self::ADMIN);
        $this->assertContains("tedits:{$ticket->id}:0", $this->callbacks());
        $this->tap($t, "tedits:{$ticket->id}:0", self::ADMIN);
        $this->assertContains("tedit:{$reply->id}", $this->callbacks());
        $this->tap($t, "tedit:{$reply->id}", self::ADMIN);
        $this->say($t, 'قیمت ۲۰۰ تومان است', self::ADMIN);

        $reply->refresh();
        $this->assertSame('قیمت ۲۰۰ تومان است', $reply->body);
        $this->assertNotNull($reply->edited_at);

        $edits = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'editMessageText'
            && (string) ($c['params']['chat_id'] ?? '') === (string) self::CUSTOMER));
        $this->assertCount(1, $edits, 'the customer still reads the wrong price');
        $this->assertSame((string) $reply->delivered_message_id, (string) $edits[0]['params']['message_id']);
        $this->assertStringContainsString('قیمت ۲۰۰ تومان است', (string) $edits[0]['params']['text']);
        $this->assertStringContainsString('ویرایش شد', (string) $edits[0]['params']['text']);
    }

    public function test_a_reply_that_carried_a_photo_is_corrected_by_its_caption(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $reply = $this->ticket($t, $u)->post('admin', 'این تنظیم', [
            'attachment_type' => 'photo', 'attachment_file_id' => 'Ag', 'attachment_name' => 'photo.jpg', 'attachment_mime' => 'image/jpeg',
        ], self::ADMIN);
        $reply->update(['delivered_message_id' => 555]);

        $this->tap($t, "tedit:{$reply->id}", self::ADMIN);
        $this->say($t, 'این تنظیم را بزنید', self::ADMIN);

        $captions = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'editMessageCaption'));
        $this->assertCount(1, $captions);
        $this->assertSame('555', (string) $captions[0]['params']['message_id']);
    }

    /**
     * A correction can be 2000 characters; a caption is 1024 UTF-16 units and an emoji is two of them.
     * Cut at a thousand characters, an emoji-heavy correction was still ~2000 units and Telegram
     * refused it — and on a plain long one the cut took «✏️ ویرایش شد» with it, the one line that says
     * the words changed. WalksBot holds every caption to Telegram's own count.
     */
    public function test_a_long_correction_of_a_photo_reply_fits_the_caption_and_keeps_its_marker(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $reply = $this->ticket($t, $u)->post('admin', 'این تنظیم', [
            'attachment_type' => 'photo', 'attachment_file_id' => 'Ag', 'attachment_name' => 'photo.jpg', 'attachment_mime' => 'image/jpeg',
        ], self::ADMIN);
        $reply->update(['delivered_message_id' => 555]);

        $this->tap($t, "tedit:{$reply->id}", self::ADMIN);
        $this->say($t, str_repeat('🙏', 900).' لطفاً دوباره وصل شوید', self::ADMIN);

        $captions = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'editMessageCaption'));
        $this->assertCount(1, $captions);
        $caption = (string) $captions[0]['params']['caption'];
        $this->assertLessThanOrEqual(1024, intdiv(strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')), 2));
        $this->assertStringEndsWith('✏️ ویرایش شد', $caption, 'the cut took the «edited» marker');
        $this->assertStringContainsString('…', $caption, 'a cut caption must say it was cut');
    }

    public function test_an_admin_cannot_edit_a_colleagues_reply(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $reply = $this->ticket($t, $u)->post('admin', 'پاسخ همکار', [], self::COLLEAGUE);

        $this->tap($t, "tedit:{$reply->id}", self::ADMIN);

        $this->assertStringContainsString('فقط پاسخ‌های خودتان', $this->alerts());
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'the step was armed anyway');
    }

    public function test_cancelling_a_correction_returns_to_the_ticket_and_changes_nothing(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $reply = $ticket->post('admin', 'اصل', [], self::ADMIN);

        $this->tap($t, "tedit:{$reply->id}", self::ADMIN);
        $this->cancelWizard($t, self::ADMIN);

        $this->assertStringContainsString("🎫 تیکت #{$ticket->id}", $this->everything());
        $this->assertSame('اصل', $reply->fresh()->body);
        $this->assertNull($reply->fresh()->edited_at);
    }

    public function test_the_admins_thread_marks_an_edited_message(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'پیام');
        $m->update(['edited_at' => now()]);

        $this->tap($t, "aticket:{$ticket->id}", self::ADMIN);

        $this->assertStringContainsString('ویرایش شد', $this->screenText());
    }
}
