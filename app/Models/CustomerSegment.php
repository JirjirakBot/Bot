<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A saved, rule-based customer audience — see Support\CustomerSegments. */
class CustomerSegment extends Model
{
    use BelongsToTenant;

    public const ACTIVE = 'active';

    public const ARCHIVED = 'archived';

    protected $guarded = [];

    protected $casts = ['rules' => 'array', 'counted_at' => 'datetime', 'last_count' => 'int'];
}
