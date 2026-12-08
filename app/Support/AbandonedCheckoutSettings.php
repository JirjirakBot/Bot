<?php

namespace App\Support;

use App\Models\Tenant;

final class AbandonedCheckoutSettings
{
    /**
     * Escalating incentives, keyed by which reminder carries them.
     *
     * A buyer who reached the invoice and stopped is the warmest audience in the shop — they have
     * already picked a plan. Until now they got the same plain nudge up to three times and no
     * reason to change their mind. Win-back already escalates a discount as a lapsed customer
     * drifts away; this is the same idea aimed at the moment before the first sale.
     *
     * Reminder 1 stays clean on purpose: most abandoned carts are interruptions, not price
     * objections, and discounting the first nudge trains buyers to wait for one.
     *
     * @var list<array{reminder:int,percent:int}>
     */
    public const DEFAULT_STAGES = [
        ['reminder' => 2, 'percent' => 10],
        ['reminder' => 3, 'percent' => 15],
    ];

    /**
     * @return array{enabled:bool, delay_minutes:int, max_reminders:int, message:string,
     *               stages:list<array{reminder:int,percent:int}>, code_ttl_days:int}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['abandoned_checkout'] ?? [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'delay_minutes' => max(15, min(10080, (int) ($raw['delay_minutes'] ?? 60))),
            'max_reminders' => max(1, min(3, (int) ($raw['max_reminders'] ?? 1))),
            'message' => trim((string) ($raw['message'] ?? 'خرید شما هنوز تکمیل نشده است. اگر مایل هستید می‌توانید پرداخت را ادامه دهید.')),
            // Empty by default: an existing shop keeps its current plain-reminder behaviour until
            // the seller deliberately adds a stage.
            'stages' => self::normalizeStages($raw['stages'] ?? []),
            'code_ttl_days' => max(1, min(30, (int) ($raw['code_ttl_days'] ?? 2))),
        ];
    }

    /**
     * The policy as it applies to a tenant's CUSTOMERS, inherited from the parent seller.
     *
     * Only a seller can configure abandoned-checkout recovery — the admin screens are guardOwner-gated, so a
     * reseller running their own white-label bot is bounced out of them and their sub-tenant's
     * branding never carries these keys. Reading forTenant() on that sub-tenant therefore returns
     * the disabled defaults, and every reseller's customers silently fell out of the feature.
     *
     * Same shape as the bug already fixed in EmergencyConfig::policyFor(); runtime callers (the
     * crons and the customer-facing handlers) must use this, while the admin screens keep using
     * forTenant() because they are editing the owner's own tenant.
     */
    public static function policyFor(Tenant $tenant): array
    {
        return self::forTenant(OfferCode::source($tenant));
    }

    public static function save(Tenant $tenant, array $settings): void
    {
        $merged = array_merge(self::forTenant($tenant), $settings);
        $merged['stages'] = self::normalizeStages($merged['stages']);
        $branding = $tenant->branding ?? [];
        $branding['abandoned_checkout'] = $merged;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** Sort by reminder number, clamp to 1..3 reminders and 1..100 percent, dedupe by reminder. */
    public static function normalizeStages(array $stages): array
    {
        $clean = [];
        foreach ($stages as $stage) {
            $reminder = max(1, min(3, (int) ($stage['reminder'] ?? 0)));
            $percent = max(1, min(100, (int) ($stage['percent'] ?? 0)));
            $clean[$reminder] = ['reminder' => $reminder, 'percent' => $percent];
        }
        ksort($clean);

        return array_values($clean);
    }

    /**
     * The discount percent to attach to reminder number $n, or null for a plain reminder.
     *
     * The stage the seller wrote for that reminder — and, past it, the last one they wrote, so a
     * single «یادآوری ۲ → ۱۰٪» still covers reminder 3.
     *
     * It used to take the highest PERCENT at or below $n, on the reasoning that raising
     * `max_reminders` should never downgrade an offer a buyer had already been shown. That reasoning
     * quietly overruled the screen: the settings list reads «یادآوری N → P٪», one row per reminder,
     * and a shop that had 20٪ on an earlier reminder sent 20٪ for every later one no matter what the
     * row said. Reported as «کد تخفیف ۱۰ درصد تنظیم شده بود … ولی کد ۲۰ درصد براش ارسال شد» — with a
     * plan that then went out at 96 000 instead of 120 000.
     *
     * A seller who wants the offer to climb writes climbing stages, which is what DEFAULT_STAGES
     * does. A seller who writes a smaller one meant it.
     */
    public static function percentForReminder(array $settings, int $n): ?int
    {
        $percent = null;
        foreach ($settings['stages'] ?? [] as $stage) {
            // normalizeStages() sorts by reminder, so the last match is the closest one at or below.
            if ((int) $stage['reminder'] <= $n) {
                $percent = (int) $stage['percent'];
            }
        }

        return $percent;
    }
}
