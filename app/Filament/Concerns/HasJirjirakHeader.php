<?php

namespace App\Filament\Concerns;

use BackedEnum;
use Illuminate\Contracts\View\View;

/**
 * The Super Admin pages' header, one design for all of them:
 * the page's icon in its colour, the title and one line about it, a few real counts, and the page's
 * own buttons — Filament's header actions, unchanged.
 */
trait HasJirjirakHeader
{
    public function getHeader(): ?View
    {
        return view('filament.jj.page-header', [
            'page' => $this,
            'icon' => $this->headerIcon(),
            'tone' => $this->headerTone(),
            'stats' => $this->headerStats(),
        ]);
    }

    /** The page's icon: its resource's menu icon, or its own. */
    protected function headerIcon(): string|BackedEnum|null
    {
        if (method_exists(static::class, 'getResource')) {
            return static::getResource()::getNavigationIcon();
        }

        return static::getNavigationIcon();
    }

    /** jj-tone-* colour of the icon tile: primary, sky, green, amber, rose, pink or gray. */
    protected function headerTone(): string
    {
        return 'primary';
    }

    /**
     * Counts shown under the title — real ones, cached by the page. Empty for none.
     *
     * @return list<array{label: string, value: string, tone?: string}>
     */
    protected function headerStats(): array
    {
        return [];
    }
}
