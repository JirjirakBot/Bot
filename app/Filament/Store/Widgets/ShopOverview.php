<?php

namespace App\Filament\Store\Widgets;

use App\Bot\Kernel\Guards;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\TenantAdmin;
use App\Support\AdminPanelScope;
use App\Support\Jalali;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ShopOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    /**
     * «فروش امروز» with its amount is the stats/finance sections' — the rule every other widget keeps
     * (ReadsShopAnalytics). The dashboard draws its own widget list today, so this one is not shown;
     * the guard is for the day it is.
     */
    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof TenantAdmin && $user->tenant !== null
            && app(Guards::class)->hasAnyScope($user->tenant, (int) $user->telegram_id, ['stats', 'finance'])
            && ! AdminPanelScope::restricted($user->tenant, (int) $user->telegram_id);
    }

    protected function getHeading(): ?string
    {
        return 'خلاصه فروشگاه';
    }

    protected function getStats(): array
    {
        $user = Filament::auth()->user();
        $tenantId = $user instanceof TenantAdmin ? (int) $user->tenant_id : 0;

        $customers = BotUser::where('tenant_id', $tenantId)->count();
        $active = Account::where('tenant_id', $tenantId)->where('status', 'active')->count();

        $sales = Order::where('tenant_id', $tenantId)->sales();
        $today = (clone $sales)->whereDate('created_at', today());

        return [
            Stat::make('مشتریان', Jalali::digits(number_format($customers)))
                ->description('کاربران ربات شما')
                ->icon('heroicon-o-users'),
            Stat::make('سرویس فعال', Jalali::digits(number_format($active)))
                ->description('اکانت‌هایی که هم‌اکنون کار می‌کنند')
                ->icon('heroicon-o-signal')
                ->color('success'),
            Stat::make('فروش امروز', Jalali::digits(number_format((int) $today->count())).' سفارش')
                ->description(Jalali::digits(number_format((int) $today->sum('amount'))).' تومان')
                ->icon('heroicon-o-shopping-bag')
                ->color('primary'),
        ];
    }
}
