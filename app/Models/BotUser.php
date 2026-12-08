<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsMeta;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BotUser extends Model
{
    use BelongsToTenant, StampsMeta;

    // Money/privilege fields can never be mass-assigned (a customer owns this row).
    // Internal code that legitimately sets them uses forceFill()->save().
    // `is_trusted` too: it opens card-to-card and the personal gateways when a shop restricts them.
    protected $guarded = ['id', 'wallet_balance', 'role', 'is_banned', 'is_trusted'];

    protected $casts = [
        'meta' => 'array',
        // Without this it comes back as a string, and date arithmetic on it dies on
        // «Call to a member function copy() on string».
        'attributed_at' => 'datetime',
        // When the customer shared their number (Support\PhoneGate); null for numbers that predate it.
        'phone_verified_at' => 'datetime',
        'last_lottery_spin_at' => 'datetime',
        // When a broadcast last reached them. See Support\SaleSource.
        'last_broadcast_at' => 'datetime',
        // When Telegram last told us they blocked the bot; null once they are back. See
        // Support\BroadcastReach — every audience and nudge skips a stamped customer.
        'blocked_bot_at' => 'datetime',
        // Which version of the shop's rules they accepted, and when. See Support\ShopRules.
        'rules_accepted_version' => 'int',
        'rules_accepted_at' => 'datetime',
        'is_banned' => 'bool',
        'is_trusted' => 'bool',
        'wallet_balance' => 'int',
    ];

    /**
     * Stamp `meta['awaiting_at']` whenever a wizard step is armed, so the step can expire.
     *
     * An armed step used to live in `meta` forever. Someone who walked away from a half-finished
     * wizard and came back the next day had their first message swallowed as an answer to a question
     * they no longer remembered being asked — and because the state was valid, nothing looked wrong.
     *
     * The stamp belongs here rather than at the arming sites: `awaiting` is written from about a
     * hundred places across BotHandlers and its traits, and a freshness rule that has to be
     * remembered a hundred times is a freshness rule that is already wrong somewhere.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if (! $user->isDirty('meta')) {
                return;
            }

            $meta = $user->meta ?? [];
            $wasAwaiting = (array_key_exists('meta', $user->getOriginal())
                ? (array) json_decode((string) $user->getRawOriginal('meta'), true)
                : [])['awaiting'] ?? null;

            $awaiting = $meta['awaiting'] ?? null;

            if ($awaiting === null) {
                // Disarmed: drop the stamp so a later arm cannot inherit an old one.
                if (array_key_exists('awaiting_at', $meta)) {
                    unset($meta['awaiting_at']);
                    $user->meta = $meta;
                }

                return;
            }

            // Re-stamp on a NEW step. A step that re-arms itself after rejecting input keeps its
            // original stamp, so retrying a value cannot be used to hold a step open indefinitely.
            if ($awaiting !== $wasAwaiting || ! isset($meta['awaiting_at'])) {
                $meta['awaiting_at'] = now()->toIso8601String();
                $user->meta = $meta;
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'group_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referrer_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** The 1–5 ratings this customer has given. */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /** Support tickets this customer opened. */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function reseller(): HasOne
    {
        return $this->hasOne(Reseller::class);
    }

    /**
     * The reseller this person IS, as opposed to the one they applied to be.
     *
     * `reseller()` answers «is there a row», which is not the same question and is the wrong one
     * almost everywhere: a pending application and a rejected one both return a Reseller, so code
     * that reads the relation directly treats an applicant the shop turned down as a reseller —
     * pricing them at reseller rates and stamping their orders with a `reseller_id` that then shows
     * up in the reseller's own sales figures.
     */
    public function activeReseller(): ?Reseller
    {
        return $this->reseller?->isTrading() ? $this->reseller : null;
    }
}
