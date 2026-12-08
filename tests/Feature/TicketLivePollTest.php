<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The open ticket thread is live: `ticketPoll` answers «what is new since message N, and what changed
 * since my last poll» — and nothing else, so an open thread costs the same whether it holds three
 * messages or three hundred.
 */
class TicketLivePollTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const TOKEN = '123456:TEST_TOKEN';

    private const ADMIN = 601;

    private function tenant(string $slug = 'shop'): Tenant
    {
        $t = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $slug === 'shop' ? self::TOKEN : '999:OTHER', 'bot_username' => $slug.'bot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $t;
    }

    private function customer(Tenant $t, int $tid = 6090): BotUser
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

    private function poll(Tenant $t, BotUser $u, Ticket $ticket, int $after, int $since = 0)
    {
        return $this->postJson("/app/{$t->slug}/api/ticketPoll", [
            'initData' => $this->initData($u), 'id' => $ticket->id, 'after_id' => $after, 'since' => $since,
        ]);
    }

    public function test_only_messages_after_the_last_one_held_come_back(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $first = $ticket->post('user', 'یک');
        $ticket->post('admin', 'دو', [], self::ADMIN);
        $ticket->post('user', 'سه');

        $res = $this->poll($t, $u, $ticket, $first->id)->assertOk();

        $this->assertSame(['دو', 'سه'], array_column($res->json('messages'), 'body'));
        $this->assertSame([], $this->poll($t, $u, $ticket, $ticket->messages()->max('id'))->json('messages'), 'a caught-up thread got messages again');
    }

    public function test_an_internal_note_never_arrives_through_the_poll(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $first = $ticket->post('user', 'سلام');
        $ticket->note(self::ADMIN, 'یادداشت محرمانه');

        $res = $this->poll($t, $u, $ticket, $first->id, now()->timestamp - 60)->assertOk();

        $this->assertStringNotContainsString('یادداشت محرمانه', json_encode($res->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_message_that_changed_since_the_last_poll_is_sent_again(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $mine = $ticket->post('user', 'سؤال');
        $reply = $ticket->post('admin', 'جواب', [], self::ADMIN);
        // The cursor overlaps the previous second by design, so the thread is written well before it.
        $this->travel(5)->seconds();

        $since = $this->postJson("/app/{$t->slug}/api/ticket", ['initData' => $this->initData($u), 'id' => $ticket->id])->json('since');
        $this->travel(5)->seconds();
        $reply->update(['body' => 'جواب اصلاح‌شده', 'edited_at' => now()]);

        $res = $this->poll($t, $u, $ticket, $reply->id, (int) $since)->assertOk();

        $this->assertSame([], $res->json('messages'));
        $this->assertContains('جواب اصلاح‌شده', array_column($res->json('changed'), 'body'));
        $this->assertNotContains($mine->id, array_column($res->json('changed'), 'id'), 'an untouched message was re-sent');
    }

    /**
     * The cursor is a Unix timestamp and `updated_at` is wall-clock in the app's zone (Asia/Tehran):
     * compared without moving the cursor into that zone it reads 3.5 hours early, and every poll
     * would resend the whole thread as «changed».
     */
    public function test_the_change_cursor_is_compared_in_the_apps_timezone(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'پیام');

        $res = $this->poll($t, $u, $ticket, $m->id, now()->timestamp + 3600)->assertOk();

        $this->assertSame([], $res->json('changed'), 'a cursor an hour in the FUTURE still matched — the zone is wrong');
    }

    /**
     * The cursor steps back a second because `updated_at` has one-second resolution. Pinned with the
     * clock frozen: an edit in the SAME second as the poll that handed out the cursor, landing just
     * after it, still arrives on the next poll.
     */
    public function test_an_edit_in_the_same_second_as_the_poll_is_not_lost(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $ticket->post('user', 'سؤال');
        $reply = $ticket->post('admin', 'جواب', [], self::ADMIN);
        $this->travel(10)->seconds();
        $this->freezeTime();

        $since = (int) $this->poll($t, $u, $ticket, $reply->id, now()->timestamp - 5)->assertOk()->json('since');
        $reply->update(['body' => 'جواب اصلاح‌شده', 'edited_at' => now()]);

        $this->travel(1)->seconds();
        $res = $this->poll($t, $u, $ticket, $reply->id, $since)->assertOk();

        $this->assertContains('جواب اصلاح‌شده', array_column($res->json('changed'), 'body'), 'an edit in the poll\'s own second fell between two polls');
    }

    /**
     * The admin opening the ticket turns every customer message's tick double in one statement — the
     * customer's poll then sees them all as changed. With more than a batch of them, the batch must be
     * the NEWEST: those are the bubbles on screen, and the cursor moves past the rest either way.
     */
    public function test_a_burst_of_changes_larger_than_a_batch_keeps_the_newest(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        for ($i = 0; $i < 105; $i++) {
            $ticket->post('user', "پیام {$i}");
        }
        $last = (int) $ticket->messages()->max('id');
        $this->travel(10)->seconds();
        $since = now()->timestamp - 1;

        $this->tap($t, "aticket:{$ticket->id}", self::ADMIN);

        $changed = $this->poll($t, $u, $ticket, $last, $since)->assertOk()->json('changed');
        $this->assertContains($last, array_column($changed, 'id'), 'the newest message\'s ✓✓ was dropped from the batch');
        $this->assertTrue(collect($changed)->firstWhere('id', $last)['read']);
    }

    public function test_a_reply_seen_through_the_poll_is_marked_read(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $first = $ticket->post('user', 'سلام');
        $reply = $ticket->post('admin', 'سلام، بفرمایید', [], self::ADMIN);

        $this->poll($t, $u, $ticket, $first->id)->assertOk()->assertJsonPath('unread', 0);

        $this->assertNotNull($reply->fresh()->read_at, 'the operator\'s tick never turns double');
    }

    public function test_support_is_shown_typing_while_an_admin_has_the_reply_box_open(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سلام');

        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', false);

        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', true);

        $this->say($t, 'در خدمتم', self::ADMIN);
        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', false)
            ->assertJsonPath('messages.0.body', 'در خدمتم');
    }

    /** ❌ لغو is an answer too: the customer stops being told support is writing, now. */
    public function test_cancelling_the_reply_clears_the_indicator_at_once(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سلام');
        $other = $this->ticket($t, $this->customer($t, 6092));
        $other->staffStartedTyping();

        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', true);

        $this->cancelWizard($t, self::ADMIN);

        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', false);
        $this->assertTrue($other->staffIsTyping(), 'another ticket\'s indicator was cleared too');
    }

    public function test_the_indicator_ages_out_when_the_reply_is_abandoned(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        $m = $ticket->post('user', 'سلام');
        $ticket->staffStartedTyping();

        $this->travel(Ticket::TYPING_SECONDS + 1)->seconds();

        $this->poll($t, $u, $ticket, $m->id)->assertJsonPath('typing', false);
    }

    /** Same shop: the ownership line is what refuses it, not the tenant scope. */
    public function test_a_customer_cannot_poll_another_customers_ticket(): void
    {
        $t = $this->tenant();
        $owner = $this->customer($t);
        $stranger = $this->customer($t, 6091);
        $ticket = $this->ticket($t, $owner);
        $ticket->post('user', 'خصوصی');

        $this->poll($t, $stranger, $ticket, 0)->assertNotFound();
    }

    public function test_another_shops_ticket_cannot_be_polled_by_id(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $other = $this->tenant('other');
        $foreign = $this->ticket($other, $this->customer($other, 7777));
        $foreign->post('user', 'مال فروشگاه دیگر');

        $this->poll($t, $u, $foreign, 0)->assertNotFound();
    }

    /** Cheap: a bounded handful of queries, however long the thread is. */
    public function test_a_poll_costs_the_same_on_a_long_thread(): void
    {
        $t = $this->tenant();
        $u = $this->customer($t);
        $ticket = $this->ticket($t, $u);
        for ($i = 0; $i < 60; $i++) {
            $ticket->post($i % 2 ? 'admin' : 'user', "پیام {$i}", [], self::ADMIN);
        }
        $last = (int) $ticket->messages()->max('id');

        DB::enableQueryLog();
        $this->poll($t, $u, $ticket, $last, now()->timestamp - 1)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(12, $queries, "an idle poll ran {$queries} queries");
        $this->assertTrue(Schema::hasIndex('ticket_messages', 'ticket_messages_ticket_updated_index'), 'the change query has no index');
    }
}
