<?php

namespace App\Console\Commands;

use App\Jobs\SyncPanelNodesJob;
use App\Models\Panel;
use Illuminate\Console\Command;

/**
 * Keep every panel's inbound list current, without an admin having to remember to press a button.
 *
 * Node discovery had NO schedule. It ran in exactly two places — once when a panel is first added,
 * and again whenever somebody taps «🔄 همگام‌سازی» — so a shop's location list was a photograph of
 * the panel taken on the day it was connected. Everything that changed on the panel afterwards was
 * invisible to the bot until a human went looking:
 *
 *   · An inbound DELETED on the panel stayed 🟢 قابل فروش here indefinitely. Customers kept buying
 *     it, and every one of those paid orders failed at creation with «inbound does not exist» — or,
 *     worse, failed over onto a different server than the one the customer chose and paid for.
 *   · An inbound DISABLED on the panel likewise kept selling.
 *   · A NEW inbound never appeared, so the seller who added it in their panel and waited for it to
 *     show up in the bot concluded the bot was broken.
 *   · «آخرین همگام‌سازی» could be weeks old with nothing on any screen saying so.
 *
 * Daily rather than hourly on purpose. Every pass is one authenticated list call per panel, the
 * facts it collects change on human timescales (somebody edits their panel), and the two urgent
 * cases have their own faster paths already: `bot:monitor-panels` watches reachability every five
 * minutes, and a failing create surfaces its own error immediately. A nightly pass is what closes
 * the «this inbound is gone and nobody told the shop» window from «never» to «by morning».
 *
 * `--panel=` runs one, for support work.
 */
class SyncPanelNodesCommand extends Command
{
    protected $signature = 'bot:sync-panel-nodes {--panel= : Sync only this panel id}';

    protected $description = 'Refresh every panel’s inbound/group list so the catalogue matches the panel';

    public function handle(): int
    {
        $dispatched = 0;

        Panel::where('status', '!=', 'disabled')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'))
            ->when($this->option('panel'), fn ($q) => $q->whereKey((int) $this->option('panel')))
            ->orderBy('id')
            ->chunkById(100, function ($panels) use (&$dispatched) {
                foreach ($panels as $panel) {
                    // No requestedBy: a scheduled pass reports only what stops sales. See the job.
                    SyncPanelNodesJob::dispatch($panel->id);
                    $dispatched++;
                }
            });

        $this->info("Dispatched {$dispatched} panel node syncs.");

        return self::SUCCESS;
    }
}
