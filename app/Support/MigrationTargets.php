<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Support\Collection;

/**
 * Where a service the customer already owns may move to — «انتقال سرویس به پنل دیگر».
 *
 * ── How this got from «the plan's own ticks» to «the shop's own nodes» ──────────────────────
 *
 * The move was first offered only across `plan->locations()`: the nodes ticked on the very plan the
 * customer bought. That is right for a shop whose one plan spans several inbounds of several panels,
 * and it made the feature unreachable for the shop that actually needs it most — a seller adds a
 * second panel and the catalogue on it is its OWN set of plans, because a plan carries a price and a
 * duration and ticking a foreign panel into an existing plan would sell that panel at the first
 * one's price.
 *
 * So it was widened to same-NAMED plans: «از دو پنل جدا، دو تا پلن هم‌نام و هم‌قیمت ساختم.» That
 * rule was never really about names. It was a stand-in for a price check the move could not do —
 * with the destination's worth unknown, matching names was the only thing keeping a 10 GB customer
 * off the premium box. It also failed the shop it was written for, in the ordinary case: «روی تغییر
 * لوکیشن میزنم، پنل‌های دیگه رو نمایش نمیده و فقط اینباندهای همون پنل رو نشون میده» — because two
 * panels built at different times are named «آلمان ۵۰ گیگ» and «آلمان ۵۰ گیگ (بکاپ)», and a rule
 * that reads that as two products has no way to be told otherwise.
 *
 * Now that LocationChange prices both ends and the shop says what to do about the difference, the
 * name rule has nothing left to protect. Every node the shop can sell is a candidate, and the price
 * question is asked out loud instead of being approximated by a string comparison.
 *
 * ── Which plan a node is offered UNDER ──────────────────────────────────────────────────────
 *
 * A node is usually ticked by several plans, and the one chosen matters twice: `migrate()` reads
 * protocols and inbound targets off it, and its price is what the customer's gap is measured
 * against. The CHEAPEST plan that offers the node wins — the shop is already willing to sell that
 * node at that price, so charging a move more than a purchase would cost is indefensible.
 *
 * Cheapness is judged on `price_retail + price_delta` off the already-loaded pivot rather than by
 * pricing every pair for the buyer: that is a heuristic for CHOOSING among plans, and the number the
 * customer is actually shown always comes from PricingService for the winner. A shop whose reseller
 * prices reorder the candidates could therefore pick a plan that is not its absolute cheapest for
 * that one buyer; it stays a plan the shop sells that node under, which is the property that has to
 * hold.
 *
 * ── The list is a suggestion; resolve() is the decision ─────────────────────────────────────
 *
 * Every id comes back in callback data from a message that lives on the customer's phone forever, so
 * `resolve()` re-asks the whole question rather than trusting the picker that drew the button — the
 * eligibility clauses, the price gap, and (in HIDE mode) whether the node may be offered at all.
 * Both halves read the same method so they cannot drift.
 *
 * ── Per-route rules ─────────────────────────────────────────────────────────────────────────
 *
 * The seller's «🔀 قوانین انتقال» (TransferRules) are applied here, where the ORIGIN panel is known:
 * the eligibility query is handed the account's panel so a route may open or close a destination,
 * and each candidate carries the `volume_ratio` / `time_ratio` the move will apply — the route's own
 * coefficients when it has them (then no gap, never hidden), otherwise the SHRINK price ratio.
 */
final class MigrationTargets
{
    /**
     * The plans a move may land on: everything the shop currently sells, with their nodes loaded.
     *
     * `is_manual` is excluded because a manual plan hands out a config from a pool and has no panel
     * to build on; an inactive plan is excluded because the shop has stopped selling it.
     *
     * @return Collection<int, Plan>
     */
    public static function catalogue(Tenant $source, ?BotUser $buyer = null): Collection
    {
        // Only plans this BUYER could actually buy, which is the same question every purchase path
        // asks — BuyScreen, the mini app and the reseller API all gate on `visibility`,
        // with `reseller_only` added for a trading reseller.
        //
        // This list does not merely DESCRIBE the catalogue, it PRICES a move: planFor() takes the
        // cheapest plan that sells a node and the difference against the customer's own plan is the
        // gap they are billed. So a plan the customer cannot buy setting that price is a hole, and
        // it is the one shape of it that pays:
        //
        //   a premium node sold publicly at 60 000, and also attached to a `hidden` or
        //   `reseller_only` plan at 30 000 — a retired price, or the wholesale one. planFor picks
        //   the 30 000, the customer standing on a 30 000 service is quoted a gap of ZERO, and the
        //   upgrade to the premium node is free. Under HIDE the same zero makes the node look like
        //   an equal-value sideways move, so it is not hidden either.
        //
        // Reported as «از سرویس ارزونتر به گرونتر تغییر لوکیشن داده» with 0 تومان paid and a 0
        // balance, on a shop that had already switched HIDE on.
        $visibilities = $buyer?->activeReseller()?->isTrading()
            ? ['public', 'reseller_only']
            : ['public'];

        return $source->plans()
            ->where('is_active', true)
            ->where('is_manual', false)
            ->whereIn('visibility', $visibilities)
            ->with('locations')
            ->get();
    }

    /**
     * Every node this account could move onto, each with the plan whose catalogue it comes from and
     * what the move is worth.
     *
     * The node it is already on is dropped: «change location» that offers the current one is a paid
     * rebuild of the same thing. A node no active plan sells is dropped too — there would be no plan
     * to build it under.
     *
     * `current` is what the service itself would cost this buyer today, `price` what the target
     * would, and `gap` the part of that the customer has not paid for. In HIDE mode a candidate with
     * a gap is not returned at all — which is what makes the mode real rather than cosmetic, because
     * `resolve()` reads this same list and so a stale button cannot reach past it.
     *
     * `cap_gb` is set when an unlimited service lands under a CAPPED plan (planFor's fallback): the
     * service then arrives with that plan's volume, not as «unlimited» — see sameVolumeKind().
     *
     * @param  bool  $collapse  false for the RAW per-node list, which only resolve() wants
     * @return Collection<int, array{location:Location,plan:Plan,price:int,current:int,gap:int,volume_ratio:float,time_ratio:float,ruled:bool,cap_gb:?float}>
     */
    public static function forAccount(Account $account, Tenant $tenant, ?BotUser $buyer, bool $collapse = true): Collection
    {
        // The plan the service is on NOW: after a move, the one its node was offered under.
        $plan = $account->currentPlan();
        if (! $plan) {
            return collect();
        }

        // `$tenant` is the tenant the customer is TALKING to, and ServiceTargets has to be handed
        // that one rather than the catalogue's owner: `hiddenPanels()` answers «which panels did the
        // shop hide from THIS reseller», and it reads the reseller's own row — handed the parent
        // shop it returns an empty list, silently switching clause 5's hidden half off and offering
        // a reseller's customer a move onto a panel the owner hid from that reseller. The catalogue
        // side (which plans exist) is the source's, so only that resolves through OfferCode.
        $source = OfferCode::source($tenant);
        $unlimited = self::carriesUnlimited($account);
        $catalogue = self::catalogue($source, $buyer);
        $sameKind = self::sameVolumeKind($account, $catalogue);
        $mode = LocationChange::policyFor($tenant)['mode'];

        $currentLocationId = (int) ($account->location_id ?: ($account->order?->meta['location_id'] ?? 0));
        $currentLocation = $currentLocationId > 0 ? Location::find($currentLocationId) : null;

        // What the customer is standing on, priced the way the targets below will be. Their OWN plan
        // when it still sells this node — that is the thing they bought — and otherwise the cheapest
        // plan that does, which is how a service already sitting on a second panel gets described by
        // that panel's price list instead of the one it was first sold from.
        $held = self::planFor($catalogue, $currentLocationId, $plan) ?? $plan;
        $current = LocationChange::price($held, $currentLocation, $buyer);

        // The origin is known here, so the seller's per-route rules apply — «🔀 قوانین انتقال». A
        // service with no panel (a pooled config) has no origin to route from and keeps the old
        // panel-flag-only answer.
        $fromPanelId = (int) ($account->panel_id ?? 0);
        $rules = TransferRules::from($source, $fromPanelId);
        $locations = ServiceTargets::query($tenant, $buyer, ServiceTargets::MOVE, $fromPanelId > 0 ? $fromPanelId : null)
            ->with('panel')->get();

        $out = collect();
        foreach ($locations as $location) {
            $id = (int) $location->id;
            if ($id === $currentLocationId) {
                continue;
            }

            // A plan of the service's own kind first; an unlimited service may still go where only
            // a capped plan sells, and then arrives with that plan's volume (`cap_gb`).
            $candidate = self::planFor($sameKind, $id) ?? self::planFor($catalogue, $id);
            if (! $candidate) {
                continue;
            }
            $capGb = $unlimited && ! self::soldAsUnlimited($candidate) ? (float) $candidate->data_limit_gb : null;

            $price = LocationChange::price($candidate, $location, $buyer);
            $gap = max(0, $price - $current);

            // A route with its own coefficient is priced by it, so the shop-wide mode stands aside:
            // no gap is billed and the node is not hidden. See TransferRules.
            $toPanelId = (int) ($location->panel_id ?? 0);
            $rule = $toPanelId !== $fromPanelId ? $rules->get($toPanelId) : null;
            if ($rule?->prices()) {
                $out->put($id, [
                    'location' => $location,
                    'plan' => $candidate,
                    'price' => $price,
                    'current' => $current,
                    'gap' => 0,
                    'volume_ratio' => TransferRules::clamp($rule->volume_ratio) ?? 1.0,
                    'time_ratio' => TransferRules::clamp($rule->time_ratio) ?? 1.0,
                    'ruled' => true,
                    'cap_gb' => $capGb,
                ]);

                continue;
            }

            if ($gap > 0 && $mode === LocationChange::HIDE) {
                continue;
            }

            // SHRINK pays for a dearer node with volume, and a service that stays unlimited has none
            // to give: the move would be a free upgrade. Such a node is not offered, as under HIDE.
            // One that arrives capped (`cap_gb`) has its cap shrunk like any other volume.
            if ($gap > 0 && $mode === LocationChange::SHRINK && $unlimited && $capGb === null) {
                continue;
            }

            $out->put($id, [
                'location' => $location,
                'plan' => $candidate,
                'price' => $price,
                'current' => $current,
                'gap' => $gap,
                // SHRINK: the free move onto a dearer node is paid for in volume, by price.
                'volume_ratio' => $mode === LocationChange::SHRINK && $gap > 0 ? LocationChange::ratio($current, $price) : 1.0,
                'time_ratio' => 1.0,
                'ruled' => false,
                'cap_gb' => $capGb,
            ]);
        }

        return $collapse ? self::collapse($out, $account) : $out;
    }

    /**
     * One button per SERVER, wherever the server's own setting has made its inbounds interchangeable.
     *
     * «if the panel has 3 inbound no need to show all inbounds in change location side — just one,
     * and service select based on panel config.» A panel whose inbound mode fans out (`همهٔ تیک‌های
     * پلن` / `همهٔ لوکیشن‌های پنل`) builds the SAME set of configs whichever of its nodes the customer
     * taps, so three buttons offered three names for one outcome. `migrate()` reads the fan-out off
     * the panel exactly as a sale does, so the node kept here decides nothing but the primary ref.
     *
     * The one kept is the CHEAPEST of that panel's nodes, so a `price_delta` on one inbound cannot
     * quietly price a move above what the same server costs on another.
     *
     * A panel in `ONE` mode is left alone: there, each node really is a separate product — a shop
     * whose single «مولتی لوکیشن» panel carries twelve countries would otherwise lose all twelve.
     * And a fan-out panel the customer is ALREADY on is dropped: rebuilding the same configs on the
     * same box is not a location change.
     *
     * @param  Collection<int, array{location:Location,plan:Plan,price:int,current:int,gap:int,volume_ratio:float,time_ratio:float,ruled:bool,cap_gb:?float}>  $targets
     * @return Collection<int, array{location:Location,plan:Plan,price:int,current:int,gap:int,volume_ratio:float,time_ratio:float,ruled:bool,cap_gb:?float}>
     */
    private static function collapse(Collection $targets, Account $account): Collection
    {
        $currentPanelId = (int) ($account->panel_id ?? 0);
        $out = collect();

        foreach ($targets->groupBy(fn (array $t) => (int) ($t['location']->panel_id ?? 0)) as $panelId => $group) {
            $panel = $group->first()['location']->panel ?? null;

            if (! InboundMode::fansOut(InboundMode::of($panel))) {
                // Keyed by the LOCATION, not the group's own key: groupBy() numbers every group from
                // zero, so the nodes of two such servers overwrote each other and the picker showed
                // only the last server's.
                foreach ($group as $target) {
                    $out->put((int) $target['location']->id, $target);
                }

                continue;
            }

            if ((int) $panelId === $currentPanelId) {
                continue;
            }

            $best = $group->sortBy('price')->first();
            $out->put((int) $best['location']->id, $best);
        }

        return $out;
    }

    /**
     * The plans of the service's own kind: for an unlimited service, the ones sold as unlimited.
     *
     * A move keeps the account's own volume — the remaining gigabytes, or «unlimited» for a service
     * with no cap (ProvisioningService::remainingGb). The plan a node is offered under decided only
     * the price and the inbounds, so an unlimited service moved onto «تانل ۱۰ گیگ» arrived there
     * still unlimited:
     *
     *   «یک کاربر سرویس نامحدود خودش رو تغییر لوکیشن داد به تانل ۱۰ گیگ؛ حجمش هنوز نامحدوده.»
     *
     * The price check could not catch it: the 10 GB tunnel plan is CHEAPER than the unlimited one, so
     * the gap came out zero. Hiding such nodes (2.37.2) closed the hole and took a move the shop wants
     * away — «سرور نامحدود باید بتونه به حجمی تانل هم منتقل بشه». So a node an unlimited plan sells is
     * offered under that plan and the service stays unlimited (paying any gap); a node only capped
     * plans sell is offered under the cheapest of them, and the service arrives with THAT plan's
     * volume (`cap_gb`), becomes that plan (Account::currentPlan) and renews at its price.
     *
     * «♾ نامحدود منصفانه» counts as unlimited on both sides: the customer bought «نامحدود» and the
     * panel holds a cap of thousands of gigabytes, which would arrive on a 10 GB node just as whole.
     *
     * A capped service is not narrowed: its cap moves with it, so no plan can give it more volume
     * than it has, and the price check already covers a dearer node.
     *
     * @param  Collection<int, Plan>  $catalogue
     * @return Collection<int, Plan>
     */
    private static function sameVolumeKind(Account $account, Collection $catalogue): Collection
    {
        if (! self::carriesUnlimited($account)) {
            return $catalogue;
        }

        return $catalogue->filter(fn (Plan $plan) => self::soldAsUnlimited($plan))->values();
    }

    /** Does this service arrive anywhere as «نامحدود» — no cap, or a fair-use plan's hidden one? */
    public static function carriesUnlimited(Account $account): bool
    {
        return ProvisioningService::remainingGb($account) === null || $account->isFairUse();
    }

    private static function soldAsUnlimited(?Plan $plan): bool
    {
        return $plan !== null && ($plan->isUnlimited() || $plan->isFairUse());
    }

    /**
     * The plan a node is offered under: `$prefer` when it still sells the node, else the cheapest
     * plan in the catalogue that does. Null when nothing sells it.
     */
    private static function planFor(Collection $catalogue, int $locationId, ?Plan $prefer = null): ?Plan
    {
        if ($locationId <= 0) {
            return null;
        }

        if ($prefer && $prefer->locations()->whereKey($locationId)->exists()) {
            return $prefer;
        }

        $best = null;
        $bestPrice = PHP_INT_MAX;

        foreach ($catalogue as $plan) {
            foreach ($plan->locations as $location) {
                if ((int) $location->id !== $locationId) {
                    continue;
                }
                $price = (int) $plan->price_retail + (int) ($location->pivot->price_delta ?? 0);
                if ($price < $bestPrice) {
                    $bestPrice = $price;
                    $best = $plan;
                }
            }
        }

        return $best;
    }

    /**
     * The chosen node, re-checked — or null, and then the caller refuses rather than guessing.
     *
     * Asked against the RAW list and then translated, because the collapsing above is about what a
     * screen should show, not about what is eligible: a button drawn before another inbound of that
     * server became the cheaper one names a node that is still perfectly buildable, and refusing it
     * would be a dead button for a reason the customer cannot see. Eligibility is still decided by
     * the raw list, so a crafted id gets nothing.
     *
     * @return array{location:Location,plan:Plan,price:int,current:int,gap:int,volume_ratio:float,time_ratio:float,ruled:bool,cap_gb:?float}|null
     */
    public static function resolve(Account $account, int $locationId, Tenant $tenant, ?BotUser $buyer): ?array
    {
        $offered = self::forAccount($account, $tenant, $buyer, collapse: false);
        $wanted = $offered->get($locationId);
        if (! $wanted) {
            return null;
        }

        $shown = self::collapse($offered, $account);

        return $shown->get($locationId)
            ?? $shown->first(fn (array $t) => (int) $t['location']->panel_id === (int) $wanted['location']->panel_id);
    }
}
