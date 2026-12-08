<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer asking for their money back, waiting for an operator to decide.
 *
 * Tenant-scoped, like every row that belongs to exactly one shop's customers — see BelongsToTenant.
 */
class RefundRequest extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'partial' => 'boolean',
        'decided_at' => 'datetime',
        'amount' => 'integer',
    ];

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @param  Builder<self>  $query */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
