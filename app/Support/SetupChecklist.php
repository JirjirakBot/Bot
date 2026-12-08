<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;

/**
 * What a shop still has to do, and what it is leaving on the table.
 *
 * Ordinary onboarding: a shop with no panel, no plan or no payment rail cannot sell,
 * and the bot's answer to that was silence — a customer taps «🛒 خرید سرویس» and gets an empty list.
 *
 * So this is deliberately NOT a static tutorial. Every item is computed from the tenant's real state,
 * carries the callback that fixes it, and disappears once done. `blocking` items stop sales outright;
 * the rest are money being left on the table, which is why they say what they cost rather than just
 * what they are.
 */
final class SetupChecklist
{
    /**
     * @return list<array{
     *     key: string, done: bool, blocking: bool, title: string, why: string, callback: string
     * }>
     */
    public static function for(Tenant $tenant): array
    {
        $items = [];
        // ── Blocking: without these the shop cannot take an order at all ──
        $items[] = [
            'key' => 'panel',
            'done' => Panel::where('tenant_id', $tenant->id)->where('status', 'active')->exists(),
            'blocking' => true,
            'title' => 'اتصال پنل',
            'why' => 'بدون پنل فعال، هیچ سرویسی ساخته نمی‌شود.',
            'callback' => 'admin:panels',
        ];
        // Something it can sell: a VPN plan or a ready config.
        $items[] = [
            'key' => 'plan',
            'done' => Plan::where('tenant_id', $tenant->id)->where('is_active', true)->exists(),
            'blocking' => true,
            'title' => 'ساخت پلن',
            'why' => 'تا پلن فعالی نباشد، لیست خرید برای مشتری خالی است.',
            'callback' => 'admin:plans',
        ];
        $items[] = [
            'key' => 'payment',
            'done' => self::hasAnyPaymentRail($tenant),
            'blocking' => true,
            'title' => 'فعال‌سازی یک روش پرداخت',
            'why' => 'مشتری سفارش می‌سازد ولی راهی برای پرداخت ندارد.',
            'callback' => 'admin:payments',
        ];

        // ── Revenue left on the table: built, off by default, invisible ──
        $items[] = [
            'key' => 'expiry',
            'done' => $tenant->switch('cron_expiry', true),
            'blocking' => false,
            'title' => 'یادآوری انقضا',
            'why' => 'بزرگ‌ترین منبع فروش تکراری؛ بدون آن مشتری بی‌خبر تمدید نمی‌کند.',
            'callback' => 'admin:crons',
        ];

        // ── Trust and brand: cheap, and they move conversion ──
        $items[] = [
            'key' => 'support',
            'done' => ($tenant->branding['support'] ?? '') !== '',
            'blocking' => false,
            'title' => 'آیدی پشتیبانی',
            'why' => 'خریدار ایرانی قبل از پرداخت دنبال یک انسان پاسخ‌ده است.',
            'callback' => 'setval:support',
        ];
        $items[] = [
            'key' => 'texts',
            // Asked of BotText, which owns where an override lives. Checking
            // branding['welcome_text'] directly — as this did — only sees the PRE-CMS key, so a
            // seller who edited their welcome through «📝 متن‌های ربات» (which writes
            // branding['texts']['welcome'], the button this row links to) was told it was still
            // outstanding immediately after doing it.
            'done' => BotText::isOverridden($tenant, 'welcome'),
            'blocking' => false,
            'title' => 'متن خوش‌آمد اختصاصی',
            'why' => 'متن پیش‌فرض، فروشگاه شما را شبیه بقیه نشان می‌دهد.',
            'callback' => 'admin:texts',
        ];

        return $items;
    }

    /** Items still undone, blocking first — the order they should be tackled in. */
    public static function todo(Tenant $tenant): array
    {
        $open = array_values(array_filter(self::for($tenant), fn ($i) => ! $i['done']));
        usort($open, fn ($a, $b) => ($b['blocking'] <=> $a['blocking']));

        return $open;
    }

    /** True when the shop physically cannot complete a sale yet. */
    public static function isBlocked(Tenant $tenant): bool
    {
        foreach (self::for($tenant) as $item) {
            if ($item['blocking'] && ! $item['done']) {
                return true;
            }
        }

        return false;
    }

    /** @return array{done:int,total:int,percent:int} */
    public static function progress(Tenant $tenant): array
    {
        $items = self::for($tenant);
        $done = count(array_filter($items, fn ($i) => $i['done']));
        $total = count($items);

        return ['done' => $done, 'total' => $total, 'percent' => $total ? (int) round($done / $total * 100) : 0];
    }

    /**
     * Should the checklist still be pinned to the admin menu?
     *
     * Hidden once everything is done, or once the owner dismisses it — but NEVER hidden while a
     * blocking item is open, because a shop that cannot sell needs to be told regardless of what it
     * dismissed. Also stays if the shop has never had an order: at that point the checklist is the
     * most useful screen in the panel.
     */
    public static function shouldNag(Tenant $tenant): bool
    {
        if (self::isBlocked($tenant)) {
            return true;
        }
        if ($tenant->branding['setup_dismissed'] ?? false) {
            return false;
        }
        if (self::todo($tenant) === []) {
            return false;
        }

        return true;
    }

    /** A progress bar that survives Telegram's proportional font: ▰▰▰▱▱ */
    public static function bar(int $percent, int $width = 10): string
    {
        $filled = (int) round($percent / 100 * $width);

        return str_repeat('▰', max(0, $filled)).str_repeat('▱', max(0, $width - $filled));
    }

    /**
     * Asked of Support\PaymentRails, which is now the one place that knows what a rail needs.
     *
     * This used to spell the six rails out here — and «💳 پرداخت‌ها» could not spell them out at all,
     * so it showed a rail switched on with no credentials exactly like one that works. One copy of
     * the rule means the checklist and the payments screen cannot come to disagree about whether,
     * say, a gateway merchant id counts.
     */
    private static function hasAnyPaymentRail(Tenant $tenant): bool
    {
        return PaymentRails::anyLive($tenant);
    }

    /**
     * Orders the shop has taken — used to decide whether it is genuinely new.
     *
     * A SALE, not any paid order: a shop whose only paid order is somebody loading a wallet has not
     * sold anything yet, and telling it the setup checklist no longer applies is exactly wrong for
     * the shop that most needs it.
     */
    public static function hasEverSold(Tenant $tenant): bool
    {
        return Order::where('tenant_id', $tenant->id)->sales()->exists();
    }
}
