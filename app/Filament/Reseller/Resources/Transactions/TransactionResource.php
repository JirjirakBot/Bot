<?php

namespace App\Filament\Reseller\Resources\Transactions;

use App\Filament\Reseller\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Reseller\Resources\Transactions\Tables\TransactionsTable;
use App\Models\ResellerTransaction;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TransactionResource extends Resource
{
    protected static ?string $model = ResellerTransaction::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'گزارش تراکنش‌ها';

    protected static ?string $modelLabel = 'تراکنش';

    protected static ?string $pluralModelLabel = 'تراکنش‌ها';

    protected static ?int $navigationSort = 10;

    /** A reseller sees only their OWN ledger. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('reseller_id', Filament::auth()->id());
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return TransactionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransactions::route('/'),
        ];
    }
}
