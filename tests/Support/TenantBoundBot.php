<?php

namespace Tests\Support;

use App\Models\Tenant;
use App\Support\TenantContext;
use SergiX44\Nutgram\Handlers\Handler;
use SergiX44\Nutgram\Nutgram;

/**
 * Makes a bot the suite built behave like the one production builds: every update it handles runs
 * inside `TenantContext::for(<the tenant it was registered for>)`.
 *
 * ── The gap this closes ─────────────────────────────────────────────────────────────────────
 *
 * WebhookController runs each update inside the tenant's context, and that context is what the
 * BelongsToTenant global scope reads. The suite registers handlers with `BotHandlers::register()`
 * and then hands the update to Nutgram itself — `processUpdate()` in some two hundred private
 * dispatch helpers, `run()` in a few — and not one of those entered the context. With no context the
 * scope narrows nothing, so a reseller sub-bot reading its PARENT seller's scoped rows (order-form
 * PlanFields, suppliers, group prices…) without acrossTenants() passed every test and returned
 * nothing in production. The reseller order form shipped broken exactly that way.
 *
 * ── Why here, and why per handler ───────────────────────────────────────────────────────────
 *
 * Every one of those helpers goes through `BotHandlers::register()`, so its end-of-registration seam
 * is the one place that reaches them all without editing two hundred files. The update itself cannot
 * be intercepted — `processUpdate()` is a plain public method on Nutgram's own class — so the context
 * is attached to what the update runs: each registered handler (commands, callbacks, fallback,
 * exception and API-error handlers alike) gets a middleware that enters it. Nutgram attaches handler
 * middleware whether or not `preflight()` ran, which a global middleware would not: most helpers
 * call `processUpdate()` bare, and a global middleware is attached only by `run()`.
 *
 * The same middleware is also appended as the OUTERMOST global middleware, so that when a test does
 * go through `run()`/preflight the ban gate, the master switch and flood control run inside the
 * context too — as they do in production, where the whole `run()` is inside it. Nesting is harmless:
 * TenantContext::for restores the previous value on the way out.
 *
 * Reflection, because Nutgram offers no public way to walk a bot's handlers. It lives here, in the
 * suite, and not in the application: production needs none of this.
 */
final class TenantBoundBot
{
    public static function bind(Nutgram $bot, Tenant $tenant): void
    {
        $enter = static fn (Nutgram $bot, $next) => TenantContext::for($tenant, static fn () => $next($bot));

        (function () use ($enter): void {
            array_walk_recursive($this->handlers, static function ($leaf) use ($enter): void {
                if ($leaf instanceof Handler) {
                    $leaf->middleware($enter);
                }
            });

            // CollectHandlers::middleware() UNSHIFTS, and preflight wraps in list order — so the last
            // element becomes the outermost layer. Appending puts the context outside everything.
            $this->globalMiddlewares[] = $enter;
        })->call($bot);
    }
}
