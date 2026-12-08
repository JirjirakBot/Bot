<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * «🌐 تخفیف همگانی» — one percent off everything the shop sells, for everyone, until it ends.
 *
 * Group discounts are for a kind of customer and codes are for a customer who types something; a
 * seller running a sale — «همه‌چیز ۲۰٪ تا آخر هفته» — had neither. Stored in the shop's `branding`
 * (`global_discount_percent`, optional `global_discount_ends_at`), absent meaning no sale, which is
 * how every shop behaves today.
 *
 * ── How it combines (PricingService::quoteAmount) ───────────────────────────────────────────
 *
 *  1. The buyer's best reduction among the quote mechanisms wins — the LARGER of their customer
 *     group's discount and this one. They never stack: a VIP at 30٪ in a 20٪ sale pays 30٪ off, not
 *     44٪, and a member at 10٪ pays 20٪. A price typed for the group on one plan competes the same
 *     way, as a price: the lower of it and the sale price is charged.
 *  2. A discount CODE is applied on top of that price, as it is on top of a group's. So the sale and
 *     a code do stack, once; the seller's «سقف تخفیف» (PriceFloor) still bounds the total, because
 *     it is measured against the list price this sale was quoted from.
 *  3. A reseller never gets it: they have their own price track, as they never get a group's percent.
 *
 * It is read from the OFFER SOURCE, like every other price: inside a reseller's sub-bot the sale is
 * the owner's.
 */
final class GlobalDiscount
{
    public const PERCENT_KEY = 'global_discount_percent';

    public const ENDS_KEY = 'global_discount_ends_at';

    /** The percent off right now — 0 when there is no sale, or it has ended. */
    public static function percentFor(?Tenant $tenant): int
    {
        if ($tenant === null) {
            return 0;
        }
        $branding = OfferCode::source($tenant)->branding ?? [];
        $percent = max(0, min(100, (int) ($branding[self::PERCENT_KEY] ?? 0)));
        if ($percent === 0) {
            return 0;
        }

        $ends = self::endsAt($tenant);

        return $ends !== null && $ends->isPast() ? 0 : $percent;
    }

    /** When the sale ends, or null for one with no end (and for a shop with none). */
    public static function endsAt(Tenant $tenant): ?Carbon
    {
        $raw = (OfferCode::source($tenant)->branding ?? [])[self::ENDS_KEY] ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            // An unreadable end is read as «no end» rather than «ended»: the percent was set on purpose.
            return null;
        }
    }

    /** `$amount` less the sale. Whole Toman, rounded like the group percent beside it. */
    public static function apply(int $amount, int $percent): int
    {
        return max(0, (int) round($amount * (1 - $percent / 100)));
    }

    /** Store the sale. Zero clears it. `$hours` > 0 ends it that many hours from now. */
    public static function save(Tenant $tenant, int $percent, int $hours = 0): void
    {
        $branding = $tenant->branding ?? [];
        if ($percent <= 0) {
            unset($branding[self::PERCENT_KEY], $branding[self::ENDS_KEY]);
        } else {
            $branding[self::PERCENT_KEY] = min(100, $percent);
            if ($hours > 0) {
                $branding[self::ENDS_KEY] = now()->addHours($hours)->toIso8601String();
            } else {
                unset($branding[self::ENDS_KEY]);
            }
        }
        $tenant->update(['branding' => $branding]);
    }

    /**
     * «🔥٪۲۰» for a plan button whose `$price` IS the sale price, or '' — short, because a button has
     * room for little after the price, and exact, because a plan whose price is something else (a
     * wholesale rate, a group's typed price) must not claim a sale it is not part of.
     */
    public static function badge(?Tenant $tenant, int $retail, ?int $price): string
    {
        $percent = self::percentFor($tenant);

        return $percent > 0 && $price !== null && $price === self::apply($retail, $percent)
            ? '🔥٪'.Num::persian((string) $percent)
            : '';
    }
}
