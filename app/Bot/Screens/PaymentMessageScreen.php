<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotMessageExpiry;
use App\Models\BotUser;
use App\Support\Num;
use App\Support\PaymentMessages;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🧹 حذف خودکار پیام‌های پرداخت» — on or off, and after how many hours.
 *
 * Two controls: the switch, and the delay as a typed number (one step, cancelable), bounded to
 * 1–47 because Telegram stops letting a bot delete its own message at 48 hours. The screen also says
 * how many messages are waiting and how many went in the last day, so a seller who turned it on can
 * see that it is doing something.
 */
class PaymentMessageScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $tenant = $context->tenant;
        $on = PaymentMessages::enabled($tenant);
        $hours = PaymentMessages::hours($tenant);
        $waiting = BotMessageExpiry::where('tenant_id', $tenant->id)->whereNull('done_at')->count();
        $deleted = BotMessageExpiry::where('tenant_id', $tenant->id)->where('outcome', 'deleted')
            ->where('done_at', '>=', now()->subDay())->count();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $on ? '🟢 حذف خودکار: روشن' : '🔴 حذف خودکار: خاموش',
                callback_data: 'paymsgtoggle',
                style: $on ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(InlineKeyboardButton::make('⏱ پس از '.Num::persian((string) $hours).' ساعت (تغییر)', callback_data: 'paymsghours'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen('🧹 حذف خودکار پیام‌های پرداخت',
                'پیام‌های پرداختِ چت مشتری — شماره کارت، لینک درگاه، فاکتور استارز و پیام «رسید دریافت شد» — پس از مدتی که تعیین می‌کنید خودکار پاک می‌شوند.',
                '',
                Ui::field('📌', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش'),
                Ui::field('⏱', 'پس از', Num::persian((string) $hours).' ساعت'),
                Ui::field('⏳', 'در انتظار حذف', Num::persian((string) $waiting)),
                Ui::field('🗑', 'حذف‌شده در ۲۴ ساعت اخیر', Num::persian((string) $deleted)),
                '',
                'ℹ️ تلگرام اجازهٔ حذف پیام‌های قدیمی‌تر از ۴۸ ساعت را نمی‌دهد؛ برای همین حداکثر ۴۷ ساعت است.',
                'ℹ️ رسیدی که برای بررسی به ادمین‌ها رفته دست نمی‌خورد؛ فقط پیام‌های سمت مشتری پاک می‌شوند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $branding = $context->tenant->branding ?? [];
        $branding['paymsg_delete'] = ! PaymentMessages::enabled($context->tenant);
        $branding['paymsg_hours'] = PaymentMessages::hours($context->tenant);
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();
        if (! $branding['paymsg_delete']) {
            // «خاموش» means nothing more is deleted — not «paused until switched back on».
            PaymentMessages::abandonPending($context->tenant);
        }
        AuditLog::record($context->tenant->id, 'payments.message_expiry', (int) $context->bot->userId(), $context->tenant, ['paymsg_delete' => $branding['paymsg_delete']]);
        $context->bot->answerCallbackQuery(text: $branding['paymsg_delete'] ? 'حذف خودکار روشن شد 🧹' : 'حذف خودکار خاموش شد');
        $this->index($context);
    }

    public function askHours(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->wizard->arm($context->user(), 'paymsghours');
        $context->bot->editMessageText(
            text: Ui::screen('⏱ مدت نگه‌داری پیام‌های پرداخت',
                Ui::field('📌', 'مقدار فعلی', Num::persian((string) PaymentMessages::hours($context->tenant)).' ساعت'),
                '',
                'پیام‌های پرداخت چند ساعت پس از ارسال پاک شوند؟',
                'عددی بین ۱ تا ۴۷ بفرستید:',
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `paymsghours`. */
    public function saveHours(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $hours = Num::wholeOrNull($text);
        if (! PaymentMessages::validHours($hours)) {
            $this->reask($context, $admin, 'paymsghours', '❌ عددی بین ۱ تا ۴۷ بفرستید:');

            return;
        }
        $branding = $context->tenant->branding ?? [];
        $branding['paymsg_hours'] = $hours;
        $context->tenant->update(['branding' => $branding]);
        $this->wizard->disarm($admin);
        AuditLog::record($context->tenant->id, 'payments.message_expiry', (int) $admin->telegram_id, $context->tenant, ['paymsg_hours' => $hours]);

        $context->bot->sendMessage(
            text: Ui::screen('✅ ذخیره شد',
                Ui::field('⏱', 'حذف پیام‌های پرداخت', 'پس از '.Num::persian((string) $hours).' ساعت'),
                PaymentMessages::enabled($context->tenant) ? '' : 'ℹ️ حذف خودکار هنوز خاموش است؛ برای شروع روشنش کنید.',
            ),
            reply_markup: $this->backTo('admin:paymsg', '🔙 بازگشت'),
        );
    }
}
