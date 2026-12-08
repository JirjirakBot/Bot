<?php

namespace App\Support;

use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\HomeScreen;
use App\Models\BotUser;
use App\Models\Tenant;

/**
 * `t.me/<bot>?start=menu_<id>` — a link that opens one main-menu button, for EVERY button.
 *
 * The deep link started life as the other half of a broadcast's menu button (see BroadcastButton),
 * so it answered only the eight ids a broadcast offers. A seller who wanted to put «🧾 سوابق خرید»,
 * «🤝 درخواست نمایندگی», the mini app or one of their own buttons in a channel bio, a pinned post or
 * a story had no link to put there. This is the full registry: every button the shop's layout
 * holds, built-in or custom, gets a shortcut, and the admin can read them all from one screen.
 *
 * The link opens exactly what the button would have opened, under exactly the same rules: a button
 * the shop has switched off, a lottery that is not running, a trial the shop does not offer, lands
 * on the main menu instead — a shortcut is never a way round a switch.
 */
final class MenuShortcuts
{
    /**
     * Shortcut ids of buttons that left the main menu for «👤 حساب کاربری»: still answered, never listed.
     *
     * @var array<string, string>
     */
    private const LEGACY = ['orders' => 'menu:orders', 'reseller' => 'reseller:menu'];

    /** Telegram caps a start payload at 64 characters of [A-Za-z0-9_-]; every id here fits. */
    public static function payload(string $id): string
    {
        return BroadcastButton::DEEP_LINK.$id;
    }

    /** The full link, or null when the bot has no username to link to. */
    public static function link(Tenant $tenant, string $id): ?string
    {
        $bot = ltrim(trim((string) $tenant->bot_username), '@');

        return $bot === '' ? null : 'https://t.me/'.$bot.'?start='.self::payload($id);
    }

    /**
     * Every button of this shop's menu, in the order the layout draws them — hidden ones included,
     * because a seller copying links wants the whole list, with the off ones marked.
     *
     * @return list<string>
     */
    public static function ids(Tenant $tenant): array
    {
        $ids = [];
        foreach (MainMenuLayout::forTenant($tenant)['rows'] as $row) {
            foreach ($row as $id) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * The callback the button's own tap sends, or null when there is none to replay.
     *
     * The mini app has no callback — it is a web_app button that Telegram opens itself — so the
     * `/start` route hands it off with a button of its own instead.
     */
    public static function callback(Tenant $tenant, string $id): ?string
    {
        // Links already printed for buttons that moved into «👤 حساب کاربری» keep working.
        if (isset(self::LEGACY[$id])) {
            return self::LEGACY[$id];
        }
        if (! MainMenuLayout::allows($tenant, $id) || $id === 'miniapp') {
            return null;
        }
        if (MainMenuLayout::isCustom($id)) {
            return 'cbtn:'.$id;
        }

        return 'menu:'.$id;
    }

    /**
     * Would this person see this button in their menu right now? The same questions HomeScreen asks.
     *
     * An admin passes the layout's on/off switch, as they do for a tapped button (BotHandlers'
     * hidden-menu guard exempts them); the feature switches still apply to everybody, because behind
     * a disabled trial or lottery there is no screen to open.
     */
    public static function reachable(Tenant $tenant, ?BotUser $user, string $id, bool $isAdmin = false): bool
    {
        // `menu_orders` / `menu_reseller` — buttons that moved inside the account screen. «سوابق خرید»
        // is for everybody; the reseller link opens the application, or an approved reseller's panel.
        if (isset(self::LEGACY[$id])) {
            return $id === 'orders'
                || ($user?->reseller !== null)
                || ($tenant->type !== 'reseller' && ResellerApplications::open($tenant));
        }
        if (! MainMenuLayout::allows($tenant, $id)) {
            return false;
        }
        // An approved reseller's way into their own panel is not the offer the switch controls (see
        // MainMenuLayout::BUTTONS), so hiding the offer must not lock them out of it.
        $ownPanel = $id === 'reseller' && $user?->reseller !== null;
        if (! $isAdmin && ! $ownPanel && ! MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), $id)) {
            return false;
        }

        return match ($id) {
            'trial' => $tenant->switch('trial', true),
            'lottery' => (bool) (OfferCode::source($tenant)->branding['lottery']['enabled'] ?? false),
            'miniapp' => MiniApp::url($tenant) !== null,
            'help' => HomeScreen::helpAvailable($tenant),
            // The product shelf, only while there is something on it for this person (HomeScreen).
            'store' => app(BuyScreen::class)->storeOffered($tenant, $user),
            default => true,
        };
    }
}
