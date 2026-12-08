<?php

namespace App\Filament\Widgets\Admin;

use App\Services\AdminDashboard;
use Filament\Widgets\Widget;

/** Every server's last health check, the ones in trouble first. */
class ServersWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.servers';

    protected int|string|array $columnSpan = ['md' => 1, 'xl' => 6, '2xl' => 3];

    protected static ?int $sort = 6;

    /** Cached figures: drawn with the page, no empty box first. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['rows' => app(AdminDashboard::class)->servers()];
    }
}
