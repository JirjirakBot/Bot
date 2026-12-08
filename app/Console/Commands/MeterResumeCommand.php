<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\MeteredBilling;
use Illuminate\Console\Command;

/**
 * Put metered services back on once the wallet behind them can pay again.
 *
 * Billing itself rides the panel sync, where fresh usage already is. Resuming cannot: a suspended
 * account is `status = 'disabled'`, which is exactly the set that sync deliberately does not pull —
 * there is no new usage on a service that is switched off at the panel, and re-reading it every half
 * hour would be a request spent to learn nothing.
 *
 * So this is the other half, and it is a different question: not «what did they use» but «can they
 * start again». It runs on the schedule a customer's patience is measured in rather than the one a
 * traffic counter is, because the person waiting has just paid and is watching a dead connection.
 */
class MeterResumeCommand extends Command
{
    protected $signature = 'bot:meter {--limit=500 : Max suspended services to consider per run}';

    protected $description = 'Reconnect metered services whose wallet can cover what they owe';

    public function handle(MeteredBilling $billing): int
    {
        $resumed = 0;
        $considered = 0;

        // No outer limit(): chunkById applies its own per-chunk limit and silently replaces one,
        // so `--limit` looked honoured and was not. The cap is enforced in the loop instead, where
        // it can actually stop the walk.
        $cap = max(1, (int) $this->option('limit'));

        Account::with(['tenant', 'botUser', 'panel', 'order.plan'])
            ->forActiveTenant()
            ->where('metered_suspended', true)
            // Nothing in the wallet, nothing to resume on — and those were most suspended services,
            // so as the first `cap` considered they were the whole run, and a customer who DID top
            // up, with a higher id, waited on it. The exact «can they pay» is still asked below.
            ->whereHas('botUser', fn ($q) => $q->where('wallet_balance', '>', 0))
            ->orderBy('id')
            ->chunkById(100, function ($accounts) use ($billing, $cap, &$resumed, &$considered) {
                foreach ($accounts as $account) {
                    if ($considered >= $cap) {
                        return false;   // stop the walk, not just this chunk
                    }
                    // Asked per account rather than filtered in SQL: «can they pay» is the debt they
                    // already owe against their balance, and the debt is arithmetic over two byte
                    // counters and a rate that may live on the plan or on the shop.
                    if (! $account->tenant?->switch('cron_meter', true)) {
                        continue;
                    }
                    $considered++;
                    if ($billing->resume($account)) {
                        $resumed++;
                    }
                }
            });

        $this->info("Considered {$considered} suspended metered services; resumed {$resumed}.");

        return self::SUCCESS;
    }
}
