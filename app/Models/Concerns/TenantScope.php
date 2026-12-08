<?php

namespace App\Models\Concerns;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Narrows a tenant-owned model to the current tenant, and does nothing at all when there is none.
 *
 * See TenantContext for why an unset context must not filter: crons, queue jobs, the Filament
 * admin and the API all span tenants by design, and a scope that filtered them to
 * nothing would turn every scheduled task into a silent no-op.
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = TenantContext::currentId();

        if ($tenantId === null) {
            return;
        }

        // Qualified with the table name: these models get joined often enough
        // (accounts↔orders, tickets↔bot_users) that a bare `tenant_id` would go
        // ambiguous the first time somebody adds a join.
        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
