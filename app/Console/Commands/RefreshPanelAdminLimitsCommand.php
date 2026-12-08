<?php

namespace App\Console\Commands;

use App\Jobs\RefreshPanelAdminLimitsJob;
use App\Models\Panel;
use App\Support\PanelAdminLimits;
use App\Support\SweepScope;
use Illuminate\Console\Command;

/**
 * Every fifteen minutes: read what each PasarGuard panel allows the bot's admin (PanelAdminLimits),
 * so a spent quota closes sales before a customer pays and opens them again once it is raised.
 *
 * Under «📡 مانیتورینگ پنل» like the panel probe. A panel whose shop switched that off keeps its
 * last reading — including a block — until it is switched back on or the panel is tested.
 */
class RefreshPanelAdminLimitsCommand extends Command
{
    protected $signature = 'bot:panel-admin-limits';

    protected $description = 'Read each panel admin\'s quota and limits; stop selling on a panel that refuses writes';

    public function handle(): int
    {
        $shops = SweepScope::tenantIds(fn ($t) => $t->switch('cron_monitor', true));
        $ids = Panel::whereIn('tenant_id', $shops)
            ->whereIn('type', PanelAdminLimits::TYPES)
            ->where('status', 'active')
            ->pluck('id');

        foreach ($ids as $id) {
            RefreshPanelAdminLimitsJob::dispatch((int) $id);
        }
        $this->info('Queued '.count($ids).' panel(s).');

        return self::SUCCESS;
    }
}
