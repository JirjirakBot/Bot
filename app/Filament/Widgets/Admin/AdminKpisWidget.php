<?php

namespace App\Filament\Widgets\Admin;

use App\Services\AdminDashboard;
use Filament\Widgets\Widget;

/** Five headline figures, each against the thirty days before it where that comparison means something. */
class AdminKpisWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.kpis';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 2;

    /** Above the fold: drawn with the page, not after it. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['k' => app(AdminDashboard::class)->kpis()];
    }
}
