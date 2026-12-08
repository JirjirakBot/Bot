<?php

namespace App\Console\Commands;

use App\Jobs\BroadcastMessageJob;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\MaintenanceSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Announces a planned-maintenance window to customers once when it starts and once when it ends,
 * via the rate-limited broadcast job. The window itself is configured by the admin
 * (branding['maintenance']); this only handles the one-time start/end announcements.
 */
class AnnounceMaintenanceCommand extends Command
{
    protected $signature = 'bot:maintenance-notify';

    protected $description = 'Announce planned-maintenance start/end to customers';

    public function handle(): int
    {
        $announced = 0;

        Tenant::where('status', 'active')->whereNotNull('bot_token')->chunkById(50, function ($tenants) use (&$announced) {
            foreach ($tenants as $tenant) {
                // A reseller bot whose seller is suspended is suspended too; its own row still reads active.
                if (! $tenant->isOperational()) {
                    continue;
                }
                $m = MaintenanceSettings::forTenant($tenant);
                if (! $m['active'] || ! $m['starts_at'] || ! $m['ends_at'] || ! $tenant->switch('bot', true)) {
                    continue;
                }
                $start = Carbon::parse($m['starts_at']);
                $end = Carbon::parse($m['ends_at']);

                // Stamped BEFORE the broadcast is queued: a save that failed after the dispatch left the
                // notice unannounced, and every five minutes the whole customer base got it again.
                // A dispatch that FAILS hands the stamp back (announce()), so the next run tries again.
                // One shop at a time: a queue that refused one dispatch must not leave every shop after
                // it unannounced.
                try {
                    if ($start->lte(now()) && $end->gt(now()) && ! $m['announced_start']) {
                        $this->announce($tenant, ['announced_start' => true], ['announced_start' => false],
                            "🛠 اطلاعیه تعمیرات\n━━━━━━━━━━━━━━\n".$m['message']."\n\n⏳ پایان تقریبی: ".Jalali::date($end));
                        $announced++;
                    } elseif ($end->lte(now()) && $m['announced_start'] && ! $m['announced_end']) {
                        // Mark ended and deactivate so it isn't reconsidered.
                        $this->announce($tenant, ['announced_end' => true, 'active' => false], ['announced_end' => false, 'active' => true],
                            "✅ پایان تعمیرات\n━━━━━━━━━━━━━━\nتعمیرات به پایان رسید و سرویس‌ها به‌طور کامل در دسترس هستند. ممنون از صبوری‌تان 🙏");
                        $announced++;
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        $this->info("Maintenance announcements dispatched: {$announced}.");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, bool>  $stamp  written before the dispatch
     * @param  array<string, bool>  $undo  written back if the dispatch throws
     */
    private function announce(Tenant $tenant, array $stamp, array $undo, string $message): void
    {
        MaintenanceSettings::save($tenant, $stamp);
        try {
            $this->broadcast($tenant, $message);
        } catch (Throwable $e) {
            MaintenanceSettings::save($tenant->fresh() ?? $tenant, $undo);

            throw $e;
        }
    }

    private function broadcast(Tenant $tenant, string $message): void
    {
        // Every non-banned customer == the 'all' segment, paged by the job.
        dispatch(new BroadcastMessageJob($tenant->id, [], $message, segment: 'all'));
    }
}
