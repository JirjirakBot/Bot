<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\DiscountCode;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «🎟 کد تخفیف» — the rules of removing and fencing codes, in one place.
 *
 * A code nobody ever used goes for good. A used one is never deleted: its redemptions are what a
 * per-customer limit counts, and deleting the code deletes them with it (cascade) — so a customer
 * could spend a re-made code of the same name again. It is switched off, or archived instead.
 */
final class DiscountCodeAdmin
{
    /** The bot's own codes no customer can use any more: switched off, expired, or used up. */
    public static function deadBotCodes(int $tenantId): Builder
    {
        return DiscountCode::where('tenant_id', $tenantId)->madeByBot()
            ->where(fn ($w) => $w->where('is_active', false)
                ->orWhere('expires_at', '<=', now())
                ->orWhere(fn ($x) => $x->whereNotNull('max_uses')->whereColumn('used_count', '>=', 'max_uses')));
    }

    /**
     * Clear out the dead automatic codes: unused ones are deleted, ones that touched an order are
     * archived (history kept). Chunked, and re-checked in the delete itself, so a replay or a code
     * applied mid-run is safe.
     *
     * @return array{deleted: int, archived: int}
     */
    public static function cleanup(Tenant $tenant): array
    {
        $deleted = $archived = 0;
        self::deadBotCodes($tenant->id)->select(['id', 'used_count'])->chunkById(500, function ($chunk) use (&$deleted, &$archived) {
            $used = DB::table('discount_code_redemptions')->whereIn('discount_code_id', $chunk->pluck('id'))->distinct()->pluck('discount_code_id')->all();
            $usedIds = $chunk->filter(fn ($d) => (int) $d->used_count > 0 || in_array($d->id, $used, true))->pluck('id')->all();
            $freeIds = array_values(array_diff($chunk->pluck('id')->all(), $usedIds));
            if ($freeIds !== []) {
                // Re-checked in the delete itself: a code a customer applies between the read and here keeps its row.
                $deleted += DiscountCode::whereIn('id', $freeIds)->where('used_count', 0)
                    ->whereNotExists(fn ($r) => $r->from('discount_code_redemptions')->whereColumn('discount_code_redemptions.discount_code_id', 'discount_codes.id'))
                    ->delete();
            }
            if ($usedIds !== []) {
                $archived += DiscountCode::whereIn('id', $usedIds)->update(['archived_at' => now(), 'is_active' => false]);
            }
        });

        return ['deleted' => $deleted, 'archived' => $archived];
    }

    /** «🗑 حذف» on a code nobody used. A used one is refused (false): switch it off or archive it. */
    public static function deleteUnused(DiscountCode $code): bool
    {
        // Checked in the DELETE itself, not before it: a customer who applies the code between a
        // wasUsed() read and a delete() would have their redemption cascaded away with the row, and
        // the per-customer limit would forget them. Zero rows deleted means «it was used meanwhile».
        return DiscountCode::whereKey($code->id)->where('used_count', 0)
            ->whereNotExists(fn ($r) => $r->from('discount_code_redemptions')->whereColumn('discount_code_redemptions.discount_code_id', 'discount_codes.id'))
            ->delete() > 0;
    }

    /** «🗄 بایگانی»: off, and off every list; its usage history stays. */
    public static function archive(Tenant $tenant, DiscountCode $code, ?int $byTelegramId): void
    {
        $code->update(['is_active' => false, 'archived_at' => now()]);
        AuditLog::record($tenant->id, 'discount.archive', $byTelegramId, $tenant, ['code' => $code->code]);
    }

    /**
     * The panel list after ticking or unticking one panel. Everything ticked collapses back to
     * «all» (null), so an unrestricted code stays unrestricted as the shop grows instead of being
     * pinned to the panels that happened to exist today.
     *
     * @param  list<int>  $scope  the code's current panels
     * @param  list<int>  $tenantPanelIds  every panel of the shop
     * @return list<int>|null null = all panels
     */
    public static function panelScope(array $scope, array $tenantPanelIds): ?array
    {
        $scope = array_values(array_unique(array_map('intval', $scope)));

        return ($scope === [] || count($scope) === count($tenantPanelIds)) ? null : $scope;
    }
}
