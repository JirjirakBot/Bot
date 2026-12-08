<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;

/**
 * Revenue by the rail that settled each sale — which payment methods are worth their fees.
 *
 * Sales, not payments: a wallet top-up paid by card is not here, and the purchase it later funded is
 * filed under the wallet, so the column sums to revenue instead of counting that money twice.
 */
class SalesByRailTable extends BreakdownTable
{
    protected static ?int $sort = 10;

    protected function title(): string
    {
        return 'فروش به تفکیک روش پرداخت';
    }

    protected function rows(Period $period): array
    {
        return $this->analytics()->salesByRail($period);
    }
}
