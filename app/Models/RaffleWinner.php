<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who won which rank, and what became of the prize.
 *
 * `delivery` records what was actually handed over — the minted code, the credited amount, the order
 * that builds the service — so «🔄 ارسال دوباره» re-sends the SAME prize instead of minting a second.
 */
class RaffleWinner extends Model
{
    public const PENDING = 'pending';

    /** The prize was handed over and the winner was told. */
    public const DELIVERED = 'delivered';

    /** The prize was handed over, but the message did not reach them — blocked the bot, most likely. */
    public const UNNOTIFIED = 'unnotified';

    /** The prize itself could not be handed over. */
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'delivery' => 'array',
        'replaced_at' => 'datetime',
    ];

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }
}
