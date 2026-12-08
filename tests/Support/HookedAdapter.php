<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Data\PanelHealth;
use Closure;

/** FakePanelAdapter with hooks on the panel reads — see HookedAdapterFactory. */
class HookedAdapter extends FakePanelAdapter
{
    public function __construct(?Panel $panel, private ?Closure $getAccountsHook, private ?Closure $healthHook)
    {
        parent::__construct($panel);
    }

    public function getAccounts(array $externalIds): array
    {
        if ($this->getAccountsHook) {
            ($this->getAccountsHook)();
        }

        return parent::getAccounts($externalIds);
    }

    public function health(): PanelHealth
    {
        return $this->healthHook ? ($this->healthHook)() : parent::health();
    }
}
