<?php

namespace App\Services;

use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\PriceTier;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\GlobalDiscount;
use App\Support\ResellerPricing;
use App\Support\ResetStrategy;
use Illuminate\Support\Facades\DB;

/** Resolves the price of a plan for a given location and audience (retail/reseller). */
class PricingService
{
    /**
     * Price a custom (سرویس دلخواه) build of `gb` + `days` using stepped tiers
     * (قیمت پلکانی). The most specific tier that fits wins: a group- and panel-type-
     * matched tier beats a wildcard one, then the highest `min_gb` at or below `gb`.
     * Falls back to the tenant's flat per-GB / per-day rates when no tier matches.
     *
     * A server with its own custom-build price (Panel::customPerGb() / customPerDay(), set from the
     * panel's screen or «🖥 سرورهای سرویس دلخواه») outranks both, per dimension: it names one box,
     * which is more specific than any tier's panel TYPE. A server with only one of the two set
     * follows the tiers for the other.
     */
    public function customPrice(Tenant $tenant, int|float $gb, int $days, ?int $groupId = null, ?string $panelType = null, ?Panel $panel = null): int
    {
        // Defence in depth against overflow of the price arithmetic below (a huge gb/days
        // turns the int math into a float, which the `: int` return then rejects/zeroes).
        // The volume may be a fraction («۰.۵ گیگ»), so it is priced as one and rounded to the Toman.
        $gb = round(min(100000.0, max(0.0, (float) $gb)), 3);
        $days = min(3650, max(0, $days));
        [$perGb, $perDay] = $this->customRates($tenant, $gb, $groupId, $panelType, $panel);

        return max(0, (int) round($gb * $perGb + $days * $perDay));
    }

    /**
     * The per-GB and per-day rates customPrice() charges for a build of `$gb` — the server's own price,
     * else the most specific tier, else the shop's flat rates.
     *
     * @return array{0:int, 1:int} [per GB, per day]
     */
    public function customRates(Tenant $tenant, float $gb, ?int $groupId = null, ?string $panelType = null, ?Panel $panel = null): array
    {
        $candidates = PriceTier::where('tenant_id', $tenant->id)
            ->where('min_gb', '<=', $gb)
            ->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', $groupId))
            ->where(fn ($q) => $q->whereNull('panel_type')->orWhere('panel_type', $panelType))
            ->get();

        $best = null;
        $bestKey = -1;
        foreach ($candidates as $t) {
            // Specificity first (group=2, panel=1), then the highest applicable min_gb.
            $key = (($t->group_id !== null ? 2 : 0) + ($t->panel_type !== null ? 1 : 0)) * 1_000_000 + $t->min_gb;
            if ($key > $bestKey) {
                $bestKey = $key;
                $best = $t;
            }
        }

        $perGb = $panel?->customPerGb() ?? $best?->price_per_gb ?? (int) ($tenant->branding['price_per_gb'] ?? 5000);
        $perDay = $panel?->customPerDay() ?? $best?->price_per_day ?? (int) ($tenant->branding['price_per_day'] ?? 1000);

        return [(int) $perGb, (int) $perDay];
    }

    /**
     * A custom build priced for a reseller on a «💲 سطح قیمت»: the VOLUME at the level's per-GB price,
     * the days at the shop's own per-day rate for that build, with the reseller's percent on the days
     * only — the level replaces the percent for what it prices, and stacking both would sell the same
     * gigabyte twice discounted.
     *
     * Null when the level cannot price this build: no level, or an unlimited build (0 GB), which has
     * no volume to multiply. The caller then prices it the way it always has.
     *
     * Never more than the same build costs a retail customer (customPrice()): a level dearer than the
     * shop's own per-GB rate is a level, not a surcharge on the reseller.
     *
     * @param  bool  $requireTrading  false for the wholesale of a sub-bot sale confirmed after the
     *                                shop lapsed (OrderService::chargeResellerCredit) — see quote().
     */
    public function customLevelPrice(Tenant $tenant, int|float $gb, int $days, Reseller $reseller, ?string $panelType = null, ?Panel $panel = null, bool $requireTrading = true): ?int
    {
        $perGb = (! $requireTrading || $reseller->isTrading()) ? $reseller->levelPerGb() : null;
        $gb = round(min(100000.0, max(0.0, (float) $gb)), 3);
        if ($perGb === null || $gb <= 0) {
            return null;
        }

        // The day part exactly as customPrice() charges it for a build of this size, then the
        // reseller's own percent on that part alone.
        $days = min(3650, max(0, $days));
        $dayPart = $days * $this->customRates($tenant, $gb, null, $panelType, $panel)[1];
        $level = max(0, (int) round($gb * $perGb) + $this->applyResellerDiscount($dayPart, $reseller));

        return min($level, $this->customPrice($tenant, $gb, $days, null, $panelType, $panel));
    }

    /**
     * What a custom (سرویس دلخواه) build costs a reseller on the SHOP's price list: the volume at their
     * «💲 سطح قیمت» when they have one, and everything else — days, and the extra users — at the shop's
     * rates less their percent.
     *
     * One formula for the two places that must agree on it: the wholesale debit of a sold build
     * (OrderService::addOnCost) and the floor under a reseller's own custom tariff
     * (CustomServiceScreen::quoteFor), so a tariff can never sell a build for less than it costs them.
     *
     * @param  int  $userCharge  the extra users' price at the shop's per-user rate, before the percent
     */
    public function customWholesale(Tenant $source, Reseller $reseller, float $gb, int $days, int $userCharge, ?Panel $panel = null, bool $requireTrading = true): int
    {
        $level = $this->customLevelPrice($source, $gb, $days, $reseller, $panel?->type, $panel, $requireTrading);

        return $level !== null
            ? $level + $this->resellerRate($userCharge, $reseller)
            : $this->resellerRate($this->customPrice($source, $gb, $days, null, $panel?->type, $panel) + $userCharge, $reseller);
    }

    /**
     * @param  BotUser|null  $buyer  the retail customer, so their group discount applies. Omit for a
     *                               price that is not for a specific person (a catalogue floor).
     */
    public function planPrice(Plan $plan, ?Location $location = null, ?Reseller $reseller = null, ?BotUser $buyer = null, bool $requireTrading = true): int
    {
        return $this->quote($plan, $location, $reseller, $buyer, $requireTrading)['amount'];
    }

    /**
     * The same price, plus WHY it is that price.
     *
     * Kept beside planPrice() rather than inside it because a price has to be a number to be paid
     * with, and an explanation to be trusted. A customer who is quietly charged 15% less than the
     * catalogue — no code entered, nothing said — reports it as a bug in the shop, and the seller has
     * no way to answer them: the discount that did it (a customer group, a reseller rate) leaves no
     * trace on the invoice. Order creators store this on the order, and the invoice reads it back.
     *
     * @param  bool  $requireTrading  false for collecting a wholesale debt on a sale that already
     *                                happened (chargeResellerCredit). Trading is a gate on NEW
     *                                invoices, not a reason to re-price a late confirmation at retail.
     * @return array{amount:int, list:int, source:?string, name:?string, percent:int|float}
     */
    public function quote(Plan $plan, ?Location $location = null, ?Reseller $reseller = null, ?BotUser $buyer = null, bool $requireTrading = true): array
    {
        $surcharge = 0;
        if ($location) {
            $pivot = $plan->locations()->where('locations.id', $location->id)->first()?->pivot;
            $surcharge = (int) ($pivot->price_delta ?? 0);
        }

        return $this->quoteAmount($plan, (int) $plan->price_retail + $surcharge, $reseller, $buyer, $requireTrading, $surcharge, $location);
    }

    /**
     * The same audience layer, applied to a list price that was computed somewhere ELSE.
     *
     * A supplier-fulfilled product does not have its price in `plans.price_retail`. It is quoted —
     * the supplier is asked what it costs right now, the cost is converted at the shop's rate, the
     * markup rule is applied, and for a per-unit product the whole thing is multiplied by however
     * many the customer asked for. `quote()` above cannot see any of that, so the product shelf was
     * charging every buyer the same number: a shop's «VIP ۱۵٪» group got its discount on a VPN plan
     * and on a pool product, and full price on Telegram Premium.
     *
     * So the two halves are split. The LIST price comes from wherever that product's price comes
     * from; who is buying is answered here, once, for both.
     *
     * @param  int  $list  the catalogue price of this sale, surcharge included
     * @param  int  $surcharge  the part of `$list` that is a node's `price_delta` rather than the
     *                          product's own price. A reseller's rate discounts what the shop sells,
     *                          not what a scarce node costs to stand on, so it is held out of the
     *                          wholesale calculation and added back whole — which is what the plan
     *                          path has always done.
     * @param  Location|null  $location  where a VPN plan is sold, so a reseller's per-server margin on
     *                                   their own customers (ResellerPricing) can find its server
     * @return array{amount:int, list:int, base_list:int, source:?string, name:?string, percent:int|float} `base_list`
     *                                                                                                     is `list` before a reseller bot's own margin — what the shop's wholesale reads
     */
    public function quoteAmount(Plan $plan, int $list, ?Reseller $reseller = null, ?BotUser $buyer = null, bool $requireTrading = true, int $surcharge = 0, ?Location $location = null): array
    {
        // An APPLICANT is not a reseller. `$user->reseller` is a ROW, not a status: a pending
        // application and a rejected one both hand one back, and either used to buy the whole shop at
        // reseller rates — `price_reseller` where a plan sets one, the reseller discount otherwise.
        // That is how somebody whose «درخواست نمایندگی» was REJECTED kept paying less than the price
        // on the button, with no discount code anywhere to explain it. forBuyer() below always asked
        // this question; this — the path every buy, renew and invoice goes through — did not.
        // …and neither is a reseller whose subscription has RUN OUT. `status` never changes on its
        // own when `expires_at` passes, so the two questions have to be asked together — see
        // Reseller::isTrading(). Asking only the first here is what let a lapsed N2 go on buying the
        // whole catalogue at wholesale on every rail except the credit one they were already
        // refused, with nothing on the invoice to explain the price.
        $reseller = ($requireTrading && $reseller && ! $reseller->isTrading()) ? null : $reseller;

        $base = $reseller
            ? $this->wholesale($plan, $list - $surcharge, $reseller) + $surcharge
            : $list;

        $source = null;
        $name = null;
        $percent = 0;

        if ($reseller) {
            $source = 'reseller';
            $level = $this->levelPrice($plan, $reseller) !== null;
            // The percent as it was applied: «۱۲٫۵٪» rounded to a whole «۱۳٪» on the invoice
            // explained a price the label did not add up to. Whole when it is whole.
            $percent = ($level || $plan->price_reseller !== null) ? 0 : self::percentFigure((float) $reseller->discount_percent);
            // «قیمت سطح طلایی» explains a level price on the invoice the way a group's name does.
            $name = $level ? (string) $reseller->priceLevel?->name : null;
        }

        // A price the seller TYPED for this group and this plan — «قیمت اختصاصی پلن». It replaces
        // the group's percent for this plan rather than stacking with it: a seller who says «VIPs pay
        // 180٬000 for this one» means 180٬000, not 180٬000 less another 15٪. Retail buyers only, for
        // the same reason the percent is: a reseller has its own price track. Anything applied at
        // the till — a discount code, cashback, a referral offer — still applies on top of this base
        // exactly as it does on top of the percent.
        $special = $reseller ? null : $this->groupPlanPrice($plan, $buyer, $list - $surcharge);

        if ($special !== null) {
            $base = $special + $surcharge;
            $source = 'group_price';
            $name = (string) ($buyer?->group?->name ?? '');
            $percent = 0;
        }

        // Customer-group discount (گروه کاربری / loyalty tier).
        //
        // `user_groups.discount_percent` has always been settable, shown in the admin group list,
        // and used to scope price tiers — but nothing ever applied it to a price. A seller could
        // configure "VIP: 15%" and their VIPs would be charged full price forever. It is applied
        // AFTER the location surcharge (so it discounts the real total) and only to retail buyers:
        // a reseller already has its own price track and must not stack both.
        if (! $reseller && $special === null && ($groupPercent = $this->groupDiscountPercent($buyer)) > 0) {
            $base = (int) round($base * (1 - $groupPercent / 100));
            $source = 'group';
            $name = (string) ($buyer?->group?->name ?? '');
            $percent = $groupPercent;
        }

        // The shop-wide sale — see GlobalDiscount for the rule. A retail buyer only, and the better of
        // it and what they already have, never both.
        // Not for a reseller's sub-bot customer either: the reseller pays their wholesale unchanged, so
        // the owner's sale would come out of the reseller's margin or below cost. Nor for a per-unit or
        // metered plan, whose button shelfPrices() never overrides — the charge must agree with it.
        $subBotCustomer = $buyer !== null && (int) $buyer->tenant_id !== (int) $plan->tenant_id;
        if (! $reseller && ! $subBotCustomer && ! $plan->isUnitPriced() && ! $plan->isMetered()
            && ($globalPercent = GlobalDiscount::percentFor($plan->tenant)) > 0) {
            // Off the whole list, surcharge included, exactly as the group percent above discounts
            // «the real total».
            $onSale = GlobalDiscount::apply($list, $globalPercent);
            $beatsGroup = $special === null && $globalPercent > $this->groupDiscountPercent($buyer);
            $beatsTypedPrice = $special !== null && $onSale < $base;
            if ($beatsGroup || $beatsTypedPrice) {
                $base = $onSale;
                $source = 'global';
                $name = '';
                $percent = $globalPercent;
            }
        }

        $amount = max(0, (int) $base);
        $list = max(0, $list);
        $baseList = $list;

        // A reseller's own margin on THEIR customers: added last, on whatever the customer would
        // otherwise pay, and only when no reseller is the buyer — every wholesale call
        // (resellerCost, the credit guard) passes the reseller and so never sees it, which is what
        // keeps the parent's charge exactly what it was. The list moves with the amount so the
        // invoice still explains a group's discount against the price the customer was shown.
        if (! $reseller && $buyer !== null && ($markup = ResellerPricing::percentFor($buyer->tenant, $plan, $location)) > 0) {
            $amount = ResellerPricing::marked($amount, $markup);
            $list = ResellerPricing::marked($list, $markup);
        }

        return [
            'amount' => $amount,
            'list' => $list,
            'base_list' => $baseList,
            'source' => $amount < $list ? $source : null,
            'name' => $name !== '' ? $name : null,
            'percent' => $percent,
        ];
    }

    /**
     * The buyer's group's own price for this plan, read against THIS sale's list price. Null when
     * there is none, and then the group's percent (if any) applies instead.
     *
     * On a VPN plan `$listed` is `price_retail` and the answer is the typed number. A supplier
     * product's list price is quoted per sale — it moves with the dollar and, per unit, with the
     * quantity — so the typed number is read as the RATIO it was typed against, the same way
     * wholesale() reads a typed `price_reseller`. A product with no catalogue price to read it
     * against gets nothing rather than a guess.
     *
     * The ratio's denominator is the price the seller SAW when they typed it — fromPrice(), the
     * smallest order. On a per-unit product priced by hand that lives in `unit_price`, and
     * `price_retail` is whatever it was before (an import's single-item price, or 0): read against
     * that, a VIP price for fifty Stars sold a hundred for pocket change, or vanished altogether.
     */
    protected function groupPlanPrice(Plan $plan, ?BotUser $buyer, int $listed): ?int
    {
        $typed = $this->groupPriceFor($plan, $buyer);
        if ($typed === null) {
            return null;
        }

        $retail = $plan->fromPrice();
        if ($listed === $retail) {
            return max(0, $typed);
        }
        if ($retail <= 0) {
            return null;
        }

        return max(0, (int) round($listed * ($typed / $retail)));
    }

    /**
     * The special price this buyer's group has for this plan, exactly as typed — or null.
     *
     * Public so a plan LIST can show a member the price they will actually be asked for; the list
     * screens batch it with PlanGroupPrice::mapFor() instead of calling this per row.
     */
    public function groupPriceFor(Plan $plan, ?BotUser $buyer): ?int
    {
        if (! $buyer?->group_id) {
            return null;
        }

        $price = PlanGroupPrice::where('tenant_id', $buyer->tenant_id)
            ->where('user_group_id', $buyer->group_id)
            ->where('plan_id', $plan->id)
            ->value('price');

        return $price === null ? null : (int) $price;
    }

    /**
     * The special prices a buyer sees on a plan list, keyed by plan id: a retail buyer's group prices,
     * or — for a trading reseller on a «💲 سطح قیمت» — the level's price for each of `$plans` it can
     * price. Empty for a reseller without a level (their own track is explained on the invoice) and
     * for anybody with no group.
     *
     * @param  iterable<Plan>  $plans  the plans on the shelf; read only for a reseller's level
     * @param  int|null  $panelId  the server this shelf belongs to, so a reseller bot's per-server margin
     *                             shows on the button; a shelf with no single server shows the
     *                             parent's price and the invoice names the exact one
     *
     * Only the price a group was GIVEN is shown here. The group's percent, a reseller rate and a node
     * surcharge are still explained on the invoice as they always were; this exists so that a member
     * whose group was promised «180٬000» does not see 200٬000 on the button and walk away.
     * @return array<int,int> plan_id => price
     */
    public function shelfPrices(?BotUser $buyer, iterable $plans = [], ?int $panelId = null): array
    {
        // A reseller on a «💲 سطح قیمت» sees the price they will be asked for on the button, not the
        // retail one: the whole point of a level is that the number on the shelf is THEIR number.
        $reseller = $buyer?->activeReseller();
        if ($reseller !== null) {
            $map = [];
            foreach ($plans as $plan) {
                if (($price = $this->levelPrice($plan, $reseller)) !== null) {
                    $map[(int) $plan->id] = $price;
                }
            }

            return $map;
        }

        $map = $buyer?->group_id ? PlanGroupPrice::mapFor((int) $buyer->tenant_id, (int) $buyer->group_id) : [];

        // The shop-wide sale, on the button for a retail buyer: the price they will be asked for is
        // the lower of the sale price and any price typed for their group (quoteAmount's rule).
        // Without a buyer (a catalogue floor) nothing is discounted, as for the group percent.
        $globalPercent = $buyer ? GlobalDiscount::percentFor($buyer->tenant) : 0;
        if ($globalPercent > 0) {
            foreach ($plans as $plan) {
                // A sub-bot customer's reseller pays wholesale unchanged, so the sale is not theirs
                // (quoteAmount's rule).
                if ($plan->isUnitPriced() || $plan->isMetered() || (int) $buyer->tenant_id !== (int) $plan->tenant_id) {
                    continue;
                }
                $onSale = GlobalDiscount::apply((int) $plan->price_retail, $globalPercent);
                $map[(int) $plan->id] = isset($map[(int) $plan->id]) ? min($map[(int) $plan->id], $onSale) : $onSale;
            }
        }

        // The reseller's margin goes on last, over the sale and the group's price — as quoteAmount() does.
        return $this->withResellerMargin($buyer, $plans, $panelId, $map);
    }

    /**
     * `$map` with a reseller bot's own margin laid over it, so the button shows what the invoice will
     * ask. It follows quoteAmount() step for step: the group's typed price, or the list price less the
     * group's percent, with the node surcharge in the base — and the margin added LAST, on that. On a
     * per-server shelf the surcharge is the cheapest one among the plan's locations on that server (a
     * shelf has no single node), so the button is the lowest price the invoice can reach; on a shelf
     * with no single server a VPN plan carries no margin and shows the parent's price. A per-unit or
     * metered product shows «از …» or a rate, not one price, so it is left to the invoice as
     * shelfPrice() already does.
     *
     * @param  iterable<Plan>  $plans
     * @param  array<int,int>  $map
     * @return array<int,int>
     */
    private function withResellerMargin(?BotUser $buyer, iterable $plans, ?int $panelId, array $map): array
    {
        $tenant = $buyer?->tenant;
        if (! ResellerPricing::appliesTo($tenant)) {
            return $map;
        }

        $plans = collect($plans);
        $groupPercent = $this->groupDiscountPercent($buyer);
        $surcharges = null;

        foreach ($plans as $plan) {
            if ($plan->isUnitPriced() || $plan->isMetered()) {
                continue;
            }
            $percent = ResellerPricing::shelfPercent($tenant, $plan, $panelId);
            if ($percent <= 0) {
                continue;
            }

            $surcharge = 0;
            if (! $plan->is_manual && $panelId !== null) {
                $surcharges ??= $this->cheapestSurcharges($plans, $panelId);
                $surcharge = $surcharges[(int) $plan->id] ?? 0;
            }

            $typed = $map[(int) $plan->id] ?? null;
            $base = ($typed ?? (int) $plan->price_retail) + $surcharge;
            if ($typed === null && $groupPercent > 0) {
                $base = (int) round($base * (1 - $groupPercent / 100));
            }
            $map[(int) $plan->id] = ResellerPricing::marked(max(0, $base), $percent);
        }

        return $map;
    }

    /**
     * The lowest `price_delta` each plan has on a location of `$panelId`, keyed by plan id.
     *
     * @param  iterable<Plan>  $plans
     * @return array<int,int>
     */
    private function cheapestSurcharges(iterable $plans, int $panelId): array
    {
        $ids = collect($plans)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return DB::table('plan_location')
            ->join('locations', 'locations.id', '=', 'plan_location.location_id')
            ->where('locations.panel_id', $panelId)
            ->whereIn('plan_location.plan_id', $ids)
            ->groupBy('plan_location.plan_id')
            ->selectRaw('plan_location.plan_id as plan_id, MIN(plan_location.price_delta) as surcharge')
            ->pluck('surcharge', 'plan_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * The price to print on one plan's button from a shelfPrices() map, or null for «the plan's own».
     *
     * A per-unit product has no single price to replace — its button says «از …» — and a metered one
     * has a rate, so neither is overridden on a list; their invoice still applies the group price.
     *
     * @param  array<int,int>  $map
     */
    public static function shelfPrice(array $map, Plan $plan): ?int
    {
        if ($map === [] || $plan->isUnitPriced() || $plan->isMetered()) {
            return null;
        }

        return $map[(int) $plan->id] ?? null;
    }

    /** The buyer's group discount, clamped. 0 when they have no group or it grants nothing. */
    protected function groupDiscountPercent(?BotUser $buyer): int
    {
        if (! $buyer?->group_id) {
            return 0;
        }

        return max(0, min(100, (int) ($buyer->group?->discount_percent ?? 0)));
    }

    /**
     * A reseller's price for an arbitrary amount — top-ups and extras, which have no plan behind
     * them to carry a `price_reseller` override.
     */
    public function forBuyer(BotUser $user, int $price): int
    {
        $reseller = $user->reseller;

        return $reseller?->isTrading() ? $this->applyResellerDiscount($price, $reseller) : $price;
    }

    /**
     * Extra VOLUME for a buyer — the top-up a reseller on a «💲 سطح قیمت» buys at the level's per-GB
     * price (never above `$price`), and everybody else at `$price` (the shop's rate), with a
     * reseller's percent as before.
     */
    public function forBuyerGb(BotUser $user, int|float $gb, int $price): int
    {
        $reseller = $user->activeReseller();

        return ($reseller ? $this->levelGbPrice($reseller, $gb, $price) : null)
            ?? $this->forBuyer($user, $price);
    }

    /**
     * `$gb` gigabytes at a reseller's «💲 سطح قیمت»: the level's per-GB price, but never more than
     * `$retail` — what the same volume costs a customer at the shop's own rate. A reseller is never
     * charged more than retail for anything (the owner's rule), and in their own bot that would have
     * debited them more than their customer paid. Null when no level prices them.
     *
     * @param  bool  $requireTrading  false for the wholesale of a sub-bot sale confirmed after the
     *                                shop lapsed — see quote().
     */
    public function levelGbPrice(Reseller $reseller, int|float $gb, int $retail, bool $requireTrading = true): ?int
    {
        $perGb = (! $requireTrading || $reseller->isTrading()) ? $reseller->levelPerGb() : null;
        if ($perGb === null || (float) $gb <= 0) {
            return null;
        }

        return min(max(0, (int) round((float) $gb * $perGb)), max(0, $retail));
    }

    /**
     * What a reseller on a «💲 سطح قیمت» pays for this plan: its volume × the level's per-GB price,
     * never more than the plan's own retail price.
     *
     * Null when no level prices this reseller, or when the plan is not priced by volume — an
     * unlimited or fair-use plan (no volume to multiply, or one the customer is told is unlimited),
     * one whose volume renews every cycle, a metered or per-unit one, a pool or supplier product.
     * Those keep the reseller's own terms.
     */
    public function levelPrice(Plan $plan, Reseller $reseller): ?int
    {
        $perGb = $reseller->levelPerGb();

        return $perGb === null ? null : self::levelPriceAt($plan, $perGb);
    }

    /**
     * `$plan` at `$perGb` a gigabyte — the one formula behind levelPrice() and the owner's
     * «📦 پلن‌های نمایندگی», so the list shows exactly what a reseller on that level is asked for.
     *
     * Capped at `price_retail`, the plan's list price before any node surcharge: a 200 GB plan the
     * shop sells for 350٬000 is not 400٬000 to a reseller on a 2٬000-a-gigabyte level.
     */
    public static function levelPriceAt(Plan $plan, int $perGb): ?int
    {
        if ($perGb <= 0 || ! self::pricedByVolume($plan)) {
            return null;
        }

        return min(max(0, (int) round((float) $plan->data_limit_gb * $perGb)), max(0, (int) $plan->price_retail));
    }

    /** Did the retail cap, not the level, set this plan's price at `$perGb`? */
    public static function levelCapped(Plan $plan, int $perGb): bool
    {
        return self::pricedByVolume($plan) && (int) round((float) $plan->data_limit_gb * $perGb) > (int) $plan->price_retail;
    }

    /**
     * A panel-built, capped, fixed-price plan sold as the volume it is — what a level can price.
     *
     * Not one whose volume RESETS on a cycle (ResetStrategy): «۵۰ گیگ ماهانه» sold for three months
     * hands over 50 GB every month, so 50 × the per-GB price undercharged it by the cycles it renews.
     */
    public static function pricedByVolume(Plan $plan): bool
    {
        return (float) $plan->data_limit_gb > 0
            && $plan->canBeFairUse()
            && ! $plan->isFairUse()
            && ! $plan->isUnitPriced()
            && ResetStrategy::of($plan) === null;
    }

    /**
     * A percent as it should be printed: whole when it is whole, else to the hundredth the column
     * keeps («12.5», «12.25») — never rounded to a figure that was not applied.
     */
    public static function percentFigure(float $percent): int|float
    {
        $percent = round(max(0.0, $percent), 2);

        return fmod($percent, 1.0) == 0.0 ? (int) $percent : $percent;
    }

    /**
     * What a reseller pays for `$listed` of this product, before any node surcharge.
     *
     * ── Why a typed wholesale price rides as a RATIO ────────────────────────────────────────
     *
     * `plans.price_reseller` is one number, and for a plan whose retail price is also one number it
     * is simply that number. A supplier-fulfilled product does not work that way: its list price is
     * quoted per sale, so it moves with the dollar and — for a per-unit product — with how many the
     * customer asked for. Honouring a frozen «۸۰٬۰۰۰ تومان» against a list price that has become
     * ۱٬۲۰۰٬۰۰۰ would sell ten thousand Stars for the price of one thousand, and the same figure
     * read against a cost that rose overnight would sell below cost.
     *
     * So what the seller typed is read as what they meant by it — «my resellers pay 80% of list» —
     * and that holds whatever the list price becomes. On the plan path `$listed` IS
     * `plans.price_retail`, the ratio is 1:1 with the typed number, and nothing changes.
     */
    protected function wholesale(Plan $plan, int $listed, Reseller $reseller): int
    {
        // A reseller on a «💲 سطح قیمت» pays volume × the level's per-GB price for every plan the
        // level can price — ahead of their percent and of the plan's typed «🤝 قیمت نماینده», which
        // are the terms of a reseller the shop has NOT put on a price list.
        $level = $this->levelPrice($plan, $reseller);
        if ($level !== null) {
            return $level;
        }

        // A reseller with no discount («🗑 حذف تخفیف», or a programme default of 0) pays the full
        // list price — the plan's typed «🤝 قیمت نماینده» included. That price is a wholesale rate
        // for resellers who HAVE terms; the owner's rule for one without is «نماینده بدون تخفیف هم
        // قیمت کامل بده». Every rail that reads the typed price comes through here.
        if (! $reseller->hasDiscount()) {
            return $listed;
        }

        $typed = $plan->price_reseller;
        // What the typed price was typed AGAINST: the smallest order's price (fromPrice()). On a
        // per-unit product priced by hand that comes from `unit_price`, and `price_retail` is a
        // leftover (an import's single-item price, or 0) — used as the denominator it sold a
        // reseller a hundred Stars for pennies, or dropped their typed price for their percent.
        $retail = $plan->fromPrice();

        if ($typed === null || $retail <= 0) {
            // No typed wholesale price — or a product with no catalogue price to read one against,
            // which is a per-unit product nobody has materialised. The reseller's own percent is the
            // only thing that means anything here.
            return $this->applyResellerDiscount($listed, $reseller);
        }

        // The plan path, taken by every VPN sale: the list price IS the column the typed price was
        // typed against, so the answer is that number — returned whole rather than multiplied by a
        // ratio of itself, because a float round-trip has no business anywhere near a price.
        if ($listed === $retail) {
            return max(0, (int) $typed);
        }

        return max(0, (int) round($listed * ((int) $typed / $retail)));
    }

    /**
     * What a reseller owes the parent for `$list` of an add-on with no plan behind it to carry a
     * `price_reseller` — the extra users of a sale (OrderService::extraUsersCost). The reseller's
     * own percent, as wholesale() applies to a plan without a typed price.
     */
    public function resellerRate(int $list, Reseller $reseller): int
    {
        return max(0, $this->applyResellerDiscount($list, $reseller));
    }

    protected function applyResellerDiscount(int $price, Reseller $reseller): int
    {
        return (int) round($price * (1 - ((float) $reseller->discount_percent / 100)));
    }
}
