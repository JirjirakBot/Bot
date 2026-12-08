<?php

namespace App\Filament\Reseller\Resources\Customers;

use App\Filament\Reseller\Resources\Customers\Pages\ListCustomers;
use App\Filament\Reseller\Resources\Customers\Tables\CustomersTable;
use App\Models\BotUser;
use App\Models\Reseller;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerResource extends Resource
{
    protected static ?string $model = BotUser::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'مشتریان';

    protected static ?string $modelLabel = 'مشتری';

    protected static ?string $pluralModelLabel = 'مشتریان';

    protected static ?int $navigationSort = 20;

    /** A reseller sees only the customers of their OWN white-label bots (sub-tenants). */
    public static function getEloquentQuery(): Builder
    {
        /** @var Reseller $r */
        $r = Filament::auth()->user();

        return parent::getEloquentQuery()->whereIn('tenant_id', $r->botIds() ?: [0]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return CustomersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
        ];
    }
}
