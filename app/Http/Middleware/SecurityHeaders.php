<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline response headers for every request, whichever way the app is deployed (built-in HTTPS,
 * behind the owner's nginx, or `artisan serve`) — the web server's own config is not in our hands in
 * the proxy case, so the app says it itself.
 *
 * Deliberately NOT set: X-Frame-Options / frame-ancestors. The Mini App is opened by Telegram Web
 * inside an iframe, and denying framing would break it for every browser user.
 *
 * `setIfMissing` semantics: a controller that sets its own value (the Mini App's `no-referrer`
 * on private downloads) keeps it.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $set = function (string $name, string $value) use ($response): void {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        };

        $set('X-Content-Type-Options', 'nosniff');
        $set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        // Only over HTTPS: HSTS on a plain-http response is ignored by browsers, and sending it from a
        // misconfigured http install would only mislead. No `includeSubDomains` / `preload` — the
        // owner's other sites on the same domain are not ours to pin.
        if ($request->isSecure()) {
            $set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
