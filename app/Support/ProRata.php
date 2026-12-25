<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Order;
use App\Models\Plan;

/**
 * How much of a service is still unused — the arithmetic behind «بازگشت مبلغ به‌اندازهٔ مصرف‌نشده».
 *
 * ── Why an operator needs this at all ───────────────────────────────────────────────────────
 *
 * «طرف اومده یه سرویس خریده ده هزار تومن، ده گیگ، بعد پنج گیگش رو استفاده کرده. وقتی روی دکمهٔ
 * بازگشت بزنیم، از مصرفیش کم کنه و خودکار مبلغش رو به کیف پولش اضافه کنه.» Refunding the whole price
 * of a half-consumed service gives away the traffic AND the money; refusing to refund at all sends
 * the customer to a ticket. Every shop already does this by hand, with a calculator, and gets it
 * wrong in whichever direction they were feeling that day.
 *
 * ── Two dimensions, and the SMALLER remainder wins ──────────────────────────────────────────
 *
 * A service is used up by traffic or by time, whichever runs out first, so what is left is the
 * smaller of the two remainders. Reading only traffic — which is what the request describes, because
 * that is the case in front of them — would refund almost the whole price of a service that has one
 * day left and untouched gigabytes. That is not a rounding difference: a monthly service refunded on
 * its last day would cost the shop a month's revenue for a month it had already delivered.
 *
 * ── An unmeasurable dimension does not constrain, and nothing measurable is stated honestly ─
 *
 * Unlimited traffic means the traffic remainder is unknown, not zero — same for a service that has
 * no expiry yet because it starts on first use. Those simply do not vote. When NEITHER dimension can
 * be measured, this says so ({@see measured}) rather than returning a confident 100%, and the caller
 * offers a full refund labelled as one.
 *
 * ── Rounding down, always ───────────────────────────────────────────────────────────────────
 *
 * The refund is floored. A rounding rule has to lean somewhere, and one that leans towards the shop
 * by at most a Toman is the one nobody will ever have to argue about.
 */
final class ProRata
{
    private const BYTES_PER_GB = 1073741824;

    /**
     * What is left of this service, and what that is worth against what was paid for it.
     *
     * @return array{fraction:float,refund:int,measured:list<string>,lines:list<string>}
     */
    public static function unused(Account $account, Order $order, bool $adminView = false): array
    {
        $paid = max(0, (int) $order->amount);
        $measured = [];
        $lines = [];
        $remainders = [];

        // Volume and days added to the service since, bought apart or handed out. They are not part of what THIS order
        // sold: 10 GB for 100,000 with 90 GB added read as «a tenth used» once the ten were gone, and gave 90,000 back.
        [$addedGb, $addedDays] = self::added($account, $order);

        $limitGb = (float) ($account->data_limit_gb ?? 0);
        if ($limitGb > $addedGb) {
            $limitGb -= $addedGb;
        }
        if ($limitGb > 0) {
            $usedGb = (float) $account->used_traffic_bytes / self::BYTES_PER_GB;
            $remainders[] = max(0.0, min(1.0, 1 - ($usedGb / $limitGb)));
            $measured[] = 'traffic';
            // A fair-use service is sold as unlimited: the customer reads what they used, never the cap.
            $lines[] = $account->isFairUse() && ! $adminView
                ? Ui::field('📊', 'مصرف', Ui::gb($usedGb).' گیگ')
                : Ui::field('📊', 'مصرف', Ui::gb($usedGb).' گیگ از '.Ui::gb($limitGb).' گیگ');
        } else {
            $lines[] = Ui::field('📊', 'حجم', 'نامحدود — در محاسبه نمی‌آید');
        }

        $periodDays = self::periodDays($account, $order);
        $expiresAt = $account->expires_at;

        if ($periodDays > 0 && $expiresAt !== null) {
            $remainingDays = max(0.0, now()->diffInDays($expiresAt, false) - $addedDays);
            $remainders[] = max(0.0, min(1.0, $remainingDays / $periodDays));
            $measured[] = 'time';
            // A period with hours in it is counted down in hours: «۵ ساعت از ۱۲ ساعت», never
            // «۱ روز از ۱۲ ساعت» — a remainder longer than the whole it is a part of.
            $left = fmod($periodDays, 1.0) != 0.0
                ? Plan::durationPhrase((int) ceil($remainingDays * 24))
                : Num::persian((string) (int) ceil($remainingDays)).' روز';
            $lines[] = Ui::field('📅', 'زمان', ($remainingDays > 0 ? $left : Num::persian('0').' روز').' از '
                .Plan::durationPhrase((int) round($periodDays * 24)).' مانده');
        } elseif ($account->starts_on_first_use && $expiresAt === null) {
            $lines[] = Ui::field('📅', 'زمان', 'هنوز شروع نشده — در محاسبه نمی‌آید');
        } else {
            $lines[] = Ui::field('📅', 'زمان', 'بدون تاریخ انقضا — در محاسبه نمی‌آید');
        }

        if ($addedGb > 0 || $addedDays > 0) {
            $lines[] = Ui::field('➕', 'جدا از این حساب', implode(' و ', array_filter([
                $addedGb > 0 ? Ui::gb($addedGb).' گیگ' : null,
                $addedDays > 0 ? Num::persian((string) $addedDays).' روز' : null,
            ])).' اضافه‌شده به سرویس');
        }

        // No measurement at all: an unlimited, never-expiring service. Nothing has demonstrably been
        // consumed, so the whole price is refundable — and the caller says «کامل» rather than
        // pretending a calculation happened.
        $fraction = $remainders === [] ? 1.0 : min($remainders);

        return [
            'fraction' => $fraction,
            // Floored on the figure rounded to a millionth first: the fraction is binary floating
            // point, so «a tenth left» of 100 000 multiplies out to 9 999.999… and a bare floor()
            // takes a Toman the rule above never meant to take.
            'refund' => (int) floor(round($paid * $fraction, 6)),
            'measured' => $measured,
            'lines' => $lines,
        ];
    }

    /**
     * Gigabytes and days put on the service after this order, by orders of their own.
     *
     * @return array{0: float, 1: int}
     */
    private static function added(Account $account, Order $order): array
    {
        $gb = 0.0;
        $days = 0;
        $later = Order::where('tenant_id', $account->tenant_id)->where('type', 'topup')->where('status', 'active')
            ->where('id', '>', $order->id)->where('meta->account_id', (int) $account->id)->limit(200)->get();
        foreach ($later as $one) {
            $gb += (float) ($one->meta['add_gb'] ?? 0);
            $days += (int) ($one->meta['add_days'] ?? 0);
        }

        return [$gb, $days];
    }

    /**
     * The length of the period that was paid for, in days.
     *
     * The plan is the first source because it is what the customer bought. `hold_days` is the second:
     * a service sold as «شروع پس از اولین استفاده» carries its length there and keeps it after it
     * starts, precisely so the purchase stays legible. Trials and custom builds record theirs on the
     * order. Zero means «we cannot say», which switches the time dimension off rather than guessing.
     *
     * The meta keys are the ones the ORDER CREATORS actually write: «سرویس دلخواه» stamps
     * `custom_days` (CustomServiceScreen::confirm, read back by ProvisioningService and
     * ReceiptNotice) and a trial stamps `trial_days`. A bare `days` was listed here and is written
     * by nothing, so every custom build fell through to «we cannot say» — and a custom build sold
     * with unlimited volume then had NO measurable dimension at all, which reads as 100% unused and
     * refunded the whole price of a service that had run its full term.
     */
    private static function periodDays(Account $account, Order $order): float
    {
        foreach ([
            // In hours then back to days, so a twelve-hour plan is half a day rather than «unknown».
            ($order->plan?->durationHours() ?? 0) / 24,
            (int) ($account->hold_days ?? 0),
            (int) ($order->meta['custom_days'] ?? 0),
            (int) ($order->meta['days'] ?? 0),
            (int) ($order->meta['trial_days'] ?? 0),
        ] as $candidate) {
            if ($candidate > 0) {
                return $candidate;
            }
        }

        return 0;
    }
}
