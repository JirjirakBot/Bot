<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One directed route between two of a seller's servers: may a service on `from` move onto `to`, and
 * what happens to its remaining volume and time when it does. See App\Support\TransferRules.
 */
class PanelTransferRule extends Model
{
    protected $guarded = [];

    protected $casts = [
        'allowed' => 'boolean',
        'volume_ratio' => 'float',
        'time_ratio' => 'float',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function fromPanel(): BelongsTo
    {
        return $this->belongsTo(Panel::class, 'from_panel_id');
    }

    public function toPanel(): BelongsTo
    {
        return $this->belongsTo(Panel::class, 'to_panel_id');
    }

    /**
     * Does this route carry its own coefficient? Then it is priced by it, and the shop-wide
     * location-change mode (charge the gap / hide the dearer node / shrink by price) stands aside.
     */
    public function prices(): bool
    {
        return $this->allowed && ($this->volume_ratio !== null || $this->time_ratio !== null);
    }
}
