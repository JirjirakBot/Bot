<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelType;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * «🔀 قوانین انتقال» — which server a service may move onto from which, and at what coefficient.
 *
 * ── Why per PANEL and not per location ──────────────────────────────────────────────────────
 *
 * The move a customer makes is between servers: MigrationTargets collapses a fan-out panel to one
 * button and names every button after its panel, the per-user licence that «انتقال به این سرور» was
 * built for counts users per panel, and the worth a seller has in mind is the box's. A location-level
 * rule would ask the seller to repeat one decision for every inbound a sync happens to create. Moves
 * between two inbounds of the SAME panel are not governed by rules at all (a rule A→A is never
 * written): they are a sideways change on one box.
 *
 * ── Precedence ──────────────────────────────────────────────────────────────────────────────
 *
 * A rule for the exact pair (from, to) is the most specific thing the seller has said, so when one
 * exists it decides — allow or deny — whatever the two panel-wide flags say. With no rule, today's
 * behaviour is untouched: «انتقال به این سرور» on the destination and «خروج از این سرور» on the origin
 * (the latter only for leaving the server). One-way is two rows: A→B allowed, B→A denied.
 *
 * ── Coefficients, and how they meet the shop's location-change mode ─────────────────────────
 *
 * `volume_ratio` scales the REMAINING volume, `time_ratio` the REMAINING time (now → expiry), each in
 * [MIN, MAX], so a route may shrink (<1) or grow (>1). A route that carries at least one coefficient
 * is PRICED BY IT: the seller has said what the move is worth on this route, so the shop-wide mode
 * (LocationChange: CHARGE bills the price gap, HIDE hides a dearer node, SHRINK scales volume by
 * price) stands aside for it — no gap is billed, the node is not hidden, and the automatic price ratio
 * is not applied (an unset axis stays at ×1). The flat «هزینهٔ تغییر لوکیشن» fee still applies; it is
 * the price of a move, not of the destination. A rule that merely ALLOWS (no coefficient) is a
 * permission only, and the shop mode prices it exactly as before.
 */
final class TransferRules
{
    public const MIN = 0.1;

    public const MAX = 10.0;

    /**
     * The routes leaving `$fromPanelId` in `$source`'s catalogue, keyed by destination panel id.
     *
     * `$source` is the catalogue owner (OfferCode::source) — a reseller sub-bot moves its customers
     * between its parent's panels under its parent's rules.
     *
     * @return Collection<int, PanelTransferRule>
     */
    public static function from(Tenant $source, int $fromPanelId): Collection
    {
        if ($fromPanelId <= 0) {
            return collect();
        }

        return PanelTransferRule::where('tenant_id', $source->id)
            ->where('from_panel_id', $fromPanelId)
            ->get()
            // A BASE collection: Eloquent's own except()/only() read model keys, not these keys.
            ->toBase()
            ->keyBy(fn (PanelTransferRule $r) => (int) $r->to_panel_id);
    }

    /**
     * May a service on `$from` move onto `$to`? The in-memory form of the query clause in
     * ServiceTargets, and the one place the precedence above is written down as code.
     */
    public static function allows(?Panel $from, Panel $to, ?PanelTransferRule $rule): bool
    {
        // Whatever a route says: a fixed-plan panel (IBSng) takes its volume and length from the group, so a move
        // onto it would hand the customer a fresh plan instead of the remainder they are moving.
        if (PanelType::fixedPlan((string) $to->type)) {
            return false;
        }
        if ($rule !== null && $from !== null && (int) $from->id !== (int) $to->id) {
            return (bool) $rule->allowed;
        }

        $leaving = $from !== null && (int) $from->id !== (int) $to->id;

        return $to->allowsMoveIn() && (! $leaving || $from->allowsMoveOut());
    }

    /**
     * A coefficient the admin typed — «0.8», «۰٫۸», «1,5» — or null when it is not a number in range.
     */
    public static function parseRatio(string $text): ?float
    {
        // The one decimal reader (Num::decimalOrNull), so «1,000» is refused here as it is everywhere
        // else instead of being read as the point — one — and «۰٫۸», «0,8» and «0.8» all mean 0.8.
        $number = Num::decimalOrNull(trim(strtr($text, ['×' => '', 'x' => '', 'X' => ''])));
        if ($number === null) {
            return null;
        }

        $ratio = round($number, 3);

        return ($ratio >= self::MIN && $ratio <= self::MAX) ? $ratio : null;
    }

    /** A stored coefficient clamped into range; null stays null (no coefficient on that axis). */
    public static function clamp(?float $ratio): ?float
    {
        if ($ratio === null || $ratio <= 0) {
            return null;
        }

        return round(min(self::MAX, max(self::MIN, $ratio)), 3);
    }

    /**
     * Remaining volume after the coefficient — up or down. Unlimited (null / 0) stays unlimited; a
     * floor keeps a shrunk cap from reading as «no limit» on the panel.
     */
    public static function scaleVolume(?float $gb, ?float $ratio): ?float
    {
        if ($gb === null || $gb <= 0 || $ratio === null || $ratio <= 0 || abs($ratio - 1.0) < 0.0001) {
            return $gb;
        }

        return max(0.001, round($gb * $ratio, 3));
    }

    /**
     * The expiry after the coefficient is applied to the time LEFT (now → expiry). No expiry, an
     * expired service, or no coefficient: unchanged.
     */
    public static function scaleExpiry(?CarbonInterface $expiresAt, ?float $ratio, ?CarbonInterface $now = null): ?CarbonInterface
    {
        if ($expiresAt === null || $ratio === null || $ratio <= 0 || abs($ratio - 1.0) < 0.0001) {
            return $expiresAt;
        }

        $now ??= now();
        $left = $now->diffInSeconds($expiresAt, false);
        if ($left <= 0) {
            return $expiresAt;
        }

        return $now->copy()->addSeconds((int) round($left * $ratio));
    }

    /**
     * The hold of a service that has not started yet («شروع پس از اولین استفاده»), after the time
     * coefficient: it has no expiry to scale, but its whole length is still «time left». Whole days,
     * rounded UP (every panel holds in days), and never below one.
     */
    public static function scaleHoldDays(?int $days, ?float $ratio): ?int
    {
        if ($days === null || $days <= 0 || $ratio === null || $ratio <= 0 || abs($ratio - 1.0) < 0.0001) {
            return $days;
        }

        return max(1, (int) ceil(round($days * $ratio, 6)));
    }

    /**
     * The days a not-yet-started service is still holding, or null when it is not held: its own
     * `hold_days`, else its plan's length rounded up to a day (a panel that reports no duration).
     */
    public static function heldDays(Account $account, ?Plan $plan = null): ?int
    {
        if (! $account->starts_on_first_use || $account->expires_at !== null) {
            return null;
        }

        $days = (int) ($account->hold_days ?? 0);
        if ($days <= 0 && $plan !== null && $plan->hasExpiry()) {
            $days = (int) ceil($plan->durationHours() / 24);
        }

        return $days > 0 ? $days : null;
    }

    /**
     * Would a route with these coefficients change what this service has left? Only then is the
     * customer shown «before → after» and asked to confirm.
     */
    public static function changes(?float $remainingGb, float $volumeRatio, ?CarbonInterface $expiresAt, ?int $holdDays, float $timeRatio): bool
    {
        return self::scaleVolume($remainingGb, $volumeRatio) !== $remainingGb
            || self::scaleExpiry($expiresAt, $timeRatio) != $expiresAt
            || ($expiresAt === null && self::scaleHoldDays($holdDays, $timeRatio) !== $holdDays);
    }

    /** «×۰٫۸» for a coefficient, or the words for none. */
    public static function label(?float $ratio): string
    {
        if ($ratio === null) {
            return 'بدون ضریب';
        }

        return '×'.str_replace('.', '٫', Num::persian(rtrim(rtrim(number_format($ratio, 3, '.', ''), '0'), '.')));
    }

    /** Time left until `$expiresAt`, as the customer reads it: «۲۰ روز», «۵ ساعت», «نامحدود». */
    public static function timeLeft(?CarbonInterface $expiresAt, ?CarbonInterface $now = null): string
    {
        if ($expiresAt === null) {
            return 'نامحدود';
        }

        $seconds = max(0, ($now ?? now())->diffInSeconds($expiresAt, false));
        $days = intdiv((int) $seconds, 86400);
        $hours = intdiv((int) $seconds % 86400, 3600);

        if ($days === 0 && $hours === 0) {
            return 'کمتر از یک ساعت';
        }

        // Whole days once there are any: «۲۰ روز و ۳ ساعت» is precision nobody asked for on a preview.
        return $days > 0 ? Num::persian((string) $days).' روز' : Num::persian((string) $hours).' ساعت';
    }

    /**
     * The «before → after» lines a customer is shown before confirming a move, and on the invoice.
     *
     * @return list<string>
     */
    public static function previewLines(?float $remainingGb, ?float $volumeRatio, ?CarbonInterface $expiresAt, ?float $timeRatio, ?int $holdDays = null, ?float $capGb = null): array
    {
        $lines = [];

        if ($capGb !== null) {
            // An unlimited service landing under a capped plan (MigrationTargets `cap_gb`): it arrives
            // with that plan's volume, the route's or the price ratio applied.
            $lines[] = '📊 حجم: نامحدود ← '.Num::persian(Ui::gb((float) self::scaleVolume($capGb, $volumeRatio))).' گیگ';
        } elseif ($remainingGb === null) {
            $lines[] = '📊 حجم باقی‌مانده: نامحدود';
        } else {
            $after = self::scaleVolume($remainingGb, $volumeRatio);
            $lines[] = '📊 حجم باقی‌مانده: '.Num::persian(Ui::gb($remainingGb)).' گیگ'
                .(abs(($after ?? 0) - $remainingGb) > 0.0005 ? ' ← '.Num::persian(Ui::gb((float) $after)).' گیگ' : ' (بدون تغییر)');
        }

        // Not started yet: there is no expiry, only the length the clock will run once it does —
        // «نامحدود» here would tell the customer the opposite of what they bought.
        if ($expiresAt === null && $holdDays !== null && $holdDays > 0) {
            $after = self::scaleHoldDays($holdDays, $timeRatio);
            $lines[] = '📅 زمان (از اولین اتصال): '.Num::persian((string) $holdDays).' روز'
                .($after !== $holdDays ? ' ← '.Num::persian((string) $after).' روز' : ' (بدون تغییر)');

            return $lines;
        }

        $now = now();
        $newExpiry = self::scaleExpiry($expiresAt, $timeRatio, $now);
        $before = self::timeLeft($expiresAt, $now);
        $after = self::timeLeft($newExpiry, $now);
        $lines[] = '📅 زمان باقی‌مانده: '.$before.($before !== $after ? ' ← '.$after : ' (بدون تغییر)');

        return $lines;
    }
}
