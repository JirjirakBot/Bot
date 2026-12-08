<?php

namespace App\Support;

use App\Models\Tenant;
use Closure;

/**
 * Which tenant the current unit of work belongs to — the thing BelongsToTenant's global scope reads.
 *
 * Customer data was isolated by 482 hand-written `where('tenant_id', …)` clauses, most of them
 * inside a single 16k-line file. Every one is a chance to forget, and forgetting once shows one
 * shop's customers, orders or wallet balances inside another shop's bot. That is the one defect
 * class that ends a multi-tenant install, so it should not depend on remembering.
 *
 * ── Why the only public setter takes a callback ──────────────────────────────────────────────
 *
 * A plain `set()` would make this class the very bug it exists to prevent. Under Octane the worker
 * process survives between requests, so a tenant left in a static after one webhook is still there
 * when the NEXT tenant's webhook arrives — and a global scope reading it would then filter tenant
 * B's queries by tenant A, or worse, show A's rows to B. A `finally`-restoring callback makes that
 * unreachable: the value cannot outlive the block that set it, even if the body throws.
 *
 * ── Why «no tenant» means «no filter» ───────────────────────────────────────────────────────
 *
 * Console commands, queue jobs and the Filament admin all operate across the shop and its
 * resellers' bots by design. If an unset context filtered to nothing, every cron would silently do
 * nothing — a far worse and much quieter failure than the leak this guards against. So the scope
 * only ever NARROWS a query that is already running inside a known tenant; it never invents one.
 */
final class TenantContext
{
    private static ?Tenant $current = null;

    /**
     * Run $callback with $tenant as the current tenant, restoring whatever was there before.
     *
     * Nested calls are safe and correct: a reseller sub-bot handling an update inside a parent
     * tenant's context restores the parent on the way out.
     *
     * @template T
     *
     * @param  Closure():T  $callback
     * @return T
     */
    public static function for(?Tenant $tenant, Closure $callback): mixed
    {
        $previous = self::$current;
        self::$current = $tenant;

        try {
            return $callback();
        } finally {
            self::$current = $previous;
        }
    }

    /** The tenant queries are currently scoped to, or null when the work spans tenants. */
    public static function current(): ?Tenant
    {
        return self::$current;
    }

    public static function currentId(): ?int
    {
        return self::$current?->id;
    }

    /**
     * Clear the context unconditionally.
     *
     * Only for a worker boot / test teardown — a safety net for the case where a process died
     * mid-request and left a value behind. Normal code uses for(), which cannot leak.
     */
    public static function flush(): void
    {
        self::$current = null;
    }
}
