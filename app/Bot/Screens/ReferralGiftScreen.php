<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Tenant;
use App\Support\Num;
use App\Support\ReferralGift;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «هدیه کاربر دعوت‌شده» — the other half of the referral programme.
 *
 * Its sibling, ReferralRewardScreen, decides what the REFERRER is paid. This decides what the
 * person who followed the link gets, and it is a picker for the same reason that one is: a shop
 * cycling a toggle to find the mode it wants passes through modes it is briefly paying out in.
 *
 * Only the chosen mode's value is offered — one number on the screen rather than two the seller has
 * to work out which of matters — and it is asked through the shared `setval:` step, so the Persian
 * digits, the refuse-a-non-number rule and the 1..100 ceiling are the same ones every other value
 * in the panel gets.
 */
class ReferralGiftScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $tenant = $context->tenant;
        $mode = ReferralGift::mode($tenant);

        $kb = InlineKeyboardMarkup::make();
        foreach (ReferralGift::MODES as $key => $label) {
            $kb->addRow(InlineKeyboardButton::make(
                ($key === $mode ? '✅ ' : '').$label,
                callback_data: "refgiftset:{$key}",
                style: $key === $mode ? Ui::CONFIRM : null,
            ));
        }

        // The value belonging to the CHOSEN mode, and nothing else — one number to set, not two the
        // seller has to work out which of matters. `none` has none to ask for. Asked through the
        // shared `setval:` step, so the Persian digits, the refuse-a-non-number rule and the 1..100
        // ceiling are the ones every other value in the panel gets.
        if (($valueCallback = self::valueCallback($mode)) !== null) {
            $kb->addRow(InlineKeyboardButton::make(
                '✏️ '.$this->valueLabel($mode),
                callback_data: $valueCallback,
                style: Ui::PRIMARY,
            ));
        }

        // A code has a second number — how long it is good for — and that one is the point of
        // handing out a code at all: «تا ۳۰ روز» is the reason somebody buys this week.
        if (in_array($mode, ReferralGift::CODE_MODES, true)) {
            $kb->addRow(InlineKeyboardButton::make('⏳ اعتبار کد', callback_data: 'setval:'.ReferralGift::TTL_KEY));
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:referral'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '🎁 هدیه کاربر دعوت‌شده',
                'کسی که با لینک دعوتِ یکی از مشتریان شما وارد ربات می‌شود، این را می‌گیرد:',
                '',
                Ui::field('⚙️', 'حالت فعلی', ReferralGift::MODES[$mode]),
                Ui::field('🔢', $this->valueLabel($mode), $this->valueOf($context, $mode)),
                '',
                ...$this->explain($tenant, $mode),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function setMode(BotContext $context, string $mode): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! isset(ReferralGift::MODES[$mode])) {
            $context->bot->answerCallbackQuery(text: 'حالت نامعتبر.', show_alert: true);

            return;
        }

        $context->tenant->update([
            'branding' => array_merge($context->tenant->branding ?? [], [ReferralGift::MODE_KEY => $mode]),
        ]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: ReferralGift::MODES[$mode].' انتخاب شد ✅');
        $this->index($context);
    }

    /** What the hub prints in one line, so a seller sees the mode without opening this screen. */
    public static function summary(Tenant $tenant): string
    {
        $mode = ReferralGift::mode($tenant);

        return match ($mode) {
            ReferralGift::SIGNUP_CREDIT => ($amount = ReferralGift::signupAmount($tenant)) > 0
                ? Ui::toman($amount).' به کیف پول'
                : '⚠️ مبلغ تعیین نشده',
            ReferralGift::CODE_PERCENT => ($pct = ReferralGift::percent($tenant)) > 0
                ? 'کد '.Num::persian((string) $pct).'٪'
                : '⚠️ درصد تعیین نشده',
            ReferralGift::CODE_FIXED => ($amt = ReferralGift::amount($tenant)) > 0
                ? 'کد '.Ui::toman($amt)
                : '⚠️ مبلغ تعیین نشده',
            default => 'ندارد',
        };
    }

    /** Which `setval:` step sets this mode's number, or null for a mode that has none. */
    private static function valueCallback(string $mode): ?string
    {
        return match ($mode) {
            ReferralGift::SIGNUP_CREDIT => 'setval:'.ReferralGift::LEGACY_AMOUNT_KEY,
            ReferralGift::CODE_PERCENT => 'setval:'.ReferralGift::PERCENT_KEY,
            ReferralGift::CODE_FIXED => 'setval:'.ReferralGift::AMOUNT_KEY,
            default => null,
        };
    }

    private function valueLabel(string $mode): string
    {
        return match ($mode) {
            ReferralGift::SIGNUP_CREDIT => 'مبلغ واریز به کیف پول',
            ReferralGift::CODE_PERCENT => 'درصد تخفیف کد',
            ReferralGift::CODE_FIXED => 'مبلغ تخفیف کد',
            default => 'مقدار',
        };
    }

    private function valueOf(BotContext $context, string $mode): string
    {
        $tenant = $context->tenant;

        return match ($mode) {
            ReferralGift::SIGNUP_CREDIT => ($amount = ReferralGift::signupAmount($tenant)) > 0
                ? Ui::toman($amount)
                : '⚠️ تعیین نشده',
            ReferralGift::CODE_PERCENT => ($pct = ReferralGift::percent($tenant)) > 0
                ? Num::persian((string) $pct).'٪'
                : '⚠️ تعیین نشده',
            ReferralGift::CODE_FIXED => ($amt = ReferralGift::amount($tenant)) > 0
                ? Ui::toman($amt)
                : '⚠️ تعیین نشده',
            default => '—',
        };
    }

    /** @return list<string> */
    private function explain(Tenant $tenant, string $mode): array
    {
        if (in_array($mode, ReferralGift::CODE_MODES, true)) {
            return [
                Ui::field('⏳', 'اعتبار کد', Num::persian((string) ReferralGift::ttlDays($tenant)).' روز'),
                '',
                'ℹ️ لحظه‌ای که کاربر با لینک دعوت وارد شود، یک کد تخفیف مخصوص خودش ساخته و برایش فرستاده می‌شود.',
                'ℹ️ کد فقط یک‌بار و فقط برای همان کاربر کار می‌کند و هنگام خرید خودکار اعمال می‌شود.',
                'ℹ️ فقط روی اولین خرید معتبر است؛ اگر پرداخت ناموفق شود، کد از بین نمی‌رود و در تلاش بعدی دوباره اعمال می‌شود.',
            ];
        }

        return match ($mode) {
            ReferralGift::SIGNUP_CREDIT => [
                'ℹ️ این مبلغ همان لحظه‌ای که کاربر روی لینک دعوت می‌زند به کیف پولش واریز می‌شود — پیش از آنکه چیزی بخرد.',
            ],
            default => [
                'ℹ️ کاربر دعوت‌شده چیزی نمی‌گیرد؛ فقط معرف پاداش می‌گیرد.',
            ],
        };
    }
}
