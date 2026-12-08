<?php

namespace App\Filament\Store\Widgets;

use App\Accounting\Period;

/** Which plans earn the money — the question behind «which one should I promote». */
class SalesByPlanTable extends BreakdownTable
{
    protected static ?int $sort = 8;

    protected function title(): string
    {
        return 'فروش به تفکیک پلن';
    }

    protected function rows(Period $period): array
    {
        return $this->analytics()->salesByPlan($period, limit: null, withUnplanned: true);
    }
}
