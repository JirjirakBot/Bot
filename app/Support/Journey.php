<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The purchase journey, measured: the funnel steps no other row records, and one structured log line
 * per money/fulfilment event.
 *
 * ── Two things, deliberately small ──────────────────────────────────────────────────────────
 *
 * mark() writes a `journey_events` row for a step that would otherwise leave no trace — opening the
 * purchase flow, looking at a list of plans, opening the connection guide, tapping a one-tap import.
 * One row per customer per step per Tehran day; repeats are absorbed by the unique key, and a cache
 * key in front of it keeps a customer tapping around the catalogue from costing a write per tap.
 *
 * event() writes a log line named `journey.<event>` with an allow-listed context. It is evidence for
 * an operator reading logs, not a store the reports read: the reports read the business tables.
 *
 * ── What may never be in a line ─────────────────────────────────────────────────────────────
 *
 * Only the keys in LOG_KEYS survive, and each is an id, an amount, a rail, a status, a count or a
 * duration. No names, usernames, phone numbers, subscription URLs, configs, receipt files, card
 * numbers, form answers — a caller that passes one has it dropped here, so a
 * careless call site cannot leak through this class.
 *
 * Neither method may ever break the flow that calls it: both swallow and report their own failures.
 */
final class Journey
{
    /** Opened the purchase flow (VPN, digital store or a panel list). */
    public const BUY_ENTRY = 'buy_entry';

    /** Saw a list of plans or products to choose from. */
    public const PLANS = 'plans';

    /** Opened the connection guide for a delivered service. */
    public const GUIDE = 'guide';

    /** Tapped a one-tap import button (the install page was opened — NOT a confirmed connection). */
    public const IMPORT = 'import';

    public const STAGES = [self::BUY_ENTRY, self::PLANS, self::GUIDE, self::IMPORT];

    /** The only context keys a journey log line may carry. */
    private const LOG_KEYS = [
        'tenant_id', 'order_id', 'payment_id', 'account_id', 'deposit_id', 'service_order_id',
        'type', 'rail', 'amount', 'expected_amount', 'status', 'from_status', 'via', 'outcome',
        'attempts', 'seconds', 'score', 'decision', 'panel_id', 'kind',
    ];

    public static function mark(Tenant|int $tenant, BotUser|int|null $user, string $stage, ?int $refId = null): void
    {
        $tenantId = $tenant instanceof Tenant ? (int) $tenant->id : $tenant;
        $userId = $user instanceof BotUser ? (int) $user->id : (int) $user;
        if ($tenantId <= 0 || $userId <= 0 || ! in_array($stage, self::STAGES, true)) {
            return;
        }

        $day = now()->toDateString();

        try {
            // Seen today already: nothing to write. Cache::add is atomic, so two taps landing together
            // still reach the database once at most — and the unique key holds even if the cache is gone.
            if (! Cache::add("journey:{$tenantId}:{$userId}:{$stage}:{$day}", 1, now()->endOfDay())) {
                return;
            }

            DB::table('journey_events')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'bot_user_id' => $userId,
                'stage' => $stage,
                'day' => $day,
                'ref_id' => $refId,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param array<string,mixed> $context */
    public static function event(string $event, array $context): void
    {
        try {
            Log::info('journey.'.$event, array_intersect_key($context, array_flip(self::LOG_KEYS)));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
