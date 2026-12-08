<?php

namespace App\Support;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Paging for the bot's list screens.
 *
 * Most lists were a bare `->take(20)`: the 21st service, customer, ticket or pending receipt simply
 * did not exist as far as the UI was concerned, with nothing on screen to say so. That is worse than
 * a slow list — a customer with 25 configs cannot reach five of them, and an admin cannot approve a
 * receipt that fell off the end of the queue.
 *
 * Every caller reads the page out of its own callback data, so paging costs one extra query (the
 * count) and never loads more than a page.
 */
final class Pager
{
    /** Rows per page. One screenful on a phone, leaving room for the nav and back buttons. */
    public const PER_PAGE = 8;

    /** Total pages for $total rows (at least 1, so "page 1 of 1" reads sensibly). */
    public static function pages(int $total, int $perPage = self::PER_PAGE): int
    {
        return max(1, (int) ceil($total / max(1, $perPage)));
    }

    /** Clamp a page from untrusted callback data into range. */
    public static function clamp(int $page, int $total, int $perPage = self::PER_PAGE): int
    {
        return max(0, min($page, self::pages($total, $perPage) - 1));
    }

    public static function offset(int $page, int $perPage = self::PER_PAGE): int
    {
        // A page out of a callback string can be any int, PHP_INT_MAX included («utpage:99999999999999999999»
        // casts to it), and PHP_INT_MAX * 8 is a float — a TypeError on the return, in every list of the bot.
        // No list has a billion pages, so a page past that reads as the same empty one.
        return min(max(0, $page), 1_000_000_000) * $perPage;
    }

    /**
     * «صفحه ۲ از ۵ · ۳۴ مورد» — says out loud that more exists, which a silent `take()` never did.
     * Returns an empty string when everything fits on one page.
     *
     * `$page` is zero-based everywhere in this class, because that is what `offset()` needs and what
     * the callback data carries. It is the only thing here a CUSTOMER reads, though, so it is the one
     * place the number is stated one-based: the text said «صفحه ۰ از ۴» on the first page of every
     * list in the bot — services, orders, wallet history, tickets — while `addNav()` below drew «۱/۴»
     * on the button directly under it. Two different numbers for one page, on the same screen.
     */
    public static function label(int $total, int $page, int $perPage = self::PER_PAGE): string
    {
        $pages = self::pages($total, $perPage);
        if ($pages <= 1) {
            return $total > 0 ? Jalali::digits((string) $total).' مورد' : '';
        }
        $page = min(max(0, $page), $pages - 1);

        $from = self::offset($page, $perPage) + 1;
        $to = min($total, $from + $perPage - 1);

        return Jalali::digits('صفحه '.($page + 1)." از {$pages}")
            .' · '.Jalali::digits("{$from}–{$to}")
            .' از '.Jalali::digits((string) $total).' مورد';
    }

    /**
     * Append ⬅️ / ➡️ nav to $kb when there is more than one page.
     *
     * $callback receives the target page and returns the callback_data for it, so each screen keeps
     * its own routing (and any filter it carries) without this needing to know about it.
     *
     * @param  callable(int):string  $callback
     */
    public static function addNav(InlineKeyboardMarkup $kb, int $total, int $page, callable $callback, int $perPage = self::PER_PAGE): void
    {
        $pages = self::pages($total, $perPage);
        if ($pages <= 1) {
            return;
        }

        $row = [];
        if ($page > 0) {
            $row[] = InlineKeyboardButton::make('⬅️ قبلی', callback_data: $callback($page - 1));
        }
        // A middle marker so the position is visible on the keyboard, not only in the text.
        $row[] = InlineKeyboardButton::make(Jalali::digits(($page + 1).'/'.$pages), callback_data: $callback($page));
        if ($page + 1 < $pages) {
            $row[] = InlineKeyboardButton::make('بعدی ➡️', callback_data: $callback($page + 1));
        }

        $kb->addRow(...$row);
    }
}
