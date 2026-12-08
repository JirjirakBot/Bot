<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What the bot may say in a room full of people, which is: only what was addressed to it.
 *
 * A shop adds its bot to a channel or group — as the required-join channel, as the notify channel, or
 * just to have it there — and the bot answered every message it could not route with «برای شروع دستور
 * /start را بزنید». In front of everybody. For as long as anyone kept talking:
 *
 *     «ربات رو داخل کانالم اد کرد. هر چند دقیقه یکبار پیام میذاره تو کانال که دکمه شروع رو بزنید.»
 *
 * The line between «reply» and «interrupt» is the chat type, and it is the only thing separating a
 * helpful hint in a private chat from a bot talking over its own shop's channel.
 *
 * The other half of the same guard is that a group is still where an ADMIN answers a ticket from the
 * notify channel, so an armed step must keep working there — silence cannot be blanket.
 */
class GroupSilenceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 4400;

    private const GROUP = -1002233445566;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'silence', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SIL', 'bot_username' => 'silbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** A message in a chat of the given type, and everything the bot said in reply. */
    private function say(Tenant $tenant, string $text, string $chatType, int $from = self::CUSTOMER): string
    {
        $chatId = $chatType === 'private' ? $from : self::GROUP;

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => random_int(1, 9999), 'date' => 1000,
                'chat' => ['id' => $chatId, 'type' => $chatType, 'title' => 'کانال فروش'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'text' => $text,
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

    private function arm(Tenant $tenant, int $telegramId, string $awaiting): BotUser
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
        $user->forceFill(['meta' => array_merge($user->meta ?? [], ['awaiting' => $awaiting])])->save();

        return $user;
    }

    // ── silence ──────────────────────────────────────────────────────────

    public function test_ordinary_chatter_in_a_group_gets_no_answer_at_all(): void
    {
        $tenant = $this->shop();

        foreach (['group', 'supergroup', 'channel'] as $type) {
            $this->assertSame('', $this->say($tenant, 'سلام بچه‌ها', $type),
                "the bot must not talk over a {$type}");
        }
    }

    public function test_the_same_message_in_a_private_chat_still_gets_the_hint(): void
    {
        // The hint is right where it was written for: one person, talking to the bot, who has no idea
        // what to do next.
        $tenant = $this->shop();

        $this->assertStringContainsString('/start', $this->say($tenant, 'سلام', 'private'));
    }

    public function test_a_bottom_menu_label_typed_in_a_group_is_not_treated_as_a_tap(): void
    {
        // Worse than noise: it would publish the sender's own wallet screen — balance included — to
        // everyone in the room.
        $tenant = $this->shop();
        ReplyMenu::setEnabled($tenant, true);

        $body = $this->say($tenant->fresh(), '👛 کیف پول', 'supergroup');

        $this->assertSame('', $body);
    }

    public function test_a_receipt_reminder_is_not_published_to_a_group(): void
    {
        $tenant = $this->shop();
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        // A LIVE card payment, because that is now what the marker has to resolve to — see
        // test_a_stale_awaiting_payment_marker_does_not_redirect_every_message below.
        $user->forceFill(['meta' => ['awaiting_payment' => $this->pendingCardPayment($tenant, $user)->id]])->save();

        $this->assertSame('', $this->say($tenant, 'واریز کردم', 'group'));
        $this->assertStringContainsString('عکس', $this->say($tenant, 'واریز کردم', 'private'), 'but the buyer is still told');
    }

    /**
     * The marker is not the question — the payment is.
     *
     * `awaiting_payment` is cleared on «انصراف» and on a filed receipt, and on nothing else: an
     * approved, rejected, expired or purged payment leaves it behind for ever, and this branch read
     * the bare key. A customer whose card payment closed months ago had every ordinary sentence
     * answered with «فقط یک عکس از رسید بفرستید» and swallowed — `awaiting` has a 30-minute TTL and
     * this had none.
     */
    public function test_a_stale_awaiting_payment_marker_does_not_redirect_every_message(): void
    {
        $tenant = $this->shop();
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        // The payment this marker names was confirmed and is long gone from the pending queue.
        $payment = $this->pendingCardPayment($tenant, $user);
        $payment->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
        $user->forceFill(['meta' => ['awaiting_payment' => $payment->id]])->save();

        $said = $this->say($tenant, 'سلام', 'private');

        $this->assertStringNotContainsString('عکس', $said, 'a closed payment must not claim the message');
        $this->assertStringContainsString('/start', $said, 'and the ordinary answer takes over');

        // …and the dead marker is dropped, so it cannot redirect the NEXT message either.
        $this->assertNull($user->fresh()->meta['awaiting_payment'] ?? null);
    }

    /** A pending card payment on a pending order for this buyer — what the marker must resolve to. */
    private function pendingCardPayment(Tenant $tenant, BotUser $user): Payment
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ]);

        return Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id,
            'rail' => 'card', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ]);
    }

    public function test_a_stale_step_nobody_claims_says_nothing_in_a_group(): void
    {
        // `awaiting` set to something no router knows is a leftover state, and announcing it in a
        // group is the same spam by another route.
        $tenant = $this->shop();
        $this->arm($tenant, self::CUSTOMER, 'somethingnobodyroutes');

        $this->assertSame('', $this->say($tenant, 'یه چیزی', 'supergroup'));
    }

    // ── and what must still work there ───────────────────────────────────

    public function test_an_admin_can_still_answer_a_ticket_from_the_group(): void
    {
        // The reason the silence is not blanket: the notify channel is where tickets are answered.
        $tenant = $this->shop();
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'subject' => 'کمک', 'status' => 'open',
        ]);
        $this->arm($tenant, self::ADMIN, "treply:{$ticket->id}");

        $body = $this->say($tenant, 'بررسی شد', 'supergroup', self::ADMIN);

        $this->assertStringContainsString((string) self::CUSTOMER, $body, 'the customer was answered');
        // One message on the ticket: the admin's reply. (The fixture opens the ticket without a first
        // message, so this counts what the reply added.)
        $this->assertSame(1, $ticket->fresh()->messages()->count(), 'and the reply is on the ticket');
    }

    public function test_a_step_waiting_in_a_group_still_says_what_it_wants(): void
    {
        // An admin mid-reply who sends a sticker has to be told, in the chat they are standing in.
        $tenant = $this->shop();
        $this->arm($tenant, self::ADMIN, 'treply:1');

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 77,
            'message' => [
                'message_id' => 5, 'date' => 1000,
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'g'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'sticker' => ['file_id' => 'x', 'file_unique_id' => 'y', 'width' => 1, 'height' => 1, 'is_animated' => false, 'is_video' => false, 'type' => 'regular'],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        $this->assertStringContainsString('متنی', $out);
    }
}
