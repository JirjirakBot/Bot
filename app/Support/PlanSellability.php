<?php

namespace App\Support;

use App\Bot\Screens\BuyScreen;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PricingService;
use Illuminate\Support\Collection;
use Throwable;

/**
 * «Can an ordinary customer buy this right now, and for how much?» — answered with the buy screen's
 * own rules, for anything that describes the catalogue from outside the chat.
 *
 * `plans.is_active` is one switch among many. A plan can be active and still unsellable: its only
 * location sits on a disabled server, the server is hidden from the shop or out of its traffic
 * package, the category is hidden, it is reseller-only, or it is
 * sold out. Reported as on sale, such a plan ended up in a drafted channel post at a price nobody
 * could pay (a plan on a panel that had been disabled for months).
 *
 * The price is what the customer pays: the plan's price plus the location's `price_delta`, through
 * PricingService — the cheapest and dearest sellable location when they differ. Per-customer layers
 * (a group price, a discount code, a reseller rate) are not applied; this is the shop's public price.
 */
final class PlanSellability
{
    /**
     * Per-server verdicts for the duration of one many() sweep, keyed by panel id; null outside one.
     * Filled up front with three queries (panels, shop-visible ids, within-quota ids) instead of
     * four per location per plan — 300 plans on 3 locations was ~3000 queries per connector call.
     * Always cleared in a finally, so it never outlives the sweep that built it.
     *
     * @var array<int, array{panel: ?Panel, visible: bool, withinQuota: bool}>|null
     */
    private static ?array $serverVerdicts = null;

    /**
     * One sellability pass over many plans: the same answer of() gives each, with the per-server
     * checks done once. Keyed by plan id.
     *
     * @param  iterable<Plan>  $plans
     * @return array<int, array{on_sale: bool, reasons: list<string>, price_from: int, price_to: int, locations: list<array{id:int, name:string, server:string, price:int}>}>
     */
    public static function many(Tenant $tenant, iterable $plans): array
    {
        $plans = Collection::make($plans)->each(fn (Plan $p) => $p->loadMissing('locations'));
        $panelIds = $plans->flatMap(fn (Plan $p) => $p->locations->pluck('panel_id'))->filter()->unique()->values()->all();

        $panels = Panel::whereIn('id', $panelIds)->get()->keyBy('id');
        $visible = Panel::whereIn('id', $panelIds)->shopVisible()->pluck('id')->flip();
        $inQuota = Panel::whereIn('id', $panelIds)->withinSaleQuota()->pluck('id')->flip();

        self::$serverVerdicts = [];
        foreach ($panelIds as $id) {
            self::$serverVerdicts[(int) $id] = [
                'panel' => $panels->get($id),
                'visible' => $visible->has($id),
                'withinQuota' => $inQuota->has($id),
            ];
        }

        try {
            return $plans->mapWithKeys(fn (Plan $p) => [$p->id => self::of($tenant, $p)])->all();
        } finally {
            self::$serverVerdicts = null;
        }
    }

    /**
     * @return array{on_sale: bool, reasons: list<string>, price_from: int, price_to: int, locations: list<array{id:int, name:string, server:string, price:int}>}
     */
    public static function of(Tenant $tenant, Plan $plan): array
    {
        $reasons = [];
        $price = (int) $plan->price_retail;
        $locations = [];

        if (! $tenant->switch('sales', true)) {
            $reasons[] = 'the shop\'s sales switch is off';
        }
        if (! $plan->is_active) {
            $reasons[] = 'the plan is switched off';
        }
        if ($plan->visibility !== 'public') {
            $reasons[] = 'resellers only';
        }
        $category = $plan->category;
        if (! $category || ! $category->is_visible) {
            $reasons[] = 'its category is hidden';
        } elseif ($category->parent_id && ! ($category->parent?->is_visible ?? false)) {
            $reasons[] = 'its parent category is hidden';
        }
        if (PlanStock::soldOut($plan)) {
            $reasons[] = 'sold out';
        }

        if ($plan->is_manual) {
            if ($reasons === [] && ! app(BuyScreen::class)->productOnSale($tenant, $plan)) {
                $reasons[] = 'it is filtered out of the shop\'s buy menu';
            }
        } else {
            [$locations, $why] = self::vpnLocations($tenant, $plan);
            if ($locations === []) {
                $reasons[] = $why;
            } else {
                $prices = array_column($locations, 'price');
                $price = min($prices);
            }
        }

        return [
            'on_sale' => $reasons === [],
            'reasons' => array_values(array_unique($reasons)),
            'price_from' => $price,
            'price_to' => $locations === [] ? $price : max(array_column($locations, 'price')),
            'locations' => $locations,
        ];
    }

    /**
     * The locations a customer could buy this VPN plan on, priced; or none, with the reason.
     *
     * @return array{0: list<array{id:int, name:string, server:string, price:int}>, 1: string}
     */
    private static function vpnLocations(Tenant $tenant, Plan $plan): array
    {
        $plan->loadMissing('locations');
        if (! $plan->relationLoaded('tenant') && (int) $plan->tenant_id === (int) $tenant->id) {
            $plan->setRelation('tenant', $tenant);
        }
        if ($plan->locations->isEmpty()) {
            return [[], 'it is not attached to any location'];
        }

        $why = [];
        $out = [];
        foreach ($plan->locations as $location) {
            /** @var Location $location */
            if (! $location->sale_enabled) {
                $why[] = "location «{$location->name}» is not on sale";

                continue;
            }
            $verdict = self::$serverVerdicts[(int) $location->panel_id] ?? null;
            $panel = $verdict !== null ? $verdict['panel'] : Panel::find($location->panel_id);
            if (! $panel || $panel->status !== 'active') {
                $why[] = 'server «'.($panel->name ?? '#'.$location->panel_id).'» is disabled';

                continue;
            }
            if (! in_array($panel->audience, ['all', 'customer'], true)) {
                $why[] = "server «{$panel->name}» sells to resellers only";

                continue;
            }
            if (! ($verdict['visible'] ?? Panel::whereKey($panel->id)->shopVisible()->exists())) {
                $why[] = "server «{$panel->name}» is hidden from the shop";

                continue;
            }
            if (! ($verdict['withinQuota'] ?? Panel::whereKey($panel->id)->withinSaleQuota()->exists())) {
                $why[] = "server «{$panel->name}» has used up its sale quota";

                continue;
            }

            try {
                // quote() re-reads the pivot with a query per location; the plan's own locations
                // relation already carries it, so the same sum is done here without the round trip.
                $surcharge = (int) ($location->pivot->price_delta ?? 0);
                $amount = (int) app(PricingService::class)->quoteAmount($plan, (int) $plan->price_retail + $surcharge, null, null, true, $surcharge, $location)['amount'];
            } catch (Throwable $e) {
                report($e);
                $amount = (int) $plan->price_retail;
            }
            $out[] = ['id' => (int) $location->id, 'name' => (string) $location->name, 'server' => (string) $panel->name, 'price' => $amount];
        }

        return [$out, implode('; ', array_unique($why)) ?: 'no sellable location'];
    }
}
