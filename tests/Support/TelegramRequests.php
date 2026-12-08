<?php

namespace Tests\Support;

use Psr\Http\Message\RequestInterface;

/**
 * Reads what the bot sent to Telegram, whichever body shape Nutgram used.
 *
 * Nutgram sends most methods as a JSON body and a few as multipart/form-data — uploads always, and
 * since 4.50.3 also editMessageText, sendPoll and sendRichMessage. Tests that json_decode()d a request
 * body broke on the multipart ones; they go through here instead.
 *
 *  - decode(): the fields as an array, the same for both shapes (a JSON-encoded reply_markup, entities
 *    and the like decoded back to arrays). File parts are left out.
 *  - raw(): the body as a string for substring assertions. A JSON body is returned untouched; a
 *    multipart body of one of the methods that USED to be JSON is rendered as the JSON it replaced, so
 *    `'"callback_data":"x"'` and `\uXXXX`-escaped Persian keep matching. Real uploads (a file part, or
 *    a method that was always multipart) are returned as they are.
 */
final class TelegramRequests
{
    /** Methods that were requestJson before nutgram 4.50.3 and are multipart now. */
    private const WAS_JSON = ['editMessageText', 'editEphemeralMessageText', 'sendPoll', 'sendRichMessage'];

    /** Fields Nutgram JSON-encodes into a string when it sends a multipart body. */
    private const ENCODED = ['reply_markup', 'entities', 'link_preview_options', 'rich_message', 'options',
        'explanation_entities', 'question_entities', 'reply_parameters', 'caption_entities', 'media'];

    /** @return array<string,mixed> */
    public static function decode(?RequestInterface $request): array
    {
        if ($request === null) {
            return [];
        }

        $body = (string) $request->getBody();
        $type = $request->getHeaderLine('Content-Type');

        if (preg_match('#multipart/form-data;\s*boundary="?([^";]+)"?#i', $type, $m) !== 1) {
            $decoded = json_decode($body, true);

            return is_array($decoded) ? $decoded : [];
        }

        $fields = [];
        foreach (explode('--'.$m[1], $body) as $part) {
            if (! str_contains($part, 'Content-Disposition') || ! str_contains($part, "\r\n\r\n")) {
                continue;
            }
            [$headers, $value] = explode("\r\n\r\n", $part, 2);
            if (preg_match('/name="([^"]*)"/', $headers, $n) !== 1 || str_contains($headers, 'filename=')) {
                continue;
            }
            $value = preg_replace('/\r\n$/', '', $value) ?? $value;
            $name = $n[1];

            if (in_array($name, self::ENCODED, true)) {
                $json = json_decode($value, true);
                if (is_array($json)) {
                    $fields[$name] = $json;

                    continue;
                }
            }
            // The ids a JSON body carries as numbers; everything else stays the string it was sent as.
            $isId = in_array($name, ['chat_id', 'message_id', 'message_thread_id', 'user_id'], true)
                && preg_match('/^-?\d{1,15}$/', $value) === 1;
            $fields[$name] = $isId ? (int) $value : $value;
        }

        return $fields;
    }

    /** The body for string assertions — see the class comment. */
    public static function raw(?RequestInterface $request): string
    {
        if ($request === null) {
            return '';
        }

        $body = (string) $request->getBody();
        if (! str_contains($request->getHeaderLine('Content-Type'), 'multipart/form-data')) {
            return $body;
        }

        $path = trim($request->getUri()->getPath(), '/');
        $method = ($slash = strrpos($path, '/')) === false ? $path : substr($path, $slash + 1);
        if ($method === '') {
            $method = (string) $request->getUri();   // the fake client's base_uri is empty: the URI IS the method
        }
        if (! in_array($method, self::WAS_JSON, true) || str_contains($body, 'filename=')) {
            return $body;
        }

        return (string) json_encode(self::decode($request), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** `raw()` for a getRequestHistory() entry (which may have no request on a transport error). */
    public static function rawOf(array $entry): string
    {
        return self::raw($entry['request'] ?? null);
    }

    /** `decode()` for a getRequestHistory() entry. */
    public static function decodeOf(array $entry): array
    {
        return self::decode($entry['request'] ?? null);
    }
}
