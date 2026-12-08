<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * When the next round of a repeating raffle is drawn — «هر روز ساعت ۲۲:۰۰», «هر جمعه ساعت ۲۱:۳۰».
 *
 * The time a seller picks is TEHRAN wall-clock time, so it is computed in Asia/Tehran explicitly and
 * only then converted to the application timezone for storage. Doing the arithmetic in whatever
 * timezone a Carbon happened to arrive in is the trap `createFromTimestamp()` sets (it is UTC): a
 * «۲۲:۰۰» computed there lands three and a half hours early.
 *
 * The next occurrence is always STRICTLY after the moment it is asked from — the round just drawn at
 * 22:00:40 is followed by tomorrow's 22:00, not by the one that has already passed — so a scheduler
 * that fires late, or a bot that was off for a day, opens exactly one next round and never a burst
 * of catch-up rounds.
 */
final class RaffleRepeat
{
    public const NONE = 'none';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const TZ = 'Asia/Tehran';

    /** Carbon dayOfWeek → its name, in the order an Iranian week is read (Saturday first). */
    public const WEEKDAYS = [
        6 => 'شنبه', 0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه',
    ];

    /** The minutes an admin can pick — a quarter-hour grid is precise enough for a nightly draw. */
    public const MINUTES = [0, 15, 30, 45];

    public static function isRepeat(?string $repeat): bool
    {
        return in_array($repeat, [self::DAILY, self::WEEKLY], true);
    }

    /**
     * The next draw time after `$after`, in the application timezone — or null when the schedule is
     * not a real one (no repetition, a minute out of range, a weekly raffle with no day).
     */
    public static function next(?string $repeat, ?int $minuteOfDay, ?int $weekday, CarbonInterface $after): ?Carbon
    {
        if (! self::isRepeat($repeat) || $minuteOfDay === null || $minuteOfDay < 0 || $minuteOfDay > 1439) {
            return null;
        }
        if ($repeat === self::WEEKLY && ($weekday === null || ! isset(self::WEEKDAYS[$weekday]))) {
            return null;
        }

        $local = Carbon::instance($after)->setTimezone(self::TZ);
        $at = $local->copy()->setTime(intdiv($minuteOfDay, 60), $minuteOfDay % 60, 0);

        // At most eight steps: seven to reach the weekday, one more when today's time has passed.
        for ($i = 0; $i < 8 && ($at->lessThanOrEqualTo($local) || ($repeat === self::WEEKLY && $at->dayOfWeek !== $weekday)); $i++) {
            $at->addDay();
        }

        return $at->setTimezone(config('app.timezone'));
    }

    /** «۲۲:۳۰» */
    public static function clock(int $minuteOfDay): string
    {
        return Num::persian(sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60));
    }

    /** «هر روز ساعت ۲۲:۰۰», «هر هفته، جمعه ساعت ۲۱:۳۰», «بدون تکرار». */
    public static function label(?string $repeat, ?int $minuteOfDay, ?int $weekday): string
    {
        if (! self::isRepeat($repeat) || $minuteOfDay === null) {
            return 'بدون تکرار';
        }

        return $repeat === self::DAILY
            ? 'هر روز ساعت '.self::clock($minuteOfDay)
            : 'هر هفته، '.(self::WEEKDAYS[$weekday ?? -1] ?? '—').' ساعت '.self::clock($minuteOfDay);
    }
}
