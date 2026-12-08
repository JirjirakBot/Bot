<?php

namespace App\Filament\Resources\Plans\Tables;

use App\Models\Plan;
use App\Support\AdminFormat;
use App\Support\Jalali;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست پلن‌ها')
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['tenant:id,name', 'category:id,name']))
            ->columns([
                // The plan first, its category under it; the shop after — what is sold, then where.
                TextColumn::make('name')
                    ->label('پلن')
                    ->weight('bold')
                    ->description(fn (Plan $record) => $record->category?->name)
                    ->searchable(),
                TextColumn::make('tenant.name')
                    ->label('فروشگاه')
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state))
                    ->searchable(),
                TextColumn::make('category.name')
                    ->label('دسته‌بندی')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('duration_days')
                    ->label('مدت')
                    ->formatStateUsing(fn (mixed $state, Plan $record): string => $record->durationLabel())
                    ->sortable(),
                TextColumn::make('data_limit_gb')
                    ->label('حجم')
                    ->formatStateUsing(fn ($state) => (int) $state > 0 ? Jalali::digits((string) (int) $state).' گیگ' : 'نامحدود')
                    ->placeholder('نامحدود')
                    ->sortable(),
                TextColumn::make('ip_limit')
                    ->label('تعداد دستگاه')
                    // Behind the column picker, so the list fits its card; one tap brings it back.
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->numeric()
                    ->sortable(),
                TextColumn::make('price_retail')
                    ->label('قیمت مشتری')
                    ->weight('bold')
                    ->formatStateUsing(fn ($state) => Jalali::digits(number_format((int) $state)).' تومان')
                    ->sortable(),
                TextColumn::make('price_reseller')
                    ->label('قیمت نماینده')
                    ->formatStateUsing(fn ($state) => (int) $state > 0 ? Jalali::digits(number_format((int) $state)).' تومان' : '—')
                    ->placeholder('—')
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('visibility')
                    ->label('دسترسی')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'public' => 'عمومی',
                        'hidden' => 'مخفی',
                        'reseller_only' => 'فقط نمایندگان',
                        default => $state,
                    }),
                TextColumn::make('stock')
                    ->label('موجودی')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('نامحدود')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('فعال')
                    ->boolean(),
                TextColumn::make('sort_order')
                    ->label('ترتیب')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->numeric()
                    ->sortable(),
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
            ->emptyStateHeading('هنوز پلنی ساخته نشده است')
            ->emptyStateDescription('پلن‌های فروش با قیمت، حجم و مدت دلخواه از این بخش ساخته می‌شوند.')
            ->emptyStateIcon('heroicon-o-cube');
    }
}
