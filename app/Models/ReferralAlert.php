<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One suspicious-referral alert — see Support\ReferralAlerts. */
class ReferralAlert extends Model
{
    use BelongsToTenant;

    public const OPEN = 'open';

    public const REVIEWED = 'reviewed';

    protected $guarded = [];

    protected $casts = ['reviewed_at' => 'datetime', 'count' => 'int', 'window' => 'int'];

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(BotUser::class, 'referrer_id');
    }
}
