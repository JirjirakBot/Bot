<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Plans\PlanResource;
use App\Support\ForeignPrice;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPlan extends EditRecord
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'green';
    }

    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /** A Toman figure typed here prices the plan in Toman — see the Store panel's EditPlan. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('price_retail', $data)
            && (int) $data['price_retail'] !== (int) $this->getRecord()->price_retail) {
            $data = array_merge($data, ForeignPrice::detach());
        }

        return $data;
    }
}
