<?php

namespace App\Filament\Resources\Panels\Tables;

use App\Filament\Resources\Panels\PanelDeletion;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PanelsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست سرورها')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('سرور')
                    ->searchable()
                    ->formatStateUsing(fn (?string $state, $record) => AdminFormat::who($state, $record->type)),
                TextColumn::make('type')
                    ->label('نوع پنل')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('base_url')
                    ->label('آدرس اتصال')
                    ->copyable()
                    ->searchable()
                    // A long address (an IP with a secret path) clipped to the column; whole on hover and on copy.
                    ->limit(34)
                    ->tooltip(fn (?string $state) => $state)
                    ->extraAttributes(['class' => 'jj-ltr']),
                TextColumn::make('username')
                    ->label('نام کاربری')
                    // Behind the column picker, so the list fits its card.
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable(),
                TextColumn::make('sub_url_base')
                    ->label('آدرس اشتراک')
                    // Behind the column picker, so the list fits its card.
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->copyable()
                    ->searchable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'active' => 'فعال',
                        'disabled' => 'غیرفعال',
                        'unreachable' => 'خارج از دسترس',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'unreachable' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('last_health_at')
                    ->label('آخرین بررسی سلامت')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->placeholder('هنوز بررسی نشده')
                    ->description(fn ($record) => $record->last_health_at ? AdminFormat::ago($record->last_health_at->getTimestamp()) : null)
                    ->sortable(),
                TextColumn::make('tenant.name')
                    ->label('فروشگاه')
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state))
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('تاریخ ایجاد')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('آخرین ویرایش')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make()->label('ویرایش'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Panels with nothing live only — see PanelDeletion.
                    PanelDeletion::bulkAction(),
                ]),
            ])
            ->emptyStateHeading('هنوز سروری متصل نشده است')
            ->emptyStateDescription('برای تحویل خودکار سرویس، اولین پنل زیرساخت را متصل کنید.')
            ->emptyStateIcon('heroicon-o-server-stack');
    }
}
