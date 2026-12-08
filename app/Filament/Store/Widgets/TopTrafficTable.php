<?php

namespace App\Filament\Store\Widgets;

use App\Filament\Store\Concerns\ReadsShopAnalytics;
use App\Support\ShopAnalytics;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The customers using the most traffic on their current services, as the panels last reported it.
 *
 * A snapshot, not a window: a usage counter has no history to filter. Hidden when no panel reports
 * usage at all, rather than shown as an empty table that reads like «nobody uses the service».
 */
class TopTrafficTable extends TableWidget
{
    use ReadsShopAnalytics {
        canView as canViewStats;
    }

    protected static ?int $sort = 16;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::canViewStats() && self::rows(self::shop()) !== [];
    }

    private static function shop(): ShopAnalytics
    {
        return ShopAnalytics::forTenant((int) (self::analyticsAdmin()?->tenant_id ?? 0));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(ShopAnalytics $shop): array
    {
        return $shop->remember('top-traffic', null, fn () => $shop->topTraffic(10));
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('بیشترین مصرف ترافیک (سرویس‌های جاری)')
            ->records(fn (): array => collect(self::rows($this->analytics()))->keyBy('key')->all())
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('مشتری')->wrap(),
                TextColumn::make('services')->label('سرویس')
                    ->formatStateUsing(fn ($state): string => self::fa((int) $state))
                    ->alignEnd(),
                TextColumn::make('bytes')->label('مصرف (گیگابایت)')
                    ->formatStateUsing(fn ($state): string => self::fa((int) $state / 1073741824, 1))
                    ->alignEnd(),
            ]);
    }
}
