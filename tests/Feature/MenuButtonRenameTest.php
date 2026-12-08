<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\MessageHtml;
use App\Support\PremiumEmoji;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Renaming the buttons a customer sees — and the two places a rename quietly breaks things.
 *
 * A label is not only drawn. The bottom keyboard sends the label BACK as an ordinary message when
 * somebody taps it, so a rename that the tap router does not know about produces buttons that do
 * nothing; and each customer holds a keyboard until its fingerprint moves, so a rename the
 * fingerprint ignores never reaches anybody's phone. Both are asserted here, because both fail
 * silently and only for the shops that used the feature.
 */
class MenuButtonRenameTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    /** A premium 🔥, as Telegram sends one: a plain glyph in the text, the id in an entity beside it. */
    private const EMOJI_ID = '5368324170671202286';

    private function tenant(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, array $entities = [], int $from = self::ADMIN): string
    {
        $message = [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ];
        if ($entities !== []) {
            $message['entities'] = $entities;
        }

        return $this->dispatch($tenant, ['message' => $message]);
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

    // ── renaming ────────────────────────────────────────────────────────

    public function test_an_admin_renames_a_menu_button_and_the_customer_menu_says_the_new_name(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'mlname:buy');
        $this->send($tenant->fresh(), '🛍 فروشگاه ما');

        $tenant = $tenant->fresh();
        $this->assertSame('🛍 فروشگاه ما', MenuLabels::label($tenant, 'buy'));
        $this->assertSame('🛍 فروشگاه ما', MainMenuLayout::buttonsFor($tenant)['buy']);

        // The place it actually matters: the menu a customer opens.
        $menu = $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'text' => '/start',
        ]]);

        $this->assertStringContainsString('فروشگاه ما', $menu);
        $this->assertStringNotContainsString('خرید سرویس', $menu);
    }

    public function test_a_reset_restores_the_shipped_name_rather_than_writing_it_down(): void
    {
        $tenant = $this->tenant();

        MenuLabels::set($tenant, 'wallet', '💵 موجودی');
        $this->assertTrue(MenuLabels::isRenamed($tenant->fresh(), 'wallet'));

        $this->tap($tenant->fresh(), 'mlnamedef:wallet');

        $tenant = $tenant->fresh();
        $this->assertFalse(MenuLabels::isRenamed($tenant, 'wallet'));
        $this->assertSame(MainMenuLayout::BUTTONS['wallet'], MenuLabels::label($tenant, 'wallet'));
        // Removed, not overwritten: nothing is left behind for the default to have to agree with.
        $this->assertSame([], $tenant->branding['menu_labels'] ?? []);
    }

    public function test_sending_a_dash_puts_the_default_name_back(): void
    {
        $tenant = $this->tenant();
        MenuLabels::set($tenant, 'support', '📞 تماس');

        $this->tap($tenant->fresh(), 'mlname:support');
        $this->send($tenant->fresh(), '-');

        $this->assertFalse(MenuLabels::isRenamed($tenant->fresh(), 'support'));
    }

    public function test_an_id_that_is_not_a_menu_button_is_never_stored(): void
    {
        $tenant = $this->tenant();

        // Straight at the store, because the callback route would refuse it first — the point is that
        // the store is the guard, so a second caller cannot introduce an id nobody wrote.
        MenuLabels::set($tenant, 'c_1', 'x');
        MenuLabels::set($tenant, 'admin', 'y');

        $this->assertSame([], MenuLabels::of($tenant->fresh()));
    }

    public function test_a_layout_reset_leaves_the_shops_own_names_alone(): void
    {
        // «بازنشانی همه تنظیمات دکمه‌ها» promises order, rows, colour and on/off. Losing six renamed
        // buttons to a tap meant to tidy the arrangement is not what it says.
        $tenant = $this->tenant();
        MenuLabels::set($tenant, 'buy', '🛍 فروشگاه');

        $this->tap($tenant->fresh(), 'mlresetok');

        $this->assertSame('🛍 فروشگاه', MenuLabels::label($tenant->fresh(), 'buy'));
    }

    // ── the premium emoji the admin simply typed ─────────────────────────

    public function test_a_premium_emoji_typed_into_a_name_is_stored_as_the_emoji_not_its_stand_in(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'mlname:buy');
        // «🔥 خرید» with the 🔥 being a premium emoji: two UTF-16 units at offset 0.
        $this->send($tenant->fresh(), '🔥 خرید', [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $label = MenuLabels::label($tenant->fresh(), 'buy');

        $this->assertSame('<tg-emoji emoji-id="'.self::EMOJI_ID.'">🔥</tg-emoji> خرید', $label);
        // And it still reads as ordinary text everywhere a tag cannot render.
        $this->assertSame('🔥 خرید', PremiumEmoji::strip($label));
    }

    /**
     * Reported by a seller as «این دکمه ها نیستن»: a seller typed the premium emoji at the END of every
     * button name and it did not come out there — a button carries its emoji in
     * `icon_custom_emoji_id`, which Telegram draws BEFORE the label, and which some clients do not
     * draw at all. The save screen echoed the name back as text, where it rendered exactly where
     * they had typed it, so nothing ever disagreed with them.
     */
    public function test_an_emoji_typed_at_the_end_of_a_name_warns_that_it_will_be_drawn_first(): void
    {
        $tenant = $this->tenant(['premium_emoji' => ['enabled' => true]]);

        $this->tap($tenant, 'mlname:buy');
        // «خرید 🔥» — the premium glyph last, which is where the seller wants to see it.
        $out = $this->send($tenant->fresh(), 'خرید 🔥', [
            ['type' => 'custom_emoji', 'offset' => 5, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $this->assertStringContainsString('اول', $out, 'the seller is told the icon is drawn first');
        $this->assertStringContainsString('حفظ جای اموجی', $out, 'and how to keep it where they typed it');
    }

    /** Typed at the front, it lands at the front: nothing moves, so there is nothing to warn about. */
    public function test_an_emoji_typed_at_the_front_of_a_name_is_not_warned_about(): void
    {
        $tenant = $this->tenant(['premium_emoji' => ['enabled' => true]]);

        $this->tap($tenant, 'mlname:buy');
        $out = $this->send($tenant->fresh(), '🔥 خرید', [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $this->assertStringNotContainsString('حفظ جای اموجی', $out);
    }

    public function test_a_bot_text_keeps_the_premium_emoji_typed_into_it(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->send($tenant->fresh(), "🔥 سلام\nخوش آمدید", [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $stored = $tenant->fresh()->branding['texts']['welcome'] ?? '';

        $this->assertStringStartsWith('<tg-emoji emoji-id="'.self::EMOJI_ID.'">🔥</tg-emoji>', $stored);
        // The rest of the message is untouched — including the newline, which is the layout.
        $this->assertStringContainsString("سلام\nخوش آمدید", $stored);
    }

    public function test_a_text_with_no_custom_emoji_is_stored_exactly_as_typed(): void
    {
        // Nothing is escaped on the way in: the outgoing normalizer owns escaping, and doing it twice
        // is how «A & B» becomes «A &amp; B» in front of a customer.
        $tenant = $this->tenant();

        $this->tap($tenant, 'txtset:bot:banned');
        $this->send($tenant->fresh(), 'A & B <not a tag>');

        $this->assertSame('A & B <not a tag>', $tenant->fresh()->branding['texts']['banned'] ?? '');
    }

    public function test_a_long_name_is_cut_where_a_reader_would_count_and_never_through_a_tag(): void
    {
        $tag = PremiumEmoji::tag(self::EMOJI_ID, '🔥');

        // 40 visible characters is the limit; the tag counts as its one glyph.
        $label = MenuLabels::clean($tag.' '.str_repeat('ا', 60));

        $this->assertStringStartsWith($tag, (string) $label);
        $this->assertSame(40, mb_strlen(PremiumEmoji::strip((string) $label)));
        // No half-written markup: what came out is still parseable as one tag plus text.
        $this->assertSame(1, preg_match_all('/<tg-emoji/', (string) $label));
        $this->assertSame(1, preg_match_all('/<\/tg-emoji>/', (string) $label));
    }

    public function test_a_name_that_would_only_fit_by_clipping_the_emoji_drops_the_emoji_whole(): void
    {
        $tag = PremiumEmoji::tag(self::EMOJI_ID, '🔥');
        $label = (string) MenuLabels::clean(str_repeat('ب', 40).$tag);

        $this->assertSame(str_repeat('ب', 40), $label);
        $this->assertStringNotContainsString('<tg-emoji', $label);
    }

    public function test_only_custom_emoji_entities_are_honoured_and_bold_is_left_as_plain_text(): void
    {
        // Deliberate: a stored value is sent later by code that owns its own parse mode, so promoting
        // the whole string to HTML would make every «&» in the seller's wording a markup decision.
        $tenant = $this->tenant();

        $this->tap($tenant, 'txtset:bot:banned');
        $this->send($tenant->fresh(), '🔥 A & B', [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
            ['type' => 'bold', 'offset' => 3, 'length' => 5],
        ]);

        $stored = $tenant->fresh()->branding['texts']['banned'] ?? '';

        $this->assertSame(PremiumEmoji::tag(self::EMOJI_ID, '🔥').' A & B', $stored);
        $this->assertStringNotContainsString('<b>', $stored);

        // No message to read the entities off (a scheduled caller, a test) → the text as given.
        $this->assertSame('x', MessageHtml::withPremiumEmoji(null, 'x'));
    }

    // ── the bottom keyboard ─────────────────────────────────────────────

    public function test_a_tap_on_a_renamed_bottom_button_still_opens_its_screen(): void
    {
        $tenant = $this->tenant(['reply_menu' => ['enabled' => true]]);
        MenuLabels::set($tenant, 'wallet', '💵 موجودی من');

        $this->assertSame('menu:wallet', ReplyMenu::actionFor($tenant->fresh(), '💵 موجودی من'));
        // The shipped label is nobody's button any more.
        $this->assertNull(ReplyMenu::actionFor($tenant->fresh(), '👛 کیف پول'));
    }

    public function test_a_tap_is_recognised_even_though_the_premium_emoji_never_reaches_the_label(): void
    {
        // Telegram lifts the first tag into the button's ICON, so what comes back when somebody taps
        // it is the label minus that emoji. Matching the stored string alone would leave exactly the
        // decorated buttons dead.
        $tenant = $this->tenant([
            'reply_menu' => ['enabled' => true],
            'premium_emoji' => ['enabled' => true, 'auto' => false, 'library' => []],
        ]);
        MenuLabels::set($tenant, 'services', PremiumEmoji::tag(self::EMOJI_ID, '📦').' سرویس‌ها');
        $tenant = $tenant->fresh();

        $this->assertSame('menu:services', ReplyMenu::actionFor($tenant, 'سرویس‌ها'));
        // …and for a shop that cannot send custom emoji, where the glyph stays in the text instead.
        $this->assertSame('menu:services', ReplyMenu::actionFor($tenant, '📦 سرویس‌ها'));
    }

    public function test_a_shop_whose_library_covers_the_carts_glyph_still_has_a_working_buy_button(): void
    {
        // The same failure without any rename, and it was already live: with «جایگزینی خودکار» on and
        // a library entry whose fallback is 🛒, the keyboard is drawn as «خرید سرویس» with the emoji
        // moved into the button's icon — so every bottom button in the shop was dead.
        $tenant = $this->tenant([
            'reply_menu' => ['enabled' => true],
            'premium_emoji' => ['enabled' => true, 'auto' => true, 'library' => [
                'cart' => ['id' => self::EMOJI_ID, 'fallback' => '🛒', 'glyphs' => [], 'auto' => true],
            ]],
        ]);

        $drawn = PremiumEmoji::buttonLabel($tenant, MainMenuLayout::BUTTONS['buy']);

        $this->assertSame('خرید سرویس', $drawn);
        $this->assertSame('menu:buy', ReplyMenu::actionFor($tenant, $drawn));
    }

    public function test_renaming_a_button_reinstalls_the_bottom_keyboard(): void
    {
        $tenant = $this->tenant(['reply_menu' => ['enabled' => true]]);
        $available = ['buy', 'services', 'wallet'];

        $before = ReplyMenu::fingerprint($tenant, $available, false);
        MenuLabels::set($tenant, 'buy', '🛍 فروشگاه');
        $after = ReplyMenu::fingerprint($tenant->fresh(), $available, false);

        $this->assertNotSame($before, $after);
    }

    public function test_the_bottom_keyboard_is_drawn_with_the_shops_own_wording(): void
    {
        $tenant = $this->tenant(['reply_menu' => ['enabled' => true]]);
        MenuLabels::set($tenant, 'buy', '🛍 فروشگاه ما');

        $keyboard = ReplyMenu::keyboard($tenant->fresh(), ['buy', 'services'], false);

        $this->assertStringContainsString('فروشگاه ما', json_encode($keyboard, JSON_UNESCAPED_UNICODE));
    }

    // ── the way in ──────────────────────────────────────────────────────

    public function test_the_texts_screen_offers_the_button_names_beside_the_message_texts(): void
    {
        $tenant = $this->tenant();

        $out = $this->tap($tenant, 'admin:texts');

        $this->assertStringContainsString('admin:menunames', $out);
    }

    public function test_the_list_marks_which_names_the_shop_has_changed(): void
    {
        $tenant = $this->tenant();
        MenuLabels::set($tenant, 'buy', '🛍 فروشگاه');

        $out = $this->tap($tenant->fresh(), 'admin:menunames');

        $this->assertStringContainsString('mlname:buy', $out);
        // A renamed button gets its own ♻️ back to the default; an untouched one has nothing to undo.
        $this->assertStringContainsString('mlnamedef:buy', $out);
        $this->assertStringNotContainsString('mlnamedef:wallet', $out);
    }

    public function test_cancelling_the_rename_lands_back_on_the_list_and_changes_nothing(): void
    {
        // cancelDestination() and navigate() are two halves of one router: a target the second half
        // cannot draw falls through to the admin root, stranding the seller several taps away.
        $tenant = $this->tenant();

        $this->tap($tenant, 'mlname:buy');
        $out = $this->tap($tenant->fresh(), 'cancel');

        $this->assertFalse(MenuLabels::isRenamed($tenant->fresh(), 'buy'));
        $this->assertStringContainsString('mlname:buy', $out);   // the list, redrawn
        $this->assertNull($tenant->fresh()->branding['menu_labels'][0] ?? null);
    }

    public function test_the_layout_editor_offers_the_rename_beside_the_colour_and_the_switch(): void
    {
        $tenant = $this->tenant();

        $out = $this->tap($tenant, 'mlbtn:buy');

        $this->assertStringContainsString('mlname:buy', $out);
    }

    public function test_a_customer_cannot_rename_anything(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'mlname:buy', from: self::CUSTOMER);
        $this->send($tenant->fresh(), 'هرچی', from: self::CUSTOMER);

        $this->assertFalse(MenuLabels::isRenamed($tenant->fresh(), 'buy'));
    }
}
