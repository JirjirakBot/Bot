<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «این را کی جواب می‌دهد؟» — the question a shop with two support people asks every day.
 *
 * `tickets.assigned_to` existed since the table did and had zero references anywhere; the screen that
 * finally reads and writes it shipped with no test of its own, so every rule below was a comment and
 * nothing more. The rules are what make an advisory field usable:
 *
 *   • it is ADVISORY — anybody can still reply, reassign and close, because a queue where the wrong
 *     person cannot answer at 2am is worse than one where two might;
 *   • the picker offers only admins who hold the `tickets` scope, because a name on a card that
 *     belongs to the accountant is a ticket nobody is actually working;
 *   • the id in the callback is never trusted — that data sits in a message for as long as the chat
 *     exists, and an admin removed since must not be assignable through it;
 *   • the assignee is TOLD, because an assignment they do not hear about is a name on a screen they
 *     were not looking at.
 */
class TicketAssignmentTest extends TestCase
{
    use RefreshDatabase;

    /** Full admin — every scope, because nothing is recorded for them. */
    private const OWNER = 501;

    /** Scoped to `tickets`: a support agent. */
    private const AGENT = 502;

    /** Scoped to `finance`: an admin who cannot work a ticket. */
    private const BOOKKEEPER = 503;

    private const CUSTOMER = 5099;

    private function shop(array $scopes = []): Tenant
    {
        $branding = [
            'name' => 'Shop',
            'admin_ids' => [self::OWNER, self::AGENT, self::BOOKKEEPER],
            'admin_scopes' => $scopes === [] ? [
                (string) self::AGENT => ['tickets'],
                (string) self::BOOKKEEPER => ['finance'],
            ] : $scopes,
        ];

        $tenant = Tenant::create([
            'slug' => 'assign', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:AS', 'bot_username' => 'asbot',
            'branding' => $branding,
        ]);

        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner', 'username' => 'owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::AGENT, 'first_name' => 'Reza', 'username' => 'reza']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BOOKKEEPER, 'first_name' => 'Bookkeeper']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function ticket(Tenant $tenant, array $attrs = []): Ticket
    {
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        $ticket = Ticket::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => 'اینترنتم قطع شده', 'status' => 'open', 'last_message_at' => now(),
        ], $attrs));
        // A thread with something in it, then the asked-for status: post() re-opens a ticket by
        // design, so a closed fixture has to be closed after its first message, not before.
        $ticket->post('user', 'اینترنتم قطع شده');
        $ticket->update(['status' => $attrs['status'] ?? 'open']);

        return $ticket->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the picker ──────────────────────────────────────────────────────

    public function test_the_picker_offers_myself_and_every_admin_who_can_work_a_ticket(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassign:{$ticket->id}");

        $this->assertStringContainsString('tassignto:'.$ticket->id.':'.self::OWNER, $body, '«خودم» is always offered');
        $this->assertStringContainsString('tassignto:'.$ticket->id.':'.self::AGENT, $body);
        $this->assertStringContainsString('بدون مسئول', $body, 'it says who has it now');
    }

    /**
     * An admin scoped to the accounting screens is not a support person.
     *
     * Offering them would produce a name on a card and a notification nobody can act on — the
     * assignee cannot even open the ticket they were handed.
     */
    public function test_an_admin_without_the_tickets_scope_is_never_offered(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassign:{$ticket->id}");

        $this->assertStringNotContainsString('tassignto:'.$ticket->id.':'.self::BOOKKEEPER, $body);
    }

    public function test_the_picker_names_people_rather_than_telegram_ids(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassign:{$ticket->id}");

        $this->assertStringContainsString('Reza', $body);
        $this->assertStringContainsString('@reza', $body);
    }

    public function test_the_current_assignee_is_ticked_and_can_be_cleared(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['assigned_to' => self::AGENT]);

        $body = $this->tap($tenant, "tassign:{$ticket->id}");

        $this->assertStringContainsString('✅', $body, 'the person who holds it is marked');
        $this->assertStringContainsString('tassignto:'.$ticket->id.':0', $body, '«بدون مسئول» appears only when there is one');
    }

    public function test_an_unassigned_ticket_offers_no_way_to_unassign_it(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $this->assertStringNotContainsString(
            'tassignto:'.$ticket->id.':0',
            $this->tap($tenant, "tassign:{$ticket->id}"),
        );
    }

    // ── assigning ───────────────────────────────────────────────────────

    public function test_assigning_stores_the_telegram_id_and_says_so_on_the_card(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to);
        // assign() redraws the card, so the new owner is stated without another tap.
        $this->assertStringContainsString('مسئول', $body);
        $this->assertStringContainsString('Reza', $body);
    }

    public function test_taking_a_ticket_myself_says_you_rather_than_my_own_name(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassignto:{$ticket->id}:".self::OWNER);

        $this->assertSame(self::OWNER, (int) $ticket->fresh()->assigned_to);
        $this->assertStringContainsString('🙋 مسئول: شما', $body);
    }

    public function test_reassigning_replaces_the_owner_rather_than_adding_one(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['assigned_to' => self::OWNER]);

        $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to);
    }

    public function test_clearing_the_assignment_writes_null_not_zero(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['assigned_to' => self::AGENT]);

        $this->tap($tenant, "tassignto:{$ticket->id}:0");

        $this->assertNull($ticket->fresh()->assigned_to, 'zero is «nobody», and nobody is null');
    }

    /**
     * The whole reason the id is re-checked in assign() rather than trusted from the picker.
     *
     * The picker was drawn while that person was staff. The button is still on the operator's phone
     * after they are removed, and a ticket assigned to somebody who can no longer open it is a
     * ticket that looks handled and is not.
     */
    public function test_an_admin_removed_since_the_picker_was_drawn_cannot_be_assigned(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $tenant->update(['branding' => array_merge($tenant->branding, [
            'admin_ids' => [self::OWNER, self::BOOKKEEPER],
        ])]);

        $body = $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $this->assertNull($ticket->fresh()->assigned_to);
        $this->assertStringContainsString('دسترسی ندارد', $body);
    }

    public function test_an_admin_who_lost_only_the_tickets_scope_cannot_be_assigned_either(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $tenant->update(['branding' => array_merge($tenant->branding, [
            'admin_scopes' => [
                (string) self::AGENT => ['finance'],
                (string) self::BOOKKEEPER => ['finance'],
            ],
        ])]);

        $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $this->assertNull($ticket->fresh()->assigned_to);
    }

    // ── who is told ─────────────────────────────────────────────────────

    public function test_the_assignee_is_told_which_ticket_they_were_handed(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $this->assertStringContainsString('واگذار شد', $body);
        $this->assertStringContainsString('"chat_id":'.self::AGENT, $body, 'the message reaches the assignee');
        $this->assertStringContainsString('#'.$ticket->id, $body);
    }

    public function test_taking_a_ticket_myself_sends_me_no_notification(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $body = $this->tap($tenant, "tassignto:{$ticket->id}:".self::OWNER);

        $this->assertStringNotContainsString('یک تیکت به شما واگذار شد', $body, 'you just tapped the button');
    }

    public function test_the_assignment_is_recorded_against_the_admin_who_made_it(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT);

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'ticket.assigned')->latest('id')->first();
        $this->assertNotNull($log, 'who handed the ticket to whom has to survive the screen');
        $this->assertSame(self::OWNER, (int) $log->actor_id);
        $this->assertSame(self::AGENT, (int) ($log->changes['assigned_to'] ?? 0));
    }

    // ── the queue reads it back ─────────────────────────────────────────

    public function test_the_queue_marks_my_tickets_apart_from_somebody_elses(): void
    {
        $tenant = $this->shop();
        $mine = $this->ticket($tenant, ['assigned_to' => self::OWNER, 'subject' => 'mine-here']);
        $theirs = $this->ticket($tenant, ['assigned_to' => self::AGENT, 'subject' => 'theirs-here']);
        $free = $this->ticket($tenant, ['subject' => 'nobody-here']);

        $body = $this->tap($tenant, 'admin:tickets');

        $this->assertMatchesRegularExpression('/#'.$mine->id.' 🙋/u', $body);
        $this->assertMatchesRegularExpression('/#'.$theirs->id.' 👤/u', $body);
        // No mark at all is «nobody has picked it up», which is the row to take.
        $this->assertMatchesRegularExpression('/#'.$free->id.' —/u', $body);
    }

    public function test_the_queue_explains_what_the_marks_mean(): void
    {
        $tenant = $this->shop();
        $this->ticket($tenant);

        $body = $this->tap($tenant, 'admin:tickets');

        $this->assertStringContainsString('🙋 مسئولش شمایید', $body);
        $this->assertStringContainsString('هنوز کسی برنداشته', $body);
    }

    // ── advisory, not a lock ────────────────────────────────────────────

    /**
     * Any admin may still reply to a ticket held by somebody else.
     *
     * This is the property that makes the field safe to ship: the queue SAYS who has it, and stops
     * there. A hard lock would mean the one agent online at 2am cannot answer.
     */
    public function test_another_admin_can_still_reply_to_a_ticket_assigned_to_someone_else(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['assigned_to' => self::OWNER]);

        $body = $this->tap($tenant, "treply:{$ticket->id}", from: self::AGENT);

        $this->assertStringContainsString('پاسخ خود را برای تیکت', $body);
        $agent = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::AGENT)->first();
        $this->assertSame("treply:{$ticket->id}", $agent->fresh()->meta['awaiting'] ?? null);
    }

    public function test_another_admin_can_still_close_a_ticket_assigned_to_someone_else(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['assigned_to' => self::OWNER]);

        $this->tap($tenant, "tclose:{$ticket->id}", from: self::AGENT);

        $this->assertSame('closed', $ticket->fresh()->status);
    }

    public function test_a_closed_ticket_offers_neither_assignment_nor_closing(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, ['status' => 'closed']);

        $body = $this->tap($tenant, "aticket:{$ticket->id}");

        $this->assertStringNotContainsString("tassign:{$ticket->id}", $body);
        $this->assertStringNotContainsString("tclose:{$ticket->id}", $body);
    }

    // ── nobody else gets near it ────────────────────────────────────────

    public function test_a_customer_cannot_open_the_picker_or_assign_anything(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $this->tap($tenant, "tassignto:{$ticket->id}:".self::CUSTOMER, from: self::CUSTOMER);
        $this->assertNull($ticket->fresh()->assigned_to);

        $this->assertStringNotContainsString(
            'مسئول تیکت',
            $this->tap($tenant, "tassign:{$ticket->id}", from: self::CUSTOMER),
        );
    }

    public function test_an_admin_without_the_tickets_scope_cannot_assign(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant);

        $this->tap($tenant, "tassignto:{$ticket->id}:".self::AGENT, from: self::BOOKKEEPER);

        $this->assertNull($ticket->fresh()->assigned_to);
    }

    public function test_a_ticket_from_another_shop_cannot_be_assigned(): void
    {
        $tenant = $this->shop();
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OT', 'bot_username' => 'otbot',
            'branding' => ['name' => 'Other', 'admin_ids' => [self::OWNER]],
        ]);
        $stranger = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 6001, 'first_name' => 'X']);
        $foreign = Ticket::create([
            'tenant_id' => $other->id, 'bot_user_id' => $stranger->id,
            'subject' => 'not yours', 'status' => 'open', 'last_message_at' => now(),
        ]);

        $body = $this->tap($tenant, "tassignto:{$foreign->id}:".self::AGENT);

        $this->assertNull($foreign->fresh()->assigned_to);
        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_deleted_ticket_says_so_instead_of_failing_silently(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, 'tassign:999999'));
        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, 'tassignto:999999:'.self::AGENT));
    }
}
