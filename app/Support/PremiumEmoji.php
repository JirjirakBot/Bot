<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Telegram premium (custom) emoji, everywhere the bot speaks.
 *
 * A custom emoji is not a character — it is an ENTITY pinned over a fallback character, and the only
 * way a bot can produce one is Telegram's own `<tg-emoji emoji-id="…">✨</tg-emoji>` HTML tag (or the
 * equivalent MessageEntity). That single fact decides the whole design here:
 *
 *  • It only renders where entities render. Message text and captions, yes. Inline-keyboard labels,
 *    reply-keyboard labels, callback answers, invoice titles — no, never, on any client. So the same
 *    markup has to mean «render it» in one place and «fall back to the plain glyph» in the other, or
 *    admins would see raw `<tg-emoji…>` printed on their own buttons.
 *
 *  • Telegram only lets a bot use one if the bot bought a username on Fragment, or — in private,
 *    group and supergroup chats only — if the bot's owner has Premium. So the feature is gated per
 *    shop and ships off: with the gate closed every tag degrades to its fallback glyph and nothing
 *    breaks. Channels get a second gate of their own, inChannels(), because an owner-Premium bot
 *    loses its emoji there even with the first one open.
 *
 *  • Turning a tag into a rendered emoji means sending the message with parse_mode HTML, which means
 *    the REST of that message is suddenly HTML too. A plan called «A & B» would break the parse and
 *    Telegram would reject the whole send. escapeAround() is what makes «just type a tag anywhere»
 *    safe: the tags survive, everything around them is escaped.
 *
 * ── Why this is enforced at the API boundary ────────────────────────────────────────────────
 *
 * There are ~630 send sites in this application. Teaching each of them about custom emoji would mean
 * missing some, and the ones missed would be the ones that print raw markup at a customer. Instead
 * BotFactory hangs normalizeRequest() on Nutgram's beforeApiRequest hook, so every outgoing call —
 * screens, jobs, broadcasts, cron notices, the mini-app's notifications — passes through here once,
 * and a new send site inherits the behaviour without knowing it exists.
 */
final class PremiumEmoji
{
    /** Telegram's own markup, and the only form stored anywhere in this application. */
    private const TAG = '/<tg-emoji\s+emoji-id\s*=\s*"(\d{1,24})"\s*>(.*?)<\/tg-emoji>/su';

    /**
     * The same markup after somebody HTML-escaped it. See unescape().
     *
     * The quote is an alternation because escapers disagree about it: `htmlspecialchars` with the
     * default flags leaves `"` alone, Laravel's `e()` turns it into `&quot;`, and `ENT_QUOTES` can
     * produce `&#34;`. A pattern that knew only one of them would recover the tag on some screens and
     * print it on others, which is the same bug with a smaller blast radius.
     */
    private const QUOTE = '(?:"|\'|&quot;|&#0*3[49];|&apos;)';

    /**
     * The same tag, but only when it OPENS the label — see splitLabel().
     *
     * Leading whitespace is allowed because « 🎧 آلمان» is the same intent as «🎧 آلمان»; anything
     * else before it is not.
     */
    private const LEADING_TAG = '/^\s*<tg-emoji\s+emoji-id\s*=\s*"\d{1,24}"\s*>.*?<\/tg-emoji>/su';

    private const ESCAPED_TAG = '/&lt;tg-emoji\s+emoji-id\s*=\s*'.self::QUOTE.'(\d{1,24})'.self::QUOTE.'\s*&gt;(.*?)&lt;\/tg-emoji&gt;/su';

    /** `:name:` — what an admin types instead of the tag, resolved from the shop's own library. */
    private const SHORTCODE = '/:([a-z0-9_]{1,32}):/i';

    /** Fields whose value is a caption/text and therefore CAN carry entities. */
    private const RICH_FIELDS = ['text', 'caption'];

    /**
     * A poll's own rich fields, each with the parse-mode parameter Telegram reads for it.
     *
     * Only for sendPoll. `description` is plain everywhere else — an invoice's, a bot's — so a rule
     * keyed on the field name alone would print the markup at a buyer. Telegram allows only custom
     * emoji in a poll's question and its options, and full formatting in its description, so this is
     * the one place a premium emoji in a poll can survive.
     */
    private const POLL_RICH_FIELDS = [
        'question' => 'question_parse_mode',
        'description' => 'description_parse_mode',
        'explanation' => 'explanation_parse_mode',
    ];

    /** Most glyphs one message will have swapped for a premium emoji. See substituteGlyphs(). */
    public const MAX_AUTO = 40;

    /**
     * Fields that are plain strings on the wire, whatever they look like.
     *
     * Everything here is somewhere a tag would be printed literally at the reader, so the tag is
     * reduced to its fallback glyph instead. In sendPoll, `question`, `description` and
     * `explanation` are rich instead, under their own parse-mode parameters — see POLL_RICH_FIELDS.
     */
    private const PLAIN_FIELDS = [
        'title', 'description', 'short_description', 'question', 'explanation',
        'first_name', 'last_name', 'name', 'error_message', 'switch_pm_text',
    ];

    // ── Reading the markup ──────────────────────────────────────────────────────────────────

    public static function has(?string $text): bool
    {
        return $text !== null && $text !== '' && str_contains($text, '<tg-emoji');
    }

    /** Every custom-emoji id mentioned in a string, in the order they appear. @return list<string> */
    public static function ids(?string $text): array
    {
        if (! self::has($text)) {
            return [];
        }
        preg_match_all(self::TAG, (string) $text, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * An escaped tag, back to a tag — because nobody ever means to SHOW the markup.
     *
     * `e()` on a value that holds a tag turns its `<` into `&lt;`, and after that nothing here can
     * recognise it: not has(), not strip(). So the message goes out with
     * `<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji>` printed at the reader, once per tag.
     * That is what happened on the custom-button screen — «۲۰۰ باگ در آوردم», with a photo of it.
     *
     * Fixing that one caller fixes that one screen. Doing it here fixes the class: there are ~630 send
     * sites, admin-authored text can carry a tag from four different wizards, and the transform that
     * breaks it is the ordinary, correct-looking one. A screen that escapes a tag by accident now
     * still shows the emoji — or its glyph, in a shop that cannot send custom emoji — and never the
     * markup. Nothing in this application deliberately prints that markup at anybody.
     */
    public static function unescape(string $text): string
    {
        if (! str_contains($text, '&lt;tg-emoji')) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::ESCAPED_TAG,
            fn (array $m): string => self::tag($m[1], html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            $text,
        );
    }

    /** The markup for one emoji. The fallback is what every non-premium viewer will actually see. */
    public static function tag(string $id, string $fallback): string
    {
        $fallback = trim($fallback) !== '' ? $fallback : '⭐';
        if (! self::isEmoji($fallback)) {
            return self::escape($fallback);
        }

        return '<tg-emoji emoji-id="'.preg_replace('/\D+/', '', $id).'">'.self::escape($fallback).'</tg-emoji>';
    }

    /**
     * Telegram takes a custom emoji only over text that is itself an emoji, and refuses the WHOLE message
     * (ENTITY_TEXT_INVALID) otherwise: «₿» is a currency sign, and one library entry on it took a page down.
     * A flag and a keycap (1️⃣) are emoji without being pictographs.
     */
    public static function isEmoji(string $text): bool
    {
        return preg_match('/^(?:\p{Extended_Pictographic}|[\x{1F1E6}-\x{1F1FF}]|[0-9#*]\x{FE0F}?\x{20E3})/u', trim($text)) === 1;
    }

    /**
     * The same string with every tag replaced by its fallback glyph.
     *
     * This is the safe form and the default: a button label, a callback answer, a bot whose owner
     * never bought a Fragment username. Nothing is lost that the reader could have seen anyway.
     */
    public static function strip(?string $text): string
    {
        if (! self::has($text)) {
            return (string) $text;
        }

        return (string) preg_replace_callback(
            self::TAG,
            fn (array $m): string => html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            (string) $text,
        );
    }

    /**
     * Cut a string to `$limit` characters the READER can count, never through a tag.
     *
     * A tag is ~50 characters of markup standing for one glyph, so `mb_substr($label, 0, 40)` on a
     * label with a premium emoji in it either eats the whole visible label or — worse — stops inside
     * the markup and leaves `<tg-emoji emoji-id="536` in the middle of a button, which Telegram
     * either prints or refuses. Tags count as their fallback glyph, which is exactly what somebody
     * looking at the button sees.
     */
    public static function truncate(string $text, int $limit): string
    {
        if ($limit <= 0) {
            return '';
        }
        if (! self::has($text)) {
            return mb_substr($text, 0, $limit);
        }

        $out = '';
        $used = 0;
        $offset = 0;

        if (preg_match_all(self::TAG, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                [$whole, $at] = $m[0];
                $plain = mb_substr(substr($text, $offset, $at - $offset), 0, max(0, $limit - $used));
                $out .= $plain;
                $used += mb_strlen($plain);
                $offset = $at + strlen($whole);

                $glyph = html_entity_decode($m[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $cost = max(1, mb_strlen($glyph));
                if ($used + $cost > $limit) {
                    return $out;   // no room for this emoji: stop rather than clip its markup
                }
                $out .= $whole;
                $used += $cost;
            }
        }

        return $out.mb_substr(substr($text, $offset), 0, max(0, $limit - $used));
    }

    /**
     * A button label as the phone will actually show it — the text, without the icon it lifted out.
     *
     * The reply keyboard needs this to recognise its own buttons. What a customer taps comes back as
     * an ordinary message containing the label's TEXT, and for a label holding a premium emoji that
     * is not the label as stored: splitLabel() has moved the first tag into the button's icon field
     * and reduced the rest to glyphs. Matching the stored string would silently fail for exactly the
     * buttons a shop bothered to decorate.
     */
    public static function buttonLabel(?Tenant $tenant, string $label): string
    {
        $config = self::config($tenant);
        $glyphs = ($config['enabled'] && ($config['auto'] ?? false)) ? self::glyphMap($config['library']) : [];

        // And with the digits the shop shows: a «۳ ماهه» button goes out as «3 ماهه» under
        // «🔢 اعداد لاتین», and «3 ماهه» is what a tap sends back. See LatinDigits.
        return LatinDigits::for($tenant, self::splitLabel(
            $label,
            $config['library'],
            $config['enabled'],
            $glyphs,
            (bool) ($config['keepPosition'] ?? false),
        )[0]);
    }

    /**
     * Will this label's premium emoji be drawn somewhere other than where the seller typed it?
     *
     * A button cannot hold an entity, so the emoji travels in `icon_custom_emoji_id` — and Telegram
     * draws that icon BEFORE the text, always. So an emoji typed at the END of a label silently
     * moves to the front on every send, and if the client or the bot cannot draw a button icon at
     * all it does not appear anywhere. Both are invisible to the seller at the moment they type it:
     * the screen that saved the name echoes the label back as TEXT, where the emoji renders exactly
     * where they put it, so the preview disagrees with the button.
     *
     * The answer is a warning at the point of entry rather than a silent rewrite, because both
     * behaviours are correct given how buttons work — what was missing is the shop being told.
     */
    public static function iconWouldMove(?Tenant $tenant, ?string $label): bool
    {
        if ($label === null || $label === '') {
            return false;
        }

        try {
            $config = self::config($tenant);
            // Gate shut, or the shop already asked for the emoji to stay put: nothing moves.
            if (! $config['enabled'] || ($config['keepPosition'] ?? false)) {
                return false;
            }

            $expanded = self::expand(self::unescape($label), $config['library']);
            if (($config['auto'] ?? false) && ! self::has($expanded)) {
                $expanded = self::substituteGlyphs($expanded, self::glyphMap($config['library']), limit: 1);
            }

            // A `:shortcode:` is exempt for the same reason splitLabel() exempts it: naming the
            // shop's emoji is markup, not a placement the seller chose.
            if (! self::has($expanded) || preg_match(self::SHORTCODE, self::unescape($label))) {
                return false;
            }

            return ! preg_match(self::LEADING_TAG, $expanded);
        } catch (Throwable) {
            return false;
        }
    }

    /** HTML-escape a string for Telegram's HTML parse mode (only these three matter to it). */
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Escape everything EXCEPT the tags — the transform that lets a tag be typed into any text.
     *
     * Without it, turning parse_mode on for the sake of one emoji would silently change how the rest
     * of the message is read, and an ampersand in a shop's own name would take the whole send down.
     */
    public static function escapeAround(string $text): string
    {
        $out = '';
        $offset = 0;

        if (preg_match_all(self::TAG, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                [$whole, $at] = $m[0];
                $out .= self::escape(substr($text, $offset, $at - $offset));
                $out .= self::tag($m[1][0], html_entity_decode($m[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $offset = $at + strlen($whole);
            }
        }

        return $out.self::escape(substr($text, $offset));
    }

    /**
     * `:name:` → the shop's own emoji, so nobody has to paste a 19-digit id into a welcome message.
     *
     * An unknown shortcode is left exactly as typed. People write «12:30» and «:)» in bot texts, and
     * a library lookup is not a licence to eat text that was never meant as a shortcode.
     *
     * @param  array<string, array{id:string, fallback:string}>  $library
     */
    public static function expand(string $text, array $library): string
    {
        if ($library === [] || ! str_contains($text, ':')) {
            return $text;
        }

        return (string) preg_replace_callback(self::SHORTCODE, function (array $m) use ($library): string {
            $entry = $library[mb_strtolower($m[1])] ?? null;

            return $entry ? self::tag((string) $entry['id'], (string) ($entry['fallback'] ?? '⭐')) : $m[0];
        }, $text);
    }

    /**
     * The other way a shop's library gets used: every matching GLYPH becomes the premium emoji.
     *
     * A shortcode has to be typed. That is right for a name nobody would otherwise write — but it is
     * not how a seller actually thinks about this feature. They save a premium 🔥 whose fallback IS
     * 🔥, expect the bot's own 🔥 to become it, and reasonably report «I set it up and nothing
     * happened»: the bot's ~600 messages were written with plain glyphs long before their library
     * existed, and no amount of library editing changes one of them.
     *
     * So the library doubles as a substitution table, keyed on the fallback glyph. `:name:` still
     * works and still wins — this only touches glyphs that survived expansion.
     *
     * One pass over an alternation, longest glyph first, rather than a str_replace per entry: a shop
     * holding both 👍 and 👍🏻 would otherwise have the second substitution land INSIDE the first
     * one's tag and nest them, which Telegram refuses outright.
     *
     * @param  array<string, string>  $glyphs  glyph => emoji id, longest glyph first
     */
    public static function substituteGlyphs(string $text, array $glyphs, int $limit = self::MAX_AUTO): string
    {
        if ($glyphs === [] || $text === '') {
            return $text;
        }

        $pattern = '/'.implode('|', array_map(fn (string $g) => preg_quote($g, '/'), array_keys($glyphs))).'/u';
        $done = 0;
        $replace = function (string $chunk) use ($pattern, $glyphs, $limit, &$done): string {
            return (string) preg_replace_callback($pattern, function (array $m) use ($glyphs, $limit, &$done): string {
                // Capped rather than unbounded: a message is allowed 4096 characters after entities
                // are parsed, but the entity list itself is finite too, and «every glyph in a long
                // broadcast» is how a cosmetic feature turns into a refused send.
                if ($done >= $limit) {
                    return $m[0];
                }
                $done++;

                return self::tag($glyphs[$m[0]], $m[0]);
            }, $chunk);
        };

        // Only the stretches BETWEEN existing tags: a glyph sitting inside one is already premium,
        // and wrapping it again would nest.
        $out = '';
        $offset = 0;
        if (preg_match_all(self::TAG, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                [$whole, $at] = $m[0];
                $out .= $replace(substr($text, $offset, $at - $offset));
                $out .= $whole;
                $offset = $at + strlen($whole);
            }
        }

        return $out.$replace(substr($text, $offset));
    }

    /**
     * The shop's library as a substitution table: glyph => id, longest glyph first.
     *
     * A fallback with any ASCII character in it is skipped. Some are legitimate stand-ins — «ok»,
     * «VIP», «24» — but they are WORDS, and replacing every «ok» in every message with an emoji entity
     * is not what anybody meant. The rule is deliberately ASCII rather than «no letters or digits»,
     * because the dangerous cases are the punctuation ones: a fallback of «?» or «-» is neither a
     * letter nor a digit, and it appears in almost every message the bot sends.
     *
     * @param  array<string, array{id:string, fallback:string}>  $library
     * @return array<string, string>
     */
    public static function glyphMap(array $library): array
    {
        $map = [];

        foreach ($library as $entry) {
            $id = preg_replace('/\D+/', '', (string) ($entry['id'] ?? ''));

            // An entry can be kept «by name only» — see the per-entry `auto` flag. That is the answer
            // to «it appeared in places I never wanted it»: the shop-wide switch was all-or-nothing,
            // so a single over-eager emoji forced the seller to turn substitution off entirely.
            if ($id === '' || ($entry['auto'] ?? true) === false) {
                continue;
            }

            foreach (self::glyphsOf($entry) as $glyph) {
                $map[$glyph] ??= (string) $id;

                // Emoji presentation selector (U+FE0F) tolerated in both directions: «⚙️» and «⚙» are
                // the same emoji to a reader, and a shop whose saved glyph carries the selector while
                // its own plan names do not would otherwise see the substitution skip half the text.
                $bare = str_replace("\u{FE0F}", '', $glyph);
                if ($bare !== '' && $bare !== $glyph) {
                    $map[$bare] ??= (string) $id;
                }
            }
        }

        // Longest first, so 👍🏻 is matched before the 👍 inside it.
        uksort($map, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $map;
    }

    /**
     * Every plain glyph one entry stands in for: its own fallback, plus the aliases a shop added.
     *
     * The aliases are the fix for the complaint that started this: the bot writes «money» as 💰 in one
     * screen, 💵 in another and 👛 on the wallet, so a library keyed one-glyph-per-entry replaced a
     * third of them and looked broken. One premium emoji, several plain glyphs it replaces.
     *
     * ASCII is refused here rather than at the call sites. Some fallbacks are legitimate stand-ins —
     * «ok», «VIP», «24» — but they are WORDS, and swapping every «ok» in every message for an entity
     * is not what anybody meant. The rule is ASCII rather than «no letters or digits» because the
     * dangerous cases are the punctuation ones: «?» or «-» is neither, and appears in almost every
     * message the bot sends.
     *
     * @param  array{id?:string, fallback?:string, glyphs?:array<int,string>, auto?:bool}  $entry
     * @return list<string>
     */
    public static function glyphsOf(array $entry): array
    {
        $out = [];

        foreach (array_merge([$entry['fallback'] ?? ''], array_values((array) ($entry['glyphs'] ?? []))) as $glyph) {
            $glyph = trim((string) $glyph);
            if ($glyph !== '' && ! preg_match('/[\x00-\x7F]/', $glyph) && self::isEmoji($glyph) && ! in_array($glyph, $out, true)) {
                $out[] = $glyph;
            }
        }

        return $out;
    }

    /**
     * Which OTHER entry already stands in for this glyph, if any.
     *
     * Two entries claiming one glyph is the defect behind «I edit one and two change together»:
     * glyphMap keeps the first and silently drops the second, so the seller's edit lands on an entry
     * that no longer governs anything. It cannot be resolved automatically — only the seller knows
     * which of the two they meant — so the save is refused and this names the owner.
     *
     * @param  array<string, array{id:string, fallback:string, glyphs?:array<int,string>, auto?:bool}>  $library
     */
    public static function glyphOwner(array $library, string $glyph, ?string $exceptName = null): ?string
    {
        $glyph = trim($glyph);
        $bare = str_replace("\u{FE0F}", '', $glyph);

        foreach ($library as $name => $entry) {
            if ($name === $exceptName) {
                continue;
            }
            foreach (self::glyphsOf($entry) as $owned) {
                if ($owned === $glyph || str_replace("\u{FE0F}", '', $owned) === $bare) {
                    return (string) $name;
                }
            }
        }

        return null;
    }

    // ── Keywords: a product's emoji read off its NAME ───────────────────────────────────────

    /** Most keywords one library entry keeps, and the longest one. */
    public const MAX_KEYWORDS = 20;

    public const MAX_KEYWORD_LENGTH = 32;

    /**
     * Fold a word so «ي»/«ك» (Arabic keyboard) match «ی»/«ک», case is ignored, and ZWNJ is a space.
     */
    public static function foldKeyword(string $text): string
    {
        $text = str_replace(["\u{064A}", "\u{0643}", "\u{200C}", "\u{200F}", "\u{200E}"], ["\u{06CC}", "\u{06A9}", ' ', '', ''], $text);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * The keywords of one entry, folded and de-duplicated.
     *
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    public static function keywordsOf(array $entry): array
    {
        $out = [];
        foreach ((array) ($entry['keywords'] ?? []) as $word) {
            $word = mb_substr(self::foldKeyword((string) $word), 0, self::MAX_KEYWORD_LENGTH);
            if ($word !== '' && ! in_array($word, $out, true)) {
                $out[] = $word;
            }
        }

        return array_slice($out, 0, self::MAX_KEYWORDS);
    }

    /** Which OTHER entry already owns this keyword (folded), if any. */
    public static function keywordOwner(array $library, string $word, ?string $exceptName = null): ?string
    {
        $word = self::foldKeyword($word);
        foreach ($library as $name => $entry) {
            if ($name !== $exceptName && in_array($word, self::keywordsOf($entry), true)) {
                return (string) $name;
            }
        }

        return null;
    }

    public static function hasKeywords(array $library): bool
    {
        foreach ($library as $entry) {
            if (self::keywordsOf($entry) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The library entry whose keyword appears in `$text` as a WHOLE word, or null.
     *
     * Whole word means not touching another letter or digit: «کانادا» must not match «کانا», and
     * «uk» must not fire inside «bulk». The longest matching keyword wins, so «تلگرام پریمیوم» beats
     * a plain «تلگرام»; on a tie the library's own order decides.
     *
     * @param  array<string, array<string, mixed>>  $library
     * @return array{name:string, id:string, fallback:string}|null
     */
    public static function matchKeyword(string $text, array $library): ?array
    {
        $haystack = self::foldKeyword(self::strip($text));
        if ($haystack === '' || $library === []) {
            return null;
        }

        $best = null;
        $bestLen = 0;
        foreach ($library as $name => $entry) {
            $id = preg_replace('/\D+/', '', (string) ($entry['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            foreach (self::keywordsOf($entry) as $word) {
                $len = mb_strlen($word);
                if ($len > $bestLen
                    && preg_match('/(?<![\p{L}\p{N}_])'.preg_quote($word, '/').'(?![\p{L}\p{N}_])/u', $haystack)) {
                    $best = ['name' => (string) $name, 'id' => $id, 'fallback' => (string) ($entry['fallback'] ?? '⭐')];
                    $bestLen = $len;
                }
            }
        }

        return $best;
    }

    /**
     * Does this label already open with an emoji (plain, premium tag or `:shortcode:`)?
     * A seller who typed one chose it; the keyword never overrides that.
     */
    public static function opensWithEmoji(string $label): bool
    {
        $label = ltrim($label, " \t\n\r\u{200F}\u{200E}\u{200C}");
        if ($label === '') {
            return false;
        }
        if (preg_match(self::LEADING_TAG, $label) || preg_match('/^:[a-z0-9_]{1,32}:/i', $label)) {
            return true;
        }

        return (bool) preg_match('/^[\x{1F000}-\x{1FAFF}\x{2190}-\x{2BFF}\x{FE0F}\x{1F1E6}-\x{1F1FF}\p{So}]/u', $label);
    }

    /**
     * The keyword switch: on when the seller said so, otherwise on exactly when the library has
     * keywords — so a shop that never added one sees nothing change.
     */
    public static function keywordAuto(Tenant $tenant): bool
    {
        $set = $tenant->branding['premium_emoji']['keyword_auto'] ?? null;

        return $set === null ? self::hasKeywords(self::library($tenant)) : (bool) $set;
    }

    /**
     * What decorate() needs about a shop, cached for a moment: a catalogue draws dozens of labels
     * and each must not cost a tenant query. save() drops it, so an edit is seen at once.
     *
     * @return array{on: bool, library: array<string, array<string, mixed>>}
     */
    private static function keywordProfile(int $tenantId): array
    {
        try {
            return Cache::remember('premium_emoji:kw:'.$tenantId, 60, function () use ($tenantId): array {
                $tenant = Tenant::query()->find($tenantId);
                if (! $tenant || ! self::enabled($tenant) || ! self::keywordAuto($tenant)) {
                    return ['on' => false, 'library' => []];
                }
                $library = array_filter(self::library($tenant), fn (array $e) => self::keywordsOf($e) !== []);

                return ['on' => $library !== [], 'library' => $library];
            });
        } catch (Throwable) {
            return ['on' => false, 'library' => []];
        }
    }

    /**
     * Prepend the premium emoji whose keyword the product's NAME contains, when the label has none.
     *
     * Applied where product, category and virtual-service button labels are built — never to the
     * mini app, which strips tags. Passing the tenant id (not the model) keeps callers one-liners.
     * No keywords, switch off, premium display off, or a label that already opens with an emoji:
     * the label comes back untouched.
     *
     * @param  string|null  $matchOn  the part to read keywords from (the name); defaults to the label
     */
    public static function decorate(?int $tenantId, string $label, ?string $matchOn = null): string
    {
        if (! $tenantId || $label === '' || self::opensWithEmoji($label)) {
            return $label;
        }
        $profile = self::keywordProfile($tenantId);
        if (! $profile['on']) {
            return $label;
        }
        $hit = self::matchKeyword($matchOn ?? $label, $profile['library']);

        return $hit ? self::tag($hit['id'], $hit['fallback']).' '.$label : $label;
    }

    // ── The shop's settings ─────────────────────────────────────────────────────────────────

    /** Is this shop allowed to emit real custom emoji? Off until a probe proves the bot can. */
    public static function enabled(Tenant $tenant): bool
    {
        return (bool) ($tenant->branding['premium_emoji']['enabled'] ?? false);
    }

    /**
     * Should a saved emoji also replace its own glyph wherever the bot already prints it?
     *
     * Defaults ON, and the default is the point: a shop that has done the work — saved a library and
     * passed the Fragment probe — wants those emoji used. Off leaves the strict `:name:`-only
     * behaviour for a seller who wants premium emoji in exactly the places they wrote them.
     */
    public static function autoApply(Tenant $tenant): bool
    {
        return (bool) ($tenant->branding['premium_emoji']['auto'] ?? true);
    }

    /**
     * Should an emoji stay where the seller typed it, even at the cost of the premium artwork?
     *
     * Telegram renders a button's custom emoji through `icon_custom_emoji_id`, which is drawn
     * BEFORE the label and nowhere else. So for «فروشگاه 🛒» there are exactly two outcomes and no
     * third, and two shops asked for opposite ones on the same day:
     *
     *   off (default) — the emoji is promoted to the icon and therefore MOVES to the front. The
     *     premium artwork shows. «هرچی اد میکنم اموجی پریمیوم داخل منوی کاربر نمیاد» is this being
     *     off… and briefly it was not, which is what took a working menu away from a shop that had
     *     never asked for anything to change.
     *   on — the emoji stays exactly where it was written and renders as its plain glyph. «وقتی
     *     اموجی پریمیوم اضافه میشه همیشه میره اول متن قرار میگیره» is this.
     *
     * Default OFF because that is what every shop had for the life of the feature, and a default
     * is the wrong place to settle a disagreement between two sellers. A shop that cares about
     * position turns it on; a shop that never thinks about it keeps the emoji it paid for.
     *
     * A leading emoji is unaffected either way: there is nothing to move.
     */
    public static function keepsPosition(Tenant $tenant): bool
    {
        return (bool) ($tenant->branding['premium_emoji']['keep_position'] ?? false);
    }

    /**
     * May this shop's premium emoji go into a CHANNEL post?
     *
     * Telegram's rule has two halves and channels sit on the wrong side of one of them: custom emoji
     * — text entities and a button's `icon_custom_emoji_id` alike — are allowed for a bot that
     * bought a username on Fragment, OR in messages to private/group/supergroup chats when the
     * bot's owner has Premium. Almost every shop here is the second kind. In a channel Telegram
     * accepts the post without a word and degrades it: text emoji fall back to their glyph, and a
     * button's icon is simply dropped. That second half is what sellers reported — «ایموجی پریمیوم
     * تو دکمه‌ی پست کانال می‌پره» — because lifting the emoji into the icon had already taken the
     * glyph OUT of the label, so the button reached the channel with no emoji at all.
     *
     * Nothing in the Bot API tells a bot which kind it is, so the seller says so. Default OFF: a
     * shop that never thought about it gets plain emoji in its channel (what Telegram would show
     * anyway), with the glyph kept in the button where a follower can see it.
     */
    public static function inChannels(Tenant $tenant): bool
    {
        return (bool) ($tenant->branding['premium_emoji']['channel'] ?? false);
    }

    /** How many inChannel() scopes are open right now. A counter, so nested scopes unwind right. */
    private static int $channelDepth = 0;

    /**
     * Run a send that is going to a CHANNEL, so the outgoing normalizer can apply the channel rule.
     *
     * The normalizer sees one API call and a chat id; a channel and a supergroup share the same
     * `-100…` shape, so it cannot tell on its own. The caller can — ChannelPostJob, and the
     * composer's preview, which must show the admin what the channel will show rather than what
     * their private chat would.
     *
     * @template T
     *
     * @param  callable(): T  $send
     * @return T
     */
    public static function inChannel(callable $send): mixed
    {
        self::$channelDepth++;
        try {
            return $send();
        } finally {
            self::$channelDepth--;
        }
    }

    public static function sendingToChannel(): bool
    {
        return self::$channelDepth > 0;
    }

    /**
     * Would a channel post with this text and these buttons lose premium emoji on the way?
     *
     * True when the post carries any — typed or pasted tags, `:name:` shortcodes, or glyphs the
     * shop's library would swap in — and the shop cannot put them in a channel. The composer uses
     * it to say so beside the preview, so «it was premium when I wrote it» is not a surprise.
     *
     * @param  list<string>  $labels  the button labels under the post
     */
    public static function degradesInChannel(?Tenant $tenant, string $text, array $labels = []): bool
    {
        if (! $tenant) {
            return false;
        }

        try {
            if (self::enabled($tenant) && self::inChannels($tenant)) {
                return false;
            }

            $library = self::library($tenant);
            $glyphs = (self::enabled($tenant) && self::autoApply($tenant)) ? self::glyphMap($library) : [];

            foreach (array_merge([$text], $labels) as $piece) {
                $piece = self::expand(self::unescape((string) $piece), $library);
                if (self::has($piece) || ($glyphs !== [] && self::has(self::substituteGlyphs($piece, $glyphs, limit: 1)))) {
                    return true;
                }
            }
        } catch (Throwable) {
            // cosmetic: never stop a preview over it
        }

        return false;
    }

    /** @return array<string, array{id:string, fallback:string}> name => emoji */
    public static function library(Tenant $tenant): array
    {
        $raw = $tenant->branding['premium_emoji']['library'] ?? [];

        return is_array($raw) ? self::normalizeLibrary($raw) : [];
    }

    /** @param array<string, array{id:string, fallback:string}> $library */
    public static function save(
        Tenant $tenant,
        ?bool $enabled = null,
        ?array $library = null,
        ?bool $auto = null,
        ?bool $keepPosition = null,
        ?bool $channel = null,
        ?bool $keywordAuto = null,
    ): void {
        $branding = $tenant->branding ?? [];
        $current = is_array($branding['premium_emoji'] ?? null) ? $branding['premium_emoji'] : [];

        $branding['premium_emoji'] = [
            'enabled' => $enabled ?? (bool) ($current['enabled'] ?? false),
            'auto' => $auto ?? (bool) ($current['auto'] ?? true),
            'keep_position' => $keepPosition ?? (bool) ($current['keep_position'] ?? false),
            'channel' => $channel ?? (bool) ($current['channel'] ?? false),
            // null = «follow the library»: on only while it holds keywords. See keywordAuto().
            'keyword_auto' => $keywordAuto ?? ($current['keyword_auto'] ?? null),
            'library' => self::normalizeLibrary($library ?? ($current['library'] ?? [])),
        ];

        // refresh() on the caller's own instance, not a fresh query: that instance is the one the
        // outgoing normalizer reads through (BotFactory captures it), so a screen that turns the
        // feature on must see it on for the very next message it sends — including its own «saved»
        // reply.
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
        try {
            Cache::forget('premium_emoji:kw:'.$tenant->id);
        } catch (Throwable) {
        }
    }

    /** @return array<string, array{id:string, fallback:string}> */
    private static function normalizeLibrary(mixed $library): array
    {
        $clean = [];
        foreach (is_array($library) ? $library : [] as $name => $entry) {
            $name = mb_strtolower(trim((string) $name));
            $id = preg_replace('/\D+/', '', (string) ($entry['id'] ?? ''));
            if ($name === '' || ! preg_match('/^[a-z0-9_]{1,32}$/', $name) || $id === '') {
                continue;
            }
            $glyphs = [];
            foreach ((array) ($entry['glyphs'] ?? []) as $glyph) {
                $glyph = mb_substr(trim((string) $glyph), 0, 8);
                if ($glyph !== '' && ! in_array($glyph, $glyphs, true)) {
                    $glyphs[] = $glyph;
                }
            }

            $clean[$name] = [
                'id' => $id,
                'fallback' => mb_substr(trim((string) ($entry['fallback'] ?? '')) ?: '⭐', 0, 8),
                // The extra plain glyphs this one premium emoji also replaces.
                'glyphs' => $glyphs,
                // Per-entry auto-apply. Defaults ON so an existing library behaves exactly as before.
                'auto' => (bool) ($entry['auto'] ?? true),
                // Words in a product name that pick this emoji. See matchKeyword().
                'keywords' => self::keywordsOf($entry),
            ];
        }

        return $clean;
    }

    // ── The outgoing normalizer ─────────────────────────────────────────────────────────────

    /**
     * This shop's emoji settings, in the shape the normalizer wants.
     *
     * Takes the Tenant rather than looking one up, and that is not merely an optimisation. The bot
     * TOKEN is all the API boundary would otherwise know about the caller, and `tenants.bot_token`
     * is an ENCRYPTED cast — Laravel's encryption is randomised, so the same token enciphers
     * differently every time and `where('bot_token', $token)` cannot match a row, ever. A lookup
     * written that way does not fail loudly; it returns null and the feature is quietly always off.
     *
     * BotFactory has the tenant in hand when it builds the bot, so it hands it over. That also makes
     * a change visible immediately: the captured instance is the one screens call save() on.
     *
     * @return array{enabled: bool, auto: bool, library: array<string, array{id:string, fallback:string}>}
     */
    public static function config(?Tenant $tenant): array
    {
        if (! $tenant) {
            return ['enabled' => false, 'auto' => false, 'keepPosition' => false, 'channel' => false, 'library' => []];
        }

        try {
            return [
                'enabled' => self::enabled($tenant),
                'auto' => self::autoApply($tenant),
                'keepPosition' => self::keepsPosition($tenant),
                'channel' => self::inChannels($tenant),
                'library' => self::library($tenant),
            ];
        } catch (Throwable) {
            // Never let emoji cosmetics stop a message going out.
            return ['enabled' => false, 'auto' => false, 'keepPosition' => false, 'channel' => false, 'library' => []];
        }
    }

    /**
     * Rewrite one outgoing Telegram request so custom emoji behave, wherever it came from.
     *
     * Called from Nutgram's beforeApiRequest hook for every API call the process makes. It must
     * never throw: a malformed keyboard is a cosmetic problem, and a normalizer that raises inside
     * the send path would turn it into a lost message.
     *
     * @param  array{json?: array<string,mixed>, multipart?: list<array{name:string,contents:mixed}>}  $request
     */
    public static function normalizeRequest(array $request, string $endpoint, ?Tenant $tenant): array
    {
        try {
            $method = self::methodName($endpoint);
            if ($method === '') {
                return $request;
            }
            $config = self::config($tenant);

            if (isset($request['json']) && is_array($request['json'])) {
                $request['json'] = self::rewrite($request['json'], $method, $config);

                return $request;
            }

            if (isset($request['multipart']) && is_array($request['multipart'])) {
                $flat = [];
                foreach ($request['multipart'] as $i => $part) {
                    if (is_array($part) && isset($part['name']) && ! isset($part['filename'])) {
                        $flat[(string) $part['name']] = $part['contents'] ?? null;
                    }
                }
                $rewritten = self::rewrite($flat, $method, $config);

                foreach ($request['multipart'] as $i => $part) {
                    $name = is_array($part) ? (string) ($part['name'] ?? '') : '';
                    if ($name !== '' && array_key_exists($name, $rewritten) && ! isset($part['filename'])) {
                        $request['multipart'][$i]['contents'] = $rewritten[$name];
                        unset($rewritten[$name]);
                    }
                }
                // A parse mode may have been ADDED rather than changed; multipart has no slot for it
                // unless we make one. Every one of them, not just `parse_mode`: a poll's question and
                // description have their own, and an escaped text without its mode reaches the reader
                // as «&amp;».
                foreach ($rewritten as $name => $value) {
                    if (str_ends_with((string) $name, 'parse_mode') && $value !== null) {
                        $request['multipart'][] = ['name' => $name, 'contents' => $value];
                    }
                }

                return $request;
            }
        } catch (Throwable) {
            // fall through with the request untouched
        }

        return $request;
    }

    /**
     * @param  array<string,mixed>  $params
     * @param  array{enabled: bool, library: array<string, array{id:string, fallback:string}>}  $config
     * @return array<string,mixed>
     */
    private static function rewrite(array $params, string $method, array $config): array
    {
        // A channel post from a shop that cannot put custom emoji in channels is handled exactly
        // like a shop that cannot send them at all: every tag back to its glyph, and — the part that
        // matters — the glyph STAYS in the button label instead of being lifted into an icon that
        // Telegram will drop. See inChannels().
        $capable = $config['enabled'] && (! self::sendingToChannel() || ($config['channel'] ?? false));
        $library = $config['library'];
        // Glyph substitution only when the shop CAN send custom emoji: with the gate shut it would
        // expand every glyph into a tag and then strip every tag back to the glyph — work with no
        // effect, on every message the bot sends.
        $glyphs = ($capable && ($config['auto'] ?? false)) ? self::glyphMap($library) : [];

        // Callback answers are toast popups with no entity support at all.
        $plainOnly = $method === 'answerCallbackQuery';

        foreach ($params as $key => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            if (! $plainOnly && in_array($key, self::RICH_FIELDS, true)) {
                $params = self::rewriteRich($params, $key, $value, $capable, $library, $glyphs);

                continue;
            }

            if ($method === 'sendPoll' && isset(self::POLL_RICH_FIELDS[$key])) {
                $params = self::rewriteRich($params, $key, $value, $capable, $library, $glyphs, self::POLL_RICH_FIELDS[$key]);

                continue;
            }

            if ($plainOnly || in_array($key, self::PLAIN_FIELDS, true)) {
                $expanded = self::expand(self::unescape($value), $library);
                if ($expanded !== $value || self::has($expanded)) {
                    $params[$key] = self::strip($expanded);
                }
            }
        }

        if ($method === 'sendPoll' && isset($params['options'])) {
            $params['options'] = self::pollOptions($params['options'], $capable, $library, $glyphs);
        }

        if (isset($params['reply_markup'])) {
            // `$glyphs` travels with it. Without that, a shop's library reached message text and never
            // its BUTTONS — and this bot is mostly buttons, so «🛒 خرید سرویس» kept the plain cart
            // while the same glyph in a sentence turned premium. That is the «some places yes, some
            // no» a seller reports, and it looks like the feature half-working rather than like a
            // boundary anybody chose.
            $params['reply_markup'] = self::keyboardEmoji(
                $params['reply_markup'], $library, $capable, $glyphs,
                (bool) ($config['keepPosition'] ?? false),
            );
        }

        return $params;
    }

    /**
     * A text or caption: expand shortcodes, then either render the tags or fall back to glyphs.
     *
     * @param  array<string,mixed>  $params
     * @param  array<string, array{id:string, fallback:string}>  $library
     * @param  array<string, string>  $glyphs  glyph => id, empty unless the shop opted into auto-apply
     * @return array<string,mixed>
     */
    private static function rewriteRich(array $params, string $key, string $value, bool $capable, array $library, array $glyphs = [], string $modeKey = 'parse_mode'): array
    {
        // An escaped tag is recovered before anything else looks at the text — see unescape().
        $value = self::unescape($value);
        // Shortcodes first, then the shop's glyphs — so a `:name:` the seller typed decides that spot
        // and substitution only sees what is left.
        $text = self::substituteGlyphs(self::expand($value, $library), $glyphs);

        if (! self::has($text)) {
            // Nothing premium in here; leave the caller's own formatting decisions alone.
            if ($text !== $value) {
                $params[$key] = $text;
            }

            return $params;
        }

        $mode = strtolower((string) ($params[$modeKey] ?? ''));

        if (! $capable) {
            $params[$key] = self::strip($text);

            return $params;
        }

        if ($mode === 'html') {
            // The caller is already writing HTML and owns its escaping; the tag is valid there.
            $params[$key] = $text;

            return $params;
        }

        if ($mode !== '') {
            // Markdown of either flavour cannot carry a tg-emoji tag, and switching the whole
            // message to HTML behind the caller's back would mangle their markdown.
            $params[$key] = self::strip($text);

            return $params;
        }

        $params[$key] = self::escapeAround($text);
        $params[$modeKey] = 'HTML';

        return $params;
    }

    /**
     * A poll's answer options: each one's `text` is rich under its own `text_parse_mode`.
     *
     * Every shape the list reaches this point in is accepted — Nutgram's InputPollOption objects on
     * the JSON path, an already-encoded JSON string on the multipart path, or plain arrays — and the
     * list goes back out as arrays (or as the string it came in as). Anything unreadable is left alone:
     * a poll with a plain option beats a poll that never left.
     *
     * @param  array<string, array{id:string, fallback:string}>  $library
     * @param  array<string, string>  $glyphs
     */
    private static function pollOptions(mixed $options, bool $capable, array $library, array $glyphs): mixed
    {
        $encoded = is_string($options);
        $list = $encoded ? json_decode($options, true) : $options;
        if (! is_array($list)) {
            return $options;
        }

        $out = [];
        foreach ($list as $option) {
            $option = is_object($option) ? json_decode((string) json_encode($option), true) : $option;
            if (! is_array($option) || ! is_string($option['text'] ?? null) || $option['text'] === '') {
                return $options;
            }
            $option = self::rewriteRich($option, 'text', $option['text'], $capable, $library, $glyphs, 'text_parse_mode');
            $out[] = array_filter($option, fn ($v) => $v !== null);
        }

        return $encoded ? json_encode($out, JSON_UNESCAPED_UNICODE) : $out;
    }

    /**
     * Buttons carry a custom emoji in a FIELD, not in their text — so the tag is moved, not printed.
     *
     * A button label is plain text on every Telegram client: no entities, no HTML, nothing. Writing
     * `<tg-emoji …>` into one prints those angle brackets at the reader. But both keyboard button
     * types have an `icon_custom_emoji_id`, an id shown as an icon before the label — which is the
     * same emoji in the only place a button can hold one.
     *
     * So a label's FIRST tag becomes the button's icon and leaves the text; any others fall back to
     * their glyphs, because a button has room for exactly one icon. A button that already names an
     * icon keeps it — the caller was more specific than this.
     *
     * Accepts every shape a keyboard reaches this point in: the Nutgram object on the JSON path, an
     * already-encoded JSON string on the multipart path, or a hand-built array.
     */
    private static function keyboardEmoji(
        mixed $markup,
        array $library,
        bool $capable,
        array $glyphs = [],
        bool $keepPosition = false,
    ): mixed {
        if (is_string($markup)) {
            $decoded = json_decode($markup, true);
            if (! is_array($decoded)) {
                return $markup;
            }

            return json_encode(
                self::keyboardEmoji($decoded, $library, $capable, $glyphs, $keepPosition),
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        }

        if (is_array($markup)) {
            foreach (['inline_keyboard', 'keyboard'] as $grid) {
                if (! isset($markup[$grid]) || ! is_array($markup[$grid])) {
                    continue;
                }
                foreach ($markup[$grid] as $r => $row) {
                    foreach ((array) $row as $c => $button) {
                        if (is_string($button)) {
                            $markup[$grid][$r][$c] = self::strip(self::expand($button, $library));

                            continue;
                        }
                        if (! is_array($button) || ! is_string($button['text'] ?? null)) {
                            continue;
                        }
                        [$text, $icon] = self::splitLabel($button['text'], $library,
                            $capable && empty($button['icon_custom_emoji_id']), $glyphs, $keepPosition);
                        $markup[$grid][$r][$c]['text'] = $text;
                        if ($icon !== null) {
                            $markup[$grid][$r][$c]['icon_custom_emoji_id'] = $icon;
                        }
                    }
                }
            }

            return $markup;
        }

        if (is_object($markup)) {
            foreach (['inline_keyboard', 'keyboard'] as $grid) {
                if (! isset($markup->{$grid}) || ! is_array($markup->{$grid})) {
                    continue;
                }
                foreach ($markup->{$grid} as $row) {
                    foreach ((array) $row as $button) {
                        if (! is_object($button) || ! is_string($button->text ?? null)) {
                            continue;
                        }
                        $free = $capable && ($button->icon_custom_emoji_id ?? null) === null;
                        [$text, $icon] = self::splitLabel($button->text, $library, $free, $glyphs, $keepPosition);
                        $button->text = $text;
                        if ($icon !== null) {
                            $button->icon_custom_emoji_id = $icon;
                        }
                    }
                }
            }
        }

        return $markup;
    }

    /**
     * One button label → the text it should carry, and the icon id to hang beside it (or null).
     *
     * @param  bool  $liftIcon  false when the shop cannot use custom emoji, or the button already has
     *                          an icon — either way every tag collapses to its fallback glyph
     * @return array{0:string, 1:?string}
     */
    private static function splitLabel(
        string $label,
        array $library,
        bool $liftIcon,
        array $glyphs = [],
        bool $keepPosition = false,
    ): array {
        // A shortcode the seller typed wins the icon slot; otherwise the first glyph the shop's
        // library covers is promoted. `limit: 1` because a button has exactly ONE icon — wrapping the
        // rest would only strip them back to their glyphs a line later.
        $expanded = self::expand(self::unescape($label), $library);
        if ($glyphs !== [] && ! self::has($expanded)) {
            $expanded = self::substituteGlyphs($expanded, $glyphs, limit: 1);
        }
        if (! self::has($expanded)) {
            return [$expanded, null];
        }

        if (! $liftIcon) {
            return [self::strip($expanded), null];
        }

        // Only an emoji the seller put FIRST may become the icon.
        //
        // `icon_custom_emoji_id` is drawn BEFORE the label, always — Telegram offers no way to put
        // it after. So lifting whichever tag happened to come first, wherever it sat, silently
        // rewrote the label: «آلمان 🎧» went out as icon 🎧 plus text «آلمان» and came back on the
        // phone as «🎧 آلمان». Reported exactly that way — «وقتی اموجی پریمیوم اضافه میشه همیشه
        // میره اول متن قرار میگیره، ولی اموجی عادی قشنگ آخر متن قرار میگیره» — and no amount of
        // re-editing could hold it at the end, because the move happened on every send.
        //
        // A tag anywhere else therefore stays where it was written and renders as its fallback
        // glyph. That is a real trade — the premium artwork is lost on that button — but it is the
        // half the seller can actually see and chose: they typed the emoji at the end. Put it at
        // the front and it is promoted, and the premium version is what shows.
        //
        // A `:shortcode:` is exempt, and the difference is intent. Typing `:gift:` is asking for
        // THE SHOP'S emoji by name — markup, chosen deliberately, with no opinion about pixels —
        // whereas a pasted premium emoji is content the seller placed somewhere on purpose. So the
        // shortcode keeps winning the icon slot wherever it sits, and only a real pasted emoji is
        // held to its position.
        $wroteShortcode = (bool) preg_match(self::SHORTCODE, self::unescape($label));

        if ($keepPosition && ! $wroteShortcode && ! preg_match(self::LEADING_TAG, $expanded)) {
            return [self::strip($expanded), null];
        }

        $icon = self::ids($expanded)[0] ?? null;
        // Drop only the tag the icon came from; whatever else the label holds keeps its glyph.
        $once = (string) preg_replace(self::TAG, '', $expanded, 1);
        $text = trim(self::strip($once));

        // A label that was NOTHING but the emoji would become an empty button, which Telegram
        // rejects — keep the glyph as the text in that case and let the icon repeat it.
        return [$text !== '' ? $text : self::strip($expanded), $icon];
    }

    /** `https://api.telegram.org/bot123:ABC/sendMessage` or plain `sendMessage` → `sendMessage`. */
    private static function methodName(string $endpoint): string
    {
        $path = parse_url($endpoint, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : $endpoint;
        $name = substr(strrchr('/'.$path, '/') ?: '', 1);

        return preg_match('/^[A-Za-z]+$/', $name) ? $name : '';
    }
}
