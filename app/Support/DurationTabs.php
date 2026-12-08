<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * One duration at a time, as tabs above a plan list — «✅ ۳۰ روز | ۶۰ روز».
 *
 * A seller asked for it from another shop's bot. A category that sells five volumes in three
 * durations was fifteen buttons in one column, every duration interleaved, and the customer
 * scrolling to compare a 30-day plan with a 30-day plan had to read past the 60- and 90-day ones
 * between them. Tabs show only the plans of one length, and switching is a tap in place.
 *
 * ── Here, and not in BuyScreen ──────────────────────────────────────────────────────────
 *
 * The plan list has two renderings: the inline keyboard, and the bottom keyboard when a shop runs
 * the full reply menu (Kernel\ReplyNav). The tabs first shipped in BuyScreen alone, so a shop on the
 * bottom menu got the old fifteen-row column with every duration mixed in. Which plans a tab holds,
 * which tab opens first and what a tab is called are decided HERE, once, and each keyboard only
 * draws the answer.
 *
 * ── Derived, not configured ─────────────────────────────────────────────────────────────
 *
 * The other bot makes the admin define «زیرشاخه‌های زمانی» by hand. Every plan here already
 * carries `duration_days`, so the tabs come from the plans themselves: nothing to set up, and
 * nothing to keep in step when a plan is added or its duration changed.
 *
 * With a single duration there is nothing to choose between, so there are no tabs and the list is
 * exactly what it was. A duration nobody asked for, or one no plan has any more — a stale button
 * from yesterday's message, a plan whose length was edited — falls back to the shortest rather than
 * to an empty list, because an old tab still has to lead somewhere a customer can buy from.
 */
final class DurationTabs
{
    /** Three to a row: a fourth crowds the tab text past what a phone shows without wrapping. */
    public const PER_ROW = 3;

    /**
     * Where the tab keys of hour-long plans start.
     *
     * A tab's key rides in callback data («buyptab:3:5:30») and has always been a number of DAYS, which
     * old messages on customers' phones still carry. A plan with sub-day hours has no such number, so
     * its key is this base plus its whole length in hours — still a plain integer, still matched by
     * every `\d+` route, and far above any day count a plan can have (Plan::MAX_DAYS).
     */
    public const HOUR_TAB = 100000;

    /** The tab a plan belongs in: its days for a whole-day plan, HOUR_TAB + hours otherwise. */
    public static function key(Plan $plan): int
    {
        return $plan->isWholeDays() ? (int) $plan->duration_days : self::HOUR_TAB + $plan->durationHours();
    }

    /** A tab key's length in hours, so tabs sort by how long they actually are. */
    private static function hours(int $key): int
    {
        return $key >= self::HOUR_TAB ? $key - self::HOUR_TAB : $key * 24;
    }

    /**
     * @param  Collection<int, Plan>  $plans
     * @return array{0: Collection, 1: list<int>, 2: ?int} the plans to draw, the tab durations (empty
     *                                                     when there is nothing to choose), the one selected
     */
    public static function split(Collection $plans, ?int $days): array
    {
        $durations = $plans->map(fn ($p): int => self::key($p))->unique()
            ->sortBy(fn (int $key): int => self::hours($key))->values();

        if ($durations->count() <= 1) {
            return [$plans, [], null];
        }

        $selected = ($days !== null && $durations->contains($days)) ? $days : (int) $durations->first();

        return [
            $plans->filter(fn ($p): bool => self::key($p) === $selected)->values(),
            $durations->all(),
            $selected,
        ];
    }

    /** «✅ ۳۰ روز» for the open tab, «۱۲ ساعت» for an hourly one, «بدون انقضا» for a plan that never expires. */
    public static function label(int $days, bool $selected): string
    {
        if ($days >= self::HOUR_TAB) {
            return ($selected ? '✅ ' : '').Plan::durationPhrase(self::hours($days));
        }

        return ($selected ? '✅ ' : '').($days > 0 ? Num::persian((string) $days).' روز' : 'بدون انقضا');
    }
}
