<?php

namespace App\Filament\Resources\Operators\Tables;

use App\Models\User;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class OperatorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست اپراتورها')
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name')
                    ->label('نام')
                    ->searchable()
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                TextColumn::make('email')
                    ->label('ایمیل')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('created_at')
                    ->label('تاریخ ایجاد')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                EditAction::make()->label('ویرایش'),
                // ── Two things a console must never let you do to yourself ──────────────────
                //
                // Deleting your own account logs you out mid-request with no way back in, and
                // deleting the last one leaves an installation nobody can sign in to — recoverable
                // only from a shell on the server. There is no bulk delete here for the same reason:
                // «select all → delete» on this particular table is the one that ends the session
                // and the installation together.
                DeleteAction::make()
                    ->label('حذف')
                    ->visible(fn (User $record) => $record->getKey() !== Filament::auth()->id() && User::count() > 1)
                    ->requiresConfirmation()
                    ->modalHeading('حذف اپراتور')
                    ->modalDescription('این حساب دیگر نمی‌تواند وارد کنسول شود. مطمئنید؟'),
            ])
            ->emptyStateHeading('هنوز اپراتوری ثبت نشده است')
            ->emptyStateDescription('برای دادن دسترسی کنسول به یک همکار، اپراتور جدید بسازید.')
            ->emptyStateIcon('heroicon-o-user-circle');
    }
}
