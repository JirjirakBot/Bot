<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A service the bot deleted while its panel kept it — see PanelLeftovers. Read through its panel
 * (tenant-scoped): a callback carrying a leftover id must prove the row belongs to the tapping shop.
 */
class PanelLeftover extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'attempts' => 'integer',
        'last_tried_at' => 'datetime',
    ];

    public function panel(): BelongsTo
    {
        return $this->belongsTo(Panel::class);
    }
}
