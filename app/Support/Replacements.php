<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\ManualConfig;
use App\Models\ReplacementRequest;
use App\Models\Tenant;

/**
 * When a pre-made config may be swapped, and for what.
 *
 * One place, because three screens ask: the customer's service card (does the button appear), the
 * step that files the request (is it still allowed by the time they finish typing), and the seller's
 * approval (is there anything to swap it FOR). A rule spelled out at three call sites is a rule that
 * will differ at one of them — which here would mean a button that files a request the queue then
 * refuses, with the customer told twice and helped neither time.
 */
final class Replacements
{
    /** The product's own warranty, in days. 0 — the default — is «not offered». */
    public static function windowDays(Account $account): int
    {
        return max(0, (int) ($account->order?->plan?->warranty_days ?? 0));
    }

    /**
     * Is this service one this feature can even act on?
     *
     * Pool-sold only, and the word is load-bearing twice over.
     *
     * A panel-backed service has «🔄 تعویض لینک», which rotates the credential on the server in one
     * tap and needs nobody's approval — offering a replacement REQUEST beside it would be a slower
     * way to do something the customer can already do themselves.
     *
     * And a product a PERSON fulfils has no pool to swap from. approve() claims a spare item; with
     * no pool there is never a spare, so the customer could file a request the seller could only
     * ever reject. A shop with an empty pool is in the same position temporarily and can fix it by
     * stocking; a hand-fulfilled product can never be fixed, which is the difference between a queue
     * and a dead end. Hand-delivered warranties need the seller to type a new payload, which is a
     * flow that does not exist yet — so the promise is not offered rather than offered and broken.
     */
    public static function applies(Account $account): bool
    {
        return $account->panel_id === null
            && (bool) ($account->meta['manual'] ?? false)
            && $account->order?->plan?->is_manual;
    }

    /** The request already on this service, whatever its state. */
    public static function existing(Account $account): ?ReplacementRequest
    {
        return ReplacementRequest::where('account_id', $account->id)->latest('id')->first();
    }

    /**
     * Why this customer cannot ask right now, or null when they can.
     *
     * Phrased as the reason rather than a boolean because every caller shows it: a button that
     * quietly disappears teaches a customer that the shop is broken, and «چرا نمی‌توانم؟» is the
     * ticket that follows.
     */
    public static function refusal(Tenant $tenant, Account $account): ?string
    {
        if (! self::applies($account)) {
            return 'این سرویس روی سرور ساخته شده؛ برای تعویض لینک از «🔄 تعویض لینک» استفاده کنید.';
        }

        $days = self::windowDays($account);
        if ($days <= 0) {
            return 'این محصول گارانتی تعویض ندارد.';
        }

        $existing = self::existing($account);
        if ($existing?->isPending()) {
            return 'درخواست تعویض شما ثبت شده و در انتظار بررسی است.';
        }

        $boughtAt = $account->created_at;
        if ($boughtAt && $boughtAt->addDays($days)->isPast()) {
            return 'مهلت گارانتی این سرویس ('.Num::persian((string) $days).' روز) به پایان رسیده است.';
        }

        return null;
    }

    /**
     * File the request against the item the customer holds now — the one approve() will retire.
     * The caller has already asked refusal().
     */
    public static function file(Account $account, BotUser $user, string $reason): ReplacementRequest
    {
        return ReplacementRequest::create([
            'tenant_id' => $account->tenant_id,
            'bot_user_id' => $user->id,
            'account_id' => $account->id,
            'manual_config_id' => ManualConfig::where('order_id', $account->order_id)->whereNull('replaced_at')->value('id'),
            'status' => 'pending',
            'reason' => $reason,
        ]);
    }

    public static function allowed(Tenant $tenant, Account $account): bool
    {
        return self::refusal($tenant, $account) === null;
    }

    /**
     * A replacement item for this service, or null when the pool has nothing suitable.
     *
     * «Suitable» is stricter than «sellable»: the item has to cover the time the customer already
     * paid for. Handing them a config that dies before their service does would turn one warranty
     * claim into two, and the second one arrives with «باز هم خراب شد» — which reads as the shop
     * having sold the same fault twice.
     *
     * Preference order is the same one the pool sells in — soonest-expiring first among the items
     * that qualify — so a warranty claim spends the stock that was going to lapse anyway. A service
     * with NO expiry is the one exception: nothing dated can cover «forever», so only undated stock
     * qualifies, and the soonest-first ordering would otherwise have picked exactly the wrong item.
     */
    public static function replacementFor(Account $account): ?ManualConfig
    {
        $planId = $account->order?->plan_id;
        if (! $planId) {
            return null;
        }

        return ManualConfig::where('plan_id', $planId)
            ->sellable()
            ->when(
                $account->expires_at,
                fn ($q) => $q->where(fn ($q) => $q
                    ->whereNull('expires_on')
                    ->orWhere('expires_on', '>=', $account->expires_at->toDateString())),
                fn ($q) => $q->whereNull('expires_on'),
            )
            ->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_on')
            ->orderBy('id')
            ->first();
    }
}
