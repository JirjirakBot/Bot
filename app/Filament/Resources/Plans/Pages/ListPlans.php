<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPlans extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'green';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('plans');
    }

    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getSubheading(): ?string
    {
        return 'پلن‌های فروش با قیمت، حجم و مدت.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('plans', Plan::class, [
            'all' => ['همه', null],
            'active' => ['فعال', fn (Builder $q) => $q->where('is_active', true), 'success'],
            'inactive' => ['غیرفعال', fn (Builder $q) => $q->where('is_active', false), 'gray'],
        ]);
    }
}
