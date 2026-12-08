<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Support\PanelAdminLimits;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/** Read one panel's admin limits — PanelAdminLimits. Queued: a dead panel costs its timeout here, not in the scheduler. */
class RefreshPanelAdminLimitsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $panelId)
    {
        $this->onQueue('default');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('panel-admin-limits:'.$this->panelId))->dontRelease()->expireAfter(120)];
    }

    public function handle(): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || ! $panel->tenant || ! $panel->tenant->isOperational()) {
            return;
        }

        PanelAdminLimits::refresh($panel);
    }
}
