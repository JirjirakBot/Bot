<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «🆕 فقط مشتری‌های جدید» — a server offered only to people who joined the bot after the shop switched
 * it on. Everyone who was already there (customers and users who never bought) does not see it.
 *
 * Stored on the panel as `meta.new_customers_since`, the moment the switch was turned on. A buyer is
 * «new» when their bot_users row was created at or after that moment. Applied through
 * ServiceTargets::hiddenPanels(), so every place that honours a hidden panel (buy menu, mini app,
 * storefront, move targets, location choice at provisioning) honours this one too, and an order's
 * own already-paid node stays exempt. Renewing a service where
 * it already is never goes through a picker, so a service already on the server keeps renewing.
 *
 * The buyer row is the one in the bot they are buying in: a reseller's sub-bot sells the parent's
 * servers to its own bot_users, and «new» there means new to that shop.
 *
 * No buyer («no particular person»: a status board, a preview, the reseller API) gets the narrow
 * answer — the server is hidden.
 */
final class PanelNewCustomers
{
    public const KEY = 'new_customers_since';

    /** When the switch was turned on, or null when the server is offered to everyone. */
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

    public static function restricted(Panel $panel): bool
    {
        return self::since($panel) !== null;
    }

    public static function allows(Panel $panel, ?BotUser $buyer): bool
    {
        $since = self::since($panel);
        if ($since === null) {
            return true;
        }
        if ($buyer === null || $buyer->created_at === null) {
            return false;
        }

        return $buyer->created_at->greaterThanOrEqualTo($since);
    }

    /** Switch it on (from this moment) or off, under the row lock. Returns whether it is on now. */
    public static function set(Panel $panel, bool $on): bool
    {
        return DB::transaction(function () use ($panel, $on): bool {
            $locked = Panel::whereKey($panel->id)->lockForUpdate()->first() ?? $panel;
            $meta = $locked->meta ?? [];
            if ($on) {
                // Kept when already on: pressing it twice must not turn this week's new customers
                // into old ones.
                $meta[self::KEY] = self::since($locked)?->toIso8601String() ?? now()->toIso8601String();
                // The opposite rule — «🎯 ویژهٔ خرید اول» shows this server to everyone — cannot be on too.
                unset($meta[PanelFirstPurchase::KEY]);
            } else {
                unset($meta[self::KEY]);
            }
            $locked->update(['meta' => $meta]);
            $panel->setRawAttributes($locked->getAttributes(), true);

            return $on;
        });
    }

    /**
     * The panels this buyer is too old a member for — hidden from them. One query over the shop's
     * catalogue owner (a sub-bot sells its parent's servers); only panels that carry the switch are read.
     *
     * @return list<int>
     */
    public static function hiddenFor(Tenant $tenant, ?BotUser $buyer): array
    {
        return Panel::where('tenant_id', OfferCode::source($tenant)->id)
            ->whereNotNull('meta->'.self::KEY)
            ->get(['id', 'meta'])
            ->reject(fn (Panel $p) => self::allows($p, $buyer))
            ->map(fn (Panel $p) => (int) $p->id)
            ->values()
            ->all();
    }
}
