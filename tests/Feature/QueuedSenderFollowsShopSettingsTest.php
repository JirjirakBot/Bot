<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\LatinDigits;
use App\Support\PremiumEmoji;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «توی ارسال گروهی ایموجی پریمیوم روی دکمه شیشه‌ای کار نمی‌کنه و عادی ارسال میشه».
 *
 * A queue worker lives for days, and TelegramSender keeps one bot per shop for the life of the
 * process. The outgoing normalizers read the shop's settings off the Tenant that bot was BUILT with,
 * so whatever the seller changed after that — premium emoji turned on, an emoji added to the library,
 * Latin digits — never reached a broadcast until the next deploy restarted horizon. The menu, drawn
 * by the webhook with a freshly loaded shop, showed the premium icons; the same buttons under a
 * broadcast went out as plain glyphs.
 */
class QueuedSenderFollowsShopSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const EMOJI = '5231200819708113448';

    /** @var list<Nutgram> every bot the factory built, in order */
    private array $built = [];

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        // Built the way production builds them — normalizers and all — only on a fake transport.
        BotFactory::fakeUsing(function (string $token, ?Tenant $tenant = null): Nutgram {
            $bot = Nutgram::fake();
            BotFactory::normalizeOutgoing($bot, $tenant);
            $handler = (new ReflectionProperty($bot::class, 'mockHandler'))->getValue($bot);
            assert($handler instanceof MockHandler);
            for ($i = 0; $i < 50; $i++) {
                $handler->append(new Response(200, [], json_encode([
                    'ok' => true, 'result' => ['message_id' => $i + 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
                ])));
            }

            return $this->built[] = $bot;
        });
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    public function test_premium_emoji_turned_on_after_the_worker_started_reaches_the_broadcast_buttons(): void
    {
        $shop = $this->shop();

        // The worker sends something for this shop first, and keeps that bot.
        $this->broadcast($shop);
        $this->assertSame('🛒 خرید', $this->lastButton()['text'], 'emoji off: the glyph stays in the label');

        // The seller turns premium emoji on from the bot — another process, its own copy of the shop.
        PremiumEmoji::save(Tenant::find($shop->id), enabled: true);

        $this->broadcast($shop);
        $button = $this->lastButton();

        $this->assertSame(self::EMOJI, $button['icon_custom_emoji_id'] ?? null, 'the premium emoji is the button icon');
        $this->assertSame('خرید', $button['text']);
    }

    public function test_latin_digits_switched_on_later_reach_queued_sends_too(): void
    {
        $shop = $this->shop();
        $this->broadcast($shop, 'کد ۱۲۳');
        $this->assertStringContainsString('۱۲۳', $this->lastSend()['text']);

        $fresh = Tenant::find($shop->id);
        $fresh->update(['switches' => array_merge($fresh->switches ?? [], [LatinDigits::SWITCH => true])]);

        $this->broadcast($shop, 'کد ۱۲۳');
        $this->assertStringContainsString('123', $this->lastSend()['text']);
    }

    public function test_an_unchanged_shop_keeps_its_one_bot(): void
    {
        $shop = $this->shop();

        $this->broadcast($shop);
        $this->broadcast($shop);

        $this->assertCount(1, $this->built, 'one bot per shop per process while nothing about the shop changed');
    }

    /**
     * The cache evicted with array_shift(), which renumbers integer keys: after sixteen shops,
     * `$bots[12]` held whichever bot had slid into that slot, and one shop spoke through another
     * shop's token. A shop's bot must be its own however many shops the process has served.
     */
    public function test_a_worker_that_served_many_shops_never_hands_one_shop_another_shops_bot(): void
    {
        $tokens = [];
        BotFactory::fakeUsing(function (string $token) use (&$tokens): Nutgram {
            $bot = Nutgram::fake();
            $tokens[spl_object_id($bot)] = $token;

            return $bot;
        });

        $shops = [];
        for ($i = 1; $i <= 40; $i++) {
            $shops[] = Tenant::create([
                'slug' => "many{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
                'currency' => 'IRT', 'bot_token' => "{$i}:TOKEN{$i}", 'bot_username' => "many{$i}bot",
            ]);
        }

        // Round after round, the way a long-lived worker meets them: well past the cache's size.
        for ($round = 0; $round < 3; $round++) {
            foreach ($shops as $shop) {
                $bot = TelegramSender::bot($shop);
                $this->assertSame($shop->bot_token, $tokens[spl_object_id($bot)] ?? null,
                    "shop {$shop->id} got shop ".($tokens[spl_object_id($bot)] ?? '?')."'s bot");
            }
        }
    }

    /** A token replaced while the worker runs is not kept speaking for the shop. */
    public function test_a_rotated_token_is_not_kept_by_a_long_lived_worker(): void
    {
        $tokens = [];
        BotFactory::fakeUsing(function (string $token) use (&$tokens): Nutgram {
            $bot = Nutgram::fake();
            $tokens[spl_object_id($bot)] = $token;

            return $bot;
        });
        $shop = $this->shop();
        $this->assertSame('123456:TEST', $tokens[spl_object_id(TelegramSender::bot($shop))]);

        $fresh = Tenant::find($shop->id);
        $fresh->update(['bot_token' => '654321:NEW']);

        $this->assertSame('654321:NEW', $tokens[spl_object_id(TelegramSender::bot($fresh))]);
    }

    /**
     * The system's tokenless bots (toBotChat) share the same bounded map. Their keys were always
     * strings, which is exactly why the integer tenant keys around them were the ones renumbered:
     * the two kinds must never stand in for each other, however the map fills.
     */
    public function test_tokenless_bots_and_shop_bots_never_stand_in_for_each_other(): void
    {
        $tokens = [];
        BotFactory::fakeUsing(function (string $token) use (&$tokens): Nutgram {
            $bot = Nutgram::fake();
            $tokens[spl_object_id($bot)] = $token;

            return $bot;
        });

        $shops = [];
        for ($i = 1; $i <= 20; $i++) {
            $shops[] = Tenant::create([
                'slug' => "mix{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
                'currency' => 'IRT', 'bot_token' => "{$i}:SHOP{$i}", 'bot_username' => "mix{$i}bot",
            ]);
        }

        for ($round = 0; $round < 2; $round++) {
            foreach ($shops as $i => $shop) {
                $platform = "9{$i}:PLATFORM{$i}";
                TelegramSender::toBotChat($platform, 777, function (Nutgram $bot) use (&$tokens, $platform) {
                    $this->assertSame($platform, $tokens[spl_object_id($bot)] ?? null, 'a platform token got a shop bot');
                });
                $this->assertSame($shop->bot_token, $tokens[spl_object_id(TelegramSender::bot($shop))] ?? null,
                    "shop {$shop->id} got someone else's bot");
            }
        }

        $cap = (new \ReflectionClass(TelegramSender::class))->getConstant('BOT_CACHE_SIZE');
        $this->assertLessThanOrEqual($cap, count((new ReflectionProperty(TelegramSender::class, 'bots'))->getValue()));
    }

    private function shop(): Tenant
    {
        $shop = Tenant::create([
            'slug' => 'qs'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'qsbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 10_000]);

        return $shop;
    }

    private function broadcast(Tenant $shop, string $message = 'سلام'): void
    {
        $button = [['kind' => 'url', 'label' => '<tg-emoji emoji-id="'.self::EMOJI.'">🛒</tg-emoji> خرید', 'url' => 'https://t.me/x']];
        (new BroadcastMessageJob($shop->id, [], $message, self::ADMIN, segment: 'all', button: $button))->handle();
    }

    /** @return array<string, mixed> the last broadcast copy that reached the customer */
    private function lastSend(): array
    {
        $last = null;
        foreach ($this->built as $bot) {
            foreach ($bot->getRequestHistory() as $r) {
                if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                    $body = TelegramRequests::decode($r['request']) ?: [];
                    if ((int) ($body['chat_id'] ?? 0) === 10_000) {
                        $last = $body;
                    }
                }
            }
        }
        $this->assertNotNull($last, 'the customer got the broadcast');

        return $last;
    }

    /** @return array<string, mixed> */
    private function lastButton(): array
    {
        $markup = $this->lastSend()['reply_markup'] ?? [];
        $markup = is_string($markup) ? json_decode($markup, true) : $markup;

        return $markup['inline_keyboard'][0][0];
    }
}
