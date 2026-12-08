<?php

namespace App\Panels\WgPanel;

/**
 * `X-Jirjirak-Signature: t=<unix>,v1=<hex>` where v1 = hex HMAC-SHA256(secret, t . "." . raw body).
 *
 * The raw bytes are signed, so verification takes the body exactly as it arrived. The comparison is
 * constant-time, and a timestamp more than five minutes from now is refused — a captured delivery cannot
 * be replayed later. During a secret rotation a sender may list several `v1=`; any one that matches counts.
 */
final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function valid(string $secret, ?string $header, string $body, ?int $now = null): bool
    {
        if ($secret === '' || $header === null || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === [] || abs(($now ?? now()->getTimestamp()) - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $ok = false;
        foreach ($signatures as $candidate) {
            $ok = hash_equals($expected, $candidate) || $ok;   // every one compared, no early exit
        }

        return $ok;
    }
}
