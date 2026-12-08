<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\CannedReplyScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\NotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The queue an operator can actually work — waiting time, filters, saved answers, and letting go.
 *
 * Assignment shipped as a name on a card; this is the rest of the desk around it. Each piece closes
 * the same gap from a different side: the queue knew who was waiting and how long, and said neither.
 *
 *   ⏰ انتظار        `ticket_sla_hours` already fired an ops ALERT (SendOpsAlertsCommand) and the
 *                    queue itself showed nothing — so a shop with a muted channel had an SLA it
 *                    could not see. Same threshold, now in the view.
 *   📋 فیلترها       «کدام را کسی برنداشته» and «کدام بیشتر منتظر است» were answered by reading
 *                    every row.
 *   📋 پاسخ آماده     the same three answers, retyped daily and slightly differently each time.
 *   🔓 آزادسازی       an assignment nobody came back to reads as «handled» to every other admin,
 *                    which is the one way this feature could make things worse than no feature.
 */
class SupportDeskTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 3301;

    private const AGENT = 3302;

    private const CUSTOMER = 3399;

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

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "desk{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:DESK{$n}", 'bot_username' => "deskbot{$n}",
            'branding' => array_merge([
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::AGENT],
                'admin_scopes' => [(string) self::AGENT => ['tickets']],
            ], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::AGENT, 'first_name' => 'Reza']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    /** A ticket the customer is waiting on, optionally since a while ago. */
    private function waiting(Tenant $tenant, string $subject, ?int $hoursAgo = null, ?int $assignedTo = null): Ticket
    {
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => $subject, 'status' => 'open', 'last_message_at' => now(),
            'assigned_to' => $assignedTo,
        ]);
        $ticket->post('user', $subject);

        $ticket->update(array_filter([
            'status' => 'open',
            'last_message_at' => $hoursAgo !== null ? now()->subHours($hoursAgo) : null,
        ]));

        return $ticket->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── ⏰ how long somebody has been waiting ───────────────────────────

    public function test_the_queue_marks_a_ticket_that_is_past_the_shops_own_promise(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 6]);
        $this->waiting($tenant->fresh(), 'late-one', hoursAgo: 9);

        $body = $this->tap($tenant->fresh(), 'admin:tickets');

        $this->assertStringContainsString('⏰', $body);
        $this->assertStringContainsString('۹ ساعت', $body);
        $this->assertStringContainsString('بیش از ۶ ساعت بی‌پاسخ مانده', $body, 'and the legend says what the mark means');
    }

    public function test_a_ticket_inside_the_promise_shows_its_age_without_the_alarm(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 6]);
        $this->waiting($tenant->fresh(), 'recent-one', hoursAgo: 2);

        $body = $this->tap($tenant->fresh(), 'admin:tickets');

        $this->assertStringContainsString('۲ ساعت', $body);
        $this->assertStringNotContainsString('⏰ ۲', $body);
    }

    /**
     * «pending» means the shop answered last, so nobody is waiting on us.
     *
     * Counting it as waiting would mark every answered ticket as breached the moment the customer
     * went quiet — which is most of them, and would make the ⏰ mean nothing.
     */
    public function test_a_ticket_the_shop_has_already_answered_is_not_counted_as_waiting(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 6]);
        $ticket = $this->waiting($tenant->fresh(), 'answered-one', hoursAgo: 30);
        $ticket->post('admin', 'پاسخ داده شد');
        $ticket->update(['last_message_at' => now()->subHours(30)]);

        $body = $this->tap($tenant->fresh(), 'admin:tickets');

        // The legend carries a ⏰ of its own, so the assertion is on the ROW: a ticket that is not
        // waiting on us ends at its subject, with no wait appended either way.
        $this->assertStringNotContainsString('answered-one ⏰', $body);
        $this->assertStringNotContainsString('answered-one ·', $body);
    }

    public function test_the_card_states_the_wait_where_the_decision_is_made(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 3]);
        $ticket = $this->waiting($tenant->fresh(), 'slow-one', hoursAgo: 8);

        $body = $this->tap($tenant->fresh(), "aticket:{$ticket->id}");

        $this->assertStringContainsString('منتظر پاسخ: ۸ ساعت', $body);
        $this->assertStringContainsString('از مهلت گذشته', $body);
    }

    public function test_a_long_wait_is_stated_in_days_rather_than_a_number_nobody_reads(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'ancient', hoursAgo: 75);

        $this->assertStringContainsString('۳ روز', $this->tap($tenant, 'admin:tickets'));
    }

    // ── 📋 the four tabs ────────────────────────────────────────────────

    public function test_the_unassigned_filter_shows_only_what_nobody_holds(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'free-one');
        $this->waiting($tenant, 'held-one', assignedTo: self::AGENT);

        $body = $this->tap($tenant, 'atq:free:0');

        $this->assertStringContainsString('free-one', $body);
        $this->assertStringNotContainsString('held-one', $body);
    }

    public function test_the_mine_filter_is_per_admin(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'owners-one', assignedTo: self::OWNER);
        $this->waiting($tenant, 'agents-one', assignedTo: self::AGENT);

        $mine = $this->tap($tenant, 'atq:mine:0', from: self::OWNER);
        $this->assertStringContainsString('owners-one', $mine);
        $this->assertStringNotContainsString('agents-one', $mine);

        $theirs = $this->tap($tenant, 'atq:mine:0', from: self::AGENT);
        $this->assertStringContainsString('agents-one', $theirs);
        $this->assertStringNotContainsString('owners-one', $theirs);
    }

    /** «کدام را اول جواب بدهم» has one answer, and this is the tab that gives it. */
    public function test_the_longest_waiting_filter_puts_the_oldest_first(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'newest-one', hoursAgo: 1);
        $this->waiting($tenant, 'oldest-one', hoursAgo: 40);

        $body = $this->tap($tenant, 'atq:old:0');

        $this->assertLessThan(
            strpos($body, 'newest-one'),
            strpos($body, 'oldest-one'),
            'the longest wait has to be the first row, not merely present',
        );
    }

    public function test_the_longest_waiting_filter_leaves_out_what_was_already_answered(): void
    {
        $tenant = $this->shop();
        $answered = $this->waiting($tenant, 'answered-one', hoursAgo: 40);
        $answered->post('admin', 'جواب');

        $body = $this->tap($tenant, 'atq:old:0');

        $this->assertStringNotContainsString('answered-one', $body);
    }

    public function test_the_current_tab_is_ticked_and_paging_stays_on_it(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'one');

        $body = $this->tap($tenant, 'atq:free:0');

        $this->assertStringContainsString('✅ 🆓 بی‌مسئول', $body);
        $this->assertStringContainsString('🎫 تیکت‌های باز — 🆓 بی‌مسئول', $body);
    }

    public function test_an_empty_filter_says_so_and_keeps_its_own_tabs(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'held', assignedTo: self::AGENT);

        $body = $this->tap($tenant, 'atq:free:0');

        $this->assertStringContainsString('با این فیلتر تیکتی نیست', $body);
        $this->assertStringContainsString('atq:all:0', $body, 'a filtered-into empty screen must not strand the operator');
    }

    public function test_an_unknown_filter_falls_back_to_all_rather_than_showing_nothing(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'visible-one');

        $this->assertStringContainsString('visible-one', $this->tap($tenant, 'atq:nonsense:0'));
    }

    public function test_a_customer_cannot_open_any_filter(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, 'internal-row');

        foreach (['atq:all:0', 'atq:free:0', 'atq:old:0'] as $data) {
            $this->assertStringNotContainsString('internal-row', $this->tap($tenant, $data, from: self::CUSTOMER));
        }
    }

    // ── 📋 saved answers ────────────────────────────────────────────────

    private function addCanned(Tenant $tenant, string $title, string $body): void
    {
        $this->tap($tenant, 'cannednew');
        $this->type($tenant, $title);
        $this->type($tenant, $body);
    }

    public function test_a_saved_reply_is_added_one_field_at_a_time(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cannednew');
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
        $this->assertSame('cannedtitle', $owner->fresh()->meta['awaiting'] ?? null);

        $this->type($tenant, 'آموزش اتصال');
        $this->assertSame('cannedbody', $owner->fresh()->meta['awaiting'] ?? null);

        $body = $this->type($tenant, "۱. اپ را نصب کنید\n۲. لینک را وارد کنید");

        $saved = CannedReplyScreen::all($tenant->fresh());
        $this->assertCount(1, $saved);
        $this->assertSame('آموزش اتصال', $saved[0]['title']);
        $this->assertStringContainsString('۲. لینک را وارد کنید', $saved[0]['body'], 'a multi-line answer keeps its lines');
        $this->assertStringContainsString('ذخیره شد', $body);
        $this->assertNull($owner->fresh()->meta['awaiting'] ?? null);
    }

    public function test_an_empty_title_or_body_is_asked_for_again(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cannednew');
        $this->assertStringContainsString('عنوان خالی بود', $this->type($tenant, '   '));

        $this->type($tenant, 'عنوان');
        $this->assertStringContainsString('متن خالی بود', $this->type($tenant, '   '));
        $this->assertSame([], CannedReplyScreen::all($tenant->fresh()));
    }

    public function test_the_list_shows_what_is_saved_and_offers_one_more(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'سرعت کم', 'لطفاً سرور دیگری را امتحان کنید.');

        $body = $this->tap($tenant->fresh(), 'admin:canned');

        $this->assertStringContainsString('سرعت کم', $body);
        $this->assertStringContainsString('cannednew', $body);
        $this->assertStringContainsString('۱ از ۸', $body);
    }

    public function test_deleting_a_saved_reply_asks_first_and_shows_which_one(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'تمدید', 'سرویس شما تمدید شد.');

        $confirm = $this->tap($tenant->fresh(), 'canneddelask:0');
        $this->assertStringContainsString('سرویس شما تمدید شد', $confirm, 'the body is on the screen where it is being decided');
        $this->assertCount(1, CannedReplyScreen::all($tenant->fresh()), 'nothing gone yet');

        $this->tap($tenant->fresh(), 'canneddel:0');
        $this->assertSame([], CannedReplyScreen::all($tenant->fresh()));
    }

    public function test_a_shop_cannot_keep_more_than_the_cap(): void
    {
        $tenant = $this->shop(['canned_replies' => array_map(
            fn (int $i) => ['title' => "t{$i}", 'body' => "b{$i}"],
            range(1, CannedReplyScreen::MAX),
        )]);

        $body = $this->tap($tenant, 'cannednew');

        $this->assertStringContainsString('نمی‌شود ذخیره کرد', $body);
    }

    public function test_the_reply_prompt_offers_the_saved_answers_only_when_there_are_any(): void
    {
        $bare = $this->shop();
        $ticket = $this->waiting($bare, 'سؤال');
        $this->assertStringNotContainsString('tcanpick', $this->tap($bare, "treply:{$ticket->id}"));

        $stocked = $this->shop();
        $this->addCanned($stocked, 'آموزش', 'متن آموزش');
        $other = $this->waiting($stocked->fresh(), 'سؤال');
        $this->assertStringContainsString("tcanpick:{$other->id}", $this->tap($stocked->fresh(), "treply:{$other->id}"));
    }

    /**
     * A canned answer is the same event as a typed one.
     *
     * Same thread entry, same delivery, same «✏️ ادامه گفتگو» for the customer — because it goes
     * through the one reply path rather than posting on its own.
     */
    public function test_sending_a_saved_reply_posts_it_to_the_thread_and_delivers_it(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'آموزش اتصال', 'اپ را از لینک زیر نصب کنید.');
        $ticket = $this->waiting($tenant->fresh(), 'چطور وصل شوم');

        $body = $this->tap($tenant->fresh(), "tcanned:{$ticket->id}:0");

        $posted = $ticket->messages()->reorder()->latest('id')->first();
        $this->assertSame('admin', $posted->sender);
        $this->assertSame('اپ را از لینک زیر نصب کنید.', $posted->body);
        $this->assertSame('pending', $ticket->fresh()->status, 'the shop answered, so it is no longer waiting on us');
        $this->assertStringContainsString('"chat_id":'.self::CUSTOMER, $body, 'and it reached the customer');
    }

    public function test_a_saved_reply_that_was_deleted_meanwhile_is_refused(): void
    {
        $tenant = $this->shop();
        $ticket = $this->waiting($tenant, 'سؤال');

        $body = $this->tap($tenant, "tcanned:{$ticket->id}:5");

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(1, $ticket->fresh()->messages()->count());
    }

    public function test_a_customer_can_neither_read_nor_send_the_shops_saved_replies(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'داخلی', 'متن داخلی فروشگاه');
        $ticket = $this->waiting($tenant->fresh(), 'سؤال');

        $this->assertStringNotContainsString('متن داخلی', $this->tap($tenant->fresh(), 'admin:canned', from: self::CUSTOMER));
        $this->tap($tenant->fresh(), "tcanned:{$ticket->id}:0", from: self::CUSTOMER);
        $this->assertSame(1, $ticket->fresh()->messages()->count());
    }

    // ── 🔓 letting a stale claim go ─────────────────────────────────────

    public function test_an_assignment_nobody_came_back_to_is_released(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 3]);
        $ticket = $this->waiting($tenant->fresh(), 'stale-one', hoursAgo: 10, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subHours(9)->toDateTimeString()]]);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertNull($ticket->fresh()->assigned_to);
        $sent = $this->sent();
        $this->assertStringContainsString('آزاد شد', $sent, 'the person who had it is told');
        $this->assertStringContainsString('به صف برگشت', $sent, 'and so is the desk');
    }

    public function test_a_fresh_assignment_is_left_alone_however_long_the_customer_waited(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 3]);
        // Waiting for days, but somebody picked it up ten minutes ago — taking it off them now
        // would undo the fix.
        $ticket = $this->waiting($tenant->fresh(), 'just-taken', hoursAgo: 50, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subMinutes(10)->toDateTimeString()]]);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to);
    }

    public function test_a_ticket_the_holder_has_answered_is_never_released(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 3]);
        $ticket = $this->waiting($tenant->fresh(), 'answered', hoursAgo: 40, assignedTo: self::AGENT);
        $ticket->post('admin', 'در حال بررسی');
        $ticket->update(['last_message_at' => now()->subHours(40)]);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to, 'pending means the desk answered last');
    }

    public function test_the_release_threshold_is_twice_the_shops_own_promise(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 12]);
        // 18 hours: past one SLA, short of two. A shop promising half a day is not nagged at hour 13.
        $ticket = $this->waiting($tenant->fresh(), 'one-breach', hoursAgo: 18, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subHours(18)->toDateTimeString()]]);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to);
    }

    public function test_the_release_is_recorded(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 2]);
        $ticket = $this->waiting($tenant->fresh(), 'stale', hoursAgo: 20, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subHours(20)->toDateTimeString()]]);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'ticket.released')->first();
        $this->assertNotNull($log);
        $this->assertSame(self::AGENT, (int) ($log->changes['was'] ?? 0));
    }

    public function test_an_unassigned_ticket_is_not_touched(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 2]);
        $this->waiting($tenant->fresh(), 'nobody-holds-it', hoursAgo: 40);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertStringNotContainsString('آزاد شد', $this->sent());
    }

    public function test_a_suspended_shop_releases_nothing_and_messages_nobody(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 2]);
        $ticket = $this->waiting($tenant->fresh(), 'stale', hoursAgo: 40, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subHours(40)->toDateTimeString()]]);
        $tenant->update(['status' => 'suspended']);

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertSame(self::AGENT, (int) $ticket->fresh()->assigned_to);
        $this->assertSame('', $this->sent());
    }

    /** Released, and immediately visible as unheld — the whole point of releasing it. */
    public function test_a_released_ticket_shows_up_under_the_unassigned_filter(): void
    {
        $tenant = $this->shop();
        NotificationSettings::save($tenant, ['ticket_sla_hours' => 2]);
        $ticket = $this->waiting($tenant->fresh(), 'released-one', hoursAgo: 30, assignedTo: self::AGENT);
        $ticket->update(['meta' => ['assigned_at' => now()->subHours(30)->toDateTimeString()]]);

        $this->assertStringNotContainsString('released-one', $this->tap($tenant->fresh(), 'atq:free:0'));

        $this->artisan('bot:ticket-release')->assertSuccessful();

        $this->assertStringContainsString('released-one', $this->tap($tenant->fresh(), 'atq:free:0'));
    }

    /**
     * Fixing one sentence used to be «delete it, run the two-step wizard again, retype the paragraph».
     * A support text is tuned over weeks, and the tuning has to be cheaper than the retyping.
     */
    public function test_a_saved_reply_can_be_edited_in_place_one_field_at_a_time(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'آموزش اتصال', 'اپ قدیمی را نصب کنید');

        $card = $this->tap($tenant->fresh(), 'cannedv:0');
        $this->assertStringContainsString('cannededit:0:title', $card);
        $this->assertStringContainsString('cannededit:0:body', $card);

        $this->tap($tenant->fresh(), 'cannededit:0:body');
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
        $this->assertSame('cannedset:body:0', $owner->fresh()->meta['awaiting'] ?? null);

        $body = $this->type($tenant->fresh(), "اپ تازه را نصب کنید\nلینک را وارد کنید");

        $saved = CannedReplyScreen::all($tenant->fresh());
        $this->assertCount(1, $saved, 'edited, not duplicated');
        $this->assertSame('آموزش اتصال', $saved[0]['title'], 'the other field is untouched');
        $this->assertStringContainsString('لینک را وارد کنید', $saved[0]['body']);
        $this->assertStringContainsString('به‌روز شد', $body);
        $this->assertNull($owner->fresh()->meta['awaiting'] ?? null);
    }

    public function test_an_empty_edit_is_asked_for_again_and_changes_nothing(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'سرعت کم', 'سرور را عوض کنید');

        $this->tap($tenant->fresh(), 'cannededit:0:title');
        $body = $this->type($tenant->fresh(), '   ');

        $this->assertStringContainsString('خالی بود', $body);
        $this->assertSame('سرعت کم', CannedReplyScreen::all($tenant->fresh())[0]['title']);
    }

    public function test_a_customer_cannot_edit_a_saved_reply(): void
    {
        $tenant = $this->shop();
        $this->addCanned($tenant, 'سرعت کم', 'سرور را عوض کنید');

        $this->tap($tenant->fresh(), 'cannededit:0:body', from: self::CUSTOMER);
        $this->type($tenant->fresh(), 'hacked', from: self::CUSTOMER);

        $this->assertSame('سرور را عوض کنید', CannedReplyScreen::all($tenant->fresh())[0]['body']);
    }
}
