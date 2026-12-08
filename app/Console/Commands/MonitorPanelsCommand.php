<?php

namespace App\Console\Commands;

use App\Jobs\CheckPanelHealthJob;
use App\Models\Panel;
use Illuminate\Console\Command;

/**
 * Fans out one health check per panel; the checking, alerting on a down↔up transition and optional
 * auto-relocation all live in CheckPanelHealthJob.
 *
 * This command used to probe every panel itself, one after another. Because an unreachable panel
 * burns its full 8-second connect timeout, the run cost the SUM of the fleet's timeouts — forty
 * dead panels held the scheduler for five minutes, inside a command scheduled every five, delaying
 * every other cron in the tick. The worse the outage, the slower the monitor was to report it.
 */
class MonitorPanelsCommand extends Command
{
    protected $signature = 'bot:monitor-panels {--panel= : Check only this panel id}';

    protected $description = 'Fan out per-panel health checks and outage/recovery alerts';

    public function handle(): int
    {
        $dispatched = 0;

        Panel::where('status', '!=', 'disabled')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'))
            ->when($this->option('panel'), fn ($q) => $q->whereKey((int) $this->option('panel')))
            ->orderBy('id')
            ->chunkById(100, function ($panels) use (&$dispatched) {
                foreach ($panels as $panel) {
                    CheckPanelHealthJob::dispatch($panel->id);
                    $dispatched++;
                }
            });

        $this->info("Dispatched {$dispatched} panel health checks.");

        return self::SUCCESS;
    }
}
