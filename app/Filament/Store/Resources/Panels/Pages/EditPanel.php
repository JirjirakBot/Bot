<?php

namespace App\Filament\Store\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Panels\PanelResource;
use Filament\Resources\Pages\EditRecord;

class EditPanel extends EditRecord
{
    use HasJirjirakHeader;

    protected static string $resource = PanelResource::class;

    /** No DeleteAction — see PanelsTable for why a panel is only ever deleted from the bot. */
    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function headerTone(): string
    {
        return 'sky';
    }
}
