<?php

namespace App\Filament\Store\Resources\Plans;

use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Plans\Pages\CreatePlan;
use App\Filament\Store\Resources\Plans\Pages\EditPlan;
use App\Filament\Store\Resources\Plans\Pages\ListPlans;
use App\Filament\Store\Resources\Plans\Schemas\PlanForm;
use App\Filament\Store\Resources\Plans\Tables\PlansTable;
use App\Models\Plan;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The shop's price list.
 *
 * A plan has eleven fields and the bot asks for them one message at a time. Building a catalogue of
 * fifteen plans that way is a hundred and fifty round trips, and changing one price means finding the
 * plan again through three menus. This is the screen a seller actually wants for that.
 */
class PlanResource extends Resource
{
    use ScopedToShop;

    /** «📦 پلن‌ها و دسته‌ها». */
    public static function shopScopes(): array
    {
        return ['catalog'];
    }

    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static string|UnitEnum|null $navigationGroup = 'محصولات و سرورها';

    protected static ?string $navigationLabel = 'پلن‌ها';

    protected static ?string $modelLabel = 'پلن';

    protected static ?string $pluralModelLabel = 'پلن‌ها';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return PlanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PlansTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlans::route('/'),
            'create' => CreatePlan::route('/create'),
            'edit' => EditPlan::route('/{record}/edit'),
        ];
    }

    // The header's search finds this shop's plans by name (the scoped query, see ScopedToShop).
    public static function getGloballySearchableAttributes(): array
    {
        return ['name'];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return static::getUrl('edit', ['record' => $record]);
    }
}
