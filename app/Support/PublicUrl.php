<?php

namespace App\Support;

/**
 * URLs that are handed to something OUTSIDE this server — a payment gateway, Telegram, the seller's
 * phone — and must therefore be reachable from the internet.
 *
 * `route()` builds from APP_URL, which on this stack is the container's own address
 * (http://localhost:8091). That is correct for links rendered inside the app and useless for anything
 * a third party has to call back: a gateway handed a localhost callback simply cannot reach it, so the
 * buyer pays and is then redirected to a dead address, and no confirmation ever arrives.
 *
 * The public host already has a home — TELEGRAM_WEBHOOK_BASE_URL, which every other outward-facing
 * URL in the app is built from (the Telegram webhook, the admin panel link).
 * Payment callbacks were the one place still using route(). Falls back to route() when it is unset,
 * so a deployment where APP_URL *is* the public host keeps working untouched.
 */
class PublicUrl
{
    /** The callback a payment provider redirects the buyer to / posts its webhook to. */
    public static function paymentCallback(string $rail, int|string $paymentId): string
    {
        $base = self::base();

        return $base === ''
            ? route('payments.callback', ['rail' => $rail, 'payment' => $paymentId])
            : "{$base}/payments/callback/{$rail}/{$paymentId}";
    }

    /**
     * The one-tap install hand-off for a client app (see ClientApps).
     *
     * Built from the public base for the same reason payment callbacks are: this URL is tapped on
     * the CUSTOMER's phone, so a container-local APP_URL is not merely wrong, it is unreachable.
     * Callers must check base() !== '' first — there is no sensible localhost fallback for a link
     * that only ever opens on someone else's device.
     */
    public static function installLink(string $app, string $subToken): string
    {
        return self::base()."/i/{$app}/{$subToken}";
    }

    /** The public base URL with no trailing slash, or '' when none is configured. */
    public static function base(): string
    {
        return rtrim((string) config('services.telegram.webhook_base_url'), '/');
    }
}
