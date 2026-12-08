<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\ReferralAlert;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🚨 هشدار دعوت مشکوک» — tells the seller when a referral link behaves like a farm.
 *
 * ── What is suspicious ──────────────────────────────────────────────────────────────────────
 *
 *  burst — many new members joined through one referrer's link within minutes. People invite a few
 *          friends over days; a script or a group of throwaway accounts arrives all at once.
 *  idle  — many members joined through one link over weeks and not one of them ever paid. A real
 *          circle converts sometimes; accounts made only to collect a join gift or a milestone never do.
 *
 * ── Alert, never act ────────────────────────────────────────────────────────────────────────
 *
 * Nothing here withholds, reverses or delays a reward, and nothing blocks anybody: the shop's referral
 * rules are its commercial terms, and a false positive that froze an honest referrer's rewards would
 * cost the shop its best promoter. The seller is told, with the referrer's file one tap away, and
 * decides — block, reverse by hand, or mark it reviewed.
 *
 * ── Once per episode ────────────────────────────────────────────────────────────────────────
 *
 * An open alert for the same referrer and kind absorbs further joins (its count is raised, nobody is
 * messaged again). After the seller marks it reviewed, the same referrer is reported again only when
 * the count climbs a whole threshold past what was reviewed — so «I looked, it is a real group» is
 * not answered with the same alert on the next join.
 *
 * Checked when a referral is attached (the /start link), and never allowed to break that /start.
 */
final class ReferralAlerts
{
    public const KEY = 'referral_alerts';

    public const SWITCH = 'notify_referral_abuse';

    /** @var array{enabled:bool, burst_count:int, burst_minutes:int, idle_count:int, idle_days:int} */
    public const DEFAULTS = [
        'enabled' => true,
        'burst_count' => 10,
        'burst_minutes' => 60,
        'idle_count' => 15,
        'idle_days' => 30,
    ];

    /** field => [min, max] */
    public const BOUNDS = [
        'burst_count' => [3, 1000],
        'burst_minutes' => [5, 1440],
        'idle_count' => [5, 5000],
        'idle_days' => [1, 365],
    ];

    /** @return array{enabled:bool, burst_count:int, burst_minutes:int, idle_count:int, idle_days:int} */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding[self::KEY] ?? [];
        $raw = is_array($raw) ? $raw : [];
        $out = ['enabled' => (bool) ($raw['enabled'] ?? self::DEFAULTS['enabled'])];
        foreach (self::BOUNDS as $field => [$min, $max]) {
            $out[$field] = max($min, min($max, (int) ($raw[$field] ?? self::DEFAULTS[$field])));
        }

        return $out;
    }

    /** @param array<string, mixed> $changes */
    public static function save(Tenant $tenant, array $changes): void
    {
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = array_merge(self::forTenant($tenant), $changes);
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * Look at this referrer's link after a new member was attached to it. Returns the alerts raised
     * (empty almost always). Never throws.
     *
     * @return list<ReferralAlert>
     */
    public static function check(Tenant $tenant, BotUser $referrer): array
    {
        try {
            $policy = self::forTenant($tenant);
            if (! $policy['enabled']) {
                return [];
            }

            $raised = [];
            $referred = fn () => BotUser::where('tenant_id', $tenant->id)->where('referrer_id', $referrer->id);

            $burst = $referred()->where('created_at', '>=', now()->subMinutes($policy['burst_minutes']))->count();
            if ($burst >= $policy['burst_count'] && ($a = self::raise($tenant, $referrer, 'burst', $burst, $policy['burst_minutes'], $policy['burst_count']))) {
                $raised[] = $a;
            }

            $recent = $referred()->where('created_at', '>=', now()->subDays($policy['idle_days']))->pluck('id');
            if ($recent->count() >= $policy['idle_count']) {
                // «Paid» is a sale: amount > 0, not a wallet top-up — the same rule every report uses.
                $buyers = Order::where('tenant_id', $tenant->id)->whereIn('bot_user_id', $recent)
                    ->whereIn('status', [...Order::PAID_STATES, 'refunded'])->where('amount', '>', 0)->notWalletTopUp()
                    ->exists();
                if (! $buyers && ($a = self::raise($tenant, $referrer, 'idle', $recent->count(), $policy['idle_days'], $policy['idle_count']))) {
                    $raised[] = $a;
                }
            }

            return $raised;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** A new alert, or null when an open one absorbs it or a reviewed one still covers this count. */
    private static function raise(Tenant $tenant, BotUser $referrer, string $kind, int $count, int $window, int $threshold): ?ReferralAlert
    {
        // Two joins at the same moment would both read «no open alert» and both insert, and the admin
        // would be told twice about one group. The check and the insert run under one short lock per
        // referrer and kind; the second caller then finds the first one's open alert and absorbs into it.
        $lock = Cache::lock("referral-alert:{$tenant->id}:{$referrer->id}:{$kind}", 15);
        if (! $lock->get()) {
            // Another join is raising this very alert right now and will count this member too (the
            // counts it reads are of the table, which already holds this one). Nothing left to add.
            return null;
        }

        try {
            return self::raiseLocked($tenant, $referrer, $kind, $count, $window, $threshold);
        } finally {
            $lock->release();
        }
    }

    private static function raiseLocked(Tenant $tenant, BotUser $referrer, string $kind, int $count, int $window, int $threshold): ?ReferralAlert
    {
        $open = ReferralAlert::where('tenant_id', $tenant->id)->where('referrer_id', $referrer->id)
            ->where('kind', $kind)->where('status', ReferralAlert::OPEN)->latest('id')->first();
        if ($open) {
            if ($count > $open->count) {
                $open->update(['count' => $count]);
            }

            return null;
        }

        $reviewed = ReferralAlert::where('tenant_id', $tenant->id)->where('referrer_id', $referrer->id)
            ->where('kind', $kind)->where('status', ReferralAlert::REVIEWED)->latest('id')->first();
        if ($reviewed && $kind === 'idle' && $count < $reviewed->count + $threshold) {
            return null;
        }
        // A burst is a moment: one reviewed this hour still covers the same moment.
        if ($reviewed && $kind === 'burst' && $reviewed->reviewed_at?->gt(now()->subMinutes($window))) {
            return null;
        }

        $alert = ReferralAlert::create([
            'tenant_id' => $tenant->id, 'referrer_id' => $referrer->id, 'kind' => $kind,
            'count' => $count, 'window' => $window, 'status' => ReferralAlert::OPEN,
        ]);

        if (Switches::enabled($tenant, self::SWITCH)) {
            AdminNotifier::send($tenant, self::message($alert, $referrer), InlineKeyboardMarkup::make()->addRow(
                NoticeAction::button('👤 پروندهٔ معرف', 'auser:'.$referrer->id),
                NoticeAction::button('🚨 هشدارهای دعوت', 'refalerts'),
            ), scope: 'marketing');
        }

        return $alert;
    }

    public static function describe(ReferralAlert $alert): string
    {
        return $alert->kind === 'burst'
            ? Num::persian((string) $alert->count).' عضو تازه در '.Num::persian((string) $alert->window).' دقیقه از لینک یک نفر'
            : Num::persian((string) $alert->count).' دعوت‌شده در '.Num::persian((string) $alert->window).' روز، بدون حتی یک خرید';
    }

    private static function message(ReferralAlert $alert, BotUser $referrer): string
    {
        return "🚨 دعوت مشکوک\n━━━━━━━━━━━━━━\n"
            .'👤 معرف: '.ShopAnalytics::personLabel($referrer)."\n"
            .'📊 '.self::describe($alert)."\n\n"
            .'این فقط هشدار است: پاداش‌ها طبق قوانین فعلی فروشگاه پرداخت می‌شود و کسی مسدود نشده. '
            .'اگر جعلی است، از پروندهٔ معرف تصمیم بگیرید؛ اگر گروه واقعی است، «بررسی شد» را بزنید.';
    }
}
