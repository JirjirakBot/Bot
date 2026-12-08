<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Support\CustomServiceName;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🖥 سرورهای سرویس دلخواه» — every server, and whether the custom build may land on it.
 *
 * The same switch as «🟢 سرویس دلخواه روی این سرور» on each panel's card, gathered on one screen
 * beside the rest of the custom-build settings, because «which servers sell it» is a question a seller
 * asks about all of them at once. Each row also carries the server's own custom price when it has one;
 * tapping «✏️» opens the panel's price prompt (`peset:cgb`), which «-» clears back to the tiers.
 *
 * Servers are not created or deleted here — they are panels, and «🖥 پنل‌ها و سرورها» owns that.
 * Owner-only under the catalogue scope, like the price tiers this screen sits beside.
 */
class CustomServersScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $name = CustomServiceName::of($context->tenant);
        $panels = $context->tenant->panels()->orderBy('id')->take(40)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($panels as $p) {
            $price = ($p->customPerGb() !== null || $p->customPerDay() !== null)
                ? ' · '.($p->customPerGb() !== null ? number_format($p->customPerGb()).'/گیگ' : 'پله')
                    .' '.($p->customPerDay() !== null ? number_format($p->customPerDay()).'/روز' : 'پله')
                : '';
            $kb->addRow(
                InlineKeyboardButton::make(
                    ($p->sellsCustom() ? '🟢 ' : '🔴 ').Ui::label($p->name, 24).$price,
                    callback_data: "cspanel:{$p->id}",
                    style: $p->sellsCustom() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
                ),
                InlineKeyboardButton::make('✏️ قیمت', callback_data: "apanel:{$p->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:tiers'));

        $context->bot->editMessageText(
            text: Ui::screen('🖥 سرورهای «'.$name.'»',
                $panels->isEmpty()
                    ? 'هنوز سروری ثبت نکرده‌اید.'
                    : 'روی هر سرور بزنید تا ساخت «'.$name.'» روی آن روشن یا خاموش شود. «✏️ قیمت» صفحهٔ همان سرور را باز می‌کند تا قیمت هر گیگ و هر روزِ اختصاصی‌اش را بگذارید.',
                '',
                'ℹ️ سروری که خاموش باشد در مرحلهٔ انتخاب لوکیشن نمایش داده نمی‌شود و دکمهٔ آن در صفحهٔ لوکیشن پلن‌ها هم حذف می‌شود؛ سرویس‌ها و پلن‌های فعلی‌اش دست‌نخورده‌اند.',
                'ℹ️ قیمت اختصاصی سرور بر پله‌های قیمت مقدم است؛ «پله» یعنی پیروی از پله‌ها و قیمت فروشگاه.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `cspanel:{id}` — flip one server, and stay on the list. */
    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $meta = $p->meta ?? [];
        $off = ! (bool) ($meta['custom_off'] ?? false);
        $meta['custom_off'] = $off;
        $p->update(['meta' => $meta]);
        AuditLog::record($context->tenant->id, 'panel.custom_toggled', $context->telegramId(), $p, ['enabled' => ! $off]);

        $context->bot->answerCallbackQuery(text: $off ? 'خاموش شد' : 'روشن شد ✅');
        $this->index($context);
    }
}
