<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * How often the market rates are read — about once a minute, never on a fixed beat.
 *
 * The scheduler wakes every few seconds and asks claim(); the answer is yes only once the gap the
 * previous yes drew has passed, and every yes draws a new gap at random between MIN and MAX. So the
 * dollar is read roughly every 65 seconds — 50 one time, 78 the next — and the exchanges see no
 * clockwork in the requests. The gap is drawn on the CLAIM, not when the fetch finishes, so a slow or
 * failed read waits its turn like any other rather than being retried at once.
 *
 * Kept in the cache: one scheduler process per install reads it, and losing it (a flushed cache) only
 * costs one early read.
 */
final class RateCadence
{
    /** The dollar from the tether books: the price every dollar-priced product follows. */
    public const USD = 'usd';

    /** TON: only supplier costs follow it, so it keeps the old five-minute pace. */
    public const TON = 'ton';

    /** The bonbast.com scrape, the fallback: never more than its own twelve times an hour. */
    public const BONBAST = 'bonbast';

    /** @var array<string, array{0:int,1:int}> seconds between two reads: [min, max] */
    public const GAPS = [
        self::USD => [50, 80],
        self::TON => [270, 330],
        self::BONBAST => [300, 360],
    ];

    private const PREFIX = 'rate-cadence:';

    /**
     * Is it time to read `$source`? A yes also books the next read, so two callers cannot both get one.
     */
    public static function claim(string $source): bool
    {
        [$min, $max] = self::GAPS[$source] ?? [300, 300];
        $key = self::PREFIX.$source;
        $now = now()->getTimestamp();

        if ($now < (int) Cache::get($key, 0)) {
            return false;
        }

        Cache::put($key, $now + random_int($min, $max), now()->addSeconds($max * 2));

        return true;
    }

    /** When `$source` may next be read, as a unix timestamp — 0 when nothing is booked. For tests and the admin. */
    public static function nextAt(string $source): int
    {
        return (int) Cache::get(self::PREFIX.$source, 0);
    }

    /** Forget the booking, so the next claim() says yes. */
    public static function reset(string $source): void
    {
        Cache::forget(self::PREFIX.$source);
    }
}
