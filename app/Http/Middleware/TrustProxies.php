<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Decides whose `X-Forwarded-*` headers we believe.
 *
 * This is a security boundary, not plumbing. Whatever is trusted here determines what
 * `request()->ip()` returns, and that value keys every IP rate limit in the app — including
 * Filament's five-attempts-per-minute login throttle on /admin and /reseller, and the throttle on
 * the payment callback. Trust the wrong thing and the caller picks its own bucket: rotate
 * X-Forwarded-For per request and there is effectively no limit left to hit.
 *
 * It was previously `trustProxies(at: '*')` — every caller trusted — set so that Laravel would see
 * requests as HTTPS and generate `https://` callback URLs for the payment providers (they reject a
 * plain-http IPN target, or follow a redirect and lose the POST body). That reason is real, so the
 * fix is to keep trusting the actual upstream while no longer trusting whoever happens to connect.
 *
 * The list is read from config at REQUEST time rather than pinned in bootstrap/app.php, because
 * that closure runs before the config repository exists — and reading `env()` there instead would
 * silently return null under `php artisan config:cache`, which the production entrypoint runs. That
 * would leave the app trusting nothing, back to http:// callback URLs and broken payments.
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        $proxies = trim((string) config('app.trusted_proxies', ''));

        // Empty means "no proxy in front": trust no forwarded header at all. The parent has already
        // reset the trusted set, so an empty array simply leaves it that way.
        return $proxies === '' ? [] : $proxies;
    }
}
