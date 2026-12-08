<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;

/** Builds RefusingDeletes adapters — see PanelLeftoversTest. */
class RefusingDeletesFactory extends PanelAdapterFactory
{
    public function make(Panel $panel): PanelAdapter
    {
        return new RefusingDeletes($panel);
    }
}
