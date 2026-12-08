<?php

namespace App\Support;

use App\Models\Account;
use App\Panels\PanelAdapterFactory;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The per-cycle cap a MOVED service gets back at its next reset — «تغییر لوکیشن» × «نوع ریست حجم».
 *
 * A location change rebuilds the service on the target with the REMAINING volume as its cap, so the
 * customer cannot farm a fresh allowance by moving. On a plan whose volume refills every cycle that
 * leftover cap became permanent: the panel's reset clears the usage and keeps the small cap, so a
 * «۵۰ گیگ ماهانه» moved with 10 GB left refilled to 10 GB every month after, and an exhausted one to
 * the 0.001 GB token cap. Only a renewal ever put it back.
 *
 * So the move keeps the leftover for THIS cycle and stamps what the cycle cap is (`cycle_cap_gb`, the
 * cap the service had before the move, route coefficient applied) and when the new panel's cycle next
 * turns over (`cycle_cap_at`, one cycle from the move — the panel counts its cycle from the account's
 * creation, which is the move). `bot:restore-cycle-caps` writes the cap back once that moment passes.
 * Anything the customer bought on top in the meantime (`➕ حجم`) is kept on top of it
 * (`cycle_cap_base` is the leftover cap the extra is measured from). A renewal that sets the cap
 * itself drops the stamp.
 */
final class CycleCap
{
    public const CAP = 'cycle_cap_gb';

    public const AT = 'cycle_cap_at';

    public const BASE = 'cycle_cap_base';

    /** One cycle after `$from`, in the shop's clock (Asia/Tehran), or null for a non-periodic strategy. */
    public static function boundary(?string $strategy, Carbon $from): ?Carbon
    {
        $at = $from->copy()->setTimezone((string) config('app.timezone'));

        return match (ResetStrategy::normalize($strategy)) {
            ResetStrategy::DAY => $at->addDay(),
            ResetStrategy::WEEK => $at->addWeek(),
            ResetStrategy::MONTH => $at->addMonthNoOverflow(),
            ResetStrategy::YEAR => $at->addYearNoOverflow(),
            default => null,
        };
    }

    /**
     * The meta a moved service carries. `$fullGb` is the cycle's cap, `$carriedGb` what it was rebuilt
     * with. Nothing is stamped when there is nothing to give back (no cycle, unlimited, not shrunk).
     *
     * @param  array<string,mixed>  $meta
     * @return array<string,mixed>
     */
    public static function stamp(array $meta, ?string $strategy, float $fullGb, float $carriedGb, Carbon $movedAt): array
    {
        unset($meta[self::CAP], $meta[self::AT], $meta[self::BASE]);
        $at = self::boundary($strategy, $movedAt);
        if ($at === null || $fullGb <= 0 || $carriedGb + 0.0005 >= $fullGb) {
            return $meta;
        }

        return array_merge($meta, [
            self::CAP => round($fullGb, 3),
            self::AT => $at->toIso8601String(),
            self::BASE => round($carriedGb, 3),
        ]);
    }

    /** @param  array<string,mixed>  $meta */
    public static function forget(array $meta): array
    {
        unset($meta[self::CAP], $meta[self::AT], $meta[self::BASE]);

        return $meta;
    }

    public static function due(Account $account, ?Carbon $now = null): bool
    {
        $at = $account->meta[self::AT] ?? null;
        if (! is_string($at) || $at === '' || ! isset($account->meta[self::CAP])) {
            return false;
        }
        try {
            return Carbon::parse($at)->lte($now ?? now());
        } catch (Throwable) {
            return false;
        }
    }

    /** The cap to write: the cycle's, plus whatever was bought on top of the leftover since the move. */
    public static function target(Account $account): float
    {
        $cap = (float) ($account->meta[self::CAP] ?? 0);
        $base = (float) ($account->meta[self::BASE] ?? 0);
        $extra = max(0.0, (float) ($account->data_limit_gb ?? 0) - $base);

        return round($cap + $extra, 3);
    }

    /** Write the cap back on the panel and on the row. False (and the stamp kept, for the next run) on failure. */
    public static function restore(Account $account, PanelAdapterFactory $factory): bool
    {
        if (! self::due($account) || ! $account->panel || ! $account->external_id) {
            return false;
        }
        // An unlimited service (a renewal made it so, or an admin) has nothing to be given back.
        if ((float) ($account->data_limit_gb ?? 0) <= 0) {
            $account->update(['meta' => self::forget($account->meta ?? [])]);

            return false;
        }

        $target = self::target($account);
        try {
            $result = $factory->make($account->panel)->setDataLimit((string) $account->external_id, $target);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        $account->update([
            'data_limit_gb' => $result->dataLimitGb ?? $target,
            'meta' => array_merge(self::forget($account->meta ?? []), ['traffic_alerts' => []]),
        ]);

        return true;
    }
}
