<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the tenant named by the route's `{slug}` for the duration of the request, so the global
 * TenantScope narrows customer data to that shop.
 *
 * One middleware rather than a wrapper inside each of the mini-app's ~20 endpoints — this is the
 * kind of thing that only stays correct if there is exactly one place to get it right.
 *
 * Binding on the slug ALONE is deliberate, and safe. It is not authentication and does not pretend
 * to be: the endpoints still verify Telegram's signed initData, which is what proves who the caller
 * is. All this decides is which tenant's rows the queries are allowed to see, and narrowing to the
 * tenant named in the URL can only ever remove reach, never grant it. An unknown slug binds nothing
 * and behaves exactly as before — the request then fails its own auth check anyway.
 */
class BindTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug');

        $tenant = is_string($slug) && $slug !== ''
            ? Tenant::where('slug', $slug)->first()
            : null;

        return TenantContext::for($tenant, fn () => $next($request));
    }
}
