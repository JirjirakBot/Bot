<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reseller price level — «💲 سطح‌های قیمت نمایندگی». See the migration for what it prices.
 *
 * Not tenant-scoped, on purpose: it is the PARENT shop's price list, and it is read through a
 * reseller row from whichever side is asking — the parent bot pricing the reseller's own purchase,
 * or the reseller's sub-bot charging them wholesale for a customer's. Scoped to the current tenant,
 * the second would find no level and quietly charge the reseller something else.
 */
class ResellerLevel extends Model
{
    /** How many levels one shop may keep; a price list, not a customer table. */
    public const MAX = 20;

    protected $guarded = [];

    protected $casts = [
        'price_per_gb' => 'int',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class, 'price_level_id');
    }
}
