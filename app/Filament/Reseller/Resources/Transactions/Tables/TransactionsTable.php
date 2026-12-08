<?php

namespace App\Filament\Reseller\Resources\Transactions\Tables;

use App\Models\ResellerTransaction;
use App\Support\Jalali;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TransactionsTable
{
    public static function configure(Table $table): Table
    {
        $money = fn ($state) => Jalali::digits(number_format((int) $state)).' تومان';

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('تاریخ')->formatStateUsing(fn ($state) => Jalali::dateTime($state))->sortable(),
                TextColumn::make('type')->label('نوع')->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'topup' => 'شارژ',
                        'purchase' => 'خرید',
                        'refund' => 'بازگشت',
                        'adjustment' => 'تعدیل',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'topup', 'refund' => 'success',
                        'purchase' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('amount')->label('مبلغ')
                    ->formatStateUsing(fn ($state) => ((int) $state >= 0 ? '+' : '−').Jalali::digits(number_format(abs((int) $state))).' تومان')
                    ->color(fn ($state) => (int) $state >= 0 ? 'success' : 'danger')
                    ->alignEnd(),
                // The changelog's "balance before → after" columns.
                TextColumn::make('balance_before')->label('موجودی قبل')
                    ->state(fn (ResellerTransaction $r) => $money($r->balanceBefore()))->alignEnd(),
                TextColumn::make('balance_after')->label('موجودی بعد')
                    ->formatStateUsing($money)->alignEnd(),
                TextColumn::make('description')->label('توضیحات')->wrap()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->label('نوع')->options([
                    'topup' => 'شارژ', 'purchase' => 'خرید', 'refund' => 'بازگشت', 'adjustment' => 'تعدیل',
                ]),
            ])
            ->emptyStateHeading('هنوز تراکنشی ثبت نشده است')
            ->emptyStateDescription('شارژها، خریدها و تعدیل‌های اعتبار شما در این بخش ثبت می‌شوند.')
            ->emptyStateIcon('heroicon-o-banknotes');
    }
}
