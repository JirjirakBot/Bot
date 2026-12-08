<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\TenantAdmin;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\PublicUrl;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The shop's web panel, and the keys to it — issued in the chat, because the chat is the identity.
 *
 * A reseller has had `/reseller` with a login for a long time; the person who actually runs the shop
 * had nothing. What the bot offered them was «🌐 نسخهٔ وب کامل», pointing at `{base}/admin` — the
 * operator's super-admin console, where every account is a super-admin. So the button was a dead end
 * unless somebody made it work, and making it work meant handing one seller the keys to the whole install.
 *
 * ── Why the password is generated and shown once ─────────────────────────────────────────────
 *
 * There is nobody to verify: Telegram has already established who is asking, and this screen is only
 * reachable by an admin of this shop. So there is no email, no reset link and no «choose a password»
 * step — a password chosen on a phone keyboard is a worse password, and the seller has no reason to
 * choose one when it is copied into a browser once and remembered there.
 *
 * It is shown exactly once, on the message that issues it. The stored value is a hash, so the bot
 * genuinely cannot show it again — «lost it» and «asking a second time» are the same request, and
 * both are answered by rotating. That is why the button says «رمز جدید» and not «نمایش رمز».
 *
 * ── The row is a credential; the authority stays in the shop ─────────────────────────────────
 *
 * Nothing here grants anything. TenantAdmin::canAccessPanel() asks `branding.admin_ids` on every page
 * load, and each resource asks the same delegation scopes the bot uses — so removing somebody from
 * «مدیران ربات» closes their console at once, and a ticket-only admin sees only what the bot would
 * have shown them.
 */
class StoreConsoleScreen extends BotScreen
{
    public function show(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $base = PublicUrl::base();
        if ($base === '' || ! str_starts_with($base, 'https://')) {
            // Without a public HTTPS address there is nothing to log in to, and issuing credentials
            // for an address the seller cannot open would be worse than saying so.
            $context->bot->answerCallbackQuery(
                text: 'آدرس عمومی این سرور تنظیم نشده است؛ پنل وب در دسترس نیست.',
                show_alert: true,
            );

            return;
        }

        $admin = TenantAdmin::where('tenant_id', $context->tenant->id)
            ->where('telegram_id', $context->telegramId())
            ->first();

        $url = $base.'/store';
        $kb = InlineKeyboardMarkup::make();
        CopyButton::addTo($kb, CopyButton::for('📋 کپی آدرس پنل', $url));

        if ($admin === null) {
            $kb->addRow(InlineKeyboardButton::make('🔑 ساخت دسترسی وب', callback_data: 'storekey', style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:config'));

            $context->bot->editMessageText(
                text: Ui::screen('🌐 پنل وب فروشگاه',
                    'برای کارهایی که روی گوشی سخت است: افزودن سرور، ساخت پلن‌ها، دیدن لیست مشتریان و سفارش‌ها.',
                    '',
                    Ui::field('🔗', 'آدرس', $url),
                    '',
                    'هنوز دسترسی وب نساخته‌اید. با دکمهٔ زیر یک نام کاربری و رمز برای شما ساخته می‌شود.',
                ),
                reply_markup: $kb,
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        CopyButton::addTo($kb, CopyButton::for('📋 کپی نام کاربری', (string) $admin->username));
        $kb->addRow(InlineKeyboardButton::make('🔑 ساخت رمز جدید', callback_data: 'storekey'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:config'));

        $context->bot->editMessageText(
            text: Ui::screen('🌐 پنل وب فروشگاه',
                Ui::field('🔗', 'آدرس', $url),
                Ui::field('👤', 'نام کاربری', (string) $admin->username),
                Ui::field('🔑', 'رمز', 'فقط یک‌بار هنگام ساخت نمایش داده می‌شود'),
                '',
                Ui::field('🕓', 'آخرین ساخت رمز', Jalali::dateTime($admin->password_set_at)),
                Ui::field('🕓', 'آخرین ورود', Jalali::dateTime($admin->last_login_at, 'هنوز وارد نشده‌اید')),
                '',
                'رمز را گم کرده‌اید؟ «ساخت رمز جدید» را بزنید — رمز قبلی از کار می‌افتد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Mint or rotate this admin's login and show the password — the only time it is readable.
     *
     * Sent as a NEW message rather than by editing the screen: the screen is redrawn afterwards
     * without the password, so the one message carrying it is one the seller can delete when they
     * have put it in their browser.
     */
    public function issue(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $base = PublicUrl::base();
        if ($base === '' || ! str_starts_with($base, 'https://')) {
            $context->bot->answerCallbackQuery(text: 'آدرس عمومی این سرور تنظیم نشده است.', show_alert: true);

            return;
        }

        $user = $context->user();
        $rotated = TenantAdmin::where('tenant_id', $context->tenant->id)
            ->where('telegram_id', $context->telegramId())
            ->exists();

        [$admin, $password] = TenantAdmin::issueFor(
            $context->tenant,
            $context->telegramId(),
            trim((string) ($user->first_name ?? '')),
        );

        AuditLog::record(
            $context->tenant->id,
            $rotated ? 'store_console.rotated' : 'store_console.issued',
            $context->telegramId(),
            $admin,
        );

        $url = $base.'/store';
        $kb = InlineKeyboardMarkup::make();
        CopyButton::addTo($kb, CopyButton::for('📋 کپی رمز', $password));
        CopyButton::addTo($kb, CopyButton::for('📋 کپی نام کاربری', (string) $admin->username));
        $kb->addRow(InlineKeyboardButton::make('🌐 پنل وب', callback_data: 'admin:storeconsole'));

        $context->bot->answerCallbackQuery(text: $rotated ? 'رمز جدید ساخته شد ✅' : 'دسترسی وب ساخته شد ✅');
        $context->bot->sendMessage(
            text: Ui::screen('🔑 دسترسی پنل وب',
                Ui::field('🔗', 'آدرس', $url),
                Ui::field('👤', 'نام کاربری', (string) $admin->username),
                Ui::field('🔑', 'رمز', $password),
                '',
                '⚠️ این رمز دیگر نمایش داده نمی‌شود. آن را در مرورگر خود ذخیره کنید و این پیام را پاک کنید.',
                $rotated ? 'رمز قبلی از همین حالا از کار افتاد.' : '',
            ),
            reply_markup: $kb,
        );

        $this->show($context);
    }
}
