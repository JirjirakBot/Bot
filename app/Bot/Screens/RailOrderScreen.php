<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Tenant;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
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
 * Only rails a customer can be offered are listed: with twenty of them, three buttons each, the four a shop uses were
 * lost among the rest. The others keep their place in the stored order, and the screen says how many there are.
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

        $kb = new InlineKeyboardMarkup;
        $visible = $this->visible($context, $order);
        $hidden = count($order) - count($visible);
        foreach ($visible as $i => $rail) {
            $label = Num::persian((string) ($i + 1)).'. '.PaymentKeyboard::RAIL_LABELS[$rail];

            $row = [new InlineKeyboardButton($label, callback_data: 'admin:railorder')];
            if ($i > 0) {
                $row[] = new InlineKeyboardButton('⬆️', callback_data: "rlmove:{$rail}:up");
            }
            if ($i < count($visible) - 1) {
                $row[] = new InlineKeyboardButton('⬇️', callback_data: "rlmove:{$rail}:down");
            }
            $kb->addRow(...$row);
        }

        if ($custom) {
            $kb->addRow(new InlineKeyboardButton('♻️ بازگشت به ترتیب پیش‌فرض', callback_data: 'rlreset', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '↕️ ترتیب روش‌های پرداخت',
                'ترتیب دکمه‌ها در صفحهٔ پرداخت را اینجا تعیین کنید؛ اولین گزینه بیشترین استفاده را می‌گیرد.',
                '',
                $hidden > 0
                    ? Num::persian((string) $hidden).' روش خاموش یا تنظیم‌نشده اینجا نیامده است. هرکدام را از «💳 روش‌های پرداخت» راه بیندازید، در همین فهرست پیدا می‌شود.'
                    : 'همهٔ روش‌ها روشن و آماده‌اند.',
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
        // Past the rails that are not on the screen, or a tap would seem to do nothing.
        $shown = $this->visible($context, $order);
        $seat = array_search($rail, $shown, true);
        $neighbour = $seat === false ? null : ($shown[$direction === 'up' ? $seat - 1 : $seat + 1] ?? null);
        $to = $neighbour === null ? false : array_search($neighbour, $order, true);

        if ($at === false || $to === false) {
            // The button for that move is not drawn at the ends; a stale keyboard can still send it. Show how it is now.
            $this->index($context);

            return;
        }

        array_splice($order, $at, 1);
        array_splice($order, $to, 0, [$rail]);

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
    /**
     * @param  list<string>  $order
     * @return list<string>
     */
    private function visible(BotContext $context, array $order): array
    {
        return array_values(array_filter($order, fn (string $rail): bool => match ($rail) {
            // Reseller credit has no switch of its own; it matters only where there are resellers.
            'rcredit' => Tenant::where('parent_tenant_id', $context->tenant->id)->where('type', 'reseller')->exists(),
            'wallet' => $context->tenant->switch('payment_wallet', true),
            default => PaymentRails::live($context->tenant, $rail),
        }));
    }
}
