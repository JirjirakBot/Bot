<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\Jalali;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The window's key figures, each beside what the window before it did.
 *
 * «Before it» is the same number of whole days immediately preceding — a 30-day range is compared
 * with the 30 days before it, «امروز» with yesterday. A running window (today, or anything ending
 * today) is therefore compared with a COMPLETE one, which flatters the previous period until the day
 * is over; the description says «نسبت به بازهٔ قبل» rather than pretending to a like-for-like.
 *
 * Definitions are ShopAnalytics::kpis(); nothing is computed here but the deltas.
 */
class AnalyticsKpis extends StatsOverviewWidget
{
    use ReadsShopAnalytics;

    protected static ?int $sort = 2;

    protected function getHeading(): ?string
    {
        return 'شاخص‌های کلیدی';
    }

    protected function getDescription(): ?string
    {
        $period = $this->period();

        return $period->rangeLabel().' · مقایسه با '.Jalali::digits((string) $period->days()).' روز قبل از آن';
    }

    protected function getColumns(): int|array|null
    {
        return ['default' => 1, 'sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $period = $this->period();
        $previous = $period->previous();

        $now = $this->figure('kpis', $period, fn () => $this->analytics()->kpis($period));
        $before = $this->figure('kpis', $previous, fn () => $this->analytics()->kpis($previous));
        $daily = $this->figure('daily', $period, fn () => $this->analytics()->daily($period));
        $pending = $this->figure('pending-receipts', null, fn () => $this->analytics()->pendingReceipts());

        // Sparklines only where there is more than one day to draw.
        $spark = fn (string $field): ?array => count($daily) > 1 ? array_column($daily, $field) : null;

        return [
            $this->delta(Stat::make('درآمد (تومان)', self::fa($now['revenue'])), $now['revenue'], $before['revenue'])
                ->icon('heroicon-o-banknotes')
                ->chart($spark('revenue')),
            $this->delta(Stat::make('سفارش‌ها', self::fa($now['orders'])), $now['orders'], $before['orders'])
                ->icon('heroicon-o-shopping-bag')
                ->chart($spark('orders')),
            $this->delta(Stat::make('میانگین هر سفارش (تومان)', self::fa($now['aov'])), $now['aov'], $before['aov'])
                ->icon('heroicon-o-calculator'),
            $this->delta(Stat::make('مشتریان جدید', self::fa($now['new_customers'])), $now['new_customers'], $before['new_customers'])
                ->icon('heroicon-o-user-plus')
                ->chart($spark('users')),
            $this->delta(Stat::make('مشتریان خریدار', self::fa($now['paying_customers'])), $now['paying_customers'], $before['paying_customers'])
                ->icon('heroicon-o-user-group'),
            $this->points(
                Stat::make('نرخ تمدید', Jalali::digits(number_format($now['renewal_rate'], 1)).'٪'),
                $now['renewal_rate'],
                $before['renewal_rate'],
                self::fa($now['renewals']).' تمدید از '.self::fa($now['orders']).' فروش',
            )->icon('heroicon-o-arrow-path'),
            // More refunded is worse, so the colours run the other way.
            $this->delta(Stat::make('مبلغ بازگشتی (تومان)', self::fa($now['refunds'])), $now['refunds'], $before['refunds'], invert: true)
                ->icon('heroicon-o-receipt-refund'),
            $this->delta(
                Stat::make('رسید در انتظار بررسی', self::fa($pending)),
                $now['receipts'],
                $before['receipts'],
                prefix: self::fa($now['receipts']).' رسید در این بازه',
            )
                ->icon('heroicon-o-clock')
                ->color($pending > 0 ? 'warning' : 'gray'),
        ];
    }

    /** A percentage change with its arrow and colour; «—» when there is nothing to compare with. */
    private function delta(Stat $stat, int|float $now, int|float $before, bool $invert = false, ?string $prefix = null): Stat
    {
        $lead = $prefix !== null ? $prefix.' · ' : '';

        if ($before <= 0) {
            return $stat->description($lead.($now > 0 ? 'در بازهٔ قبل صفر بود' : 'بدون تغییر'))->color('gray');
        }

        $pct = ($now - $before) / $before * 100;
        $up = $pct >= 0;
        $good = $invert ? ! $up : $up;

        return $stat
            ->description($lead.Jalali::digits(($up ? '+' : '−').number_format(abs($pct), 1)).'٪ نسبت به بازهٔ قبل')
            ->descriptionIcon($up ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color(abs($pct) < 0.05 ? 'gray' : ($good ? 'success' : 'danger'));
    }

    /** A change in a RATE, in percentage points — «+۳٫۲ واحد», not a percent of a percent. */
    private function points(Stat $stat, float $now, float $before, string $lead): Stat
    {
        $diff = $now - $before;

        return $stat
            ->description($lead.' · '.Jalali::digits(($diff >= 0 ? '+' : '−').number_format(abs($diff), 1)).' واحد')
            ->descriptionIcon($diff >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color(abs($diff) < 0.05 ? 'gray' : ($diff > 0 ? 'success' : 'danger'));
    }
}
