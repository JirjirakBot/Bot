<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * Immutable record of a privileged change: who did what, to which
 * subject, with what before/after. Written from the bot's admin actions.
 */
class AuditLog extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'changes' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Record an audit entry. Never throws — auditing must not break the action it logs.
     *
     * @param  Model|null  $subject
     */
    public static function record(
        ?int $tenantId,
        string $action,
        ?int $actorTelegramId = null,
        $subject = null,
        array $changes = [],
    ): void {
        // A Telegram USER id is positive; a negative one is a group or channel, never a person who
        // acted — and `actor_id` is unsigned, so storing it threw and the whole row was lost. Kept in
        // the changes instead, so the record still says where it happened.
        if ($actorTelegramId !== null && $actorTelegramId < 0) {
            $changes['actor_chat_id'] ??= $actorTelegramId;
            $actorTelegramId = null;
        }

        try {
            static::create([
                'tenant_id' => $tenantId,
                'actor_type' => $actorTelegramId ? 'telegram' : null,
                'actor_id' => $actorTelegramId,
                'action' => $action,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject?->getKey(),
                'changes' => $changes ?: null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
