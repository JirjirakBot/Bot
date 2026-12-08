<?php

namespace App\Filament\Resources\Panels;

use App\Filament\Resources\Panels\Pages\CreatePanel;
use App\Filament\Resources\Panels\Pages\EditPanel;
use App\Filament\Resources\Panels\Pages\ListPanels;
use App\Filament\Resources\Panels\Schemas\PanelForm;
use App\Filament\Resources\Panels\Tables\PanelsTable;
use App\Models\Panel;
use App\Support\AdminBadges;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class PanelResource extends Resource
{
    protected static ?string $model = Panel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-server-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'زیرساخت و سامانه';

    protected static ?string $navigationLabel = 'سرورها';

    protected static ?string $modelLabel = 'سرور';

    protected static ?string $pluralModelLabel = 'سرورها';

    protected static ?int $navigationSort = 5;

    public static function getNavigationBadge(): ?string
    {
        return AdminBadges::label('servers');
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'سرورهایی که در دسترس نیستند';
    }

    protected static ?string $recordTitleAttribute = 'name';

    protected static int $globalSearchResultsLimit = 5;

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'base_url'];
    }

    public static function form(Schema $schema): Schema
    {
        return PanelForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PanelsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPanels::route('/'),
            'create' => CreatePanel::route('/create'),
            'edit' => EditPanel::route('/{record}/edit'),
        ];
    }
}
