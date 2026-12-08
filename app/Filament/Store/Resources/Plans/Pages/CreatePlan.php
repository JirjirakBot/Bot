<?php

namespace App\Filament\Store\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Plans\PlanResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePlan extends CreateRecord
{
    use HasJirjirakHeader;

    protected static string $resource = PlanResource::class;

    /** The shop is the session — see CreatePanel for why this is never a form field. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = PlanResource::shopKey();

        return $data;
    }

    protected function headerTone(): string
    {
        return 'green';
    }
}
