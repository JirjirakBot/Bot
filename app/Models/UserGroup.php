<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A customer segment (گروه کاربری) carrying an optional group-wide discount. */
class UserGroup extends Model
{
    protected $fillable = ['tenant_id', 'name', 'discount_percent', 'min_spend', 'is_default', 'sort_order'];

    protected $casts = [
        'discount_percent' => 'int',
        'min_spend' => 'int',
        'is_default' => 'bool',
        'sort_order' => 'int',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(BotUser::class, 'group_id');
    }

    /** The plans this group pays its own typed price for — «قیمت اختصاصی پلن». */
    public function planPrices(): HasMany
    {
        return $this->hasMany(PlanGroupPrice::class, 'user_group_id');
    }
}
