<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;

/**
 * Revenue per server, attributed the way the profit-and-loss page attributes it — which server is
 * carrying the shop, and which one is not earning its rent.
 */
class SalesByPanelTable extends BreakdownTable
{
    protected static ?int $sort = 9;

    protected function title(): string
    {
        return 'فروش به تفکیک سرور';
    }

    protected function rows(Period $period): array
    {
        return $this->analytics()->salesByPanel($period);
    }
}
