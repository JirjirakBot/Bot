<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a reseller's credit ledger. Written after each credit change so the
 * reseller web panel can report every movement with the running balance ("before → after").
 */
class ResellerTransaction extends Model
{
    protected $guarded = [];

    protected $casts = [
        'amount' => 'int',
        'balance_after' => 'int',
    ];

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    /** Balance immediately before this movement (derived from the running total). */
    public function balanceBefore(): int
    {
        return (int) $this->balance_after - (int) $this->amount;
    }

    /**
     * Record a credit movement. The caller has ALREADY applied $delta to the reseller's
     * credit (increment/decrement); this only writes the ledger row against the fresh balance.
     */
    public static function log(Reseller $reseller, int $delta, string $type, ?string $description = null, ?Model $reference = null): self
    {
        return self::create([
            'reseller_id' => $reseller->id,
            'amount' => $delta,
            'type' => $type,
            'balance_after' => (int) $reseller->fresh()->credit,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'description' => $description,
        ]);
    }
}
