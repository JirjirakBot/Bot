<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\GiftCode;
use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Claiming a gift card — «کد هدیه» — once per PERSON, not once per bot user row.
 *
 * A gift card carries a quantity: «۵۰ بار قابل استفاده», handed out in a channel post so fifty
 * different customers each get one top-up. What it must never be is fifty top-ups for the first
 * person who finds it, and there is a `unique(gift_code_id, bot_user_id)` index on the redemption
 * table that was supposed to be the whole of that guarantee.
 *
 * ── Why the unique index was not enough ─────────────────────────────────────────────────────
 *
 * `bot_users` is per TENANT. A shop and its resellers' white-label bots are one shop to a customer
 * with several chat windows, and the same Telegram account has a separate `bot_users` row in each of
 * them — while the card itself is looked up in the OWNER's catalogue, so it is redeemable from every
 * one of those windows. One person with a shop that has four resellers therefore held five distinct
 * `bot_user_id`s and five clean shots at the same unique index: a card capped at fifty could be
 * drained five deep by one account, and the seller's only evidence was a `used_count` climbing with
 * no matching customers.
 *
 * This is the identical hole TrialPolicy was written to close for free tests, and it closes the same
 * way: count on the `telegram_id` across the family. The unique index stays — it is what makes a
 * double-tap in ONE window a clean message instead of a 500, and it is the only guard that holds
 * under two concurrent workers.
 *
 * ── One claimer for two callers ─────────────────────────────────────────────────────────────
 *
 * The bot's «کد هدیه» step and the mini app's `op=gift` both redeem cards, and they held a
 * transaction each — copied, with the comment «Same atomic reservation the bot uses» standing in for
 * the two actually being the same code. Two copies of a claim is how one of them ends up missing the
 * family check.
 */
final class GiftClaim
{
    /** Nothing was wrong with the card; this person has simply already had it. */
    public const USED = 'used';

    /** The card's whole quantity is gone. */
    public const FULL = 'full';

    public const OK = 'ok';

    /** See CodeGuesses — the limit on wrong codes is shared with the discount codes. */
    public const MAX_MISSES = CodeGuesses::MAX_MISSES;

    public const MISS_WINDOW_SECONDS = CodeGuesses::WINDOW_SECONDS;

    public const BLOCKED_TEXT = CodeGuesses::BLOCKED_TEXT;

    public static function guessingBlocked(Tenant $source, BotUser $user): bool
    {
        return CodeGuesses::blocked('gift', $source, $user);
    }

    public static function recordMiss(Tenant $source, BotUser $user): void
    {
        CodeGuesses::miss('gift', $source, $user);
    }

    /**
     * The live card a customer's typed code names, in the shop's catalogue — or null.
     *
     * Looked up as typed first (a code stored before codes were canonicalised keeps working exactly
     * as it did), then in the canonical form every code is stored in now: a Persian keyboard types
     * «۱۴۰۴» for «1404», and a code copied out of a channel post often carries an invisible
     * direction mark. Neither equals the stored code in any collation, so a real card was answered
     * «not valid». Shared by the bot's «کد هدیه» step and the mini app's redeem.
     */
    public static function find(Tenant $source, string $typed): ?GiftCode
    {
        $typed = trim($typed);
        $live = fn (string $code): ?GiftCode => GiftCode::where('tenant_id', $source->id)
            ->where('code', $code)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();

        $gift = $typed !== '' ? $live($typed) : null;
        $canonical = PromoCode::canonical($typed);

        return $gift ?? ($canonical !== null && $canonical !== $typed ? $live($canonical) : null);
    }

    /**
     * Take one use of `$gift` for `$user`, atomically.
     *
     * @param  Tenant  $source  the tenant whose catalogue the card belongs to — the shop,
     *                          even when the customer is talking to a reseller's sub-bot
     * @param  (callable(GiftCode): void)|null  $then  what the card GIVES, run inside the same
     *                                                 transaction once the use is claimed — so a
     *                                                 credit that cannot be written rolls the use
     *                                                 back instead of spending it
     * @return self::OK|self::FULL|self::USED
     */
    public static function claim(GiftCode $gift, BotUser $user, Tenant $source, ?callable $then = null): string
    {
        // The family is TrialPolicy's list, not a second copy of it: the two features close the
        // identical hole and a shop that grows a reseller must not become one-person-per-window for
        // gift cards while staying one-person-per-family for trials.
        $familyIds = TrialPolicy::familyIds($source);

        return DB::transaction(function () use ($gift, $user, $familyIds, $then) {
            $locked = GiftCode::whereKey($gift->id)->lockForUpdate()->first();

            if ($locked === null) {
                return self::FULL;   // deleted between the read and the lock
            }
            if ($locked->max_uses && (int) $locked->used_count >= (int) $locked->max_uses) {
                return self::FULL;
            }

            // Every bot_users row this PERSON has anywhere in the family. `acrossTenants()` because
            // spanning the family is the whole point and the tenant scope would narrow it back to
            // the one sub-bot the customer happens to be typing into.
            $mine = BotUser::acrossTenants()
                ->whereIn('tenant_id', $familyIds)
                ->where('telegram_id', $user->telegram_id)
                ->pluck('id')
                ->all();

            // The row about to be inserted may not be in that list — a customer whose sub-bot user
            // was created in this very request — so it is added rather than assumed.
            $mine = array_values(array_unique([...array_map('intval', $mine), (int) $user->id]));

            if (DB::table('gift_code_redemptions')
                ->where('gift_code_id', $locked->id)
                ->whereIn('bot_user_id', $mine)
                ->exists()) {
                return self::USED;
            }

            try {
                DB::table('gift_code_redemptions')->insert([
                    'gift_code_id' => $locked->id,
                    'bot_user_id' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Two taps in the same window, in the same instant. The index is the only thing that
                // can decide this one, and it just did.
                return self::USED;
            }

            $locked->increment('used_count');

            if ($then !== null) {
                $then($locked);
            }

            return self::OK;
        });
    }
}
