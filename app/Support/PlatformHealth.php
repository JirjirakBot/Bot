<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * The two questions that decide whether this installation can serve anybody at all.
 *
 * Both were answerable only by hand, which is how a long outage happened with every container
 * reporting «healthy». Once the disk reached 100%, Redis could not append to its AOF, and
 * `stop-writes-on-bgsave-error yes` — the default, and the right default — made it refuse every
 * write command. Cache, session and queue all live in Redis, so every Telegram update failed. The
 * server was up, Docker was up, Octane had not restarted once, and the app container's health probe
 * (`fsockopen` on port 80) went on passing, because the port really was open. Nothing was wrong with
 * anything the install was actually measuring.
 *
 * So this measures the two things that were wrong:
 *
 *   disk()  — the cause. It fills slowly and monotonically, which is what makes it worth an alert
 *             rather than a probe: there are hours of warning if anybody is told.
 *   redis() — the symptom, and the one a health probe must fail on. A PING is answered from memory
 *             by a Redis that is refusing every write, so «is Redis up?» and «can we use Redis?»
 *             are different questions and only the second one matters.
 */
final class PlatformHealth
{
    /** The default the config falls back to. Hours of warning, not minutes. */
    public const DISK_WARN_PERCENT = 85;

    /**
     * Used-percentage at which the server operator is told.
     *
     * Configurable because the right number is a function of how fast this particular installation
     * fills: 85% of a 25 GB disk writing 1 GB a day is three days of warning, and 85% of a 500 GB
     * disk is a fortnight of ignoring it. A default, not a policy.
     */
    public static function diskWarnPercent(): float
    {
        return (float) config('backup.disk_warn_percent', self::DISK_WARN_PERCENT);
    }

    /**
     * How full the filesystem holding the application is.
     *
     * Deliberately measured at the app's own base path rather than at `/`: what matters is the
     * filesystem Redis, MySQL and the log writer are actually writing into, and on a host where
     * `/var/lib/docker` is a separate device that is not `/`.
     *
     * Returns null when the figures cannot be read at all (an open_basedir restriction, a platform
     * without statvfs) — a caller must treat «unknown» as «do not alarm», never as «full».
     *
     * @return array{free:int, total:int, used:int, percent:float}|null
     */
    public static function disk(?string $path = null): ?array
    {
        $path = $path ?: base_path();

        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        if ($free === false || $total === false || $total <= 0) {
            return null;
        }

        $used = (int) $total - (int) $free;

        return [
            'free' => (int) $free,
            'total' => (int) $total,
            'used' => $used,
            'percent' => round($used / $total * 100, 1),
        ];
    }

    /**
     * Is anything load-bearing actually pointed at Redis?
     *
     * The health check below is only worth failing on when the answer is yes. A deployment running
     * the database queue and a file cache is not down because Redis is — and the test suite is
     * exactly such a deployment (array cache, sync queue), so asking unconditionally would make
     * every run depend on a Redis server nobody needs.
     */
    public static function usesRedis(): bool
    {
        return in_array('redis', [
            config('cache.default'),
            config('queue.default'),
            config('session.driver'),
        ], true);
    }

    /**
     * Can Redis actually be WRITTEN to right now?
     *
     * A round trip, not a PING, and that is the whole point: a Redis that has lost its disk answers
     * PING perfectly well and rejects every SET with `MISCONF`. The key is namespaced, tiny and
     * expires on its own, so a probe that dies between the write and the delete leaves nothing
     * behind.
     *
     * Returns null when healthy — which includes «healthy because nothing here uses Redis» — or the
     * reason when not. The reason is what an operator needs: `MISCONF …` names the cause precisely
     * enough to act on without opening a single log.
     */
    public static function redis(): ?string
    {
        if (! self::usesRedis()) {
            return null;
        }

        try {
            Redis::setex('platform:health', 10, (string) time());
            Redis::del('platform:health');
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }

        return null;
    }

    /** «۸.۰ گیگ آزاد از ۲۵ گیگ (۶۶٪ پر)» — the line an operator reads. */
    public static function diskLine(array $disk): string
    {
        return Ui::gb(round($disk['free'] / 1073741824, 1)).' گیگ آزاد از '
            .Ui::gb(round($disk['total'] / 1073741824, 1)).' گیگ ('
            .Num::persian((string) $disk['percent']).'٪ پر)';
    }
}
