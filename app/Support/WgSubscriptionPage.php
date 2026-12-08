<?php

namespace App\Support;

use App\Models\Account;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * «📱 صفحه‌ی اشتراک» — the mobile page WGPanel (v3) serves for one account: status, usage bar, days
 * left, QR, the `.conf` download and the WireGuard app links, in Persian with an English toggle.
 *
 * The link is the one the panel itself returned for the account (`subscription_url` when the panel
 * has a subscription domain, else its own address + `subscription_path`) — a browser opening it is
 * redirected to the page, so nothing here builds a `/s/` address of its own. It is offered only for a
 * WGPanel service whose panel has shown it is v3: an older panel answers the same link with a raw
 * download, and a button called «صفحه» over that would be a lie.
 */
final class WgSubscriptionPage
{
    public const LABEL = '📱 صفحه‌ی اشتراک';

    public static function url(Account $account): ?string
    {
        $panel = $account->panel;
        if ($panel === null || $panel->type !== 'wgpanel' || ! ($panel->meta['wg_v3'] ?? false)) {
            return null;
        }

        $url = trim((string) $account->subscription_url);
        if (! preg_match('~^https?://~i', $url)) {
            return null;
        }

        // Telegram refuses a whole keyboard over a button it cannot open.
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || str_starts_with($host, '127.') || $host === '[::1]') {
            return null;
        }

        return $url;
    }

    public static function button(Account $account): ?InlineKeyboardButton
    {
        $url = self::url($account);

        return $url !== null ? InlineKeyboardButton::make(self::LABEL, url: $url) : null;
    }
}
