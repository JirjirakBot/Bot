<?php

namespace App\Filament\Store\Resources\Orders\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Support\AdminTabs;
use App\Support\StorePageStats;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    use HasJirjirakHeader;

    protected static string $resource = OrderResource::class;

    protected function headerTone(): string
    {
        return 'amber';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('orders', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'سفارش‌های مشتریان ربات شما؛ برای پیدا کردن یکی، کد پیگیری‌اش را جست‌وجو کنید.';
    }

    /** The slices a seller comes for, one tap each; every count is this shop's alone. */
    public function getTabs(): array
    {
        return AdminTabs::make('orders', Order::class, [
            'all' => ['همه', null],
            'sales' => ['فروش‌ها', fn (Builder $q) => $q->sales(), 'success'],
            'pending' => ['در انتظار پرداخت', fn (Builder $q) => $q->where('status', 'pending'), 'warning'],
            'failed' => ['ناموفق یا لغو', fn (Builder $q) => $q->whereIn('status', ['failed', 'canceled']), 'danger'],
        ], static::getResource()::shopKey());
    }
}
