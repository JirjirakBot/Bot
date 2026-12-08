<?php

namespace App\Models;

use App\Support\Num;
use App\Support\Ui;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Plan extends Model
{
    protected $guarded = [];

    protected $casts = [
        'protocols' => 'array',
        'badges' => 'array',
        'is_active' => 'bool',
        'is_manual' => 'bool',
        'fair_use' => 'bool',
        'price_per_gb' => 'int',
        // decimal(12,3): a plan may be sold in fractions of a gigabyte («۰.۵ گیگ»). A float and never
        // an int, because an (int) anywhere between here and the panel turns half a gig into
        // «unlimited».
        'data_limit_gb' => 'float',
        'duration_days' => 'int',
        // Extra hours on top of `duration_days`, 0–23 once normalised by splitHours(). Null on every
        // plan made before hour-long plans existed, and read as zero.
        'duration_hours' => 'int',
        // The currency the seller wrote this price IN, and the figure they wrote. `price_retail`
        // stays Toman whatever these say.
        'price_foreign' => 'float',
        'start_on_first_use' => 'bool',
        'requires_approval' => 'bool',
        'daily_cap' => 'int',
        'delivery_hours' => 'int',
        'unit_price' => 'int',
        'unit_min' => 'int',
        'unit_max' => 'int',
        'unit_step' => 'int',
        'quantity_presets' => 'array',
        'allow_custom_quantity' => 'bool',
    ];

    /** Who the product may be bought for. */
    public const RECIPIENT_SELF = 'self';

    public const RECIPIENT_SELF_OR_OTHER = 'self_or_other';

    /**
     * The customer names a TARGET, not a person: the channel, post or page an SMM order is for.
     *
     * «۱۰۰۰ ممبر» is bought for a channel and «۵۰۰ لایک» for a post; an SMM panel takes that as its
     * `link`. Without this step the order went out with the buyer's own Telegram username as the
     * link — members for a person, likes for nothing — and the panel spent the shop's balance on it
     * or refused after the customer had paid.
     */
    public const RECIPIENT_LINK = 'link';

    /** Fixed price, or a price per unit the customer chooses a quantity of. */
    public const PRICING_FIXED = 'fixed';

    public const PRICING_UNIT = 'unit';

    protected static function booted(): void
    {
        // A discount code scoped to this plan must not outlive it as an «all products» code. The FK
        // no longer nulls `plan_id` (so the code already matches nothing); this switches it off too,
        // so the seller's list does not show a live code nobody can use. Query-builder deletes fire
        // no events — those callers retire the codes themselves (see DiscountCode).
        static::deleting(function (self $plan): void {
            DiscountCode::retireForDeletedPlans([$plan->id]);

            // Its unsold stock goes with it; what was SOLD stays as the buyers' purchases. And the
            // delete is written down with both counts — a shop once lost a product's stock and could
            // not say afterwards when, or whether any of it had gone to a customer.
            $stock = self::releaseStock([$plan->id]);
            AuditLog::record($plan->tenant_id, 'plan.deleted', self::$deletingActor, $plan, array_filter([
                'name' => (string) $plan->name,
                'manual' => (bool) $plan->is_manual ?: null,
                'unsold_removed' => $stock['unsold_removed'] ?: null,
                'sold_kept' => $stock['sold_kept'] ?: null,
            ], fn ($v) => $v !== null));
        });
    }

    /** «❓ سؤال متداول / 💡 نکته / …» cards, in the seller's order. See InfoBlock. */
    public function infoBlocks(): HasMany
    {
        return $this->hasMany(InfoBlock::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Who is deleting plans right now, for the audit entry the `deleting` hook writes. See deletingAs(). */
    private static ?int $deletingActor = null;

    /**
     * Run a delete with its actor on record: the hook cannot see who tapped the button, and a
     * product that disappears with nobody's name on it is the case this exists for.
     *
     * @template T
     *
     * @param  callable(): T  $delete
     * @return T
     */
    public static function deletingAs(?int $actorTelegramId, callable $delete): mixed
    {
        $before = self::$deletingActor;
        self::$deletingActor = $actorTelegramId;
        try {
            return $delete();
        } finally {
            self::$deletingActor = $before;   // a long-lived worker must not carry it to the next request
        }
    }

    /**
     * Remove these plans' UNSOLD stock and count what was sold from them — before the plans go.
     *
     * The sold items stay: `manual_configs.plan_id` is nulled on delete, so each keeps its order and
     * its buyer. The model hook calls this; a mass delete (no model events) must call it itself.
     *
     * @param  iterable<int>  $planIds
     * @return array{unsold_removed: int, sold_kept: int}
     */
    public static function releaseStock(iterable $planIds): array
    {
        $ids = collect($planIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($ids === []) {
            return ['unsold_removed' => 0, 'sold_kept' => 0];
        }

        return [
            'unsold_removed' => ManualConfig::whereIn('plan_id', $ids)->whereNull('sold_at')->delete(),
            'sold_kept' => ManualConfig::whereIn('plan_id', $ids)->whereNotNull('sold_at')->count(),
        ];
    }

    public function manualConfigs(): HasMany
    {
        return $this->hasMany(ManualConfig::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Does the customer choose how many? */
    public function isUnitPriced(): bool
    {
        return (string) $this->pricing_mode === self::PRICING_UNIT;
    }

    /** May this be bought for somebody else? Only meaningful once a route that supports it exists. */
    public function allowsGifting(): bool
    {
        return (string) $this->recipient_mode === self::RECIPIENT_SELF_OR_OTHER;
    }

    /** Does the customer give the link this order is for (see RECIPIENT_LINK)? */
    public function asksForLink(): bool
    {
        return (string) $this->recipient_mode === self::RECIPIENT_LINK;
    }

    /**
     * The quantities the buy screen offers as buttons, cleaned and ordered.
     *
     * @return list<int>
     */
    public function presetQuantities(): array
    {
        $raw = is_array($this->quantity_presets) ? $this->quantity_presets : [];
        $out = [];
        foreach ($raw as $value) {
            $n = (int) $value;
            if ($n > 0 && ! in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * The price a customer meets first — for a per-unit product, the price of the SMALLEST order.
     *
     * `price_retail` is materialised at that quantity for a ruled product, so the two agree; a
     * manually priced per-unit product computes it from its unit price on the spot. Never a per-unit
     * figure rounded to the thousand: «۵٬۰۰۰ تومان» beside a product that sells fifty at a time is a
     * number nobody will ever be charged.
     */
    public function fromPrice(): int
    {
        if (! $this->isUnitPriced()) {
            return (int) $this->price_retail;
        }

        $unit = (int) ($this->unit_price ?? 0);
        if ($unit > 0 && (string) $this->pricing_rule === 'manual') {
            return (int) (ceil($unit * $this->minQuantity() / 1000) * 1000);
        }

        return (int) $this->price_retail;
    }

    /** The smallest quantity this product sells, never below one. */
    public function minQuantity(): int
    {
        return max(1, (int) ($this->unit_min ?? 1));
    }

    /** The largest quantity, or null for no ceiling. */
    public function maxQuantity(): ?int
    {
        $max = (int) ($this->unit_max ?? 0);

        return $max > 0 ? $max : null;
    }

    /**
     * Is `$quantity` one this product actually sells?
     *
     * Bounds and step are checked here rather than at three call sites, because the buy screen and the
     * quote have to agree.
     */
    public function acceptsQuantity(int $quantity): bool
    {
        if ($quantity < $this->minQuantity()) {
            return false;
        }
        $max = $this->maxQuantity();
        if ($max !== null && $quantity > $max) {
            return false;
        }
        $step = (int) ($this->unit_step ?? 0);
        if ($step > 1 && ($quantity - $this->minQuantity()) % $step !== 0) {
            return false;
        }

        return true;
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'plan_location')->withPivot('price_delta');
    }

    public function isUnlimited(): bool
    {
        return is_null($this->data_limit_gb) || (float) $this->data_limit_gb <= 0;
    }

    /** The longest a plan may run, in days: `plans.duration_days` is an unsigned SMALLINT. */
    public const MAX_DAYS = 3650;

    /**
     * The whole length of the plan, in hours: days × 24 plus the extra hours.
     *
     * The ONE figure every expiry is computed from. A plan used to be days and nothing else, so each
     * caller did `addDays($plan->duration_days)` on its own — and a twelve-hour plan, stored as zero
     * days, would have been read by every one of them as «never expires».
     */
    public function durationHours(): int
    {
        return max(0, (int) $this->duration_days) * 24 + max(0, (int) ($this->duration_hours ?? 0));
    }

    /** Does a service of this plan run out on a date? Zero is «no expiry» (a pooled product). */
    public function hasExpiry(): bool
    {
        return $this->durationHours() > 0;
    }

    /**
     * The post-expiry grace («مهلت تمدید») a service of this plan gets, in hours, from the shop's
     * `grace_days`: the shop's window, but never longer than the plan itself. Two days of courtesy
     * are sized for a month-long service; on a «۱۲ ساعته» plan they are four times what was bought,
     * and a fresh free window on every lapse of a new cheap plan.
     */
    public function graceHours(int $graceDays): int
    {
        $hours = max(0, $graceDays) * 24;

        return $this->hasExpiry() ? min($hours, $this->durationHours()) : $hours;
    }

    /** Is the length a whole number of days — the only kind of plan there was before hours? */
    public function isWholeDays(): bool
    {
        return (int) ($this->duration_hours ?? 0) === 0;
    }

    /**
     * `$base` moved forward by this plan's length — always a new instance, never `$base` itself.
     *
     * Days are added as calendar days and the rest as hours, so a whole-day plan lands exactly where
     * `addDays()` always put it. The base is read in the app's own timezone: Carbon instances built
     * from a timestamp arrive in UTC, and Eloquent stores the wall-clock digits — which is how an
     * expiry once came out three and a half hours early.
     */
    public function addDurationTo(CarbonInterface $base): Carbon
    {
        return Carbon::instance($base)->copy()->setTimezone((string) config('app.timezone'))
            ->addDays(max(0, (int) $this->duration_days))
            ->addHours(max(0, (int) ($this->duration_hours ?? 0)));
    }

    /** When a service of this plan bought at `$base` (default now) runs out — null for «no expiry». */
    public function expiresFrom(?CarbonInterface $base = null): ?Carbon
    {
        return $this->hasExpiry() ? $this->addDurationTo($base ?? now()) : null;
    }

    /** «۳۰ روز», «۱۲ ساعت», «۱ روز و ۶ ساعت» — or «بدون انقضا». The one way a plan's length is said. */
    public function durationLabel(): string
    {
        return self::durationPhrase($this->durationHours());
    }

    /** The phrase for a length given in hours. Zero is «بدون انقضا», because that is what it means on a plan. */
    public static function durationPhrase(int $hours): string
    {
        if ($hours <= 0) {
            return 'بدون انقضا';
        }
        [$days, $rest] = self::splitHours($hours);

        return Ui::duration($days, $rest);
    }

    /**
     * A length in hours as the two columns store it: [days, 0–23 hours].
     *
     * «۳۶ ساعت» is saved as one day and twelve hours, so a 48-hour plan is a two-day plan in every
     * list, tab and report that still reads `duration_days` alone.
     *
     * @return array{0:int, 1:int}
     */
    public static function splitHours(int $hours): array
    {
        $hours = max(0, $hours);

        return [intdiv($hours, 24), $hours % 24];
    }

    /** The smallest capped volume a plan may carry: ten megabytes. Zero is «unlimited», not small. */
    public const MIN_GB = 0.01;

    /**
     * The volume a seller typed, as a plan stores it: gigabytes to three places, 0.0 for «unlimited».
     *
     * Null when the input is not a number, or is a cap below MIN_GB — «0.001» is a megabyte, which
     * no panel meters meaningfully and no customer can use. One reader for the create wizard and the
     * edit field, so «۰٫۵» means the same thing in both.
     */
    public static function parseVolume(string $input): ?float
    {
        // «۵۰ گیگ» / «0.5GB»: the unit is what the question asked for, so it is dropped rather than
        // refused — the digit-stripping reader this replaced accepted it, and sellers type it.
        $gb = Num::decimalOrNull((string) preg_replace('/\s*(گیگابایت|گیگ|gb|g)\s*$/iu', '', trim($input)));
        if ($gb === null) {
            return null;
        }
        $gb = round($gb, 3);
        if ($gb > 0 && $gb < self::MIN_GB) {
            return null;
        }

        return min($gb, 999_999.0);
    }

    /** «50 گیگ», «0.5 گیگ», or «نامحدود» — the same shape as Account::volumeLabel(). */
    public function volumeLabel(): string
    {
        return $this->isUnlimited() ? 'نامحدود' : Ui::gb((float) $this->data_limit_gb).' گیگ';
    }

    /**
     * «♾ نامحدود منصفانه» — sold to the customer as unlimited while the panel keeps `data_limit_gb`.
     *
     * Presentation only: provisioning, renewals and top-ups keep reading `data_limit_gb`, so the
     * panel still enforces the real cap. Everything a CUSTOMER reads about this plan's volume goes
     * through here (PlanLabel::button, the invoice, the mini-app); the admin screens keep the number.
     */
    public function isFairUse(): bool
    {
        return (bool) $this->fair_use && $this->canBeFairUse();
    }

    /**
     * Only a panel-built, capped, fixed-price plan has a real cap to keep out of sight. An uncapped
     * or metered plan has none, and a manual-pool product has no panel enforcing one.
     */
    public function canBeFairUse(): bool
    {
        return ! $this->isUnlimited()
            && ! $this->isMetered()
            && ! $this->is_manual;
    }

    /** The size as the CUSTOMER reads it: «نامحدود» for a fair-use plan, otherwise volumeLabel(). */
    public function customerVolumeLabel(): string
    {
        return $this->isFairUse() ? 'نامحدود' : $this->volumeLabel();
    }

    /** Sold by the gigabyte out of the customer's wallet, rather than for a fixed price up front. */
    public function isMetered(): bool
    {
        return $this->billing === 'metered';
    }
}
