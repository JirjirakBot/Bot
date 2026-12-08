<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;
use Filament\Tables\Columns\TextColumn;

/**
 * Revenue per customer group, with each group's size and live services beside it — whether a
 * group's discount is buying loyalty or just giving margin away.
 *
 * Members and live services are as of now; revenue is the window's.
 */
class SalesByGroupTable extends BreakdownTable
{
    protected static ?int $sort = 14;

    /** Full width: two more columns than the other splits, which a half-width card scrolls. */
    protected int|string|array $columnSpan = 'full';

    protected function title(): string
    {
        return 'فروش به تفکیک گروه مشتری';
    }

    protected function rows(Period $period): array
    {
        return $this->analytics()->salesByGroup($period);
    }

    protected function extraColumns(): array
    {
        return [
            // On a phone the money and the share are what matter; two more counts made the table scroll sideways.
            TextColumn::make('members')->label('اعضا')
                ->formatStateUsing(fn ($state): string => self::fa((int) $state))
                ->alignEnd()
                ->visibleFrom('md'),
            TextColumn::make('active')->label('سرویس فعال')
                ->formatStateUsing(fn ($state): string => self::fa((int) $state))
                ->alignEnd()
                ->visibleFrom('md'),
        ];
    }
}
