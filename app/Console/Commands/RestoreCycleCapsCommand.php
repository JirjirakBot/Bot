<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Panels\PanelAdapterFactory;
use App\Support\CycleCap;
use Illuminate\Console\Command;

/**
 * Give a moved service its full per-cycle cap back once its first cycle on the new server ends.
 * See Support\CycleCap for why a location change leaves a smaller cap behind.
 *
 * Only active shops (forActiveTenant — a suspended shop's rows keep `status = active`), only services
 * still carrying the stamp; a failed panel write keeps the stamp and is retried on the next run.
 */
class RestoreCycleCapsCommand extends Command
{
    protected $signature = 'bot:restore-cycle-caps {--limit=500 : Max services to restore per run}';

    protected $description = 'Restore the per-cycle data cap of services moved to another location';

    public function handle(PanelAdapterFactory $factory): int
    {
        $restored = 0;
        $cap = max(1, (int) $this->option('limit'));

        Account::with(['panel'])
            ->forActiveTenant()
            ->whereIn('status', ['active', 'limited'])
            ->whereNotNull('panel_id')
            ->whereNotNull('accounts.meta->'.CycleCap::AT)
            // Soonest first. The moment is stored in the shop's own clock with its offset, so the ISO
            // strings sort as the instants do — and a page is never filled by stamps not yet due
            // while a due one waits behind them.
            ->orderBy('accounts.meta->'.CycleCap::AT)
            ->orderBy('id')
            ->limit($cap)
            ->get()
            ->filter(fn (Account $a) => CycleCap::due($a))
            ->each(function (Account $account) use ($factory, &$restored): void {
                if (CycleCap::restore($account, $factory)) {
                    $restored++;
                }
            });

        $this->info("Cycle caps restored: {$restored}.");

        return self::SUCCESS;
    }
}
