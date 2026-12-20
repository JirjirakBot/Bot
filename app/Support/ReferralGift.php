<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\DiscountReservation;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «هدیه کاربر دعوت‌شده» — what the INVITED person gets, as opposed to the person who invited them.
 *
 * The two halves of a referral programme pay different people for different things and had grown
 * very unevenly. The referrer's half has four delivery modes, a screen of its own and a fallback for
 * when a mode cannot be delivered (ReferralRewardScreen, OrderService::rewardReferrer). The invitee's
 * half was a single Toman figure credited to their wallet at `/start`.
 *
 * There are four modes now, and the shop picks one:
 *
 *  · `none` — nothing; a shop that rewards only the referrer.
 *  · `signup_credit` — the legacy behavior, unchanged: `referral_signup_gift` Toman into the new
 *    customer's wallet the moment the link is followed.
 *  · `code_percent` — a discount code, minted for this one customer, worth a percentage.
 *  · `code_fixed` — the same, worth a flat Toman amount.
 *
 * ── Why a CODE and not a silent discount ────────────────────────────────────────────────────
 *
 * Because the shop already has a discount engine, and everything a welcome offer needs is in it:
 * an expiry (which is the urgency that makes a welcome offer work at all), «فقط اولین خرید»,
 * a per-customer cap, a global cap, and a screen where the seller can see every code they have
 * outstanding. A second, parallel way to take money off a price would have to re-answer all of that,
 * and would answer at least one of them differently.
 *
 * The code is minted by OfferCode — the same machinery the wheel and the raffle use — which expresses
 * «one code for one person» as a unique random string with `max_uses=1` and `per_user_limit=1`,
 * because `discount_codes` has no `bot_user_id` column to say it directly.
 *
 * ── The customer never types it ─────────────────────────────────────────────────────────────
 *
 * It is DM'd to them so they can see what they were given, and it is also put in their pocket
 * (`meta['referral_offer']`), which BuyScreen spends onto the first invoice they open. The pocket is
 * NOT emptied on first use: it has to survive a declined card and still be there on the retry,
 * which is the whole difference between a welcome offer and a coupon.
 */
final class ReferralGift
{
    public const NONE = 'none';

    /**
     * Wallet credit at `/start`. The stored string is the legacy one on purpose: this value is what
     * the migration writes for every existing shop, and renaming it would orphan all of them.
     */
    public const SIGNUP_CREDIT = 'signup_credit';

    public const CODE_PERCENT = 'code_percent';

    public const CODE_FIXED = 'code_fixed';

    /** mode => the label a seller reads on the picker. */
    public const MODES = [
        self::NONE => '🚫 بدون هدیه',
        self::SIGNUP_CREDIT => '💰 پاداش به کیف پول (هنگام ثبت‌نام)',
        self::CODE_PERCENT => '٪ کد تخفیف درصدی',
        self::CODE_FIXED => '🎟 کد تخفیف مبلغ ثابت',
    ];

    /** The modes that hand over a discount code rather than money. */
    public const CODE_MODES = [self::CODE_PERCENT, self::CODE_FIXED];

    public const MODE_KEY = 'referral_invitee_gift';

    /** What `code_percent` is worth, 1..100. */
    public const PERCENT_KEY = 'referral_invitee_percent';

    /** What `code_fixed` is worth, in Toman. */
    public const AMOUNT_KEY = 'referral_invitee_amount';

    /** How many days the minted code is good for. */
    public const TTL_KEY = 'referral_invitee_days';

    /** The Toman figure `signup_credit` pays — the key every existing shop already has. */
    public const LEGACY_AMOUNT_KEY = 'referral_signup_gift';

    /** Where the code waits between being minted and being spent. */
    public const POCKET_KEY = 'referral_offer';

    /** A code was minted for this customer; never mint a second one. */
    public const ISSUED_FLAG = 'referral_gift_issued';

    /** Long enough to decide, short enough to be a reason to decide now. */
    public const DEFAULT_TTL_DAYS = 30;

    /** What the minted codes are called, so a seller can pick them out of the list. */
    private const PREFIX = 'REF';

    public static function mode(Tenant $tenant): string
    {
        return self::modeOf($tenant->branding ?? []);
    }

    /**
     * The chosen mode, or the one the shop's legacy settings imply.
     *
     * Nothing chosen means the shop predates this setting, and a missing key must not silently turn
     * an incentive on or off: an existing signup gift IS a `signup_credit` shop and goes on behaving
     * exactly as it did, and a shop with no gift is `none`. The migration writes these same answers
     * down, but the inference is what makes the READ safe — on a tenant restored from an old dump,
     * on a row the migration has not reached, and on anything that makes a tenant without it.
     *
     * @param  array<string,mixed>  $branding
     */
    public static function modeOf(array $branding): string
    {
        $mode = (string) ($branding[self::MODE_KEY] ?? '');

        if (isset(self::MODES[$mode])) {
            return $mode;
        }

        return (int) ($branding[self::LEGACY_AMOUNT_KEY] ?? 0) > 0 ? self::SIGNUP_CREDIT : self::NONE;
    }

    /** The percentage a `code_percent` shop gives, clamped. 0 when that is not the mode. */
    public static function percent(Tenant $tenant): int
    {
        return self::mode($tenant) === self::CODE_PERCENT
            ? max(0, min(100, (int) (($tenant->branding ?? [])[self::PERCENT_KEY] ?? 0)))
            : 0;
    }

    /** The Toman a `code_fixed` shop gives. 0 when that is not the mode. */
    public static function amount(Tenant $tenant): int
    {
        return self::mode($tenant) === self::CODE_FIXED
            ? max(0, (int) (($tenant->branding ?? [])[self::AMOUNT_KEY] ?? 0))
            : 0;
    }

    /** What `signup_credit` pays, in Toman. */
    public static function signupAmount(Tenant $tenant): int
    {
        return max(0, (int) (($tenant->branding ?? [])[self::LEGACY_AMOUNT_KEY] ?? 0));
    }

    /** How long a minted code lives. */
    public static function ttlDays(Tenant $tenant): int
    {
        $raw = (int) (($tenant->branding ?? [])[self::TTL_KEY] ?? 0);

        return $raw > 0 ? min(365, $raw) : self::DEFAULT_TTL_DAYS;
    }

    /** Is this shop configured to hand the invited customer a code, and is it worth anything? */
    public static function givesCode(Tenant $tenant): bool
    {
        return match (self::mode($tenant)) {
            self::CODE_PERCENT => self::percent($tenant) > 0,
            self::CODE_FIXED => self::amount($tenant) > 0,
            default => false,
        };
    }

    /**
     * Hand a newly-referred customer their welcome.
     *
     * Called from `/start`, once, at the moment the referral is attributed — which is the only moment
     * the bot knows this person is new AND invited. Returns the sentence to send them, or null when
     * the shop gives nothing (or has already given it).
     *
     * The wallet mode pays here because that is what it means; the code modes mint a code, park it in
     * the customer's pocket and say so. Neither TAKES anything: what a code costs is settled by the
     * discount engine when it lands on an invoice that gets paid.
     */
    public static function grant(Tenant $tenant, BotUser $user): ?string
    {
        $mode = self::mode($tenant);

        if ($mode === self::NONE || ($user->meta[self::ISSUED_FLAG] ?? false)) {
            return null;
        }

        // The whole grant is one transaction with the customer's row locked, so two `/start`s
        // arriving together — a double-tap on the link, Telegram redelivering an update — cannot
        // both pass the flag check and hand out two welcomes. The lock is taken before the flag is
        // re-read INSIDE it, which is the part that makes the check mean anything.
        //
        // A failure rolls the flag back with it: nothing is written unless the wallet was credited
        // or the code was minted, so a transient failure leaves the customer no worse off than
        // before it, rather than flagged as paid and holding nothing.
        try {
            return DB::transaction(function () use ($tenant, $user, $mode): ?string {
                $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();

                if (! $locked || ($locked->meta[self::ISSUED_FLAG] ?? false)) {
                    return null;
                }

                $said = match ($mode) {
                    self::SIGNUP_CREDIT => self::creditWallet($tenant, $locked),
                    self::CODE_PERCENT, self::CODE_FIXED => self::issueCode($tenant, $locked),
                    default => null,
                };

                if ($said !== null) {
                    $user->setRelations([])->forceFill(['meta' => $locked->meta])->syncOriginal();
                }

                return $said;
            });
        } catch (Throwable $e) {
            // A welcome nobody could be given is not worth failing somebody's `/start` over: they
            // still get into the shop, and the referral is still attributed, so the referrer is
            // still paid when they buy.
            //
            // It is NOT retried on a later visit, and that is not an oversight to fix here — the
            // caller only reaches this while the customer has no referrer yet, which stopped being
            // true a line before this ran. Retrying would mean minting codes for every long-standing
            // referred customer the next time they typed /start, which is a different feature.
            report($e);

            return null;
        }
    }

    /** The code this customer is holding, if any. */
    public static function pocket(BotUser $user): ?string
    {
        $code = trim((string) (($user->meta ?? [])[self::POCKET_KEY] ?? ''));

        return $code !== '' ? $code : null;
    }

    /**
     * Empty the pocket.
     *
     * Deliberately NOT done on first use. This one must survive a declined
     * card and be there on the retry. So it is emptied only when it can no longer do anything: the
     * order carrying it was paid, or the code expired.
     */
    public static function emptyPocket(BotUser $user): void
    {
        if (! array_key_exists(self::POCKET_KEY, $user->meta ?? [])) {
            return;
        }

        // Against a freshly LOCKED row, removing only our own key. markPaid() calls this with the
        // order's cached botUser, read before rewardReferrer() stamped `referral_rewarded` on a
        // separately-locked row — writing that stale copy back erased the one-time flag, and the
        // customer's next purchase paid their referrer a second time.
        $meta = DB::transaction(function () use ($user): ?array {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }
            $meta = $locked->meta ?? [];
            if (array_key_exists(self::POCKET_KEY, $meta)) {
                unset($meta[self::POCKET_KEY]);
                $locked->forceFill(['meta' => $meta])->save();
            }

            return $locked->meta ?? [];
        });

        // Re-sync the caller's copy so ITS next write cannot resurrect the stale state either.
        if ($meta !== null) {
            $user->forceFill(['meta' => $meta])->syncOriginalAttribute('meta');
        }
    }

    /**
     * Free the welcome code from this buyer's OTHER unpaid invoices, so it can land on this one.
     *
     * A discount slot is reserved the moment the code is applied, and `per_user_limit = 1` means the
     * reservation held by a dead invoice would refuse the code on every later attempt — the customer
     * whose card was declined would never see their welcome offer again. Releasing it means taking
     * the code back OFF those orders too, price included: a reservation and a discounted total have
     * to travel together, or the buyer could pay the old invoice at the discounted price with nothing
     * reserved for it.
     *
     * An invoice with a payment still PENDING is left alone — an allocated card amount is the figure the
     * customer was asked to transfer (see PayableAmount), and moving the price out from under it breaks that. That invoice is the one the customer is actually paying, so it is also the one that
     * should keep the code.
     */
    public static function reclaim(BotUser $user, string $code, ?int $exceptOrderId = null): void
    {
        $orders = Order::where('tenant_id', $user->tenant_id)
            ->where('bot_user_id', $user->id)
            ->where('status', 'pending')
            ->where('discount_code', $code)
            ->when($exceptOrderId, fn ($q) => $q->whereKeyNot($exceptOrderId))
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'pending'))
            ->get();

        foreach ($orders as $order) {
            DiscountReservation::release($order);

            $meta = $order->meta ?? [];
            $base = (int) ($meta['base_amount'] ?? $order->amount);
            unset($meta['discount_id']);

            $order->update(['amount' => $base, 'discount_code' => null, 'meta' => $meta]);
        }
    }

    /**
     * Has this customer completed a purchase before?
     *
     * `sales()` rather than «an order row exists»: pending, failed, expired and purged invoices are
     * not purchases, and neither is or a free trial — which is `type=new` at `amount=0`. The minted code carries `first_purchase_only`, so the
     * discount engine asks this same question itself; this is here for the screens that want to say
     * so before the customer finds out at the till.
     */
    public static function hasPriorSale(BotUser $user): bool
    {
        return Order::where('tenant_id', $user->tenant_id)
            ->where('bot_user_id', $user->id)
            ->where('type', 'new')
            ->sales()
            ->exists();
    }

    /** The legacy welcome credit, paid on arrival. */
    private static function creditWallet(Tenant $tenant, BotUser $user): ?string
    {
        $gift = self::signupAmount($tenant);

        if ($gift <= 0) {
            return null;
        }

        app(WalletService::class)->credit($user, $gift, 'topup', 'Signup gift');
        self::flag($user, [self::ISSUED_FLAG => true, 'signup_gift' => true]);

        return '🎉 هدیه خوش‌آمدگویی '.number_format($gift).' تومان به کیف پول شما اضافه شد!';
    }

    /** Mint this customer's own code, park it in their pocket, and tell them what it is worth. */
    private static function issueCode(Tenant $tenant, BotUser $user): ?string
    {
        if (! self::givesCode($tenant)) {
            return null;
        }

        $ttl = self::ttlDays($tenant);
        $percent = self::percent($tenant);

        $code = $percent > 0
            ? OfferCode::issuePercent($tenant, self::PREFIX, $percent, $ttl, firstPurchaseOnly: true, for: $user)
            : OfferCode::issueFixed($tenant, self::PREFIX, self::amount($tenant), $ttl, firstPurchaseOnly: true, for: $user);

        self::flag($user, [self::ISSUED_FLAG => true, self::POCKET_KEY => $code->code]);

        $worth = $percent > 0
            ? Num::persian((string) $percent).'٪ تخفیف'
            : Ui::toman((int) $code->value).' تخفیف';

        return Ui::screen(
            '🎁 خوش آمدید',
            'کد تخفیف اختصاصی شما برای اولین خرید:',
            '',
            Ui::field('🎟', 'کد', '<code>'.e($code->code).'</code>'),
            Ui::field('💸', 'ارزش', $worth),
            Ui::field('⏳', 'اعتبار', Num::persian((string) $ttl).' روز'),
            '',
            'ℹ️ هنگام خرید خودکار اعمال می‌شود؛ لازم نیست چیزی وارد کنید.',
            'ℹ️ این کد فقط برای شما و فقط یک‌بار قابل استفاده است.',
        );
    }

    /** @param array<string,mixed> $values */
    private static function flag(BotUser $user, array $values): void
    {
        $user->forceFill(['meta' => array_merge($user->meta ?? [], $values)])->save();
    }

    /** The minted code row, or null once it has gone. */
    public static function codeOf(Tenant $tenant, string $code): ?DiscountCode
    {
        return DiscountCode::where('tenant_id', OfferCode::source($tenant)->id)
            ->where('code', $code)
            ->liveFirst()
            ->first();
    }
}
