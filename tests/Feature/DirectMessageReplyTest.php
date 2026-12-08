<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\DirectMessage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\ReviewKeyboard;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * «🎫 پاسخ / تیکت» under an admin's private message, and «👤 مشتری» on a receipt under review.
 *
 * A DM from support used to be a dead end: the customer could read it and nothing else. Now they can
 * answer it, and the answer is a ticket in the bot that sent it — the shop's, or the reseller's —
 * that starts with the admin's own words.
 */
class DirectMessageReplyTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9001;

    private const CUSTOMER = 5001;

    private const OTHER = 5002;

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

    private function shop(array $switches = [], string $type = 'seller', array $extra = []): Tenant
    {
        $t = Tenant::create(array_merge([
            'slug' => 'dm-'.uniqid(), 'name' => 'Shop', 'type' => $type, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DM'.uniqid(), 'bot_username' => 'dmbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ], $extra));
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $t;
    }

    private function customer(Tenant $t, int $tid = self::CUSTOMER, array $meta = []): BotUser
    {
        return BotUser::create(['tenant_id' => $t->id, 'telegram_id' => $tid, 'first_name' => 'Sara', 'meta' => $meta]);
    }

    /** The admin sends a DM from the customer's card: «✉️ ارسال پیام» → text. */
    private function adminSends(Tenant $t, BotUser $u, string $text): void
    {
        $this->tap($t, "ausmsg:{$u->id}", self::ADMIN);
        $this->say($t, $text, self::ADMIN);
    }

    /** @return array<string, mixed>|null the message delivered to the customer */
    private function deliveredTo(int $chat): ?array
    {
        foreach ($this->calls as $c) {
            if ($c['method'] === 'sendMessage' && (string) ($c['params']['chat_id'] ?? '') === (string) $chat) {
                return $c['params'];
            }
        }

        return null;
    }

    /** Header + button on top of a near-4096 text was refused by Telegram after the admin typed it all. */
    public function test_an_overlong_private_message_is_asked_again_not_lost(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);

        $this->adminSends($t, $u, str_repeat('ا', 3600));

        $this->assertNull($this->deliveredTo(self::CUSTOMER), 'nothing half-sent to the customer');
        $this->assertSame("ausmsg:{$u->id}", BotUser::where('tenant_id', $t->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'the step stays open for a shorter text');
    }

    // ── the button ───────────────────────────────────────────────────

    public function test_the_dm_carries_a_reply_button_that_opens_a_ticket_quoting_it(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);

        $this->adminSends($t, $u, 'سرویس شما تا فردا تمدید شد.');

        $dm = DirectMessage::firstOrFail();
        $this->assertSame($u->id, (int) $dm->bot_user_id);
        $this->assertSame(self::ADMIN, $dm->author_id);
        $sent = $this->deliveredTo(self::CUSTOMER);
        $this->assertNotNull($sent, 'the DM was not delivered');
        $this->assertContains("dmreply:{$dm->id}", $this->callbacks($sent));
        $this->assertSame('🎫 پاسخ / تیکت', $this->buttonLabelFor("dmreply:{$dm->id}") ?? collect($this->buttons($sent))->firstWhere('callback_data', "dmreply:{$dm->id}")['text']);

        // The customer taps it: a prompt arrives BELOW, the admin's message is not edited away.
        $this->tap($t, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->assertNotContains('editMessageText', array_column($this->calls, 'method'), 'the admin\'s message was overwritten');
        $this->assertArmed($u, "dmreply:{$dm->id}");

        $this->say($t, 'ممنون، ولی هنوز وصل نمی‌شود', self::CUSTOMER);

        $ticket = Ticket::where('bot_user_id', $u->id)->firstOrFail();
        $this->assertSame($t->id, (int) $ticket->tenant_id);
        $thread = $ticket->messages()->get();
        $this->assertCount(2, $thread);
        $this->assertSame(['admin', 'user'], $thread->pluck('sender')->all());
        $this->assertSame('سرویس شما تا فردا تمدید شد.', $thread[0]->body, 'the ticket does not quote the DM');
        $this->assertSame(self::ADMIN, $thread[0]->author_id);
        $this->assertNotNull($thread[0]->read_at, 'the DM was already read in the customer\'s chat');
        $this->assertSame('ممنون، ولی هنوز وصل نمی‌شود', $thread[1]->body);
        $this->assertSame('open', $ticket->status);
        $this->assertSame($ticket->id, $dm->fresh()->ticket_id);
        $this->assertSame($dm->id, $ticket->meta['direct_message_id']);

        // The staff alert says what it answers.
        $raw = urldecode($this->staffRaw());
        $this->assertStringContainsString('در پاسخ به پیام مستقیم', $raw);
        $this->assertStringContainsString('سرویس شما تا فردا تمدید شد', $raw);

        // A second tap continues that ticket rather than opening another.
        $this->tap($t, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->assertArmed($u, "utreply:{$ticket->id}");
        $this->say($t, 'یک نکتهٔ دیگر', self::CUSTOMER);
        $this->assertSame(1, Ticket::count());
        $this->assertSame(3, $ticket->messages()->count());
    }

    public function test_a_voice_note_can_answer_the_dm(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);
        $this->adminSends($t, $u, 'لطفاً توضیح دهید.');
        $dm = DirectMessage::firstOrFail();

        $this->tap($t, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->dispatchUpdate($t, ['message' => [
            'message_id' => 77, 'date' => time(),
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'S'],
            'voice' => ['file_id' => 'VOICE-DM', 'file_unique_id' => 'v', 'duration' => 3, 'mime_type' => 'audio/ogg', 'file_size' => 900],
        ]]);

        $ticket = Ticket::firstOrFail();
        $this->assertSame('VOICE-DM', $ticket->messages()->get()->last()->attachment_file_id);
        $this->assertStringStartsWith('↩️ 🎤 پیام صوتی', $ticket->subject);
    }

    public function test_cancel_on_the_dm_answer_returns_to_support(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);
        $this->adminSends($t, $u, 'سلام');
        $dm = DirectMessage::firstOrFail();

        $this->tap($t, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->cancelWizard($t, self::CUSTOMER);

        $this->assertNoWizard($u);
        $this->assertSame(0, Ticket::count());
        $this->assertContains('ticketnew', $this->callbacks(), 'cancel did not land on the support screen');
    }

    public function test_no_button_when_the_shop_has_tickets_switched_off(): void
    {
        $t = $this->shop(['support_tickets' => false]);
        $u = $this->customer($t);

        $this->adminSends($t, $u, 'اطلاعیه');

        $sent = $this->deliveredTo(self::CUSTOMER);
        $this->assertNotNull($sent);
        $this->assertSame([], $this->callbacks($sent), 'a reply button into a switched-off queue');
        $this->assertSame(0, DirectMessage::count());
    }

    public function test_a_button_from_before_the_switch_went_off_is_refused(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);
        $this->adminSends($t, $u, 'سلام');
        $dm = DirectMessage::firstOrFail();
        $t->update(['switches' => ['support_tickets' => false]]);

        $this->tap($t, "dmreply:{$dm->id}", self::CUSTOMER);

        $this->assertStringContainsString('غیرفعال', $this->alerts());
        $this->assertArmed($u, null);
    }

    // ── ownership ────────────────────────────────────────────────────

    public function test_another_customer_cannot_answer_someone_elses_dm(): void
    {
        $t = $this->shop();
        $u = $this->customer($t);
        $other = $this->customer($t, self::OTHER);
        $this->adminSends($t, $u, 'CONFIDENTIAL-DM');
        $dm = DirectMessage::firstOrFail();

        $this->tap($t, "dmreply:{$dm->id}", self::OTHER);

        $this->assertStringContainsString('پیدا نشد', $this->alerts());
        $this->assertArmed($other, null);
        $this->assertStringNotContainsString('CONFIDENTIAL-DM', $this->everything());

        // …nor through a step armed by hand.
        $other->update(['meta' => ['awaiting' => "dmreply:{$dm->id}"]]);
        $this->say($t, 'hijack', self::OTHER);
        $this->assertSame(0, Ticket::count());
        $this->assertNull($dm->fresh()->ticket_id);
    }

    public function test_a_dm_of_another_shop_cannot_be_answered_by_id(): void
    {
        $a = $this->shop();
        $b = $this->shop();
        $ua = $this->customer($a);
        $this->customer($b);   // the same Telegram person, as a customer of shop B
        $this->adminSends($a, $ua, 'A-ONLY');
        $dm = DirectMessage::firstOrFail();

        $this->tap($b, "dmreply:{$dm->id}", self::CUSTOMER);

        $this->assertStringContainsString('پیدا نشد', $this->alerts());
        $this->assertSame(0, Ticket::count());
    }

    public function test_a_resellers_dm_is_answered_into_the_resellers_own_queue(): void
    {
        $parent = $this->shop();
        $resUser = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 7001, 'first_name' => 'Res', 'role' => 'reseller']);
        $reseller = Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $resUser->id, 'status' => 'active', 'discount_percent' => 10, 'credit' => 0, 'max_bots' => 1]);
        $sub = Tenant::create([
            'slug' => 'dm-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:SUB', 'bot_username' => 'subbot', 'branding' => ['name' => 'Sub', 'admin_ids' => [7001]],
        ]);
        $reseller->update(['tenant_id' => $sub->id]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7001, 'first_name' => 'Res']);
        $u = $this->customer($sub);

        $this->tap($sub, "rcumsg:{$u->id}", 7001);
        $this->say($sub, 'از طرف نماینده', 7001);

        $dm = DirectMessage::firstOrFail();
        $this->assertSame($sub->id, (int) $dm->tenant_id);
        $this->assertContains("dmreply:{$dm->id}", $this->callbacks($this->deliveredTo(self::CUSTOMER)));

        $this->tap($sub, "dmreply:{$dm->id}", self::CUSTOMER);
        $this->say($sub, 'جواب مشتری نماینده', self::CUSTOMER);

        $ticket = Ticket::firstOrFail();
        $this->assertSame($sub->id, (int) $ticket->tenant_id, 'the answer went to the parent shop\'s queue');
    }

    // ── «👤 مشتری» on a receipt ──────────────────────────────────────

    /** @return array{0: Tenant, 1: BotUser, 2: Payment} */
    private function receipt(string $type = 'seller'): array
    {
        $t = $this->shop([], $type);
        $u = $this->customer($t);
        $order = Order::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => []]);
        $payment = Payment::create(['tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => []]);

        return [$t, $u, $payment];
    }

    /** @return list<string> */
    private static function callbackData(InlineKeyboardMarkup $kb): array
    {
        $out = [];
        foreach ($kb->inline_keyboard as $row) {
            foreach ($row as $button) {
                if ($button->callback_data !== null) {
                    $out[] = $button->callback_data;
                }
            }
        }

        return $out;
    }

    public function test_the_review_card_has_a_customer_button_before_and_after_the_decision(): void
    {
        [$t, $u, $payment] = $this->receipt();

        $before = self::callbackData(ReviewKeyboard::of($payment));
        $this->assertContains("notice:auser:{$u->id}", $before);
        $this->assertContains("approve:{$payment->id}", $before);

        // Decided by a tap: the decision buttons go, the customer row stays.
        $this->tap($t, "prej:{$payment->id}:amount", self::ADMIN);
        $edit = collect($this->calls)->first(fn ($c) => in_array($c['method'], ['editMessageCaption', 'editMessageText'], true));
        $this->assertNotNull($edit);
        $after = $this->callbacks($edit['params']);
        $this->assertSame(["notice:auser:{$u->id}"], $after, 'the settled receipt lost «👤 مشتری» or kept a decision button');

        $this->assertSame(["notice:auser:{$u->id}"], self::callbackData(ReviewKeyboard::settled($payment->fresh())));
    }

    public function test_the_customer_button_opens_that_customer_for_an_admin_and_nobody_else(): void
    {
        [$t, $u] = $this->receipt();

        $this->tap($t, "auser:{$u->id}", self::ADMIN);
        $this->assertStringContainsString('Sara', $this->everything());

        $this->customer($t, self::OTHER);
        $this->tap($t, "auser:{$u->id}", self::OTHER);
        $this->assertStringNotContainsString((string) self::CUSTOMER, $this->everything(), 'a customer opened another customer\'s card');

        // Another shop's admin, naming this shop's customer id, finds nothing.
        $b = $this->shop();
        $this->tap($b, "auser:{$u->id}", self::ADMIN);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());
    }

    public function test_inside_a_reseller_bot_the_customer_button_opens_the_resellers_view(): void
    {
        [, $u, $payment] = $this->receipt('reseller');

        $this->assertContains("notice:rcuu:{$u->id}", self::callbackData(ReviewKeyboard::of($payment)));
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
}
