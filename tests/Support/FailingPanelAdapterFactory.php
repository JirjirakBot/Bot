<?php

namespace Tests\Support;

use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use RuntimeException;

/** Adapter whose provisioning always fails — exercises the failure/refund path. */
class FailingPanelAdapter extends FakePanelAdapter
{
    public function createAccount(AccountSpec $spec): AccountResult
    {
        throw new RuntimeException('panel unreachable');
    }
}

class FailingPanelAdapterFactory extends PanelAdapterFactory
{
    public function make(Panel $panel): PanelAdapter
    {
        return new FailingPanelAdapter;
    }
}
