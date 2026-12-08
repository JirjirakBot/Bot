<?php

namespace App\Filament\Widgets\Admin;

use App\Services\AdminDashboard;
use Filament\Widgets\Widget;

/** The latest audited events, in words. */
class ActivityWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.activity';

    protected int|string|array $columnSpan = ['md' => 2, 'xl' => 5, '2xl' => 4];

    protected static ?int $sort = 8;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['rows' => app(AdminDashboard::class)->activity()];
    }
}
