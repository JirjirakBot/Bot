<?php

namespace App\Filament\Resources\Payments\Tables;

use App\Models\Payment;
use App\Support\AdminFormat;
use App\Support\CsvExporter;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست پرداخت‌ها')
            ->defaultSort('id', 'desc')
            ->headerActions([
                Action::make('export')
                    ->label('دریافت خروجی CSV')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(fn () => CsvExporter::stream(
                        'payments.csv',
                        ['ID', 'Date', 'Tenant', 'Order', 'Rail', 'Provider', 'Amount', 'Status', 'Confirmed'],
                        Payment::query()->with(['tenant', 'order'])->latest('id')->limit(5000)->get()
                            ->map(fn (Payment $p) => [
                                $p->id, $p->created_at, $p->tenant?->name, $p->order?->tracking_number,
                                $p->rail, $p->provider, (int) $p->amount, $p->status, $p->confirmed_at,
                            ]),
                    )),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order:id,tracking_number,bot_user_id', 'order.botUser:id,first_name,username,telegram_id', 'tenant:id,name']))
            ->columns([
                TextColumn::make('order.tracking_number')->label('کد سفارش')->searchable()->copyable()
                    ->weight('bold')
                    ->extraAttributes(['class' => 'jj-ltr']),
                // Who paid — the question a receipt is about, and the column this list never had.
                TextColumn::make('payer')->label('پرداخت‌کننده')
                    ->state(fn (Payment $record) => $record->order?->botUser ? (string) $record->order->botUser->id : null)
                    ->formatStateUsing(fn ($state, Payment $record) => AdminFormat::person($record->order?->botUser))
                    ->placeholder('—'),
                TextColumn::make('tenant.name')->label('فروشگاه')->searchable()->sortable()
                    ->formatStateUsing(fn (?string $state) => AdminFormat::who($state)),
                TextColumn::make('rail')
                    ->label('روش پرداخت')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => Payment::railLabel($state, $state))
                    ->sortable(),
                TextColumn::make('provider')->label('ارائه‌دهنده')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('amount')
                    ->label('مبلغ')
                    ->formatStateUsing(fn ($state) => Jalali::digits(number_format((int) $state)).' تومان')
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'pending' => 'در انتظار',
                        'confirmed' => 'تأییدشده',
                        'failed' => 'ناموفق',
                        'expired' => 'منقضی',
                        'refunded' => 'بازگشت وجه',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'confirmed' => 'success',
                        'failed' => 'danger',
                        'pending' => 'warning',
                        'refunded' => 'info',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('تاریخ پرداخت')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->description(fn (Payment $record) => AdminFormat::ago($record->created_at?->getTimestamp()))
                    ->sortable(),
                TextColumn::make('confirmed_at')
                    ->label('زمان تأیید')
                    // On a laptop the grid fits without it; from 1536px it has the room.
                    ->visibleFrom('2xl')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('rail')->label('روش پرداخت')->options(Payment::RAIL_LABELS),
                SelectFilter::make('status')->label('وضعیت')->options([
                    'pending' => 'در انتظار', 'confirmed' => 'تأییدشده',
                    'failed' => 'ناموفق', 'expired' => 'منقضی', 'refunded' => 'بازگشت وجه',
                ]),
                SelectFilter::make('tenant')->label('فروشگاه')->relationship('tenant', 'name')->searchable()->preload(),
            ])
            ->emptyStateHeading('هنوز پرداختی ثبت نشده است')
            ->emptyStateDescription('پرداخت مشتری‌ها اینجا می‌آید.')
            ->emptyStateIcon('heroicon-o-credit-card')
            ->recordActions([])
            ->toolbarActions([]);
    }
}
