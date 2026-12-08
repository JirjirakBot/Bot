<?php

namespace App\Bot\Kernel;

use BackedEnum;
use JsonSerializable;
use Throwable;

/**
 * One reading of an outgoing Telegram request, whichever body shape Nutgram chose for it.
 *
 * Nutgram hands `beforeApiRequest` either `['json' => [...fields]]` (requestJson: sendMessage,
 * answerCallbackQuery, …) or `['multipart' => [['name' => …, 'contents' => …], …]]` (requestMultipart:
 * uploads, and — from 4.50.3 — every editMessageText, for its `rich_message` field). In the multipart
 * shape an object or array field has already been JSON-encoded to a string, and a file is a part with a
 * `filename`. A hook that only knows the first shape silently stops working on whatever moved to the
 * second, so the hooks read and write through this instead.
 *
 * fields() gives a flat name => value map: the json array as-is, or the multipart's NON-file parts with
 * a JSON-encoded `reply_markup` decoded back to an array. withFields() writes a map back into the same
 * shape; it never touches a part that carries a `filename`.
 */
final class OutgoingRequest
{
    /**
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>|null null when the request is neither shape
     */
    public static function fields(array $request): ?array
    {
        if (isset($request['json']) && is_array($request['json'])) {
            return $request['json'];
        }

        if (isset($request['multipart']) && is_array($request['multipart'])) {
            $flat = [];
            foreach ($request['multipart'] as $part) {
                if (is_array($part) && isset($part['name']) && ! isset($part['filename'])) {
                    $flat[(string) $part['name']] = $part['contents'] ?? null;
                }
            }

            if (is_string($flat['reply_markup'] ?? null)) {
                $decoded = json_decode($flat['reply_markup'], true);
                if (is_array($decoded)) {
                    $flat['reply_markup'] = $decoded;
                }
            }

            return $flat;
        }

        return null;
    }

    /**
     * Write `$fields` back into `$request`, in the shape it arrived in.
     *
     * Multipart: existing non-file parts are updated by name, parts whose field is gone are dropped,
     * new fields are appended; arrays and JSON-serialisable objects are encoded as Nutgram would.
     *
     * @param  array<string,mixed>  $request
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    public static function withFields(array $request, array $fields): array
    {
        if (isset($request['json']) && is_array($request['json'])) {
            $request['json'] = $fields;

            return $request;
        }

        if (isset($request['multipart']) && is_array($request['multipart'])) {
            $parts = [];
            foreach ($request['multipart'] as $part) {
                $name = is_array($part) ? (string) ($part['name'] ?? '') : '';
                if ($name === '' || isset($part['filename'])) {
                    $parts[] = $part;   // a file, or something we do not understand: untouched

                    continue;
                }
                if (! array_key_exists($name, $fields)) {
                    continue;           // the hook removed this field
                }
                $part['contents'] = self::encode($fields[$name]);
                $parts[] = $part;
                unset($fields[$name]);
            }
            foreach ($fields as $name => $value) {
                if ($value !== null) {
                    $parts[] = ['name' => (string) $name, 'contents' => self::encode($value)];
                }
            }
            $request['multipart'] = $parts;
        }

        return $request;
    }

    private static function encode(mixed $value): mixed
    {
        if (is_array($value) || $value instanceof JsonSerializable) {
            try {
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return '';
            }
        }

        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
