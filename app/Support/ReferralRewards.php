<?php

namespace App\Support;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What an invite pays out — the invitee's welcome gift, the referrer's per-join cash, milestones and
 * trial reward — and WHEN.
 *
 * Attribution happens on the first /start, before the rules and the forced-join channels, so accepting
 * later never loses who brought somebody. The rewards used to be paid at that same moment: ten
 * throwaway accounts opening a referral link and never accepting anything still earned the referrer
 * his milestone cash and each account its welcome credit. So while the shop's gate is up (the rules,
 * or channels to join), the rewards are OWED, not paid — `meta.referral_rewards_pending` — and settled
 * once the invitee is through the gate. An invitee whose rewards are owed does not count toward the
 * referrer's milestones or the contest board either.
 *
 * Every payout is already once-only on its own (ReferralGift's issued flag, the invitee's
 * `referral_join_owed`, the referrer's `milestones_claimed`, the consumed trial offer); the pending flag is cleared under a row lock, so a
 * double-tapped «✅» settles once.
 */
final class ReferralRewards
{
    /** «٪ از هر خرید و تمدید» — the percent reward is paid on renewals too, not only the first purchase. */
    public const RECURRING_PERCENT = 'referral_recurring_percent';

    public const PENDING = 'referral_rewards_pending';

    /** Branding: Toman credited to the referrer for each NEW member who gets through the gate (0 = off). */
    public const JOIN_KEY = 'referral_join_reward';

    /** Invitee meta: this new member's join reward is still to be paid — claimed once, under a lock. */
    public const JOIN_OWED = 'referral_join_owed';

    /** Just attributed: pay now if the invitee is already through the gate, else owe it. */
    public static function attributed(BotContext $context, BotUser $invitee, BotUser $referrer): void
    {
        $owed = [];
        // Only somebody first seen on THIS /start is a new member: an old customer opening a friend's
        // link later would be cash for a member the shop already had.
        if ($invitee->wasRecentlyCreated && (int) ($context->tenant->branding[self::JOIN_KEY] ?? 0) > 0) {
            $owed[self::JOIN_OWED] = true;
        }
        $clear = self::clear($context, $invitee);
        if (! $clear) {
            $owed[self::PENDING] = true;
        }
        if ($owed !== []) {
            $invitee->forceFill(['meta' => array_merge($invitee->meta ?? [], $owed)])->save();
        }

        if ($clear) {
            self::pay($context, $invitee, $referrer);
        }
    }

    /** How far up a referral chain inDownline() looks — far past any honest chain, and bounded. */
    public static function paysRecurringPercent(array $branding): bool
    {
        return (bool) ($branding[self::RECURRING_PERCENT] ?? false)
            && ($branding['referral_reward_mode'] ?? 'wallet') === 'wallet'
            && (int) ($branding['referral_percent'] ?? 0) > 0;
    }

    private const UPLINE_HOPS = 50;

    /**
     * Was `$referrer` brought in — directly or further down the line — by `$user`?
     *
     * Attribution asks only «does this person have a referrer yet», and somebody who arrived on their
     * own never does. So opening a link of the friend they had invited made each the other's
     * referrer: a second welcome gift, a milestone rung, and commission on the original referrer's
     * purchases. Walked up the whole chain, because A → B → C → A is the same loop with one more
     * account in it.
     */
    public static function inDownline(BotUser $referrer, BotUser $user): bool
    {
        $seen = [];
        $id = (int) $referrer->id;

        for ($hop = 0; $hop < self::UPLINE_HOPS && $id > 0 && ! isset($seen[$id]); $hop++) {
            if ($id === (int) $user->id) {
                return true;
            }
            $seen[$id] = true;
            $id = (int) BotUser::where('tenant_id', $referrer->tenant_id)->whereKey($id)->value('referrer_id');
        }

        return false;
    }

    /** The invitee may have just passed the gate: pay what was owed, once. */
    public static function settle(BotContext $context, BotUser $invitee): void
    {
        if (! ($invitee->meta[self::PENDING] ?? false) || ! $invitee->referrer_id) {
            return;
        }
        if (! self::clear($context, $invitee)) {
            return;
        }

        $claimed = DB::transaction(function () use ($invitee): bool {
            $locked = BotUser::whereKey($invitee->id)->lockForUpdate()->first();
            if (! $locked || ! ($locked->meta[self::PENDING] ?? false)) {
                return false;
            }
            $meta = $locked->meta ?? [];
            unset($meta[self::PENDING]);
            $locked->forceFill(['meta' => $meta])->save();

            return true;
        });
        if (! $claimed) {
            return;
        }

        $invitee->refresh();
        $referrer = BotUser::where('tenant_id', $invitee->tenant_id)->find($invitee->referrer_id);
        if ($referrer) {
            self::pay($context, $invitee, $referrer);
        }
    }

    /**
     * Through the whole gate — the rules and every channel, the BUY stage being the stricter one.
     *
     * Membership from the cache where it says «joined» (a check a moment ago put it there), live
     * otherwise. An admin is never stopped by the gate, so nothing of theirs is owed either.
     */
    private static function clear(BotContext $context, BotUser $invitee): bool
    {
        try {
            if (app(Guards::class)->isAdmin($context->tenant, (int) $invitee->telegram_id)) {
                return true;
            }

            return OnboardingGate::isClear(OnboardingGate::pending($context->bot, $context->tenant, $invitee, OnboardingGate::BUY, cached: true));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private static function pay(BotContext $context, BotUser $invitee, BotUser $referrer): void
    {
        // The invited customer's welcome — a wallet credit, or their own discount code (ReferralGift
        // decides which and owns the once-only flag).
        if ($welcome = ReferralGift::grant($context->tenant, $invitee)) {
            $invitee->refresh();
            try {
                $context->bot->sendMessage(text: $welcome, parse_mode: 'HTML', chat_id: (int) $invitee->telegram_id);
            } catch (Throwable) {
            }
        }

        self::payJoinReward($context, $invitee, $referrer);
    }

    /** «پاداش معرف به ازای هر عضویت» — cash for the friend getting in, not only for their first purchase. */
    private static function payJoinReward(BotContext $context, BotUser $invitee, BotUser $referrer): void
    {
        if (! ($invitee->meta[self::JOIN_OWED] ?? false)) {
            return;
        }
        $amount = (int) ($context->tenant->branding[self::JOIN_KEY] ?? 0);

        // Claimed and credited in one transaction: a credit that throws rolls the claim back with it,
        // and a double update finds the flag already gone.
        try {
            $paid = DB::transaction(function () use ($invitee, $referrer, $amount): bool {
                $locked = BotUser::whereKey($invitee->id)->lockForUpdate()->first();
                if (! $locked || ! ($locked->meta[self::JOIN_OWED] ?? false)) {
                    return false;
                }
                $meta = $locked->meta;
                unset($meta[self::JOIN_OWED]);
                $locked->forceFill(['meta' => $meta])->save();
                $invitee->forceFill(['meta' => $meta])->syncOriginalAttribute('meta');
                if ($amount <= 0) {
                    return false;
                }
                app(WalletService::class)->credit($referrer, $amount, 'commission', 'Referral join '.$invitee->telegram_id);

                return true;
            });
        } catch (Throwable $e) {
            report($e);

            return;
        }

        if ($paid) {
            try {
                $context->bot->sendMessage(
                    text: '🎉 یکی از دوستانتان با لینک دعوت شما عضو شد و '.Ui::toman($amount).' پاداش به کیف پول شما اضافه شد.',
                    chat_id: (int) $referrer->telegram_id,
                );
            } catch (Throwable) {
            }
        }
    }
}
