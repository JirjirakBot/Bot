<?php

namespace App\Support;

use App\Models\Account;

/**
 * How one service reads to the customer who owns it — usage, expiry, the header above an action.
 *
 * The sibling of ServiceKeyboard: that one is the buttons under a service notice, this one is the
 * words above them. Both were `protected static` on the handler layer, which meant any screen wanting
 * to describe a service had to stay there — and describing the service is most of what the service
 * screens do.
 *
 * The expiry line carries the one piece of real logic. A plan sold as «starts on first use» has no
 * expiry until the panel reports one, so printing `Jalali::date(null)` would show a customer a date
 * that means nothing; it says «not started yet» and, when the plan states a duration, how long they
 * will get once they connect.
 */
final class ServiceView
{
    /** «📊 مصرف: 12.4 GB از 50 GB» + the expiry line, the header every add-flow shows. */
    public static function statusLine(Account $account): string
    {
        $used = round($account->used_traffic_bytes / 1073741824, 2);
        $limit = $account->usageCapLabel();

        return "📊 مصرف: {$used} GB از {$limit}\n".self::expiryLine($account);
    }

    /**
     * What is LEFT on the service — «📦 باقی‌مانده: ۳۸ GB · ⏳ ۱۸ روز» — for the moment before a renewal
     * is paid. statusLine() reports what was used; a customer deciding whether to renew is asking what
     * they would still have, and what a renewal adds to it.
     */
    public static function remainingLine(Account $account): string
    {
        if ($account->isFairUse()) {
            $volume = 'نامحدود (مصرف منصفانه)';
        } elseif (! $account->data_limit_gb) {
            $volume = 'نامحدود';
        } else {
            $left = max(0.0, round((float) $account->data_limit_gb - $account->used_traffic_bytes / 1073741824, 2));
            $volume = Num::persian((string) $left).' GB';
        }

        if ($account->starts_on_first_use && ! $account->expires_at) {
            $time = 'هنوز شروع نشده';
        } elseif ($account->expires_at && $account->expires_at->isFuture()) {
            $time = TransferRules::timeLeft($account->expires_at);
        } else {
            $time = $account->expires_at ? 'تمام شده' : 'نامحدود';
        }

        return "📦 باقی‌مانده: {$volume} · ⏳ {$time}";
    }

    public static function expiryLine(Account $account): string
    {
        if ($account->starts_on_first_use && ! $account->expires_at) {
            $days = (int) ($account->hold_days ?? 0);
            $duration = $days > 0
                ? ' — با اولین اتصال، '.Num::persian((string) $days).' روز آغاز می‌شود'
                : '';

            return '⏳ هنوز شروع نشده'.$duration;
        }

        return '📅 انقضا: '.Jalali::date($account->expires_at);
    }

    /**
     * «🔌 آخرین اتصال: …» — coarse near now, absolute once it stops mattering.
     *
     * The bands exist because the question changes with the answer. Within the hour a customer is
     * asking «is it working right now», and «۱۲ دقیقه پیش» answers that; past a day they are asking
     * «when did I last use this», and a date answers that better than «۷۳ ساعت پیش» ever could.
     *
     * «ثبت نشده» rather than a fabricated zero: a panel that does not report last-connect is a
     * different thing from a service nobody has used, and telling a customer their new service was
     * last used «هم‌اکنون» would be a lie the bot invented.
     */
    public static function lastConnect(Account $account): string
    {
        if (! $account->last_connect_at) {
            return '🔌 آخرین اتصال: ثبت نشده';
        }

        $mins = $account->last_connect_at->diffInMinutes(now());
        $when = match (true) {
            $mins < 10 => 'هم‌اکنون آنلاین',
            $mins < 60 => Jalali::digits((string) (int) $mins).' دقیقه پیش',
            $mins < 1440 => Jalali::digits((string) (int) ($mins / 60)).' ساعت پیش',
            default => Jalali::dateTime($account->last_connect_at),
        };

        return '🔌 آخرین اتصال: '.$when;
    }

    /**
     * «🌍 ساخته شده روی: 🇩🇪 Germany، Data» — and, when it went less than perfectly, why.
     *
     * The operator's line, not the customer's. Two facts live here that no screen could show:
     *
     *   · the locations the client is REALLY on, read back from what the panel reported at creation
     *     rather than from the plan's current ticks (which move, and then lie);
     *   · the provisioning outcome. A partial one — a candidate server that refused the order before
     *     the one that took it, a plan tick that was not usable, a fan-out that fell back to the
     *     whole panel — used to be indistinguishable from a clean build, because the only thing
     *     recorded was «it did not throw».
     *
     * Returns lines rather than a string so `Ui::screen(...)` can spread them, and an empty list for
     * a pool-sold config, which is on no panel and has nothing to say here.
     *
     * @return list<string>
     */
    public static function builtOnLines(Account $account): array
    {
        $out = [];

        $names = $account->locationNames();
        if ($names !== []) {
            $out[] = Ui::field('🌍', 'ساخته شده روی', implode('، ', $names)
                .(count($names) > 1 ? ' ('.Num::persian((string) count($names)).' لوکیشن)' : ''));
        }

        $log = $account->order?->meta['provisioning'] ?? null;
        if (! is_array($log)) {
            return $out;
        }

        $failed = array_values(array_filter(
            (array) ($log['attempts'] ?? []),
            fn ($a) => is_array($a) && ($a['ok'] ?? true) === false,
        ));

        if ($failed !== []) {
            $out[] = Ui::field('⚠️', 'تلاش ناموفق', Num::persian((string) count($failed)).' مقصد پیش از این ساخته نشد');
            $last = end($failed);
            $out[] = '   ↳ '.mb_substr((string) ($last['panel'] ?? '—').' / '.(string) ($last['location'] ?? '—')
                .': '.(string) ($last['error'] ?? '—'), 0, 220);
        }

        if (($log['skipped_locations'] ?? []) !== []) {
            $out[] = Ui::field('⚠️', 'تیک بی‌اثر', implode('، ', (array) $log['skipped_locations'])
                .' — هنگام خرید، فروش این لوکیشن‌ها خاموش بود یا در پنل نبودند، پس سرویس رویشان ساخته نشد.');
        }

        if ($log['mode_fell_back'] ?? false) {
            $out[] = '⚠️ «📌 لوکیشن ثابت» یا «👤 کاربر الگو»ی این پنل هنگام ساخت قابل استفاده نبود (لوکیشن‌های انتخابی در پنل نبودند یا کاربر الگو پیدا نشد)، پس سرویس روی لوکیشن خودِ سفارش ساخته شد.';
        }

        if ($log['widened_to_panel'] ?? false) {
            $out[] = '⚠️ هیچ‌یک از تیک‌های پلن روی این پنل قابل استفاده نبود، پس سرویس روی همهٔ لوکیشن‌های فروشیِ پنل ساخته شد.';
        }

        return $out;
    }
}
