<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\AdminNav;
use App\Support\SupportContact;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * How a shop wants to be contacted — the two ways, and neither of them assumed.
 *
 * «some one no need to use ticket or … want just add support telegram id show to customer. i can be
 * enable and disable in admin and set id for support.»
 *
 * A ticket queue is right for a shop with staff and wrong for a seller who answers people in their
 * own DMs, and the bot only offered the first. So they are two switches over one screen:
 *
 *   🎫 سیستم تیکت      the queue: the list, «تیکت جدید», and «گزارش مشکل», which files one too
 *   💬 پشتیبانی مستقیم  the shop's own account, shown to the customer as something to tap
 *
 * Both can be on — a shop that wants tickets for real problems and a DM for quick questions — and
 * both can be off, which is a shop that answers through its channel and can hide «🆘 پشتیبانی» from
 * the menu layout entirely.
 *
 * ── The id is not a new field ────────────────────────────────────────────────────────────────
 *
 * `branding['support']` already exists and the setup checklist has been asking for it all along. It
 * is edited here through the same `setval:support` wizard «مقادیر و قیمت‌ها» uses, so there is one
 * writer and one stored value — a second «support id» field would be two answers to one question.
 */
class SupportConfigScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $tickets = Switches::enabled($context->tenant, 'support_tickets');
        $direct = Switches::enabled($context->tenant, 'support_direct');
        $contact = SupportContact::label($context->tenant);
        $linkable = SupportContact::url($context->tenant) !== null;

        $kb = new InlineKeyboardMarkup()
            ->addRow(Switches::button($context->tenant, 'support_tickets', 'سیستم تیکت'))
            ->addRow(Switches::button($context->tenant, 'support_direct', 'پشتیبانی مستقیم (نمایش آیدی)'))
            ->addRow(new InlineKeyboardButton('✏️ آیدی پشتیبانی: '.Ui::label($contact, 32), callback_data: 'setval:support'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));

        // The states worth warning about: in the first two a customer taps «🆘 پشتیبانی»
        // and finds a screen that cannot help them — and the seller has no way to see that from here
        // without being told.
        $warning = match (true) {
            $direct && ! SupportContact::isSet($context->tenant) => "\n⚠️ پشتیبانی مستقیم روشن است اما آیدی ثبت نشده؛ تا وقتی آیدی را وارد نکنید چیزی به مشتری نشان داده نمی‌شود.",
            ! $tickets && ! $direct => "\n⚠️ هر دو خاموش‌اند؛ صفحهٔ پشتیبانی برای مشتری خالی است. اگر پشتیبانی نمی‌دهید، دکمهٔ «🆘 پشتیبانی» را از «چیدمان منوی کاربر» خاموش کنید.",
            $direct && ! $linkable && SupportContact::isSet($context->tenant) => "\n⚠️ این مقدار لینک‌شدنی نیست (نام کاربری تلگرام نیست)، پس به‌صورت متن قابل‌کپی به مشتری نشان داده می‌شود.",
            // Typed and never shown: the switch is off by default, so saving an id alone changes nothing.
            ! $direct && SupportContact::isSet($context->tenant) => "\n⚠️ آیدی ثبت شده اما «پشتیبانی مستقیم» خاموش است؛ تا روشنش نکنید مشتری آیدی را نمی‌بیند.",
            default => '',
        };

        $context->bot->editMessageText(
            text: Ui::screen('🆘 تنظیمات پشتیبانی',
                Ui::field('🎫', 'سیستم تیکت', $tickets ? '🟢 روشن' : '🔴 خاموش'),
                Ui::field('💬', 'پشتیبانی مستقیم', $direct ? '🟢 روشن' : '🔴 خاموش'),
                Ui::field('🆔', 'آیدی پشتیبانی', $contact),
                '',
                'با «سیستم تیکت» خاموش، مشتری تیکت نمی‌سازد و «گزارش مشکل» هم نمایش داده نمی‌شود.',
                'با «پشتیبانی مستقیم» روشن، آیدی بالا به مشتری نشان داده می‌شود تا مستقیم پیام بدهد.'
                    .$warning,
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }
}
