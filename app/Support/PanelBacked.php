<?php

namespace App\Support;

use App\Models\Account;

/**
 * Whether a service has a panel behind it, and therefore what can be done to it.
 *
 * A pool-sold («manual») config is handed out from a pre-loaded list and belongs to no panel. There
 * is nothing to renew, revoke, top up or migrate — the seller has to issue a fresh config by hand.
 *
 * This is the predicate the service screen uses to decide which buttons to offer and the invoice
 * layer uses to decide whether a renewal is even expressible, and the two must agree. When they did
 * not, a customer could reach a top-up screen for a service that has no panel to top up, tap it, and
 * get an error the bot could not explain.
 */
final class PanelBacked
{
    /**
     * Shown when a customer asks for a panel-side change on a pool-sold (manual) config.
     *
     * Lived on BotHandlers as a `protected const` and was read here as `self::NO_PANEL_NOTICE` from
     * InvoiceScreen, which extends BotScreen and never had it — so the one branch that refuses to
     * sell a renewal for a pool config raised «Undefined constant» instead of saying so. It belongs
     * next to the predicate that decides when it is shown.
     */
    public const NOTICE = 'این سرویس از انبار محصولات آماده ارائه شده و از داخل ربات قابل تمدید یا افزایش نیست. برای ادامه، با پشتیبانی در تماس باشید.';

    /**
     * Can this service take a panel-side change (renew / add volume / add time / add users)?
     * False for a pool-sold config, which has no panel behind it. Checked at every point of
     * SALE — taking payment for a change that can never be pushed is the actual harm; the
     * provisioning service only gets to refuse it after the customer has already been charged.
     */
    public static function check(Account $account): bool
    {
        return $account->isPanelBacked();
    }
}
