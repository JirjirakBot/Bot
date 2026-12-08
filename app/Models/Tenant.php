<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Tenant extends Model
{
    protected $guarded = [];

    protected $casts = [
        'bot_token' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'payment_config' => 'encrypted:array',
        'branding' => 'array',
        'switches' => 'array',
        'feature_flags' => 'array',
        'reseller_paused_at' => 'datetime',
        'admin_disabled_at' => 'datetime',
        'removed_at' => 'datetime',
    ];

    /**
     * The `suspended_by` markers a reseller-bot status sync writes.
     */
    public const RESELLER_BOT_MARKERS = ['bot_removed', 'bot_disabled', 'bot_paused', 'reseller'];

    /**
     * Blind index of a webhook secret: the incoming URL carries the secret in the clear, and the column
     * itself is encrypted (and so cannot be searched), so the row is found by this keyed hash instead.
     * Keyed with the app key so a leaked database cannot be used to confirm guesses of a short secret.
     */
    public static function webhookLookup(string $secret): string
    {
        return hash_hmac('sha256', $secret, (string) config('app.key'));
    }

    protected static function booted(): void
    {
        static::saving(function (self $tenant) {
            if ($tenant->isDirty('webhook_secret') || ($tenant->webhook_secret !== null && $tenant->webhook_secret_hash === null)) {
                $secret = (string) $tenant->webhook_secret;
                $tenant->webhook_secret_hash = $secret === '' ? null : self::webhookLookup($secret);
            }
        });

        // Ticket uploads kept on disk (TicketAttachments::fromCustomer) live under the shop's id. The
        // rows go with the shop by foreign key, which fires no model event — so the files go here.
        static::deleted(function (self $tenant) {
            Storage::deleteDirectory("ticket-attachments/{$tenant->id}");
            // The mini-app background picture («🖼 عکس پس‌زمینه»), on the public disk.
            Storage::disk('public')->deleteDirectory("miniapp-bg/{$tenant->id}");
        });
    }

    /**
     * THE shop of this install: the one tenant with no parent. This edition hosts exactly one root shop
     * (plus its resellers' own sub-bots, which all hang under it), so «the shop» is always this row.
     */
    public static function root(): ?self
    {
        return static::query()->whereNull('parent_tenant_id')->where('type', 'seller')->orderBy('id')->first();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_tenant_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_tenant_id');
    }

    /**
     * The white-label bots of this shop's RESELLERS — the children that sell this shop's catalogue.
     *
     * Trials and exemptions are shared across the resellers' bots because those sell the shop's goods.
     */
    public function resellerBots(): HasMany
    {
        return $this->children()->where('type', 'reseller');
    }

    /** The reseller whose white-label bot this is (null for a seller's own bot). */
    public function owningReseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class, 'reseller_id');
    }

    public function panels(): HasMany
    {
        return $this->hasMany(Panel::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    public function botUsers(): HasMany
    {
        return $this->hasMany(BotUser::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /**
     * What this shop is CALLED — the one answer, for the eight places that each used to guess.
     *
     * Three sources, in the order they deserve to be believed:
     *
     *   branding['name']      what the seller typed. Nothing overrides a person's own answer.
     *   branding['bot_name']  what Telegram says the bot is called — «🛍 EXAMPLE SHOP». Refreshed
     *                         from getMe(), so it follows a seller who renames their bot.
     *   name                  the tenant row, which TenantProvisioner sets to the bot's USERNAME
     *                         at signup and nothing has ever updated since.
     *
     * That last one is why this exists. A seller who changes their bot keeps the old row: tenant
     * A shop can run @ExampleVpnBot and was still called «OldName_bot» — the username of a bot it
     * no longer uses — in its mini-app title, its storefront heading and its <title> tag. The bot's
     * display name was sitting in getMe() the whole time, unasked for.
     */
    public function brandName(): string
    {
        $branding = $this->branding ?? [];

        foreach ([$branding['name'] ?? null, $branding['bot_name'] ?? null, $this->name] as $candidate) {
            if (trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return (string) $this->bot_username;
    }

    public function isReseller(): bool
    {
        return $this->type === 'reseller';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /**
     * May this bot do anything on its own — answer its webhook, message its customers, sync?
     *
     * Its own standing AND its parent's. A reseller sub-bot sells the parent seller's panels and
     * plans, so a seller who is suspended (stopped paying, removed by the operator) takes every
     * sub-bot down with it — but the sub-bot's own row keeps `status = active`, because nothing
     * cascades the suspension onto it. Checking the row alone let a suspended seller's resellers go
     * on selling its servers and messaging its customers in its name.
     *
     * The one check for queued work to re-ask in handle(): a job dispatched before the suspension
     * still runs after it.
     */
    public function isOperational(): bool
    {
        if (! $this->isActive() || $this->isRemoved()) {
            return false;
        }
        // EVERY ancestor, not just the parent: a sub-bot runs resellers of its own, so a
        // reseller bot can hang two levels under the shop (shop → sub-bot → reseller bot), and the
        // shop's suspension is written onto neither row below it. Bounded and cycle-safe.
        $node = $this;
        $seen = [(int) $this->id => true];
        for ($depth = 0; $depth < 6 && $node->parent_tenant_id !== null; $depth++) {
            $parent = $node->parent;
            if ($parent === null || ! $parent->isActive() || $parent->isRemoved()) {
                return false;
            }
            if (isset($seen[(int) $parent->id])) {
                break;
            }
            $seen[(int) $parent->id] = true;
            $node = $parent;
        }

        return true;
    }

    public function isAdminDisabled(): bool
    {
        return $this->admin_disabled_at !== null;
    }

    public function isResellerPaused(): bool
    {
        return $this->reseller_paused_at !== null;
    }

    /**
     * Why a reseller bot is (or is not) running, in the order that decides it:
     * removed → admin-disabled → paused by the reseller → the whole reseller suspended → active.
     *
     * @return 'removed'|'disabled'|'paused'|'suspended'|'active'
     */
    public function resellerBotState(?Reseller $owner = null): string
    {
        $owner ??= Reseller::owning($this);

        return match (true) {
            $this->isRemoved() => 'removed',
            $this->isAdminDisabled() => 'disabled',
            $this->isResellerPaused() => 'paused',
            $owner?->status !== 'active' => 'suspended',
            default => 'active',
        };
    }

    /**
     * Bring `status` in line with the bot's own switches and its reseller's standing.
     *
     * Status is derived, never set by hand for a reseller bot: that is what lets a reseller-wide
     * suspend and reactivate restore exactly the bots that were running before, and never one the
     * admin switched off individually or the reseller paused.
     */
    public function syncResellerBotStatus(?Reseller $owner = null): void
    {
        $state = $this->resellerBotState($owner);
        $status = $state === 'active' ? 'active' : 'suspended';
        $by = match ($state) {
            'removed' => 'bot_removed',
            'disabled' => 'bot_disabled',
            'paused' => 'bot_paused',
            'suspended' => 'reseller',
            default => null,
        };

        if ($this->status !== $status || $this->suspended_by !== $by) {
            $this->forceFill(['status' => $status, 'suspended_by' => $by])->save();
        }
    }

    /** Read a §6.5 master switch (defaults to on). */
    public function switch(string $key, bool $default = true): bool
    {
        return (bool) ($this->switches[$key] ?? $default);
    }
}
