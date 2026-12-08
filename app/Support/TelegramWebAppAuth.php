<?php

namespace App\Support;

/**
 * Validates a Telegram Mini-App `initData` string against a bot token
 * (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app).
 * Returns the parsed payload (incl. the `user`) when authentic and fresh, else null.
 */
class TelegramWebAppAuth
{
    /**
     * How long a signed initData stays usable.
     *
     * initData IS the credential for the whole mini-app API — wallet transfers, purchases, tickets
     * — and unlike a session it cannot be revoked. It also travels in a request body that ends up
     * in browser history, proxy logs and crash reports, so the freshness window is the only thing
     * bounding a leaked one. It was a full day; a few hours still comfortably outlives any real
     * session (Telegram re-issues initData each time the app is opened) while cutting the window
     * a stolen payload is worth anything by an order of magnitude.
     */
    public static function maxAge(): int
    {
        return max(60, (int) config('services.telegram.miniapp_max_age', 10800));
    }

    public static function validate(string $initData, string $botToken, ?int $maxAgeSeconds = null): ?array
    {
        $maxAgeSeconds ??= self::maxAge();

        if ($initData === '' || $botToken === '') {
            return null;
        }

        parse_str($initData, $params);
        if (empty($params['hash']) || ! is_string($params['hash'])) {
            return null;
        }

        // Telegram signs flat key=value pairs. `a[]=1` parses to a list, which the data-check-string
        // below would print as «Array to string conversion» — a 500 for an unsigned request.
        foreach ($params as $value) {
            if (! is_string($value)) {
                return null;
            }
        }

        $hash = $params['hash'];
        $signature = $params['signature'] ?? null;
        unset($params['hash']); // 'hash' itself is never part of the data-check-string

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $check = static function (array $p) use ($secretKey): string {
            ksort($p);
            $pairs = [];
            foreach ($p as $key => $value) {
                $pairs[] = $key.'='.$value;
            }

            return hash_hmac('sha256', implode("\n", $pairs), $secretKey);
        };

        // Current Telegram: the Ed25519 `signature` field STAYS in the data-check-string for the
        // HMAC hash. (Excluding it — as an older reading did — makes the hash mismatch and every
        // real Mini-App request fail auth.) Fall back to the signature-excluded form for safety.
        $ok = hash_equals($check($params), $hash);
        if (! $ok && $signature !== null) {
            $withoutSig = $params;
            unset($withoutSig['signature']);
            $ok = hash_equals($check($withoutSig), $hash);
        }

        if (! $ok) {
            return null;
        }

        // Reject stale payloads to blunt replay.
        $authDate = (int) ($params['auth_date'] ?? 0);
        if ($maxAgeSeconds > 0 && (time() - $authDate) > $maxAgeSeconds) {
            return null;
        }

        $user = null;
        if (! empty($params['user'])) {
            $decoded = json_decode((string) $params['user'], true);
            $user = is_array($decoded) ? $decoded : null;
        }

        return ['user' => $user, 'auth_date' => $authDate, 'params' => $params];
    }
}
