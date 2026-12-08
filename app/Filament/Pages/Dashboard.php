<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Admin\ActivityWidget;
use App\Filament\Widgets\Admin\AdminHeroWidget;
use App\Filament\Widgets\Admin\AdminKpisWidget;
use App\Filament\Widgets\Admin\RecentOrdersWidget;
use App\Filament\Widgets\Admin\RevenueSourcesWidget;
use App\Filament\Widgets\Admin\ServersWidget;
use App\Filament\Widgets\FinancialStatsWidget;
use App\Filament\Widgets\OrdersChartWidget;
use App\Filament\Widgets\ProtocolSplitWidget;
use App\Filament\Widgets\RevenueChartWidget;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'داشبورد';

    public function getTitle(): string|Htmlable
    {
        return 'داشبورد';
    }

    /**
     * No page header: the banner below is the header (as in the design reference), and its quick
     * actions replace the header's buttons. The browser tab still says «داشبورد».
     */
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    public function getWidgets(): array
    {
        return [
            AdminHeroWidget::class,
            AdminKpisWidget::class,
            RevenueSourcesWidget::class,
            RevenueChartWidget::class,
            ServersWidget::class,
            RecentOrdersWidget::class,
            ActivityWidget::class,
            FinancialStatsWidget::class,
            OrdersChartWidget::class,
            ProtocolSplitWidget::class,
        ];
    }

    /** Twelve columns on a wide screen: rows of 3+5+4, 4+4+4, 4+8 and 6+6 (each widget says its span). */
    /**
     * Twelve columns from a laptop up. The widgets carry two layouts: the design's three-across rows
     * at 2xl (≥1536px), and balanced two-across rows at xl, where a third of the row is too narrow
     * for a server list or a five-column table.
     */
    public function getColumns(): int|array
    {
        return ['md' => 2, 'xl' => 12, '2xl' => 12];
    }
}
