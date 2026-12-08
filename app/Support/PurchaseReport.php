<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * «🧾 گزارش خرید» — one customer's orders between two dates, for the admin and for the customer.
 *
 * Both sides read the same rows, the ones «🧾 سوابق خرید» lists: every order with money on it, plus
 * trials, and nothing the customer cancelled themselves. Zero-amount bookkeeping (a family child, a
 * claimed gift) is not a purchase anybody made.
 *
 * «Total paid» is the sum over PURCHASES whose money actually moved (Order::PAID_STATES) — a pending
 * invoice is listed, because the customer did open it, but it is not money they paid. A wallet
 * top-up is listed too, and totalled on its own line, never inside «جمع خرید»: the balance it loaded
 * is spent on a purchase that is itself in this list, so adding both counted the same money twice —
 * a hybrid checkout (wallet + card for the rest) reported a 157٬500 service as 265٬000 paid.
 *
 * ── Dates are Tehran days ───────────────────────────────────────────────────────────────────
 *
 * A range is two whole Jalali days in the app timezone: «۱۴۰۵/۰۷/۰۱ تا ۱۴۰۵/۰۷/۰۱» is that one day,
 * midnight to midnight, the way an Iranian customer means it. Callback data carries each end as a
 * Gregorian `Ymd` in that same timezone, so the range survives the trip through a button unchanged.
 */
final class PurchaseReport
{
    /** How many orders the report shows per page before it offers the file. */
    public const PER_PAGE = 10;

    /** The file is capped too — a runaway range must not build a megabyte in a webhook. */
    public const FILE_LIMIT = 2000;

    /** The one-tap ranges, in the order they are offered. */
    public const PRESETS = [
        '7d' => '۷ روز اخیر',
        '30d' => '۳۰ روز اخیر',
        'month' => 'این ماه',
        'prev' => 'ماه قبل',
    ];

    public static function tz(): string
    {
        return (string) config('app.timezone', Jalali::TZ);
    }

    /**
     * A preset as [start of first day, end of last day], in the app timezone.
     *
     * «این ماه» and «ماه قبل» are JALALI months — مهر, not October — because that is the month the
     * customer lives in and the one every other date on the screen is written in.
     *
     * @return array{0:Carbon,1:Carbon}|null
     */
    public static function preset(string $key, ?Carbon $now = null): ?array
    {
        $now = ($now ?? Carbon::now())->copy()->setTimezone(self::tz());

        return match ($key) {
            '7d' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            '30d' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
            'month' => self::jalaliMonth($now, 0),
            'prev' => self::jalaliMonth($now, -1),
            default => null,
        };
    }

    /** @return array{0:Carbon,1:Carbon}|null */
    private static function jalaliMonth(Carbon $now, int $offset): ?array
    {
        ['year' => $year, 'month' => $month] = Jalali::parts($now);
        $month += $offset;
        if ($month < 1) {
            $month += 12;
            $year--;
        }
        $start = Jalali::toGregorian($year, $month, 1);
        $nextYear = $month === 12 ? $year + 1 : $year;
        $nextMonth = $month === 12 ? 1 : $month + 1;
        $next = Jalali::toGregorian($nextYear, $nextMonth, 1);
        if ($start === null || $next === null) {
            return null;
        }

        return [
            $start->copy()->setTimezone(self::tz())->startOfDay(),
            $next->copy()->setTimezone(self::tz())->subDay()->endOfDay(),
        ];
    }

    /**
     * A typed date — Jalali («۱۴۰۵/۰۷/۰۱», «1405-7-1») or, for whoever types one, Gregorian
     * («2026/09/23») — as the START of that day in the app timezone. Null if it is not a date.
     */
    public static function parseDay(string $input): ?Carbon
    {
        $normalised = str_replace(['-', '.', '\\'], '/', Num::normalize(trim($input)));
        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalised, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        if ($y >= 1900) {
            if (! checkdate($mo, $d, $y)) {
                return null;
            }

            return Carbon::create($y, $mo, $d, 0, 0, 0, self::tz());
        }

        return Jalali::toGregorian($y, $mo, $d)?->setTimezone(self::tz())->startOfDay();
    }

    /** A Jalali date N days from today, as a typing example for the prompt — «۱۴۰۵/۰۶/۰۱». */
    public static function example(int $days = 0): string
    {
        return Jalali::date(Carbon::now(self::tz())->addDays($days));
    }

    /** A day as the `Ymd` a callback carries. */
    public static function key(Carbon $day): string
    {
        return $day->copy()->setTimezone(self::tz())->format('Ymd');
    }

    /** A `Ymd` from a callback back to the start of that day, or null if it was tampered with. */
    public static function fromKey(string $key): ?Carbon
    {
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/', $key, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, self::tz());
    }

    /** The orders in the range, newest first. Tenant AND customer scoped — never one without the other. */
    public static function query(BotUser $user, Carbon $from, Carbon $to): Builder
    {
        return Order::where('tenant_id', $user->tenant_id)
            ->where('bot_user_id', $user->id)
            ->where(fn ($q) => $q->where('amount', '>', 0)->orWhere('meta->trial', true))
            ->whereNotIn('status', ['canceled'])
            ->whereBetween('created_at', [
                // Wall-clock in the app timezone, the way Eloquent stored created_at.
                $from->copy()->setTimezone(self::tz())->startOfDay()->format('Y-m-d H:i:s'),
                $to->copy()->setTimezone(self::tz())->endOfDay()->format('Y-m-d H:i:s'),
            ]);
    }

    /** @return array{count:int, paid:int, paid_count:int, topups:int} */
    public static function totals(BotUser $user, Carbon $from, Carbon $to): array
    {
        $paid = self::query($user, $from, $to)->whereIn('status', Order::PAID_STATES);
        $purchases = (clone $paid)->notWalletTopUp();

        return [
            'count' => self::query($user, $from, $to)->count(),
            'paid' => (int) (clone $purchases)->sum('amount'),
            'paid_count' => (clone $purchases)->count(),
            'topups' => (int) (clone $paid)->onlyWalletTopUp()->sum('amount'),
        ];
    }

    /** What an order was for, in the words the history screen uses. */
    public static function what(Order $o): string
    {
        return $o->plan?->name
            ?? (($o->meta['trial'] ?? false) ? 'تست رایگان'
                : (isset($o->meta['reseller_credit']) ? 'شارژ اعتبار نمایندگی' : (($o->meta['wallet_topup'] ?? false) ? 'شارژ کیف پول'
                    : (($o->meta['add_gb'] ?? false) ? 'افزایش حجم'
                        : (($o->meta['add_days'] ?? false) ? 'افزایش زمان' : 'سرویس')))));
    }

    /** «۱۴۰۵/۰۷/۰۱ تا ۱۴۰۵/۰۷/۳۰». */
    public static function rangeLabel(Carbon $from, Carbon $to): string
    {
        return Jalali::date($from).' تا '.Jalali::date($to);
    }

    /**
     * The report body: totals, then one page of orders.
     *
     * @return list<string>
     */
    public static function lines(BotUser $user, Carbon $from, Carbon $to, int $page): array
    {
        $totals = self::totals($user, $from, $to);
        $lines = [
            Ui::field('📅', 'بازه', self::rangeLabel($from, $to)),
            Ui::field('🧾', 'تعداد سفارش', Num::persian((string) $totals['count'])),
            Ui::field('💰', 'جمع خرید', Ui::toman($totals['paid']).' ('.Num::persian((string) $totals['paid_count']).' سفارش پرداخت‌شده)'),
        ];
        if ($totals['topups'] > 0) {
            // Beside the purchases, not inside them — see the class note.
            $lines[] = Ui::field('👛', 'شارژ کیف پول', Ui::toman($totals['topups']));
        }
        $lines[] = '';

        if ($totals['count'] === 0) {
            $lines[] = 'در این بازه خریدی ثبت نشده است.';

            return $lines;
        }

        foreach (self::page($user, $from, $to, $page) as $o) {
            $lines[] = '• '.Jalali::date($o->created_at).' · '.e(Ui::label(self::what($o), 30));
            $lines[] = '   '.Ui::toman((int) $o->amount).' · '.Ui::orderStatus((string) $o->status).' · 🏷 '.e((string) $o->tracking_number);
        }

        return $lines;
    }

    /** @return Collection<int, Order> */
    public static function page(BotUser $user, Carbon $from, Carbon $to, int $page, int $perPage = self::PER_PAGE): Collection
    {
        return self::query($user, $from, $to)->with('plan')->latest('created_at')->latest('id')
            ->offset(max(0, $page) * $perPage)->limit($perPage)->get();
    }

    /** Why a range that ends before it starts is refused — the one sentence, for the bot's re-ask and the mini app. */
    public static function orderRefusal(Carbon $from, Carbon $to): ?string
    {
        return $to->lt($from) ? 'تاریخ پایان نمی‌تواند پیش از تاریخ شروع باشد.' : null;
    }

    /** The whole range as a CSV, BOM first so Excel reads the Persian columns. */
    public static function csv(BotUser $user, Carbon $from, Carbon $to): string
    {
        $rows = self::query($user, $from, $to)->with('plan')->latest('created_at')->latest('id')
            ->limit(self::FILE_LIMIT)->get()
            ->map(fn (Order $o) => [
                Jalali::dateTime($o->created_at),
                (string) $o->tracking_number,
                self::what($o),
                (int) $o->amount,
                Ui::orderStatus((string) $o->status),
            ]);

        return "\xEF\xBB\xBF".CsvExporter::build(['تاریخ', 'کد پیگیری', 'شرح', 'مبلغ (تومان)', 'وضعیت'], $rows);
    }
}
