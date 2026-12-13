<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Panels\MikroTik\MikroTikAdapter;
use App\Panels\PanelType;

/**
 * Services whose volume and LENGTH come from a plan prepared on the panel, not from the order.
 *
 *  · IBSng — always (PanelType::FIXED_PLAN): the group decides.
 *  · MikroTik on one of the seller's own User Manager profiles (a location whose ref is not «usermanager»): the
 *    router enforces that profile's validity, and a renewal re-assigns the profile — one FULL profile period.
 *
 * On both, a PARTIAL change of time (a grace period, «+N days», extra days, a custom length) cannot be made to
 * match what the router enforces: it would either grant a whole extra period or nothing. Those are refused or
 * not offered. A normal renewal stays possible on a MikroTik profile when the plan's length is that profile's
 * validity (known from the last location sync; the adapter re-checks against the router itself).
 */
final class FixedTerms
{
    /** MikroTik, on a seller's own profile. */
    public static function sellerProfile(Account $account): bool
    {
        return self::profileLocation($account->panel?->type, $account->location);
    }

    private static function profileLocation(?string $panelType, ?Location $location): bool
    {
        if ($panelType !== 'mikrotik') {
            return false;
        }
        $ref = trim((string) ($location?->external_ref ?? ''));

        return $ref !== '' && $ref !== MikroTikAdapter::OWN;
    }

    /**
     * Is this location a plan prepared on the panel (an IBSng group, a MikroTik seller profile)? Such a location
     * takes no custom-length / custom-volume build and no days on top of the plan.
     */
    public static function forLocation(?Location $location): bool
    {
        $type = (string) ($location?->panel?->type ?? '');

        return PanelType::fixedPlan($type) || self::profileLocation($type, $location);
    }

    /**
     * Can this order carry free days (a promotion, a referral gift, a bump)? Not when what it builds or renews
     * takes its length from the panel's plan: the renewal stays one whole period.
     */
    public static function bonusDaysBlocked(Order $order): bool
    {
        $accountId = (int) ($order->meta['account_id'] ?? 0);
        if ($accountId > 0) {
            $account = Account::with(['panel', 'location'])->find($accountId);

            return $account !== null && self::partialTimeBlocked($account);
        }
        $locationId = (int) ($order->meta['location_id'] ?? 0);

        return $locationId > 0 && self::forLocation(Location::with('panel')->find($locationId));
    }

    public const NO_BONUS_DAYS = 'ℹ️ روزهای هدیه روی این سرویس اعمال نمی‌شود.';

    /** May the length of this service be changed by anything other than a full renewal? */
    public static function partialTimeBlocked(Account $account): bool
    {
        return PanelType::fixedPlan((string) ($account->panel?->type ?? '')) || self::sellerProfile($account);
    }

    public const NO_PARTIAL_TIME = 'مدت این سرویس را پلن/پروفایل خودِ پنل تعیین می‌کند؛ افزودن یا کم‌کردن چند روز ممکن نیست. فقط تمدید کامل پلن (هم‌طول پروفایل) انجام می‌شود.';

    public const TIMELESS_ON_DATED = 'این پلن «بدون انقضا» است و تاریخ این سرویس گذشته؛ تمدید با این پلن تاریخ را جلو نمی‌برد و سرویس منقضی می‌ماند. با پشتیبانی تماس بگیرید.';

    public const TIMELESS_ON_TIME_ONLY = 'این پلن «بدون انقضا» است و این سرور در تمدید فقط زمان اضافه می‌کند؛ تمدید با این پلن چیزی به سرویس اضافه نمی‌کند. با پشتیبانی تماس بگیرید.';

    public const NO_AUTO_RENEW_TIMELESS = 'این سرویس «بدون انقضا» است و تاریخی ندارد که تمدید خودکار سرِ آن انجام شود؛ هر وقت حجمش تمام شد، از «تمدید» دستی استفاده کنید.';

    /**
     * Whether this service runs on a plan with no expiry, so the auto-renew cron — which takes only
     * services with a date that is near or a lapse while limited — never picks it up. Switching auto-renew
     * on there would be a promise nobody keeps. A dated plan whose clock starts at first use is not
     * timeless: its date arrives with the first connection.
     */
    public static function neverAutoRenews(Account $account): bool
    {
        $plan = $account->currentPlan();

        return $plan !== null && ! $plan->hasExpiry();
    }

    /**
     * Why a renewal on `$plan` cannot be sold on this service, or null.
     *
     * Three cases say: a seller's MikroTik profile whose length the plan does not match, and two
     * around a plan with no expiry, which renews volume and never a date (see
     * ProvisioningService::renewLocked). On a «فقط زمان» panel such a renewal applies nothing at all;
     * and where the renewal is meant to move the date, a service whose date has already passed would
     * be charged and stay expired — which happens when the seller edits a dated plan to «♾ بدون انقضا»
     * under services already sold on it. With its date still ahead, or on a «فقط حجم» panel that never
     * moves a date, the volume renewal is real and goes ahead.
     */
    public static function renewalRefusal(Account $account, ?Plan $plan = null): ?string
    {
        $plan ??= $account->currentPlan();
        if ($plan !== null && ! $plan->hasExpiry()) {
            $mode = RenewMode::forAccount($account);
            if (! RenewMode::resetsVolume($mode) && ! RenewMode::addsVolume($mode)) {
                return self::TIMELESS_ON_TIME_ONLY;
            }
            if (RenewMode::movesExpiry($mode) && $account->expires_at !== null && ! $account->expires_at->isFuture()) {
                return self::TIMELESS_ON_DATED;
            }
        }
        if (! self::sellerProfile($account)) {
            return null;
        }
        $validity = self::validity($account->location);
        if ($plan === null || $validity === null || ! $plan->hasExpiry()) {
            return null; // not known here: the adapter checks against the router before anything is written
        }
        if (abs((int) $plan->duration_days * 86400 - $validity) > 86400) {
            return 'طول این پلن با مدت پروفایل روی سرور یکی نیست؛ تمدید آن ممکن نیست. یک سرویس جدید تهیه کنید یا با پشتیبانی تماس بگیرید.';
        }

        return null;
    }

    /**
     * One line for the admin picking this server for free tests: on a group/profile the test gets the WHOLE plan.
     *
     * @param  iterable<Location>|null  $locations  the locations a test could land on; null = the panel's own
     */
    public static function trialHint(Panel $panel, ?iterable $locations = null): ?string
    {
        $fixed = PanelType::fixedPlan((string) $panel->type);
        if (! $fixed && $panel->type === 'mikrotik') {
            foreach ($locations ?? $panel->locations as $l) {
                if (trim((string) $l->external_ref) !== '' && trim((string) $l->external_ref) !== MikroTikAdapter::OWN) {
                    $fixed = true;

                    break;
                }
            }
        }

        return $fixed
            ? '⚠️ تست روی '.($panel->type === 'ibsng' ? 'گروه' : 'پروفایل').' پنل '.PanelType::label((string) $panel->type)
                .' حجم و مدت کامل همان پلن را می‌دهد، نه سهمیهٔ تست؛ برای تست یک '.($panel->type === 'ibsng' ? 'گروه' : 'پروفایل').' اختصاصی کوچک بسازید و فقط همان را لوکیشن تست کنید.'
            : null;
    }

    /** The profile's validity in seconds, as the last sync read it; null when unknown or unlimited. */
    public static function validity(?Location $location): ?int
    {
        $v = $location?->protocol_defaults['validity_seconds'] ?? null;

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }
}
