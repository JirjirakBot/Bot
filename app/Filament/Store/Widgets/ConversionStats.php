<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Trial → paid, first purchase among newcomers, and the invoices nobody paid. */
class ConversionStats extends StatsOverviewWidget
{
    use ReadsShopAnalytics;

    protected static ?int $sort = 12;

    protected function getHeading(): ?string
    {
        return 'تبدیل و فاکتورهای رهاشده';
    }

    protected function getColumns(): int|array|null
    {
        return ['default' => 1, 'sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $period = $this->period();
        $trial = $this->figure('trial', $period, fn () => $this->analytics()->trialConversion($period));
        $funnel = $this->figure('funnel', $period, fn () => $this->analytics()->funnel($period));
        $abandoned = $this->figure('abandoned', $period, fn () => $this->analytics()->abandoned($period));

        return [
            Stat::make('تبدیل تست به خرید', self::share($trial['converted'], $trial['trials']))
                ->description(self::fa($trial['converted']).' خرید از '.self::fa($trial['trials']).' تست در این بازه')
                ->icon('heroicon-o-beaker'),
            Stat::make('خرید اول اعضای جدید', self::share($funnel['purchased'], $funnel['started']))
                ->description(self::fa($funnel['purchased']).' نفر از '.self::fa($funnel['started']).' عضو جدید خرید کردند')
                ->icon('heroicon-o-sparkles'),
            Stat::make('فاکتور رهاشده', self::fa($abandoned['count']))
                ->description('پرداخت‌نشده؛ بدون رسیدِ در انتظار و قدیمی‌تر از یک ساعت')
                ->icon('heroicon-o-shopping-cart')
                ->color($abandoned['count'] > 0 ? 'warning' : 'gray'),
            Stat::make('ارزش فاکتورهای رهاشده (تومان)', self::fa($abandoned['value']))
                ->description('فروشی که تا مرحلهٔ پرداخت آمد و انجام نشد')
                ->icon('heroicon-o-currency-dollar')
                ->color($abandoned['value'] > 0 ? 'warning' : 'gray'),
        ];
    }
}
