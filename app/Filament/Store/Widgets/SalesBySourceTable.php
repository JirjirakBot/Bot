<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;

/**
 * Revenue by the channel that earned it — wheel prize, code, broadcast, referral, direct. One
 * channel per sale, by the precedence Support\SaleSource states.
 */
class SalesBySourceTable extends BreakdownTable
{
    protected static ?int $sort = 11;

    protected function title(): string
    {
        return 'فروش به تفکیک کانال جذب';
    }

    protected function rows(Period $period): array
    {
        return $this->analytics()->salesBySource($period);
    }
}
