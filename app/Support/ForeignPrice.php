<?php

namespace App\Support;

use App\Models\Plan;

/**
 * What is left of dollar-priced ready configs.
 *
 * Ready configs are priced in Toman only: nothing offers a dollar or euro price any more, and the
 * manual rate, the markup and the repricing sweep are gone. A row an older version priced in dollars
 * keeps selling at the Toman figure it last had (`price_retail`, which every reader uses) — frozen,
 * not repriced — and its card says so until the seller types a new Toman price (which detaches it).
 */
final class ForeignPrice
{
    public const TOMAN = 'IRT';

    public const USD = 'USD';

    public const EUR = 'EUR';

    public const CURRENCIES = [self::USD, self::EUR];

    public const SYMBOLS = [self::USD => '$', self::EUR => '€'];

    /** Was this plan once priced in something other than Toman? */
    public static function isForeign(?Plan $plan): bool
    {
        return $plan !== null
            && in_array((string) $plan->price_currency, self::CURRENCIES, true)
            && $plan->price_foreign !== null;
    }

    /**
     * Does this typed figure carry a currency marker — «12$», «$12», «12 دلار», «12 usd», «€»?
     *
     * Num::intOrNull strips every non-digit, so «12$» in a Toman price step would be accepted as
     * TWELVE TOMAN and publish a hand-entered pool at no charge. Callers refuse it instead.
     */
    public static function marksDollars(string $raw): bool
    {
        return preg_match('/(\$|€|دلار|یورو|usd|eur)/iu', Num::normalize($raw)) === 1;
    }

    /**
     * The attributes that take a plan OFF the old foreign price, to merge into any write of
     * `price_retail` (the Filament forms and the bot's price editor all go through here).
     */
    public static function detach(): array
    {
        return ['price_currency' => self::TOMAN, 'price_foreign' => null];
    }

    /** The Toman price, flagged when it is a frozen leftover of an old dollar/euro price. */
    public static function line(Plan $plan): string
    {
        if (! self::isForeign($plan)) {
            return Ui::toman((int) $plan->price_retail);
        }

        $was = self::SYMBOLS[(string) $plan->price_currency].rtrim(rtrim(number_format((float) $plan->price_foreign, 2), '0'), '.');

        return Ui::toman((int) $plan->price_retail)." (⚠️ قبلاً {$was} بوده و دیگر خودکار به‌روز نمی‌شود — قیمت جدید تومانی بفرستید)";
    }
}
