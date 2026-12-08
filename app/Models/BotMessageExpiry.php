<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bot message in a customer's chat that is due to be deleted — see Support\PaymentMessages.
 *
 * `done_at` closes the row whatever happened; `outcome` says what: deleted, gone (Telegram said it
 * cannot — already deleted, too old, chat blocked), failed (three transient errors), or expired
 * (past Telegram's 48-hour window before the sweep reached it), replaced (the customer tapped a
 * button on it, so it is their next screen now, not an invoice) or off (the shop switched it off).
 */
class BotMessageExpiry extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $casts = [
        'chat_id' => 'int',
        'message_id' => 'int',
        'attempts' => 'int',
        'done_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
