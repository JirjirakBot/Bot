<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\JoinGift;
use App\Support\Num;
use App\Support\OnboardingGate;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎁 هدیه عضویت» — the seller's switch and settings, and the customer's one tap to claim it.
 *
 * One offer per shop, so the admin half is a settings screen: on/off, what kind of gift, how much, how
 * long a code lives, whether only newcomers qualify, and what it has cost so far. See
 * Support\JoinGift for the claim itself.
 */
class JoinGiftScreen extends BotScreen
{
    private const SCOPE = 'marketing';

    // ── The seller ──────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $config = JoinGift::config($context->tenant);
        $stats = JoinGift::stats($context->tenant);
        $isCode = $config['type'] !== JoinGift::CREDIT;
        $valid = JoinGift::valid($config['type'], $config['amount']);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                ($config['enabled'] ? '🟢' : '🔴').' هدیه عضویت',
                callback_data: 'jgtoggle',
                style: $config['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(InlineKeyboardButton::make('🎁 نوع: '.JoinGift::TYPES[$config['type']], callback_data: 'jgtype'))
            ->addRow(InlineKeyboardButton::make(
                ($config['type'] === JoinGift::PERCENT ? '٪ درصد: ' : '💵 مبلغ: ')
                    .($config['amount'] > 0 ? ($config['type'] === JoinGift::PERCENT ? Num::persian((string) $config['amount']).'٪' : Ui::toman($config['amount'])) : 'تعیین نشده'),
                callback_data: 'jgamount',
                style: $valid ? null : Ui::PRIMARY,
            ));
        if ($isCode) {
            $kb->addRow(InlineKeyboardButton::make('⏳ اعتبار کد: '.Num::persian((string) $config['days']).' روز', callback_data: 'jgdays'));
        }
        $kb->addRow(InlineKeyboardButton::make(
            ($config['new_only'] ? '🟢' : '🔴').' فقط کاربرانی که بعد از فعال‌سازی عضو شدند',
            callback_data: 'jgnew',
        ));
        if ($config['amount'] > 0 || $config['enabled']) {
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف تنظیمات هدیه', callback_data: 'jgresetask'));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $lines = [
            'هر مشتری یک‌بار هدیه را می‌گیرد: عضو تازه بلافاصله بعد از /start پیشنهادش را می‌بیند و بقیه دکمهٔ «🎁 دریافت هدیه عضویت» را در «👤 حساب کاربری» دارند. '
                .'دکمه فقط وقتی دیده می‌شود که هدیه روشن باشد و مشتری هنوز نگرفته باشد؛ قوانین و کانال‌های اجباری پیش از دریافت بررسی می‌شوند.',
            '',
            Ui::field('🚦', 'وضعیت', $config['enabled'] ? ($valid ? '🟢 فعال' : '⚠️ روشن، ولی مبلغ تعیین نشده') : '🔴 غیرفعال'),
            Ui::field('🎁', 'هدیه', $valid ? JoinGift::worth($config['type'], $config['amount']) : '—'),
        ];
        if ($config['new_only']) {
            $lines[] = Ui::field('🆕', 'فقط عضوهای جدید', $config['enabled_at'] !== null
                ? 'از '.Jalali::date(Carbon::parse($config['enabled_at'])->setTimezone(config('app.timezone')))
                : 'از لحظهٔ روشن‌کردن');
        }
        $lines[] = '';
        $lines[] = Ui::field('📊', 'دریافت‌شده', Num::persian((string) $stats['count']).' نفر');
        if ($stats['credit'] > 0) {
            $lines[] = Ui::field('💰', 'جمع اعتبار داده‌شده', Ui::toman($stats['credit']));
        }
        if ($stats['codes'] > 0) {
            $lines[] = Ui::field('🎟', 'کد تخفیف صادرشده', Num::persian((string) $stats['codes']));
        }

        $context->bot->editMessageText(text: Ui::screen('🎀 هدیهٔ عضویت', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $config = JoinGift::config($context->tenant);
        if (! $config['enabled'] && ($why = JoinGift::cannotEnable($context->tenant)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }
        JoinGift::setEnabled($context->tenant, ! $config['enabled']);
        $this->index($context);
    }

    public function types(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $current = JoinGift::config($context->tenant)['type'];
        $kb = InlineKeyboardMarkup::make();
        foreach (JoinGift::TYPES as $type => $label) {
            $kb->addRow(InlineKeyboardButton::make(($type === $current ? '✅ ' : '').$label, callback_data: "jgtypeset:{$type}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:joingift'));

        $context->bot->editMessageText(
            text: Ui::screen('🎁 نوع هدیهٔ عضویت',
                '💰 اعتبار کیف پول: همان لحظه به کیف پول مشتری اضافه می‌شود.',
                '٪ / 🎟 کد تخفیف: یک کد یک‌بارمصرف مخصوص همان مشتری ساخته می‌شود که تا مدت تعیین‌شده معتبر است.'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setType(BotContext $context, string $type): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(JoinGift::TYPES[$type])) {
            $context->bot->answerCallbackQuery(text: 'نوع نامعتبر.', show_alert: true);

            return;
        }
        JoinGift::changeType($context->tenant, $type);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->index($context);
    }

    public function askAmount(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $percent = JoinGift::config($context->tenant)['type'] === JoinGift::PERCENT;
        $this->wizard->arm($context->user(), 'jgamount');
        $context->bot->editMessageText(
            text: $percent ? '٪ درصد تخفیف را بفرستید (۱ تا ۱۰۰):' : '💵 مبلغ هدیه را به تومان بفرستید (مثلاً 20000):',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `jgamount`. */
    public function saveAmount(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $type = JoinGift::config($context->tenant)['type'];
        $value = Num::intOrNull($text);
        if ($value === null || ! JoinGift::valid($type, $value)) {
            $this->reask($context, $admin, 'jgamount', $type === JoinGift::PERCENT
                ? '❌ یک عدد بین ۱ تا ۱۰۰ بفرستید:'
                : '❌ مبلغ معتبر نیست. فقط عدد بفرستید (تومان):');

            return;
        }
        JoinGift::put($context->tenant, ['amount' => $value]);

        $context->bot->sendMessage(
            text: '✅ هدیه: '.JoinGift::worth($type, $value),
            reply_markup: $this->backTo('admin:joingift', '🔙 بازگشت'),
        );
    }

    public function askDays(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->wizard->arm($context->user(), 'jgdays');
        $context->bot->editMessageText(text: '⏳ کد تخفیف چند روز معتبر باشد؟ (۱ تا ۳۶۵)', reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `jgdays`. */
    public function saveDays(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $days = Num::intOrNull($text);
        if ($days === null || $days < 1 || $days > 365) {
            $this->reask($context, $admin, 'jgdays', '❌ یک عدد بین ۱ تا ۳۶۵ بفرستید:');

            return;
        }
        JoinGift::put($context->tenant, ['days' => $days]);
        $context->bot->sendMessage(
            text: '✅ اعتبار کد: '.Num::persian((string) $days).' روز',
            reply_markup: $this->backTo('admin:joingift', '🔙 بازگشت'),
        );
    }

    public function toggleNewOnly(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        JoinGift::setNewOnly($context->tenant, ! JoinGift::config($context->tenant)['new_only']);
        $this->index($context);
    }

    public function confirmReset(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف تنظیمات هدیه', 'هدیه خاموش و تنظیماتش پاک می‌شود. سابقهٔ دریافت‌ها می‌ماند. مطمئنید؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: 'jgresetok', style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:joingift')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function reset(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        JoinGift::reset($context->tenant);
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    // ── The customer ────────────────────────────────────────────────────────────────────────

    /**
     * The sentence for a claim that did not go through — one wording for the bot's alert and the
     * mini app's refusal, keyed by JoinGift::claim()'s status.
     */
    public static function refusalText(string $status): string
    {
        return match ($status) {
            'claimed' => 'شما هدیهٔ عضویت را قبلاً دریافت کرده‌اید 🌟',
            'off' => 'هدیهٔ عضویت در حال حاضر فعال نیست.',
            'not_eligible' => 'این هدیه مخصوص کاربرانی است که بعد از شروع این طرح عضو شده‌اند.',
            default => 'دریافت هدیه ممکن نشد؛ کمی بعد دوباره امتحان کنید.',
        };
    }

    /**
     * The checks made before the gate and the claim: switched off, already taken, not eligible.
     * Returns the status of the first that applies, as its sentence, or null when the gift is open.
     */
    public static function refusalBefore(Tenant $tenant, BotUser $user): ?string
    {
        return match (true) {
            ! JoinGift::ready($tenant) => self::refusalText('off'),
            JoinGift::claimed($tenant, $user) => self::refusalText('claimed'),
            ! JoinGift::eligible($tenant, $user) => self::refusalText('not_eligible'),
            default => null,
        };
    }

    /**
     * The offer a new member gets right after their first /start: what the gift is worth and one tap to
     * take it. Nothing is sent when the gift is off, was already taken or is not for this customer —
     * the same question `offeredTo()` answers for «👤 حساب کاربری».
     */
    public function offerToNewMember(BotContext $context): void
    {
        $user = $context->user();
        if (! JoinGift::offeredTo($context->tenant, $user)) {
            return;
        }
        $config = JoinGift::config($context->tenant);

        $context->bot->sendMessage(
            text: Ui::screen('🎁 هدیهٔ عضویت',
                'به جمع ما خوش آمدید! '.JoinGift::worth($config['type'], $config['amount']).' هدیهٔ عضویت شماست.',
                '',
                'با یک لمس دریافتش کنید. این هدیه فقط یک‌بار داده می‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(self::claimButton()),
        );
    }

    /** «🎁 دریافت هدیه عضویت» — the one button every surface (the offer, the account card) draws. */
    public static function claimButton(): InlineKeyboardButton
    {
        return InlineKeyboardButton::make('🎁 دریافت هدیه عضویت', callback_data: 'menu:joingift', style: Ui::PRIMARY);
    }

    /**
     * «🎁 دریافت هدیه عضویت». Asked of the switch on every tap, not only when drawing the button:
     * this callback also arrives from old messages and from the onboarding gate's replay.
     */
    public function claim(BotContext $context): void
    {
        $user = $context->user();
        if (($why = self::refusalBefore($context->tenant, $user)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }
        // The gift is the shop's reason to join its channel and accept its rules: the gate first.
        if (! OnboardingGate::passes($context->bot, $context->tenant, $user, OnboardingGate::BUY, ['tap' => 'menu:joingift'])) {
            return;
        }

        $result = JoinGift::claim($context->tenant, $user);
        if ($result['status'] !== 'ok') {
            $context->bot->answerCallbackQuery(text: self::refusalText($result['status']), show_alert: true);

            return;
        }

        $claim = $result['claim'];
        $kb = InlineKeyboardMarkup::make();
        if ($claim->code !== null) {
            $code = $claim->discountCode;
            $text = Ui::screen('🎁 هدیهٔ عضویت شما',
                '🎉 تبریک! '.JoinGift::worth($claim->type, $claim->amount).' برای خرید بعدی‌تان.',
                '',
                Ui::field('🎟', 'کد', '<code>'.e($claim->code).'</code>'),
                Ui::field('⏳', 'اعتبار تا', $code?->expires_at ? Jalali::date($code->expires_at) : '—'),
                '',
                'ℹ️ هنگام خرید «کد تخفیف دارم» را بزنید و این کد را وارد کنید.',
            );
            CopyButton::addTo($kb, CopyButton::code($claim->code));
        } else {
            $text = Ui::screen('🎁 هدیهٔ عضویت شما',
                '🎉 تبریک! '.JoinGift::worth($claim->type, $claim->amount).' به کیف پول شما اضافه شد.',
                '',
                Ui::field('👛', 'موجودی فعلی', Ui::toman((int) $user->fresh()->wallet_balance)),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🛒 خرید سرویس', callback_data: 'menu:buy'))
            ->addRow(InlineKeyboardButton::make('🔙 منوی اصلی', callback_data: 'menu:main'));

        // Sent, not edited over the menu: a code has to stay on screen to be copied and used, and the
        // way to use it — «🛒 خرید سرویس» — would otherwise draw over it.
        $context->bot->sendMessage(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery(text: '🎁 هدیه دریافت شد!');
    }
}
