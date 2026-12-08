<?php

namespace App\Support;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * A long list of short choices in two columns; anything else one per row.
 *
 * A shop with fifteen locations showed fifteen full-width rows — two screens of scrolling to reach
 * «🔙 بازگشت». Two columns halve that, but only when the labels are short enough to survive a
 * half-width button on a phone: a long label cut to «🇩🇪 آلمان · سرور ویژه ۲ …» is worse than a
 * long list, so one long label keeps the whole list in one column.
 */
final class ButtonGrid
{
    /** From this many choices on, two columns are considered. */
    public const TWO_COLUMNS_FROM = 6;

    /** The longest label that still reads whole on a half-width button. */
    public const SHORT_LABEL = 22;

    /** @param  list<InlineKeyboardButton>  $buttons */
    public static function addTo(InlineKeyboardMarkup $kb, array $buttons): InlineKeyboardMarkup
    {
        if (! self::twoColumns($buttons)) {
            foreach ($buttons as $button) {
                $kb->addRow($button);
            }

            return $kb;
        }
        foreach (array_chunk($buttons, 2) as $pair) {
            $kb->addRow(...$pair);
        }

        return $kb;
    }

    /** @param  list<InlineKeyboardButton>  $buttons */
    public static function twoColumns(array $buttons): bool
    {
        if (count($buttons) < self::TWO_COLUMNS_FROM) {
            return false;
        }
        foreach ($buttons as $button) {
            if (mb_strlen((string) $button->text) > self::SHORT_LABEL) {
                return false;
            }
        }

        return true;
    }
}
