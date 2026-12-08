<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\RaffleRepeat;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A raffle: announced, joined, drawn once, one prize per rank. See the migration, and
 * Services\RaffleService for the draw.
 */
class Raffle extends Model
{
    use BelongsToTenant;

    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const DRAWN = 'drawn';

    /** The most ranks a raffle may have — ten prizes is a big campaign, not a keyboard overflow. */
    public const MAX_RANKS = 10;

    protected $guarded = [];

    protected $casts = [
        'prizes' => 'array',
        'conditions' => 'array',
        'ends_at' => 'datetime',
        'opened_at' => 'datetime',
        'drawn_at' => 'datetime',
        'repeat_minute' => 'integer',
        'repeat_weekday' => 'integer',
        'round' => 'integer',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RaffleEntry::class);
    }

    public function winners(): HasMany
    {
        return $this->hasMany(RaffleWinner::class)->orderBy('rank')->orderBy('id');
    }

    /** The winners that stand — a replaced one keeps their row for the record, and is not one of these. */
    public function currentWinners(): HasMany
    {
        return $this->winners()->whereNull('replaced_at');
    }

    /** @return list<array<string,mixed>> the prizes in rank order */
    public function rankedPrizes(): array
    {
        $prizes = array_values(array_filter((array) ($this->prizes ?? []), 'is_array'));
        usort($prizes, fn (array $a, array $b) => (int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0));

        return $prizes;
    }

    /** @return list<string> */
    public function conditionKeys(): array
    {
        return array_values(array_filter(array_map('strval', (array) ($this->conditions ?? []))));
    }

    public function isEditable(): bool
    {
        return $this->status !== self::DRAWN;
    }

    public function acceptsEntries(): bool
    {
        return $this->status === self::OPEN && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /** Does drawing this round open the next one? («قرعه‌کشی شبانه» — see RaffleRepeat.) */
    public function repeats(): bool
    {
        return RaffleRepeat::isRepeat($this->repeat) && $this->repeat_minute !== null;
    }

    /** When this raffle's next round would be drawn, counted from `$after`. */
    public function nextOccurrence(CarbonInterface $after): ?Carbon
    {
        return RaffleRepeat::next($this->repeat, $this->repeat_minute, $this->repeat_weekday, $after);
    }

    public function repeatLabel(): string
    {
        return RaffleRepeat::label($this->repeat, $this->repeat_minute, $this->repeat_weekday);
    }
}
