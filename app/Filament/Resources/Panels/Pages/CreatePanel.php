<?php

namespace App\Filament\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Panels\PanelResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePanel extends CreateRecord
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'sky';
    }

    protected static string $resource = PanelResource::class;
}
