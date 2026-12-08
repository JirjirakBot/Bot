<?php

namespace App\Filament\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Panels\PanelResource;
use App\Models\Panel;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPanels extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'sky';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('panels');
    }

    protected static string $resource = PanelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getSubheading(): ?string
    {
        return 'پنل‌هایی که سرویس مشتری‌ها روی آن‌ها ساخته می‌شود، با آخرین وضعیت هر کدام.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('panels', Panel::class, [
            'all' => ['همه', null],
            'up' => ['در دسترس', fn (Builder $q) => $q->where('status', 'active'), 'success'],
            'down' => ['در دسترس نیست', fn (Builder $q) => $q->where('status', '!=', 'active'), 'danger'],
        ]);
    }
}
