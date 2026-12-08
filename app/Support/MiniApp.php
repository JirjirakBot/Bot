<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Whether a shop offers the Telegram mini-app at all, and where it lives.
 *
 * One question asked in four places — the page controller, its data API, the main-menu button and the
 * bot's own menu button beside the message box — and the answer has three parts: the bot is on, the
 * seller has kept «🚀 مینی‌اپ» switched on in their menu layout, and there is a public HTTPS address
 * for Telegram to load it from.
 *
 * It lives here because the four asked it differently, and that was a real outage. The controller
 * 404s a shop that has switched the mini-app button off — deliberately, it is how a seller opts out —
 * while the bot's menu button only checked for an HTTPS base. So a shop that had turned the mini-app
 * off got a «مینی‌اپ» button next to the message box, for every customer, opening a 404 page. The
 * seller's own words: «پایین صفحه رو ببینید اینجوری شده… برای همه مشتری هام».
 */
final class MiniApp
{
    public const PAY_IN_BOT = 'miniapp_pay_in_bot';

    /**
     * `t.me/<bot>?start=admin_user_<bot_users.id>` — «👤 پروندهٔ مشتری در ربات» on a ticket in the mini
     * app: the customer's card (UserAdminScreen) in the bot, for staff who may open it. Saves looking the
     * customer up by hand to deal with what the ticket is about.
     */
    public const ADMIN_USER_START = 'admin_user_';

    public static function botLink(Tenant $tenant, ?string $payload): ?string
    {
        $handle = ltrim(trim((string) $tenant->bot_username), '@');
        if ($handle === '') {
            return null;
        }

        return $payload !== null && $payload !== '' ? "https://t.me/{$handle}?start={$payload}" : "https://t.me/{$handle}";
    }

    /** Does this shop offer the mini-app to its customers? */
    public static function offered(Tenant $tenant): bool
    {
        return $tenant->switch('bot', true) && ! self::closed($tenant);
    }

    /** Branding key of the shop's own «مینی‌اپ برای مشتری» switch: true = closed. */
    public const CLOSED_KEY = 'miniapp_off';

    /**
     * Has the shop closed the mini-app to its customers?
     *
     * Not the same question as «is the main-menu button shown»: that button ships OFF (the chat's menu
     * button already opens the app), so the app can no longer be tied to it. A shop that had hidden
     * the old button to close the app — a saved layout from before the redesign, which carries no
     * version stamp — stays closed (and MainMenuLayout::save() writes that down before it stamps).
     */
    public static function closed(Tenant $tenant): bool
    {
        $branding = (array) ($tenant->branding ?? []);
        if (array_key_exists(self::CLOSED_KEY, $branding)) {
            return (bool) $branding[self::CLOSED_KEY];
        }

        return MainMenuLayout::legacyHidMiniApp($tenant);
    }

    public static function setClosed(Tenant $tenant, bool $closed): void
    {
        $branding = (array) ($tenant->branding ?? []);
        $branding[self::CLOSED_KEY] = $closed;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * The shop's mini-app URL, or null when it has none to give.
     *
     * The HTTPS/localhost test is not fussiness: Telegram refuses to load a Web App over http and a
     * development tunnel address is not reachable from a customer's phone. A URL it cannot load is
     * worse than no button — it opens a blank sheet with the shop's name on it.
     */
    public static function url(Tenant $tenant): ?string
    {
        return self::offered($tenant) ? self::pageUrl($tenant) : null;
    }

    /**
     * The URL of the ADMIN's drag-and-drop menu editor, which is a different question.
     *
     * `offered()` asks «do this shop's CUSTOMERS get a web app». The editor is a tool for arranging
     * the customer menu, and a seller who has switched the mini-app off for customers is exactly the
     * seller most likely to be rearranging that menu. Gating the editor on `offered()` — which is what
     * the first version did — 404'd the page and refused every one of its API calls for those shops:
     * the feature existed and was unreachable, for no reason a seller could work out.
     *
     * So this needs only what Telegram needs: a public HTTPS address. The page it opens is an inert
     * shell; being admin is enforced on each API call, not by holding the link.
     */
    public static function adminUrl(Tenant $tenant): ?string
    {
        $url = self::pageUrl($tenant);

        return $url === null ? null : $url.'?tab=menu';
    }

    /**
     * The admin's ticket queue in the web app (`?tab=tickets`) — like adminUrl(), not gated on the
     * customer switch: a shop that keeps the web app from its customers still answers their tickets.
     */
    public static function ticketsUrl(Tenant $tenant): ?string
    {
        $url = self::pageUrl($tenant);

        return $url === null ? null : $url.'?tab=tickets';
    }

    /** The page address, ignoring whether the shop offers it — the shared half of the ones above. */
    private static function pageUrl(Tenant $tenant): ?string
    {
        $base = PublicUrl::base();

        if (! str_starts_with($base, 'https://') || str_contains($base, 'localhost') || ! $tenant->slug) {
            return null;
        }

        return "{$base}/app/{$tenant->slug}";
    }

    /**
     * A cache-busting stamp for a file under public/.
     *
     * The Telegram webview caches stylesheets hard — hard enough that a CSS fix can ship, be
     * verified on the server, and still not be what the customer sees. The file's own mtime is the
     * honest version: it changes exactly when the file does, needs no build step to maintain, and
     * costs one stat.
     */
    public static function assetVersion(string $relative): string
    {
        $path = public_path($relative);

        return (string) (is_file($path) ? filemtime($path) : 0);
    }
}
