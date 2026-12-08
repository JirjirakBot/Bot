<?php

namespace App\Filament\Store\Resources\Categories\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Categories\CategoryResource;
use App\Support\StorePageStats;
use Filament\Resources\Pages\ManageRecords;

class ManageCategories extends ManageRecords
{
    use HasJirjirakHeader;

    protected static string $resource = CategoryResource::class;

    protected function headerTone(): string
    {
        return 'sky';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('categories', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'دسته‌هایی که پلن‌ها در ربات زیر آن‌ها نمایش داده می‌شوند.';
    }
}
