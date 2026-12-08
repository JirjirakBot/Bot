<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reading a date or a time an admin typed, for the features that let one be scheduled.
 *
 * Maintenance windows, raffles and switch schedules all ask an admin when something should happen,
 * so the parsing is shared vocabulary and not one feature's business.
 *
 * ── Strict about shape, forgiving about digits ──────────────────────────────────────────────
 *
 * Persian and Arabic numerals are normalised first, because an admin typing on a Persian keyboard
 * produces «۱۴۰۴-۰۶-۰۱ ۰۹:۳۰» and every one of these fields would otherwise reject their own
 * language.
 *
 * The format itself is checked by ROUND-TRIPPING rather than by trusting the parse: Carbon happily
 * reads «2026-13-45 99:99» and rolls it forward into a real date, so a typo becomes a valid schedule
 * that fires at a time nobody chose. Re-formatting the result and comparing it to the input is what
 * makes a malformed date come back as null instead of as next February.
 *
 * ── Recurrence resolves forward, never to a past instant ────────────────────────────────────
 *
 * A recurring rule stores the RULE and resolves the next occurrence when read. «Daily at 02:00»
 * entered at 03:00 means tomorrow, not fourteen minutes ago — a schedule that resolved backwards
 * would look to the runner like something long overdue and fire immediately, which is how a shop
 * closes itself in the middle of the afternoon.
 */
final class When
{
    /**
     * An absolute «YYYY-MM-DD HH:MM», or null if it is not exactly that.
     *
     * A Jalali date is accepted too — «۱۴۰۵/۰۵/۰۳ ۰۲:۰۰» — because every admin asked to schedule
     * something here reads their own calendar, and a field that only takes 2026-07-25 makes a seller
     * convert a date by hand before they can announce an outage. The two cannot be confused: a
     * Gregorian year in this bot is 2024 and up, a Jalali one is 13xx–15xx, so the year alone decides
     * which calendar was meant and neither spelling has to be guessed at.
     */
    public static function parse(string $value): ?Carbon
    {
        $value = trim(Num::normalize($value));

        if ($jalali = self::parseJalali($value)) {
            return $jalali;
        }

        foreach (['Y-m-d H:i', 'Y/m/d H:i'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value, config('app.timezone'));
                if ($date && $date->format($format) === $value) {
                    return $date;
                }
            } catch (Throwable) {
            }
        }

        return null;
    }

    /**
     * «۱۴۰۵/۰۵/۰۳ ۰۲:۰۰» as a real instant, or null when it is not a Jalali date-and-time.
     *
     * Delegates the calendar arithmetic to Jalali::toGregorian, which already refuses an impossible
     * day rather than rolling it forward — the same round-tripping rule the Gregorian branch applies,
     * and for the same reason: a typo must come back as «invalid», never as next month.
     */
    private static function parseJalali(string $value): ?Carbon
    {
        $normalised = str_replace(['-', '.'], '/', $value);

        if (! preg_match('/^(1[34]\d{2})\/(\d{1,2})\/(\d{1,2})[\s]+([01]?\d|2[0-3]):([0-5]\d)$/', $normalised, $m)) {
            return null;
        }

        return Jalali::toGregorian((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5]);
    }

    /**
     * A bare «YYYY-MM-DD» or «۱۴۰۵/۰۹/۲۰» — a day, not an instant — or null if it is not exactly that.
     *
     * For the fields that ask WHEN something stops being valid (a stock item's own expiry), where a
     * time of day is noise: nobody knows the hour a pre-made account dies, and asking for one turns
     * «۱۴۰۵/۰۹/۲۰» into a refusal of the seller's own correct answer. parse() above stayed strict on
     * purpose — a schedule without a time is not a schedule — so this is a second reader, not a
     * relaxation of the first. Same calendars, same round-trip rule, midnight in the app's timezone.
     */
    public static function parseDate(string $value): ?Carbon
    {
        $value = trim(Num::normalize($value));
        $slashed = str_replace(['-', '.'], '/', $value);

        if (preg_match('/^(1[34]\d{2})\/(\d{1,2})\/(\d{1,2})$/', $slashed, $m)) {
            return Jalali::toGregorian((int) $m[1], (int) $m[2], (int) $m[3])?->startOfDay();
        }

        foreach (['Y-m-d', 'Y/m/d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value, config('app.timezone'));
                if ($date && $date->format($format) === $value) {
                    return $date->startOfDay();
                }
            } catch (Throwable) {
            }
        }

        return null;
    }

    /** The next «HH:MM» — today if it is still ahead, otherwise tomorrow. */
    public static function nextDaily(string $value): ?Carbon
    {
        $value = trim(Num::normalize($value));

        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
            return null;
        }

        [$hour, $minute] = array_map('intval', explode(':', $value));
        $date = now()->startOfMinute()->setTime($hour, $minute);

        return $date->isFuture() ? $date : $date->addDay();
    }

    /** The next «HH:MM» falling on $weekday (0 = Sunday, Carbon's own numbering). */
    public static function nextWeekly(string $value, int $weekday): ?Carbon
    {
        $date = self::nextDaily($value);

        if (! $date || $weekday < 0 || $weekday > 6) {
            return null;
        }

        while ($date->dayOfWeek !== $weekday) {
            $date->addDay();
        }

        return $date;
    }
}
