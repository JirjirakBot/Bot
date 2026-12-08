<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Plans\PlanResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePlan extends CreateRecord
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'green';
    }

    protected static string $resource = PlanResource::class;
}
