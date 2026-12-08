<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One private message an admin sent a customer from the bot — the anchor of its «🎫 پاسخ / تیکت»
 * button. See DirectMessages for the send and SupportScreen::replyToDirect() for the tap.
 */
class DirectMessage extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'author_id' => 'integer',
        'ticket_id' => 'integer',
    ];

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
