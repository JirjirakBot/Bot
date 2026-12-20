<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * «Where may a service be built?» — asked in ONE place.
 *
 * This predicate existed nine times over, written out longhand in every screen and controller that
 * can start a sale, and the copies had drifted apart in ways that each broke a promise the UI makes:
 *
 *   · `LocationSelector` — the thing that ACTUALLY builds the account — checked only `sale_enabled`
 *     and `panel.status`. So «🏪 نمایش در فروشگاه: خاموش» stopped the pickers and not the failover:
 *     a plan ticked on two panels, one hidden, would still build on the hidden one the moment the
 *     first attempt failed. Same for `audience` (a retail buyer could land on a reseller-only
 *     server) and for the panels an owner hides from one reseller.
 *   · `MiniAppController` never called `shopVisible()` at all, so the mini app's catalogue sold from
 *     panels the bot had taken out of the shop — and its `buy` picked the location by `sort_order`
 *     across every panel of the plan, audience and hidden-list ignored.
 *   · `ResellerApiController` was missing the same `shopVisible()` clause.
 *   · `CustomServiceScreen` («سرویس دلخواه») was missing the reseller hidden-panel list.
 *
 * None of those is a UI bug: the list a customer is shown is only a suggestion, and every id that
 * comes back arrives in callback data or a request body. The predicate has to hold at the point of
 * SALE and at the point of BUILD, which is why it lives here and is called from both.
 *
 * The six clauses, and what each one is the seller's answer to:
 *
 *   1. `sale_enabled`      — «فروش» on the location itself (پنل ← لوکیشن‌ها).
 *   2. `sync_status`       — the inbound still exists on the panel. Belt and braces: the sync forces
 *                            `sale_enabled = false` on a vanished node, but a row written before
 *                            that guard, or re-enabled by hand, must not be sold either.
 *   3. `panel.status`      — «سرور فعال است».
 *   4. `panel` shopVisible — «🏪 نمایش در فروشگاه» (a SALE only — see below).
 *   5. `panel.audience` + the reseller's hidden list — WHO may be sold from this server.
 *   6. `panel` sale quota  — «سهمیهٔ فروش»: the traffic package the seller bought on this box still
 *                            has room. See PanelQuota.
 *
 * ── Two questions, not one: a SALE and a MOVE ───────────────────────────────────────────────
 *
 * «Where may a NEW service be sold?» and «where may a service the customer already owns move to?»
 * agree on five of those six clauses and differ on exactly one: `shopVisible`. Taking a panel out of
 * the shop means «stop SELLING from it — the accounts on it keep working» (Panel::sellsInShop()), and
 * the reason a seller most often does it is to keep a BACKUP server: the catalogue shows one panel,
 * and when it stops working for somebody they move themselves onto the spare. Filtering a move by
 * `shopVisible` made that impossible — «فقط پنل حسین داخل فروشگاه نمایش داده بشه، پنل بکاپ نمایش
 * داده نشه» ended with a self-service move that offered nothing at all — and folding the two
 * questions together is the same mistake as folding the shop flag into `status`.
 *
 * Everything else still holds for a move, the quota included: a move BUILDS a fresh account on the
 * target and hands it the remaining volume, so a panel whose package is spent cannot receive one.
 *
 * A move has since grown a permission of its own — «انتقال به این سرور», for a server whose licence
 * counts users — which is why there is a third intent, CHOSEN, for the node an order already names.
 * That case relaxes a permission too, and while it agreed with MOVE it was written as MOVE; the day
 * MOVE stopped being a pure relaxation, every purchase on a panel closed to arrivals died. See the
 * constant.
 */
final class ServiceTargets
{
    /** A location whose panel-side node has gone: never sellable, whatever `sale_enabled` says. */
    public const GONE = 'missing';

    /** A new service is being sold: every clause applies, «نمایش در فروشگاه» included. */
    public const SALE = 'sale';

    /** A service the customer already owns is moving: the shop flag does not apply. See above. */
    public const MOVE = 'move';

    /**
     * The node the ORDER ITSELF names — a choice the shop has already made.
     *
     * Not a third kind of sale: it is the SALE question with the PERMISSION clauses lifted, because
     * both of those answer «may this be OFFERED to somebody» and by this point nothing is being
     * offered — the location is written on a paid order. A gift, a referral reward, an admin-built
     * service and a plan sold from a deliberately out-of-catalogue panel all arrive that way.
     *
     * It has its own name because the relaxation used to borrow MOVE, and the borrowing quietly
     * took on a second meaning the day MOVE acquired one of its own: a seller who switched «انتقال
     * به این سرور» off then watched new PURCHASES on that panel fail with «no location to provision
     * on» — «مشکل از همین دکمهٔ جدید است» — because the order's own node was being asked the move
     * question. Two relaxations that happen to coincide are not one intent.
     *
     * Nothing else is lifted: a dead panel, a spent quota, the wrong audience and a reseller's
     * hidden list all still refuse.
     */
    public const CHOSEN = 'chosen';

    /**
     * The panel audiences this buyer may be sold from.
     *
     * A null buyer means «no particular person» — a status board, an admin preview, a free
     * emergency config — and gets the retail answer, which is the narrower of the two.
     *
     * @return list<string>
     */
    public static function audiencesFor(?BotUser $buyer): array
    {
        // Trading, not merely active — see BuyScreen::scope().
        return $buyer?->activeReseller() !== null
            ? ['all', 'reseller']
            : ['all', 'customer'];
    }

    /**
     * Panels the OWNER has hidden from this reseller's sub-bot — a limit the parent seller set on that
     * one reseller. Empty in a shop's own bot: there is nobody to hide anything from there.
     *
     * @return list<int>
     */
    public static function hiddenByReseller(Tenant $tenant): array
    {
        if ($tenant->type !== 'reseller') {
            return [];
        }

        return array_values(array_unique(array_map('intval', (array) (Reseller::owning($tenant)?->limits['hidden_panels'] ?? []))));
    }

    /**
     * Panels this reseller's level has not unlocked (ResellerTrust). Kept out of hiddenByReseller():
     * that list also fences the node an order already chose and paid for, and an automatic demotion
     * must not strand it. It gates new SALES only (hiddenPanels).
     *
     * @return list<int>
     */
    public static function hiddenByLevel(Tenant $tenant): array
    {
        if ($tenant->type !== 'reseller') {
            return [];
        }
        $reseller = Reseller::owning($tenant);

        return $reseller === null ? [] : ResellerTrust::gatedPanels($reseller);
    }

    /**
     * Every panel hidden from this buyer: the owner's list for this reseller (hiddenByReseller), the
     * price level's, and the «فقط مشتری‌های جدید» servers this buyer joined too early for.
     *
     * @return list<int>
     */
    public static function hiddenPanels(Tenant $tenant, ?BotUser $buyer = null): array
    {
        return array_values(array_unique([
            ...self::hiddenByReseller($tenant),
            ...self::hiddenByLevel($tenant),
            ...PanelNewCustomers::hiddenFor($tenant, $buyer),
        ]));
    }

    /**
     * Every location a sale in `$tenant`'s shop may land on, as a query to narrow further.
     *
     * Rows come from the SOURCE tenant's catalogue (a reseller sub-bot sells its parent's servers),
     * which is also what keeps this tenant-safe: a location that is not in the source tenant's own
     * catalogue is not in the result, whatever id the caller was handed.
     *
     * Typed as a Relation rather than a Builder so callers keep the relation's own behaviour —
     * `forPlan()` returns a BelongsToMany whose pivot (`price_delta`, the per-location surcharge)
     * has to survive, because the price a caller then computes is wrong without it.
     *
     * @return Relation<Location, Tenant, Collection<int, Location>>
     */
    public static function query(Tenant $tenant, ?BotUser $buyer = null, string $intent = self::SALE, ?int $movingFrom = null): Relation
    {
        return OfferCode::source($tenant)->locations()
            ->where('sale_enabled', true)
            ->where(fn (Builder $q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', self::GONE))
            ->whereHas('panel', fn ($p) => self::panelClauses($p, $tenant, $buyer, $intent, $movingFrom))
            ->orderBy('locations.sort_order')
            ->orderBy('locations.id');
    }

    /**
     * The same question restricted to one plan's own ticks.
     *
     * Looking the location up THROUGH the plan is what makes the pairing unforgeable: a plan cannot
     * be sold on a location it does not offer, so a stale keyboard can never price a premium node at
     * a cheap plan's rate.
     *
     * @return Relation<Location, Plan, Collection<int, Location>>
     */
    public static function forPlan(Plan $plan, Tenant $tenant, ?BotUser $buyer = null, string $intent = self::SALE): Relation
    {
        return $plan->locations()
            ->where('sale_enabled', true)
            ->where(fn (Builder $q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', self::GONE))
            ->whereHas('panel', fn ($p) => self::panelClauses($p, $tenant, $buyer, $intent)
                ->where('tenant_id', OfferCode::source($tenant)->id))
            ->orderBy('locations.sort_order')
            ->orderBy('locations.id');
    }

    /**
     * The panel-side half of the predicate, so the two queries above cannot drift apart.
     *
     * They already had: `forPlan` scoped the panel to the source tenant and `query` relied on the
     * location relation to do it, and only one of the two would ever have remembered a sixth clause.
     */
    private static function panelClauses(Builder $panels, Tenant $tenant, ?BotUser $buyer, string $intent, ?int $movingFrom = null): Builder
    {
        $hidden = self::hiddenPanels($tenant, $buyer);
        if ($intent === self::SALE) {
            // «🎯 ویژهٔ خرید اول» narrows a newcomer's purchase only — never a move (PanelFirstPurchase).
            $hidden = array_values(array_unique([...$hidden, ...PanelFirstPurchase::hiddenFor($tenant, $buyer)]));
        }

        return $panels
            ->where('status', 'active')
            ->when($intent === self::SALE, fn (Builder $q) => $q->shopVisible())
            // A move CREATES a user on the destination, which on a per-user licence spends a slot:
            // «روش یوزر ساخته بشه ۱۵۰ گیگ سوخت میشه». So a panel can be open for business and
            // still refuse arrivals — see Panel::allowsMoveIn().
            // …and never a fixed-plan panel (IBSng): the group decides volume and length, not what is carried.
            ->when($intent === self::MOVE, fn (Builder $q) => $q->whereNotIn('panels.type', PanelType::FIXED_PLAN))
            ->when($intent === self::MOVE && $movingFrom === null, fn (Builder $q) => JsonFlag::isNotTrue($q, 'meta->no_move_in'))
            // …and once the ORIGIN is known, the seller's per-route rules outrank both panel flags.
            // See TransferRules for the precedence; this is its SQL half.
            ->when($intent === self::MOVE && $movingFrom !== null, fn (Builder $q) => self::moveClause($q, $tenant, (int) $movingFrom))
            ->withinSaleQuota()
            ->whereIn('audience', self::audiencesFor($buyer))
            ->when($hidden !== [], fn (Builder $q) => $q->whereNotIn('panels.id', $hidden));
    }

    /**
     * Which panels a service on `$from` may move onto — the SQL form of TransferRules::allows().
     *
     *   · a route written for the pair decides: allowed → in (even onto a panel closed to arrivals),
     *     denied → out;
     *   · with no route, «انتقال به این سرور» on the destination, and «خروج از این سرور» on the
     *     origin for any destination other than the origin itself.
     */
    private static function moveClause(Builder $q, Tenant $tenant, int $from): Builder
    {
        $source = OfferCode::source($tenant);
        $rules = TransferRules::from($source, $from)->except([$from]);
        $allowed = $rules->filter(fn ($r) => $r->allowed)->keys()->map(fn ($id) => (int) $id)->values()->all();
        $ruled = $rules->keys()->map(fn ($id) => (int) $id)->values()->all();
        $leaves = Panel::where('tenant_id', $source->id)->whereKey($from)->first()?->allowsMoveOut() ?? true;

        return $q->where(fn (Builder $q) => $q
            ->whereIn('panels.id', $allowed)
            ->orWhere(fn (Builder $q) => JsonFlag::isNotTrue(
                $q->whereNotIn('panels.id', $ruled)->when(! $leaves, fn (Builder $q) => $q->where('panels.id', $from)),
                'meta->no_move_in',
            )));
    }

    /**
     * Is THIS location sellable to THIS buyer, right now?
     *
     * The in-memory form, for a row that has already been loaded (with its panel) — used to
     * re-check a candidate inside a failover loop, where issuing a query per attempt would be
     * paying for the same five facts twice.
     *
     * @param  list<int>  $hidden  from hiddenPanels(); passed in so a loop computes it once
     */
    public static function allows(Location $location, array $audiences, array $hidden, string $intent = self::SALE): bool
    {
        $panel = $location->panel;

        // Which permission is asked for is the whole of the difference between the three intents: a
        // sale asks «نمایش در فروشگاه», a move asks «انتقال به این سرور», and the node an order
        // already names asks neither, having been chosen by the shop itself. See the constants.
        $permitted = $panel !== null && match ($intent) {
            self::MOVE => $panel->allowsMoveIn() && ! PanelType::fixedPlan((string) $panel->type),
            self::CHOSEN => true,
            default => $panel->sellsInShop(),
        };

        return (bool) $location->sale_enabled
            && $location->sync_status !== self::GONE
            && $panel !== null
            && $panel->status === 'active'
            && $permitted
            && $panel->hasSaleCapacity()
            && in_array($panel->audience ?? 'all', $audiences, true)
            && ! in_array((int) $panel->id, $hidden, true);
    }

    /**
     * WHY this location refused — in the seller's words, or null when it did not refuse.
     *
     * «no location to provision on» is one sentence standing in for eight different
     * misconfigurations, and that is why the same error keeps being reported as though it were the
     * same bug: a spent per-user licence, a server taken out of the shop, a reseller-only panel and
     * a plan with no server attached at all produce byte-identical text. The seller cannot act on
     * it and whoever they ask has to go and read the database to answer.
     *
     * The checks are in the same order as allows(), so a reason is always the FIRST gate that
     * refused rather than whichever one happens to be cheapest to test.
     *
     * @param  list<int>  $hidden  every hidden panel
     * @param  list<int>  $hiddenForFirstPurchase  the ones closed to a newcomer until their first
     *                                             purchase (PanelFirstPurchase)
     */
    public static function refusalReason(
        Location $location,
        array $audiences,
        array $hidden,
        string $intent = self::SALE,
        array $hiddenForFirstPurchase = [],
    ): ?string {
        $panel = $location->panel;
        $where = '«'.($location->name ?: 'بدون‌نام').'»';

        if (! $location->sale_enabled) {
            return "$where: فروش روی این لوکیشن خاموش است.";
        }
        if ($location->sync_status === self::GONE) {
            return "$where: این لوکیشن دیگر روی پنل پیدا نمی‌شود.";
        }
        if ($panel === null) {
            return "$where: به هیچ پنلی وصل نیست.";
        }
        if ($panel->status !== 'active') {
            return "$where: پنل «{$panel->name}» فعال نیست.";
        }
        if ($intent === self::MOVE && PanelType::fixedPlan((string) $panel->type)) {
            return "$where: روی پنل «{$panel->name}» حجم و زمان را گروه تعیین می‌کند، پس انتقال سرویس به آن ممکن نیست.";
        }
        if ($intent === self::MOVE && ! $panel->allowsMoveIn()) {
            return "$where: «انتقال به این سرور» روی پنل «{$panel->name}» خاموش است.";
        }
        if ($intent === self::SALE && ! $panel->sellsInShop()) {
            return "$where: «نمایش در فروشگاه» روی پنل «{$panel->name}» خاموش است.";
        }
        if (! $panel->hasSaleCapacity()) {
            return "$where: ظرفیت فروش پنل «{$panel->name}» پر شده است.";
        }
        if (! in_array($panel->audience ?? 'all', $audiences, true)) {
            // The one that produced this note: a gift plan whose only server was reseller-only,
            // handed to a retail customer as a referral reward. It can never succeed, and nothing
            // said so at the moment the plan was pointed at that server.
            $audience = $panel->audience === 'reseller' ? 'فقط نمایندگان' : 'فقط مشتریان عادی';
            $buyer = in_array('reseller', $audiences, true) ? 'نماینده' : 'مشتری عادی';

            return "$where: پنل «{$panel->name}» {$audience} است، ولی گیرندهٔ این سرویس {$buyer} است.";
        }
        if (in_array((int) $panel->id, $hidden, true)) {
            if (in_array((int) $panel->id, $hiddenForFirstPurchase, true)) {
                return "$where: این مشتری هنوز خرید اولش را نکرده و خرید اول فقط روی پنل «ویژهٔ خرید اول» انجام می‌شود.";
            }
            if ($panel instanceof Panel && PanelNewCustomers::restricted($panel)) {
                return "$where: پنل «{$panel->name}» فقط برای مشتری‌های جدید است و این مشتری پیش از روشن شدن آن عضو ربات بوده (یا پنل برای این نمایندگی مخفی است).";
            }

            return "$where: پنل «{$panel->name}» برای این نمایندگی مخفی شده است.";
        }

        return null;
    }
}
