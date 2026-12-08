<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $guarded = [];

    protected $casts = [
        'is_visible' => 'bool',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /** «❓ سؤال متداول / 💡 نکته / …» cards, in the seller's order. See InfoBlock. */
    public function infoBlocks(): HasMany
    {
        return $this->hasMany(InfoBlock::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The group this one sits inside, or null when it stands at the top.
     *
     * Exactly one level deep — a category with a parent may not itself be a parent, which the admin
     * refuses rather than the schema. See the migration for why depth is bounded.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    public function isGroup(): bool
    {
        return $this->parent_id === null;
    }
}
