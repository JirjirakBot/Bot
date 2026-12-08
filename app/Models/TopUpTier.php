<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bracket of the price of extra volume (`gb`) or extra days (`days`). See the migration for semantics. */
class TopUpTier extends Model
{
    public const GB = 'gb';

    public const DAYS = 'days';

    public const KINDS = [self::GB => 'حجم', self::DAYS => 'زمان'];

    protected $table = 'topup_tiers';

    protected $guarded = [];

    protected $casts = [
        'min_qty' => 'int',
        'unit_price' => 'int',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
