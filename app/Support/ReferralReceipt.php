<?php

namespace App\Support;

use App\Bot\Screens\ReferralRewardScreen;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

final class ReferralReceipt
{
    public const SETTING = 'referral_show_on_receipt';

    public const LABEL = 'نمایش دعوت دوستان زیر رسید خرید و تمدید';

    private const SHARE = '📨 فرستادن لینک دعوت من';

    /** @return array{string, ?InlineKeyboardMarkup} */
    public static function append(?Order $order, string $text, ?InlineKeyboardMarkup $keyboard = null, bool $html = false): array
    {
        try {
            $tenant = $order?->tenant;
            if (! ($tenant?->branding[self::SETTING] ?? false) || ! in_array($order->type, ['new', 'renew'], true)
                || ($order->meta['trial'] ?? false) || ($order->meta['reseller_buy'] ?? false)
                || ! self::isPurchase($order) || ! ($buyer = $order->botUser)
                || ! ($block = self::preview($tenant, $buyer))) {
                return [$text, $keyboard];
            }

            $extended = $text."\n\n".($html ? e($block['text']) : $block['text']);
            if (mb_strlen($extended) > 4096) {
                return [$text, $keyboard];
            }

            $rows = $keyboard ? clone $keyboard : InlineKeyboardMarkup::make();

            return [$extended, $rows->addRow($block['button'])];
        } catch (Throwable $e) {
            report($e);

            return [$text, $keyboard];
        }
    }

    private static function isPurchase(Order $order): bool
    {
        return (int) $order->amount > 0;
    }

    /**
     * The shop's current copy and the viewer's personal share button, even while the switch is off.
     *
     * @return array{text:string, button:InlineKeyboardButton}|null
     */
    public static function preview(Tenant $tenant, BotUser $user): ?array
    {
        if (! MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'invite')) {
            return null;
        }

        $terms = ReferralRewardScreen::purchaseRewardTerms($tenant);
        $rate = $terms['percent'] > 0 ? Num::persian((string) $terms['percent']).'٪' : null;
        $wallet = $rate !== null ? $rate.' مبلغ خریدش' : ($terms['flat'] > 0 ? Num::persian(Ui::toman($terms['flat'])) : null);
        if ($wallet === null && $terms['service'] === null) {
            return null;
        }

        $link = app(ReferralLinks::class)->forUser($tenant, $user);
        if ($link === null) {
            return null;
        }

        if ($terms['recurring']) {
            $text = "🎁 اگه دوستت با لینک تو خرید کنه، {$wallet} به کیف پولت اضافه می‌شه.\n"
                ."هر بار هم که خرید کنه یا تمدید کنه، باز {$rate} مبلغش رو می‌گیری.";
        } elseif ($terms['service'] !== null) {
            $condition = $terms['mode'] === 'config' ? 'در صورت امکان تحویل' : 'در صورت امکان افزودن به سرویس فعالت';
            $text = "🎁 از اولین خرید دوستت با لینک دعوت تو، {$condition}، {$terms['service']} می‌گیری.";
            if ($wallet !== null) {
                $text .= " اگه نشه، {$wallet} به کیف پولت اضافه می‌شه.";
            }
        } else {
            $text = "🎁 از اولین خرید دوستت با لینک دعوت تو، {$wallet} به کیف پولت اضافه می‌شه.";
        }

        if ($terms['minimum'] > 0) {
            $text .= "\nحداقل مبلغ برای پاداش ".Num::persian(Ui::toman($terms['minimum'])).' است.';
        }

        $name = Ui::label(strip_tags($tenant->brandName())) ?: trim((string) $tenant->bot_username);
        $share = 'https://t.me/share/url?'.http_build_query([
            'url' => $link,
            'text' => "من از {$name} استفاده می‌کنم. اگه خواستی سرویس‌هاش رو ببینی، از لینک دعوت من وارد شو.",
        ], '', '&', PHP_QUERY_RFC3986);

        return ['text' => $text, 'button' => InlineKeyboardButton::make(self::SHARE, url: $share)];
    }
}
