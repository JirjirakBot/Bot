<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\SetupChecklist;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🚀 راه‌اندازی» — the shop's setup checklist. Its door lives on the admin root only (AdminHubScreen);
 * a search for «راه‌اندازی» finds it after it has been dismissed.
 */
class SetupScreen extends BotScreen
{
    /**
     * «🚀 راه‌اندازی» — what the shop still has to do, computed from its real state.
     *
     * Pinned to the top of the admin menu while anything is open, because the alternative is what
     * this bot did before: leave the seller to work out what a shop needs before it can sell.
     *
     * Blocking items (no panel, no plan, no payment rail) come first and cannot be dismissed: a shop
     * in that state cannot complete a sale, and hiding that is not a kindness.
     */
    public function setup(BotContext $context): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }

        $progress = SetupChecklist::progress($context->tenant);
        $todo = SetupChecklist::todo($context->tenant);
        $blocked = SetupChecklist::isBlocked($context->tenant);

        $lines = [
            SetupChecklist::bar($progress['percent']).'  '.$progress['percent'].'٪',
            Ui::field('✅', 'انجام‌شده', $progress['done'].' از '.$progress['total']),
            '',
        ];

        if ($todo === []) {
            $lines[] = '🎉 همه‌چیز تنظیم است. فروشگاه شما آمادهٔ فروش است.';
        } elseif ($blocked) {
            $lines[] = '⛔ <b>تا این موارد تنظیم نشود، مشتری نمی‌تواند خرید کند:</b>';
        } else {
            $lines[] = '💡 <b>این قابلیت‌ها ساخته شده‌اند ولی خاموش‌اند — هر کدام فروش از دست رفته است:</b>';
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($todo as $item) {
            $lines[] = '';
            $lines[] = ($item['blocking'] ? '⛔ ' : '🔸 ').'<b>'.e($item['title']).'</b>';
            $lines[] = '   '.e($item['why']);
            $kb->addRow(InlineKeyboardButton::make(
                ($item['blocking'] ? '⛔ ' : '⚙️ ').$item['title'],
                callback_data: $item['callback'],
                // Blue on the first blocking item only: it is the one thing to do next.
                style: ($item === $todo[0] && $item['blocking']) ? Ui::PRIMARY : null,
            ));
        }

        // Dismissal is offered only when nothing is blocking — see SetupChecklist::shouldNag().
        if ($todo !== [] && ! $blocked) {
            $kb->addRow(InlineKeyboardButton::make('🙈 دیگر نشان نده', callback_data: 'setupdismiss'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        $context->bot->editMessageText(
            text: Ui::screen('🚀 راه‌اندازی فروشگاه', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Stop pinning the checklist. Only reachable while nothing is blocking sales. */
    public function dismissSetup(BotContext $context): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }
        if (SetupChecklist::isBlocked($context->tenant)) {
            $context->bot->answerCallbackQuery(text: 'ابتدا موارد ضروری را تنظیم کنید.', show_alert: true);

            return;
        }
        $context->tenant->update(['branding' => array_merge($context->tenant->branding ?? [], ['setup_dismissed' => true])]);
        $context->bot->answerCallbackQuery(text: 'باشد. هر زمان با جستجوی «راه‌اندازی» برمی‌گردید.');
        BotHandlers::openAdminMenu($context->bot, $context->tenant->fresh());
    }
}
