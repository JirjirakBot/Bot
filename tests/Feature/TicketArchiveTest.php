<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\AdminInbox;
use App\Support\CustomerSegments;
use App\Support\NotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/** «🗄 آرشیو» — a ticket leaves the queue, is never deleted, and comes back when its customer writes. */
class TicketArchiveTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 7401;

    private const CUSTOMER = 7402;

    private Tenant $tenant;

    private BotUser $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->shop('arch');
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
    }

    private function shop(string $slug): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => $slug, 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot', 'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
    }

    private function ticket(string $status = 'open', int $daysAgo = 0, ?BotUser $user = null): Ticket
    {
        $user ??= $this->customer;

        return Ticket::create([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'subject' => 'S', 'status' => $status,
            'last_message_at' => now()->subDays($daysAgo),
        ]);
    }

    private function go(string $data, int $from = self::ADMIN): void
    {
        $this->tap($this->tenant, $data, $from);
    }

    public function test_an_archived_ticket_leaves_the_queue_and_can_be_brought_back(): void
    {
        $t = $this->ticket();
        $this->assertSame(1, AdminInbox::tickets($this->tenant));

        $this->go("aticket:{$t->id}");
        $this->assertButton("tarch:{$t->id}");
        $this->go("tarch:{$t->id}");

        $this->assertNotNull($t->fresh()->archived_at);
        $this->assertSame('open', $t->fresh()->status);
        $this->assertSame(0, AdminInbox::tickets($this->tenant));
        foreach (['all', 'free', 'old'] as $tab) {
            $this->go("atq:{$tab}:0");
            $this->assertNotContains("aticket:{$t->id}", $this->callbacks(), $tab);
        }

        $this->go('atq:arch:0');
        $this->assertButton("aticket:{$t->id}");
        $this->go("aticket:{$t->id}");
        $this->assertButton("tunarch:{$t->id}");
        $this->go("tunarch:{$t->id}");
        $this->assertNull($t->fresh()->archived_at);
        $this->go('admin:tickets');
        $this->assertButton("aticket:{$t->id}");
    }

    public function test_the_customer_is_not_told_and_their_next_message_brings_it_back(): void
    {
        $t = $this->ticket('pending');
        $sent = $this->tap($this->tenant, "tarch:{$t->id}", self::ADMIN);
        $this->assertStringNotContainsString((string) self::CUSTOMER, (string) json_encode($sent));

        $t->fresh()->post('admin', 'یک پاسخ دیگر');
        $this->assertNotNull($t->fresh()->archived_at, 'the shop writing does not un-archive it');
        $t->fresh()->post('user', 'هنوز وصل نمی‌شود');
        $this->assertNull($t->fresh()->archived_at);
        $this->assertSame('open', $t->fresh()->status);
    }

    public function test_bulk_archive_takes_only_its_kind(): void
    {
        $answered = $this->ticket('pending');
        $old = $this->ticket('open', 8);
        $fresh = $this->ticket('open');
        $foreign = $this->ticket('pending', 40, BotUser::create(['tenant_id' => $this->shop('other')->id, 'telegram_id' => 9, 'first_name' => 'F']));

        $this->go('admin:tickets');
        $this->assertButton('tarchmenu');
        $this->go('tarchmenu');
        $this->assertButton('tarchask:ans');
        $this->assertNotContains('tarchask:d30', $this->callbacks(), 'a choice that takes nothing is not offered');

        $this->go('tarchask:ans');
        $this->go($this->assertButtonLike('/^tarchgo:ans:\d+$/'));
        $this->assertNotNull($answered->fresh()->archived_at);
        $this->assertNull($old->fresh()->archived_at);

        $this->go('tarchask:d7');
        $this->go($this->assertButtonLike('/^tarchgo:d7:\d+$/'));
        $this->assertNotNull($old->fresh()->archived_at);
        $this->assertNull($fresh->fresh()->archived_at);
        $this->assertNull($foreign->fresh()->archived_at);
    }

    public function test_a_message_that_arrives_before_the_yes_is_not_archived(): void
    {
        $quiet = $this->ticket('open', 1);
        $wrote = $this->ticket('open', 1);
        $this->go('tarchask:all');
        $yes = $this->assertButtonLike('/^tarchgo:all:\d+$/');

        $this->travel(5)->seconds();
        $wrote->post('user', 'یک پیام تازه');
        $this->go($yes);

        $this->assertNotNull($quiet->fresh()->archived_at);
        $this->assertNull($wrote->fresh()->archived_at);
    }

    public function test_the_rule_archives_only_answered_tickets_that_went_quiet(): void
    {
        $quiet = $this->ticket('pending', 8);
        $recent = $this->ticket('pending', 6);
        $waiting = $this->ticket('open', 90);
        $foreign = $this->ticket('pending', 90, BotUser::create(['tenant_id' => $this->shop('other')->id, 'telegram_id' => 9, 'first_name' => 'F']));

        $this->artisan('bot:ticket-autoarchive')->assertSuccessful();
        $this->assertNull($quiet->fresh()->archived_at, 'off until the shop asks for it');

        $this->go('tarchmenu');
        $this->assertButton('nfset:ticket_autoarchive_days');
        $this->go('nfset:ticket_autoarchive_days');
        $this->say($this->tenant, '۷', self::ADMIN);
        $this->tenant->refresh();
        $this->artisan('bot:ticket-autoarchive')->assertSuccessful();

        $this->assertNotNull($quiet->fresh()->archived_at);
        $this->assertSame('pending', $quiet->fresh()->status);
        foreach ([$recent, $waiting, $foreign] as $left) {
            $this->assertNull($left->fresh()->archived_at);
        }
    }

    public function test_the_rule_does_not_undo_a_ticket_brought_back_by_hand(): void
    {
        NotificationSettings::save($this->tenant, ['ticket_autoarchive_days' => 7]);
        $t = $this->ticket('pending', 8);
        $this->artisan('bot:ticket-autoarchive');
        $this->go("tunarch:{$t->id}");
        $this->artisan('bot:ticket-autoarchive');
        $this->assertNull($t->fresh()->archived_at);

        // The conversation moves on and goes quiet again: the rule applies again.
        $t->fresh()->post('admin', 'درست شد؟');
        $this->travel(8)->days();
        $this->artisan('bot:ticket-autoarchive');
        $this->assertNotNull($t->fresh()->archived_at);
    }

    public function test_a_customer_and_another_shops_admin_cannot_archive(): void
    {
        $t = $this->ticket();
        $this->go("tarch:{$t->id}", self::CUSTOMER);
        $this->go('tarchgo:all:'.now()->getTimestamp(), self::CUSTOMER);
        $this->assertNull($t->fresh()->archived_at);

        $foreign = $this->ticket('open', 0, BotUser::create(['tenant_id' => $this->shop('other')->id, 'telegram_id' => 9, 'first_name' => 'F']));
        $this->go("tarch:{$foreign->id}");
        $this->assertNull($foreign->fresh()->archived_at);
    }

    public function test_nobody_is_reminded_about_an_archived_ticket(): void
    {
        $t = $this->ticket('open', 5);
        $t->update(['assigned_to' => self::ADMIN]);
        $t->archive();

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->artisan('bot:ticket-release')->assertSuccessful();
        $this->assertArrayNotHasKey('sla_alerted_at', $t->fresh()->meta ?? []);
        $this->assertSame(self::ADMIN, (int) $t->fresh()->assigned_to);

        // Back in the queue, the same wait is reported again.
        $t->fresh()->archive(false);
        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->artisan('bot:ticket-release')->assertSuccessful();
        $this->assertArrayHasKey('sla_alerted_at', $t->fresh()->meta ?? []);
        $this->assertNull($t->fresh()->assigned_to);
    }

    public function test_an_audience_reads_an_archived_ticket_as_not_open(): void
    {
        $has = fn (bool $v) => CustomerSegments::members($this->tenant, ['match' => 'all', 'conditions' => [['field' => 'open_ticket', 'op' => 'is', 'value' => $v]]])
            ->whereKey($this->customer->id)->exists();
        $t = $this->ticket();
        $this->assertTrue($has(true));
        $t->archive();
        $this->assertFalse($has(true));
        $this->assertTrue($has(false));
    }

    public function test_the_customer_still_sees_the_ticket_and_writing_in_the_bot_brings_it_back(): void
    {
        $t = $this->ticket('pending');
        $t->archive();

        $this->go('menu:support', self::CUSTOMER);
        $this->assertButton("uticket:{$t->id}");
        $this->go("utreply:{$t->id}", self::CUSTOMER);
        $this->say($this->tenant, 'هنوز قطع است', self::CUSTOMER);

        $this->assertNull($t->fresh()->archived_at);
        $this->go('admin:tickets');
        $this->assertButton("aticket:{$t->id}");
    }

    public function test_a_closed_ticket_stays_in_the_archive_marked_closed_and_reopens_into_the_queue(): void
    {
        NotificationSettings::save($this->tenant, ['ticket_autoclose_days' => 14]);
        $t = $this->ticket('pending', 15);
        $t->archive();
        $this->artisan('bot:ticket-autoclose')->assertSuccessful();
        $this->assertSame('closed', $t->fresh()->status);

        $this->go('atq:arch:0');
        $this->assertStringContainsString('🔒', (string) $this->buttonLabelFor("aticket:{$t->id}"));
        $this->go("aticket:{$t->id}");
        $this->assertNotContains("tunarch:{$t->id}", $this->callbacks());

        $t->fresh()->post('user', 'دوباره خراب شد');
        $this->assertNull($t->fresh()->archived_at);
        $this->assertSame('open', $t->fresh()->status);
    }

    public function test_empty_and_long_archives_draw(): void
    {
        $this->go('atq:arch:0');
        $this->assertStringContainsString('آرشیو خالی است', $this->screenText());
        $this->go('tarchmenu');
        $this->assertStringContainsString('صف خالی است', $this->screenText());
        $this->go('tarchask:ans');
        $this->go('tarchask:nonsense');
        $this->go('tarchgo:nonsense:1');

        for ($i = 0; $i < 20; $i++) {
            $this->ticket()->archive();
        }
        $this->go('atq:arch:1');
        $this->assertButton('atq:arch:2');
        $this->assertNotContains('tarchmenu', $this->callbacks());
    }

    public function test_the_rule_can_be_turned_off_and_a_support_only_admin_is_not_offered_it(): void
    {
        NotificationSettings::save($this->tenant, ['ticket_autoarchive_days' => 7]);
        $this->go('tarchmenu');
        $this->assertStringContainsString('۷ روز', (string) $this->buttonLabelFor('nfset:ticket_autoarchive_days'));
        $this->go('nfset:ticket_autoarchive_days');
        foreach (['هفت', '400'] as $bad) {
            $this->say($this->tenant, $bad, self::ADMIN);
            $this->assertSame(7, NotificationSettings::forTenant($this->tenant->fresh())['ticket_autoarchive_days'], $bad);
        }
        $this->say($this->tenant, '0', self::ADMIN);
        $this->assertSame(0, NotificationSettings::forTenant($this->tenant->fresh())['ticket_autoarchive_days']);

        $this->tenant->refresh();
        $this->tenant->update(['branding' => ['admin_ids' => [self::ADMIN, 7403], 'admin_scopes' => ['7403' => ['tickets']]]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7403, 'first_name' => 'Agent']);
        $t = $this->ticket('pending');
        $this->go('tarchmenu', 7403);
        $this->assertButton('tarchask:ans');
        $this->assertNotContains('nfset:ticket_autoarchive_days', $this->callbacks());
        $this->go("tarch:{$t->id}", 7403);
        $this->assertNotNull($t->fresh()->archived_at);
    }

    public function test_a_suspended_shops_tickets_are_left_alone(): void
    {
        NotificationSettings::save($this->tenant, ['ticket_autoarchive_days' => 1]);
        $t = $this->ticket('pending', 30);
        $this->tenant->update(['status' => 'suspended']);
        $this->artisan('bot:ticket-autoarchive')->assertSuccessful();
        $this->assertNull($t->fresh()->archived_at);
    }
}
