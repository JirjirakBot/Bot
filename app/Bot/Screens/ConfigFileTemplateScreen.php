<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\ConfigFileTemplate;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📄 نام و توضیح فایل کانفیگ» — the owner's template for the files WireGuard / AmneziaWG / OpenVPN
 * services are delivered as (see ConfigFileTemplate for what it changes and what it never touches).
 */
class ConfigFileTemplateScreen extends BotScreen
{
    private const SCOPE = 'settings';

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $filename = ConfigFileTemplate::filename($context->tenant);
        $caption = ConfigFileTemplate::caption($context->tenant);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✏️ نام فایل: '.Ui::label($filename !== '' ? $filename : 'پیش‌فرض پنل', 28), callback_data: 'cfgfask:filename'))
            ->addRow(InlineKeyboardButton::make('✏️ توضیح فایل: '.Ui::label($caption !== '' ? $caption : 'پیش‌فرض', 28), callback_data: 'cfgfask:caption'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:features'));

        $context->bot->editMessageText(
            text: Ui::screen('📄 نام و توضیح فایل کانفیگ',
                'برای سرویس‌هایی که کانفیگ به‌صورت فایل (WireGuard، AmneziaWG، OpenVPN) تحویل می‌شود، می‌توانید نام فایل و توضیح زیر آن را خودتان تعیین کنید. محتوای فایل تغییری نمی‌کند.',
                '',
                'جای‌نگهدارها: {name} نام سرویس · {id} شمارهٔ سرویس · {shop} نام فروشگاه · {protocol} پروتکل',
                'نام فایل فقط حروف انگلیسی، عدد و _ - . می‌پذیرد (نام فارسی حذف می‌شود)؛ پسوند همان پسوند پنل می‌ماند.',
                '',
                Ui::field('📁', 'نام فایل', $filename !== '' ? $filename : 'پیش‌فرض پنل'),
                Ui::field('💬', 'توضیح', $caption !== '' ? $caption : 'پیش‌فرض'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** @param  'filename'|'caption'  $field */
    public function askField(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! in_array($field, ['filename', 'caption'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, 'cfgfval:'.$field);

        $context->bot->editMessageText(
            text: Ui::screen($field === 'filename' ? '📁 نام فایل' : '💬 توضیح فایل',
                $field === 'filename' ? 'مثلاً: myshop-{id}' : 'مثلاً: {shop} — کانفیگ {name}',
                '',
                'متن را بفرستید (حداکثر '.ConfigFileTemplate::MAX_LENGTH.' نویسه). «-» برای برگشت به پیش‌فرض:',
            ),
            reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function save(BotContext $context, BotUser $admin, string $field, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE) || ! in_array($field, ['filename', 'caption'], true)) {
            return;
        }

        $text = trim($text);
        if (mb_strlen($text) > ConfigFileTemplate::MAX_LENGTH) {
            $this->wizard->arm($admin, 'cfgfval:'.$field);
            $context->bot->sendMessage(text: 'خیلی بلند است؛ حداکثر '.ConfigFileTemplate::MAX_LENGTH.' نویسه. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin->fresh() ?? $admin));

            return;
        }

        ConfigFileTemplate::set($context->tenant, $field, $text === '-' ? '' : $text);

        $context->bot->sendMessage(
            text: $text === '-' ? '✅ به پیش‌فرض برگشت.' : '✅ ذخیره شد؛ از تحویل بعدی اعمال می‌شود.',
            reply_markup: $this->backTo('admin:cfgfile', '🔙 بازگشت'),
        );
    }
}
