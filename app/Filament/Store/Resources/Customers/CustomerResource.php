<?php

namespace App\Filament\Store\Resources\Customers;

use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Customers\Pages\ListCustomers;
use App\Models\BotUser;
use App\Support\AdminFormat;
use App\Support\AdminLabels;
use App\Support\Jalali;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The shop's customers, to be READ.
 *
 * Deliberately not editable. Everything an operator does to a customer — credit their wallet, move
 * them to a group, message them, ban them — is a bot flow with an audit entry and a Telegram message
 * attached, and a form here would either skip those or duplicate them badly. What a web screen is
 * genuinely better at is the thing the bot is worst at: reading a long list, sorting it, and
 * searching it by a name somebody half-remembers.
 */
class CustomerResource extends Resource
{
    use ScopedToShop;

    public static function shopScopes(): array
    {
        return ['users'];
    }

    public static function shopReadOnly(): bool
    {
        return true;
    }

    protected static ?string $model = BotUser::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?string $navigationLabel = 'مشتریان';

    protected static ?string $modelLabel = 'مشتری';

    protected static ?string $pluralModelLabel = 'مشتریان';

    protected static ?int $navigationSort = 30;

    public static function table(Table $table): Table
    {
        return $table
            // The card's own title row, as every dashboard card has.
            ->heading('فهرست مشتریان')
            ->columns([
                // The person in one column — name, then @username · Telegram id — each part searchable.
                TextColumn::make('first_name')->label('مشتری')
                    ->searchable(['first_name', 'username', 'telegram_id'])
                    ->state(fn (BotUser $record) => $record->first_name ?: ($record->username ?: (string) $record->telegram_id))
                    ->formatStateUsing(fn ($state, BotUser $record) => AdminFormat::person($record)),
                TextColumn::make('telegram_id')->label('آیدی')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')->label('تلفن')->searchable()->toggleable()->placeholder('—')
                    ->extraAttributes(['class' => 'jj-ltr']),
                TextColumn::make('wallet_balance')->label('کیف پول')->sortable()
                    ->formatStateUsing(fn ($state) => AdminLabels::toman($state)),
                TextColumn::make('accounts_count')->label('سرویس‌ها')->counts('accounts')->badge()->color('gray'),
                IconColumn::make('is_banned')->label('مسدود')->boolean()->toggleable()
                    ->trueIcon('heroicon-o-no-symbol')->falseIcon('heroicon-o-check-circle')
                    ->trueColor('danger')->falseColor('gray'),
                TextColumn::make('created_at')->label('عضویت')->sortable()->toggleable()
                    ->formatStateUsing(fn ($state) => Jalali::date($state)),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
        ];
    }

    // The header's search finds this shop's customers only: it reads getEloquentQuery(), the scoped one.
    public static function getGloballySearchableAttributes(): array
    {
        return ['first_name', 'username', 'telegram_id'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return trim((string) ($record->first_name ?? '')) ?: ($record->username ? '@'.$record->username : (string) $record->telegram_id);
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return static::getUrl('index', ['search' => (string) $record->telegram_id]);
    }
}
