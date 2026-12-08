<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use Closure;

/** A factory whose adapters run a hook when the panel is asked, so a test can interleave a writer. */
class HookedAdapterFactory extends PanelAdapterFactory
{
    public function __construct(private ?Closure $getAccounts = null, private ?Closure $health = null) {}

    public function make(Panel $panel): PanelAdapter
    {
        return new HookedAdapter($panel, $this->getAccounts, $this->health);
    }
}
