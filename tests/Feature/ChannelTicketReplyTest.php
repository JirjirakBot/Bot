<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\ChannelReplyScreen;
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
 * Answering a support ticket from the notify channel the ticket was announced in.
 *
 * Regression: ticket cards are delivered to the shop's channel, so staff tapped «✏️ پاسخ» and typed
 * the answer there. A channel post carries no `from`, and the text router's first move was to
 * resolve a BotUser from the update — inserting a null telegram_id, throwing, and taking the reply
 * with it. Nothing was posted to the ticket, nothing reached the customer, and the channel said
 * nothing either way; meanwhile the admin's `awaiting` stayed armed and ate their next private
 * message. The admin view compounded it by labelling the customer's own message «👤 شما», so an
 * unanswered ticket read as answered.
 */
class ChannelTicketReplyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 999;

    private const CHANNEL = -1004339381075;

    private static int $updateId = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:TEST', 'bot_username' => 'testbot',
            'branding' => [
                'admin_ids' => [self::ADMIN],
                'notify_channels' => [
                    'tickets' => ['title' => 'shop-ops', 'chat_id' => self::CHANNEL, 'thread_id' => null],
                ],
            ],
        ]);
    }

    /** @return array{Tenant, BotUser, Ticket} */
    private function world(): array
    {
        $tenant = $this->tenant();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1000000042, 'first_name' => 'Ehsan']);
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => 'کار نمی‌کند', 'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', 'کار نمی‌کند');

        return [$tenant, $customer, $ticket];
    }

    private function boot(Tenant $tenant): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        return $bot;
    }

    private function feed(Nutgram $bot, array $update): Nutgram
    {
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => self::$updateId++], $update), Update::class));

        return $bot;
    }

    /** Tap a button on a message that lives in $chatId (the channel, or the admin's own chat). */
    private function tap(Tenant $tenant, string $data, int $chatId): Nutgram
    {
        $bot = $this->boot($tenant);
        $from = ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Ali'];

        return $this->feed($bot, [
            'callback_query' => [
                'id' => (string) self::$updateId, 'chat_instance' => '1', 'data' => $data, 'from' => $from,
                'message' => [
                    'message_id' => 7, 'date' => 1000,
                    'chat' => $chatId < 0
                        ? ['id' => $chatId, 'type' => 'channel', 'title' => 'shop-ops']
                        : ['id' => $chatId, 'type' => 'private'],
                ],
            ],
        ]);
    }

    /** Write a post into the channel — no author, exactly as Telegram delivers it. */
    private function channelPost(Tenant $tenant, ?string $text, bool $edited = false): Nutgram
    {
        $bot = $this->boot($tenant);
        $message = array_filter([
            'message_id' => 8, 'date' => 1000,
            'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'shop-ops'],
            'text' => $text,
            'photo' => $text === null ? [['file_id' => 'p1', 'file_unique_id' => 'u1', 'width' => 1, 'height' => 1]] : null,
        ], fn ($v) => $v !== null);

        return $this->feed($bot, [$edited ? 'edited_channel_post' : 'channel_post' => $message]);
    }

    /** Every outbound request body, as one blob. */
    private function bodies(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= TelegramRequests::raw($r['request'] ?? null);
        }

        return $out;
    }

    /** @return list<array{chat:string, text:string}> */
    private function sent(Nutgram $bot): array
    {
        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            $uri = (string) ($r['request']?->getUri() ?? '');
            if (! str_contains($uri, 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $out[] = ['chat' => (string) ($body['chat_id'] ?? ''), 'text' => (string) ($body['text'] ?? '')];
        }

        return $out;
    }

    /**
     * A note cannot be typed in a channel — the post has no author, so nothing can route it to the
     * note step — and an admin who had tapped «✏️ پاسخ» there first, then changed their mind and
     * chose «📝 یادداشت داخلی», had their channel still armed for a REPLY. The note they typed next,
     * under a prompt promising «برای مشتری ارسال نمی‌شود», was delivered to the customer.
     */
    public function test_a_note_typed_in_the_channel_is_never_sent_to_the_customer(): void
    {
        [$tenant, $customer, $ticket] = $this->world();
        $secret = 'این مشتری دو بار رسید جعلی فرستاده';

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $asked = $this->tap($tenant, "tnoteadd:{$ticket->id}", self::CHANNEL);
        $bot = $this->channelPost($tenant, $secret);

        $toCustomer = array_filter($this->sent($bot), fn ($m) => $m['chat'] === (string) $customer->telegram_id);
        $this->assertSame([], array_values($toCustomer), 'the internal note was sent to the customer');
        $this->assertSame(0, $ticket->messages()->forCustomer()->where('sender', 'admin')->count(), 'the note was posted as a reply');
        $this->assertStringContainsString('خصوصی', $this->bodies($asked), 'the admin was not told where a note can be written');
    }

    /** The same trap for «✏️ ویرایش پاسخ‌هایم»: the correction must not go out as a second reply. */
    public function test_a_correction_asked_for_in_the_channel_is_refused_and_disarms_the_reply(): void
    {
        [$tenant, $customer, $ticket] = $this->world();
        $reply = $ticket->post('admin', 'قیمت ۵۰۰ است', [], self::ADMIN);

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $this->tap($tenant, "tedit:{$reply->id}", self::CHANNEL);
        $bot = $this->channelPost($tenant, 'قیمت ۴۰۰ است');

        $this->assertSame([], array_values(array_filter($this->sent($bot), fn ($m) => $m['chat'] === (string) $customer->telegram_id)));
        $this->assertSame(1, $ticket->messages()->where('sender', 'admin')->count());
    }

    /** Cancelling a reply armed in the channel clears the customer's «پشتیبانی در حال نوشتن…» too. */
    public function test_cancelling_a_channel_reply_clears_the_typing_indicator(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $this->assertTrue($ticket->staffIsTyping());

        $this->tap($tenant, 'cancel', self::CHANNEL);

        $this->assertFalse($ticket->staffIsTyping());
    }

    public function test_a_reply_typed_in_the_channel_is_posted_to_the_ticket_and_delivered(): void
    {
        [$tenant, $customer, $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $bot = $this->channelPost($tenant, 'رسیدگی شد، دوباره امتحان کنید.');

        $admin = $ticket->messages()->where('sender', 'admin')->first();
        $this->assertNotNull($admin, 'the reply must land on the ticket');
        $this->assertSame('رسیدگی شد، دوباره امتحان کنید.', $admin->body);
        $this->assertSame('pending', $ticket->fresh()->status);

        $sent = $this->sent($bot);
        $toCustomer = array_values(array_filter($sent, fn ($m) => $m['chat'] === (string) $customer->telegram_id));
        $this->assertCount(1, $toCustomer, 'the customer must receive the reply');
        $this->assertStringContainsString('رسیدگی شد', $toCustomer[0]['text']);

        $toChannel = array_values(array_filter($sent, fn ($m) => $m['chat'] === (string) self::CHANNEL));
        $this->assertNotEmpty($toChannel, 'the channel must be told what happened');
        $this->assertStringContainsString('ارسال شد', end($toChannel)['text']);
    }

    public function test_the_arm_is_consumed_so_the_next_channel_post_is_left_alone(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $this->channelPost($tenant, 'اولین پاسخ');
        $bot = $this->channelPost($tenant, 'یک اطلاعیه معمولی کانال');

        $this->assertSame(1, $ticket->messages()->where('sender', 'admin')->count(),
            'a shop announcement must not become a second reply');
        $this->assertSame('', $this->bodies($bot), 'an unarmed channel post gets no answer at all');
    }

    public function test_an_ordinary_channel_post_never_touches_the_database_or_answers_back(): void
    {
        [$tenant, , $ticket] = $this->world();

        $bot = $this->channelPost($tenant, 'تخفیف ویژه امشب!');

        $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->count());
        $this->assertSame('', $this->bodies($bot));
        $this->assertSame(0, BotUser::whereNull('telegram_id')->count(),
            'an author-less update must never be turned into a bot user');
    }

    public function test_an_edited_channel_post_does_not_reach_the_user_router(): void
    {
        [$tenant] = $this->world();

        $bot = $this->channelPost($tenant, 'ویرایش اطلاعیه', edited: true);

        $this->assertSame('', $this->bodies($bot));
        $this->assertSame(0, BotUser::whereNull('telegram_id')->count());
    }

    public function test_a_channel_reply_does_not_arm_the_admins_private_chat(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertNull($admin->meta['awaiting'] ?? null,
            'the private text router must stay clear, or the admin’s next DM is eaten as a reply');
        $this->assertSame(self::CHANNEL, (int) $admin->meta['channel_reply']['chat_id']);
        $this->assertSame($ticket->id, (int) $admin->meta['channel_reply']['ticket_id']);
    }

    public function test_the_newest_channel_arm_wins_not_the_admin_who_was_touched_last(): void
    {
        [$tenant, $customer, $first] = $this->world();
        $this->tap($tenant, "treply:{$first->id}", self::CHANNEL);

        $second = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => 'قطع است', 'status' => 'open', 'last_message_at' => now(),
        ]);
        $adminA = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $adminB = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1001, 'first_name' => 'B']);
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'admin_ids' => [self::ADMIN, 1001],
        ])]);

        $adminA->update(['meta' => array_merge($adminA->meta ?? [], [
            'channel_reply' => [
                'chat_id' => self::CHANNEL,
                'ticket_id' => $first->id,
                'at' => now()->subMinutes(2)->timestamp,
            ],
        ])]);
        $adminA->forceFill(['updated_at' => now()])->save();
        app(ChannelReplyScreen::class)->arm($adminB, self::CHANNEL, $second->id);

        $this->channelPost($tenant, 'پاسخ تیکت دوم');

        $this->assertSame(0, $first->messages()->where('sender', 'admin')->count());
        $this->assertSame(1, $second->messages()->where('sender', 'admin')->count());
    }

    public function test_replying_from_a_private_chat_still_uses_the_awaiting_router(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::ADMIN);

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertSame("treply:{$ticket->id}", $admin->meta['awaiting'] ?? null);
        $this->assertArrayNotHasKey('channel_reply', $admin->meta ?? []);
    }

    public function test_media_posted_instead_of_text_keeps_the_reply_armed_and_says_so(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $bot = $this->channelPost($tenant, null);

        $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->count(),
            'half a reply (caption without the file) must not be sent');
        $this->assertStringContainsString('باید متن باشد', $this->sent($bot)[0]['text'] ?? '');

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertSame($ticket->id, (int) ($admin->meta['channel_reply']['ticket_id'] ?? 0),
            'the reply stays armed so the admin can just type it');
    }

    public function test_cancelling_in_the_channel_disarms_and_shows_the_ticket_again(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $bot = $this->tap($tenant, 'cancel', self::CHANNEL);

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertArrayNotHasKey('channel_reply', $admin->meta ?? [],
            'cancel must disarm, or the shop’s next post becomes a reply');

        $body = $this->bodies($bot);
        $this->assertStringContainsString("تیکت #{$ticket->id}", $body, 'cancel returns to the ticket card');
        $this->assertStringNotContainsString('منوی مدیریت', $body,
            'the private admin menu must never be published into the shop’s channel');

        $this->channelPost($tenant, 'اطلاعیه بعدی کانال');
        $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->count());
    }

    /**
     * A shop can point its notifications at a GROUP instead of a channel. Group messages do carry a
     * `from`, so that path must keep using the per-user router — arming the channel state there
     * would leave the reply unclaimable by either mechanism.
     */
    public function test_replying_inside_a_group_still_goes_through_the_awaiting_router(): void
    {
        [$tenant, $customer, $ticket] = $this->world();
        $group = -1009876543210;

        $bot = $this->boot($tenant);
        $from = ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Ali'];
        $this->feed($bot, [
            'callback_query' => [
                'id' => (string) self::$updateId, 'chat_instance' => '1', 'data' => "treply:{$ticket->id}", 'from' => $from,
                'message' => [
                    'message_id' => 7, 'date' => 1000,
                    'chat' => ['id' => $group, 'type' => 'supergroup', 'title' => 'ops'],
                ],
            ],
        ]);

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertSame("treply:{$ticket->id}", $admin->meta['awaiting'] ?? null);
        $this->assertArrayNotHasKey('channel_reply', $admin->meta ?? []);

        $bot = $this->boot($tenant);
        $this->feed($bot, [
            'message' => [
                'message_id' => 9, 'date' => 1000, 'text' => 'در گروه پاسخ دادم',
                'chat' => ['id' => $group, 'type' => 'supergroup', 'title' => 'ops'], 'from' => $from,
            ],
        ]);

        $this->assertSame('در گروه پاسخ دادم', $ticket->messages()->where('sender', 'admin')->value('body'));
        $this->assertContains((string) $customer->telegram_id, array_column($this->sent($bot), 'chat'));
    }

    public function test_the_admin_view_names_the_customer_rather_than_calling_them_you(): void
    {
        [$tenant, , $ticket] = $this->world();

        $bot = $this->tap($tenant, "aticket:{$ticket->id}", self::CHANNEL);
        $body = $this->bodies($bot);

        $this->assertStringContainsString('Ehsan', $body, 'the admin must see whose words these are');
        $this->assertStringNotContainsString('👤 شما', $body,
            'labelling the customer «you» made an unanswered ticket look answered');
    }

    public function test_the_admin_view_ticks_the_admins_own_reply_once_the_customer_reads_it(): void
    {
        [$tenant, , $ticket] = $this->world();

        $this->tap($tenant, "treply:{$ticket->id}", self::CHANNEL);
        $this->channelPost($tenant, 'برطرف شد');

        $before = $this->bodies($this->tap($tenant, "aticket:{$ticket->id}", self::CHANNEL));
        $this->assertStringContainsString('👨‍💻 شما', $before);
        $this->assertStringContainsString(' ✓', $before);
        $this->assertStringNotContainsString(' ✓✓', $before, 'unread until the customer opens it');

        $ticket->markReadBy('user');
        $after = $this->bodies($this->tap($tenant, "aticket:{$ticket->id}", self::CHANNEL));
        $this->assertStringContainsString(' ✓✓', $after);
    }
}
