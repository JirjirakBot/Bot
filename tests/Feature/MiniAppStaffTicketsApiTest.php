<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The support desk in the mini app.
 *
 * Same four callers as MiniAppStaffApiTest — customer, outside admin, helper, full admin — because
 * the desk is the one staff surface a customer's own ticket id could be typed into. The reply tests
 * read what the shop's bot sent to the customer: a reply that is recorded but never reaches the
 * customer's chat is the failure that matters here.
 */
class MiniAppStaffTicketsApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:STAFF_T';

    private const OTHER_TOKEN = '654321:STAFF_U';

    private const ADMIN = 999;

    /** A finance-only helper: an admin, but not of the support desk. */
    private const FINANCE = 997;

    private const SUPPORT = 998;

    private const CUSTOMER = 4242;

    private Tenant $tenant;

    private Tenant $other;

    private Nutgram $fake;

    /** @var array<int, BotUser> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'st', 'name' => 'ST', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'stbot',
            'branding' => [
                'admin_ids' => [self::ADMIN, self::FINANCE, self::SUPPORT],
                'admin_scopes' => [(string) self::FINANCE => ['finance'], (string) self::SUPPORT => ['tickets']],
                'canned_replies' => [['title' => 'خوش‌آمد', 'body' => 'سلام، چطور کمک کنم؟']],
            ],
        ]);
        $this->other = Tenant::create([
            'slug' => 'su', 'name' => 'SU', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::OTHER_TOKEN, 'bot_username' => 'subot', 'branding' => ['admin_ids' => [777]],
        ]);
        foreach ([self::ADMIN, self::FINANCE, self::SUPPORT, self::CUSTOMER] as $id) {
            $this->people[$id] = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => "U{$id}"]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function initData(int $telegramId, string $token = self::TOKEN): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAst', 'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE)];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = self::ADMIN, string $slug = 'st', string $token = self::TOKEN)
    {
        return $this->postJson("/app/{$slug}/api/{$path}", ['initData' => $this->initData($as, $token)] + $body);
    }

    private function ticket(string $subject = 'سرویس وصل نمی‌شود', string $status = 'open', ?Tenant $tenant = null, ?BotUser $who = null): Ticket
    {
        $tenant ??= $this->tenant;
        $who ??= $this->people[self::CUSTOMER];
        $ticket = Ticket::create(['tenant_id' => $tenant->id, 'bot_user_id' => $who->id, 'subject' => $subject, 'status' => 'open', 'last_message_at' => now()]);
        $ticket->post('user', $subject);
        $ticket->update(['status' => $status]);

        return $ticket->fresh();
    }

    // ── «👤 پرونده‌ی مشتری در ربات» ─────────────────────────────────────

    public function test_the_ticket_carries_the_customer_card_link_only_for_staff_who_may_open_it(): void
    {
        $ticket = $this->ticket();
        $customer = $this->people[self::CUSTOMER];

        $this->api('staffTicket', ['id' => $ticket->id])->assertOk()
            ->assertJsonPath('customerCard', MiniApp::ADMIN_USER_START.$customer->id);

        // Tickets only: the bot would refuse the card, so there is no button that leads to a refusal.
        $this->api('staffTicket', ['id' => $ticket->id], self::SUPPORT)->assertOk()
            ->assertJsonPath('customerCard', null);
    }

    public function test_the_deep_link_opens_the_customer_card_in_the_bot_for_an_admin_only(): void
    {
        $customer = $this->people[self::CUSTOMER];
        $outsider = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5151, 'first_name' => 'Stranger']);

        $card = $this->start(self::ADMIN, MiniApp::ADMIN_USER_START.$customer->id);
        $this->assertStringContainsString('U'.self::CUSTOMER, $card, 'the customer\'s card, by name');
        $this->assertStringContainsString((string) self::CUSTOMER, $card);

        $this->assertStringNotContainsString('U'.self::CUSTOMER, $this->start(self::SUPPORT, MiniApp::ADMIN_USER_START.$customer->id), 'tickets-only staff get the plain start');
        $this->assertStringNotContainsString('U'.self::CUSTOMER, $this->start(self::CUSTOMER, MiniApp::ADMIN_USER_START.$customer->id), 'a customer gets the plain start');
        $this->assertStringNotContainsString('Stranger', $this->start(self::ADMIN, MiniApp::ADMIN_USER_START.$outsider->id), 'another shop\'s customer is never shown');
    }

    public function test_both_copies_of_the_staff_flow_carry_the_card_chip(): void
    {
        foreach (['resources/js/miniapp-v2/flow-admin.js', 'public/js/miniapp-v2/flow-admin.js'] as $file) {
            $js = (string) file_get_contents(base_path($file));
            $this->assertStringContainsString("'adm-card-bot'", $js, $file);
            $this->assertStringContainsString('r.customerCard', $js, $file);
        }
    }

    /** `/start <payload>` sent to the bot as this person; returns what the bot said. */
    private function start(int $from, string $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $user = ['id' => $from, 'is_bot' => false, 'first_name' => 'T'];
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'message' => [
            'message_id' => random_int(2, 99999), 'date' => time(), 'text' => '/start '.$payload,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => $user,
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }

    /** @return list<string> */
    private function sentTo(int $chatId): array
    {
        $texts = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $uri = (string) $r['request']->getUri();
            if (! str_contains($uri, 'sendMessage') && ! str_contains($uri, 'sendPhoto') && ! str_contains($uri, 'sendDocument')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            if ((string) ($body['chat_id'] ?? '') === (string) $chatId) {
                $texts[] = (string) ($body['text'] ?? $body['caption'] ?? '');
            }
        }

        return $texts;
    }

    // ── the queue ───────────────────────────────────────────────────────

    public function test_the_queue_lists_open_tickets_with_waiting_and_ownership(): void
    {
        $mine = $this->ticket('اول');
        $mine->update(['assigned_to' => self::ADMIN, 'last_message_at' => now()->subHours(30)]);
        $free = $this->ticket('دوم');
        $answered = $this->ticket('سوم', 'pending');
        $this->ticket('بسته', 'closed');

        $json = $this->api('staffTickets')->assertOk()->json();

        $this->assertSame(3, $json['total']);
        $rows = collect($json['tickets'])->keyBy('id');
        $this->assertSame('me', $rows[$mine->id]['assigned']);
        $this->assertTrue($rows[$mine->id]['waiting']);
        $this->assertGreaterThanOrEqual(30, $rows[$mine->id]['waitingHours']);
        $this->assertTrue($rows[$mine->id]['late']);
        $this->assertNull($rows[$free->id]['assigned']);
        $this->assertFalse($rows[$answered->id]['waiting']);
        $this->assertSame(['all', 'free', 'mine', 'old', 'arch'], array_column($json['filters'], 'key'));
    }

    public function test_the_bots_filters_narrow_the_queue(): void
    {
        $mine = $this->ticket('اول');
        $mine->update(['assigned_to' => self::ADMIN]);
        $free = $this->ticket('دوم');
        $pending = $this->ticket('سوم', 'pending');

        $ids = fn (string $f) => collect($this->api('staffTickets', ['filter' => $f])->json('tickets'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$free->id, $pending->id], $ids('free'));
        $this->assertSame([$mine->id], $ids('mine'));
        // «منتظرترین» is only what is waiting on the shop, so the answered one is out.
        $this->assertSame([$mine->id, $free->id], $ids('old'));
        $this->assertSame(3, $this->api('staffTickets', ['filter' => 'nonsense'])->json('total'));
    }

    public function test_the_queue_is_paginated_twenty_a_page(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->ticket("t{$i}");
        }

        $this->assertCount(20, $this->api('staffTickets', ['page' => 0])->json('tickets'));
        $this->assertTrue($this->api('staffTickets', ['page' => 0])->json('more'));
        $this->assertCount(1, $this->api('staffTickets', ['page' => '۱'])->json('tickets'));
    }

    public function test_the_queue_never_shows_another_shops_tickets(): void
    {
        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        $this->ticket('پیام شاپ دیگر', tenant: $this->other, who: $theirs);

        $this->api('staffTickets')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_a_customer_file_lists_that_customers_tickets_of_every_status_in_this_shop_only(): void
    {
        $mine = $this->people[self::CUSTOMER];
        $this->ticket('باز', 'open');
        $this->ticket('بسته', 'closed');
        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5556]);
        $this->ticket('شاپ دیگر', tenant: $this->other, who: $theirs);

        $this->api('staffTickets', ['customer' => $mine->id])->assertOk()->assertJsonPath('total', 2);
        // Another shop's customer id names nobody here.
        $this->api('staffTickets', ['customer' => $theirs->id])->assertOk()->assertJsonPath('total', 0);
    }

    public function test_an_archived_ticket_moves_from_the_queue_to_the_archive_tab_and_back(): void
    {
        $t = $this->ticket('سلام', 'open');

        $this->api('staffTicketArchive', ['id' => $t->id, 'archived' => true])->assertOk()->assertJsonPath('archived', true);
        $this->api('staffTickets')->assertOk()->assertJsonPath('total', 0);
        $this->api('staffTickets', ['filter' => 'arch'])->assertOk()->assertJsonPath('total', 1);
        $this->api('staffTicket', ['id' => $t->id])->assertOk()->assertJsonPath('ticket.archived', true);

        $this->api('staffTicketArchive', ['id' => $t->id, 'archived' => false])->assertOk()->assertJsonPath('archived', false);
        $this->api('staffTickets')->assertOk()->assertJsonPath('total', 1);
    }

    // ── every desk endpoint, every outsider ─────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function deskEndpoints(): array
    {
        return [
            'queue' => ['staffTickets'], 'thread' => ['staffTicket'], 'canned' => ['staffCanned'],
            'reply' => ['staffTicketReply'], 'note' => ['staffTicketNote'], 'close' => ['staffTicketClose'], 'archive' => ['staffTicketArchive'],
        ];
    }

    #[DataProvider('deskEndpoints')]
    public function test_a_customer_an_outside_admin_and_a_finance_only_helper_are_all_refused(string $endpoint): void
    {
        $ticket = $this->ticket();
        $body = ['id' => $ticket->id, 'body' => 'پاسخ'];

        $this->api($endpoint, $body, as: self::CUSTOMER)->assertForbidden();
        $this->api($endpoint, $body, as: self::FINANCE)->assertForbidden()->assertJsonPath('code', 'scope');
        $this->api($endpoint, $body, as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();

        // Nothing moved: the ticket is still open, with one message and no reply sent to anyone.
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame([], $this->sentTo(self::CUSTOMER));
    }

    #[DataProvider('ticketEndpoints')]
    public function test_another_shops_ticket_id_is_not_found_through_this_shops_admin(string $endpoint): void
    {
        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        $foreign = $this->ticket(tenant: $this->other, who: $theirs);

        $this->api($endpoint, ['id' => $foreign->id, 'body' => 'x'])->assertNotFound();

        $this->assertSame('open', $foreign->fresh()->status);
        $this->assertSame(1, $foreign->messages()->count());
        $this->assertSame([], $this->sentTo(5555));
    }

    /** @return array<string, array{0: string}> the endpoints that take a ticket id */
    public static function ticketEndpoints(): array
    {
        return array_diff_key(self::deskEndpoints(), ['queue' => 1, 'canned' => 1]);
    }

    // ── the thread ──────────────────────────────────────────────────────

    public function test_the_thread_includes_internal_notes_and_marks_the_customers_messages_read(): void
    {
        $ticket = $this->ticket();
        $ticket->note(self::ADMIN, 'مشتری قبلاً هم شکایت داشت');
        $ticket->post('admin', 'در حال بررسی', authorId: self::ADMIN);

        $json = $this->api('staffTicket', ['id' => $ticket->id], as: self::SUPPORT)->assertOk()->json('ticket');

        $this->assertSame($ticket->id, $json['id']);
        $this->assertSame((string) self::CUSTOMER, $json['customer']['telegramId']);
        $this->assertSame([false, true, false], array_column($json['messages'], 'internal'));
        $this->assertSame('U'.self::ADMIN, explode(' ', $json['messages'][1]['author'])[0]);
        $this->assertNotNull(TicketMessage::where('ticket_id', $ticket->id)->where('sender', 'user')->value('read_at'));
    }

    public function test_a_support_operator_can_react_and_remove_their_reaction_without_overwriting_the_customers(): void
    {
        $ticket = $this->ticket();
        $message = $ticket->messages()->firstOrFail();
        $message->update(['reaction' => '🎉']);
        $args = ['id' => $ticket->id, 'message' => $message->id];
        $this->api('me', as: self::SUPPORT)->assertOk()->assertJsonPath('canManageTickets', true);
        $this->api('me', as: self::FINANCE)->assertOk()->assertJsonPath('canManageTickets', false);
        $this->api('staffTicketReact', $args + ['emoji' => '💚'], as: self::FINANCE)->assertForbidden();
        $this->api('staffTicketReact', $args + ['emoji' => 'x'], as: self::SUPPORT)->assertUnprocessable();
        $this->api('staffTicketReact', $args + ['emoji' => '💚'], as: self::SUPPORT)->assertOk()->assertJsonPath('staffReaction', '💚');

        $this->api('ticketPoll', ['id' => $ticket->id, 'after_id' => $message->id, 'since' => now()->subSeconds(2)->timestamp], as: self::CUSTOMER)
            ->assertOk()->assertJsonPath('changed.0.reaction', '🎉')->assertJsonPath('changed.0.staffReaction', '💚');

        $note = $ticket->note(self::ADMIN, 'داخلی');
        $this->api('staffTicketReact', ['id' => $ticket->id, 'message' => $note->id, 'emoji' => '💚'], as: self::SUPPORT)->assertNotFound();
        $otherTicket = $this->ticket();
        $this->api('staffTicketReact', ['id' => $otherTicket->id, 'message' => $message->id, 'emoji' => '💚'], as: self::SUPPORT)->assertNotFound();

        $this->api('staffTicketReact', $args + ['emoji' => ''], as: self::SUPPORT)->assertOk()->assertJsonPath('staffReaction', null);
        $this->assertSame('🎉', $message->fresh()->reaction);
    }

    public function test_an_attachment_is_served_through_a_signed_link_for_the_admin_only(): void
    {
        Storage::fake();
        Storage::put('ticket-attachments/1/x.png', 'IMGBYTES');
        $ticket = $this->ticket();
        $msg = $ticket->post('user', '', [
            'attachment_type' => 'photo', 'attachment_name' => 'x.png', 'attachment_mime' => 'image/png',
            'attachment_size' => 8, 'attachment_path' => 'ticket-attachments/1/x.png',
        ]);

        $att = collect($this->api('staffTicket', ['id' => $ticket->id])->json('ticket.messages'))->firstWhere('id', $msg->id)['att'];

        $this->assertTrue($att['image']);
        $this->get($att['url'])->assertOk();
        $this->assertSame('IMGBYTES', $this->get($att['url'])->getContent());

        // The customer-bound link for the same message does not open the staff route, and a link
        // minted for a finance-only helper is refused by the scope check.
        $forCustomer = URL::temporarySignedRoute('miniapp.staffTicketFile', now()->addHour(), ['slug' => 'st', 'message' => $msg->id, 'u' => $this->people[self::CUSTOMER]->id], absolute: false);
        $this->get($forCustomer)->assertForbidden();
        $forFinance = URL::temporarySignedRoute('miniapp.staffTicketFile', now()->addHour(), ['slug' => 'st', 'message' => $msg->id, 'u' => $this->people[self::FINANCE]->id], absolute: false);
        $this->get($forFinance)->assertForbidden();
        $this->get("/app/st/staff/file/{$msg->id}?u={$this->people[self::ADMIN]->id}")->assertForbidden();
    }

    // ── reply ───────────────────────────────────────────────────────────

    public function test_a_reply_is_recorded_and_reaches_the_customers_chat_as_in_the_bot(): void
    {
        $ticket = $this->ticket();

        $json = $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'سلام، بررسی شد'], as: self::SUPPORT)->assertOk()->json();

        $this->assertTrue($json['delivered']);
        $this->assertNull($json['warning']);
        $this->assertSame('pending', $ticket->fresh()->status);
        $this->assertSame('pending', $json['status']);
        $message = $ticket->messages()->where('sender', 'admin')->first();
        $this->assertSame('سلام، بررسی شد', $message->body);
        $this->assertSame(self::SUPPORT, (int) $message->author_id);
        $this->assertFalse((bool) $message->is_internal);
        $sent = implode("\n", $this->sentTo(self::CUSTOMER));
        $this->assertStringContainsString("پاسخ پشتیبانی (تیکت #{$ticket->id})", $sent);
        $this->assertStringContainsString('سلام، بررسی شد', $sent);
    }

    public function test_a_reply_with_a_file_stores_it_and_sends_it_to_the_customer(): void
    {
        Storage::fake();
        $ticket = $this->ticket();
        $file = UploadedFile::fake()->image('proof.png', 20, 20);

        $json = $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'تصویر راهنما', 'file' => $file], as: self::ADMIN)->assertOk()->json();

        $message = $ticket->messages()->where('sender', 'admin')->first();
        $this->assertSame('photo', $message->attachment_type);
        $this->assertSame('proof.png', $message->attachment_name);
        $this->assertNotNull($json['message']['att']);
        $this->assertStringContainsString('/staff/file/', $json['message']['att']['url']);
        $uris = collect($this->fake->getRequestHistory())->map(fn ($r) => (string) ($r['request']?->getUri() ?? ''))->implode(' ');
        $this->assertStringContainsString('sendPhoto', $uris);
    }

    public function test_a_reply_refuses_empty_text_and_a_bad_file_and_posts_nothing(): void
    {
        $ticket = $this->ticket();

        $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => '   '])->assertStatus(422);
        $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'x', 'file' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')])->assertStatus(422);
        $this->api('staffTicketReply', ['id' => 123456, 'body' => 'x'])->assertNotFound();

        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame([], $this->sentTo(self::CUSTOMER));
    }

    public function test_a_retried_reply_with_the_same_key_posts_once(): void
    {
        $ticket = $this->ticket();
        $body = ['id' => $ticket->id, 'body' => 'یک بار', 'key' => 'reply-key-0001'];

        $this->api('staffTicketReply', $body)->assertOk();
        $this->api('staffTicketReply', $body)->assertStatus(409)->assertJsonPath('code', 'duplicate');

        $this->assertSame(1, $ticket->messages()->where('sender', 'admin')->count());
        $this->assertCount(1, $this->sentTo(self::CUSTOMER));
    }

    public function test_a_reply_is_busy_while_another_runs_on_the_same_ticket(): void
    {
        $ticket = $this->ticket();
        $held = Cache::lock('miniapp:staffreply:'.$ticket->id, 15);
        $this->assertTrue($held->get());

        $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'x'])->assertStatus(429);

        $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->count());
        $held->release();
    }

    // ── note ────────────────────────────────────────────────────────────

    public function test_a_note_is_staff_only_and_is_never_sent_to_the_customer(): void
    {
        $ticket = $this->ticket();

        $json = $this->api('staffTicketNote', ['id' => $ticket->id, 'body' => 'پیگیری با پنل'], as: self::SUPPORT)->assertOk()->json('message');

        $this->assertTrue($json['internal']);
        $note = $ticket->messages()->where('is_internal', true)->first();
        $this->assertSame('پیگیری با پنل', $note->body);
        $this->assertSame(self::SUPPORT, (int) $note->author_id);
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame([], $this->sentTo(self::CUSTOMER));
        // …and it is not in the customer's own view of the thread.
        $this->assertSame(1, $ticket->messages()->forCustomer()->count());
    }

    public function test_an_empty_note_is_refused_and_a_retried_one_is_recorded_once(): void
    {
        $ticket = $this->ticket();

        $this->api('staffTicketNote', ['id' => $ticket->id, 'body' => ' '])->assertStatus(422);
        $body = ['id' => $ticket->id, 'body' => 'یادداشت', 'key' => 'note-key-00001'];
        $this->api('staffTicketNote', $body)->assertOk();
        $this->api('staffTicketNote', $body)->assertStatus(409);

        $this->assertSame(1, $ticket->messages()->where('is_internal', true)->count());
    }

    // ── close ───────────────────────────────────────────────────────────

    public function test_closing_tells_the_customer_once(): void
    {
        $ticket = $this->ticket();

        $this->api('staffTicketClose', ['id' => $ticket->id])->assertOk()->assertJsonPath('already', false)->assertJsonPath('status', 'closed');
        $this->api('staffTicketClose', ['id' => $ticket->id])->assertOk()->assertJsonPath('already', true);

        $this->assertSame('closed', $ticket->fresh()->status);
        $closed = array_filter($this->sentTo(self::CUSTOMER), fn (string $t) => str_contains($t, 'بسته شد'));
        $this->assertCount(1, $closed, 'the customer was told twice');
    }

    // ── canned replies ──────────────────────────────────────────────────

    public function test_canned_replies_are_the_shops_saved_ones(): void
    {
        $json = $this->api('staffCanned', as: self::SUPPORT)->assertOk()->json('replies');

        $this->assertSame([['index' => 0, 'title' => 'خوش‌آمد', 'body' => 'سلام، چطور کمک کنم؟']], $json);
    }

    // ── a shop that keeps the web app from its customers ─────────────────

    /** «🚀 مینی‌اپ» hidden from the main menu: the shop's customers are not given the web app. */
    private function customersOptedOut(): void
    {
        MiniApp::setClosed($this->tenant, true);
        $this->tenant->refresh();
        $this->assertFalse(MiniApp::offered($this->tenant));
    }

    public function test_the_desk_stays_open_to_support_when_customers_have_no_web_app(): void
    {
        $this->customersOptedOut();
        $ticket = $this->ticket();

        // The customer page stays closed; the desk's own entrance opens.
        $this->get('/app/st')->assertNotFound();
        $this->get('/app/st?tab=tickets')->assertOk();

        $this->api('staffTickets', ['filter' => 'all'])->assertOk()->assertJsonPath('tickets.0.id', $ticket->id);
        $this->api('staffTicket', ['id' => $ticket->id], as: self::SUPPORT)->assertOk();
        $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'درست شد', 'key' => 'k1'], as: self::SUPPORT)->assertOk();
        $this->assertNotSame([], $this->sentTo(self::CUSTOMER));
    }

    public function test_opening_the_desk_does_not_open_anything_else(): void
    {
        $this->customersOptedOut();
        $ticket = $this->ticket();

        // The entrance is not authorisation: a customer, a finance-only helper and another shop's
        // admin are refused as before, and the customer endpoints and other staff screens stay shut.
        $this->api('staffTickets', [], as: self::CUSTOMER)->assertForbidden();
        $this->api('staffTicketReply', ['id' => $ticket->id, 'body' => 'x'], as: self::FINANCE)->assertForbidden();
        $this->api('staffTickets', [], as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();
        $this->api('me')->assertNotFound();
        $this->api('staffToday')->assertNotFound();
        $this->assertSame([], $this->sentTo(self::CUSTOMER));
    }

    public function test_the_bot_offers_the_desk_link_whatever_the_customer_switch_says(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);
        $this->customersOptedOut();

        $this->assertNull(MiniApp::url($this->tenant));
        $this->assertSame('https://shop.example.com/app/st?tab=tickets', MiniApp::ticketsUrl($this->tenant));
    }
}
