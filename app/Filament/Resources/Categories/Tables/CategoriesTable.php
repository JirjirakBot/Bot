<?php

namespace App\Filament\Resources\Categories\Tables;

use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست دسته‌بندی‌ها')
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')
                    ->label('دسته‌بندی')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('tenant.name')
                    ->label('فروشگاه')
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state))
                    ->searchable(),
                TextColumn::make('plans_count')
                    ->label('پلن‌ها')
                    ->counts('plans')
                    ->formatStateUsing(fn ($state) => Jalali::digits((string) (int) $state).' پلن')
                    ->sortable(),
                TextColumn::make('icon')
                    ->label('آیکن')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('default_duration_days')
                    ->label('مدت پیش‌فرض')
                    ->formatStateUsing(fn ($state) => (int) $state > 0 ? Jalali::digits((string) (int) $state).' روز' : '—')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('ترتیب نمایش')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_visible')
                    ->label('نمایش به مشتری')
                    ->boolean(),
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
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('هنوز دسته‌بندی‌ای وجود ندارد')
            ->emptyStateDescription('برای مرتب‌سازی پلن‌ها، اولین دسته‌بندی فروش را ایجاد کنید.')
            ->emptyStateIcon('heroicon-o-rectangle-stack');
    }
}
