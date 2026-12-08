<?php

namespace App\Filament\Widgets\Admin;

use App\Services\AdminDashboard;
use Filament\Widgets\Widget;

/** The latest orders, in any state. */
class RecentOrdersWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.recent-orders';

    protected int|string|array $columnSpan = ['md' => 2, 'xl' => 7, '2xl' => 5];

    protected static ?int $sort = 7;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['rows' => app(AdminDashboard::class)->recentOrders()];
    }
}
