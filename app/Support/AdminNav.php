<?php

namespace App\Support;

use App\Bot\Kernel\AdminMap;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Where «back» goes from an admin screen — and why it is not always the same place.
 *
 * The admin area is a tree: six owner-only hubs, each holding a handful of screens. A back button
 * that always said «مدیریت ربات» and jumped to the root made the tree useless, because getting back
 * to the hub you were just in meant descending through it again.
 *
 * ── The reseller exception ──────────────────────────────────────────────────────────────────
 *
 * A reseller's own bot has no hubs. Those callbacks are owner-gated, so a back button pointing at
 * `admin:growth` inside a reseller sub-bot sends the reseller to a screen that immediately bounces
 * them out — a button that looks like navigation and behaves like a dead end. Inside a reseller bot
 * every one of these returns to the reseller panel instead, which is that bot's actual root.
 *
 * Kept in Support rather than on BotScreen because the notifier and the job layer draw these too,
 * and neither of those is a screen.
 */
final class AdminNav
{
    /**
     * The owner-only hubs a screen can sit under, and the label its back button should carry.
     *
     * These are the hub titles from Kernel\AdminMap with their emoji dropped — a «🔙» already carries
     * one, and two emoji in a five-word button is noise. `admin:catalog` was missing here for as long
     * as the constant existed, so every screen under it fell through to the generic «مدیریت ربات» and
     * sent the admin to the root instead of back to the catalogue they came from.
     */
    public const SECTION_LABELS = [
        'admin:vpn' => 'VPN',
        'admin:money' => 'پرداخت و مالی',
        'admin:people' => 'مشتریان و پشتیبانی',
        'admin:growth' => 'بازاریابی',
        'admin:config' => 'تنظیمات',
        'admin:look' => 'ظاهر ربات',
        'admin:tools' => 'ابزارها و نگهداری',
    ];

    /**
     * Screens other screens return to that are not hubs — the payment rails and their rules, which
     * were one 34-button hub until they were split (SettingsScreen::payments / payRules).
     */
    public const SCREEN_LABELS = [
        'admin:payments' => 'روش‌های پرداخت',
        'admin:payrules' => 'قوانین پرداخت',
    ];

    /** Straight to the admin root — for screens that hang off no hub. */
    public static function toRoot(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));
    }

    /**
     * Back to the hub this screen lives under, named so the admin can see where they are going.
     *
     * A hub name from before the regrouping («admin:catalog», «admin:finance») is resolved to the
     * hub that holds those screens now, so the dozens of screens that still name it land there.
     */
    public static function sectionBack(Tenant $tenant, string $section): InlineKeyboardButton
    {
        $section = AdminMap::resolve($section);

        return $tenant->type === 'reseller'
            ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu')
            : InlineKeyboardButton::make('🔙 بازگشت', callback_data: $section);
    }

    /**
     * Back from «📂 دسته‌بندی‌ها»: to «🖥 سرورها و پلن‌ها».
     */
    public static function catalogBack(Tenant $tenant): InlineKeyboardButton
    {
        return self::sectionBack($tenant, 'admin:vpn');
    }

    /**
     * Back from one of the four bot-settings screens (core / menu layout / access / features).
     *
     * They hang off «⚙️ تنظیمات» directly for a shop owner — the intermediate «تنظیمات ربات» screen
     * that used to sit between them was one tap that said nothing, so the hub links straight through.
     * A reseller's bot has no config hub, and «تنظیمات ربات» IS their settings screen, so there the
     * button still returns to it.
     */
    public static function botSettingsBack(Tenant $tenant): InlineKeyboardButton
    {
        return $tenant->type === 'reseller'
            ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:settings')
            : self::sectionBack($tenant, 'admin:config');
    }

    /** Where the settings screens return to — the config hub, or the reseller's root. */
    public static function settingsBack(Tenant $tenant): string
    {
        return $tenant->type === 'reseller' ? 'admin:menu' : 'admin:config';
    }
}
