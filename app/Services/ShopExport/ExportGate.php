<?php

namespace App\Services\ShopExport;

use Illuminate\Support\Facades\Cache;

/**
 * One export per shop at a time, and one per hour.
 *
 * Two rules because they stop two different things. The LOCK stops a double tap (or two admins at
 * once) from starting two jobs that read the whole shop twice and send it twice. The COOLDOWN stops a
 * seller who taps «ساخت خروجی» every few minutes from turning a heavy read of every table into a
 * background load. A failed run lifts the cooldown again, so «try again» works straight away.
 *
 * The lock outlives the job's own timeout, so a worker killed mid-run cannot leave it held forever,
 * and the job releases it by owner token, so a late release never frees somebody else's run.
 */
final class ExportGate
{
    public const COOLDOWN_SECONDS = 3600;

    /** Longer than ShopExportJob::$timeout, so a dead worker's lock expires on its own. */
    public const LOCK_SECONDS = 3600;

    /**
     * Take the run lock and start the cooldown, or say why not.
     *
     * @return array{0:?string, 1:?string} [lock owner, refusal: 'running'|'cooldown'|null]
     */
    public static function begin(int $tenantId, bool $cooldown = true): array
    {
        $lock = Cache::lock(self::lockKey($tenantId), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [null, 'running'];
        }

        // A scheduled backup takes the lock only. The hour is a brake on taps; the schedule is its
        // own brake, and spending the owner's hour on it would refuse every hand-made export that
        // follows a backup — half the day, on a two-hour schedule.
        if (! $cooldown) {
            return [$lock->owner(), null];
        }

        // Asked inside the lock, so two taps cannot both find the cooldown clear.
        if (self::cooldownLeft($tenantId) > 0) {
            $lock->release();

            return [null, 'cooldown'];
        }

        Cache::put(self::cooldownKey($tenantId), time() + self::COOLDOWN_SECONDS, self::COOLDOWN_SECONDS);

        return [$lock->owner(), null];
    }

    /** Seconds until this shop may export again; 0 when it may now. */
    public static function cooldownLeft(int $tenantId): int
    {
        return max(0, (int) Cache::get(self::cooldownKey($tenantId), 0) - time());
    }

    public static function running(int $tenantId): bool
    {
        $lock = Cache::lock(self::lockKey($tenantId), 1);
        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public static function release(int $tenantId, ?string $owner): void
    {
        if ($owner !== null && $owner !== '') {
            Cache::restoreLock(self::lockKey($tenantId), $owner)->release();
        }
    }

    /**
     * Does this run still hold the shop's lock?
     *
     * The lock outlives the job's TIMEOUT, not the bulk queue's backlog: a backup that waited an hour
     * behind a broadcast finds its lock expired — and, as often as not, taken by the next tick's run.
     * The older run asks before it reads anything, and leaves the lock to whoever holds it now.
     */
    public static function stillHeld(int $tenantId, ?string $owner): bool
    {
        if ($owner === null || $owner === '') {
            return false;
        }

        return Cache::restoreLock(self::lockKey($tenantId), $owner)->isOwnedByCurrentProcess();
    }

    /** A run that failed does not count against the hour. */
    public static function forgiveCooldown(int $tenantId): void
    {
        Cache::forget(self::cooldownKey($tenantId));
    }

    private static function lockKey(int $tenantId): string
    {
        return "shop-export:run:{$tenantId}";
    }

    private static function cooldownKey(int $tenantId): string
    {
        return "shop-export:recent:{$tenantId}";
    }
}
