<?php

namespace App\Logging;

use App\Support\SecretScrubber;
use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Throwable;

/**
 * Log tap: no bot token reaches a log line, whoever wrote it.
 *
 * The Guzzle middleware in BotFactory scrubs Telegram's transport errors at the source; this is the
 * second line, for everything else that may quote a Telegram URL — a raw `Http::get()` of a file
 * link, a caller that interpolates an exception message into its own. It scrubs the message, every
 * string in context and extra, and any exception there (message and trace, previous chain too).
 *
 * Tapped on the leaf channels in config/logging.php; the stack channel collects their processors.
 */
class ScrubSecrets
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(static fn (LogRecord $record): LogRecord => self::process($record));
    }

    public static function process(LogRecord $record): LogRecord
    {
        return $record->with(
            message: SecretScrubber::scrub($record->message),
            context: self::clean($record->context),
            extra: self::clean($record->extra),
        );
    }

    private static function clean(array $values, int $depth = 0): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                is_string($value) => SecretScrubber::scrub($value),
                $value instanceof Throwable => SecretScrubber::throwable($value),
                is_array($value) && $depth < 5 => self::clean($value, $depth + 1),
                default => $value,
            };
        }

        return $values;
    }
}
