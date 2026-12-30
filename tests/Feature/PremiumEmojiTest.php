<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\MessageHtml;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\TestCase;

/**
 * Premium emoji, from the markup a seller types to the request that leaves the process.
 *
 * The behaviour worth pinning is the DEGRADATION, not the happy path. Almost no bot may send a
 * custom emoji — Telegram permits it only to bots whose owner bought a Fragment username — so the
 * common case is a shop that writes the markup and must get a readable message anyway. Every test
 * below that asserts a plain glyph is asserting that the feature cannot break a message.
 */
class PremiumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const TAG = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>';

    // ── the markup itself ───────────────────────────────────────────────

    public function test_a_tag_falls_back_to_its_glyph(): void
    {
        $this->assertSame('سلام 🔥 دنیا', PremiumEmoji::strip('سلام '.self::TAG.' دنیا'));
        $this->assertSame(['5368324170671202286'], PremiumEmoji::ids(self::TAG));
        $this->assertSame('بدون ایموجی', PremiumEmoji::strip('بدون ایموجی'));
    }

    /**
     * Turning HTML on for one emoji must not change how the REST of the message is read.
     *
     * This is the whole reason escapeAround() exists rather than a bare `parse_mode: 'HTML'`. A shop
     * called «A & B» writing one premium emoji into its welcome would otherwise have every welcome
     * message refused by Telegram with «can't parse entities».
     */
    public function test_everything_around_a_tag_is_escaped_and_the_tag_is_not(): void
    {
        $out = PremiumEmoji::escapeAround('A & B '.self::TAG.' <b>x</b>');

        $this->assertStringContainsString('A &amp; B', $out);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $out);
        $this->assertStringContainsString('<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>', $out);
    }

    public function test_a_shortcode_resolves_from_the_shops_own_library(): void
    {
        $library = ['fire' => ['id' => '5368324170671202286', 'fallback' => '🔥']];

        $this->assertSame('داغ '.self::TAG, PremiumEmoji::expand('داغ :fire:', $library));
        // Not everything between two colons is a shortcode, and eating «12:30» would be worse than
        // not resolving anything at all.
        $this->assertSame('ساعت 12:30:00', PremiumEmoji::expand('ساعت 12:30:00', $library));
        $this->assertSame(':unknown:', PremiumEmoji::expand(':unknown:', $library));
    }

    // ── the outgoing normalizer ─────────────────────────────────────────

    public function test_a_shop_without_the_capability_sends_the_glyph_and_no_parse_mode(): void
    {
        $tenant = $this->tenant();

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'سلام '.self::TAG]],
            'sendMessage',
            $tenant,
        );

        $this->assertSame('سلام 🔥', $out['json']['text']);
        $this->assertArrayNotHasKey('parse_mode', $out['json'], 'a stripped message needs no parse mode');
    }

    public function test_an_enabled_shop_sends_the_tag_with_html(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'A & B '.self::TAG]],
            'sendMessage',
            $tenant,
        );

        $this->assertSame('HTML', $out['json']['parse_mode']);
        $this->assertStringContainsString('A &amp; B', $out['json']['text']);
        $this->assertStringContainsString('<tg-emoji', $out['json']['text']);
    }

    // ── an escaped tag ──────────────────────────────────────────────────

    /**
     * «انصافا ربات منو باید لایف تایم کنی ۲۰۰ باگ در آوردم» — a screen escaped a tag and printed it.
     *
     * `e()` on a value holding a tag turns its `<` into `&lt;`, and after that nothing here can see a
     * tag at all: not has(), not strip(). The message went out with the markup spelled out at the
     * reader, once per line. Recovered at the boundary now, so a screen that escapes one by accident
     * still shows the emoji rather than its source code — see PremiumEmoji::unescape().
     */
    public function test_an_escaped_tag_is_recovered_rather_than_printed(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);
        $escaped = e(self::TAG);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'سلام '.$escaped]],
            'sendMessage',
            $tenant,
        );

        $this->assertStringNotContainsString('&lt;tg-emoji', $out['json']['text']);
        $this->assertStringContainsString('<tg-emoji', $out['json']['text']);
        $this->assertSame('HTML', $out['json']['parse_mode']);
    }

    /** …and in a shop that cannot send custom emoji, the glyph — still never the markup. */
    public function test_an_escaped_tag_falls_back_to_its_glyph_for_a_plain_shop(): void
    {
        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'سلام '.e(self::TAG)]],
            'sendMessage',
            $this->tenant(),
        );

        $this->assertSame('سلام 🔥', $out['json']['text']);
    }

    /** A button is plain text, so an escaped tag there would print its entities as well. */
    public function test_an_escaped_tag_on_a_button_becomes_the_icon(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => [
                'chat_id' => 1,
                'text' => 'x',
                'reply_markup' => ['inline_keyboard' => [[['text' => e(self::TAG).' خرید', 'callback_data' => 'menu:buy']]]],
            ]],
            'sendMessage',
            $tenant,
        );

        $button = $out['json']['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('خرید', $button['text']);
        $this->assertNotEmpty($button['icon_custom_emoji_id']);
    }

    /** A caller already writing Markdown owns its formatting; we must not switch it to HTML. */
    public function test_markdown_keeps_its_parse_mode_and_loses_the_tag(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => '*bold* '.self::TAG, 'parse_mode' => 'Markdown']],
            'sendMessage',
            $tenant,
        );

        $this->assertSame('Markdown', $out['json']['parse_mode']);
        $this->assertSame('*bold* 🔥', $out['json']['text']);
    }

    /**
     * A button label is plain text on every client, so the emoji moves into the field built for it.
     *
     * Both keyboard types carry `icon_custom_emoji_id`, an id shown as an icon before the label —
     * the only place a button can hold a custom emoji at all. Printing the tag in the text would
     * show the reader angle brackets.
     */
    public function test_a_button_carries_its_emoji_as_an_icon_not_as_text(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton(self::TAG.' خرید سرویس', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant,
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('خرید سرویس', $button->text);
        $this->assertSame('5368324170671202286', $button->icon_custom_emoji_id);
    }

    public function test_a_button_falls_back_to_the_glyph_when_the_shop_cannot_send_one(): void
    {
        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton(self::TAG.' خرید سرویس', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $this->tenant(),
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('🔥 خرید سرویس', $button->text);
        $this->assertNull($button->icon_custom_emoji_id);
    }

    /** A callback answer is a toast with no entity support whatsoever, enabled shop or not. */
    public function test_a_callback_answer_is_always_reduced_to_plain_text(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['callback_query_id' => 'x', 'text' => 'انجام شد '.self::TAG]],
            'answerCallbackQuery',
            $tenant,
        );

        $this->assertSame('انجام شد 🔥', $out['json']['text']);
        $this->assertArrayNotHasKey('parse_mode', $out['json']);
    }

    /** A photo caption travels as multipart, where every field is a name/contents pair. */
    public function test_the_multipart_path_is_rewritten_too(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true);

        $out = PremiumEmoji::normalizeRequest(
            ['multipart' => [
                ['name' => 'chat_id', 'contents' => 1],
                ['name' => 'caption', 'contents' => 'رسید '.self::TAG],
            ]],
            'https://api.telegram.org/bot1:x/sendPhoto',
            $tenant,
        );

        $fields = [];
        foreach ($out['multipart'] as $part) {
            $fields[$part['name']] = $part['contents'];
        }

        $this->assertStringContainsString('<tg-emoji', $fields['caption']);
        $this->assertSame('HTML', $fields['parse_mode'] ?? null, 'multipart has no parse_mode slot until one is added');
    }

    public function test_a_message_with_no_premium_emoji_is_left_exactly_alone(): void
    {
        $request = ['json' => ['chat_id' => 1, 'text' => "سلام\nخوش آمدید & متشکریم"]];

        $this->assertSame($request, PremiumEmoji::normalizeRequest($request, 'sendMessage', $this->tenant()));
    }

    // ── incoming entities ───────────────────────────────────────────────

    /**
     * Offsets are UTF-16 code units, which is the entire difficulty of reading an entity.
     *
     * Persian is three bytes per character in UTF-8, so slicing the UTF-8 string by Telegram's
     * numbers cuts characters in half and returns mojibake. This is the regression test for that.
     */
    public function test_entities_become_html_at_the_right_places_in_persian_text(): void
    {
        $html = MessageHtml::render('سلام دنیا', [
            ['type' => 'bold', 'offset' => 0, 'length' => 4],
        ]);

        $this->assertSame('<b>سلام</b> دنیا', $html);
    }

    public function test_a_custom_emoji_entity_becomes_a_tag_and_a_link_becomes_an_anchor(): void
    {
        $html = MessageHtml::render('🔥 اینجا', [
            // An emoji is TWO utf-16 code units, not one character.
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => '5368324170671202286'],
            ['type' => 'text_link', 'offset' => 3, 'length' => 5, 'url' => 'https://example.com/?a=1&b=2'],
        ]);

        $this->assertStringContainsString('<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>', $html);
        $this->assertStringContainsString('<a href="https://example.com/?a=1&amp;b=2">اینجا</a>', $html);
    }

    public function test_a_language_tagged_code_block_closes_both_tags_it_opened(): void
    {
        // A `pre` with a language opens TWO tags — `<pre><code class="language-…">` — and the closer
        // used to emit only `</pre>`. Telegram does not tolerate an unmatched tag: it refuses the
        // WHOLE send with «Can't find end tag corresponding to start tag "code"», so an admin who
        // pasted a fenced ```python block into a broadcast got no preview and no delivery, and
        // nothing on screen named the fence as the cause.
        $html = MessageHtml::render("start\nprint(1)\nend", [
            ['type' => 'pre', 'offset' => 6, 'length' => 8, 'language' => 'python'],
        ]);

        $this->assertStringContainsString('<pre><code class="language-python">', $html);
        $this->assertStringContainsString('</code></pre>', $html);
        // The counts have to match, or Telegram refuses it — which is the actual contract.
        $this->assertSame(substr_count($html, '<pre>'), substr_count($html, '</pre>'));
        $this->assertSame(
            substr_count($html, '<code class="language-python">'),
            substr_count($html, '</code>'),
        );
    }

    public function test_a_plain_code_block_still_closes_with_just_pre(): void
    {
        // The other branch: no language means one tag opened, so one tag closed. Getting this wrong
        // in the other direction would emit a stray `</code>` and fail exactly the same way.
        $html = MessageHtml::render("start\nprint(1)\nend", [
            ['type' => 'pre', 'offset' => 6, 'length' => 8],
        ]);

        $this->assertStringContainsString('<pre>', $html);
        $this->assertStringNotContainsString('<code', $html);
        $this->assertStringNotContainsString('</code>', $html);
        $this->assertSame(substr_count($html, '<pre>'), substr_count($html, '</pre>'));
    }

    public function test_plain_text_with_no_entities_needs_no_html_at_all(): void
    {
        $this->assertSame('a &amp; b', MessageHtml::render('a & b', []));
    }

    // ── automatic substitution ──────────────────────────────────────────

    /**
     * The behaviour a seller actually expects, and the one that was missing.
     *
     * They save a premium 🔥 whose fallback IS 🔥 and report «I set it up and nothing happened» —
     * correctly, because the bot's own ~600 messages were written with plain glyphs and no library
     * edit reaches one of them. The library therefore doubles as a substitution table.
     */
    public function test_a_saved_emoji_replaces_its_own_glyph_in_message_text(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
        ]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'پیشنهاد ویژه 🔥 امروز']],
            'sendMessage',
            $tenant->fresh(),
        );

        $this->assertSame('HTML', $out['json']['parse_mode']);
        $this->assertStringContainsString(self::TAG, $out['json']['text']);
        $this->assertStringContainsString('پیشنهاد ویژه', $out['json']['text']);
    }

    public function test_substitution_stops_when_the_shop_turns_it_off(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
        ], auto: false);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'داغ 🔥']],
            'sendMessage',
            $tenant->fresh(),
        );

        $this->assertSame('داغ 🔥', $out['json']['text']);
        $this->assertArrayNotHasKey('parse_mode', $out['json']);
    }

    public function test_a_shop_that_cannot_send_custom_emoji_substitutes_nothing(): void
    {
        // With the gate shut this would expand every glyph into a tag and strip every tag back to the
        // glyph — work with no effect, on every message the bot sends.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, library: ['fire' => ['id' => '5368324170671202286', 'fallback' => '🔥']]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'داغ 🔥']],
            'sendMessage',
            $tenant->fresh(),
        );

        $this->assertSame('داغ 🔥', $out['json']['text']);
    }

    public function test_a_word_used_as_a_fallback_is_never_substituted(): void
    {
        // «ok», «vip», «24» are legitimate stand-ins — and they are WORDS. Replacing every «ok» in
        // every message with an emoji entity is not what anybody meant. Punctuation is the dangerous
        // case rather than the harmless one: «?» is no letter and no digit, and it is in nearly every
        // message the bot sends.
        $glyphs = PremiumEmoji::glyphMap([
            'ok' => ['id' => '111', 'fallback' => 'ok'],
            'vip' => ['id' => '222', 'fallback' => 'VIP'],
            'huh' => ['id' => '444', 'fallback' => '?'],
            'dash' => ['id' => '555', 'fallback' => '-'],
            'fire' => ['id' => '333', 'fallback' => '🔥'],
        ]);

        $this->assertSame(['🔥' => '333'], $glyphs);
        $this->assertSame('ok VIP - چطور؟?', PremiumEmoji::substituteGlyphs('ok VIP - چطور؟?', $glyphs));
    }

    public function test_a_glyph_inside_an_existing_tag_is_not_wrapped_again(): void
    {
        $glyphs = ['🔥' => '5368324170671202286'];

        $this->assertSame(
            'x '.self::TAG.' y',
            PremiumEmoji::substituteGlyphs('x '.self::TAG.' y', $glyphs),
            'a glyph that is already premium must not be nested inside a second tag',
        );
    }

    public function test_a_skin_toned_glyph_wins_over_the_base_it_contains(): void
    {
        // Both saved, so the longer sequence has to match first — otherwise the base substitution
        // lands inside the first tag and produces nested markup, which Telegram refuses outright.
        $glyphs = PremiumEmoji::glyphMap([
            'up' => ['id' => '111', 'fallback' => '👍'],
            'uplight' => ['id' => '222', 'fallback' => '👍🏻'],
        ]);

        $out = PremiumEmoji::substituteGlyphs('👍🏻', $glyphs);

        $this->assertSame('<tg-emoji emoji-id="222">👍🏻</tg-emoji>', $out);
        $this->assertSame(1, substr_count($out, '<tg-emoji'));
    }

    public function test_the_emoji_selector_is_tolerated_in_both_directions(): void
    {
        // «⚙️» (U+2699 U+FE0F) and «⚙» (U+2699) are one emoji to a reader. A shop saved the first and
        // its plan names carry the second — or the reverse — and the substitution has to catch both.
        $glyphs = PremiumEmoji::glyphMap(['gear' => ['id' => '777', 'fallback' => "⚙\u{FE0F}"]]);

        $withSelector = PremiumEmoji::substituteGlyphs("تنظیمات ⚙\u{FE0F}", $glyphs);
        $without = PremiumEmoji::substituteGlyphs('تنظیمات ⚙', $glyphs);

        $this->assertSame(1, substr_count($withSelector, '<tg-emoji emoji-id="777">'));
        $this->assertSame(1, substr_count($without, '<tg-emoji emoji-id="777">'));
    }

    public function test_substitution_is_capped_so_a_long_broadcast_cannot_explode(): void
    {
        $glyphs = ['🔥' => '5368324170671202286'];
        $text = str_repeat('🔥', PremiumEmoji::MAX_AUTO + 10);

        $out = PremiumEmoji::substituteGlyphs($text, $glyphs);

        $this->assertSame(PremiumEmoji::MAX_AUTO, substr_count($out, '<tg-emoji'));
        $this->assertStringEndsWith('🔥', $out, 'the overflow stays as plain glyphs rather than being dropped');
    }

    public function test_a_typed_shortcode_still_decides_its_own_spot(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
            'other' => ['id' => '999', 'fallback' => '✅'],
        ]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => ':other: و 🔥']],
            'sendMessage',
            $tenant->fresh(),
        );

        $this->assertStringContainsString('<tg-emoji emoji-id="999">✅</tg-emoji>', $out['json']['text']);
        $this->assertStringContainsString(self::TAG, $out['json']['text']);
        $this->assertSame(2, substr_count($out['json']['text'], '<tg-emoji'));
    }

    public function test_the_auto_switch_survives_a_library_edit(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, auto: false);
        PremiumEmoji::save($tenant, library: ['fire' => ['id' => '1', 'fallback' => '🔥']]);

        $this->assertFalse(PremiumEmoji::autoApply($tenant->fresh()));
        $this->assertTrue(PremiumEmoji::enabled($tenant->fresh()), 'and so does the capability probe');
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'type' => 'seller',
            'name' => 'Shop',
            'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token',
            'status' => 'active',
            'currency' => 'IRT',
            'branding' => ['admin_ids' => [999]],
        ]);
    }

    // ── one emoji, several glyphs ────────────────────────────────────────

    /**
     * The complaint that produced this: «you write the money icon several ways, and it only replaces
     * one of them».
     *
     * A library keyed one-glyph-per-entry covered 💰 and left 💵, 👛 and 🪙 plain — so the seller saw
     * the emoji applied in some screens and not others, which reads as broken rather than as a
     * limitation. One premium emoji now stands in for as many plain glyphs as the shop lists.
     */
    public function test_one_premium_emoji_can_replace_several_plain_glyphs(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'money' => [
                'id' => '5368324170671202286',
                'fallback' => '💰',
                'glyphs' => ['💵', '👛', '🪙'],
            ],
        ]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'موجودی 💰 و شارژ 💵 و کیف 👛 و سکه 🪙']],
            'sendMessage',
            $tenant->fresh(),
        );

        // Four glyphs, four entities, one id — the whole point.
        $this->assertSame(4, substr_count($out['json']['text'], 'emoji-id="5368324170671202286"'));
        foreach (['💰', '💵', '👛', '🪙'] as $glyph) {
            $this->assertStringContainsString($glyph, $out['json']['text'], "the {$glyph} fallback is kept");
        }
    }

    public function test_an_alias_that_is_a_plain_word_is_still_refused(): void
    {
        // Aliases go through the same ASCII rule as the primary fallback: replacing every «ok» in
        // every message with an entity is not what a seller means by «this also means money».
        $map = PremiumEmoji::glyphMap([
            'money' => ['id' => '111', 'fallback' => '💰', 'glyphs' => ['ok', '-', '💵']],
        ]);

        $this->assertArrayHasKey('💰', $map);
        $this->assertArrayHasKey('💵', $map);
        $this->assertArrayNotHasKey('ok', $map);
        $this->assertArrayNotHasKey('-', $map);
    }

    // ── two entries cannot own one glyph ────────────────────────────────

    /**
     * «I change one and two change together.»
     *
     * glyphMap keeps the FIRST owner of a glyph and silently drops the rest, so a second entry
     * claiming 💰 governs nothing — and the seller's edits to it appear to do nothing, or to change
     * the other one. It cannot be resolved automatically (only the seller knows which they meant), so
     * the collision is reported instead.
     */
    public function test_a_glyph_already_taken_names_the_entry_that_owns_it(): void
    {
        $library = [
            'money' => ['id' => '111', 'fallback' => '💰', 'glyphs' => ['💵']],
            'fire' => ['id' => '222', 'fallback' => '🔥'],
        ];

        $this->assertSame('money', PremiumEmoji::glyphOwner($library, '💰'));
        $this->assertSame('money', PremiumEmoji::glyphOwner($library, '💵'), 'an alias counts as owned');
        $this->assertSame('fire', PremiumEmoji::glyphOwner($library, '🔥'));
        $this->assertNull(PremiumEmoji::glyphOwner($library, '🎁'));

        // An entry never collides with itself — that is how «edit my own aliases» stays possible.
        $this->assertNull(PremiumEmoji::glyphOwner($library, '💵', exceptName: 'money'));
    }

    public function test_the_selector_variant_of_a_glyph_is_the_same_glyph(): void
    {
        // «⚙️» and «⚙» read identically, so claiming one must claim the other — otherwise two entries
        // fight over what a reader sees as one emoji.
        $library = ['cog' => ['id' => '111', 'fallback' => "⚙\u{FE0F}"]];

        $this->assertSame('cog', PremiumEmoji::glyphOwner($library, '⚙'));
        $this->assertSame('cog', PremiumEmoji::glyphOwner($library, "⚙\u{FE0F}"));
    }

    // ── per-entry auto-apply ────────────────────────────────────────────

    /**
     * «It appeared in places I never wanted it.»
     *
     * The shop-wide switch was all-or-nothing, so one over-eager emoji — whose glyph the bot happens
     * to print on a screen the seller did not want touched — forced substitution off for everything.
     */
    public function test_one_entry_can_be_kept_by_name_only_while_the_others_substitute(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
            'gift' => ['id' => '999', 'fallback' => '🎁', 'auto' => false],
        ]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['chat_id' => 1, 'text' => 'حراج 🔥 با هدیه 🎁 و :gift: هم']],
            'sendMessage',
            $tenant->fresh(),
        );

        $text = $out['json']['text'];
        $this->assertStringContainsString('emoji-id="5368324170671202286"', $text, '🔥 still substitutes');
        // The bare 🎁 is left alone; the one written as «:gift:» is not.
        $this->assertSame(1, substr_count($text, 'emoji-id="999"'), 'only the :gift: shortcode became an entity');
        $this->assertStringNotContainsString(':gift:', $text, 'the shortcode itself is consumed');
    }

    public function test_an_existing_library_keeps_substituting_after_the_upgrade(): void
    {
        // Entries saved before aliases existed have no `glyphs` and no `auto`, and must behave exactly
        // as they did — a silent opt-out on upgrade would look like the feature breaking itself.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
        ]);

        $entry = PremiumEmoji::library($tenant->fresh())['fire'];

        $this->assertTrue($entry['auto']);
        $this->assertSame([], $entry['glyphs']);
        $this->assertSame(['🔥'], PremiumEmoji::glyphsOf($entry));
    }

    // ── the shop's library reaches its BUTTONS ──────────────────────────

    /**
     * The other half of «some places yes, some no» — and the bigger half.
     *
     * Glyph substitution ran on text and captions and stopped at `reply_markup`, so a shop that saved
     * a premium 🛒 saw it in sentences and never on «🛒 خرید سرویس» — which is where a customer
     * actually looks, because this bot is mostly buttons. Nobody chose that boundary; the glyph map
     * simply was not passed down.
     */
    public function test_a_saved_glyph_becomes_the_buttons_premium_icon(): void
    {
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'cart' => ['id' => '5368324170671202286', 'fallback' => '🛒'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🛒 خرید سرویس', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('5368324170671202286', $button->icon_custom_emoji_id);
        $this->assertSame('خرید سرویس', $button->text, 'the glyph moved into the icon slot');
    }

    public function test_an_alias_works_on_a_button_too(): void
    {
        // One premium wallet icon, every plain money glyph the bot writes — buttons included.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'money' => ['id' => '777', 'fallback' => '💰', 'glyphs' => ['👛']],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('👛 کیف پول', callback_data: 'menu:wallet'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('777', $button->icon_custom_emoji_id);
        $this->assertSame('کیف پول', $button->text);
    }

    public function test_a_button_keeps_its_second_emoji_as_a_plain_glyph(): void
    {
        // Telegram gives a button ONE icon. The rest of the label is not a place to fail — it keeps
        // the ordinary glyph, which is what a reader sees anyway.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'cart' => ['id' => '111', 'fallback' => '🛒'],
            'fire' => ['id' => '222', 'fallback' => '🔥'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🛒 خرید 🔥 ویژه', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('111', $button->icon_custom_emoji_id);
        $this->assertStringContainsString('🔥', $button->text);
        $this->assertStringNotContainsString('tg-emoji', $button->text, 'no raw markup on a button, ever');
    }

    // ── where the seller put the emoji is where it stays ─────────────────

    public function test_an_emoji_written_at_the_en_d_of_a_label_does_not_jump_to_the_front(): void
    {
        // «وقتی اموجی پریمیوم اضافه میشه همیشه میره اول متن قرار میگیره، ولی اموجی عادی قشنگ آخر
        // متن قرار میگیره. هرچی هم ویرایش میزنم بازم اموجی پریمیوم اول متن میاد.»
        //
        // `icon_custom_emoji_id` is drawn BEFORE the label, always — Telegram gives no way to put
        // it after. So promoting whichever tag came first, wherever it sat, rewrote the label on
        // every send and no amount of re-editing could hold the emoji at the end.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'head' => ['id' => '111', 'fallback' => '🎧'],
        ], keepPosition: true);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('آلمان '.PremiumEmoji::tag('111', '🎧'), callback_data: 'x'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );
        $button = $out['json']['reply_markup']->inline_keyboard[0][0];

        $this->assertNull($button->icon_custom_emoji_id,
            'lifting it would move it to the front, which is the bug');
        $this->assertSame('آلمان 🎧', $button->text, 'it stays exactly where the seller typed it');
        $this->assertStringNotContainsString('tg-emoji', $button->text);
    }

    public function test_by_default_a_trailing_emoji_is_still_promoted_to_the_icon(): void
    {
        // The default matters more than either preference: this is what every shop had for the
        // life of the feature. Making position-keeping the RULE took working premium menus away
        // from shops that had never asked for anything to change — «کلا بعد از این آپدیت اموجی
        // های پریمیوم از داخل منوی کاربر پرید» and «واسه دکمه های اصلی میزنم اضافه نمیشه، یک
        // دوتاش شد» (the one or two being the buttons whose emoji happened to be first).
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'head' => ['id' => '111', 'fallback' => '🎧'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('آلمان '.PremiumEmoji::tag('111', '🎧'), callback_data: 'x'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );
        $button = $out['json']['reply_markup']->inline_keyboard[0][0];

        $this->assertSame('111', $button->icon_custom_emoji_id,
            'off by default: the shop keeps the premium emoji it paid for');
        $this->assertSame('آلمان', $button->text);
    }

    public function test_an_emoji_written_firs_t_still_becomes_the_premium_icon(): void
    {
        // The other half of the same rule: put it at the front and it is promoted, which is the
        // only position Telegram can render the premium artwork in.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'head' => ['id' => '111', 'fallback' => '🎧'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton(PremiumEmoji::tag('111', '🎧').' آلمان', callback_data: 'x'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );
        $button = $out['json']['reply_markup']->inline_keyboard[0][0];

        $this->assertSame('111', $button->icon_custom_emoji_id);
        $this->assertSame('آلمان', $button->text);
    }

    public function test_a_shortcode_in_a_label_still_wins_the_icon_slot(): void
    {
        // What the seller wrote deliberately outranks what substitution would have picked.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'cart' => ['id' => '111', 'fallback' => '🛒'],
            'gift' => ['id' => '222', 'fallback' => '🎁'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🛒 :gift: ویژه', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );

        $this->assertSame('222', $out['json']['reply_markup']->inline_keyboard[0][0]->icon_custom_emoji_id);
    }

    public function test_a_bottom_keyboard_button_gets_an_icon_as_well(): void
    {
        // KeyboardButton carries icon_custom_emoji_id too, and the reply menu is the one keyboard a
        // customer sees without opening anything.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: true, library: [
            'cart' => ['id' => '333', 'fallback' => '🛒'],
        ]);

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => [
                'keyboard' => [[['text' => '🛒 خرید سرویس']]],
                'resize_keyboard' => true,
            ]]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']['keyboard'][0][0];
        $this->assertSame('333', $button['icon_custom_emoji_id']);
        $this->assertSame('خرید سرویس', $button['text']);
    }

    public function test_a_shop_that_cannot_send_them_keeps_plain_button_labels(): void
    {
        // The gate shut, a button must read exactly as it always did — no icon, no missing glyph.
        $tenant = $this->tenant();
        PremiumEmoji::save($tenant, enabled: false, library: [
            'cart' => ['id' => '111', 'fallback' => '🛒'],
        ]);

        $markup = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🛒 خرید سرویس', callback_data: 'menu:buy'),
        );

        $out = PremiumEmoji::normalizeRequest(
            ['json' => ['text' => 'x', 'reply_markup' => $markup]],
            'sendMessage',
            $tenant->fresh(),
        );

        $button = $out['json']['reply_markup']->inline_keyboard[0][0];
        $this->assertSame('🛒 خرید سرویس', $button->text);
        $this->assertNull($button->icon_custom_emoji_id);
    }

    /** Telegram refuses the whole message when the text under a custom emoji is not itself an emoji. */
    public function test_a_library_entry_on_a_currency_sign_is_never_wrapped(): void
    {
        $this->assertSame([], PremiumEmoji::glyphsOf(['id' => '536', 'fallback' => '₿', 'glyphs' => ['₿']]));
        $this->assertSame('₿', PremiumEmoji::tag('536', '₿'));
        foreach (['🇩🇪', '1️⃣', '⭐', '❤️'] as $emoji) {
            $this->assertStringContainsString('<tg-emoji', PremiumEmoji::tag('536', $emoji), $emoji);
        }
    }
}
