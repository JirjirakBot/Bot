<?php

namespace App\Http\Middleware;

use App\Models\Reseller;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a reseller API call from its `panel_token`, and binds the tenant it acts within.
 *
 * The token is the whole credential — there is no session here — and it can spend a credit line, so
 * this checks more than "does the string match a row":
 *
 *  • `api_enabled` must be on. Every reseller who has opened the web panel already holds a valid
 *    panel_token, so matching the token alone would have handed the commerce API to all of them.
 *  • The reseller must be active and unexpired, re-checked on every request rather than trusted
 *    from whenever the integration was set up. A suspended reseller's token stops working
 *    immediately, which is the only behaviour that makes suspension mean anything.
 *
 * It also binds TenantContext to the tenant the reseller operates as, so the global tenant scope
 * (see BelongsToTenant) confines every query this request makes to that shop's own data — the
 * reseller API cannot reach another tenant's customers even if a handler forgets to filter.
 */
class VerifyResellerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->token($request);

        if ($token === null || strlen($token) < 20) {
            return $this->deny('missing_token', 401);
        }

        $reseller = Reseller::query()
            ->whereNotNull('panel_token')
            ->where('panel_token', Reseller::hashPanelToken($token))
            ->with(['ownTenant', 'parentTenant', 'botUser'])
            ->first();

        if (! $reseller) {
            return $this->deny('invalid_token', 401);
        }
        if (! $reseller->api_enabled) {
            return $this->deny('api_disabled', 403);
        }
        if ($reseller->status !== 'active') {
            return $this->deny('reseller_'.$reseller->status, 403);
        }
        if ($reseller->isExpired()) {
            return $this->deny('reseller_expired', 403);
        }
        // The shop they resell for has to be running too. A suspension by the operator (or removal) of the
        // parent is written onto neither the reseller nor their bots, and every purchase here debits
        // credit and builds a service on that shop's panels.
        if (! $reseller->parentTenant?->isOperational()) {
            return $this->deny('shop_inactive', 403);
        }

        $request->attributes->set('reseller', $reseller);

        // The tenant a reseller acts as: their own sub-tenant when they run a white-label bot,
        // otherwise the parent seller they resell for. This is what their orders and customers hang
        // off, so it is also the right scope for the whole request.
        $tenant = $reseller->ownTenant ?? $reseller->parentTenant;
        $request->attributes->set('reseller_tenant', $tenant);

        return TenantContext::for($tenant, fn () => $next($request));
    }

    /** Bearer first (the conventional place), with a header fallback for simpler clients. */
    private function token(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $header = $request->header('X-Reseller-Token');

        return is_string($header) && $header !== '' ? $header : null;
    }

    private function deny(string $error, int $status): Response
    {
        // Deliberately terse. The distinction between "no such token" and "token for a suspended
        // reseller" is useful to a legitimate integrator and useless to anyone guessing, which is
        // why the 401 cases do not say which.
        return response()->json(['error' => $error], $status);
    }
}
