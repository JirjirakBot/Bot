<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A stepped-pricing rule for the custom-service builder. See the migration for semantics. */
class PriceTier extends Model
{
    protected $guarded = [];

    protected $casts = [
        'min_gb' => 'int',
        'price_per_gb' => 'int',
        'price_per_day' => 'int',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'group_id');
    }
}
