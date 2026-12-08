<?php

namespace App\Console\Commands;

use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\Panel;
use Illuminate\Console\Command;

/**
 * Reconciles local accounts with the panels:
 *  1. auto-expires accounts whose expiry has passed (panel-independent, cheap, one UPDATE);
 *  2. fans out one SyncPanelAccountsJob per active panel so the panels are polled in parallel.
 *
 * Step 2 used to run inline: a single global list of `--limit` accounts, polled one after another
 * in this one process. A shop with 10 000 services needed 50 half-hourly runs — 25 hours — to
 * complete one pass, so "my usage is wrong" and late quota warnings were guaranteed at scale.
 * Per-panel jobs on the `sync` queue turn that into the slowest single panel, not the sum.
 */
class SyncAccountsCommand extends Command
{
    protected $signature = 'bot:sync-accounts
        {--limit=500 : Max accounts to pull per PANEL per run}
        {--panel= : Sync only this panel id}
        {--spread : Only the panels whose minute of the cycle this is (the schedule runs it every minute)}';

    protected $description = 'Auto-expire accounts and fan out per-panel traffic/status syncs';

    /** Every panel is swept once per this many minutes. */
    public const CYCLE_MINUTES = 10;

    /**
     * …and the panels' starts are spread over the first this-many minutes of the cycle.
     *
     * Every panel used to be dispatched in the same second, so each cycle began with a spike: on
     * production the load reached 4.27 on two cores at the quarter hour, ten syncs queued for a
     * minute, and webhooks and paid-order provisioning waited for CPU behind them. Spreading the
     * starts is the same work and the same freshness without the spike.
     *
     * By MINUTE, from a schedule that runs every minute, rather than by queue delay: a delayed job is
     * invisible to Horizon's autoscaler and only moves to the ready list when a worker pops — so with
     * the `sync` pool at its one-worker floor, every panel coming due during a long run waited behind
     * it. A job dispatched in its own minute is on the ready list at once, and the pool scales for it.
     *
     * Each panel's minute is FIXED (cycleSlot()), never «its place in today's list»: a panel added or
     * removed would shift everyone's place, and a panel moved later would go longer than one cycle
     * between two syncs. A fixed slot keeps every panel exactly one cycle apart, whatever else changes.
     */
    public const SPREAD_MINUTES = 5;

    /** This panel's minute within the cycle: stable per panel, evenly spread over panel ids. */
    public static function cycleSlot(int $panelId): int
    {
        // The golden-ratio sequence: consecutive ids land far apart, so a shop's three panels (usually
        // consecutive ids) do not start together.
        return (int) floor(fmod($panelId * 0.6180339887498949, 1.0) * self::SPREAD_MINUTES);
    }

    public function handle(): int
    {
        // 1) Cheap, panel-independent auto-expire — one UPDATE, no API calls. On every run, so every
        // minute from the schedule: a lapsed service reads «منقضی» within a minute, not a cycle.
        $expired = Account::whereIn('status', ['active', 'limited'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            // A service with a reserved renewal is switched to its new period by the panel the moment
            // this one ends; marking it «منقضی» here would flash expired in between.
            // Bounded to a day past the date: a reservation the panel never consumed must not keep
            // a dead service «active» forever.
            ->where(fn ($q) => $q->withoutReservation()->orWhere('expires_at', '<', now()->subDay()))
            ->update(['status' => 'expired']);

        // 2) One job per panel, so N panels sync concurrently across the sync workers. Scheduled
        // (--spread): only the panels whose minute of the cycle this is. By hand: every panel, now.
        $limit = max(1, (int) $this->option('limit'));
        $minute = (int) now()->format('i') % self::CYCLE_MINUTES;
        $spread = (bool) $this->option('spread') && ! $this->option('panel');
        $dispatched = 0;

        // A panel is only worth polling if its shop is still trading. A suspended tenant's panel
        // is usually a server the tenant already gave up — the DNS record is gone or the accounts
        // were deleted upstream — so syncing it buys nothing and costs a lot: every request waits
        // out a DNS/connect timeout on the bulk queue, the sweep logs a wall of "could not resolve
        // host" and "getAccount 404 User not found", and the notification at the end of the job is
        // sent with a bot token the tenant revoked when they left, which logs a 401 per attempt.
        // MonitorPanelsCommand has always scoped this way; this sweep was the one that did not.
        Panel::where('status', 'active')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'))
            ->when($this->option('panel'), fn ($q) => $q->whereKey((int) $this->option('panel')))
            ->orderBy('id')
            ->chunkById(100, function ($panels) use ($limit, $spread, $minute, &$dispatched) {
                foreach ($panels as $panel) {
                    if ($spread && self::cycleSlot((int) $panel->id) !== $minute) {
                        continue;
                    }
                    SyncPanelAccountsJob::dispatch($panel->id, $limit);
                    $dispatched++;
                }
            });

        $this->info("Auto-expired {$expired}; dispatched {$dispatched} panel syncs (limit {$limit} each).");

        return self::SUCCESS;
    }
}
