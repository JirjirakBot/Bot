<?php

namespace App\Filament\Store\Resources\Panels\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Panels\PanelResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePanel extends CreateRecord
{
    use HasJirjirakHeader;

    protected static string $resource = PanelResource::class;

    /**
     * The shop is the session, not a form field.
     *
     * Every create page in this panel stamps the tenant here rather than offering a picker: a
     * dropdown of shops is a way to write a row into somebody else's, and there is nothing to choose
     * anyway — a shop admin has exactly one shop.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = PanelResource::shopKey();

        return $data;
    }

    protected function headerTone(): string
    {
        return 'sky';
    }
}
