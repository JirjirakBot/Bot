<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PricingService;
use Illuminate\Support\Carbon;

/**
 * «⭐ تمدید ماهانه خودکار با استارز» — a Telegram Stars SUBSCRIPTION that renews one service.
 *
 * Wallet auto-renew (AutoRenewCommand) needs the customer to keep a balance topped up, and most of
 * the renewals it cannot make fail on exactly that. A Stars subscription is Telegram charging the
 * customer's Stars every 30 days on its own, the way an app store subscription does: one payment
 * sheet, and from then on a `successful_payment` (`is_recurring`) arrives every month without anybody
 * opening the bot. Each one renews the service through the same door every paid renewal uses.
 *
 * ── What Telegram fixes, and what that rules out ─────────────────────────────────────────────
 *
 *  - The period is 30 days (`subscription_period` = 2 592 000 — the only value accepted), so only a
 *    plan that IS 30 days can ride one: each charge buys one plan period. A 90-day plan billed
 *    monthly would be renewed three times as often as it was sold.
 *  - The price is fixed when the customer subscribes and is capped at 10 000 ⭐. A shop that later
 *    changes its rate keeps charging the old figure to existing subscribers — the same promise
 *    every subscription makes — and the quote is stamped on the service so the books record what
 *    was actually charged.
 *  - Only `createInvoiceLink` takes a period, so the offer is a link, not an invoice message.
 *
 * A reseller's sub-bot is not offered one: Stars land in the bot that issued the link, and the
 * recurring charges would arrive there month after month with nothing in the reseller billing that
 * expects them.
 */
final class StarSubscriptions
{
    /** Telegram's one accepted subscription period: 30 days, in seconds. */
    public const PERIOD = 2_592_000;

    /** Telegram's ceiling on a subscription's price, in Stars. */
    public const MAX_STARS = 10_000;

    /** The only plan length a 30-day charge can renew honestly. */
    public const PLAN_DAYS = 30;

    /** Where a service keeps its subscription. */
    public const META = 'stars_sub';

    public const ACTIVE = 'active';

    public const CANCELED = 'canceled';

    public const FAILED = 'failed';

    public static function payload(int $tenantId, int $accountId): string
    {
        return "starsub:{$tenantId}:{$accountId}";
    }

    /** @return array{0:int,1:int}|null [tenantId, accountId] */
    public static function parse(?string $payload): ?array
    {
        if (! is_string($payload) || ! preg_match('/^starsub:(\d+):(\d+)$/', $payload, $m)) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /** @return array<string,mixed>|null the service's subscription, or null when it never had one */
    public static function of(Account $account): ?array
    {
        $sub = $account->meta[self::META] ?? null;

        return is_array($sub) ? $sub : null;
    }

    /** Is Telegram still going to charge for this service next month? */
    public static function active(Account $account): bool
    {
        return (self::of($account)['state'] ?? null) === self::ACTIVE;
    }

    /**
     * Why this service cannot be put on a Stars subscription, or null when it can.
     *
     * Asked for the button, again when the link is made, and again at pre-checkout, because each of
     * those is a different moment and a shop can change any of this in between.
     */
    public static function refusal(Tenant $tenant, Account $account): ?string
    {
        if (! Stars::configured($tenant) || ! $tenant->switch('payment_stars', true)) {
            return 'پرداخت با استارز در این فروشگاه فعال نیست.';
        }
        if (($why = self::renewalRefusal($tenant, $account)) !== null) {
            return $why;
        }
        if (self::quote($tenant, $account) === null) {
            return 'قیمت این سرویس با استارز قابل پرداخت ماهانه نیست.';
        }

        return null;
    }

    /**
     * Can a charge that has ALREADY happened still renew this service? Asked of every monthly
     * charge. Narrower than refusal(): a shop that stops offering Stars for new sales, or changes its
     * rate past the cap, has not withdrawn the subscriptions its customers already hold — only a
     * service that can no longer be renewed sends the Stars back.
     */
    public static function renewalRefusal(Tenant $tenant, Account $account): ?string
    {
        if ($tenant->type === 'reseller') {
            return 'این امکان در این ربات فعال نیست.';
        }
        if (! $tenant->switch('renew', true)) {
            return 'فروشگاه در حال حاضر امکان تمدید ندارد.';
        }
        if (! in_array($account->status, ['active', 'limited'], true) || $account->panel_id === null || $account->hasVanished()) {
            return 'این سرویس قابل تمدید نیست.';
        }
        if ($account->panel && ! $account->panel->renewable()) {
            return 'سرور این سرویس در حال حاضر تمدید نمی‌شود.';
        }
        if (($mismatch = FixedTerms::renewalRefusal($account)) !== null) {
            return $mismatch;
        }

        $plan = self::plan($account);
        if (! $plan || $plan->is_manual || $plan->isMetered() || ! $plan->hasExpiry() || (int) $plan->duration_days !== self::PLAN_DAYS) {
            return 'تمدید ماهانه با استارز فقط برای پلن‌های ۳۰ روزه است.';
        }

        return null;
    }

    public static function offered(Tenant $tenant, Account $account): bool
    {
        return ! self::active($account) && self::refusal($tenant, $account) === null;
    }

    /**
     * The monthly price: the renewal price the wallet path would charge, in Stars.
     *
     * @return array{toman:int, stars:int}|null
     */
    public static function quote(Tenant $tenant, Account $account): ?array
    {
        $plan = self::plan($account);
        $user = $account->botUser;
        if (! $plan || ! $user instanceof BotUser) {
            return null;
        }

        $locationId = $account->order?->meta['location_id'] ?? null;
        $location = $locationId ? Location::find($locationId) : null;
        $toman = (int) app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);
        $stars = Stars::forToman($tenant, $toman);

        return ($stars !== null && $stars <= self::MAX_STARS) ? ['toman' => $toman, 'stars' => $stars] : null;
    }

    public static function plan(Account $account): ?Plan
    {
        $plan = $account->currentPlan();

        return $plan instanceof Plan ? $plan : null;
    }

    /**
     * «⭐ اشتراک ماهانه: فعال · ۳۰۰ ⭐ هر ۳۰ روز · پرداخت بعدی ۲۵ مهر» — or nothing.
     */
    public static function line(Account $account): string
    {
        $sub = self::of($account);
        if ($sub === null) {
            return '';
        }

        $until = isset($sub['until']) ? Jalali::date(Carbon::parse($sub['until'])) : null;

        return match ($sub['state'] ?? null) {
            self::ACTIVE => "\n⭐ اشتراک ماهانه استارز: فعال · ".Stars::label((int) ($sub['stars'] ?? 0)).' هر ۳۰ روز'
                .($until ? ' · پرداخت بعدی '.$until : ''),
            self::FAILED => "\n⚠️ اشتراک ماهانه استارز: پرداخت آخر ناموفق بود؛ موجودی استارز تلگرام را شارژ کنید.",
            self::CANCELED => "\n⭐ اشتراک ماهانه استارز: لغو شده".($until ? ' — تا '.$until.' پرداخت‌شده است' : ''),
            default => '',
        };
    }
}
