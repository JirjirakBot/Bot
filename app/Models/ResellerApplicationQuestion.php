<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One question on a shop's reseller application form («📝 فرم درخواست نمایندگی»).
 *
 * The built-in ones carry a `key`; the owner's own have none. The key is what the one rule between
 * questions reads — «روزی چند فروش» is skipped for somebody who said they sell for the first time —
 * so it survives the owner rewording either question.
 */
class ResellerApplicationQuestion extends Model
{
    use BelongsToTenant;

    public const CHOICE = 'choice';

    public const TEXT = 'text';

    public const PHONE = 'phone';

    /** @var array<string, string> */
    public const TYPES = [
        self::CHOICE => '🔘 چندگزینه‌ای',
        self::TEXT => '✍️ متنی',
        self::PHONE => '📱 شماره تماس',
    ];

    /** @var array<string, string> */
    public const TYPE_HINTS = [
        self::CHOICE => 'متقاضی روی یکی از دکمه‌ها می‌زند',
        self::TEXT => 'متقاضی جواب را می‌نویسد',
        self::PHONE => 'متقاضی شماره‌اش را با دکمهٔ تلگرام می‌فرستد',
    ];

    public const MAX_OPTIONS = 8;

    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
        'is_required' => 'bool',
        'is_active' => 'bool',
        'sort_order' => 'int',
    ];

    /** @return list<string> */
    public function choices(): array
    {
        return array_values(array_filter((array) ($this->options ?? []), fn ($o) => is_string($o) && $o !== ''));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
