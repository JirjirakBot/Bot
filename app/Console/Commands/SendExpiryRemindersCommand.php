<?php

namespace App\Console\Commands;

use App\Jobs\SendExpiryRemindersJob;
use App\Models\Account;
use Illuminate\Console\Command;

/**
 * Notify customers as a service approaches expiry.
 *
 * This command no longer sends anything. It finds the tenants that have a service expiring in the
 * reminder window and dispatches one SendExpiryRemindersJob each, so shops remind IN PARALLEL
 * across the bulk workers. Sending inline here made the whole reminder throughput one
 * tenant's ~28 messages/second — Telegram's budget is per bot, but the loop was cross-tenant and
 * serial — and held the scheduler tick for the duration, delaying every other cron behind it.
 *
 * Reminders fire at 3 days, 1 day, and on the expiry day; each offset is sent at most once
 * (tracked in meta.reminders_sent) and the set is reset on renewal so a renewed service gets
 * reminded again next cycle. That logic lives in the job.
 */
class SendExpiryRemindersCommand extends Command
{
    protected $signature = 'bot:expiry-reminders {--tenant= : Only this tenant id}';

    protected $description = 'Fan out per-tenant expiry reminder runs';

    public function handle(): int
    {
        // One indexed DISTINCT over the reminder window, so nothing account-shaped is loaded here.
        // (status, expires_at) serves the range; the tenant list is tiny by comparison.
        $tenantIds = Account::query()
            ->forActiveTenant()
            // `limited` too: a service whose volume ran out still runs out of TIME, and its owner is
            // the one most likely to renew when told.
            ->whereIn('status', ['active', 'limited'])
            // A reserved renewal starts by itself when this period ends: nothing to remind about.
            ->withoutReservation()
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addDays(3)])
            ->when($this->option('tenant'), fn ($q) => $q->where('tenant_id', (int) $this->option('tenant')))
            ->distinct()
            ->orderBy('tenant_id')
            ->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            SendExpiryRemindersJob::dispatch((int) $tenantId);
        }

        $this->info("Dispatched expiry reminder runs for {$tenantIds->count()} tenants.");

        return self::SUCCESS;
    }
}
