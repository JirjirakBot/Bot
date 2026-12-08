<?php

namespace App\Support;

use DateTimeInterface;
use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Carbon;

/**
 * Jalali (Shamsi) date/time formatting in the Tehran timezone, with Persian digits.
 * Backed by the Verta package (hekmatinasser/verta).
 *
 * Jalali::date($dt)     → «۱۴۰۴/۰۵/۰۱»
 * Jalali::dateTime($dt) → «۱۴۰۴/۰۵/۰۱ - ۱۴:۳۰»
 */
class Jalali
{
    public const TZ = 'Asia/Tehran';

    public static function date(mixed $dt, string $fallback = '—'): string
    {
        return self::render($dt, false) ?? $fallback;
    }

    public static function dateTime(mixed $dt, string $fallback = '—'): string
    {
        return self::render($dt, true) ?? $fallback;
    }

    /**
     * A Jalali date back to a real instant, or null if the components are not a valid date.
     *
     * Returns null rather than throwing or guessing, because an unreadable typed date must
     * degrade to "we don't know when" — never to a wrong instant.
     */
    public static function toGregorian(int $year, int $month, int $day, int $hour = 0, int $minute = 0): ?Carbon
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31 || $year < 1300 || $year > 1500) {
            return null;
        }

        try {
            // createJalali(), NOT create(): create() keeps the components as given, so it produced a
            // Carbon holding "1405-05-08" — a year MySQL rejects outright. sqlite stores it happily,
            // which is why the test suite passed and only the live database caught it.
            $carbon = Verta::createJalali($year, $month, $day, $hour, $minute, 0, self::TZ)->toCarbon();

            // Belt and braces: a Jalali year that failed to convert lands far outside any plausible
            // range, and a bogus instant on a deposit notification is worse than no instant at all.
            if ($carbon->year < 1900 || $carbon->year > 2200) {
                return null;
            }

            // Round-trip, because the day guard above cannot know how long a Jalali month is: only
            // فروردین–شهریور have 31 days, and اسفند has 29 in a common year.
            //
            // Insurance, not a fix for anything observed: Verta throws InvalidUnitException on
            // «۱۴۰۵/۰۸/۳۱» and on «۱۴۰۴/۱۲/۳۰», and the catch below already turns that into the null
            // this method promises. What the round-trip buys is independence from that behaviour — a
            // Verta release that decided to ROLL an impossible day over instead of refusing it would
            // otherwise turn a typo'd date into a real instant on a day nobody wrote. Two lines to stop
            // depending on a library's choice of error strategy for a value typed by a person.
            $back = self::parts($carbon);

            return ($back['year'] === $year && $back['month'] === $month && $back['day'] === $day)
                ? $carbon
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The current Jalali year — needed to complete bank timestamps that omit it («04/31»). */
    public static function currentYear(): int
    {
        return (int) Verta::instance(Carbon::now(self::TZ))->year;
    }

    /**
     * Which Jalali year, month and day an instant falls on, in Tehran.
     *
     * The inverse of `toGregorian()`, and the reason accounting periods can be built without Verta
     * leaking out of this class: `Accounting\Period` needs «what Shamsi month is it now» to open on
     * the current one, and every other way of getting that answer means a second date library in a
     * second file, disagreeing about where a month ends at midnight.
     *
     * @return array{year:int, month:int, day:int}
     */
    public static function parts(mixed $dt = null): array
    {
        $carbon = $dt instanceof DateTimeInterface ? Carbon::instance($dt) : ($dt === null ? Carbon::now() : Carbon::parse($dt));
        $verta = Verta::instance($carbon->copy()->setTimezone(self::TZ));

        return [
            'year' => (int) $verta->year,
            'month' => (int) $verta->month,
            'day' => (int) $verta->day,
        ];
    }

    /**
     * A Jalali date somebody TYPED — «۱۴۰۵/۰۶/۱۲», «1405-6-12» — back to an instant.
     *
     * Persian digits and either separator, because an admin typing a date on a phone keyboard will
     * produce whichever their keyboard gives them, and refusing one of the two spellings makes the
     * feature feel broken rather than strict. Null for anything that is not a date, so the caller
     * re-asks instead of filing an expense under a month nobody meant.
     */
    public static function parseDate(string $input): ?Carbon
    {
        $normalised = str_replace(['-', '.', '\\'], '/', Num::normalize(trim($input)));

        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalised, $m)) {
            return null;
        }

        return self::toGregorian((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    private static function render(mixed $dt, bool $withTime): ?string
    {
        if ($dt === null || $dt === '') {
            return null;
        }
        try {
            $c = $dt instanceof DateTimeInterface ? Carbon::instance($dt) : Carbon::parse($dt);
        } catch (\Throwable) {
            return null;
        }

        $v = Verta::instance($c->copy()->setTimezone(self::TZ));

        return self::digits($v->format($withTime ? 'Y/m/d - H:i' : 'Y/m/d'));
    }

    /** Latin digits → Persian digits. */
    public static function digits(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
