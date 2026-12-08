<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * «Is a bulk wallet run still going on this shop?» — asked before another one starts.
 *
 * A mass credit, a mass decrease and a bulk zero each page their audience when their root job RUNS, and apply each
 * customer when that customer's chunk runs. Started back to back, the second pages a shop the first
 * has not finished with: a zero tapped to undo a mass credit whose chunks are still queued sees those
 * wallets at 0, leaves them out, and reports «done» — and the credit then lands on everyone it was
 * meant to take back. The other order is no better: a credit's chunk and a zero's chunk for the same
 * customer run in whichever order the queue picks, so whether the new credit survives is chance.
 *
 * So one at a time per shop, from the confirmation tap to the run's summary. The mark is set by the
 * screen before anything is dispatched (the queue may sit on the root for a while) and lifted by the
 * job when it reports or its root dies. It expires on the jobs' own six-hour horizon, so a run that
 * vanished without either cannot block the shop for longer than the run itself could have lasted.
 */
final class BulkWalletRun
{
    public const CREDIT = 'credit';

    /** «➖ کاهش گروهی»: the same amount taken from each wallet, never below zero. */
    public const DEBIT = 'debit';

    public const ZERO = 'zero';

    /** Mark the shop busy with this run. False when another run already holds it. */
    public static function start(int $tenantId, string $kind, string $batchId): bool
    {
        return Cache::add(self::key($tenantId), ['kind' => $kind, 'batch' => $batchId], now()->addHours(6));
    }

    /** The run holding the shop — `kind` is CREDIT, DEBIT or ZERO — or null when none is. */
    public static function running(int $tenantId): ?array
    {
        $run = Cache::get(self::key($tenantId));

        return is_array($run) ? $run : null;
    }

    /** Lift the mark — only this run's: a stale job must not release a newer run's hold. */
    public static function finish(int $tenantId, string $batchId): void
    {
        if ((self::running($tenantId)['batch'] ?? null) === $batchId) {
            Cache::forget(self::key($tenantId));
        }
    }

    /** What the admin is told when a run is refused because another holds the shop. */
    public static function busyMessage(array $run): string
    {
        return match ($run['kind'] ?? '') {
            self::ZERO => '⏳ یک «صفر کردن همگانی کیف پول» هنوز در حال اجراست. بعد از رسیدن گزارشش دوباره امتحان کنید.',
            self::DEBIT => '⏳ یک «کاهش گروهی کیف پول» هنوز در حال اجراست. بعد از رسیدن گزارشش دوباره امتحان کنید.',
            default => '⏳ یک «افزایش گروهی کیف پول» هنوز در حال اجراست. بعد از رسیدن گزارشش دوباره امتحان کنید.',
        };
    }

    private static function key(int $tenantId): string
    {
        return "wallet-bulk-run:{$tenantId}";
    }
}
