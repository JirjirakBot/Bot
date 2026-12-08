<?php

namespace App\Filament\Store\Resources\Panels;

use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Panels\Pages\CreatePanel;
use App\Filament\Store\Resources\Panels\Pages\EditPanel;
use App\Filament\Store\Resources\Panels\Pages\ListPanels;
use App\Filament\Store\Resources\Panels\Schemas\PanelForm;
use App\Filament\Store\Resources\Panels\Tables\PanelsTable;
use App\Models\Panel;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The shop's own servers — the reason a web console is worth having at all.
 *
 * A panel is a base URL, a username, a password and an API token, and the bot collects them one
 * message at a time through a wizard. Typing an API token into Telegram on a phone is the single
 * most miserable thing this bot asks of a seller, and it is the thing they do while a server is
 * down. Here it is a form with the fields on one screen.
 *
 * No `tenant_id` field: the shop is the session, not a choice. That is the whole difference between
 * this resource and the admin one — where picking the wrong shop from a dropdown is possible.
 */
class PanelResource extends Resource
{
    use ScopedToShop {
        canCreate as shopCanCreate;
    }

    /**
     * No server of its own for a reseller's bot — and so, through canEdit(), no
     * rewriting one either.
     *
     * A reseller's bot sells its parent's servers and adds none.
     */
    public static function canCreate(): bool
    {
        $shop = self::shop();

        return $shop !== null && $shop->type !== 'reseller' && self::shopCanCreate();
    }

    /** «🖥 پنل‌ها و لوکیشن‌ها» in the bot's own delegation list. */
    public static function shopScopes(): array
    {
        return ['panels'];
    }

    protected static ?string $model = Panel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-server-stack';

    protected static string|UnitEnum|null $navigationGroup = 'محصولات و سرورها';

    protected static ?string $navigationLabel = 'سرورها';

    protected static ?string $modelLabel = 'سرور';

    protected static ?string $pluralModelLabel = 'سرورها';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return PanelForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PanelsTable::configure($table);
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
