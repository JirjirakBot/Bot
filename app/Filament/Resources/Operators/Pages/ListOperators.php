<?php

namespace App\Filament\Resources\Operators\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Operators\OperatorResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOperators extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'gray';
    }

    protected static string $resource = OperatorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('اپراتور جدید'),
        ];
    }

    public function getSubheading(): ?string
    {
        return 'کسانی که به این پنل دسترسی دارند.';
    }
}
