<?php

namespace App\Filament\Reseller\Widgets;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Support\Jalali;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ResellerOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getHeading(): ?string
    {
        return 'خلاصه عملکرد';
    }

    protected function getDescription(): ?string
    {
        return 'وضعیت اعتبار و فروش شما تا همین لحظه';
    }

    protected function getStats(): array
    {
        /** @var Reseller $r */
        $r = Filament::auth()->user();

        $credit = (int) $r->credit;
        $customers = $sales = $revenue = 0;
        $botIds = $r->botIds();   // every bot they run
        if ($botIds !== []) {
            $customers = BotUser::whereIn('tenant_id', $botIds)->count();
            $paid = Order::whereIn('tenant_id', $botIds)->sales();
            $sales = (clone $paid)->count();
            $revenue = (int) $paid->sum('amount');
        }

        return [
            Stat::make('اعتبار قابل استفاده', Jalali::digits(number_format($credit)).' تومان')
                ->description($r->tierLabel())
                ->icon('heroicon-o-wallet')
                ->color($credit < 0 ? 'danger' : 'success'),
            Stat::make('مشتریان', Jalali::digits(number_format($customers)))
                ->description($botIds !== [] ? 'کاربران ربات‌های شما' : 'هنوز ربات اختصاصی ندارید')
                ->icon('heroicon-o-users'),
            Stat::make('فروش موفق', Jalali::digits(number_format($sales)).' سفارش')
                ->description(Jalali::digits(number_format($revenue)).' تومان درآمد ناخالص')
                ->icon('heroicon-o-shopping-bag')
                ->color('primary'),
        ];
    }
}
