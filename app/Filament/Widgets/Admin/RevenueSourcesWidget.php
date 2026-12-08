<?php

namespace App\Filament\Widgets\Admin;

use App\Services\AdminDashboard;
use Filament\Widgets\Widget;

/** Where the last thirty days' money came from: new services, renewals, top-ups. */
class RevenueSourcesWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.sources';

    protected int|string|array $columnSpan = ['md' => 2, 'xl' => 4, '2xl' => 3];

    protected static ?int $sort = 3;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['parts' => app(AdminDashboard::class)->revenueSources()];
    }
}
