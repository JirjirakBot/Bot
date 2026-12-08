<?php

namespace App\Console\Commands;

use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\Panel;
use Illuminate\Console\Command;

/**
 * Notice quickly when a «شروع پس از اولین استفاده» service has actually started.
 *
 * Only the panel witnesses a first connection, so the app finds out by asking. The half-hourly
 * reconciliation sweep does ask — but half an hour is the wrong cadence for this one question. The
 * customer connects, opens the bot to check, and is told their service has not started yet and has no
 * end date. They have every reason to think the purchase is broken, and the support ticket arrives
 * long before the sweep does.
 *
 * So held accounts get their own much shorter cycle. It stays cheap because it is narrow: only
 * accounts still waiting for their first connection, only panels that actually have one, and nothing
 * at all to do — not a single API call — once every service has started. The reconciliation job does
 * the work, in `heldOnly` mode, so the "it started" bookkeeping lives in exactly one place.
 */
class DetectStartedAccountsCommand extends Command
{
    protected $signature = 'bot:detect-started
        {--limit=200 : Max held accounts to check per panel per run}
        {--panel= : Check only this panel id}';

    protected $description = 'Check whether any held service has started, and tell its owner';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        // Panels with at least one account still waiting. A shop that sells nothing on these terms
        // never dispatches a job, so the minute-by-minute schedule costs it nothing.
        $panelIds = Account::query()
            ->where('starts_on_first_use', true)
            ->whereIn('status', ['active', 'limited'])
            ->when($this->option('panel'), fn ($q) => $q->where('panel_id', (int) $this->option('panel')))
            ->distinct()
            ->pluck('panel_id')
            ->filter()
            ->all();

        if ($panelIds === []) {
            $this->info('No services are waiting for a first connection.');

            return self::SUCCESS;
        }

        $dispatched = 0;
        Panel::whereIn('id', $panelIds)->where('status', 'active')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'))
            ->orderBy('id')
            ->chunkById(100, function ($panels) use ($limit, &$dispatched) {
                foreach ($panels as $panel) {
                    SyncPanelAccountsJob::dispatch($panel->id, $limit, heldOnly: true);
                    $dispatched++;
                }
            });

        $this->info("Dispatched {$dispatched} held-account checks (limit {$limit} each).");

        return self::SUCCESS;
    }
}
