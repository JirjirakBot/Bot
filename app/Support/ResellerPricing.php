<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * A reseller's own pricing choices for THEIR bot's customers, on top of what the parent charges them.
 *
 * Kept on the sub-bot's own tenant (`branding.reseller_pricing`), like ResellerCatalog and for the same
 * reason: the parent's rows are shared by every reseller, and one reseller's margin must never reach
 * another's customers. Nothing here changes what the PARENT charges the reseller — the wholesale cost
 * is always recomputed from the plan with the reseller as buyer (OrderService::resellerCost), which
 * never passes through this class.
 *
 * Every setting is a margin ABOVE the parent's price, never below it: a negative or zero value means
 * «unset», so a reseller cannot sell for less than they pay through this screen (their own discount
 * codes are the way to give a margin back).
 */
final class ResellerPricing
{
    private const KEY = 'reseller_pricing';

    /** The most a margin may be — a typo of «۲۰۰۰» must not price a plan out of the market silently. */
    public const MAX_PERCENT = 500;

    /** @return array<string, mixed> */
    public static function data(Tenant $tenant): array
    {
        return $tenant->type === 'reseller' ? (array) ($tenant->branding[self::KEY] ?? []) : [];
    }

    /** Is this a reseller's own bot — the only tenant whose prices these settings may touch? */
    public static function appliesTo(?Tenant $tenant): bool
    {
        return $tenant !== null && $tenant->type === 'reseller';
    }

    // ── per-panel sale percent ──────────────────────────────────────────────────────────────

    /** The percent this reseller adds on a server's plans for their own customers; 0 = the parent's price. */
    public static function panelPercent(Tenant $tenant, int $panelId): float
    {
        return self::clamp(((array) (self::data($tenant)['panel_percent'] ?? []))[$panelId] ?? 0);
    }

    /** @return array<int, float> panel id => percent, only the ones set */
    public static function panelPercents(Tenant $tenant): array
    {
        $out = [];
        foreach ((array) (self::data($tenant)['panel_percent'] ?? []) as $id => $percent) {
            if (self::clamp($percent) > 0) {
                $out[(int) $id] = self::clamp($percent);
            }
        }

        return $out;
    }

    public static function setPanelPercent(Tenant $tenant, int $panelId, float $percent): void
    {
        self::write($tenant, function (array $data) use ($panelId, $percent): array {
            $map = (array) ($data['panel_percent'] ?? []);
            unset($map[$panelId]);
            if (self::clamp($percent) > 0) {
                $map[$panelId] = self::clamp($percent);
            }
            $data['panel_percent'] = $map;

            return $data;
        });
    }

    // ── virtual (digital) products ──────────────────────────────────────────────────────────

    /** The percent added on every virtual product that has no figure of its own; 0 = the shop's price. */
    public static function virtualDefault(Tenant $tenant): float
    {
        return self::clamp(self::data($tenant)['virtual_percent'] ?? 0);
    }

    public static function setVirtualDefault(Tenant $tenant, float $percent): void
    {
        self::write($tenant, function (array $data) use ($percent): array {
            $data['virtual_percent'] = self::clamp($percent);

            return $data;
        });
    }

    /** One product's own percent, or null while it follows the default (0 is a real answer: «no margin here»). */
    public static function virtualOwn(Tenant $tenant, int $planId): ?float
    {
        $map = (array) (self::data($tenant)['virtual_products'] ?? []);

        return array_key_exists($planId, $map) ? self::clamp($map[$planId]) : null;
    }

    /** The percent a virtual product is actually sold with: its own, else the default. */
    public static function virtualPercent(Tenant $tenant, int $planId): float
    {
        return self::virtualOwn($tenant, $planId) ?? self::virtualDefault($tenant);
    }

    /** Give one product its own percent, or null to hand it back to the default. */
    public static function setVirtualOwn(Tenant $tenant, int $planId, ?float $percent): void
    {
        self::write($tenant, function (array $data) use ($planId, $percent): array {
            $map = (array) ($data['virtual_products'] ?? []);
            unset($map[$planId]);
            if ($percent !== null) {
                $map[$planId] = self::clamp($percent);
            }
            $data['virtual_products'] = $map;

            return $data;
        });
    }

    // ── the reseller's own custom-service tariff ────────────────────────────────────────────

    /** The most a typed rate may be — a toman figure past this is a slipped digit, not a price. */
    public const MAX_RATE = 100_000_000;

    /**
     * The reseller's own per-GB and per-day rates for a custom build, or null while they have not set
     * both. Half a tariff is no tariff: a build priced with one rate missing would sell volume or time
     * for nothing, so the shop's own tiers keep applying until both exist.
     *
     * @return array{per_gb:int, per_day:int}|null
     */
    public static function customTariff(Tenant $tenant): ?array
    {
        $rates = (array) (self::data($tenant)['custom_tariff'] ?? []);
        $perGb = (int) ($rates['per_gb'] ?? 0);
        $perDay = (int) ($rates['per_day'] ?? 0);

        return $perGb > 0 && $perDay > 0 ? ['per_gb' => $perGb, 'per_day' => $perDay] : null;
    }

    /** One rate as typed, even while the tariff is incomplete — what the screen shows beside its button. */
    public static function customRate(Tenant $tenant, string $which): int
    {
        $rates = (array) (self::data($tenant)['custom_tariff'] ?? []);

        return max(0, (int) ($rates[$which === 'day' ? 'per_day' : 'per_gb'] ?? 0));
    }

    public static function setCustomRate(Tenant $tenant, string $which, int $toman): void
    {
        self::write($tenant, function (array $data) use ($which, $toman): array {
            $rates = (array) ($data['custom_tariff'] ?? []);
            $rates[$which === 'day' ? 'per_day' : 'per_gb'] = max(0, min(self::MAX_RATE, $toman));
            $data['custom_tariff'] = $rates;

            return $data;
        });
    }

    /** Back to the shop's tiers: both rates cleared. */
    public static function clearCustomTariff(Tenant $tenant): void
    {
        self::write($tenant, function (array $data): array {
            unset($data['custom_tariff']);

            return $data;
        });
    }

    /** What the tariff charges for a build, before any floor: volume × per-GB plus days × per-day. */
    public static function customBuildPrice(array $tariff, float $gb, int $days): int
    {
        return max(0, (int) round($gb * $tariff['per_gb'] + $days * $tariff['per_day']));
    }

    // ── location change: the reseller's own fee and limit ───────────────────────────────────

    /** The longest period a limit may count over — a year; past that it is «ever» and 0 says so. */
    public const MAX_WINDOW_DAYS = 365;

    /**
     * The reseller's own location-change terms; each is null while they inherit the shop's.
     *
     * `max` of 0 is an answer («no limit»), not «unset», which is why null and 0 are told apart.
     * `window` only means something next to an own `max`.
     *
     * @return array{fee:?int, max:?int, window:int}
     */
    public static function locationTerms(Tenant $tenant): array
    {
        $own = (array) (self::data($tenant)['location'] ?? []);

        return [
            'fee' => isset($own['fee']) ? max(0, (int) $own['fee']) : null,
            'max' => isset($own['max']) ? max(0, (int) $own['max']) : null,
            'window' => max(0, min(self::MAX_WINDOW_DAYS, (int) ($own['window'] ?? 0))),
        ];
    }

    public static function setLocationFee(Tenant $tenant, int $toman): void
    {
        self::writeLocation($tenant, fn (array $own): array => array_merge($own, ['fee' => max(0, min(self::MAX_RATE, $toman))]));
    }

    public static function setLocationMax(Tenant $tenant, int $count): void
    {
        self::writeLocation($tenant, fn (array $own): array => array_merge($own, ['max' => max(0, min(1000, $count))]));
    }

    public static function setLocationWindow(Tenant $tenant, int $days): void
    {
        self::writeLocation($tenant, fn (array $own): array => array_merge($own, ['window' => max(0, min(self::MAX_WINDOW_DAYS, $days))]));
    }

    /** Back to the shop's fee and limit. */
    public static function clearLocationTerms(Tenant $tenant): void
    {
        self::write($tenant, function (array $data): array {
            unset($data['location']);

            return $data;
        });
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private static function writeLocation(Tenant $tenant, callable $change): void
    {
        self::write($tenant, function (array $data) use ($change): array {
            $data['location'] = $change((array) ($data['location'] ?? []));

            return $data;
        });
    }

    // ── what applies to one sale ────────────────────────────────────────────────────────────

    /**
     * The percent to add to what `$plan` costs a customer of `$tenant` — the server's, for a VPN plan
     * sold on `$location`. 0 when this is not a reseller bot or nothing is set.
     */
    public static function percentFor(?Tenant $tenant, Plan $plan, ?Location $location = null): float
    {
        if (! self::appliesTo($tenant)) {
            return 0.0;
        }
        // A virtual product has no server: it follows the virtual margin, whatever a location says.
        if ($plan->is_manual) {
            return self::virtualPercent($tenant, (int) $plan->id);
        }

        return $location?->panel_id ? self::panelPercent($tenant, (int) $location->panel_id) : 0.0;
    }

    /** percentFor() for a shelf, where only the server is known and not the exact node. */
    public static function shelfPercent(Tenant $tenant, Plan $plan, ?int $panelId): float
    {
        if ($plan->is_manual) {
            return self::virtualPercent($tenant, (int) $plan->id);
        }

        return $panelId !== null ? self::panelPercent($tenant, $panelId) : 0.0;
    }

    /** `$amount` with `$percent` added, to the whole Toman — and never less than `$amount`. */
    public static function marked(int $amount, float $percent): int
    {
        return $percent > 0 ? max($amount, (int) round($amount * (1 + $percent / 100))) : $amount;
    }

    /** A typed percent to the form it is stored in: 0 ≤ x ≤ MAX_PERCENT, two decimals. */
    public static function clamp(mixed $percent): float
    {
        return round(max(0.0, min((float) self::MAX_PERCENT, (float) $percent)), 2);
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    private static function write(Tenant $tenant, callable $change): void
    {
        DB::transaction(function () use ($tenant, $change): void {
            $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->first() ?? $tenant;
            $branding = $locked->branding ?? [];
            $branding[self::KEY] = $change((array) ($branding[self::KEY] ?? []));
            $locked->update(['branding' => $branding]);
        });
        $tenant->refresh();
    }
}
