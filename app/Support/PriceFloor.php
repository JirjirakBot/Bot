<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The most a discount code is allowed to take off (stored in branding['price_floor']).
 *
 * ── The hole this closes ────────────────────────────────────────────────────────────────────
 *
 * Both places that apply a code ended in `max(0, $base - $off)`, and nothing anywhere asked whether
 * `$off` was a sane thing to give away. Two ways that bites a seller:
 *
 *  · A fixed-amount code worth more than the plan. «۵۰۰٬۰۰۰ تومان تخفیف» written for annual plans,
 *    typed by somebody buying the 200 000 monthly one, produced a zero-toman invoice — a service
 *    provisioned, a panel seat consumed, and no money.
 *  · Two discounts that each looked reasonable alone. The customer-group discount in
 *    PricingService is applied to the catalogue price BEFORE any code exists, so a 50٪ loyalty tier
 *    under a 70٪ campaign code leaves the customer paying 15٪ of the list price. Neither number is
 *    obviously wrong on the screen where it was typed.
 *
 * ── Measured against the LIST price, deliberately ───────────────────────────────────────────
 *
 * A ceiling measured against `base_amount` would be no ceiling at all in the second case, because
 * `base_amount` is already the group-discounted figure — capping a code at 70٪ of a price that is
 * itself half the list still reaches 85٪ off. So the ceiling is read against the pre-discount list
 * price the order recorded at creation (`meta['quote']['list']`, stamped by OrderService because a
 * discount actually applied), and the code may take off only as much as leaves that floor standing.
 *
 * Where no quote was recorded, the base IS the list and the two readings agree. Where the recorded
 * quote describes one config and the order carries several, the list is scaled by the same multiple
 * the order's own base implies — and `max($base, ...)` keeps the fallback in the safe direction: a
 * list that cannot be established never clamps HARDER than a plain reading of the base would.
 *
 * ── What it does not cover ──────────────────────────────────────────────────────────────────
 *
 * This bounds the discount-CODE path. A seller who sets a customer-group discount of 90٪ has priced
 * their catalogue that way and still grants it; that is a price, not a coupon, and it is edited on a
 * screen that shows it plainly. Wallet credit, cashback and gift codes are payment, not discount,
 * and are untouched. The default of 100 means «no ceiling», which is exactly the behavior every
 * existing shop already has.
 */
final class PriceFloor
{
    public const DEFAULT_MAX_PERCENT = 100;

    /** The largest share of the list price a code may remove, 1..100. 100 means no ceiling. */
    public static function maxDiscountPercent(Tenant $tenant): int
    {
        $raw = OfferCode::source($tenant)->branding['price_floor']['max_discount_percent'] ?? self::DEFAULT_MAX_PERCENT;

        return max(1, min(100, (int) $raw));
    }

    public static function save(Tenant $tenant, int $percent): void
    {
        $branding = $tenant->branding ?? [];
        $branding['price_floor'] = ['max_discount_percent' => max(1, min(100, $percent))];
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * Hold `$off` down to what the ceiling permits.
     *
     * @param  int  $list  the pre-discount catalogue price this order came from
     * @param  int  $base  the price the code is being computed against
     * @param  int  $off  the discount the code would take off, unclamped
     * @return int the discount to actually take off
     */
    public static function clamp(Tenant $tenant, int $list, int $base, int $off): int
    {
        $percent = self::maxDiscountPercent($tenant);
        if ($percent >= 100) {
            return $off;   // no ceiling configured: byte-for-byte the previous behavior
        }

        // Rounded UP, so a ceiling of 70٪ can never be rounded into 70.4٪ by a price that does not
        // divide evenly. The seller set a floor; a rounding rule should not step below it.
        $minFinal = (int) ceil($list * (100 - $percent) / 100);

        return max(0, min($off, $base - $minFinal));
    }

    /**
     * The catalogue price behind a pending order, for the ceiling to measure against.
     *
     * @param  array<string,mixed>  $meta  the order's meta, already carrying `base_amount`
     */
    public static function listPrice(int $base, array $meta): int
    {
        $quote = $meta['quote'] ?? null;
        if (! is_array($quote)) {
            return $base;
        }

        $quoted = (int) ($quote['amount'] ?? 0);
        $listed = (int) ($quote['list'] ?? 0);
        if ($quoted <= 0 || $listed <= $quoted) {
            return $base;   // nothing was taken off before the code, so the base is the list
        }

        // The quote describes one config; the order may hold several. Scale by whatever multiple
        // this order's own base implies rather than assuming one.
        return max($base, (int) round($base * $listed / $quoted));
    }
}
