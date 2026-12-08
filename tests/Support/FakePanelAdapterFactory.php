<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;

/** Factory that always returns the in-memory fake adapter (no network). */
class FakePanelAdapterFactory extends PanelAdapterFactory
{
    public function make(Panel $panel): PanelAdapter
    {
        return new FakePanelAdapter($panel);
    }
}
