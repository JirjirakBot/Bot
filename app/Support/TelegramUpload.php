<?php

namespace App\Support;

/**
 * How long one document upload to Telegram may take.
 *
 * The bot's HTTP client gives up after `services.telegram.timeout` (30 s) — right for a message,
 * hopeless for a 45 MB document over a proxied link out of Iran. Every large shop export died at its
 * first part, and the database backup's off-server copy stopped arriving with nothing but a line in
 * the log. So a document upload gets its own budget, passed as `clientOpt: ['timeout' => …]`: the
 * file at 128 KB/s, plus a minute for the connection and Telegram's own processing, capped at
 * fifteen minutes so a stalled link cannot hold a worker for an hour.
 */
final class TelegramUpload
{
    private const BYTES_PER_SECOND = 131072;

    private const BASE_SECONDS = 60;

    private const MAX_SECONDS = 900;

    public static function timeout(int $bytes): int
    {
        return min(self::MAX_SECONDS, self::BASE_SECONDS + (int) ceil(max(0, $bytes) / self::BYTES_PER_SECOND));
    }

    /** @return array{timeout:int} the Guzzle options for uploading `$bytes` */
    public static function options(int $bytes): array
    {
        return ['timeout' => self::timeout($bytes)];
    }
}
