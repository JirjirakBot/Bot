<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person asking to become a reseller of this shop — what they answered, the conversation about
 * it, and how it was decided. See Support\ResellerApplications for the rules.
 */
class ResellerApplication extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    protected $guarded = [];

    protected $casts = [
        'answers' => 'array',
        'permanent' => 'bool',
        'trial_days' => 'int',
        'decided_by' => 'int',
        'reapply_after' => 'datetime',
        'decided_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    /** The pending row the owner sets terms on — trashed once the application is turned down or withdrawn. */
    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class)->withTrashed();
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /**
     * Does this decision still stop the person applying again?
     *
     * Only a rejection does, and only while it says so: «رد قطعی», or a «درخواست مجدد بعد از N روز»
     * that has not come round yet.
     */
    public function blocksReapply(): bool
    {
        if ($this->status !== self::REJECTED) {
            return false;
        }

        return $this->permanent || ($this->reapply_after !== null && $this->reapply_after->isFuture());
    }

    /** @return list<array{key:?string, q:string, a:?string}> */
    public function answerList(): array
    {
        $answers = is_array($this->answers) ? $this->answers : [];

        return array_values(array_filter(array_map(fn ($row) => is_array($row) ? [
            'key' => isset($row['key']) && is_string($row['key']) ? $row['key'] : null,
            'q' => (string) ($row['q'] ?? ''),
            'a' => isset($row['a']) && $row['a'] !== '' ? (string) $row['a'] : null,
        ] : null, $answers)));
    }
}
