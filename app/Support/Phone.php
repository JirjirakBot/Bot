<?php

namespace App\Support;

/**
 * Is this an Iranian mobile number?
 *
 * The shop-level `iranian_only` switch turns on because a seller has decided their market is domestic
 * — usually because their payment rails are. So this is a gate on who may buy, and getting it wrong
 * in either direction costs a sale or takes an unbankable one.
 *
 * Written to be forgiving about SHAPE and strict about the number: Persian digits normalised first,
 * then the country code stripped whether it arrived as +98, 0098 or 98, then the trunk zero. What
 * must survive all that is exactly 9 followed by nine digits. A customer sharing a contact from
 * Telegram and one typing it by hand produce very different strings for the same number.
 */
final class Phone
{
    /** True if the number is an Iranian mobile (+98 / 0098 / 0 prefix + 9XXXXXXXXX). */
    public static function isIranianMobile(string $phone): bool
    {
        $digits = preg_replace('/\D+/', '', Num::normalize($phone));
        $digits = preg_replace('/^(?:0098|98)/', '', (string) $digits); // strip country code
        $digits = ltrim((string) $digits, '0');                          // strip trunk 0

        return (bool) preg_match('/^9\d{9}$/', $digits);
    }
}
