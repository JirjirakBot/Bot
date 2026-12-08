<?php

namespace App\Support;

use App\Models\Panel;
use App\Models\Tenant;

/**
 * What this shop calls «سرویس دلخواه» — in one place, so every screen says the same word.
 *
 * The name was typed out by hand in seven places: the two buy-menu buttons, the bottom keyboard,
 * the admin sale alert, the receipt-review caption, the admin service card and the exemption
 * report. A seller who sells it as «🧩 پکیج اختصاصی» could rename nothing, and a rename done in one
 * place would have left the other six disagreeing with it.
 *
 * ── Two texts, not one ──────────────────────────────────────────────────────────────────────
 *
 * Both are BotText keys, edited from «📝 متن‌های ربات» like every other sentence the bot says, rather
 * than MenuLabels entries: MenuLabels is the registry of MAIN-MENU buttons (MainMenuLayout::BUTTONS),
 * and this button lives one level down, inside «🛒 خرید سرویس». Putting it there would have made it a
 * main-menu button the layout screen then offered to place.
 *
 *  · `custom_service_name` — the bare name, as it appears inside a sentence: an invoice line, an
 *    admin alert, the «پلن» field of a service. Plain text: premium-emoji markup is reduced to its
 *    fallback glyph, because these lines are HTML-escaped and a tag would print as code.
 *  · `custom_service_button` — the button, defaulting to «🛠 {name}», so renaming the service renames
 *    the button too and a seller who wants a different icon can still override it on its own.
 */
final class CustomServiceName
{
    public const NAME_KEY = 'custom_service_name';

    public const BUTTON_KEY = 'custom_service_button';

    /** Where the button's colour is kept, in branding («🎨 رنگ دکمه» on the custom-service screen). */
    public const STYLE_KEY = 'custom_service_style';

    /** Where a panel's own colour for the button is kept, in panel meta («🛠 رنگ دکمهٔ سرویس دلخواه»). */
    public const PANEL_STYLE_KEY = 'custom_service_color';

    /** The stored value meaning «no colour on this server», as against «follow the shop» (absent). */
    public const PANEL_NONE = 'none';

    /**
     * The button's colour, or null for Telegram's own.
     *
     * Where the button is drawn FOR a server, that server's own colour wins over the shop-wide one;
     * a panel with none set follows the shop.
     */
    public static function style(Tenant $tenant, ?Panel $panel = null): ?string
    {
        $own = $panel ? self::panelStyle($panel) : false;
        if ($own !== false) {
            return $own;
        }

        return ButtonColor::normalize($tenant->branding[self::STYLE_KEY] ?? null);
    }

    /** The panel's own colour: false = follows the shop, null = explicitly none, else the style. */
    public static function panelStyle(Panel $panel): string|false|null
    {
        $raw = (string) (($panel->meta ?? [])[self::PANEL_STYLE_KEY] ?? '');
        if ($raw === '') {
            return false;
        }
        if ($raw === self::PANEL_NONE) {
            return null;
        }

        return ButtonColor::normalize($raw) ?? false;
    }

    /** Longest name a line or a button may carry, counted in visible characters (MenuLabels::MAX). */
    public const MAX = 40;

    /** The name as a sentence uses it — «سرویس دلخواه» unless the seller wrote their own. */
    public static function of(?Tenant $tenant): string
    {
        $default = BotText::BOT[self::NAME_KEY][1];
        if ($tenant === null) {
            return $default;
        }

        $raw = BotText::get($tenant, self::NAME_KEY);
        $plain = PremiumEmoji::strip(PremiumEmoji::expand($raw, PremiumEmoji::library($tenant)));
        $plain = trim((string) preg_replace('/\s+/u', ' ', $plain));

        return $plain === '' ? $default : mb_substr($plain, 0, self::MAX);
    }

    /**
     * The buy-menu button. Markup survives here — PremiumEmoji turns a typed premium emoji into the
     * button's icon at the API boundary — but line breaks do not, and the length is held to what a
     * button can show.
     */
    public static function button(Tenant $tenant): string
    {
        $label = BotText::get($tenant, self::BUTTON_KEY, ['name' => self::of($tenant)]);

        return MenuLabels::clean($label) ?? '🛠 '.self::of($tenant);
    }
}
