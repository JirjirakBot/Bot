<?php

namespace App\Models\Concerns;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Confines a model to the tenant the current request belongs to — automatically, so that a
 * forgotten `where('tenant_id', …)` is a no-op rather than a cross-shop data leak.
 *
 * Applied ONLY to models whose rows always belong to exactly one tenant: a customer, their orders,
 * payments, wallet ledger, tickets. Catalog and configuration models are deliberately NOT scoped —
 * a reseller sub-bot reads its PARENT seller's plans, panels, locations, categories, discount and
 * gift codes through OfferCode::source(), so `tenant_id = current` is the wrong rule there and a
 * scope would empty every reseller's storefront. TenantIsolationTest pins that split down, with a
 * recorded reason per table, so neither half can drift unnoticed.
 *
 * Writes are stamped as well as reads: a create() inside a tenant context that omits tenant_id
 * would otherwise trip the NOT NULL constraint, or land the row on the wrong tenant.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            if ($model->getAttribute('tenant_id') === null && ($id = TenantContext::currentId()) !== null) {
                $model->setAttribute('tenant_id', $id);
            }
        });
    }

    /**
     * Escape hatch for work that legitimately spans tenants from inside a tenant context — a
     * install-level report, or a sub-bot reaching for something its parent owns.
     *
     * Deliberately explicit and grep-able: every call marks a place where isolation was set aside
     * on purpose, and should read that way at the call site.
     */
    public static function acrossTenants(): Builder
    {
        return static::query()->withoutGlobalScope(TenantScope::class);
    }

    /**
     * Restrict to rows whose shop is still trading — for the install-wide scheduled sweeps.
     *
     * A suspended tenant is a shop that stopped paying: its panels are servers the owner has
     * usually already torn down, and its bot token is one they revoked on the way out. Sweeping
     * that tenant's rows costs real time and produces nothing but noise — every panel call waits
     * out a DNS or connect timeout, the panel answers 404 for accounts deleted upstream, and the
     * notification at the end is sent through a dead token and logs a 401. Half-hourly, forever.
     *
     * The trap this closes: these sweeps filter on the ROW's own status (`account.status`,
     * `panel.status`, `order.status`), which stays 'active' when the tenant is suspended. Filtering
     * the row is therefore not the same as filtering the shop, and reads as though it were.
     *
     * Not for anything about the tenant's own lifecycle — reseller-bot status syncs and
     * reactivation must still see suspended tenants, because reaching them is the point.
     *
     * A reseller sub-bot's rows also need its PARENT trading (Tenant::isOperational): the sub-bot
     * sells the parent's servers, and a seller's suspension is not written onto its sub-bots' rows.
     */
    public function scopeForActiveTenant(Builder $query): Builder
    {
        // Two levels up: a sub-bot can run resellers of its own, so a reseller bot may sit under a
        // sub-bot that sits under the shop — and the shop's suspension is on neither row below it.
        return $query->whereHas('tenant', fn (Builder $q) => $q->where('status', 'active')
            ->where(fn (Builder $own) => $own->whereNull('parent_tenant_id')
                ->orWhereHas('parent', fn (Builder $p) => $p->where('status', 'active')
                    ->where(fn (Builder $up) => $up->whereNull('parent_tenant_id')
                        ->orWhereHas('parent', fn (Builder $g) => $g->where('status', 'active'))))));
    }
}
