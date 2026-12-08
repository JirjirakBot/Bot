<?php

namespace App\Services\Provisioning;

use App\Models\Account;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;

/**
 * A service that has just been given a new period is switched back ON at the panel.
 *
 * «کانفیگ منقضی شده بود و توی پنل هم غیرفعال شده بود … تمدید کرد، زمان و حجم اضافه شد اما استاتوس
 * کلاینت فعال نشده بود.» The x-ui family — 3x-ui, Alireza, VPN-UI, S-UI — does not merely report an
 * expired or exhausted client, it DISABLES it (`enable = false`), and nothing afterwards turns it back
 * on. Every write this bot makes echoes the client's current `enable` through untouched: extend() moves
 * the date, setDataLimit() the ceiling, resetTraffic() the meter, and the client stays off. The bot
 * then stamped the account `active` and told the customer their renewal had gone through, while the
 * panel went on refusing every connection they made.
 *
 * Marzban, PasarGuard and Rebecca lift their own `expired` / `limited` once the limit moves, which is
 * why this was only ever seen on x-ui. It is fixed here, above the adapters, rather than inside four of
 * them: the question «is it off after the new period was written» has the same answer on every panel —
 * each one reports `disabled` for a switched-off account — and asking it once covers the panel types
 * that disable on depletion and have not been noticed yet.
 *
 * ── What it must NOT switch back on ─────────────────────────────────────────────────────────────
 *
 * An account somebody turned off ON PURPOSE. The local `disabled` cannot say which: the sync writes it
 * for an x-ui client the panel auto-disabled too. So the two deliberate switches are read from where
 * they are recorded — the customer's own pause (`meta.paused_at`, a customer pause) and
 * a metered service suspended for an empty wallet (`metered_suspended`, which MeteredBilling lifts
 * itself when the wallet is topped up). A renewal is a new period, not a revoked decision.
 *
 * Called AFTER the period's writes, not before them: a client switched on while it is still over its
 * old ceiling, or still carrying yesterday's expiry, is switched straight back off by the panel's own
 * depletion job within seconds.
 */
final class ReEnable
{
    /** Switched off on purpose — the kind of «disabled» a new period must leave alone. */
    public static function heldOff(Account $account): bool
    {
        return (bool) $account->metered_suspended || ! empty($account->meta['paused_at'] ?? null);
    }

    /**
     * Switch the account on if the panel has it off. Returns the panel's answer when it did, null when
     * there was nothing to do — so a caller holding a fresher state than the one it passed can tell.
     *
     * @param  AccountResult|null  $state  the panel's latest word on the account, if the caller has it;
     *                                     read here otherwise
     */
    public static function afterNewPeriod(PanelAdapter $adapter, Account $account, ?AccountResult $state = null): ?AccountResult
    {
        if (self::heldOff($account)) {
            return null;
        }

        $state ??= $adapter->getAccount($account->external_id);
        if ($state->status !== 'disabled') {
            return null;
        }

        return $adapter->setEnabled($account->external_id, true);
    }
}
