<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An archived discount code stops holding its name, so the shop can make a new code with that name.
 *
 * A code somebody used is never deleted, only archived (DiscountCodeAdmin): its redemptions cascade
 * with the row, and the per-customer limit would forget who already used it. But unique(tenant_id,
 * code) kept the archived row holding the word for good, so «NOWRUZ» used last year could never be
 * made again — the shop was told the name exists, and had no way to free it.
 *
 * `live_code` is the code while the row is not archived and NULL after it. Uniqueness moves to
 * (tenant_id, live_code): two live codes still cannot share a name, and NULLs never collide, so any
 * number of archived rows can keep the same word next to one live code. A VIRTUAL column stores
 * nothing, so there is no backfill; MySQL only builds the new index, over one shop's codes. The new
 * index is built before the old one is dropped, and tenant_id stays indexed by (tenant_id,
 * auto_source, archived_at) either way.
 *
 * Old code running against this schema during the deploy is only stricter: its clash check still
 * counts archived rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->string('live_code')->nullable()->virtualAs('case when archived_at is null then code end');
        });
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'live_code']);
        });
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'code']);
        });
    }

    /**
     * Refuses rather than rewriting data: once a name has been reused, the old index cannot hold
     * both rows, and choosing which one to rename is the shop's decision, not a rollback's.
     */
    public function down(): void
    {
        $reused = DB::table('discount_codes')
            ->select('tenant_id', 'code')
            ->groupBy('tenant_id', 'code')
            ->havingRaw('count(*) > 1')
            ->limit(5)
            ->get();
        if ($reused->isNotEmpty()) {
            throw new RuntimeException('Cannot restore unique(tenant_id, code): these names are used by an archived and a live code: '
                .$reused->map(fn ($r) => "{$r->tenant_id}/{$r->code}")->implode(', '));
        }

        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'code']);
        });
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'live_code']);
        });
        Schema::table('discount_codes', function (Blueprint $table): void {
            $table->dropColumn('live_code');
        });
    }
};
