<?php

namespace App\Filament\Reseller\Widgets;

use App\Accounting\Period;
use App\Models\Reseller;
use App\Support\Jalali;
use App\Support\ShopAnalytics;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * A reseller's own last 30 days against the 30 before — the compact version of the store
 * dashboard's key figures, from the same ShopAnalytics definitions.
 *
 * Read across every bot the reseller runs (`Reseller::botIds()`), and only those: a reseller with no
 * bot of their own reads tenant 0, which is an empty widget rather than their parent's shop.
 */
class ResellerPeriodStats extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    /** Cached figures; no need to re-render every five seconds. */
    protected ?string $pollingInterval = null;

    protected function getHeading(): ?string
    {
        return '۳۰ روز اخیر';
    }

    protected function getDescription(): ?string
    {
        return 'فروش ربات‌های شما در ۳۰ روز اخیر، در مقایسه با ۳۰ روز قبل از آن';
    }

    protected function getStats(): array
    {
        $reseller = Filament::auth()->user();
        $analytics = ShopAnalytics::forTenants($reseller instanceof Reseller ? $reseller->botIds() : []);

        $today = now()->startOfDay();
        $period = Period::range($today->copy()->subDays(29), $today);
        $previous = $period->previous();

        $now = $analytics->remember('kpis', $period, fn () => $analytics->kpis($period));
        $before = $analytics->remember('kpis', $previous, fn () => $analytics->kpis($previous));

        $fa = fn (int $n): string => Jalali::digits(number_format($n));

        return [
            $this->compare(Stat::make('درآمد (تومان)', $fa($now['revenue'])), $now['revenue'], $before['revenue'])
                ->icon('heroicon-o-banknotes'),
            $this->compare(Stat::make('فروش', $fa($now['orders'])), $now['orders'], $before['orders'])
                ->icon('heroicon-o-shopping-bag'),
            $this->compare(Stat::make('میانگین هر سفارش (تومان)', $fa($now['aov'])), $now['aov'], $before['aov'])
                ->icon('heroicon-o-calculator'),
            $this->compare(Stat::make('مشتریان جدید', $fa($now['new_customers'])), $now['new_customers'], $before['new_customers'])
                ->icon('heroicon-o-user-plus'),
        ];
    }

    private function compare(Stat $stat, int $now, int $before): Stat
    {
        if ($before <= 0) {
            return $stat->description($now > 0 ? 'در ۳۰ روز قبل صفر بود' : 'بدون تغییر')->color('gray');
        }

        $pct = ($now - $before) / $before * 100;

        return $stat
            ->description(Jalali::digits(($pct >= 0 ? '+' : '−').number_format(abs($pct), 1)).'٪ نسبت به ۳۰ روز قبل')
            ->descriptionIcon($pct >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color($pct >= 0 ? 'success' : 'danger');
    }
}
