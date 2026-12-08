<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One published Telegram poll and its live result — see the create_polls_table migration.
 *
 * @property list<array{text: string, votes: int}> $options
 * @property list<array{id: int|string, title: string, message_id: int|null, error: string|null}>|null $channels
 */
class Poll extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
        'channels' => 'array',
        'multiple' => 'boolean',
        'closed_at' => 'datetime',
    ];

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }
}
