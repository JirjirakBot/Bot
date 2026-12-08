<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\ChatScope;
use App\Support\CustomerNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A ticket answered from inside a forum topic — and why the customer never got it.
 *
 * Nutgram fills the omitted parameters of every send from the CURRENT update: `chat_id`, and with it
 * `message_thread_id`. Right for «reply where you were spoken to», silently wrong for the other case:
 * a handler that names a DIFFERENT chat_id still inherited the thread id of the chat the admin was
 * standing in. A shop that runs its ticket notifications into a supergroup with topics therefore had
 * every reply refused —
 *
 *     400 Bad Request: message thread not found
 *
 * — because a private chat has no topics. And the bot told the seller «the customer has probably
 * blocked the bot», so the one person who could have noticed was told the opposite of the truth.
 *
 * Three things are pinned here. The topic id must not leave its chat; a delivery failure must be
 * reported with the reason Telegram actually gave; and — the correction that followed — a topic id the
 * CALLER chose must survive, because the notify channels deliver into one on purpose. Taking those
 * away too put every sale alert and receipt into the group's General topic, which reads exactly like
 * the notifications having stopped.
 */
class ForumTopicReplyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5150;

    /** The supergroup the shop answers tickets in. */
    private const GROUP = -1002233445566;

    private const TOPIC = 77;

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'forum', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TOPIC', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function ticketFrom(Tenant $tenant): Ticket
    {
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C',
        ]);

        return Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => 'کمک', 'status' => 'open',
        ]);
    }

    /**
     * An admin typing inside a forum topic: the update carries the group's chat AND its thread id,
     * which is what Nutgram then copies onto every send the handler makes.
     *
     * @return list<array<string,mixed>> the decoded body of each API call
     */
    private function typeInTopic(Tenant $tenant, string $text, string $awaiting): array
    {
        $admin = BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN],
            ['first_name' => 'A'],
        );
        $admin->forceFill(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting])])->save();

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 9, 'date' => 1000,
                'message_thread_id' => self::TOPIC,
                'is_topic_message' => true,
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'پشتیبانی و تیکت‌ها'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ], Update::class));

        $bodies = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $bodies[] = TelegramRequests::decode($r['request']) ?: [];
            }
        }

        return $bodies;
    }

    // ── the leak ─────────────────────────────────────────────────────────

    public function test_a_ticket_reply_written_in_a_topic_reaches_the_customer_without_it(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticketFrom($tenant);

        $bodies = $this->typeInTopic($tenant, 'سلام، بررسی شد', "treply:{$ticket->id}");

        $toCustomer = collect($bodies)->first(fn (array $b) => (string) ($b['chat_id'] ?? '') === (string) self::CUSTOMER);
        $this->assertNotNull($toCustomer, 'the reply never left for the customer');
        $this->assertArrayNotHasKey('message_thread_id', $toCustomer,
            'a private chat has no topics — Telegram refuses the whole send');
        $this->assertStringContainsString('بررسی شد', (string) $toCustomer['text']);
    }

    public function test_the_answer_to_the_admin_stays_in_the_topic_they_wrote_in(): void
    {
        // The other half: stripping the thread everywhere would drop the admin's own confirmation into
        // the group's General topic instead of the conversation they are having.
        $tenant = $this->shop();
        $ticket = $this->ticketFrom($tenant);

        $bodies = $this->typeInTopic($tenant, 'سلام', "treply:{$ticket->id}");

        $toGroup = collect($bodies)->first(fn (array $b) => (string) ($b['chat_id'] ?? '') === (string) self::GROUP);
        $this->assertNotNull($toGroup);
        $this->assertSame(self::TOPIC, (int) ($toGroup['message_thread_id'] ?? 0));
    }

    public function test_an_admin_message_to_a_customer_carries_no_topic_either(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 6161, 'first_name' => 'D',
        ]);

        $bodies = $this->typeInTopic($tenant, 'یک پیام', "ausmsg:{$customer->id}");

        $toCustomer = collect($bodies)->first(fn (array $b) => (string) ($b['chat_id'] ?? '') === '6161');
        $this->assertNotNull($toCustomer);
        $this->assertArrayNotHasKey('message_thread_id', $toCustomer);
    }

    // ── the normalizer on its own ────────────────────────────────────────

    public function test_the_topic_is_kept_for_the_chat_it_belongs_to_and_dropped_for_any_other(): void
    {
        $bot = Nutgram::fake();
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                // `is_topic_message` is what makes this an inherited thread rather than a chosen one:
                // Nutgram reports messageThreadId() only for a real topic message, and that is the
                // value a send with no thread of its own picks up.
                'message_id' => 1, 'date' => 1000, 'message_thread_id' => self::TOPIC, 'is_topic_message' => true,
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'text' => 'x',
            ],
        ], Update::class));

        $same = ChatScope::normalizeRequest(
            ['json' => ['chat_id' => self::GROUP, 'message_thread_id' => self::TOPIC, 'text' => 'x']],
            $bot,
        );
        $this->assertSame(self::TOPIC, $same['json']['message_thread_id']);

        $elsewhere = ChatScope::normalizeRequest(
            ['json' => ['chat_id' => self::CUSTOMER, 'message_thread_id' => self::TOPIC, 'text' => 'x']],
            $bot,
        );
        $this->assertArrayNotHasKey('message_thread_id', $elsewhere['json']);
        $this->assertSame('x', $elsewhere['json']['text'], 'nothing else is touched');

        // A caption upload takes the same route through multipart.
        $upload = ChatScope::normalizeRequest(['multipart' => [
            ['name' => 'chat_id', 'contents' => (string) self::CUSTOMER],
            ['name' => 'message_thread_id', 'contents' => (string) self::TOPIC],
            ['name' => 'caption', 'contents' => 'c'],
        ]], $bot);
        $names = array_map(fn ($p) => $p['name'], $upload['multipart']);
        $this->assertNotContains('message_thread_id', $names);
        $this->assertContains('caption', $names);
    }

    public function test_a_request_with_no_incoming_chat_is_left_alone(): void
    {
        // A job or a cron builds its own bot with no update behind it, so nothing was inherited and
        // there is nothing to strip — including an explicit thread the caller meant.
        $bot = Nutgram::fake();

        $out = ChatScope::normalizeRequest(
            ['json' => ['chat_id' => self::GROUP, 'message_thread_id' => self::TOPIC]],
            $bot,
        );

        $this->assertSame(self::TOPIC, $out['json']['message_thread_id']);
    }

    public function test_a_topic_the_caller_chose_is_left_alone(): void
    {
        // The notify channels are the reason this distinction exists: «فروش» is thread 7 of the shop's
        // group and «گزارش‌ها» is thread 14, and those sends are triggered by a CUSTOMER's action — so
        // their target chat is never the chat the update came from. Stripping their thread would put
        // every sale alert and every receipt in the group's General topic.
        $bot = Nutgram::fake();
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                'text' => 'خرید',
            ],
        ], Update::class));

        $out = ChatScope::normalizeRequest(
            ['json' => ['chat_id' => self::GROUP, 'message_thread_id' => 7, 'text' => 'sale alert']],
            $bot,
        );

        $this->assertSame(7, $out['json']['message_thread_id'], 'the seller chose that topic');
    }

    public function test_a_chosen_topic_survives_even_from_inside_another_topic(): void
    {
        // An admin standing in the tickets topic answers a ticket; the sale alert that a later step
        // fires still belongs in the sales topic, not in whichever one they happened to be reading.
        $bot = Nutgram::fake();
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000, 'message_thread_id' => 10, 'is_topic_message' => true,
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'text' => 'x',
            ],
        ], Update::class));

        $out = ChatScope::normalizeRequest(
            ['json' => ['chat_id' => -1009999999999, 'message_thread_id' => 7, 'text' => 'sale']],
            $bot,
        );

        $this->assertSame(7, $out['json']['message_thread_id']);
    }

    public function test_a_receipt_upload_keeps_the_topic_it_is_addressed_to(): void
    {
        // The multipart path: a receipt photo is delivered into the review topic by file upload.
        $bot = Nutgram::fake();
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
                'text' => 'x',
            ],
        ], Update::class));

        $out = ChatScope::normalizeRequest(['multipart' => [
            ['name' => 'chat_id', 'contents' => (string) self::GROUP],
            ['name' => 'message_thread_id', 'contents' => '5'],
            ['name' => 'caption', 'contents' => 'receipt'],
        ]], $bot);

        $names = array_map(fn ($p) => $p['name'], $out['multipart']);
        $this->assertContains('message_thread_id', $names, 'the review topic was chosen, not inherited');
    }

    // ── and the message that hid it ──────────────────────────────────────

    public function test_a_failure_is_reported_with_the_reason_telegram_gave(): void
    {
        // «احتمالاً بلاک کرده» was a guess, and for months it was the wrong one. Blocked is claimed
        // only when Telegram says so; everything else is quoted, because an unrecognised refusal is
        // either a bug here or something only the seller can fix.
        $this->assertSame('کاربر ربات را بلاک کرده است.', CustomerNotice::reason('Forbidden: bot was blocked by the user'));
        $this->assertStringContainsString('استارت', CustomerNotice::reason('Bad Request: chat not found'));
        $this->assertStringContainsString(
            'message thread not found',
            CustomerNotice::reason('Bad Request: message thread not found'),
            'the refusal that started this must reach the seller in Telegram\'s own words',
        );
    }

    public function test_a_customer_with_no_telegram_id_is_named_as_the_reason(): void
    {
        $this->assertNotNull(CustomerNotice::deliver(Nutgram::fake(), null, 'x'));
    }
}
