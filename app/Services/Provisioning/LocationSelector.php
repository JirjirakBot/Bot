<?php

namespace App\Services\Provisioning;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\PanelFirstPurchase;
use App\Support\ServiceTargets;
use Illuminate\Support\Collection;
use RuntimeException;

/** Health- and capacity-aware selection of a unified panel node. */
class LocationSelector
{
    public function select(Plan $plan, ?Location $preferred = null, ?Tenant $shop = null, ?BotUser $buyer = null): Location
    {
        $selected = $this->candidates($plan, $preferred, $shop, $buyer)->first();

        if (! $selected) {
            throw new RuntimeException("No healthy node with free capacity available for plan #{$plan->id}");
        }

        return $selected;
    }

    /**
     * Ordered list of healthy nodes to attempt, preferred first. The caller tries
     * them in order and falls over to the next if provisioning on one fails, so a single
     * down panel no longer strands a paid order when other nodes are available.
     *
     * ── Eligibility is ServiceTargets', not this class' own ──────────────────────────────────
     *
     * This used to ask for `sale_enabled` and an active panel and nothing else, which made it the
     * one place in the app with a WEAKER answer than the screen that had just been shown. Three
     * settings the seller had switched off were honoured by every picker and ignored here, so they
     * held right up to the first failure and then quietly did not:
     *
     *   · «🏪 نمایش در فروشگاه» off — panelDelete tells the seller to disable a panel «so new sales
     *     stop». A plan ticked on two servers, one hidden, kept building on the hidden one whenever
     *     the visible one refused.
     *   · `audience` — a retail buyer's order failing over onto a reseller-only server.
     *   · a reseller's hidden-panel list — the owner's limit, bypassed by the same failover.
     *
     * `$shop` and `$buyer` are optional so the pre-existing two-argument callers keep working; with
     * no shop in hand the panel-level clauses cannot be evaluated and the old, narrower question is
     * asked instead. ProvisioningService always passes both.
     *
     * ── …except the PERMISSIONS on the node the ORDER already names ─────────────────────────
     *
     * «نمایش در فروشگاه» is about a FAILOVER: a sale must not slide onto a server the seller took
     * out of the shop. It is not about the node the shop itself wrote on the order, and applying it
     * there broke the setups that keep a panel out of the catalogue ON PURPOSE and hand services out
     * on it anyway — a gift code, a referral reward, an admin-built service: «پنل داخل فروشگاه
     * نیست، ولی روش پلن هست… قبلاً یه بار ساخته» and then `no location to provision on`, on an order
     * the customer had already been promised.
     *
     * That relaxation is ServiceTargets::CHOSEN, and it is asked for by name. It used to be asked
     * for as MOVE — true at the time, since a move relaxed exactly the shop flag and nothing else,
     * and false the moment «انتقال به این سرور» arrived: the order's own node was then asked whether
     * services may MOVE onto it, so switching that off on a per-user-licensed panel failed every new
     * PURCHASE there with the very error this paragraph exists to prevent.
     *
     * Nothing else is relaxed — a dead panel, a spent quota, the wrong audience and a reseller's
     * hidden list still refuse — and a node the CUSTOMER picked can never be one of these, because
     * every picker they see has already excluded it.
     *
     * ── …and a GIVEAWAY asks the relaxed question for every node, not just the named one ─────
     *
     * `$intent` is what a caller handing something out passes as CHOSEN. A referral reward, a gift
     * code or an admin-built service is the shop giving away its own stock, so «نمایش در فروشگاه»
     * — a rule about what a CUSTOMER may buy — has nothing to say about it. Left at SALE, a shop
     * whose gift plan sits on a panel deliberately kept out of the catalogue cannot hand that gift
     * out at all, which is the same defect the preferred-node relaxation above was written for and
     * was only ever half fixed: the relaxation reached the node an order NAMED, and a referral
     * reward names none.
     *
     * @return Collection<int, Location>
     */
    public function candidates(
        Plan $plan,
        ?Location $preferred = null,
        ?Tenant $shop = null,
        ?BotUser $buyer = null,
        string $intent = ServiceTargets::SALE,
    ): Collection {
        $audiences = ServiceTargets::audiencesFor($buyer);
        // The owner's list for a reseller applies to everything; the customer GROUP's list does not
        // reach the node the order itself names — the customer chose it and paid for it, and a hide
        // (or a loyalty-tier move) that happened after checkout must not strand the paid order.
        $hiddenAlways = $shop ? ServiceTargets::hiddenByReseller($shop) : [];
        $hidden = $shop ? ServiceTargets::hiddenPanels($shop, $buyer) : [];
        if ($shop && $intent === ServiceTargets::SALE) {
            // A newcomer's first purchase is built on the «🎯 ویژهٔ خرید اول» server even when the plan
            // spans others (PanelFirstPurchase). A giveaway (CHOSEN) is not a purchase.
            $hidden = array_values(array_unique([...$hidden, ...PanelFirstPurchase::hiddenFor($shop, $buyer)]));
        }

        $preferredId = (int) ($preferred?->id ?? 0);

        $candidates = $plan->locations()
            ->where('sale_enabled', true)
            ->with('panel')
            ->get()
            ->filter(fn (Location $l) => $shop !== null
                ? ((int) $l->id === $preferredId
                    // the shop's own choice — see the note above
                    ? ServiceTargets::allows($l, $audiences, $hiddenAlways, ServiceTargets::CHOSEN)
                    : ServiceTargets::allows($l, $audiences, $hidden, $intent))
                : ($l->panel && $l->panel->status === 'active' && $l->sync_status !== ServiceTargets::GONE))
            ->values();

        // Live-account counts per node, in ONE indexed query.
        //
        // This used to be a COUNT per candidate, each with a correlated `orders.meta->location_id`
        // subquery — un-indexable JSON, so every purchase scanned the tenant's orders table once
        // per node on offer. It was the slowest thing on the checkout path and got worse as the
        // shop grew. accounts.location_id + (location_id, status) makes it a single group-by.
        //
        // And it is only needed when it can change the outcome: with no capacity configured
        // anywhere, the counts feed nothing but a tie-break, so the query is skipped entirely and
        // the admin's own sort_order decides.
        $needsCounts = $candidates->contains(fn (Location $l) => $l->capacity !== null);

        $activeCounts = $needsCounts
            ? Account::query()
                ->whereIn('location_id', $candidates->pluck('id'))
                ->where('status', 'active')
                ->groupBy('location_id')
                ->selectRaw('location_id, COUNT(*) as aggregate')
                ->pluck('aggregate', 'location_id')
            : collect();

        // A configured capacity is a hard safety limit. Within the eligible set,
        // prefer the admin's explicit priority and then the least-loaded node.
        $candidates = $candidates
            ->filter(function (Location $location) use ($activeCounts): bool {
                $capacity = $location->capacity;

                return $capacity === null || $activeCounts->get($location->id, 0) < $capacity;
            })
            ->sort(function (Location $left, Location $right) use ($activeCounts): int {
                $priority = $left->sort_order <=> $right->sort_order;
                if ($priority !== 0) {
                    return $priority;
                }

                $leftLoad = $left->capacity
                    ? $activeCounts->get($left->id, 0) / $left->capacity
                    : $activeCounts->get($left->id, 0);
                $rightLoad = $right->capacity
                    ? $activeCounts->get($right->id, 0) / $right->capacity
                    : $activeCounts->get($right->id, 0);

                return ($leftLoad <=> $rightLoad) ?: ($left->id <=> $right->id);
            })
            ->values();

        if ($preferred && $candidates->contains('id', $preferred->id)) {
            $candidates = $candidates
                ->reject(fn (Location $l) => $l->id === $preferred->id)
                ->prepend($candidates->firstWhere('id', $preferred->id))
                ->values();
        }

        return $candidates;
    }
}
