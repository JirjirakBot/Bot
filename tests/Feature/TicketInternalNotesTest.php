<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Internal notes — what one admin leaves for the next, on the ticket, and never for the customer.
 *
 * A note is `sender = admin` with `is_internal`, so every customer path that reads admin messages is
 * a path that could leak one. These pin each of them: the mini-app thread, its unread badges, a
 * reaction by id, and the bot's own thread — and that writing a note sends the customer nothing and
 * does not count as an answer.
 */
class TicketInternalNotesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const TOKEN = '123456:TEST_TOKEN';

    /** Full admin. */
    private const OWNER = 801;

    /** Scoped to tickets only. */
    private const AGENT = 802;

    private const CUSTOMER = 8090;

    private const SECRET = 'این مشتری دو بار رسید جعلی فرستاده';

    private function tenant(string $slug = 'shop'): Tenant
    {
        $t = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [self::OWNER, self::AGENT], 'admin_scopes' => [(string) self::AGENT => ['tickets']]],
        ]);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::AGENT, 'first_name' => 'Reza']);

        return $t;
    }

    private function customer(Tenant $t, int $tid = self::CUSTOMER): BotUser
    {
        return BotUser::create(['tenant_id' => $t->id, 'telegram_id' => $tid, 'first_name' => 'Ali']);
    }

    private function ticketWithNote(Tenant $t, BotUser $u): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'وصل نمی‌شود',
            'status' => 'open', 'last_message_at' => now()->subHours(5),
        ]);
        $ticket->post('user', 'وصل نمی‌شود');
        $ticket->update(['last_message_at' => now()->subHours(5)]);
        $ticket->note(self::AGENT, self::SECRET);

        return $ticket->fresh();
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

    private function hit(Tenant $t, BotUser $u, string $path, array $body = [])
    {
        return $this->postJson("/app/{$t->slug}/api/{$path}", array_merge(['initData' => $this->initData($u)], $body));
    }

    // ── never the customer's ─────────────────────────────────────────

    public function test_the_mini_app_thread_never_contains_a_note(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticketWithNote($t, $u);

        $res = $this->hit($t, $u, 'ticket', ['id' => $ticket->id])->assertOk();

        $this->assertCount(1, $res->json('messages'), 'the note was sent to the customer');
        $this->assertStringNotContainsString(self::SECRET, json_encode($res->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_note_is_never_an_unread_reply_on_any_badge(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $this->ticketWithNote($t, $u);

        $this->hit($t, $u, 'tickets')->assertOk()->assertJsonPath('tickets.0.unread', 0);
        $this->hit($t, $u, 'me')->assertOk()->assertJsonPath('unread', 0);
    }

    /**
     * The bot's main menu counts tickets with an unread reply on «🆘 پشتیبانی (۱)». A note is `sender =
     * admin` with no read_at — and markReadBy() never marks one, so a note there was a badge the
     * customer could not clear, telling them the staff had written something about them.
     */
    public function test_a_note_does_not_light_the_support_badge_on_the_bot_menu(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticketWithNote($t, $u);
        $start = [['offset' => 0, 'length' => 6, 'type' => 'bot_command']];

        $this->say($t, '/start', self::CUSTOMER, $start);
        $this->assertStringNotContainsString('پشتیبانی (', json_encode($this->calls, JSON_UNESCAPED_UNICODE), 'the note lit the badge');

        // …while a real reply still does: the badge itself is not what went missing.
        $ticket->post('admin', 'بررسی کردیم', [], self::OWNER);
        $this->say($t, '/start', self::CUSTOMER, $start);
        $this->assertStringContainsString('پشتیبانی (۱)', json_encode($this->calls, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_note_cannot_be_reacted_to_by_guessing_its_id(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticketWithNote($t, $u);
        $note = TicketMessage::where('ticket_id', $ticket->id)->where('is_internal', true)->firstOrFail();

        $this->hit($t, $u, 'ticketReact', ['message' => $note->id, 'emoji' => '👍'])->assertNotFound();
        $this->assertNull($note->fresh()->reaction);
    }

    public function test_the_customers_bot_thread_hides_the_note_and_the_admins_shows_it(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticketWithNote($t, $u);

        $this->tap($t, "uticket:{$ticket->id}", self::CUSTOMER);
        $this->assertStringNotContainsString(self::SECRET, $this->everything());

        $this->tap($t, "aticket:{$ticket->id}", self::OWNER);
        $this->assertStringContainsString(self::SECRET, $this->screenText());
        $this->assertStringContainsString('📝 یادداشت داخلی — Reza', $this->screenText(), 'a note must say it is one, and whose');
    }

    // ── writing one ─────────────────────────────────────────────────

    public function test_an_admin_adds_a_note_through_the_wizard_and_the_customer_is_sent_nothing(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 's',
            'status' => 'open', 'last_message_at' => now()->subHours(3),
        ]);
        $ticket->post('user', 'سلام');
        $ticket->update(['last_message_at' => $waiting = now()->subHours(3)->startOfSecond()]);

        $this->tap($t, "aticket:{$ticket->id}", self::AGENT);
        $this->assertContains("tnotes:{$ticket->id}:0", $this->callbacks());
        $this->tap($t, "tnotes:{$ticket->id}:0", self::AGENT);
        $this->assertContains("tnoteadd:{$ticket->id}", $this->callbacks(), 'the list has no ➕');
        $this->tap($t, "tnoteadd:{$ticket->id}", self::AGENT);
        $this->say($t, 'سرویسش را دستی جابه‌جا کردم', self::AGENT);

        $note = TicketMessage::where('ticket_id', $ticket->id)->where('is_internal', true)->firstOrFail();
        $this->assertSame('سرویسش را دستی جابه‌جا کردم', $note->body);
        $this->assertSame(self::AGENT, $note->author_id);
        foreach ($this->calls as $call) {
            $this->assertNotSame((string) self::CUSTOMER, (string) ($call['params']['chat_id'] ?? ''), 'the customer was sent the note');
        }

        // Not an answer: the customer is still waiting, since the same moment.
        $ticket->refresh();
        $this->assertSame('open', $ticket->status);
        $this->assertSame($waiting->toDateTimeString(), $ticket->last_message_at->toDateTimeString());
    }

    public function test_cancelling_the_note_returns_to_the_ticket(): void
    {
        $t = $this->tenant();
        $ticket = $this->ticketWithNote($t, $this->customer($t));

        $this->tap($t, "tnoteadd:{$ticket->id}", self::OWNER);
        $this->cancelWizard($t, self::OWNER);

        $this->assertStringContainsString("🎫 تیکت #{$ticket->id}", $this->everything());
        $this->assertSame(1, TicketMessage::where('is_internal', true)->count());
    }

    // ── changing one ────────────────────────────────────────────────

    public function test_the_author_edits_their_note(): void
    {
        $t = $this->tenant();
        $ticket = $this->ticketWithNote($t, $this->customer($t));
        $note = TicketMessage::where('is_internal', true)->firstOrFail();

        $this->tap($t, "tnoteedit:{$note->id}", self::AGENT);
        $this->say($t, 'متن اصلاح‌شده', self::AGENT);

        $this->assertSame('متن اصلاح‌شده', $note->fresh()->body);
    }

    public function test_a_scoped_colleague_cannot_rewrite_or_delete_someone_elses_note_but_a_full_admin_can(): void
    {
        $t = $this->tenant();
        $ticket = $this->ticketWithNote($t, $this->customer($t));
        $note = TicketMessage::where('is_internal', true)->firstOrFail();
        // A note by the OWNER; the agent (tickets scope only) is the colleague.
        $note->update(['author_id' => self::OWNER]);

        $this->tap($t, "tnote:{$note->id}", self::AGENT);
        $this->assertNotContains("tnoteedit:{$note->id}", $this->callbacks());
        $this->tap($t, "tnotedelok:{$note->id}", self::AGENT);
        $this->assertNotNull($note->fresh(), 'a colleague deleted a note that was not theirs');

        $note->update(['author_id' => self::AGENT]);
        $this->tap($t, "tnotedelask:{$note->id}", self::OWNER);
        $this->assertContains("tnotedelok:{$note->id}", $this->callbacks(), 'delete must ask first');
        $this->tap($t, "tnotedelok:{$note->id}", self::OWNER);
        $this->assertNull($note->fresh());
    }

    public function test_another_shops_note_cannot_be_opened_by_id(): void
    {
        $t = $this->tenant();
        $other = $this->tenant('other');
        $this->ticketWithNote($other, $this->customer($other, 9999));
        $foreign = TicketMessage::where('is_internal', true)->firstOrFail();

        $this->tap($t, "tnote:{$foreign->id}", self::OWNER);

        $this->assertStringNotContainsString(self::SECRET, $this->everything());
        $this->assertStringContainsString('پیدا نشد', $this->alerts());
    }

    public function test_a_customer_message_id_is_not_a_note(): void
    {
        $t = $this->tenant();
        $ticket = $this->ticketWithNote($t, $this->customer($t));
        $customerMessage = TicketMessage::where('ticket_id', $ticket->id)->where('sender', 'user')->firstOrFail();

        $this->tap($t, "tnotedelok:{$customerMessage->id}", self::OWNER);

        $this->assertNotNull($customerMessage->fresh(), 'the note delete removed a customer message');
    }
}
