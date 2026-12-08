<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «ترتیب روش‌های پرداخت» — which rail a customer sees FIRST on the invoice.
 *
 * The order was the order the code happened to draw them in, which is a reasonable default and the
 * wrong one for any shop whose customers mostly use something else: the first button on an invoice is
 * the one most people press, so its position is a commercial decision, not a layout detail.
 *
 * A move-up/move-down list rather than a wizard, for the same reason the main-menu layout editor is
 * one: the answer is an ORDER, and the only honest way to show an order is to show it. Nothing here
 * turns a rail on or off — that stays on «💳 پرداخت‌ها», where the credentials are.
 *
 * Rails the shop has switched off are still listed, greyed by a 🔴 mark. Hiding them would make the
 * screen lie about the order, and a seller who is about to enable a rail wants to place it first.
 */
class RailOrderScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $order = PaymentKeyboard::railOrder($tenant);
        $custom = ! empty($tenant->branding['rail_order']);

        $kb = InlineKeyboardMarkup::make();
        foreach ($order as $i => $rail) {
            $on = $this->railEnabled($context, $rail);
            $label = ($on ? '🟢 ' : '🔴 ').Num::persian((string) ($i + 1)).'. '.PaymentKeyboard::RAIL_LABELS[$rail];

            $row = [InlineKeyboardButton::make($label, callback_data: 'admin:railorder')];
            if ($i > 0) {
                $row[] = InlineKeyboardButton::make('⬆️', callback_data: "rlmove:{$rail}:up");
            }
            if ($i < count($order) - 1) {
                $row[] = InlineKeyboardButton::make('⬇️', callback_data: "rlmove:{$rail}:down");
            }
            $kb->addRow(...$row);
        }

        if ($custom) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگشت به ترتیب پیش‌فرض', callback_data: 'rlreset', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '↕️ ترتیب روش‌های پرداخت',
                'ترتیب دکمه‌ها در صفحهٔ پرداخت را اینجا تعیین کنید؛ اولین گزینه بیشترین استفاده را می‌گیرد.',
                '',
                '🟢 روشن · 🔴 خاموش — روشن/خاموش کردن در بخش «💳 پرداخت‌ها» انجام می‌شود.',
                '',
                'روش‌های خاموش هم در لیست می‌مانند تا اگر بعداً روشنشان کردید، جایشان همان باشد که چیده‌اید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Move one rail one place up or down. */
    public function move(BotContext $context, string $rail, string $direction): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! isset(PaymentKeyboard::RAIL_LABELS[$rail])) {
            $context->bot->answerCallbackQuery(text: 'روش پرداخت نامعتبر.', show_alert: true);

            return;
        }

        $order = PaymentKeyboard::railOrder($context->tenant);
        $at = array_search($rail, $order, true);
        $to = $direction === 'up' ? $at - 1 : $at + 1;

        if ($at === false || $to < 0 || $to >= count($order)) {
            // The button for that move is not drawn at the ends; a stale keyboard can still send it.
            $context->bot->answerCallbackQuery();

            return;
        }

        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];

        // The WHOLE order is stored, not a partial one: railOrder() appends what a saved list omits,
        // so a partial save would quietly re-sort itself the next time a rail was added.
        $context->tenant->update([
            'branding' => array_merge($context->tenant->branding ?? [], ['rail_order' => array_values($order)]),
        ]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery();
        $this->index($context);
    }

    /** Forget the shop's order and go back to the built-in one. */
    public function reset(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $branding = $context->tenant->branding ?? [];
        unset($branding['rail_order']);
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();

        $context->bot->answerCallbackQuery(text: 'ترتیب پیش‌فرض بازگردانده شد ✅');
        $this->index($context);
    }

    /**
     * Is this rail currently offered at all?
     *
     * Read from the same switches PaymentKeyboard reads, so the dots on this screen cannot disagree
     * with what a customer is shown. The two rails with no switch of their own — reseller credit,
     * which depends on the buyer, and the wallet — are reported as on.
     */
    private function railEnabled(BotContext $context, string $rail): bool
    {
        return match ($rail) {
            'rcredit' => true,
            'wallet' => $context->tenant->switch('payment_wallet', true),
            default => Switches::enabled($context->tenant, 'payment_'.$rail),
        };
    }
}
