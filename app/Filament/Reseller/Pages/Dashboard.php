<?php

namespace App\Filament\Reseller\Pages;

use App\Filament\Reseller\Resources\Customers\CustomerResource;
use App\Filament\Reseller\Resources\Transactions\TransactionResource;
use App\Filament\Reseller\Widgets\ResellerOverview;
use App\Filament\Reseller\Widgets\ResellerPeriodStats;
use App\Filament\Reseller\Widgets\ResellerSalesChart;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'داشبورد';

    public function getTitle(): string|Htmlable
    {
        $name = Filament::auth()->user()?->getFilamentName();

        return $name ? 'سلام، '.$name : 'داشبورد فروش';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'فروش، اعتبار و وضعیت مشتریان شما در یک نگاه · '.Jalali::date(now());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('transactions')
                ->label('گردش اعتبار')
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->url(TransactionResource::getUrl('index')),
            Action::make('customers')
                ->label('مشاهده مشتریان')
                ->icon('heroicon-o-users')
                ->url(CustomerResource::getUrl('index')),
        ];
    }

    public function getWidgets(): array
    {
        return [
            ResellerOverview::class,
            ResellerSalesChart::class,
            ResellerPeriodStats::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['md' => 2, 'xl' => 2];
    }
}
