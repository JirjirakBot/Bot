<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer asking for a dead pre-made config to be swapped, not refunded.
 *
 * Deliberately its own table rather than a flag on `refund_requests`: the two are decided by
 * different people looking at different things (one is a money decision measured in toman, the other
 * a stock decision measured in items), and folding them together would put a «مبلغ بازگشت» on a queue
 * where no money moves.
 */
class ReplacementRequest extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'decided_at' => 'datetime',
    ];

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** The item being complained about. */
    public function manualConfig(): BelongsTo
    {
        return $this->belongsTo(ManualConfig::class);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
