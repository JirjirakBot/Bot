<?php

namespace App\Filament\Store\Resources\Payments;

use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Payments\Pages\ListPayments;
use App\Models\Payment;
use App\Support\AdminFormat;
use App\Support\AdminLabels;
use App\Support\Jalali;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Money in, to be read.
 *
 * Approving a card receipt is not here on purpose: it is a photo, a duplicate-hash check, a caption
 * the bot edits in place and a message to the buyer, and the review screen in the bot does all four.
 * A second approve button that did only the first would look like the same action and quietly not be.
 */
class PaymentResource extends Resource
{
    use ScopedToShop;

    public static function shopScopes(): array
    {
        return ['finance'];
    }

    public static function shopReadOnly(): bool
    {
        return true;
    }

    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?string $navigationLabel = 'پرداخت‌ها';

    protected static ?string $modelLabel = 'پرداخت';

    protected static ?string $pluralModelLabel = 'پرداخت‌ها';

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست پرداخت‌ها')
            // The people and plans in one read, never a query per row.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order:id,tracking_number,bot_user_id', 'order.botUser:id,first_name,username,telegram_id']))
            ->columns([
                TextColumn::make('order.tracking_number')->label('سفارش')->searchable()->copyable()
                    ->weight('bold')
                    ->extraAttributes(['class' => 'jj-ltr']),
                // Who paid — the question a receipt is about.
                TextColumn::make('payer')->label('پرداخت‌کننده')
                    ->state(fn (Payment $record) => $record->order?->botUser ? (string) $record->order->botUser->id : null)
                    ->formatStateUsing(fn ($state, Payment $record) => AdminFormat::person($record->order?->botUser))
                    ->placeholder('—'),
                TextColumn::make('rail')->label('روش')->badge()->color('gray')
                    ->formatStateUsing(fn (?string $state): string => Payment::railLabel($state, (string) $state)),
                TextColumn::make('provider')->label('سرویس')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('amount')->label('مبلغ')->weight('bold')->sortable()
                    ->formatStateUsing(fn ($state) => AdminLabels::toman($state)),
                TextColumn::make('status')->label('وضعیت')->badge()
                    ->formatStateUsing(fn (?string $state): string => AdminLabels::paymentStatus($state))
                    ->color(fn (?string $state): string => AdminLabels::paymentStatusColor($state)),
                TextColumn::make('created_at')->label('تاریخ')->sortable()
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->description(fn (Payment $record) => AdminFormat::ago($record->created_at?->getTimestamp())),
                TextColumn::make('confirmed_at')->label('تأیید')->sortable()->placeholder('—')
                    ->formatStateUsing(fn ($state) => Jalali::dateTime($state))
                    ->visibleFrom('2xl'),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options([
                    'pending' => 'در انتظار', 'confirmed' => 'تأییدشده', 'failed' => 'ناموفق',
                    'expired' => 'منقضی', 'refunded' => 'بازگشت',
                ]),
                SelectFilter::make('rail')->label('روش')->options([
                    'card' => 'کارت به کارت', 'gateway' => 'درگاه', 'crypto' => 'رمزارز', 'wallet' => 'کیف پول',
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
        ];
    }
}
