<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GiftCode extends Model
{
    /** «💰 شارژ کیف پول» — `amount` toman into the wallet. Every code that predates kinds. */
    public const KIND_WALLET = 'wallet';

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'is_active' => 'bool',
        'plan_id' => 'int',
        'quantity' => 'int',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
