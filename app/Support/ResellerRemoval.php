<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;

/**
 * «🗑 حذف نماینده» — letting a reseller go without taking anybody else down with them.
 *
 * ── What is removed, and what is only switched off ──────────────────────────────────────────
 *
 *  • the RESELLER row is soft-deleted (`deleted_at`): every query stops seeing it — the admin list,
 *    wholesale pricing, the credit rail, web-panel and API logins, Reseller::owning() for their bots
 *    — while their credit ledger and the orders that name them stay readable. A hard delete would
 *    cascade the ledger away (reseller_transactions ON DELETE CASCADE).
 *  • their BOTS are suspended, never deleted. With no owner left, Tenant::resellerBotState() reads
 *    them as «suspended», so the same derivation that powers a reseller-wide suspension keeps them
 *    off; their customers, services, tickets and history stay exactly where they are, and every
 *    service keeps running on its panel until it expires.
 *  • the PERSON becomes an ordinary customer of the shop again: role back to «customer», web-panel
 *    credentials and API token cleared (so the email is free for a new account).
 *
 * ── Money, decided explicitly ───────────────────────────────────────────────────────────────
 *
 *  • remaining CREDIT is the reseller's prepaid money, so it is not forfeited: it moves to their
 *    wallet in this shop, with a ledger row on each side, and the confirmation screen says so.
 *  • DEBT (an N2 reseller below zero) is never dropped silently. The plain «حذف» is refused while
 *    any is outstanding; the owner must press the separate «حذف و بخشیدن بدهی», which carries the
 *    exact figure they were shown and writes it off in the reseller ledger as an adjustment. If the
 *    debt moved since the screen was drawn, the tap is refused and the screen redrawn.
 *
 * Re-adding the same person later creates a FRESH reseller (there is no unique index on
 * bot_user_id); the removed row and its old bots are left as history.
 */
final class ResellerRemoval
{
    public const REMOVED = 'removed';

    /** Not this shop's reseller, or already removed — a stale button. */
    public const GONE = 'gone';

    /** Debt outstanding and not (or not exactly) written off. */
    public const DEBT = 'debt';

    /**
     * What removing this reseller would touch — the confirmation screen's facts.
     *
     * @return array{credit:int, bots:int, bots_removed:int, customers:int, services:int, active_services:int}
     */
    public static function summary(Reseller $reseller): array
    {
        $botIds = $reseller->botIds();

        return [
            'credit' => (int) $reseller->credit,
            'bots' => $reseller->liveBots()->count(),
            'bots_removed' => $reseller->bots()->whereNotNull('removed_at')->count(),
            'customers' => $botIds === [] ? 0 : BotUser::acrossTenants()->whereIn('tenant_id', $botIds)->count(),
            'services' => $botIds === [] ? 0 : Account::acrossTenants()->whereIn('tenant_id', $botIds)->count(),
            'active_services' => $botIds === [] ? 0 : Account::acrossTenants()->whereIn('tenant_id', $botIds)->where('status', 'active')->count(),
        ];
    }

    /**
     * Remove one of this shop's resellers.
     *
     * @param  int|null  $writeOff  the exact debt (as a positive number) the owner confirmed writing
     *                              off, or null for the plain removal
     * @return array{status:string, moved:int, written_off:int, debt:int, bots:list<int>}
     */
    public static function remove(Tenant $parent, int $resellerId, ?int $writeOff = null): array
    {
        return DB::transaction(function () use ($parent, $resellerId, $writeOff): array {
            $locked = Reseller::where('parent_tenant_id', $parent->id)->whereKey($resellerId)->lockForUpdate()->first();
            if (! $locked) {
                return ['status' => self::GONE, 'moved' => 0, 'written_off' => 0, 'debt' => 0, 'bots' => []];
            }

            $credit = (int) $locked->credit;
            $debt = $credit < 0 ? -$credit : 0;

            if ($debt > 0 && $writeOff !== $debt) {
                return ['status' => self::DEBT, 'moved' => 0, 'written_off' => 0, 'debt' => $debt, 'bots' => []];
            }

            $moved = 0;
            if ($debt > 0) {
                $locked->forceFill(['credit' => 0])->save();
                ResellerTransaction::log($locked, $debt, 'adjustment', 'حذف نماینده — بخشودگی بدهی');
            } elseif ($credit > 0 && $locked->botUser) {
                $locked->forceFill(['credit' => 0])->save();
                ResellerTransaction::log($locked, -$credit, 'adjustment', 'حذف نماینده — انتقال اعتبار به کیف پول');
                app(WalletService::class)->credit($locked->botUser, $credit, 'adjustment', 'اعتبار نمایندگی پس از حذف نماینده', $locked);
                $moved = $credit;
            }

            // Everything that would still let the row act as a reseller, cleared before it is hidden:
            // a cached instance elsewhere reads «not trading», and the email is free to be reused.
            $locked->forceFill([
                'status' => 'suspended',
                'email' => null,
                'password' => null,
                'panel_token' => null,
                'remember_token' => null,
                'api_enabled' => false,
            ])->save();

            if ($locked->botUser && $locked->botUser->role === 'reseller') {
                $locked->botUser->forceFill(['role' => 'customer'])->save();
            }

            $locked->delete();

            $bots = [];
            foreach (Tenant::whereIn('id', $locked->botIds())->where('type', 'reseller')->get() as $bot) {
                // Owner gone → «suspended» by the same rule a reseller-wide suspension uses. A bot the
                // operator suspended for its own reasons is left as it is (syncResellerBotStatus).
                $bot->syncResellerBotStatus();
                $bots[] = (int) $bot->id;
            }

            return ['status' => self::REMOVED, 'moved' => $moved, 'written_off' => $debt, 'debt' => $debt, 'bots' => $bots];
        });
    }
}
