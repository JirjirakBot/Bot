<?php

namespace App\Filament\Resources\Operators\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Operators\OperatorResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;

class EditOperator extends EditRecord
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
            // Same two guards as the row action — see OperatorsTable.
            DeleteAction::make()
                ->visible(fn (User $record) => $record->getKey() !== Filament::auth()->id() && User::count() > 1),
        ];
    }

    /**
     * Never round-trip the stored hash through the form.
     *
     * The field is a password input bound to `password`; filling it from the record would put the
     * bcrypt hash in the browser and, worse, re-hash that hash on save — which silently changes the
     * operator's password to a value nobody knows. Blank means «leave it alone», which is what the
     * field's own helper text promises.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['password'] = null;

        return $data;
    }
}
