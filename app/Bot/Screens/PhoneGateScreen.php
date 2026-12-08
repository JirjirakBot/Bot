<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\PhoneGate;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📱 احراز شماره» — which parts of the shop ask for a verified phone number, and who has given one.
 *
 * A checklist, not a collection: eight fixed sections, each flipped in place (see Support\PhoneGate for
 * what each means and how the old single `require_phone` switch maps onto them), the «فقط شماره ایران»
 * switch beside them, and the numbers — verified customers, the last 7 and 30 days, and how many are
 * stuck at the gate right now.
 */
class PhoneGateScreen extends BotScreen
{
    public function index(BotContext $context, ?string $alert = null): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $tenant = $context->tenant;
        $on = PhoneGate::sections($tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach (PhoneGate::SECTIONS as $key => $label) {
            $kb->addRow(Switches::flag(in_array($key, $on, true), $label, "phonegt:{$key}"));
        }
        $kb->addRow(Switches::button($tenant, 'iranian_only', 'فقط شماره ایران'));
        $kb->addRow(AdminNav::sectionBack($tenant, 'admin:access'));

        $stats = PhoneGate::stats($tenant);
        $n = fn (int $v): string => Num::persian(number_format($v));
        $percent = $stats['total'] > 0 ? Num::persian((string) round($stats['verified'] * 100 / $stats['total'])).'٪' : '—';

        $context->bot->editMessageText(
            text: Ui::screen('📱 احراز شماره',
                'هر بخشی که روشن باشد، پیش از ورود مشتری شمارهٔ او را (با دکمهٔ تلگرام) می‌خواهد. ادمین‌ها هیچ‌وقت متوقف نمی‌شوند.',
                '',
                Ui::field('🔒', 'کل ربات و مینی‌اپ', 'تا شماره تأیید نشود، منو و همهٔ بخش‌ها (و مینی‌اپ) بسته است؛ لینک‌های دعوت و کمپین پیش از درخواست شماره ثبت می‌شوند و پس از تأیید ادامه پیدا می‌کنند'),
                Ui::field('🇮🇷', 'فقط شماره ایران', 'شمارهٔ غیرایرانی پذیرفته نمی‌شود'),
                '',
                Ui::field('✅', 'شماره‌دار', $n($stats['verified']).' از '.$n($stats['total']).' ('.$percent.')'),
                Ui::field('🗓', 'تأیید در ۷ روز اخیر', $n($stats['week'])),
                Ui::field('📆', 'تأیید در ۳۰ روز اخیر', $n($stats['month'])),
                Ui::field('⏳', 'منتظر تأیید شماره', $n($stats['blocked']).' نفر به درخواست شماره رسیده‌اند و هنوز نفرستاده‌اند'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery(text: $alert);
    }

    /** One section flipped. The master `require_phone` switch follows (PhoneGate::save). */
    public function toggle(BotContext $context, string $section): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! array_key_exists($section, PhoneGate::SECTIONS)) {
            $context->bot->answerCallbackQuery(text: 'این بخش پیدا نشد.', show_alert: true);

            return;
        }

        PhoneGate::toggle($context->tenant, $section);
        $context->tenant->refresh();
        $this->index($context);
    }
}
