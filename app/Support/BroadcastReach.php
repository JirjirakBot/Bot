<?php

namespace App\Support;

use App\Bot\Kernel\BotContext;
use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberUpdated;

/**
 * Who a broadcast can no longer reach — remembered on the customer, and skipped until they return.
 *
 * ── The report that answered nothing ────────────────────────────────────────────────────────
 *
 * TelegramSender sorts a send into three outcomes: `sent`, `failed` (a real error worth retrying)
 * and `skipped` — «this recipient will never receive anything»: they blocked the bot, deleted their
 * account, or never started a chat with it. The completion summary once counted the first two and
 * silently dropped the third, so a broadcast to four thousand people could report
 *
 *      📨 ارسال موفق: ۱۲
 *      👥 کل گیرندگان: ۴٫۰۰۰
 *
 * and leave 3,988 unaccounted for. The mark on the customer fixed the report: the confirm step
 * could say how many of an audience were unreachable BEFORE the send.
 *
 * ── From advisory to skipped ────────────────────────────────────────────────────────────────
 *
 * The mark used to be advisory on purpose, on the theory that Telegram lets a person unblock a bot
 * without telling it. That is not so: a bot receives a `my_chat_member` update with status `kicked`
 * when a private chat blocks it and `member` when it is unblocked, and any message from the person
 * is proof on its own. With both halves observable there is no reason to keep paying for the
 * refusal — every broadcast and every «you have not connected yet» nudge was one refused
 * API call per blocked customer, out of the same ~30/s budget
 * the reachable customers were waiting behind. On a shop whose «بدون سرویس فعال» audience is mostly
 * people who left by blocking the bot, that was most of the budget.
 *
 * So the mark is now `bot_users.blocked_bot_at`, a column every message audience filters on
 * ({@see Segment::reachable()}), set from the one place that classifies a send as permanently
 * undeliverable ({@see TelegramSender::toTenantChat()}), from the broadcast job's own outcome, and
 * from Telegram's `kicked`; cleared by `member` and by any update from the person
 * ({@see BotContext::user()}). The owner sees the count on «📊 آمار».
 */
final class BroadcastReach
{
    /**
     * Record that these chats are permanently undeliverable.
     *
     * One UPDATE, and only the rows not already marked are written: after the first broadcast
     * almost every blocked customer is already stamped, and re-stamping them all would turn a
     * report into a write per recipient on every send.
     *
     * @param  list<int>  $telegramIds
     */
    public static function unreachable(int $tenantId, array $telegramIds): void
    {
        if ($telegramIds === []) {
            return;
        }

        BotUser::where('tenant_id', $tenantId)
            ->whereIn('telegram_id', $telegramIds)
            ->whereNull('blocked_bot_at')
            ->update(['blocked_bot_at' => now()]);
    }

    /** They are talking to the bot again, so whatever we learned in a 403 is out of date. */
    public static function reachable(BotUser $user): void
    {
        if (! self::isBlocked($user)) {
            return;
        }

        $user->forceFill(['blocked_bot_at' => null])->save();
    }

    public static function isBlocked(BotUser $user): bool
    {
        return $user->blocked_bot_at !== null;
    }

    /**
     * How many of an audience have blocked the bot and will therefore not be sent to — the people
     * {@see Segment::reachable()} leaves out of this very segment.
     */
    public static function blockedIn(Tenant $tenant, string $segment): int
    {
        return Segment::blocked($tenant, $segment)->count();
    }

    /**
     * «— ۳٫۹۸۸ نفر ربات را بلاک کرده‌اند و کنار گذاشته شدند» — appended to a headcount, or nothing.
     *
     * Returned as a whole clause rather than a number so a caller cannot print it without the
     * explanation; the bare figure beside a total reads as a second audience.
     */
    public static function note(Tenant $tenant, string $segment): string
    {
        $blocked = self::blockedIn($tenant, $segment);

        return $blocked > 0
            ? ' — '.Num::persian(number_format($blocked)).' نفر ربات را بلاک کرده‌اند و از فهرست کنار گذاشته شدند'
            : '';
    }

    /** How many of a shop's customers have blocked its bot, for the owner's dashboard. */
    public static function count(Tenant $tenant): int
    {
        return BotUser::where('tenant_id', $tenant->id)->whereNotNull('blocked_bot_at')->count();
    }

    /**
     * Telegram's own word on it: a `my_chat_member` update in a PRIVATE chat.
     *
     * The bot's status in a private chat changes for exactly two reasons — the person blocked it
     * (`kicked`) or unblocked it (`member`) — and Telegram sends the update either way, without the
     * person typing anything. This is what lets a stamped customer be skipped rather than merely
     * counted: the day they unblock the bot, this clears the mark before they have said a word.
     *
     * Returns true when the update was a private-chat one and has been handled, so the handler can
     * leave channel and group changes to the notification-channel binding.
     */
    public static function observe(Tenant $tenant, ?ChatMemberUpdated $update): bool
    {
        if (! $update instanceof ChatMemberUpdated) {
            return false;
        }
        $type = (string) ($update->chat->type->value ?? $update->chat->type);
        if ($type !== 'private') {
            return false;
        }

        $status = (string) ($update->new_chat_member->status->value ?? $update->new_chat_member->status);
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) $update->chat->id)->first();

        if ($user && $status === 'kicked') {
            self::unreachable((int) $tenant->id, [(int) $user->telegram_id]);
        } elseif ($user && $status === 'member') {
            self::reachable($user);
        }

        return true;
    }
}
