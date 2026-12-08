<?php

namespace App\Filament\Store\Resources\Customers\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Customers\CustomerResource;
use App\Models\BotUser;
use App\Support\AdminTabs;
use App\Support\StorePageStats;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListCustomers extends ListRecords
{
    use HasJirjirakHeader;

    protected static string $resource = CustomerResource::class;

    protected function headerTone(): string
    {
        return 'primary';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('customers', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'کاربران ربات شما، با موجودی کیف پول هر کدام.';
    }

    /** The slices a seller comes for, one tap each; every count is this shop's alone. */
    public function getTabs(): array
    {
        return AdminTabs::make('customers', BotUser::class, [
            'all' => ['همه', null],
            'customers' => ['مشتری', fn (Builder $q) => $q->where('role', 'customer'), 'primary'],
            'resellers' => ['نماینده', fn (Builder $q) => $q->where('role', 'reseller'), 'info'],
            'banned' => ['مسدود', fn (Builder $q) => $q->where('is_banned', true), 'danger'],
        ], static::getResource()::shopKey());
    }
}
