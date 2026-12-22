<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Bot\Screens\RaffleAdminScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Support\BroadcastButton;
use App\Support\PostChannels;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramAnswers;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📢 انتشار در کانال» on a raffle: pick one of the shop's channels (or ➕ connect one), see the post,
 * publish it with a join button that works for a follower who has never opened the bot — and be told
 * in Persian when the bot is not an admin there or may not post.
 */
class RaffleChannelPostTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7601;

    private const CHANNEL = -1001234567890;

    private Tenant $tenant;

    /** @var list<array{0:string,1:array<string,mixed>}> the last dispatch's API calls */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->tenant = Tenant::create([
            'slug' => 'rafch', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RFC', 'bot_username' => 'rafchbot',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
            ],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    // ── the card and the list ───────────────────────────────────────────

    public function test_an_open_raffle_offers_the_channel_post_and_a_draft_does_not(): void
    {
        $open = $this->raffle();
        $draft = $this->raffle(['status' => Raffle::DRAFT]);

        $this->assertStringContainsString("arafch:{$open->id}", $this->tap("araf:{$open->id}"));
        $this->assertStringNotContainsString("arafch:{$draft->id}", $this->tap("araf:{$draft->id}"));
    }

    public function test_the_list_shows_every_channel_the_shop_has_with_an_add_button(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['channels' => ['@shopnews']])]);
        $raffle = $this->raffle();

        $out = $this->tap("arafch:{$raffle->id}");

        $this->assertStringContainsString("arafchpick:{$raffle->id}:c_".self::CHANNEL, $out);
        $this->assertStringContainsString("arafchpick:{$raffle->id}:u_shopnews", $out, 'a forced-join channel is offered too');
        $this->assertStringContainsString("arafchadd:{$raffle->id}", $out);
        $this->assertStringContainsString('کانال اصلی', $out);
    }

    public function test_a_very_long_announcement_stays_within_telegrams_limit_and_keeps_the_join_line(): void
    {
        $raffle = $this->raffle(['description' => str_repeat('توضیح بلند قرعه‌کشی. ', 400)]);

        $text = RaffleAdminScreen::announcement($raffle->fresh());

        $this->assertLessThanOrEqual(RaffleAdminScreen::ANNOUNCEMENT_MAX, mb_strlen($text), 'Telegram refuses a message over 4096');
        $this->assertStringContainsString('برای شرکت، دکمهٔ زیر را بزنید', $text, 'the description ate the join line');
    }

    public function test_a_raffle_that_is_not_taking_entries_cannot_be_posted(): void
    {
        $raffle = $this->raffle(['status' => Raffle::CLOSED]);

        $out = $this->tap("arafch:{$raffle->id}");

        $this->assertStringContainsString('فقط قرعه‌کشیِ در حال ثبت‌نام', $out);
        $this->assertStringNotContainsString('arafchpick', $out);
    }

    public function test_picking_a_channel_shows_the_post_before_anything_is_published(): void
    {
        $raffle = $this->raffle(['title' => 'جشن یلدا']);

        $out = $this->tap("arafchpick:{$raffle->id}:c_".self::CHANNEL);

        $this->assertStringContainsString('جشن یلدا', $out);
        $this->assertStringContainsString("arafchok:{$raffle->id}:c_".self::CHANNEL, $out);
        $this->assertNull($this->sentTo(self::CHANNEL), 'nothing was posted yet');
    }

    public function test_a_channel_that_is_gone_is_refused_and_the_list_is_drawn_again(): void
    {
        $raffle = $this->raffle();

        $out = $this->tap("arafchok:{$raffle->id}:c_-100999");

        $this->assertStringContainsString('دیگر در دسترس نیست', $out);
        $this->assertNull($this->sentTo(-100999));
    }

    // ── publishing ──────────────────────────────────────────────────────

    public function test_publishing_posts_the_announcement_with_a_join_link_into_the_bot(): void
    {
        $raffle = $this->raffle(['title' => 'جشن یلدا']);

        $out = $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL, [$this->me(), $this->adminMember(true), $this->posted(55)]);

        $post = $this->sentTo(self::CHANNEL);
        $this->assertNotNull($post, 'the post went to the channel');
        $this->assertStringContainsString('جشن یلدا', $post['text']);
        $button = $post['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame("https://t.me/rafchbot?start=raffle_{$raffle->id}", $button['url'] ?? null);
        $this->assertArrayNotHasKey('callback_data', $button, 'a callback is dead in a follower\'s hands');

        $this->assertStringContainsString('منتشر شد', $out);
        $this->assertStringContainsString('https://t.me/c/1234567890/55', $out);
        $this->assertTrue(AuditLog::where('action', 'raffle.posted_to_channel')->exists());
    }

    public function test_a_double_tap_publishes_once(): void
    {
        $raffle = $this->raffle();
        $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL, [$this->me(), $this->adminMember(true), $this->posted(55)]);

        $out = $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL);

        $this->assertNull($this->sentTo(self::CHANNEL), 'the second tap posted nothing');
        $this->assertStringContainsString('در حال انتشار', $out);
    }

    public function test_a_bot_that_is_not_an_admin_of_the_channel_is_told_so_in_persian(): void
    {
        $raffle = $this->raffle();

        $out = $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL, [
            $this->me(),
            $this->ok(['status' => 'member', 'user' => ['id' => 777, 'is_bot' => true, 'first_name' => 'Bot']]),
        ]);

        $this->assertNull($this->sentTo(self::CHANNEL));
        $this->assertStringContainsString('ربات در این کانال ادمین نیست', $out);
        $this->assertStringContainsString("arafchok:{$raffle->id}:c_".self::CHANNEL, $out, 'with a way to try again once fixed');
    }

    public function test_an_admin_bot_without_the_right_to_post_is_told_so(): void
    {
        $raffle = $this->raffle();

        $out = $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL, [$this->me(), $this->adminMember(false)]);

        $this->assertNull($this->sentTo(self::CHANNEL));
        $this->assertStringContainsString('اجازهٔ «ارسال پیام» ندارد', $out);
    }

    public function test_a_post_telegram_refuses_is_explained_rather_than_reported_as_sent(): void
    {
        $raffle = $this->raffle();

        $out = $this->tap("arafchok:{$raffle->id}:c_".self::CHANNEL, [
            $this->me(), $this->adminMember(true),
            new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: not enough rights to send text messages to the chat'])),
        ]);

        $this->assertStringContainsString('منتشر نشد', $out);
        $this->assertStringContainsString('ربات باید ادمین کانال باشد', $out);
        $this->assertStringNotContainsString('✅ پست قرعه‌کشی منتشر شد', $out);
        $this->assertFalse(AuditLog::where('action', 'raffle.posted_to_channel')->exists());
    }

    // ── ➕ connecting a channel from the raffle ─────────────────────────

    public function test_a_channel_connected_from_the_raffle_is_offered_for_its_post(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['post_channels' => []])]);
        $raffle = $this->raffle();

        $this->tap("arafchadd:{$raffle->id}");
        $this->assertSame("cpcapture:{$raffle->id}", $this->admin()->meta['awaiting'] ?? null);

        $out = $this->forwardFromChannel([$this->me(), $this->adminMember(true)]);

        $this->assertSame([['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']], PostChannels::saved($this->tenant->fresh()));
        $this->assertStringContainsString("arafchpick:{$raffle->id}:c_".self::CHANNEL, $out);
        $this->assertEmpty($this->admin()->meta['post_targets'] ?? [], 'the post screen\'s own selection is left alone');
        $this->assertNull($this->admin()->meta['awaiting'] ?? null);
    }

    public function test_a_forwarded_photo_post_connects_the_channel_too_and_is_not_taken_for_a_receipt(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['post_channels' => []])]);
        $raffle = $this->raffle();
        $this->tap("arafchadd:{$raffle->id}");

        // Most channel posts carry a picture; the receipt handler owns photos, so the capture has to
        // take it first.
        $out = $this->dispatch(['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'photo' => [['file_id' => 'AgPost', 'file_unique_id' => 'u1', 'width' => 800, 'height' => 600]],
            'forward_origin' => [
                'type' => 'channel', 'date' => 1000, 'message_id' => 12,
                'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'کانال اصلی'],
            ],
        ]], [$this->me(), $this->adminMember(true)]);

        $this->assertSame([['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']], PostChannels::saved($this->tenant->fresh()));
        $this->assertStringContainsString("arafchpick:{$raffle->id}:c_".self::CHANNEL, $out);
    }

    public function test_a_group_posted_in_while_armed_from_the_raffle_is_offered_for_its_post(): void
    {
        $raffle = $this->raffle();
        $this->tap("arafchadd:{$raffle->id}");

        $this->dispatch(['message' => [
            'message_id' => 5, 'date' => 1000,
            'chat' => ['id' => -1004444, 'type' => 'supergroup', 'title' => 'گروه فروش'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => 'اینجا',
        ]], [$this->me(), $this->adminMember(true), $this->posted(9)]);

        $this->assertContains(['chat_id' => -1004444, 'title' => 'گروه فروش'], PostChannels::saved($this->tenant->fresh()));
        $offer = collect($this->calls)->first(fn ($c) => $c[0] === 'sendMessage' && (int) ($c[1]['chat_id'] ?? 0) === self::ADMIN);
        $this->assertNotNull($offer);
        $this->assertStringContainsString("arafchpick:{$raffle->id}:c_-1004444", json_encode($offer[1]));
    }

    public function test_connecting_a_channel_the_bot_cannot_post_in_keeps_the_raffle_step_armed(): void
    {
        $raffle = $this->raffle();
        $this->tap("arafchadd:{$raffle->id}");

        $out = $this->forwardFromChannel([$this->me(), $this->adminMember(false)]);

        $this->assertStringContainsString('ارسال پیام', $out);
        $this->assertSame("cpcapture:{$raffle->id}", $this->admin()->meta['awaiting'] ?? null);
    }

    public function test_cancelling_the_add_step_goes_back_to_the_raffles_channel_list(): void
    {
        $raffle = $this->raffle();
        $this->tap("arafchadd:{$raffle->id}");

        $this->assertSame("arafch:{$raffle->id}", app(CancelRouter::class)->destination("cpcapture:{$raffle->id}", true));
        $this->assertSame('admin:chanpost', app(CancelRouter::class)->destination('cpcapture', true), 'the post screen\'s own step is unchanged');

        $out = $this->tap('cancel');
        $this->assertStringContainsString("arafchpick:{$raffle->id}", $out);
        $this->assertNull($this->admin()->meta['awaiting'] ?? null);
    }

    // ── the follower's tap ──────────────────────────────────────────────

    public function test_the_join_link_enters_a_follower_who_never_opened_the_bot(): void
    {
        $raffle = $this->raffle(['title' => 'جشن یلدا']);

        $out = $this->type('/start raffle_'.$raffle->id, 9901);

        $user = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', 9901)->first();
        $this->assertNotNull($user);
        $this->assertTrue(RaffleEntry::where('raffle_id', $raffle->id)->where('bot_user_id', $user->id)->exists());
        $this->assertStringContainsString('ثبت‌نام شدید', $out, 'told in the chat, since there is no tap to alert on');
    }

    public function test_the_join_link_of_a_closed_raffle_says_so_and_enters_nobody(): void
    {
        $raffle = $this->raffle(['status' => Raffle::CLOSED]);

        $out = $this->type('/start raffle_'.$raffle->id, 9902);

        $this->assertSame(0, RaffleEntry::where('raffle_id', $raffle->id)->count());
        $this->assertStringContainsString('بسته', $out);
    }

    public function test_the_raffle_button_is_a_link_only_where_it_is_posted_outside_the_bot(): void
    {
        $raw = ['kind' => 'raffle', 'id' => 12, 'label' => '🎟 شرکت در قرعه‌کشی'];

        $this->assertSame('https://t.me/rafchbot?start=raffle_12', BroadcastButton::make($raw, 'rafchbot')->url);
        $this->assertSame('rafjoin:12', BroadcastButton::make($raw)->callback_data, 'the in-bot announcement still joins on the tap');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function raffle(array $attrs = []): Raffle
    {
        return Raffle::create(array_merge([
            'tenant_id' => $this->tenant->id, 'title' => 'قرعه‌کشی '.uniqid(), 'status' => Raffle::OPEN,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]],
            'conditions' => [], 'ends_at' => now()->addDays(3), 'opened_at' => now(),
        ], $attrs));
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** @param  list<Response>  $responses */
    private function dispatch(array $payload, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $this->tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999)] + $payload));

        $this->calls = [];
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $this->calls[] = [basename($r['request']->getUri()->getPath()), TelegramRequests::decode($r['request'])];
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return json_decode('"'.addcslashes($out, "\"\n").'"') ?? $out;
    }

    /** @param  list<Response>  $responses */
    private function tap(string $data, array $responses = [], int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]], $responses);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'F'],
        ] + (str_starts_with($text, '/') ? ['entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(strtok($text, ' '))]]] : [])]);
    }

    /** @param  list<Response>  $responses */
    private function forwardFromChannel(array $responses): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => 'پست قبلی',
            'forward_origin' => [
                'type' => 'channel', 'date' => 1000, 'message_id' => 12,
                'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'کانال اصلی'],
            ],
        ]], $responses);
    }

    /** @return array<string, mixed>|null the last dispatch's message to that chat */
    private function sentTo(int $chatId): ?array
    {
        foreach ($this->calls as [$method, $body]) {
            if ($method === 'sendMessage' && (string) ($body['chat_id'] ?? '') === (string) $chatId) {
                if (is_string($body['reply_markup'] ?? null)) {
                    $body['reply_markup'] = json_decode($body['reply_markup'], true);
                }

                return $body;
            }
        }

        return null;
    }

    private function me(): Response
    {
        return $this->ok(TelegramAnswers::getMe(['id' => 777, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'rafchbot']));
    }

    private function adminMember(bool $canPost): Response
    {
        return $this->ok([
            'status' => 'administrator',
            'user' => ['id' => 777, 'is_bot' => true, 'first_name' => 'Bot'],
            'can_be_edited' => false, 'is_anonymous' => false, 'can_manage_chat' => true,
            'can_delete_messages' => true, 'can_manage_video_chats' => true,
            'can_restrict_members' => true, 'can_promote_members' => false,
            'can_change_info' => true, 'can_invite_users' => true,
            'can_send_welcome_messages' => false,
            'can_post_messages' => $canPost,
        ]);
    }

    private function posted(int $messageId): Response
    {
        return $this->ok(['message_id' => $messageId, 'date' => 1000, 'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'کانال اصلی']]);
    }

    private function ok(array $result): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => $result]));
    }
}
