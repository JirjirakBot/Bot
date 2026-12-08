<?php

namespace App\Models;

use App\Models\Concerns\TenantScope;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A reseller. Doubles as the auth model for the reseller web panel (/reseller): rows with an
 * `email` + `password` set (by the owner) can log in; the rest exist only as bot resellers.
 */
class Reseller extends Authenticatable implements FilamentUser, HasName
{
    /**
     * «🗑 حذف نماینده» removes a reseller softly — see ResellerRemoval. The scope hides the row from
     * every query, so a removed reseller is no longer priced, gated or logged in as one, while their
     * credit ledger (ON DELETE CASCADE on a hard delete) and the orders naming them stay intact.
     */
    use SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token', 'panel_token'];

    /** How many live bots a reseller may run until the admin says otherwise — what everyone had before. */
    public const DEFAULT_MAX_BOTS = 1;

    /** The most the admin can hand out, so a typo of «100» cannot open the floodgates. */
    public const MAX_BOTS_CAP = 20;

    protected static function booted(): void
    {
        // A reseller whose primary bot is set the old way (`tenant_id`) — a restore, a fixture, an
        // older code path — still owns that bot by the new rule, which asks the bot.
        static::saved(function (Reseller $reseller): void {
            if ($reseller->tenant_id && ($reseller->wasRecentlyCreated || $reseller->wasChanged('tenant_id'))) {
                Tenant::whereKey($reseller->tenant_id)->whereNull('reseller_id')->update(['reseller_id' => $reseller->id]);
            }
        });
    }

    protected $casts = [
        'limits' => 'array',
        'retail_prices' => 'array',
        'exemptions' => 'array',
        'allow_sub_resellers' => 'bool',
        'api_enabled' => 'bool',
        'discount_percent' => 'decimal:2',
        'expires_at' => 'datetime',
        'credit_ceiling' => 'int',
        'monthly_min' => 'int',
        'max_bots' => 'int',
        'price_level_id' => 'int',
        'trust_score' => 'int',
        'trust_computed_at' => 'datetime',
        'level_locked' => 'bool',
        'level_below_since' => 'datetime',
        'password' => 'hashed',
        'webhook_secret' => 'encrypted',
    ];

    /** Only active resellers who've been given web credentials may enter the reseller panel. */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === 'active' && ! empty($this->password);
    }

    /** Display name in the Filament user menu (Reseller has no `name` column). */
    public function getFilamentName(): string
    {
        $brand = trim((string) ($this->ownTenant?->brandName() ?? ''));

        return $brand !== '' ? $brand : ($this->email ?: ('نماینده #'.$this->id));
    }

    /**
     * `panel_token` holds only the SHA-256 of the reseller's API token: the token spends a credit line,
     * and a leaked database (or backup) must not hand out working ones. Whatever is written is hashed on
     * the way in; a value that already is a hash (64 hex) is kept, so a re-save never hashes twice.
     */
    protected function panelToken(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null || $value === ''
            ? null
            : (self::isTokenHash($value) ? $value : self::hashPanelToken($value)));
    }

    public static function hashPanelToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isTokenHash(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    /** A new API token: stored hashed, returned in the clear once — this is the only time it can be shown. */
    public function issuePanelToken(): string
    {
        $token = Str::random(48);
        $this->forceFill(['panel_token' => $token])->save();

        return $token;
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(ResellerTransaction::class)->latest('id');
    }

    /** N2 (advanced) resellers get the expiry + debt-ceiling features. */
    public function isAdvanced(): bool
    {
        return $this->tier === 'advanced';
    }

    public function isExpired(): bool
    {
        return $this->isAdvanced() && $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * «Is this reseller trading right now?» — the one definition, because it was two.
     *
     * `status` is a decision somebody made; `isExpired()` is a date passing on its own, and nothing
     * ever writes the second back into the first — an N2 whose subscription lapses keeps
     * `status = 'active'` for ever. So every place that asked only the first question treated a
     * lapsed reseller as a live one.
     *
     * That split was not academic. The GATES all asked both (the credit rail, the point-of-sale
     * guard, the reseller's own buy screen, the web panel's token check), so a lapsed reseller was
     * correctly refused their prepaid credit and correctly stopped from selling — while the PRICER
     * asked only about `status`, and went on quoting them wholesale on every other rail. They could
     * not spend their credit, and they could still buy the whole catalogue at reseller prices with
     * a card, a wallet or crypto, indefinitely, with nothing on the invoice to say why it was cheap.
     *
     * Named for what it decides rather than for the columns it reads, so a future third condition —
     * a suspended parent, a payment on hold — lands here instead of becoming a third spelling.
     */
    public function isTrading(): bool
    {
        return $this->status === 'active' && ! $this->isExpired();
    }

    /** How far below zero this reseller's credit may go (N2 only). */
    public function creditFloor(): int
    {
        return $this->isAdvanced() ? -1 * (int) $this->credit_ceiling : 0;
    }

    public function tierLabel(): string
    {
        return $this->isAdvanced() ? 'پیشرفته (N2)' : 'عادی (N)';
    }

    /**
     * The reseller's own person — a customer of the PARENT seller, because that is where they signed up.
     *
     * Read across the tenant scope. A Reseller row is used from three tenants' contexts (the parent's
     * bot, the reseller's own sub-bot, the reseller API acting as the sub-bot), and only one of them
     * is the tenant this person belongs to. Scoped, the sub-bot's context resolved it to null: a sale
     * paid in the sub-bot that took the reseller into debt, or past its floor, never sent them the
     * «اعتبار منفی شد» / «فروشگاه شما تعلیق شد» DM, and a suspension left them holding the
     * `reseller` role. The row is named by this reseller's own `bot_user_id`, so nothing wider is
     * reachable through it.
     */
    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class)->withoutGlobalScope(TenantScope::class);
    }

    public function parentTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'parent_tenant_id');
    }

    /**
     * The reseller's PRIMARY white-label bot — the one the web panel and the API act as.
     *
     * A reseller may run several ({@see bots()}); this is the first one they made, repointed to
     * another live bot if they delete it ({@see repointPrimary()}).
     */
    public function ownTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** Every bot sub-tenant this reseller has run — deleted ones included, for history and refunds. */
    public function bots(): HasMany
    {
        return $this->hasMany(Tenant::class, 'reseller_id');
    }

    /** The bots the reseller still has (not deleted by them), whatever their running state. */
    public function liveBots(): HasMany
    {
        return $this->bots()->whereNull('removed_at');
    }

    public function hasOwnBot(): bool
    {
        return $this->liveBots()->exists();
    }

    /**
     * The tenant ids whose customers and sales are this reseller's — every bot they have run, plus
     * the legacy primary pointer should it somehow not be linked.
     *
     * @return list<int>
     */
    public function botIds(): array
    {
        $ids = $this->bots()->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($this->tenant_id) {
            $ids[] = (int) $this->tenant_id;
        }

        return array_values(array_unique($ids));
    }

    public function maxBots(): int
    {
        return max(0, (int) ($this->max_bots ?? self::DEFAULT_MAX_BOTS));
    }

    /** May this reseller add (or revive) one more bot? */
    public function canAddBot(): bool
    {
        return $this->liveBots()->count() < $this->maxBots();
    }

    /**
     * The reseller who owns a bot sub-tenant — the one question every per-bot path asks.
     *
     * Asked of the BOT (`tenants.reseller_id`), because a reseller now has several. The old pointer
     * (`resellers.tenant_id`) is the fallback for a row that predates the link.
     */
    public static function owning(Tenant|int|null $tenant): ?self
    {
        if ($tenant === null) {
            return null;
        }
        if (! $tenant instanceof Tenant) {
            $tenant = Tenant::find($tenant);
            if (! $tenant) {
                return null;
            }
        }

        if ($tenant->reseller_id && ($owner = static::find($tenant->reseller_id))) {
            return $owner;
        }

        return static::where('tenant_id', $tenant->id)->first();
    }

    /** Re-derive `status` on every bot after the reseller's own standing changed. */
    public function syncBotStatuses(): void
    {
        foreach ($this->bots()->get() as $bot) {
            $bot->syncResellerBotStatus($this);
        }
    }

    /**
     * Keep the primary pointer on a bot the reseller still has: the oldest live one, or none.
     * Called after a bot is added or deleted.
     */
    public function repointPrimary(): void
    {
        $current = $this->tenant_id ? $this->liveBots()->whereKey($this->tenant_id)->exists() : false;
        if ($current) {
            return;
        }

        $next = $this->liveBots()->orderBy('id')->value('id');
        $this->forceFill(['tenant_id' => $next])->save();
    }

    /**
     * Move the credit line and write the ledger in one lock.
     *
     * Filament's «اصلاح اعتبار» used to increment the balance and skip ResellerTransaction, so the
     * reseller could spend money the period statement and P&L never saw.
     */
    public function adjustCredit(int $amount, string $description = 'تنظیم اعتبار'): void
    {
        if ($amount === 0) {
            return;
        }

        DB::transaction(function () use ($amount, $description) {
            $locked = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $locked->increment('credit', $amount);
            ResellerTransaction::log(
                $locked->fresh(),
                $amount,
                $amount >= 0 ? 'topup' : 'adjustment',
                $description,
            );
        });

        $this->refresh();
    }

    /**
     * «➖ کسر از اعتبار» — take credit back by the owner's hand, never past what the reseller holds.
     *
     * Not adjustCredit() with a minus: that has no floor, and the balance the owner saw on the
     * confirmation can have shrunk since (a sale in the reseller's bot spends the same credit). So
     * the check is made here, against the row under its lock, and a deduction the balance no longer
     * covers is refused whole rather than taken in part or into debt.
     *
     * @return bool false when nothing was taken
     */
    public function deductCredit(int $amount, string $description): bool
    {
        if ($amount <= 0) {
            return false;
        }

        $done = DB::transaction(function () use ($amount, $description): bool {
            $locked = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->credit < $amount) {
                return false;
            }
            $locked->decrement('credit', $amount);
            ResellerTransaction::log($locked->fresh(), -$amount, 'adjustment', $description);

            return true;
        });

        $this->refresh();

        return $done;
    }

    /**
     * What the reseller is told after a deduction by the owner's hand — «➖ کسر از اعتبار» in the bot
     * and a negative «اصلاح اعتبار» in the panel say it the same way. Read after the deduction, so
     * the balance is the one left.
     */
    public function debitNotice(int $amount, ?string $note = null): string
    {
        return '➖ '.number_format($amount).' تومان از اعتبار نمایندگی شما کسر شد.'
            .($note !== null && $note !== '' ? "\n📝 توضیح: {$note}" : '')
            ."\n💳 اعتبار فعلی: ".number_format((int) $this->credit).' تومان';
    }

    /**
     * Does this reseller buy below list at all? With no discount they pay the full price on every
     * rail — a plan's fixed «🤝 قیمت نماینده» included (PricingService::wholesale).
     */
    public function hasDiscount(): bool
    {
        return (float) $this->discount_percent > 0;
    }

    /** «💲 سطح قیمت» — the price list this reseller buys volume from, if the shop put them on one. */
    public function priceLevel(): BelongsTo
    {
        return $this->belongsTo(ResellerLevel::class, 'price_level_id');
    }

    /**
     * What this reseller pays per gigabyte, or null when no level prices them.
     *
     * Null for a level priced at 0 as well: «0 per GB» on a price list is a level nobody has priced
     * yet, not a promise of free volume, and reading it as one would hand a reseller the shop's
     * whole catalogue for nothing.
     */
    public function levelPerGb(): ?int
    {
        $perGb = (int) ($this->priceLevel?->price_per_gb ?? 0);

        return $perGb > 0 ? $perGb : null;
    }

    /**
     * The purchase discount as the screens show it: «15٪», «12.5٪», or «ندارد» — in the Latin digits
     * the credit beside it is printed in.
     *
     * The column is decimal(5,2), so printed raw it read «15.00٪» — and a removed discount «0.00٪».
     */
    public function discountLabel(): string
    {
        $percent = (float) $this->discount_percent;
        if ($percent <= 0) {
            return 'ندارد';
        }

        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.').'٪';
    }
}
