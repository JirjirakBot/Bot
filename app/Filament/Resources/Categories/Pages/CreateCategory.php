<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Categories\CategoryResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCategory extends CreateRecord
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'sky';
    }

    protected static string $resource = CategoryResource::class;
}
