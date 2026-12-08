<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use Illuminate\Console\Command;
use Throwable;

/**
 * READ-ONLY: which live accounts on a panel does the panel itself not know?
 *
 * Asks the panel about every active/limited account the bot has on it, in pages, and lists the ones
 * the panel answered «not here» about — separately from the ones it could not be asked about at all,
 * which prove nothing. Writes nothing, deletes nothing, touches no strike count: it exists so an
 * operator can see a migration's ghosts (services imported for accounts the panel never held) before
 * deciding what to do about them.
 */
class PanelOrphansCommand extends Command
{
    protected $signature = 'bot:panel-orphans
        {panel : Panel id}
        {--limit=50 : How many orphans to list by name}';

    protected $description = 'Report (read-only) live accounts on a panel that the panel does not know';

    public function handle(PanelAdapterFactory $factory): int
    {
        $panel = Panel::find((int) $this->argument('panel'));
        if (! $panel) {
            $this->error('No such panel.');

            return self::FAILURE;
        }

        try {
            $adapter = $factory->make($panel);
        } catch (Throwable $e) {
            $this->error('Cannot build the adapter: '.$e->getMessage());

            return self::FAILURE;
        }

        $asked = 0;
        $found = 0;
        $orphans = [];
        $unreadable = 0;

        Account::where('panel_id', $panel->id)
            ->whereIn('status', ['active', 'limited'])
            ->whereNotNull('external_id')
            ->where('external_id', '!=', '')
            ->select(['id', 'external_id', 'expires_at', 'last_sync_at', 'meta'])
            ->chunkById(500, function ($accounts) use ($adapter, &$asked, &$found, &$orphans, &$unreadable): void {
                $ids = $accounts->pluck('external_id')->all();
                $results = $adapter->getAccounts($ids);
                $failed = array_fill_keys($adapter->unreadable(), true);

                foreach ($accounts as $account) {
                    $asked++;
                    if (isset($results[$account->external_id])) {
                        $found++;
                    } elseif (isset($failed[$account->external_id])) {
                        $unreadable++;
                    } else {
                        $orphans[] = $account;
                    }
                }
            });

        $this->info(sprintf(
            'panel #%d «%s»: asked %d, on the panel %d, NOT on the panel %d, could not be read %d.',
            $panel->id, $panel->name, $asked, $found, count($orphans), $unreadable,
        ));

        if ($found === 0 && $asked > 0) {
            $this->warn('The panel described none of them — that is more likely a dead token or an unreachable panel than '
                .'that many deletions. Treat the list below with suspicion.');
        }

        $rows = array_map(fn (Account $a) => [
            $a->id,
            $a->external_id,
            $a->expires_at?->toDateTimeString() ?? '—',
            $a->last_sync_at?->toDateTimeString() ?? 'never',
            ! empty($a->meta['unverified_import']) ? 'yes' : '',
        ], array_slice($orphans, 0, max(0, (int) $this->option('limit'))));

        if ($rows !== []) {
            $this->table(['account', 'external_id', 'expires_at', 'last synced', 'unconfirmed import'], $rows);
        }

        return self::SUCCESS;
    }
}
