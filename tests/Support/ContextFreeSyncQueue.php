<?php

namespace Tests\Support;

use App\Support\TenantContext;
use Illuminate\Queue\SyncQueue;

/**
 * The suite's `sync` queue, run the way production runs a queued job: OUTSIDE any tenant context.
 *
 * Now that every test update runs inside `TenantContext::for($tenant)` (see TenantBoundBot), a job
 * a handler dispatches would, on the sync queue, execute inside that same context — while in
 * production it is picked up by a Horizon worker, a different process in which no tenant is bound
 * and the BelongsToTenant scope narrows nothing. Left alone, the harness would have traded one
 * divergence for its mirror image: jobs that legitimately span tenants (a parent's supplier order
 * placed for a reseller's customer) failing here and working in production.
 *
 * The application dispatches nothing synchronously (no dispatchSync / dispatchNow), so every job
 * that reaches this queue is one production would have queued.
 */
final class ContextFreeSyncQueue extends SyncQueue
{
    protected function executeJob($job, $data = '', $queue = null)
    {
        return TenantContext::for(null, fn () => parent::executeJob($job, $data, $queue));
    }
}
