<?php

namespace App\Filament\Store\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Panels\PanelResource;
use App\Models\Panel;
use App\Support\AdminTabs;
use App\Support\StorePageStats;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPanels extends ListRecords
{
    use HasJirjirakHeader;

    protected static string $resource = PanelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('افزودن سرور'),
        ];
    }

    protected function headerTone(): string
    {
        return 'sky';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('panels', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'پنل‌هایی که سرویس مشتریان روی آن‌ها ساخته می‌شود، با آخرین وضعیت هر کدام.';
    }

    /** The slices a seller comes for, one tap each; every count is this shop's alone. */
    public function getTabs(): array
    {
        return AdminTabs::make('panels', Panel::class, [
            'all' => ['همه', null],
            'up' => ['در دسترس', fn (Builder $q) => $q->where('status', 'active'), 'success'],
            'down' => ['در دسترس نیست', fn (Builder $q) => $q->where('status', 'unreachable'), 'danger'],
        ], static::getResource()::shopKey());
    }
}
