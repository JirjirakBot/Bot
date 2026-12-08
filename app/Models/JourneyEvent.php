<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One customer reaching one untracked funnel step on one Tehran day. Written only by
 * Support\Journey::mark(); see the migration for why only these steps live here.
 */
class JourneyEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'bot_user_id', 'stage', 'day', 'ref_id'];

    protected $casts = ['day' => 'date'];
}
