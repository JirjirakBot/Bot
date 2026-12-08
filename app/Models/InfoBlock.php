<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One typed card on a plan or a category — a question with its answer, a tip, a warning, a
 * description or a perk. See the create_info_blocks migration for the shape, and
 * App\Support\InfoBlocks for how the customer sees them.
 *
 * `title` and `body` are seller-authored and may carry `<tg-emoji>` tags (premium emoji); every
 * renderer escapes around them (bot) or strips them (mini app).
 */
class InfoBlock extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sort_order' => 'int',
    ];

    /** @var array<string,array{0:string,1:string}> type => [emoji, label] */
    public const TYPES = [
        'faq' => ['❓', 'سؤال متداول'],
        'tip' => ['💡', 'نکته'],
        'warning' => ['⚠️', 'هشدار'],
        'about' => ['📝', 'توضیحات'],
        'perk' => ['✅', 'مزیت'],
    ];

    /** A plan's or a category's blocks stop at this many — a shelf of forty cards is nobody's FAQ. */
    public const MAX_PER_OWNER = 15;

    /** Counted as a reader sees it (a premium emoji is one glyph). */
    public const MAX_TITLE = 80;

    public const MAX_BODY = 700;

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public static function isType(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public function emoji(): string
    {
        return self::TYPES[$this->type][0] ?? '📝';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type][1] ?? 'توضیحات';
    }
}
