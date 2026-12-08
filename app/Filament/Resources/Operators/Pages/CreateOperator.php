<?php

namespace App\Filament\Resources\Operators\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Operators\OperatorResource;
use Filament\Resources\Pages\CreateRecord;

class CreateOperator extends CreateRecord
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'gray';
    }

    protected static string $resource = OperatorResource::class;
}
