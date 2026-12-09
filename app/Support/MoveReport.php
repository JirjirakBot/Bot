<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * What a completed «تغییر لوکیشن» actually DID, in the words the customer needs.
 *
 * Its own class rather than a private method on the job because it is a message about a domain rule
 * — the remaining volume becomes the new cap, and the shop's LocationChange mode may take a share of
 * that — and it has to be readable, and testable, without provisioning anything.
 */
final class MoveReport
{
    /**
     * The three lines a moved customer actually wants: which server, what happened to the volume,
     * and whether the expiry moved.
     *
     * «باید یک پیام هم بدیم که چه تغییراتی خورد — مثلاً ۱۰ گیگت شد ۲۰ گیگ یا ۵ گیگ.» The confirmation
     * used to say only that the location had changed, and then the config arrived showing a different
     * cap and a zeroed meter. Two of the three changes are arithmetic the customer cannot do from
     * their side: the new cap is what was LEFT (so 10 GB with 6 GB spent lands as 4 GB, which reads
     * like theft unless it is said), and a shop on the SHRINK rule takes a further share of that for
     * a dearer server.
     *
     * Reads the before/after that migrate() stamped on the order. Says nothing at all when that
     * stamp is missing — an older order, or a move that predates it — rather than guessing.
     */
    public static function summary(Order $order, Account $account): string
    {
        $moved = $order->meta['moved'] ?? null;
        if (! is_array($moved)) {
            return '';
        }

        $lines = [];

        $from = trim((string) ($moved['from_panel'] ?? ''));
        $to = trim((string) ($moved['to_panel'] ?? ''));
        if ($to !== '' && $from !== '' && $from !== $to) {
            $lines[] = '🌍 سرور: از «'.Ui::label($from, 24).'» به «'.Ui::label($to, 24).'»';
        } elseif ($to !== '') {
            $lines[] = '🌍 سرور: '.Ui::label($to, 24);
        }

        $was = (float) ($moved['was_gb'] ?? 0);
        $used = (float) ($moved['used_gb'] ?? 0);
        $now = $moved['now_gb'] === null ? null : (float) $moved['now_gb'];

        if (isset($order->meta['cap_gb']) && $now !== null && $now > 0) {
            // An unlimited service moved onto a server only capped plans sell: it now has that
            // plan's volume, and renews on that plan (Account::currentPlan).
            $lines[] = '📊 حجم: نامحدود ← '.Ui::gb($now).' گیگ';
            $lines[] = '   • این سرور فقط پلن حجمی «'.Ui::label((string) ($order->plan?->name ?? ''), 32).'» دارد؛ تمدید بعدی هم با همین پلن است';
        } elseif ($account->isFairUse()) {
            // Sold as unlimited: the cap the move shrank is not the customer's to read.
        } elseif ($now === null || $now <= 0) {
            $lines[] = '📊 حجم: نامحدود (بدون تغییر)';
        } elseif ($was > 0) {
            $lines[] = '📊 حجم: '.Ui::gb($was).' گیگ ← '.Ui::gb($now).' گیگ';
            // The two reasons the number moved, each stated only when it applies. Their sum is the
            // whole difference, so a customer can check the arithmetic themselves.
            if ($used > 0) {
                $lines[] = '   • '.Ui::gb($used).' گیگ قبلاً مصرف شده بود و منتقل نمی‌شود (شمارندهٔ مصرف از صفر شروع می‌شود)';
            }
            $ratio = (float) ($order->meta['volume_ratio'] ?? 1);
            if (($order->meta['transfer_rule'] ?? false) && $ratio > 0 && abs($ratio - 1.0) > 0.0001) {
                $lines[] = '   • ضریب انتقال این مسیر ('.TransferRules::label($ratio).') روی حجم باقی‌مانده اعمال شد';
            } elseif ($ratio > 0 && $ratio < 1) {
                $lines[] = '   • '.'به‌دلیل گران‌تر بودن لوکیشن مقصد، حجم به‌نسبت قیمت کم شد';
            }
        }

        if ($gap = (int) ($order->meta['location_gap'] ?? 0)) {
            $lines[] = '💵 اختلاف قیمت لوکیشن: '.number_format($gap).' تومان (پرداخت شد)';
        }

        $timeRatio = (float) ($order->meta['time_ratio'] ?? 1);
        $wasHold = (int) ($moved['was_hold_days'] ?? 0);
        if ($wasHold > 0) {
            // It had not started yet. Either it still waits for the first connection on the new
            // server, or that server cannot hold and its days now run from the move.
            $nowHold = (int) ($moved['now_hold_days'] ?? 0);
            if ($account->starts_on_first_use && ! $account->expires_at) {
                $lines[] = '📅 زمان: '.Num::persian((string) $wasHold).' روز'
                    .($nowHold > 0 && $nowHold !== $wasHold ? ' ← '.Num::persian((string) $nowHold).' روز' : '')
                    .' — از اولین اتصال شروع می‌شود';
            } else {
                $lines[] = '📅 انقضا: '.Jalali::date($account->expires_at);
                $lines[] = '   • سرور مقصد «شروع پس از اولین استفاده» ندارد؛ '.Num::persian((string) ($nowHold ?: $wasHold)).' روز از همین حالا شمرده می‌شود';
            }
            if (abs($timeRatio - 1.0) > 0.0001) {
                $lines[] = '   • ضریب انتقال این مسیر ('.TransferRules::label($timeRatio).') روی زمان باقی‌مانده اعمال شد';
            }

            return implode("\n", $lines)."\n";
        }

        $wasExpiry = isset($moved['was_expires_at']) ? Carbon::parse($moved['was_expires_at'])->setTimezone(config('app.timezone')) : null;
        if ($wasExpiry !== null && $account->expires_at && abs($timeRatio - 1.0) > 0.0001) {
            // A route's time coefficient moved the expiry: say both dates and why. With the clock
            // time when the two fall on one day — an hour-long plan halved from ten hours to five
            // otherwise reads «۱۴۰۵/۰۷/۰۴ ← ۱۴۰۵/۰۷/۰۴», which says nothing changed.
            $sameDay = Jalali::date($wasExpiry) === Jalali::date($account->expires_at);
            $lines[] = '📅 انقضا: '.($sameDay
                ? Jalali::dateTime($wasExpiry).' ← '.Jalali::dateTime($account->expires_at)
                : Jalali::date($wasExpiry).' ← '.Jalali::date($account->expires_at));
            $lines[] = '   • ضریب انتقال این مسیر ('.TransferRules::label($timeRatio).') روی زمان باقی‌مانده اعمال شد';
        } elseif (! $account->expires_at) {
            $lines[] = '📅 انقضا: بدون انقضا (بدون تغییر)';
        } else {
            $lines[] = '📅 انقضا: '.Jalali::date($account->expires_at).' (بدون تغییر)';
        }

        return implode("\n", $lines)."\n";
    }
}
