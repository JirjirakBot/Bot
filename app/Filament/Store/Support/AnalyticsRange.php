<?php

namespace App\Filament\Store\Support;

use App\Accounting\Period;
use App\Support\Jalali;
use Illuminate\Support\Carbon;

/**
 * The store dashboard's date filter, turned into the `Period` every figure is asked for.
 *
 * Whole days in the app timezone, half-open at the end — `Period::range()` decides that once, the
 * same way the profit-and-loss page does, so «امروز» here and «امروز» in the bot's accounting
 * screens end at the same midnight. The rolling presets include today: «۷ روز اخیر» is today and
 * the six days before it.
 *
 * A custom range is typed as two Jalali dates, because that is the calendar a seller's books are
 * kept in and a Gregorian picker asks them to convert in their head. Anything unreadable falls back
 * to the default window rather than throwing inside a widget render.
 */
final class AnalyticsRange
{
    public const DEFAULT = '30d';

    /** Longer than this is a report, not a dashboard — and a JSON-walking breakdown over it is slow. */
    public const MAX_DAYS = 366;

    /** @var array<string, string> */
    public const PRESETS = [
        'today' => 'امروز',
        '7d' => '۷ روز اخیر',
        '30d' => '۳۰ روز اخیر',
        '90d' => '۹۰ روز اخیر',
        'custom' => 'بازهٔ دلخواه',
    ];

    /** @param  array<string, mixed>|null  $filters  the dashboard's `filters` state */
    public static function fromFilters(?array $filters): Period
    {
        $preset = self::text($filters['range'] ?? self::DEFAULT);

        if ($preset === 'custom') {
            return self::custom(self::text($filters['from'] ?? ''), self::text($filters['until'] ?? ''))
                ?? self::preset(self::DEFAULT);
        }

        return self::preset(array_key_exists($preset, self::PRESETS) ? $preset : self::DEFAULT);
    }

    public static function preset(string $key): Period
    {
        $today = now()->startOfDay();
        $days = match ($key) {
            'today' => 1,
            '7d' => 7,
            '90d' => 90,
            default => 30,
        };

        return Period::range($today->copy()->subDays($days - 1), $today, self::PRESETS[$key] ?? null);
    }

    /** Two typed Jalali dates, inclusive at both ends; null when either cannot be read. */
    public static function custom(string $from, string $until): ?Period
    {
        $start = self::day($from);
        $end = self::day($until);

        if ($start === null || $end === null) {
            return null;
        }
        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }
        if ($start->diffInDays($end) >= self::MAX_DAYS) {
            $start = $end->copy()->subDays(self::MAX_DAYS - 1);
        }

        return Period::range($start, $end);
    }

    /**
     * A filter value as text. The filters are Livewire state the browser can set to anything, and
     * casting an array to string is a warning — which the framework turns into an exception that
     * takes down every widget on the page.
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A Jalali date to the start of that day in the APP timezone.
     *
     * Jalali::parseDate() answers in Tehran; rebuilding the instant from its calendar date keeps a
     * deployment whose APP_TIMEZONE differs from cutting the day at someone else's midnight.
     */
    private static function day(string $input): ?Carbon
    {
        $parsed = trim($input) === '' ? null : Jalali::parseDate($input);

        return $parsed ? Carbon::parse($parsed->format('Y-m-d'), config('app.timezone'))->startOfDay() : null;
    }
}
