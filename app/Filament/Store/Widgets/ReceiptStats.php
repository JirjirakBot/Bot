<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\Jalali;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * What happened to the card-to-card and USDT receipts filed in the window, and how long a customer
 * waits for a decision — how long customers wait for a decision.
 */
class ReceiptStats extends StatsOverviewWidget
{
    use ReadsShopAnalytics;

    protected static ?int $sort = 5;

    protected function getHeading(): ?string
    {
        return 'بررسی رسیدها (کارت‌به‌کارت و تتر)';
    }

    protected function getColumns(): int|array|null
    {
        return ['default' => 1, 'sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $period = $this->period();
        $r = $this->figure('receipts', $period, fn () => $this->analytics()->receipts($period));

        return [
            Stat::make('تأییدشده', self::fa($r['approved']))
                ->description(self::share($r['approved'], $r['filed']).' از '.self::fa($r['filed']).' رسید ثبت‌شده')
                ->icon('heroicon-o-check-circle')
                ->color('success'),
            Stat::make('ردشده', self::fa($r['rejected']))
                ->description(self::fa($r['pending']).' رسید از این بازه هنوز در انتظار است')
                ->icon('heroicon-o-x-mark')
                ->color($r['rejected'] > 0 ? 'danger' : 'gray'),
            Stat::make('میانگین زمان تأیید', self::duration($r['avg_seconds']))
                ->description('از رسیدن رسید به مدیر تا تأیید')
                ->icon('heroicon-o-clock'),
        ];
    }

    /** «۱ ساعت و ۲۰ دقیقه», «۴۵ دقیقه», «کمتر از یک دقیقه», or «—» with nothing approved. */
    private static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        if ($seconds < 60) {
            return 'کمتر از یک دقیقه';
        }

        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);
        $days = intdiv($hours, 24);

        return Jalali::digits(match (true) {
            $days > 0 => $days.' روز و '.($hours % 24).' ساعت',
            $hours > 0 => $hours.' ساعت و '.($minutes % 60).' دقیقه',
            default => $minutes.' دقیقه',
        });
    }
}
