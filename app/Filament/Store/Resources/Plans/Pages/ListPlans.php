<?php

namespace App\Filament\Store\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Support\AdminTabs;
use App\Support\StorePageStats;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPlans extends ListRecords
{
    use HasJirjirakHeader;

    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('افزودن پلن'),
        ];
    }

    protected function headerTone(): string
    {
        return 'green';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('plans', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'پلن‌های فروش ربات، با قیمت، حجم و مدت.';
    }

    /** The slices a seller comes for, one tap each; every count is this shop's alone. */
    public function getTabs(): array
    {
        return AdminTabs::make('plans', Plan::class, [
            'all' => ['همه', null],
            'active' => ['فعال', fn (Builder $q) => $q->where('is_active', true), 'success'],
            'inactive' => ['غیرفعال', fn (Builder $q) => $q->where('is_active', false), 'gray'],
        ], static::getResource()::shopKey());
    }
}
