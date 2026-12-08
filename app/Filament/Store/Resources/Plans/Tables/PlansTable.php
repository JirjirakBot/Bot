<?php

namespace App\Filament\Store\Resources\Plans\Tables;

use App\Models\Plan;
use App\Support\Ui;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('نام')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('category.name')
                    ->label('دسته')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('duration_days')
                    ->label('مدت')
                    // «۱۲ ساعت» / «۱ روز و ۶ ساعت» — the plan's whole length, hours included.
                    ->formatStateUsing(fn (mixed $state, Plan $record): string => $record->durationLabel())
                    ->sortable(),
                TextColumn::make('data_limit_gb')
                    ->label('حجم')
                    ->formatStateUsing(fn (mixed $state): string => ($state === null || (float) $state <= 0) ? 'نامحدود' : Ui::gb((float) $state).' گیگ')
                    // A null limit never reaches the formatter: without this the cell is an empty link.
                    ->placeholder('نامحدود')
                    ->sortable(),
                TextColumn::make('price_retail')
                    ->label('قیمت')
                    ->numeric()
                    ->suffix(' ت')
                    ->sortable(),
                // A plan with no location is a plan the buy flow cannot show, and nothing else on
                // this screen would say so.
                TextColumn::make('locations_count')
                    ->label('لوکیشن')
                    ->counts('locations')
                    ->badge()
                    ->color(fn (Plan $record): string => $record->locations_count > 0 ? 'gray' : 'danger'),
                IconColumn::make('is_active')
                    ->label('فعال')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('فعال'),
            ])
            ->defaultSort('sort_order')
            ->recordActions([
                EditAction::make(),
                // Confirmed by Filament, and worth confirming: the orders stay for the books, but
                // services sold on a deleted plan can no longer be renewed.
                DeleteAction::make(),
            ]);
    }
}
