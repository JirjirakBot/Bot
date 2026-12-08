<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\BotUser;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListCustomers extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'primary';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('customers');
    }

    protected static string $resource = CustomerResource::class;

    public function getSubheading(): ?string
    {
        return 'مشتری‌های ربات فروشگاه و ربات‌های نمایندگان، با موجودی کیف پول هر کدام.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('customers', BotUser::class, [
            'all' => ['همه', null],
            'customers' => ['مشتری', fn (Builder $q) => $q->where('role', 'customer'), 'primary'],
            'resellers' => ['نماینده', fn (Builder $q) => $q->where('role', 'reseller'), 'info'],
            'banned' => ['مسدود', fn (Builder $q) => $q->where('is_banned', true), 'danger'],
        ]);
    }
}
