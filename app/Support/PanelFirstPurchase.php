<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «🎯 ویژهٔ خرید اول» — the server a newcomer's FIRST purchase is made on. Someone who joined the bot
 * after the shop switched it on, and has not bought yet, is offered ONLY the server(s) carrying it;
 * once their first purchase is delivered every server opens to them, this one included. Everyone who
 * was already a member when it was switched on — a customer or someone who never bought — sees every
 * server, this one included. It never hides the server itself from anybody.
 *
 * The mirror of PanelNewCustomers, which hides a server from old members; the two cannot both be on
 * for one server (set() switches the other one off).
 *
 * Stored on the panel as `meta.first_purchase_since`, the moment the switch was turned on.
 *
 * It is a rule about BUYING only, so it is not part of ServiceTargets::hiddenPanels(): a trial, an
 * emergency config, a gift, a referral reward and a move each ask their own question and are never
 * narrowed by it. It is applied where a sale is offered or placed — ServiceTargets' SALE clauses, the
 * buy screen and LocationSelector for a SALE.
 *
 * «Bought» is a delivered sale (status `active`, a real amount — see Order::scopeSales): while the
 * first order is still being built the newcomer is still a newcomer, so a plan that spans several
 * servers is built on this one. A trial, a gift or a 0-amount order is not a purchase.
 *
 * A server that cannot sell right now (switched off, out of the shop, full, no node on sale, not for
 * this buyer's audience, or hidden from this buyer by a reseller list, a level or the new-customers
 * rule) does not narrow anything: a newcomer is never left with nothing to buy.
 */
final class PanelFirstPurchase
{
    public const KEY = 'first_purchase_since';

    /** When the switch was turned on, or null when it is off. */
    public static function since(Panel $panel): ?CarbonImmutable
    {
        $raw = ($panel->meta ?? [])[self::KEY] ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function enabled(Panel $panel): bool
    {
        return self::since($panel) !== null;
    }

    /**
     * Switch it on (from this moment) or off, under the row lock. Turning it on switches
     * «فقط مشتری‌های جدید» off on the same server. Returns whether it is on now.
     */
    public static function set(Panel $panel, bool $on): bool
    {
        return DB::transaction(function () use ($panel, $on): bool {
            $locked = Panel::whereKey($panel->id)->lockForUpdate()->first() ?? $panel;
            $meta = $locked->meta ?? [];
            if ($on) {
                // Kept when already on: pressing it twice must not turn this week's newcomers into
                // old members.
                $meta[self::KEY] = self::since($locked)?->toIso8601String() ?? now()->toIso8601String();
                unset($meta[PanelNewCustomers::KEY]);
            } else {
                unset($meta[self::KEY]);
            }
            $locked->update(['meta' => $meta]);
            $panel->setRawAttributes($locked->getAttributes(), true);

            return $on;
        });
    }

    /** Whether this buyer has a delivered purchase in this bot. */
    public static function hasBought(BotUser $buyer): bool
    {
        return Order::query()
            ->where('bot_user_id', $buyer->id)
            ->sales()
            ->where('status', 'active')
            ->exists();
    }

    /**
     * The panels hidden from this buyer's purchase: every other server of the shop while they are a
     * newcomer who has not bought yet, else none. No buyer («no particular person»: a status board,
     * the storefront, wholesale stock) is never narrowed.
     *
     * @return list<int>
     */
    public static function hiddenFor(Tenant $tenant, ?BotUser $buyer): array
    {
        if ($buyer === null || $buyer->created_at === null) {
            return [];
        }
        $source = OfferCode::source($tenant);
        $audiences = ServiceTargets::audiencesFor($buyer);
        // A server this buyer may not buy on anyway (the owner's list for a reseller, the loyalty level,
        // the new-customers rule) cannot be their first purchase: narrowing to it would leave them
        // nothing to buy.
        $closedToBuyer = ServiceTargets::hiddenPanels($tenant, $buyer);

        $firstPurchase = Panel::where('tenant_id', $source->id)
            ->whereNotNull('meta->'.self::KEY)
            // …with something on sale: a server with no node to sell on narrows nothing.
            ->whereHas('locations', fn ($q) => $q->where('sale_enabled', true)
                ->where(fn ($g) => $g->whereNull('sync_status')->orWhere('sync_status', '!=', ServiceTargets::GONE))
                ->whereHas('plans', fn ($p) => $p->where('is_active', true)))
            ->get()
            ->filter(fn (Panel $p) => ($since = self::since($p)) !== null
                && $buyer->created_at->greaterThanOrEqualTo($since)
                && $p->status === 'active'
                && $p->sellsInShop()
                && $p->hasSaleCapacity()
                && in_array($p->audience ?? 'all', $audiences, true)
                && ! in_array((int) $p->id, $closedToBuyer, true));

        if ($firstPurchase->isEmpty() || self::hasBought($buyer)) {
            return [];
        }

        return Panel::where('tenant_id', $source->id)
            ->whereNotIn('id', $firstPurchase->pluck('id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
