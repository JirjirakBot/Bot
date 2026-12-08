<?php

namespace App\Filament\Resources\Resellers;

use App\Filament\Resources\Resellers\Pages\ListResellers;
use App\Filament\Resources\Resellers\Tables\ResellersTable;
use App\Models\Reseller;
use App\Support\AdminBadges;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;

class ResellerResource extends Resource
{
    protected static ?string $model = Reseller::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static string|\UnitEnum|null $navigationGroup = 'شبکهٔ فروش';

    protected static ?string $navigationLabel = 'نمایندگی‌ها';

    protected static ?string $modelLabel = 'نمایندگی';

    protected static ?string $pluralModelLabel = 'نمایندگی‌ها';

    protected static ?int $navigationSort = 20;

    public static function getNavigationBadge(): ?string
    {
        return AdminBadges::label('resellers');
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'نمایندگی‌های در انتظار تأیید';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return ResellersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListResellers::route('/'),
        ];
    }
}
