<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one customer group pays for one plan — «قیمت اختصاصی پلن», in Toman.
 *
 * Replaces the group's percent for that plan rather than stacking with it; see
 * PricingService::quoteAmount() and the migration for why it is Toman only.
 */
class PlanGroupPrice extends Model
{
    // Owned by the GROUP's tenant — the shop whose customers the group holds — so it is scoped like
    // the customers it prices, not like the catalogue it points at.
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_group_id', 'plan_id', 'price'];

    protected $casts = [
        'price' => 'int',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'user_group_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Every special price one group has, keyed by plan id. One query for a whole plan list, so a
     * buy screen of twenty plans does not ask twenty times.
     *
     * @return array<int,int> plan_id => price
     */
    public static function mapFor(int $tenantId, int $groupId): array
    {
        return static::where('tenant_id', $tenantId)
            ->where('user_group_id', $groupId)
            ->pluck('price', 'plan_id')
            ->map(fn ($p) => (int) $p)
            ->all();
    }
}
