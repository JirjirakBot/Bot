<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\ShopAnalytics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Services as they stand right now — the date filter does not apply, and the heading says so.
 *
 * Status colours carry an icon and a label each, so «رو‌به‌انقضا» never depends on telling amber
 * from red.
 */
class ServicesStats extends StatsOverviewWidget
{
    use ReadsShopAnalytics;

    protected static ?int $sort = 4;

    protected function getHeading(): ?string
    {
        return 'وضعیت سرویس‌ها (همین حالا)';
    }

    protected function getColumns(): int|array|null
    {
        return ['default' => 1, 'sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $s = $this->figure('services', null, fn () => $this->analytics()->services());

        return [
            Stat::make('سرویس فعال', self::fa($s['active']))
                ->description(self::share($s['active'], $s['total']).' از '.self::fa($s['total']).' سرویس')
                ->icon('heroicon-o-signal')
                ->color('success'),
            Stat::make('رو‌به‌انقضا', self::fa($s['expiring']))
                ->description('فعال، با پایان اعتبار در '.self::fa(ShopAnalytics::EXPIRING_DAYS).' روز آینده')
                ->icon('heroicon-o-exclamation-triangle')
                ->color($s['expiring'] > 0 ? 'warning' : 'gray'),
            Stat::make('منقضی‌شده', self::fa($s['expired']))
                ->description('فرصت تمدید یا بازگرداندن مشتری')
                ->icon('heroicon-o-x-circle')
                ->color($s['expired'] > 0 ? 'danger' : 'gray'),
            Stat::make('محدود / غیرفعال', self::fa($s['limited'] + $s['disabled']))
                ->description(self::fa($s['limited']).' حجم تمام‌شده · '.self::fa($s['disabled']).' غیرفعال')
                ->icon('heroicon-o-no-symbol')
                ->color('gray'),
        ];
    }
}
