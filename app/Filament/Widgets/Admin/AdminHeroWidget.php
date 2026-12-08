<?php

namespace App\Filament\Widgets\Admin;

use App\Support\AdminArt;
use App\Support\Jalali;
use Filament\Widgets\Widget;

/** The welcome banner: the date, and the five places an operator goes most. */
class AdminHeroWidget extends Widget
{
    protected string $view = 'filament.admin.widgets.hero';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    /** Above the fold: drawn with the page, not after it. */
    protected static bool $isLazy = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return [
            'date' => Jalali::date(now()),
            'weekday' => now()->locale('fa')->dayName,
            'art' => AdminArt::url('hero'),
            'mascot' => AdminArt::url('mascot'),
        ];
    }
}
