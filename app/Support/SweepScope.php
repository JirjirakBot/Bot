<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The shops a sweep should look at, decided BEFORE it reads a single row.
 *
 * A dozen crons shared one shape: read «the first N rows by id» in the window, then skip in PHP the
 * rows whose shop had the feature off — grace days of zero, a reminder not enabled, the bot switched
 * off. The skipped rows were never stamped, so they were still the first N tomorrow, and once a
 * shop with the feature off had N of them the sweep did nothing for anybody. Features ship OFF,
 * so that was most shops, and it was worst for the busiest.
 *
 * A shop's policy is a question about the SHOP, so it is asked once per shop, here, and the sweep's
 * query is narrowed to the answer — `whereIn('tenant_id', …)`. The row-level skips that remain are
 * the ones that really are about the row.
 */
final class SweepScope
{
    /**
     * Ids of active shops for which `$wants` says yes.
     *
     * «Active» is Tenant::isOperational(): a reseller sub-bot whose PARENT seller is suspended is
     * not trading either, though its own row still says `active` (the parent is eager-loaded for it).
     *
     * @param  callable(Tenant):bool  $wants
     * @return list<int> never empty — `[0]` when nobody qualifies, so `whereIn` matches nothing
     *                   rather than failing on an empty list
     */
    public static function tenantIds(callable $wants): array
    {
        $ids = [];

        Tenant::with('parent')->where('status', 'active')->chunkById(200, function ($tenants) use ($wants, &$ids) {
            foreach ($tenants as $tenant) {
                if ($tenant->isOperational() && $wants($tenant)) {
                    $ids[] = (int) $tenant->id;
                }
            }
        });

        return $ids === [] ? [0] : $ids;
    }
}
