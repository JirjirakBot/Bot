<?php

namespace App\Support;

use ReflectionProperty;
use Throwable;

/**
 * Takes the bot token out of text and exceptions before they are logged or shown to anybody.
 *
 * Every Telegram URL carries the token in its path — `…/bot<id>:<secret>/sendMessage`,
 * `…/file/bot<id>:<secret>/photos/…` — and a transport error quotes the URL it failed on. Nutgram
 * redacts only a ConnectException; a timeout or a failed file download arrives with the token intact,
 * and from there it went into laravel.log, orders.meta and the admin's chat.
 */
final class SecretScrubber
{
    private const BOT_TOKEN = '#bot\d+:[A-Za-z0-9_-]+#';

    /**
     * A Google API key in a query string — `…:generateContent?key=AIza…`. A Google API key
     * can travel in a URL, and a timeout quotes the URL it failed on, exactly as Telegram's do.
     */
    private const QUERY_KEY = '#([?&]key=)[^&\s"\'<>]+#';

    public const MASK = 'bot••••';

    public static function scrub(string $text): string
    {
        $text = (string) preg_replace(self::BOT_TOKEN, self::MASK, $text);

        return (string) preg_replace(self::QUERY_KEY, '$1••••', $text);
    }

    public static function contains(string $text): bool
    {
        return preg_match(self::BOT_TOKEN, $text) === 1 || preg_match(self::QUERY_KEY, $text) === 1;
    }

    /**
     * The same exception, with the token scrubbed from its message and from the string arguments of
     * its trace — and the same for every exception in its chain, which a log prints as well.
     *
     * In place rather than rebuilt: the class, code, request and response are what callers catch and
     * read (Nutgram maps a 400/429 from the response it finds on the exception), so none of it may change.
     */
    public static function throwable(Throwable $e): Throwable
    {
        for ($link = $e, $depth = 0; $link !== null && $depth < 10; $link = $link->getPrevious(), $depth++) {
            $base = $link instanceof \Exception ? \Exception::class : \Error::class;

            if (self::contains($link->getMessage())) {
                (new ReflectionProperty($base, 'message'))->setValue($link, self::scrub($link->getMessage()));
            }

            $trace = new ReflectionProperty($base, 'trace');
            $frames = $trace->getValue($link);
            $dirty = false;
            foreach ($frames as $i => $frame) {
                foreach ($frame['args'] ?? [] as $j => $arg) {
                    if (is_string($arg) && self::contains($arg)) {
                        $frames[$i]['args'][$j] = self::scrub($arg);
                        $dirty = true;
                    }
                }
            }
            if ($dirty) {
                $trace->setValue($link, $frames);
            }
        }

        return $e;
    }
}
