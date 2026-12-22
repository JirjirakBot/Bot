<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ChannelPostJob;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramAnswers;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Premium emoji in a CHANNEL post — «ایموجی پریمیوم توی دکمه‌ی پست کانال می‌پره».
 *
 * Telegram allows custom emoji (text entities and a button's `icon_custom_emoji_id`) to a bot with a
 * Fragment username, or — only in private, group and supergroup chats — to a bot whose owner has
 * Premium. In a channel the second kind is silently degraded: text falls back to the glyph, the
 * button icon is dropped. Lifting the emoji into the icon had already removed the glyph from the
 * label, so the channel's button came out with no emoji at all. These tests pin the channel rule.
 */
class ChannelPremiumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '5368324170671202286';

    private const TAG = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>';

    private const ADMIN = 900;

    private const CHANNEL = -1001234567890;

    private function shop(bool $channel = false): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'ce'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CE', 'bot_username' => 'cebot',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
            ],
        ]);
        PremiumEmoji::save($tenant, enabled: true, channel: $channel, library: [
            'fire' => ['id' => self::ID, 'fallback' => '🔥'],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant->fresh();
    }

    /** @return array<string,mixed> */
    private function request(Tenant $tenant, string $label, string $text = 'سلام '.self::TAG): array
    {
        $markup = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton($label, url: 'https://t.me/x'));

        return PremiumEmoji::normalizeRequest(['json' => ['text' => $text, 'reply_markup' => $markup]], 'sendMessage', $tenant)['json'];
    }

    // ── the normalizer ──────────────────────────────────────────────────

    public function test_in_a_channel_an_owner_premium_shop_keeps_the_glyph_in_the_button(): void
    {
        $tenant = $this->shop();

        $out = PremiumEmoji::inChannel(fn () => $this->request($tenant, self::TAG.' خرید'));

        $button = $out['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('🔥 خرید', $button->text, 'the glyph stays where a follower can see it');
        $this->assertNull($button->icon_custom_emoji_id, 'no icon Telegram would drop in a channel');
        $this->assertSame('سلام 🔥', $out['text'], 'text falls back to the glyph too');
        $this->assertArrayNotHasKey('parse_mode', $out);
    }

    public function test_a_library_glyph_is_not_lifted_out_of_a_channel_button_either(): void
    {
        $tenant = $this->shop();

        $out = PremiumEmoji::inChannel(fn () => $this->request($tenant, '🔥 خرید', 'سلام 🔥'));

        $button = $out['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('🔥 خرید', $button->text);
        $this->assertNull($button->icon_custom_emoji_id);
    }

    public function test_a_shop_with_a_fragment_username_keeps_premium_in_the_channel(): void
    {
        $tenant = $this->shop(channel: true);

        $out = PremiumEmoji::inChannel(fn () => $this->request($tenant, self::TAG.' خرید'));

        $button = $out['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('خرید', $button->text);
        $this->assertSame(self::ID, $button->icon_custom_emoji_id);
        $this->assertSame('HTML', $out['parse_mode']);
        $this->assertStringContainsString('tg-emoji', $out['text']);
    }

    public function test_outside_a_channel_nothing_changes(): void
    {
        $tenant = $this->shop();

        $out = $this->request($tenant, self::TAG.' خرید');

        $button = $out['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('خرید', $button->text);
        $this->assertSame(self::ID, $button->icon_custom_emoji_id, 'private chats still get the premium icon');
    }

    public function test_the_channel_scope_closes_even_when_the_send_throws(): void
    {
        try {
            PremiumEmoji::inChannel(fn () => throw new RuntimeException('telegram said no'));
        } catch (RuntimeException) {
        }

        $this->assertFalse(PremiumEmoji::sendingToChannel(), 'a failed channel send must not leak into the next private message');

        PremiumEmoji::inChannel(fn () => PremiumEmoji::inChannel(fn () => null));
        $this->assertFalse(PremiumEmoji::sendingToChannel(), 'nested scopes unwind');
    }

    public function test_the_channel_switch_survives_every_other_save(): void
    {
        $tenant = $this->shop(channel: true);

        PremiumEmoji::save($tenant, auto: false);
        PremiumEmoji::save($tenant, keepPosition: true);
        PremiumEmoji::save($tenant, library: []);
        PremiumEmoji::save($tenant, enabled: false);

        $this->assertTrue(PremiumEmoji::inChannels($tenant->fresh()));
    }

    public function test_only_a_post_that_would_lose_premium_emoji_is_flagged(): void
    {
        $plain = $this->shop();
        $fragment = $this->shop(channel: true);

        $this->assertTrue(PremiumEmoji::degradesInChannel($plain, 'سلام '.self::TAG));
        $this->assertTrue(PremiumEmoji::degradesInChannel($plain, 'سلام', [':fire: خرید']), 'a shortcode on a button');
        $this->assertTrue(PremiumEmoji::degradesInChannel($plain, 'سلام 🔥'), 'a glyph the library would swap in');
        $this->assertFalse(PremiumEmoji::degradesInChannel($plain, 'سلام ✅', ['خرید']), 'nothing premium in it');
        $this->assertFalse(PremiumEmoji::degradesInChannel($fragment, 'سلام '.self::TAG), 'a Fragment bot loses nothing');
    }

    // ── end to end: the job and the composer ────────────────────────────

    public function test_the_published_post_carries_the_glyph_on_its_button(): void
    {
        $bot = $this->runJob($this->shop(), [$this->ok(TelegramAnswers::getChat(['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'ک']))]);

        $button = $this->postedButton($bot);
        $this->assertSame('🔥 کانال ما', $button['text']);
        $this->assertArrayNotHasKey('icon_custom_emoji_id', $button);
        $this->assertFalse(PremiumEmoji::sendingToChannel());
    }

    /**
     * «Post to channels» can target a notification chat, often a forum SUPERGROUP — where an
     * owner-Premium bot may send premium emoji. Telegram is asked what the chat is.
     */
    public function test_a_supergroup_target_keeps_the_premium_icon(): void
    {
        $bot = $this->runJob($this->shop(), [$this->ok(TelegramAnswers::getChat(['id' => self::CHANNEL, 'type' => 'supergroup', 'title' => 'گروه', 'is_forum' => true]))]);

        $button = $this->postedButton($bot);
        $this->assertSame('کانال ما', $button['text']);
        $this->assertSame(self::ID, $button['icon_custom_emoji_id']);
    }

    /** Telegram not answering what the chat is: treated as a channel, the side that cannot go blank. */
    public function test_an_unknown_chat_type_is_treated_as_a_channel(): void
    {
        $failed = new Response(400, ['Content-Type' => 'application/json'], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']));

        $button = $this->postedButton($this->runJob($this->shop(), [$failed]));

        $this->assertSame('🔥 کانال ما', $button['text']);
        $this->assertArrayNotHasKey('icon_custom_emoji_id', $button);
    }

    /** A Fragment shop keeps its icons in channels, and is not asked an extra question per channel. */
    public function test_a_fragment_shop_posts_its_icon_without_asking_the_chat_type(): void
    {
        $bot = $this->runJob($this->shop(channel: true), []);

        $this->assertSame([], $this->sends($this->history($bot), 'getChat'));
        $this->assertSame(self::ID, $this->postedButton($bot)['icon_custom_emoji_id']);
    }

    /**
     * No bot at all: the admin cannot be told through it, so the post that never left is logged
     * rather than silently dropped.
     */
    public function test_a_post_whose_bot_cannot_be_built_is_logged(): void
    {
        $tenant = $this->shop();
        Exceptions::fake();
        BotFactory::fakeUsing(fn () => throw new RuntimeException('token rejected'));
        TelegramSender::flushBots();

        try {
            (new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'ک']], 'سلام', adminChatId: self::ADMIN))->handle();
        } finally {
            BotFactory::fakeUsing(null);
        }

        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), "channel post for tenant {$tenant->id} not sent"));
    }

    /** Runs the real job for one channel and one premium-labelled button. */
    private function runJob(Tenant $tenant, array $before): Nutgram
    {
        $bot = Nutgram::fake(responses: [
            ...$before,
            $this->ok(['message_id' => 42, 'date' => 1000, 'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'ک'], 'text' => 'x']),
        ]);
        BotFactory::fakeUsing(function () use ($bot, $tenant) {
            BotFactory::normalizeOutgoing($bot, $tenant);

            return $bot;
        });
        TelegramSender::flushBots();

        try {
            (new ChannelPostJob($tenant->id, [['id' => self::CHANNEL, 'title' => 'ک']], 'سلام '.self::TAG,
                button: [['kind' => 'url', 'label' => self::TAG.' کانال ما', 'url' => 'https://t.me/x']]))->handle();
        } finally {
            BotFactory::fakeUsing(null);
        }

        return $bot;
    }

    /** @return array<string,mixed> */
    private function postedButton(Nutgram $bot): array
    {
        $body = TelegramRequests::decodeOf($this->sends($this->history($bot), 'sendMessage')[0]);
        $markup = is_string($body['reply_markup']) ? json_decode($body['reply_markup'], true) : $body['reply_markup'];

        return $markup['inline_keyboard'][0][0];
    }

    private function history(Nutgram $bot): array
    {
        return array_values(array_filter($bot->getRequestHistory(), fn ($r) => isset($r['request'])));
    }

    public function test_the_preview_shows_the_channel_version_and_says_why(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->update(['meta' => [
            'post_targets' => ['c_'.self::CHANNEL],
            'pending_post' => [
                'targets' => ['c_'.self::CHANNEL], 'message' => 'سلام '.self::TAG, 'parse_mode' => 'HTML',
                'button' => [['kind' => 'url', 'label' => self::TAG.' کانال ما', 'url' => 'https://t.me/x']],
            ],
        ]]);

        $history = $this->sends($this->tap($tenant, 'cppreview'), 'sendMessage');

        $post = TelegramRequests::decodeOf($history[0]);
        $markup = is_string($post['reply_markup']) ? json_decode($post['reply_markup'], true) : $post['reply_markup'];
        $this->assertSame('🔥 کانال ما', $markup['inline_keyboard'][0][0]['text'], 'the admin sees what the channel will get');
        $this->assertStringNotContainsString('tg-emoji', (string) $post['text']);

        $controls = TelegramRequests::decodeOf($history[1]);
        $this->assertStringContainsString('Fragment', (string) $controls['text']);
    }

    public function test_a_fragment_shop_previews_premium_and_gets_no_note(): void
    {
        Queue::fake();
        $tenant = $this->shop(channel: true);
        BotUser::where('telegram_id', self::ADMIN)->update(['meta' => [
            'post_targets' => ['c_'.self::CHANNEL],
            'pending_post' => ['targets' => ['c_'.self::CHANNEL], 'message' => 'سلام '.self::TAG, 'parse_mode' => 'HTML'],
        ]]);

        $history = $this->sends($this->tap($tenant, 'cppreview'), 'sendMessage');

        $this->assertStringContainsString('tg-emoji', (string) TelegramRequests::decodeOf($history[0])['text']);
        $this->assertStringNotContainsString('Fragment', (string) TelegramRequests::decodeOf($history[1])['text']);
    }

    public function test_the_emoji_screen_flips_the_channel_switch(): void
    {
        $tenant = $this->shop();

        $history = $this->sends($this->tap($tenant, 'emojichan'), 'answerCallbackQuery');

        $this->assertTrue(PremiumEmoji::inChannels($tenant->fresh()));
        $this->assertStringContainsString('Fragment', TelegramRequests::decodeOf($history[0])['text'] ?? '');

        $this->tap($tenant->fresh(), 'emojichan');
        $this->assertFalse(PremiumEmoji::inChannels($tenant->fresh()));
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function tap(Tenant $tenant, string $data): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        return array_values(array_filter($bot->getRequestHistory(), fn ($r) => isset($r['request'])));
    }

    /** @return list<array<string,mixed>> */
    private function sends(array $history, string $method): array
    {
        return array_values(array_filter($history, fn ($r) => basename((string) $r['request']->getUri()) === $method));
    }

    private function ok(array $result): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => $result]));
    }
}
