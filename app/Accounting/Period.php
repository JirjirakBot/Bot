<?php

namespace App\Accounting;

use App\Support\Jalali;
use Illuminate\Support\Carbon;

/**
 * The stretch of time a financial figure is being asked about — as a JALALI period.
 *
 * ── Why the books close on Shamsi months and not on Gregorian ones ──────────────────────────
 *
 * Every shop this runs for is Iranian. Their server bills, their rent, their own accountant and the
 * month they mean when they say «ماه پیش» are all Shamsi. A report bounded by 1 August to 31 August
 * answers a question nobody asked: it starts ten days into مرداد and ends nine days into شهریور, so
 * a seller comparing it against the invoice their host sent them on 1 شهریور finds two numbers that
 * cannot be reconciled and no way to tell which is wrong. Every existing report in this codebase is
 * a rolling window instead («۷ روز اخیر», «۳۰ روز اخیر»), which sidesteps the question rather than
 * answering it — fine for a trend line, useless for closing a month.
 *
 * ── The half-open interval, stated once ─────────────────────────────────────────────────────
 *
 * `startsAt` is INCLUSIVE and `endsAt` is EXCLUSIVE — `>= startsAt AND < endsAt`. A period must
 * never lose a row and never share one with its neighbour, and the two obvious alternatives both
 * do: `<= endOfDay` drops anything stamped in the final second, and a `BETWEEN` over two inclusive
 * instants double-counts a midnight order into both months. Callers get `scope()` so this
 * decision is made in one place rather than re-derived at every query.
 *
 * The end of a month is not computed from a table of month lengths — it is the START of the next
 * one, which is how a leap اسفند (30 days rather than 29) comes out right without this class
 * knowing what a leap year is.
 *
 * ── Timezone ────────────────────────────────────────────────────────────────────────────────
 *
 * Jalali boundaries are calculated in Tehran and then moved into the application's timezone,
 * because that is the wall clock the database's `created_at` values were written against. Today
 * those are the same zone (`APP_TIMEZONE=Asia/Tehran`) and the conversion is a no-op; it is here so
 * that a deployment which sets UTC does not silently shift every period by three and a half hours.
 */
final class Period
{
    public const KIND_MONTH = 'month';

    public const KIND_QUARTER = 'quarter';

    public const KIND_YEAR = 'year';

    public const KIND_RANGE = 'range';

    /**
     * The Jalali years this class can represent — the range `Jalali::toGregorian()` accepts.
     *
     * Outside it there is no instant to compute, so `fromLabel()` refuses rather than building a
     * period that throws the moment anything asks for its bounds. That mattered: `label` reaches
     * this class from callback data a phone kept for a month and from a PUBLIC Livewire
     * property on Filament pages, and an out-of-range label was a stack trace.
     */
    public const MIN_YEAR = 1300;

    /**
     * 1499 rather than 1500, because a period's upper bound is the FIRST INSTANT OF THE NEXT one:
     * اسفند ۱۵۰۰ would have to compute 1501/01/01, which `Jalali::toGregorian()` refuses. Stopping a
     * year earlier keeps every period in the range fully representable, ends included.
     */
    public const MAX_YEAR = 1499;

    /** @var list<string> Jalali month names, 1-indexed via MONTHS[$m - 1]. */
    public const MONTHS = [
        'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند',
    ];

    private function __construct(
        /** Stable machine key — `1405-06`, `1405-Q2`, `1405`, or `range` for an ad-hoc window. */
        public readonly string $label,
        /** Persian display name — «شهریور ۱۴۰۵». */
        public readonly string $title,
        public readonly string $kind,
        public readonly Carbon $startsAt,
        /** EXCLUSIVE upper bound. See the class docblock. */
        public readonly Carbon $endsAt,
        public readonly ?int $year = null,
        public readonly ?int $month = null,
    ) {}

    /** The Jalali month we are in — the default period for every screen. */
    public static function currentMonth(): self
    {
        $now = Jalali::parts(Carbon::now(Jalali::TZ));

        return self::month($now['year'], $now['month']);
    }

    public static function month(int $year, int $month): self
    {
        [$year, $month] = self::normalise($year, $month);
        // The edges ABSORB: `month(1499, 12)->next()` is اسفند ۱۴۹۹ again rather than an exception,
        // and it stays on the last month rather than wrapping to the first one of the same year.
        // Stepping off the end of the representable range is a dead end, not an error worth
        // propagating into a screen.
        if ($year > self::MAX_YEAR) {
            [$year, $month] = [self::MAX_YEAR, 12];
        } elseif ($year < self::MIN_YEAR) {
            [$year, $month] = [self::MIN_YEAR, 1];
        }

        $start = self::instant($year, $month, 1);
        [$nextYear, $nextMonth] = self::normalise($year, $month + 1);

        return new self(
            label: sprintf('%04d-%02d', $year, $month),
            title: self::MONTHS[$month - 1].' '.Jalali::digits((string) $year),
            kind: self::KIND_MONTH,
            startsAt: $start,
            endsAt: self::instant($nextYear, $nextMonth, 1),
            year: $year,
            month: $month,
        );
    }

    /** A Jalali quarter, 1–4. Iranian fiscal quarters are «بهار / تابستان / پاییز / زمستان». */
    public static function quarter(int $year, int $quarter): self
    {
        $quarter = max(1, min(4, $quarter));
        // Absorbing at both ends, the same way month() is.
        if ($year > self::MAX_YEAR) {
            [$year, $quarter] = [self::MAX_YEAR, 4];
        } elseif ($year < self::MIN_YEAR) {
            [$year, $quarter] = [self::MIN_YEAR, 1];
        }
        $firstMonth = ($quarter - 1) * 3 + 1;
        [$nextYear, $nextMonth] = self::normalise($year, $firstMonth + 3);

        $names = ['بهار', 'تابستان', 'پاییز', 'زمستان'];

        return new self(
            label: sprintf('%04d-Q%d', $year, $quarter),
            title: $names[$quarter - 1].' '.Jalali::digits((string) $year),
            kind: self::KIND_QUARTER,
            startsAt: self::instant($year, $firstMonth, 1),
            endsAt: self::instant($nextYear, $nextMonth, 1),
            year: $year,
        );
    }

    public static function year(int $year): self
    {
        $year = max(self::MIN_YEAR, min(self::MAX_YEAR, $year));

        return new self(
            label: sprintf('%04d', $year),
            title: 'سال '.Jalali::digits((string) $year),
            kind: self::KIND_YEAR,
            startsAt: self::instant($year, 1, 1),
            endsAt: self::instant($year + 1, 1, 1),
            year: $year,
        );
    }

    /**
     * An ad-hoc window. `$to` is given INCLUSIVE — the day the operator means — and stored as the
     * exclusive instant after it, so a caller does not have to know about the half-open interval to
     * ask for «from the 3rd to the 9th» and get seven whole days.
     */
    public static function range(Carbon $from, Carbon $to, ?string $title = null): self
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay()->addDay();

        return new self(
            label: self::KIND_RANGE,
            title: $title ?? (Jalali::date($start).' تا '.Jalali::date($end->copy()->subDay())),
            kind: self::KIND_RANGE,
            startsAt: $start,
            endsAt: $end,
        );
    }

    /**
     * An ad-hoc window between two instants the caller already holds — `$from` inclusive, `$until`
     * EXCLUSIVE — taken exactly as given.
     *
     * `range()` rounds both ends to a midnight in whatever timezone the Carbon carries, which is
     * right for a day somebody typed and wrong for a bound that is already exact. A Jalali month's
     * start is Tehran midnight moved into the app timezone: under APP_TIMEZONE=UTC that is 20:30 the
     * evening before, and `range()` rounded it to the UTC midnight before THAT — twenty and a half
     * hours of the previous month inside «this month so far».
     */
    public static function between(Carbon $from, Carbon $until, ?string $title = null): self
    {
        $start = $from->copy();
        $end = $until->copy();

        return new self(
            label: self::KIND_RANGE,
            title: $title ?? (Jalali::date($start).' تا '.Jalali::date($end->copy()->subSecond())),
            kind: self::KIND_RANGE,
            startsAt: $start,
            endsAt: $end,
        );
    }

    /**
     * Rebuild a period from its label — how a callback like `acct:pnl:1405-06` survives the round
     * trip through Telegram without the screen having to carry state.
     *
     * Null for anything unparseable, so a hand-edited or stale callback degrades to «show the
     * default period» rather than throwing inside a handler.
     */
    public static function fromLabel(?string $label): ?self
    {
        $label = trim((string) $label);

        // Rejected rather than clamped: a label out of range is a stale or hand-edited callback, and
        // silently showing a DIFFERENT year would be a worse answer than falling back to the default
        // period the caller already handles.
        $inRange = fn (int $year): bool => $year >= self::MIN_YEAR && $year <= self::MAX_YEAR;

        if (preg_match('/^(\d{4})-(\d{2})$/', $label, $m)) {
            $month = (int) $m[2];

            return $month >= 1 && $month <= 12 && $inRange((int) $m[1]) ? self::month((int) $m[1], $month) : null;
        }
        if (preg_match('/^(\d{4})-Q([1-4])$/', $label, $m)) {
            return $inRange((int) $m[1]) ? self::quarter((int) $m[1], (int) $m[2]) : null;
        }
        if (preg_match('/^(\d{4})$/', $label, $m)) {
            return $inRange((int) $m[1]) ? self::year((int) $m[1]) : null;
        }

        return null;
    }

    /** The same kind of period, one step earlier — what every «compared to last month» line needs. */
    public function previous(): self
    {
        return match ($this->kind) {
            self::KIND_MONTH => self::month((int) $this->year, (int) $this->month - 1),
            self::KIND_QUARTER => self::fromLabel(sprintf('%04d-Q%d', ...self::shiftQuarter($this->label, -1))) ?? $this,
            self::KIND_YEAR => self::year((int) $this->year - 1),
            // A range has no natural predecessor length-wise except itself, shifted back by its own span.
            default => self::range(
                $this->startsAt->copy()->subDays($this->days()),
                $this->startsAt->copy()->subDay(),
            ),
        };
    }

    public function next(): self
    {
        return match ($this->kind) {
            self::KIND_MONTH => self::month((int) $this->year, (int) $this->month + 1),
            self::KIND_QUARTER => self::fromLabel(sprintf('%04d-Q%d', ...self::shiftQuarter($this->label, 1))) ?? $this,
            self::KIND_YEAR => self::year((int) $this->year + 1),
            default => self::range(
                $this->endsAt->copy(),
                $this->endsAt->copy()->addDays($this->days() - 1),
            ),
        };
    }

    /** True while this period is still running — a closed month is safe to freeze, a live one is not. */
    public function isCurrent(): bool
    {
        return $this->contains(Carbon::now());
    }

    public function isFuture(): bool
    {
        return $this->startsAt->isFuture();
    }

    public function contains(Carbon $at): bool
    {
        return $at->greaterThanOrEqualTo($this->startsAt) && $at->lessThan($this->endsAt);
    }

    public function days(): int
    {
        return (int) $this->startsAt->diffInDays($this->endsAt);
    }

    /** The last instant actually inside the period — for display only, never for a query. */
    public function lastMoment(): Carbon
    {
        return $this->endsAt->copy()->subSecond();
    }

    /**
     * Constrain a query to this period on the given column.
     *
     * Every accounting query goes through here so the half-open interval is decided once. The column
     * is passed in rather than assumed: a sale is asked of `orders.created_at`, a refund of
     * `orders.refunded_at` — different clocks.
     *
     * @template TQuery of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function scope(mixed $query, string $column): mixed
    {
        return $query->where($column, '>=', $this->startsAt)->where($column, '<', $this->endsAt);
    }

    /** «۱۴۰۵/۰۶/۰۱ تا ۱۴۰۵/۰۶/۳۱» — the period's own footer line. */
    public function rangeLabel(): string
    {
        return Jalali::date($this->startsAt).' تا '.Jalali::date($this->lastMoment());
    }

    /**
     * Month arithmetic that rolls over the year, so `month($y, 13)` and `month($y, 0)` are both
     * valid ways to ask for the neighbouring month and `previous()` needs no special case for فروردین.
     *
     * @return array{int, int}
     */
    private static function normalise(int $year, int $month): array
    {
        while ($month > 12) {
            $month -= 12;
            $year++;
        }
        while ($month < 1) {
            $month += 12;
            $year--;
        }

        return [$year, $month];
    }

    /** @return array{int, int} */
    private static function shiftQuarter(string $label, int $delta): array
    {
        preg_match('/^(\d{4})-Q([1-4])$/', $label, $m);
        $year = (int) $m[1];
        $quarter = (int) $m[2] + $delta;

        while ($quarter > 4) {
            $quarter -= 4;
            $year++;
        }
        while ($quarter < 1) {
            $quarter += 4;
            $year--;
        }

        return [$year, $quarter];
    }

    /**
     * Midnight, Tehran, on a Jalali date — moved into the application timezone.
     *
     * `Jalali::toGregorian()` refuses an impossible date by returning null (it was written for
     * unreadable bank timestamps). Here the components are ours and always valid, so a null would be
     * a bug in this class rather than bad input; falling back to «now» would hide it inside a
     * plausible-looking report, so it throws.
     */
    private static function instant(int $year, int $month, int $day): Carbon
    {
        $at = Jalali::toGregorian($year, $month, $day);

        if ($at === null) {
            throw new \LogicException("Not a Jalali date: {$year}/{$month}/{$day}");
        }

        return $at->setTimezone(config('app.timezone', Jalali::TZ));
    }
}
