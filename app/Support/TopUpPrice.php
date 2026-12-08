<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\TopUpTier;

/**
 * What an extra gigabyte and an extra day cost for one particular service.
 *
 * Four call sites read these — the two «buy more» screens and the two that charge for what was
 * chosen — and each spelled the same lookup by hand against `branding`, which held one pair of
 * numbers for the whole shop. A seller running a cheap German box beside an expensive Iranian one
 * had to pick a single figure that was wrong for one of them.
 *
 * The price now follows the SERVICE's panel, because that is where the cost the seller is covering
 * actually differs. Null on the panel means «follow the shop», which is why null and not zero: zero
 * is a real price a seller might legitimately set, so it cannot double as «unset».
 *
 * The shop-wide figure is read from the OFFER SOURCE rather than the tenant, unchanged from before:
 * inside a reseller's sub-bot the prices a customer is quoted belong to the owner's shop, not to
 * the reseller's own empty branding.
 */
final class TopUpPrice
{
    /** What the shop charges when neither the panel nor the seller has said otherwise. */
    public const DEFAULT_PER_GB = 5000;

    public const DEFAULT_PER_DAY = 1000;

    /**
     * `$panel` is for a sale that has no service yet — an invoice already knows the server it is
     * sold on (`meta.location_id`), and that server's rate is the one the seller set for it.
     */
    public static function perGb(Tenant $tenant, ?Account $account = null, ?Panel $panel = null): int
    {
        return self::resolve($tenant, $account?->panel ?? $panel, 'price_per_gb', self::DEFAULT_PER_GB);
    }

    public static function perDay(Tenant $tenant, ?Account $account = null, ?Panel $panel = null): int
    {
        return self::resolve($tenant, $account?->panel ?? $panel, 'price_per_day', self::DEFAULT_PER_DAY);
    }

    /**
     * The per-gigabyte price for a purchase of `$qty` GB — the bracket it falls in, else the flat price.
     *
     * A bracket says «from N units, every unit costs P»: the highest `min_qty` at or below the quantity
     * wins and its price covers the WHOLE purchase, the way the custom builder's tiers read. A server
     * with its own price keeps it — it names one box, which is more specific than any shop-wide
     * bracket — and a shop with no brackets gets perGb() exactly.
     */
    public static function perGbFor(Tenant $tenant, int|float $qty, ?Account $account = null, ?Panel $panel = null): int
    {
        return self::bracketed($tenant, TopUpTier::GB, $qty, $account?->panel ?? $panel, 'price_per_gb')
            ?? self::perGb($tenant, $account, $panel);
    }

    /** perGbFor() for extra days. */
    public static function perDayFor(Tenant $tenant, int|float $qty, ?Account $account = null, ?Panel $panel = null): int
    {
        return self::bracketed($tenant, TopUpTier::DAYS, $qty, $account?->panel ?? $panel, 'price_per_day')
            ?? self::perDay($tenant, $account, $panel);
    }

    /** What `$qty` extra gigabytes cost at the retail rate, brackets included. */
    public static function gbTotal(Tenant $tenant, int|float $qty, ?Account $account = null, ?Panel $panel = null): int
    {
        return (int) round($qty * self::perGbFor($tenant, $qty, $account, $panel));
    }

    /** What `$qty` extra days cost at the retail rate, brackets included. */
    public static function daysTotal(Tenant $tenant, int|float $qty, ?Account $account = null, ?Panel $panel = null): int
    {
        return (int) round($qty * self::perDayFor($tenant, $qty, $account, $panel));
    }

    /**
     * The shop's brackets for one kind, smallest first — for the lines a customer reads above the
     * presets. Empty for a shop with none.
     *
     * @return list<TopUpTier>
     */
    public static function brackets(Tenant $tenant, string $kind): array
    {
        return TopUpTier::where('tenant_id', OfferCode::source($tenant)->id)
            ->where('kind', $kind)->orderBy('min_qty')->get()->all();
    }

    private static function bracketed(Tenant $tenant, string $kind, int|float $qty, ?Panel $panel, string $panelColumn): ?int
    {
        // A server's own price wins over any bracket. `!== null`, as in resolve(): zero is a real price.
        if ($panel?->{$panelColumn} !== null) {
            return null;
        }

        $price = TopUpTier::where('tenant_id', OfferCode::source($tenant)->id)
            ->where('kind', $kind)->where('min_qty', '<=', $qty)
            ->orderByDesc('min_qty')->value('unit_price');

        return $price === null ? null : max(0, (int) $price);
    }

    private static function resolve(Tenant $tenant, ?Panel $panel, string $key, int $default): int
    {
        $panelPrice = $panel?->{$key};

        // `!== null` rather than a truthiness check: a panel priced at zero — a seller giving extra
        // volume away on one node — must stay zero rather than silently falling through to the
        // shop's price, which is the opposite of what they set.
        if ($panelPrice !== null) {
            return max(0, (int) $panelPrice);
        }

        $shop = OfferCode::source($tenant)->branding[$key] ?? null;

        return $shop !== null ? max(0, (int) $shop) : $default;
    }
}
