<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Support\EmergencyConfig;
use App\Support\JsonFlag;
use App\Support\SweepScope;
use Illuminate\Console\Command;

/**
 * Proactively hand a small emergency config to customers whose service just expired and who have
 * no other active service — so they can get online long enough to renew. Once per expired account
 * (meta.emergency_offered) and rate-limited per user by the configured cooldown. Opt-in via the
 * emergency feature being enabled with auto-on-expiry.
 */
class SendEmergencyConfigsCommand extends Command
{
    protected $signature = 'bot:emergency-configs {--limit=300 : Max expired accounts to process per run}';

    protected $description = 'Send an emergency config to recently-expired customers so they can renew';

    public function handle(): int
    {
        // Recently expired, real (non-trial, non-emergency) services.
        //
        // Every exclusion is SQL rather than a filter over the fetched page. An account already
        // offered a lifeline keeps `emergency_offered` for the whole two-day window, and a trial
        // never qualifies at all — so in PHP they were re-fetched every hour, filled the `--limit`
        // page (which `orderBy('id')` hands to the OLDEST rows first), and a shop with more than
        // `limit` expiries in two days offered nothing to anybody new.
        // Only shops that hand these out automatically — decided per shop first. The feature ships
        // off, and as a PHP skip over «the first N» those shops' rows, never stamped, were the page.
        $shops = SweepScope::tenantIds(function ($t) {
            $policy = EmergencyConfig::policyFor($t);

            return $t->bot_token && $t->switch('bot', true) && $policy['enabled'] && $policy['auto_on_expiry'];
        });
        $cap = max(1, (int) $this->option('limit'));

        $accounts = Account::with(['tenant', 'botUser'])
            ->forActiveTenant()
            ->whereIn('tenant_id', $shops)
            ->where('status', 'expired')
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now()->subDays(2), now()])
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->emergency_offered'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->trial'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'meta->emergency'))
            ->lazyById(200);

        $sent = 0;
        foreach ($accounts as $account) {
            if ($sent >= $cap) {
                break;
            }
            $tenant = $account->tenant;
            $user = $account->botUser;
            if (! $tenant?->bot_token || ! $user || $user->is_banned || ! $user->telegram_id) {
                continue;
            }
            if (! $tenant->switch('bot', true)) {
                continue;
            }
            // Source-tenant policy, so a reseller's customers inherit their seller's setting —
            // reading the sub-tenant's own (never-configurable) branding meant this cron silently
            // skipped every reseller customer.
            $settings = EmergencyConfig::policyFor($tenant);
            if (! $settings['enabled'] || ! $settings['auto_on_expiry']) {
                continue;
            }

            // Skip customers who still have a live service — they don't need a lifeline.
            $hasLive = Account::where('tenant_id', $tenant->id)
                ->where('bot_user_id', $account->bot_user_id)
                ->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            if ($hasLive) {
                continue;
            }

            // Mark the account first so a re-run can't double-offer even if issue() races.
            $account->stampMeta(['emergency_offered' => true]);

            $result = EmergencyConfig::issue($tenant, $user);
            if ($result === 'ok') {
                $sent++;
            } elseif ($result === 'unavailable') {
                // No healthy server to build it on right now — the very hour a panel is down is when
                // most customers expire. The claim is handed back so the next run offers it again;
                // a cooldown or a switched-off feature is an answer, and keeps it.
                $account->stampMeta(['emergency_offered' => false]);
            }
        }

        $this->info("Emergency configs issued: {$sent}.");

        return self::SUCCESS;
    }
}
