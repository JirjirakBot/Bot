<?php

namespace App\Bot;

use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/** Resolves an incoming webhook to its tenant (seller or reseller sub-tenant). */
class TenantResolver
{
    public function byWebhookSecret(string $secret): ?Tenant
    {
        // Cache only the id (caching Eloquent models breaks under serialization);
        // the lookup on the unique blind-index column is cheap either way. The secret itself is
        // encrypted at rest, so neither the query nor the cache key carries it.
        $lookup = Tenant::webhookLookup($secret);
        $id = Cache::remember(
            "tenant:whsec:{$lookup}",
            now()->addMinutes(5),
            fn () => Tenant::query()->where('webhook_secret_hash', $lookup)->value('id'),
        );

        return $id ? Tenant::find($id) : null;
    }
}
