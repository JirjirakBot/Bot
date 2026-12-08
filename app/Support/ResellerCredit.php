<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;

/**
 * Where a reseller tops up their credit: their own panel in the SHOP's bot, which a sub-bot cannot
 * show — so a sub-bot links there. `?start=menu_reseller` opens «🤝 نمایندگی» (MenuShortcuts), and
 * for an approved reseller that is their panel with «💳 شارژ اعتبار» on it.
 */
final class ResellerCredit
{
    /** `?start=rbuy_<plan>_<location>` — the shop's own invoice for one stock purchase, for a reseller. */
    public const BUY_PREFIX = 'rbuy_';

    /** The online gateways a reseller may settle one purchase through, in the order they are offered. */
    private const DIRECT_RAILS = ['gateway', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'];

    /**
     * The rail an ADVANCED reseller who has reached their debt ceiling can pay `$shop`'s invoice with
     * directly, or null: they are not advanced, or the shop has no online gateway switched on,
     * configured and open to them. Wallet and card are not «a gateway», and the credit rail is the
     * one that just refused, so neither is offered.
     */
    public static function directRail(Tenant $shop, ?Reseller $reseller): ?string
    {
        if (! $reseller?->isAdvanced()) {
            return null;
        }
        // The shop's own row for this person — the rules about who may use which rail are theirs.
        $buyer = $reseller->botUser;

        foreach (self::DIRECT_RAILS as $rail) {
            if (PaymentKeyboard::railReady($shop, $rail, buyer: $buyer)
                && Switches::enabled($shop, 'payment_'.$rail)
                && PaymentKeyboard::allowsRailFor($shop, $buyer, $rail)) {
                return $rail;
            }
        }

        return null;
    }

    /**
     * From a sub-bot: where an advanced reseller pays for THIS stock purchase through the shop's
     * gateway. A sub-bot cannot show the shop's invoice, so — like the top-up — it links to the shop's
     * bot, whose `start` payload opens the very invoice this purchase would have been (BotHandlers).
     * Null while the shop takes no online payment from them.
     */
    public static function directPayUrl(Tenant $subBot, Plan $plan, Location $location, ?Reseller $reseller): ?string
    {
        $parent = $subBot->type === 'reseller' ? $subBot->parent : null;
        $username = trim((string) ($parent?->bot_username ?? ''), '@ ');
        if ($parent === null || $username === '' || self::directRail($parent, $reseller) === null) {
            return null;
        }

        return 'https://t.me/'.$username.'?start='.self::BUY_PREFIX.(int) $plan->id.'_'.(int) $location->id;
    }

    public static function topUpUrl(Tenant $subBot): ?string
    {
        $parent = $subBot->type === 'reseller' ? $subBot->parent : null;
        $username = trim((string) ($parent?->bot_username ?? ''), '@ ');

        return $username !== '' ? 'https://t.me/'.$username.'?start=menu_reseller' : null;
    }
}
