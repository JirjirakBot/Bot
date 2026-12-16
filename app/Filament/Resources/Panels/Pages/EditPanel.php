<?php

namespace App\Filament\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Concerns\KeepsPanelStatusUnlessChanged;
use App\Filament\Resources\Panels\PanelDeletion;
use App\Filament\Resources\Panels\PanelResource;
use Filament\Resources\Pages\EditRecord;

class EditPanel extends EditRecord
{
    use HasJirjirakHeader, KeepsPanelStatusUnlessChanged;

    protected function headerTone(): string
    {
        return 'sky';
    }

    protected static string $resource = PanelResource::class;

    protected function getHeaderActions(): array
    {
        // Not Filament's DeleteAction: a bare `$panel->delete()` cascades every service away unannounced.
        return [
            PanelDeletion::action(),
        ];
    }
}
