<?php

namespace App\Filament\Store\Resources\Plans\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Plans\PlanResource;
use App\Support\ForeignPrice;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPlan extends EditRecord
{
    use HasJirjirakHeader;

    protected static string $resource = PlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * «قیمت مشتری» is a Toman field, so typing in it prices this plan in Toman.
     *
     * A manual product may be priced in dollars, and `price_retail` is then rewritten from that
     * figure every time the rate moves. Saving this form without saying so would show the seller a
     * new price that reverts within ten minutes — and this panel exists precisely so they do not
     * have to go back to the bot for an edit like this one. See Support\ForeignPrice, and the same
     * reasoning in PlanScreen's typed-price step.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('price_retail', $data)
            && (int) $data['price_retail'] !== (int) $this->getRecord()->price_retail) {
            $data = array_merge($data, ForeignPrice::detach());
        }

        return $data;
    }

    protected function headerTone(): string
    {
        return 'green';
    }
}
