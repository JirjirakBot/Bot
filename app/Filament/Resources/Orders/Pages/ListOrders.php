<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'amber';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('orders');
    }

    protected static string $resource = OrderResource::class;

    public function getSubheading(): ?string
    {
        return 'سفارش‌ها؛ برای پیدا کردن یک سفارش، کد پیگیری‌اش را جست‌وجو کنید.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('orders', Order::class, [
            'all' => ['همه', null],
            'sales' => ['فروش‌ها', fn (Builder $q) => $q->sales(), 'success'],
            'pending' => ['در انتظار پرداخت', fn (Builder $q) => $q->where('status', 'pending'), 'warning'],
            'failed' => ['ناموفق یا لغو', fn (Builder $q) => $q->whereIn('status', ['failed', 'canceled']), 'danger'],
            'refunded' => ['بازگشت وجه', fn (Builder $q) => $q->where('status', 'refunded'), 'gray'],
        ]);
    }
}
