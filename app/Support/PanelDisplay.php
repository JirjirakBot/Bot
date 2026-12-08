<?php

namespace App\Support;

use App\Models\Panel;
use App\Models\Tenant;

/**
 * How a server looks on the buttons customers pick it from — its colour and its emoji.
 *
 * «پشتیبانی از نام رنگی پنل در بخش تست»: every server in the free-test list and the buy list was
 * «🖥 name» in the same grey, so a seller had no way to make the fast server stand out, or to mark
 * the German one with a flag. Two settings per panel, in `panels.meta`:
 *
 *  · `display_color` — one of Telegram's three button styles, the same choices a custom gateway has
 *    (CustomGateways::COLORS), so the vocabulary is one the seller has already met.
 *  · `display_emoji` — replaces the 🖥. A premium emoji is stored as its <tg-emoji> tag (or a
 *    `:name:` shortcode from the shop's library) and, because it LEADS the label, the outgoing
 *    normalizer (PremiumEmoji via BotFactory::normalizeOutgoing) lifts it into the button's
 *    `icon_custom_emoji_id` — the only place a button can hold one.
 */
final class PanelDisplay
{
    public const DEFAULT_EMOJI = '🖥';

    /**
     * Stored in `display_emoji` for «🚫 بدون ایموجی» — the name alone, no 🖥 in front of it.
     *
     * «کاش میشد ایموجی اجباری این بخش رو حذف کنیم»: with no emoji set the 🖥 was forced, so a seller who
     * wanted plain names had to pick some emoji just to get rid of it.
     */
    public const NO_EMOJI = 'none';

    public const COLORS = CustomGateways::COLORS;

    public static function emoji(Panel $panel): ?string
    {
        $emoji = self::stored($panel);

        return $emoji !== '' && ! self::isNoEmoji($emoji) ? $emoji : null;
    }

    /** Did the seller choose «بدون ایموجی» for this server? */
    public static function hidesEmoji(Panel $panel): bool
    {
        return self::isNoEmoji(self::stored($panel));
    }

    /** The raw `display_emoji`, trimmed — '' when unset. */
    private static function stored(Panel $panel): string
    {
        return trim((string) (($panel->meta ?? [])['display_emoji'] ?? ''));
    }

    /**
     * Is this stored value the «بدون ایموجی» sentinel?
     *
     * Case-blind, so the two readers can never disagree: an exact match here beside a looser one in
     * emoji() would let a hand-edited «NONE» be neither hidden NOR a real emoji — printed on the
     * button as the word itself. An admin cannot type it (validEmoji refuses letters); this is for
     * rows written by anything else.
     */
    private static function isNoEmoji(string $value): bool
    {
        return strcasecmp($value, self::NO_EMOJI) === 0;
    }

    /**
     * The Telegram button style, or null for the default grey.
     *
     * `$tenant` is the bot the customer is in: a reseller's own colour for the server (ResellerCatalog)
     * wins over the shop's inside their bot, `none` meaning they chose no colour at all. Without it —
     * or with nothing chosen — it is the shop's colour, as it has always been.
     */
    public static function style(Panel $panel, ?Tenant $tenant = null): ?string
    {
        if ($tenant !== null && ($own = ResellerCatalog::panelStyle($tenant, (int) $panel->id)) !== null) {
            return $own === ResellerCatalog::NO_STYLE ? null : $own;
        }
        $color = (string) (($panel->meta ?? [])['display_color'] ?? '');

        return $color !== '' && isset(self::COLORS[$color]) ? $color : null;
    }

    /** «🇩🇪 آلمان» — the button label a customer reads, with the panel's own emoji, the 🖥, or neither. */
    public static function label(Panel $panel, int $limit = 28): string
    {
        $name = Ui::label((string) $panel->name, $limit);

        // «بدون ایموجی» on a name that cleans down to nothing (a stray direction mark, an imported
        // blank) would be a button with no text at all — and Telegram refuses the WHOLE keyboard for
        // one empty button, taking the test and buy menus down for every customer. The 🖥 stays then.
        if (self::hidesEmoji($panel) && $name !== '') {
            return $name;
        }

        return (self::emoji($panel) ?? self::DEFAULT_EMOJI).' '.$name;
    }

    /**
     * Is this ONE emoji — a glyph (flags and ZWJ sequences included), a premium tag, or a shortcode?
     *
     * Measured on what the reader sees: a premium tag is ~50 characters of markup for one glyph.
     */
    public static function validEmoji(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (preg_match('/^:[A-Za-z0-9_]{1,32}:$/', $value)) {
            return true;
        }

        $visible = PremiumEmoji::strip($value);
        // No letters or digits: «VIP» is a name, not an icon — and a label of two names reads badly.
        if (preg_match('/[\p{L}\p{N}]/u', $visible)) {
            return false;
        }

        return mb_strlen($visible) >= 1 && mb_strlen($visible) <= 8;
    }
}
