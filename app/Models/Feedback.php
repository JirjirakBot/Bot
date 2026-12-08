<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A 1–5 satisfaction rating: the end-of-trial star survey (`trial`).
 * `score` null = asked, not answered yet.
 */
class Feedback extends Model
{
    use BelongsToTenant;

    protected $table = 'feedbacks'; // Laravel treats "feedback" as uncountable; pin the name.

    protected $fillable = ['tenant_id', 'bot_user_id', 'order_id', 'plan_id', 'account_ref', 'kind', 'score'];

    protected $casts = ['score' => 'integer'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }
}
