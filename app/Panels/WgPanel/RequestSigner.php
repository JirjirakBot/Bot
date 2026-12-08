<?php

namespace App\Panels\WgPanel;

/**
 * The HMAC every WGPanel API-key request carries.
 *
 * The panel verifies `hex(HMAC_SHA256(secret, METHOD \n PATH \n TIMESTAMP \n BODY))`, where PATH is
 * the URL path with no query string and BODY the exact bytes on the wire («» for a bodyless call).
 * So the body is serialised ONCE, by the caller, and the same string is both signed and sent — a
 * second json_encode() on the way out is how a signature stops matching over a key order or an
 * escaped slash.
 */
final class RequestSigner
{
    public static function signature(string $secret, string $method, string $path, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', strtoupper($method)."\n".$path."\n".$timestamp."\n".$body, $secret);
    }

    /**
     * The three headers, for a request made now. A retry calls this again: the panel refuses a
     * timestamp more than five minutes off, and a fresh one is what a late retry needs.
     *
     * @return array{X-API-Key: string, X-Timestamp: string, X-Signature: string}
     */
    public static function headers(string $keyId, string $secret, string $method, string $path, string $body, ?int $now = null): array
    {
        $timestamp = (string) ($now ?? now()->getTimestamp());

        return [
            'X-API-Key' => $keyId,
            'X-Timestamp' => $timestamp,
            'X-Signature' => self::signature($secret, $method, $path, $timestamp, $body),
        ];
    }
}
