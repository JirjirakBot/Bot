<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledBroadcast extends Model
{
    protected $guarded = [];

    protected $casts = [
        'send_at' => 'datetime',
        'sent_at' => 'datetime',
        'button' => 'array',
        // The post's channel keys — see the «a scheduled post names its channels» migration.
        'channels' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
