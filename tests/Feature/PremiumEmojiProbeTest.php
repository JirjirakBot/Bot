<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «آیا این ربات اجازهٔ ایموجی پریمیوم دارد؟» — the one question the feature never asked.
 *
 * PremiumEmojiTest has 44 tests and every one of them begins `PremiumEmoji::save(enabled: true)`:
 * they assert how a tag is WRITTEN once the shop is capable, and take the capability as given. The
 * probe is the only thing that ever writes that flag, and it had no test at all.
 *
 * That is exactly where the bug lived. The probe passed whenever `sendMessage` did not throw, which
 * proves only that Telegram answered 200 — and Telegram answers 200 to a `<tg-emoji>` from a bot
 * with no entitlement, silently rendering the fallback glyph with no entity behind it. So an
 * ineligible shop was marked capable and looked identical in `branding` to an eligible one.
 *
 * In text that is harmless: the glyph shows, which is what the seller wanted. On a BUTTON it is not,
 * because a button holds no entities — the emoji travels in `icon_custom_emoji_id`, and lifting it
 * there DELETES the glyph from the label. Telegram ignores the icon, and the button renders with
 * nothing at all. Reported twice, with no API error and nothing in the log.
 */
class PremiumEmojiProbeTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 6601;

    private const EMOJI_ID = '5368324170671202286';

    private int $shops = 0;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── what the probe must prove ───────────────────────────────────────

    public function test_an_emoji_telegram_kept_turns_real_rendering_on(): void
    {
        $tenant = $this->shop();

        $this->probe($tenant, $this->messageWithEntity());

        $this->assertTrue(PremiumEmoji::enabled($tenant->fresh()), 'the entity survived, so the bot is entitled');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'emoji.enabled']);
    }

    public function test_an_accepted_message_with_no_entity_leaves_the_shop_off(): void
    {
        // The bug. Telegram said 200 and rendered the fallback glyph — no entity, no error, no log.
        // «It did not throw» was being read as «this bot may use premium emoji».
        $tenant = $this->shop();

        $out = $this->probe($tenant, $this->messageWithoutEntity());

        $this->assertFalse(PremiumEmoji::enabled($tenant->fresh()), 'a 200 is not proof of entitlement');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'emoji.not_eligible']);
        $this->assertStringContainsString('نگه نداشت', $out, 'and the seller is told what happened');
    }

    public function test_the_shop_is_told_why_rather_than_left_thinking_the_bot_is_broken(): void
    {
        $tenant = $this->shop();

        $out = $this->probe($tenant, $this->messageWithoutEntity());

        $this->assertStringContainsString('Fragment', $out, 'the actual rule, named');
        $this->assertStringContainsString('Premium', $out);
        $this->assertStringContainsString('دکمه', $out, 'and why leaving it off is the better outcome');
    }

    public function test_a_refusal_from_telegram_still_leaves_the_shop_off(): void
    {
        // The case the old probe DID handle. Locked down so the rewrite cannot lose it.
        $tenant = $this->shop();

        $this->probe($tenant, null, ok: false);

        $this->assertFalse(PremiumEmoji::enabled($tenant->fresh()));
    }

    public function test_a_shop_with_no_library_is_not_probed_at_all(): void
    {
        $tenant = $this->shop(withLibrary: false);

        $this->probe($tenant, null, sends: false);

        $this->assertFalse(PremiumEmoji::enabled($tenant->fresh()), 'there was nothing to test with');
    }

    // ── the contract the probe protects ─────────────────────────────────

    public function test_a_shop_that_failed_the_probe_keeps_the_glyph_on_its_buttons(): void
    {
        // The whole point of getting the probe right. A button whose emoji was lifted into an icon
        // slot the bot may not use renders as a BARE button — the glyph is gone from the label and
        // the icon is ignored. Left off, the glyph simply stays where the seller put it.
        $tenant = $this->shop();
        $this->probe($tenant, $this->messageWithoutEntity());

        $out = PremiumEmoji::normalizeRequest(
            ['json' => [
                'chat_id' => 1,
                'text' => 'منو',
                'reply_markup' => ['inline_keyboard' => [[['text' => '🎁 هدیه', 'callback_data' => 'g']]]],
            ]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('🎁 هدیه', $button['text'], 'the label keeps its emoji');
        $this->assertArrayNotHasKey('icon_custom_emoji_id', $button, 'and nothing was lifted away from it');
    }

    public function test_a_shop_that_passed_the_probe_still_gets_its_premium_icon(): void
    {
        // The other half, and the one a careless fix breaks: removing the lifting was tried once
        // (928a190) and took the premium set away from every eligible shop. An entitled bot must
        // still get `icon_custom_emoji_id`.
        $tenant = $this->shop();
        $this->probe($tenant, $this->messageWithEntity());

        $out = PremiumEmoji::normalizeRequest(
            ['json' => [
                'chat_id' => 1,
                'text' => 'منو',
                'reply_markup' => ['inline_keyboard' => [[['text' => '🎁 هدیه', 'callback_data' => 'g']]]],
            ]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame(self::EMOJI_ID, $button['icon_custom_emoji_id'] ?? null);
        $this->assertSame('هدیه', $button['text'], 'the glyph moved into the icon');
    }

    // ── the screen itself, once a shop has actually used it ─────────────

    public function test_a_large_library_does_not_push_the_action_buttons_off_the_screen(): void
    {
        // Reported as «این دکمه‌ها برای بعضی‌ها ناپدید شده». The list drew one row per saved emoji
        // with no cap, so a shop that had actually used the feature grew a keyboard past what
        // Telegram will carry — and the rows lost are the ones at the BOTTOM, which is where every
        // control on this screen lives. A seller with forty emoji could no longer add a
        // forty-first, run the test, or turn anything off: the screen became read-only.
        $tenant = $this->shop();
        PremiumEmoji::save($tenant, library: $this->library(80));

        $out = $this->screen($tenant->fresh());

        foreach (['emojiadd', 'emojiscan', 'emojiauto', 'emojipos', 'admin:config'] as $control) {
            $this->assertStringContainsString($control, $out, "«{$control}» must survive a full library");
        }
        $this->assertStringContainsString('emojitest', $out, 'and so must the probe');

        // The assertion that actually prevents the reported symptom. Whether Telegram truncates or
        // refuses an oversized keyboard is its business and cannot be observed from here — what CAN
        // be held is that the bot never builds one. Telegram documents 100 buttons as the ceiling;
        // this screen is nowhere near it once the list is paged, and the margin is the point.
        $this->assertLessThanOrEqual(100, $this->buttonCount($out),
            'an inline keyboard Telegram will carry whole');
    }

    public function test_a_large_library_is_paged_rather_than_truncated(): void
    {
        // Not «show the first eight and forget the rest» — that is the silent `take()` Pager exists
        // to replace. Every saved emoji has to stay reachable.
        $tenant = $this->shop();
        PremiumEmoji::save($tenant, library: $this->library(40));

        $first = $this->screen($tenant->fresh());
        $this->assertStringContainsString('emojipage:1', $first, 'there is a next page');

        $last = $this->screen($tenant->fresh(), page: 4);
        $this->assertStringContainsString('emoji:e39', $last, 'and the last entry is reachable on it');
    }

    public function test_a_small_library_gains_no_paging_it_does_not_need(): void
    {
        $tenant = $this->shop();

        $out = $this->screen($tenant);

        $this->assertStringNotContainsString('emojipage:', $out);
        $this->assertStringContainsString('emojiadd', $out);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function shop(bool $withLibrary = true): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pe{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PE{$n}", 'bot_username' => "pebot{$n}",
            'branding' => ['name' => 'فروشگاه', 'owner_id' => self::OWNER, 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        if ($withLibrary) {
            PremiumEmoji::save($tenant, library: ['gift' => ['id' => self::EMOJI_ID, 'fallback' => '🎁']]);
        }

        return $tenant->fresh();
    }

    /** Every button in every keyboard the bot sent, counted. */
    private function buttonCount(string $sent): int
    {
        preg_match_all('/"callback_data"/', $sent, $m);

        return count($m[0]);
    }

    /** @return array<string, array{id:string, fallback:string}> */
    private function library(int $n): array
    {
        $out = [];
        foreach (range(0, $n - 1) as $i) {
            $out["e{$i}"] = ['id' => (string) (5368324170671202286 + $i), 'fallback' => '🎁'];
        }

        return $out;
    }

    /** Draw «✨ ایموجی پریمیوم» and return everything the bot sent. */
    private function screen(Tenant $tenant, int $page = 0): string
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        BotHandlers::register($bot, $tenant);
        foreach (range(1, 6) as $ignored) {
            $bot->willReceive(true);
        }

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1',
                'data' => $page === 0 ? 'admin:emoji' : "emojipage:{$page}",
                'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::OWNER, 'type' => 'private'],
                    'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
                ],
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

    /** A Message the way Telegram returns one when it HONOURED the tag. */
    private function messageWithEntity(): array
    {
        return [
            'message_id' => 11, 'date' => 1000,
            'chat' => ['id' => self::OWNER, 'type' => 'private'],
            'text' => '🧪 آزمایش ایموجی پریمیوم: 🎁',
            'entities' => [[
                'type' => 'custom_emoji', 'offset' => 25, 'length' => 2,
                'custom_emoji_id' => self::EMOJI_ID,
            ]],
        ];
    }

    /** …and the way it returns one when it accepted the tag and rendered the plain glyph instead. */
    private function messageWithoutEntity(): array
    {
        return [
            'message_id' => 11, 'date' => 1000,
            'chat' => ['id' => self::OWNER, 'type' => 'private'],
            'text' => '🧪 آزمایش ایموجی پریمیوم: 🎁',
        ];
    }

    /**
     * Tap «آزمایش» with Telegram primed to answer a given way, and return everything the bot sent.
     *
     * `$sends` says whether the probe message goes out at all: with no library it never does, and a
     * queued Message would then be handed to `answerCallbackQuery`, which returns a bool. The rest of
     * the queue is `true` for the same reason — every later call in this flow (the toast, the redrawn
     * screen) returns a bool or accepts one, and a queue that runs dry fails the test for the wrong
     * reason.
     */
    private function probe(Tenant $tenant, ?array $result, bool $ok = true, bool $sends = true): string
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        BotHandlers::register($bot, $tenant);

        if ($sends) {
            $bot->willReceive($result ?? ['error_code' => 400, 'description' => 'EMOJI_INVALID'], ok: $ok);
        }
        foreach (range(1, 10) as $ignored) {
            $bot->willReceive(true);
        }

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'emojitest',
                'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::OWNER, 'type' => 'private'],
                    'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
                ],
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
}
