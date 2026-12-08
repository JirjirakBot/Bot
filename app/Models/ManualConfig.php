<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One raw config in a manual-sale plan's pool; `sold_at`/`order_id` set when sold. */
class ManualConfig extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sold_at' => 'datetime',
        'replaced_at' => 'datetime',
        'expires_on' => 'date',
    ];

    /**
     * What to call this item on a list of forty that all start «vless://».
     *
     * The seller's own title when they gave it one, and a recognisable tail of the payload when they
     * did not — the fragment after «#» is the name the config already carries, and failing that the
     * last few characters, which is what somebody matches against their own notes.
     */
    public function label(): string
    {
        $title = trim((string) ($this->title ?? ''));
        if ($title !== '') {
            return $title;
        }

        $payload = trim((string) $this->config);
        if (str_contains($payload, '#')) {
            $fragment = rawurldecode((string) substr(strrchr($payload, '#'), 1));
            if (trim($fragment) !== '') {
                return mb_substr(trim($fragment), 0, 40);
            }
        }

        return '…'.mb_substr($payload, -12);
    }

    /** Has this item's own clock run out before anybody bought it? */
    public function hasLapsed(): bool
    {
        return $this->expires_on !== null && $this->expires_on->endOfDay()->isPast();
    }

    /**
     * Does this item live at least as long as the product it is stocked under promises?
     *
     * A «۳۰ روزه» sold from an item that dies in five days is a customer who paid for a month and got
     * five days — the seller's problem, discovered by the customer. So an item that cannot cover the
     * plan's duration is not sold at all: it stays in the stock list, marked, until the seller either
     * fixes its date or clears it.
     */
    public function coversPlan(?Plan $plan): bool
    {
        return $this->expires_on === null
            || $this->expires_on->toDateString() >= self::coverageFloor($plan);
    }

    /** The earliest date an item may expire on and still deliver `$plan`'s whole duration. */
    public static function coverageFloor(?Plan $plan): string
    {
        return ($plan ? $plan->addDurationTo(now()) : now())->toDateString();
    }

    /**
     * Why this unsold item will not be handed to a customer — or null when it will.
     *
     * Phrased for the stock list, where the seller has to tell at a glance which rows are earning
     * and which are only taking up space.
     */
    public function unsellableReason(?Plan $plan = null): ?string
    {
        return match (true) {
            $this->hasLapsed() => '⌛️ تاریخ‌گذشته',
            ! $this->coversPlan($plan) => '⏳ کوتاه‌تر از مدت محصول',
            default => null,
        };
    }

    /**
     * Unsold stock that is still worth selling.
     *
     * With a plan, «worth selling» also means «covers the plan's duration» (see coversPlan). Without
     * one, only the item's own clock is checked — the replacement flow uses this form, because there
     * the bar is the customer's remaining time rather than the plan's full duration.
     */
    public function scopeSellable(Builder $query, ?Plan $plan = null): Builder
    {
        $floor = self::coverageFloor($plan);

        return $query->whereNull('sold_at')
            ->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $floor));
    }

    /** Was this the item a replacement retired? Its buyer holds a different credential now. */
    public function wasReplaced(): bool
    {
        return $this->replaced_at !== null;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The order this item was sold on — null while it is still stock. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
