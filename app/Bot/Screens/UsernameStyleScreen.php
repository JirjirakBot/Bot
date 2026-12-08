<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\Num;
use App\Support\ServiceUsername;
use App\Support\Switches;
use App\Support\Ui;
use App\Support\UsernameStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «الگوی نام اشتراک» — which of the eight shapes this shop's panel usernames take.
 *
 * A picker rather than a collection, for the same reason the mini-app palette is one: the registry is
 * fixed in code (each style is a branch in ServiceUsername::forOrder) and there is nothing for a
 * seller to add. Every row shows what that style would actually produce FOR THIS SHOP — its own
 * prefix, not a placeholder — because the choice is impossible to make from the labels alone.
 *
 * The prefix lives on this screen rather than under «مقادیر و قیمت‌ها» even though it is one string,
 * because it is meaningless anywhere else: it is read by exactly the two styles selected here, and a
 * seller who sets it from a list of prices has no way to see what it does.
 */
class UsernameStyleScreen extends BotScreen
{
    /** The picker: every style, marked, with a live example under this shop's own prefix. */
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $tenant = $context->tenant;
        $current = UsernameStyle::of($tenant);
        $namesUsed = UsernameStyle::asksName($tenant);
        $asksName = $tenant->switch('service_name', true);

        $kb = InlineKeyboardMarkup::make();
        foreach (UsernameStyle::all() as $style) {
            $mark = $style === $current ? '✅ ' : '';
            $kb->addRow(InlineKeyboardButton::make(
                $mark.UsernameStyle::label($style).' — '.UsernameStyle::example($tenant, $style),
                callback_data: "unstyle:{$style}",
                style: $style === $current ? Ui::CONFIRM : null,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make(
            '🏷 پیشوند فروشگاه: '.UsernameStyle::prefix($tenant),
            callback_data: 'unprefix',
        ));

        // The two styles with knobs of their own. Offered only when the style is THIS shop's choice:
        // a reseller bot on its parent's style reads the parent's knobs (UsernameStyle::settingsSource),
        // and a button that stored a value nothing reads would be a control that lies.
        $own = UsernameStyle::settingsSource($tenant)?->is($tenant) ?? true;
        if ($own && $current === UsernameStyle::RANDOM) {
            $kb->addRow(
                Switches::flag(UsernameStyle::randomPrefixed($tenant), 'پیشوند قبل از کد', 'unrndpfx'),
                InlineKeyboardButton::make('📏 طول کد: '.Num::persian((string) UsernameStyle::randomLength($tenant)), callback_data: 'unrndlen'),
            );
        }
        if ($own && $current === UsernameStyle::SEQUENTIAL) {
            $kb->addRow(InlineKeyboardButton::make('🔢 تعداد رقم: '.Num::persian((string) UsernameStyle::padding($tenant)), callback_data: 'unseqpad'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:features'));

        $lines = [
            'نام اشتراک روی پنل شما با این الگو ساخته می‌شود.',
            '',
            'الگوی فعلی: '.UsernameStyle::label($current),
            'نمونه: '.UsernameStyle::example($tenant, $current),
            '',
        ];

        // The one interaction worth spelling out: two of these styles make the naming step pointless,
        // and a seller who turned that step ON deserves to be told it has stopped appearing rather
        // than discovering it on a customer's next purchase.
        $lines[] = $namesUsed
            ? ($asksName
                ? '✅ مشتری در زمان خرید نام اشتراک را انتخاب می‌کند.'
                : 'ℹ️ سؤال نام از مشتری خاموش است؛ نام از یوزرنیم تلگرام او ساخته می‌شود.')
            : 'ℹ️ در این الگو نام مشتری استفاده نمی‌شود، پس در زمان خرید نامی از او پرسیده نمی‌شود.';

        if ($current === UsernameStyle::RANDOM) {
            $lines[] = '';
            $lines[] = '🎲 برای هر سفارش یک‌بار کد تصادفی ساخته و روی همان سفارش نگه داشته می‌شود؛ اگر ساخت سرویس دوباره تلاش شود همان نام را می‌گیرد. طول کد بین '
                .Num::persian((string) UsernameStyle::RANDOM_MIN).' تا '.Num::persian((string) UsernameStyle::RANDOM_MAX).' حرف است.';
        }
        if ($current === UsernameStyle::SEQUENTIAL) {
            $lines[] = '';
            $lines[] = '🔢 هر سرویس تازه شمارهٔ بعدی را می‌گیرد و شماره‌ای دوبار داده نمی‌شود. سرویس بعدی: '.UsernameStyle::example($tenant, $current);
        }
        if (! $own && in_array($current, [UsernameStyle::RANDOM, UsernameStyle::SEQUENTIAL], true)) {
            $lines[] = 'ℹ️ این الگو و تنظیماتش از فروشگاه اصلی گرفته می‌شود.';
        }

        $lines[] = '';
        $lines[] = 'تغییر الگو فقط روی سرویس‌های جدید اثر دارد؛ نام سرویس‌های فعلی دست‌نخورده می‌ماند.';

        $context->bot->editMessageText(text: Ui::screen('🏷 الگوی نام اشتراک', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Choose a style. Refused rather than stored when the key is not one we can build. */
    public function pick(BotContext $context, string $style): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! UsernameStyle::supported($style)) {
            $context->bot->answerCallbackQuery(text: 'الگوی نامعتبر.', show_alert: true);

            return;
        }

        $context->tenant->update([
            'branding' => array_merge($context->tenant->branding ?? [], ['username_style' => $style]),
        ]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: 'الگوی «'.UsernameStyle::label($style).'» انتخاب شد ✅');
        $this->index($context);
    }

    /** «🎲»: put the shop's prefix in front of the random tail, or not. */
    public function toggleRandomPrefix(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        UsernameStyle::setOption($context->tenant, 'username_random', 'prefix', ! UsernameStyle::randomPrefixed($context->tenant));
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->index($context);
    }

    /** «📏 طول کد» / «🔢 تعداد رقم» — one number each, asked on its own. */
    public function askNumber(BotContext $context, string $which): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        [$state, $title, $min, $max] = $which === 'pad'
            ? ['unseqpad', '🔢 تعداد رقم شمارهٔ ترتیبی', UsernameStyle::PAD_MIN, UsernameStyle::PAD_MAX]
            : ['unrndlen', '📏 طول کد تصادفی', UsernameStyle::RANDOM_MIN, UsernameStyle::RANDOM_MAX];

        $this->ask(
            $context,
            $context->user(),
            $state,
            Ui::screen($title, 'یک عدد بین '.Num::persian((string) $min).' تا '.Num::persian((string) $max).' بفرستید:'),
            edit: true,
        );
    }

    /** TextRouter: 'unrndlen' => ANSWER. */
    public function saveRandomLength(BotContext $context, BotUser $admin, string $text): void
    {
        $this->saveNumber($context, $admin, $text, 'unrndlen', 'username_random', 'length', UsernameStyle::RANDOM_MIN, UsernameStyle::RANDOM_MAX);
    }

    /** TextRouter: 'unseqpad' => ANSWER. */
    public function savePadding(BotContext $context, BotUser $admin, string $text): void
    {
        $this->saveNumber($context, $admin, $text, 'unseqpad', 'username_seq', 'padding', UsernameStyle::PAD_MIN, UsernameStyle::PAD_MAX);
    }

    private function saveNumber(BotContext $context, BotUser $admin, string $text, string $state, string $group, string $key, int $min, int $max): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        $value = Num::wholeOrNull($text);
        if ($value === null || $value < $min || $value > $max) {
            $this->reask($context, $admin, $state, '❌ یک عدد صحیح بین '.Num::persian((string) $min).' تا '.Num::persian((string) $max).' بفرستید:');

            return;
        }
        UsernameStyle::setOption($context->tenant, $group, $key, $value);
        $context->bot->sendMessage(
            text: '✅ ذخیره شد. نمونه نام: '.UsernameStyle::example($context->tenant, UsernameStyle::of($context->tenant)),
            reply_markup: $this->backTo('admin:usernamestyle', '🔙 بازگشت'),
        );
    }

    /** Ask for the prefix the two `prefix_*` styles build on. */
    public function askPrefix(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $this->ask(
            $context,
            $context->user(),
            'unprefix',
            Ui::screen(
                '🏷 پیشوند نام اشتراک',
                'یک پیشوند کوتاه با حروف انگلیسی بفرستید؛ مثلاً vpn',
                '',
                'نام اشتراک‌ها این‌گونه ساخته می‌شود: '.UsernameStyle::prefix($context->tenant).'_6788755',
                '',
                'برای بازگشت به پیشوند پیش‌فرض (نام فروشگاه) یک «-» بفرستید.',
            ),
            edit: true,
        );
    }

    /**
     * Save the prefix, or refuse it.
     *
     * Refused rather than transliterated for the same reason the customer's own naming step refuses a
     * Persian name: the panels accept `[a-z0-9_]`, and quietly storing something else would show the
     * seller a prefix their services do not actually carry. «-» clears it, matching every other
     * free-text setting in the bot.
     */
    public function savePrefix(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $branding = $context->tenant->branding ?? [];
        $trimmed = trim($text);

        if ($trimmed === '-') {
            unset($branding['username_prefix']);
        } else {
            $prefix = ServiceUsername::slug($trimmed);

            if ($prefix === null) {
                $this->reask(
                    $context,
                    $admin,
                    'unprefix',
                    '❌ این پیشوند قابل استفاده نیست.'."\n".'با حروف انگلیسی یا عدد بفرستید (حداقل ۲ نویسه)؛ مثلاً vpn',
                );

                return;
            }

            $branding['username_prefix'] = $prefix;
        }

        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();

        $context->bot->sendMessage(
            text: '✅ پیشوند ذخیره شد. نمونه نام: '.UsernameStyle::prefix($context->tenant).'_6788755',
            reply_markup: $this->backTo('admin:usernamestyle', '🔙 بازگشت'),
        );
    }
}
