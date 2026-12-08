<?php

namespace App\Console\Commands;

use App\Jobs\RetryPanelLeftoversJob;
use App\Models\PanelLeftover;
use App\Support\SweepScope;
use Illuminate\Console\Command;

/**
 * Nightly: ask every panel again to delete the services it kept (PanelLeftovers). Fixing the
 * permission on the panel is then all a seller has to do — the list empties itself overnight.
 */
class RetryPanelLeftoversCommand extends Command
{
    protected $signature = 'bot:panel-leftovers';

    protected $description = 'Retry deleting services a panel refused to delete';

    public function handle(): int
    {
        // Operational shops only: a suspended shop's panel is usually gone, and asking it would
        // only wait out a timeout per row.
        $shops = SweepScope::tenantIds(fn () => true);
        $panels = PanelLeftover::acrossTenants()->whereIn('tenant_id', $shops)->distinct()->pluck('panel_id');

        foreach ($panels as $panelId) {
            RetryPanelLeftoversJob::dispatch((int) $panelId);
        }
        $this->info('Queued a retry for '.count($panels).' panel(s).');

        return self::SUCCESS;
    }
}
