<?php

namespace App\Support;

use App\Models\Account;

/**
 * The 80/95/100% and «کمتر از ۱ گیگ» usage warnings: which of them a reading has crossed, and what
 * a recharge leaves in the ledger (`meta.traffic_alerts`).
 *
 * ── Why a recharge does not simply clear the ledger ─────────────────────────────────────────
 *
 * On an additive renewal or a volume top-up the usage stays where it is while the cap rises above
 * it. Clearing every stamp then re-sent whatever «approaching» warning the usage was still past on
 * the NEW cap: a customer who renewed before the 80% notice reached them was told «⚠️ شما ۸۰٪ از
 * حجم سرویس … را مصرف کرده‌اید» minutes after paying, at 174 of the new 201 GB — «ربات متوجه
 * نمی‌شه که شارژ کرده». So when the cap GROWS, the 80% / 95% / «۱ گیگ مانده» warnings already
 * behind the new cap are recorded as told, and the ones ahead fire as the usage reaches them.
 *
 * Two things are never suppressed. The 100% notice: a recharge too small to cover what is already
 * used leaves the service exhausted, and the customer must hear that. And a cap that did not grow —
 * an operator lowering it — re-arms everything, exactly as before.
 */
class TrafficAlerts
{
    public const THRESHOLDS = [80, 95, 100];

    /**
     * Every warning this reading has crossed: percentages, plus `low1g` while under the cap.
     *
     * The «less than one gig» heads-up only on a cap of at least two gigabytes — a half-gig plan has
     * less than a gig left the moment it is built. A fair-use service is told nothing before 95%:
     * an 80% or a «۱ گیگ مانده» would reveal the cap.
     *
     * @return list<int|string>
     */
    public static function crossed(float $limitGb, int $usedBytes, bool $fairUse): array
    {
        if ($limitGb <= 0) {
            return [];
        }

        $usedGb = $usedBytes / 1073741824;
        $pct = self::percent($limitGb, $usedBytes);
        $remainingGb = $limitGb - $usedGb;

        if ($fairUse) {
            return $pct >= 95 ? array_values(array_filter(self::THRESHOLDS, fn (int $t) => $pct >= $t)) : [];
        }

        $crossed = array_values(array_filter(self::THRESHOLDS, fn (int $t) => $pct >= $t));
        if ($limitGb >= 2 && $remainingGb > 0 && $remainingGb < 1 && $pct < 100) {
            $crossed[] = 'low1g';
        }

        return $crossed;
    }

    /** Whole percent of the cap used, rounded down. */
    public static function percent(float $limitGb, int $usedBytes): int
    {
        return $limitGb > 0 ? (int) floor($usedBytes / 1073741824 / $limitGb * 100) : 0;
    }

    /**
     * The ledger after the cap moved from `$previousGb` to `$limitGb` while the usage stayed.
     *
     * A cap that grew: the approaching warnings the usage is already past on the new cap count as
     * told. A cap that shrank, stayed, or became unlimited: nothing is told, everything re-arms.
     *
     * @return list<int|string>
     */
    public static function rearmed(Account $account, ?float $limitGb, ?float $previousGb): array
    {
        if ($limitGb === null || $limitGb <= 0 || $previousGb === null || $previousGb <= 0 || $limitGb <= $previousGb) {
            return [];
        }

        return array_values(array_filter(
            self::crossed($limitGb, (int) $account->used_traffic_bytes, $account->isFairUse()),
            fn (int|string $threshold) => $threshold !== 100,
        ));
    }
}
