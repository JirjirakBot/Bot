<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Categories\CategoryResource;
use App\Support\AdminPageStats;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCategories extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'sky';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('categories');
    }

    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getSubheading(): ?string
    {
        return 'دسته‌هایی که پلن‌ها در ربات زیر آن‌ها نمایش داده می‌شوند.';
    }
}
