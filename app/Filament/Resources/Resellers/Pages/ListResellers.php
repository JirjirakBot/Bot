<?php

namespace App\Filament\Resources\Resellers\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Resellers\ResellerResource;
use App\Models\Reseller;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListResellers extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'pink';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('resellers');
    }

    protected static string $resource = ResellerResource::class;

    public function getSubheading(): ?string
    {
        return 'نماینده‌های فروشگاه‌ها، با اعتبار و تخفیف هر کدام.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('resellers', Reseller::class, [
            'all' => ['همه', null],
            'pending' => ['منتظر تأیید', fn (Builder $q) => $q->where('status', 'pending'), 'warning'],
            'active' => ['فعال', fn (Builder $q) => $q->where('status', 'active'), 'success'],
            'suspended' => ['تعلیق‌شده', fn (Builder $q) => $q->where('status', 'suspended'), 'gray'],
        ]);
    }
}
