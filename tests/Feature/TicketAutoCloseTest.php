<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\NotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «بستن خودکار تیکت‌های بی‌حرکت» and the nightly report's ticket backlog line.
 */
class TicketAutoCloseTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    private int $n = 0;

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

    // ── auto-close ───────────────────────────────────────────────────

    public function test_it_is_off_by_default(): void
    {
        $tenant = $this->shop(0);
        $t = $this->ticket($tenant, 'pending', 100);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('pending', $t->fresh()->status);
    }

    public function test_a_ticket_the_shop_answered_and_the_customer_left_is_closed_after_n_days(): void
    {
        $tenant = $this->shop(7);
        $old = $this->ticket($tenant, 'pending', 8);
        $recent = $this->ticket($tenant, 'pending', 6);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('closed', $old->fresh()->status);
        $this->assertSame('pending', $recent->fresh()->status);
    }

    public function test_the_customer_is_told_in_the_thread_and_in_their_chat(): void
    {
        $tenant = $this->shop(7);
        $t = $this->ticket($tenant, 'pending', 10);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $last = $t->fresh()->messages()->get()->last();
        $this->assertSame('admin', $last->sender);
        $this->assertStringContainsString("تیکت #{$t->id} چون مدتی است پیامی از شما نرسیده بسته شد", $last->body);
        $this->assertStringContainsString('بسته شد', $this->sent());
        $this->assertSame('closed', $t->fresh()->status, 'the note must not re-open the ticket');
    }

    public function test_an_archived_ticket_is_closed_without_a_message_to_the_customer(): void
    {
        $tenant = $this->shop(7);
        $t = $this->ticket($tenant, 'pending', 10);
        $t->archive();

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('closed', $t->fresh()->status);
        $this->assertStringNotContainsString('بسته شد', $this->sent());
    }

    public function test_every_close_is_audited(): void
    {
        $tenant = $this->shop(7);
        $t = $this->ticket($tenant, 'pending', 10);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $row = AuditLog::where('action', 'ticket.auto_closed')->first();
        $this->assertNotNull($row);
        $this->assertSame($tenant->id, (int) $row->tenant_id);
        $this->assertNotNull($t->fresh()->meta['auto_closed_at'] ?? null);
    }

    public function test_a_customer_still_waiting_after_a_reply_is_never_closed(): void
    {
        $tenant = $this->shop(7);
        $t = $this->ticket($tenant, 'open', 200, answered: true);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('open', $t->fresh()->status);
    }

    public function test_a_never_answered_ticket_waits_much_longer(): void
    {
        $tenant = $this->shop(7);
        $young = $this->ticket($tenant, 'open', 29);   // under the 30-day floor
        $old = $this->ticket($tenant, 'open', 31);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('open', $young->fresh()->status);
        $this->assertSame('closed', $old->fresh()->status);
        $this->assertStringContainsString('پوزش', $old->fresh()->messages()->get()->last()->body);
    }

    public function test_the_unanswered_fuse_scales_with_a_long_setting(): void
    {
        $tenant = $this->shop(20);   // 3 x 20 = 60 days
        $t = $this->ticket($tenant, 'open', 45);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('open', $t->fresh()->status);
    }

    public function test_a_closed_ticket_is_left_alone(): void
    {
        $tenant = $this->shop(7);
        $t = $this->ticket($tenant, 'closed', 50);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame(0, AuditLog::where('action', 'ticket.auto_closed')->count());
        $this->assertSame(1, $t->fresh()->messages()->count());
    }

    public function test_one_shops_setting_does_not_reach_another_shops_tickets(): void
    {
        $on = $this->shop(7);
        $off = $this->shop(0);
        $mine = $this->ticket($on, 'pending', 10);
        $theirs = $this->ticket($off, 'pending', 10);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('closed', $mine->fresh()->status);
        $this->assertSame('pending', $theirs->fresh()->status);
    }

    public function test_a_suspended_shop_is_skipped(): void
    {
        $tenant = $this->shop(7);
        $tenant->update(['status' => 'suspended']);
        $t = $this->ticket($tenant, 'pending', 10);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('pending', $t->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'ticket.auto_closed')->count());
    }

    public function test_a_setting_below_the_floor_reads_as_the_floor(): void
    {
        $tenant = $this->shop(1);

        $this->assertSame(NotificationSettings::AUTOCLOSE_MIN_DAYS, NotificationSettings::forTenant($tenant)['ticket_autoclose_days']);
    }

    // ── digest ───────────────────────────────────────────────────────

    public function test_the_digest_counts_waiting_tickets_warns_over_a_day_and_links_the_queue(): void
    {
        $tenant = $this->shop(0);
        $this->ticket($tenant, 'open', 3);
        $this->ticket($tenant, 'open', 0);         // fresh: waiting but not stale
        $this->ticket($tenant, 'pending', 9);      // answered: not waiting on the shop

        $text = $this->digest();

        $this->assertStringContainsString('🎫 تیکت‌های منتظر پاسخ: 2 (قدیمی‌ترین: 3 روز)', $text);
        $this->assertStringContainsString('⚠️ 1 تیکت بیش از یک روز است بی‌پاسخ مانده', $text);
        $this->assertStringContainsString('notice:admin:tickets', $text);
    }

    public function test_the_digest_says_nothing_when_nobody_is_waiting(): void
    {
        $tenant = $this->shop(0);
        $this->ticket($tenant, 'pending', 9);

        $text = $this->digest();

        $this->assertStringNotContainsString('تیکت‌های منتظر پاسخ', $text);
        $this->assertStringNotContainsString('admin:tickets', $text);
    }

    public function test_the_digest_does_not_count_another_shops_tickets(): void
    {
        $this->shop(0);
        $other = $this->shop(0);
        $this->ticket($other, 'open', 5);

        // Both shops get a report; only the other's mentions a ticket.
        $this->assertSame(1, substr_count($this->digest(), 'تیکت‌های منتظر پاسخ'));
    }

    public function test_the_closing_note_leaves_no_unread_badge_for_the_customer(): void
    {
        $tenant = $this->shop(7);
        $ticket = $this->ticket($tenant, 'pending', 8);

        $this->artisan('bot:ticket-autoclose')->assertSuccessful();

        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->whereNull('read_at')->where('body', '!=', 'hi')->count(), 'the closing note shows as an unread support reply');
    }

    // ── helpers ──────────────────────────────────────────────────────

    private function shop(int $autoCloseDays): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "tc{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TC{$n}", 'bot_username' => "tcbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [970 + $n], 'notify' => ['ticket_autoclose_days' => $autoCloseDays]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 970 + $n, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function ticket(Tenant $tenant, string $status, int $daysIdle, bool $answered = false): Ticket
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->n), 'first_name' => 'C']);
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'subject' => 'help',
            'status' => $status, 'last_message_at' => now()->subDays($daysIdle)->subMinutes(5),
        ]);
        $ticket->messages()->create(['sender' => 'user', 'body' => 'hello']);
        if ($answered || $status === 'pending') {
            $ticket->messages()->create(['sender' => 'admin', 'body' => 'hi']);
        }

        return $ticket;
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }

    private function digest(): string
    {
        $this->artisan('bot:sales-digest')->assertSuccessful();

        return $this->sent();
    }
}
