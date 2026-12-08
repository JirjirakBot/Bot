<?php

namespace App\Support;

use App\Models\Account;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * «Has this customer already been told?» — answered once, for every sender.
 *
 * A service's reminders are remembered on the account row, under keys that a renewal already knows how to
 * clear (`reminders_sent`: the 3/1/0-day offsets, `traffic_alerts`: 80/95/100/low1g, both reset by
 * ProvisioningService and the sync job when new terms land). The scheduled jobs and the WGPanel webhook
 * both send those same reminders; this is the one place that decides whether one more may go out.
 *
 * What makes it safe to have two senders:
 *   · it runs under a per-account lock, so a poll and a webhook arriving together take turns;
 *   · the stamps are read fresh INSIDE the lock — a copy loaded minutes ago at the top of a sync page
 *     has not seen what the other sender just recorded;
 *   · a stamp is written only for a message that was not refused (the same rule the jobs always had).
 */
final class NoticeLedger
{
    /**
     * @param  string  $bucket  the `meta` key the stamps live under
     * @param  callable(list<mixed>): (array{send: callable(): string, record: list<mixed>, forget?: list<mixed>}|null)  $decide
     *                                                                                                                            given the stamps as they are NOW; null means there is nothing (more) to send. `send` returns
     *                                                                                                                            TelegramSender's outcome, `record` is what is stamped unless it says 'failed', and `forget` what is
     *                                                                                                                            then taken off the list (a state that has ended)
     */
    public static function run(Account $account, string $bucket, callable $decide): bool
    {
        $lock = Cache::lock('notice:'.$account->id, 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return false;   // the other sender is mid-send; it will have recorded it by the next pass
        }

        try {
            $meta = Account::acrossTenants()->whereKey($account->id)->value('meta');
            $stamps = array_values((array) (is_array($meta) ? ($meta[$bucket] ?? []) : []));

            $plan = $decide($stamps);
            if ($plan === null) {
                return false;
            }

            $outcome = ($plan['send'])();
            if ($outcome !== 'failed') {
                $account->stampMeta([$bucket => array_values(array_diff(array_unique([...$stamps, ...$plan['record']], SORT_REGULAR), $plan['forget'] ?? []))]);
            }

            return $outcome === 'sent';
        } finally {
            $lock->release();
        }
    }
}
