<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Order;
use App\Models\Raffle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎁 جایزهٔ سرویس ساخته شد» — the report a giveaway service leaves behind.
 *
 * A prize the shop hands out as a SERVICE (a wheel's «🎁 کانفیگ», a raffle rank's plan) is a
 * zero-toman paid order, and ProvisionAccountJob keeps those out of the sales alert on purpose: «🛒
 * خرید جدید · ۰ تومان» is the alert that stream exists to keep out of the seller's chat. But skipping
 * the alert left NOTHING — a free service built on the shop's panel, on the shop's capacity, and no
 * line anywhere saying who got it and why. This is that line, on the «📊 گزارش‌ها» stream (falling
 * back to the admins' DMs like every stream), once the service exists so its username is known.
 */
final class PrizeReport
{
    public const WHEEL = 'wheel';

    public const RAFFLE = 'raffle';

    /** A referral milestone that pays a service — «۱۰ دعوت → ۲۰ گیگ · ۳۰ روز». */
    public const MILESTONE = 'milestone';

    /** Which giveaway this order is a prize of — or null for an order that is not one. */
    public static function source(Order $order): ?string
    {
        return match (true) {
            (bool) ($order->meta['wheel_prize'] ?? false) => self::WHEEL,
            ! empty($order->meta['raffle_id']) => self::RAFFLE,
            (int) ($order->meta['referral_milestone'] ?? 0) > 0 => self::MILESTONE,
            default => null,
        };
    }

    /**
     * Post the report. Returns how many chats it reached (0 when the shop has no bot).
     *
     * `$account` is null for a prize that has no service row to point at.
     */
    public static function send(Order $order, ?Account $account): int
    {
        $tenant = $order->tenant;
        if (! $tenant || self::source($order) === null) {
            return 0;
        }

        $kb = InlineKeyboardMarkup::make();
        $account !== null
            ? $kb->addRow(
                NoticeAction::button('📦 سرویس', "asvc:{$account->id}"),
                NoticeAction::button('👤 مشتری', 'auser:'.(int) $order->bot_user_id),
            )
            : $kb->addRow(NoticeAction::button('👤 مشتری', 'auser:'.(int) $order->bot_user_id));

        return AdminNotifier::sendHtml($tenant, self::message($order, $account), $kb, 'reports', scope: 'marketing');
    }

    /** The report itself — HTML, every interpolated value escaped (a `<` in a name breaks the post). */
    public static function message(Order $order, ?Account $account): string
    {
        $user = $order->botUser;
        $who = trim((string) ($user?->first_name ?? '')) ?: 'کاربر';
        $plan = $order->plan;

        if (self::source($order) === self::MILESTONE) {
            $source = '🏅 پلهٔ دعوت — '.Num::persian((string) (int) $order->meta['referral_milestone']).' دعوت';
            $gb = (float) ($order->meta['custom_gb'] ?? 0);
            $prize = ($gb > 0 ? Num::persian(Ui::gb($gb)).' گیگ' : 'حجم نامحدود')
                .' · '.Num::persian((string) (int) ($order->meta['custom_days'] ?? 0)).' روز';
        } elseif (self::source($order) === self::RAFFLE) {
            $raffle = Raffle::withoutGlobalScopes()->where('tenant_id', $order->tenant_id)->find((int) $order->meta['raffle_id']);
            $rank = (int) ($order->meta['raffle_rank'] ?? 0);
            $source = '🎲 قرعه‌کشی «'.e((string) ($raffle?->title ?? 'حذف‌شده')).'»'.($rank > 0 ? ' — '.RafflePrize::rankLabel($rank) : '');
            $prize = $plan ? '📦 '.$plan->name : 'سرویس رایگان';
        } else {
            $source = '🎰 گردونه شانس';
            $prize = $plan ? FairLottery::label(FairLottery::config($plan->id, (string) $plan->name)) : 'کانفیگ رایگان';
        }

        return Ui::screen('🎁 جایزهٔ سرویس ساخته شد',
            '📍 منبع: '.$source,
            '🏆 جایزه: '.e($prize),
            '',
            '🆔 آیدی کاربر: <code>'.e((string) ($user?->telegram_id ?? '—')).'</code>',
            '👤 اسم کاربر: '.e($who),
            '⚡️ نام کاربری: '.($user?->username ? '@'.e($user->username) : '—'),
            '',
            '📝 پلن: '.e((string) ($plan?->name ?? '—')),
            $account !== null
                ? '🔖 نام کاربری سرویس: <code>'.e((string) $account->external_id).'</code>'
                : '📬 تحویل: از «📬 صف تحویل»',
            '📅 انقضا: '.($account !== null ? Jalali::date($account->expires_at, 'نامحدود') : '—'),
            '🧾 کد پیگیری: <code>'.e((string) $order->tracking_number).'</code>',
            '',
            'این سرویس جایزه است و فروش حساب نمی‌شود (بدون مبلغ، پورسانت و کش‌بک).',
        );
    }
}
