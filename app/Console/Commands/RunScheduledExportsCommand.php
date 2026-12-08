<?php

namespace App\Console\Commands;

use App\Jobs\ShopExportJob;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Services\ShopExport\ExportGate;
use App\Support\ExportSchedule;
use App\Support\SweepScope;
use Illuminate\Console\Command;
use Throwable;

/**
 * «⏱ بکاپ خودکار» — start the shop exports whose hour has come.
 *
 * Every ten minutes, and cheap when nothing is due: the shops are filtered on their own schedule
 * before anything is read. A due shop gets the same ShopExportJob a tap would start, aimed at the
 * «💾 بکاپ اطلاعات» channel or the full admins' DMs (ExportSchedule::destinations).
 *
 * ── The run is marked BEFORE the job is queued ──────────────────────────────────────────────
 *
 * So a slow job, or a worker restart, cannot make the next tick see the shop as still due and queue
 * a second copy of every customer. A shop whose export is already running (a hand-made one, or the
 * last backup still uploading) is skipped WITHOUT marking: it is due again on the next tick, which is
 * ten minutes late rather than a whole interval.
 */
class RunScheduledExportsCommand extends Command
{
    protected $signature = 'bot:scheduled-exports';

    protected $description = 'Build the shop exports a scheduled backup is due for';

    public function handle(): int
    {
        $started = 0;

        $ids = SweepScope::tenantIds(fn (Tenant $t) => $t->bot_token && ExportSchedule::isDue($t));

        foreach (Tenant::whereIn('id', $ids)->where('status', 'active')->get() as $tenant) {
            // Asked again on the row itself: the scope above is a snapshot, and a shop can be
            // suspended between the two reads.
            if (! $tenant->isOperational() || ! ExportSchedule::isDue($tenant)) {
                continue;
            }

            // One shop's trouble — Redis refusing the lock, a branding row that will not save — is
            // that shop's. The loop goes on; the shops after it would otherwise never get a backup,
            // tick after tick, because the same shop throws first every time.
            try {
                if ($this->start($tenant)) {
                    $started++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("Scheduled exports started: {$started}.");

        return self::SUCCESS;
    }

    /** Queue this shop's backup; false when it is not to be started now (nowhere to send, already running). */
    private function start(Tenant $tenant): bool
    {
        $to = ExportSchedule::destinations($tenant);
        if ($to === []) {
            return false;   // nowhere a customer list may go — no channel and no full admin
        }

        [$owner] = ExportGate::begin($tenant->id, cooldown: false);
        if ($owner === null) {
            return false;   // an export is running right now; the next tick tries again
        }

        $previous = ExportSchedule::forTenant($tenant)['last_run_at'];
        $marked = false;

        try {
            ExportSchedule::markRun($tenant);
            $marked = true;
            $first = array_shift($to);

            ShopExportJob::dispatch(
                $tenant->id,
                (int) $first['chat_id'],
                null,
                $owner,
                null,
                $first['thread_id'],
                $to,
                true,
            );
        } catch (Throwable $e) {
            ExportGate::release($tenant->id, $owner);
            if ($marked) {
                // Nothing was queued, so this interval's backup has not happened: due again next tick.
                ExportSchedule::save($tenant, ['last_run_at' => $previous]);
            }

            throw $e;
        }

        AuditLog::record($tenant->id, 'shop.export.scheduled', null, $tenant, [
            'every_hours' => ExportSchedule::forTenant($tenant)['every_hours'],
            'destinations' => count($to) + 1,
        ]);

        return true;
    }
}
