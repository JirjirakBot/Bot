<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🧩 پرداخت ترکیبی» — the shop's setting for paying a wallet shortfall: on or off, and which
 * rails may pay the difference (a toggle per rail; none restricted = every rail).
 *
 * Read by BuyScreen::walletShortfall()/hybrid()/pay() and PaymentKeyboard::forOrder() — see
 * PaymentKeyboard::hybridAllows(). No text input, so nothing to cancel: every control is a button.
 */
final class HybridPayScreen extends BotScreen
{
    public function index(BotContext $context, ?string $notice = null): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $tenant = $context->tenant;
        $on = Switches::enabled($tenant, PaymentKeyboard::HYBRID_SWITCH);
        $allowed = PaymentKeyboard::hybridRails($tenant);

        $kb = new InlineKeyboardMarkup()->addRow(Switches::button($tenant, PaymentKeyboard::HYBRID_SWITCH, 'پرداخت ترکیبی'));
        $shown = 0;
        foreach ($this->rails($context) as $rail) {
            $isOn = $allowed === [] || in_array($rail, $allowed, true);
            $shown++;
            $kb->addRow(new InlineKeyboardButton(
                ($isOn ? '✅ ' : '⬜️ ').(PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail),
                callback_data: "hybridrail:{$rail}",
            ));
        }
        if ($allowed !== []) {
            $kb->addRow(new InlineKeyboardButton('♻️ همهٔ روش‌ها', callback_data: 'hybridall'));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(text: Ui::screen('🧩 پرداخت ترکیبی',
            ...array_values(array_filter([
                $notice,
                $notice !== null ? '' : null,
                'وقتی موجودی کیف پول مشتری از مبلغ سفارش کمتر است، می‌تواند فقط کسری را با یک روش دیگر بپردازد و سرویس خودکار فعال شود.',
                '',
                Ui::field('🧩', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش'),
                Ui::field('💳', 'روش‌های مجاز برای کسری', $allowed === [] ? 'همهٔ روش‌های روشن' : Num::persian((string) count($allowed)).' روش'),
                '',
                $shown === 0
                    ? '⚠️ هیچ روش پرداختی روشن نیست؛ از «💳 روش‌های پرداخت» یکی را روشن کنید.'
                    : 'روی هر روش بزنید تا برای پرداخت کسری مجاز یا غیرمجاز شود. دکمهٔ قدیمی یک روش غیرمجاز هم کار نمی‌کند.',
            ], fn ($l) => $l !== null)),
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggleRail(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! in_array($rail, PaymentKeyboard::hybridCandidates(), true)) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);

            return;
        }
        $tenant = $context->tenant;
        $candidates = $this->rails($context);
        $current = PaymentKeyboard::hybridRails($tenant) ?: PaymentKeyboard::hybridCandidates();
        $next = in_array($rail, $current, true) ? array_values(array_diff($current, [$rail])) : [...$current, $rail];

        // A list that leaves nothing the shop has switched on would offer a button to nobody.
        if (array_intersect($next, $candidates) === []) {
            $context->bot->answerCallbackQuery(text: 'دست‌کم یک روش باید مجاز بماند.', show_alert: true);

            return;
        }

        $this->store($context, $next);
        $this->index($context);
    }

    public function all(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->store($context, []);
        $this->index($context, '✅ همهٔ روش‌ها برای پرداخت کسری مجازند.');
    }

    /** @param list<string> $list the allowed rails; empty (or all of them) means no restriction */
    private function store(BotContext $context, array $list): void
    {
        $branding = $context->tenant->branding ?? [];
        $list = array_values(array_intersect(PaymentKeyboard::hybridCandidates(), $list));
        if ($list === [] || count($list) === count(PaymentKeyboard::hybridCandidates())) {
            unset($branding[PaymentKeyboard::HYBRID_RAILS_KEY]);
        } else {
            $branding[PaymentKeyboard::HYBRID_RAILS_KEY] = $list;
        }
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'hybrid.rails', $context->telegramId(), $context->tenant, ['rails' => $list]);
    }

    /**
     * The rails this screen draws — the ones the shop has switched on (and that can bring money in).
     *
     * @return list<string>
     */
    private function rails(BotContext $context): array
    {
        return array_values(array_filter(
            PaymentKeyboard::hybridCandidates(),
            // On AND set up: many switches ship on, and one with no key behind it, counted here, let a shop untick its
            // last rail that really takes money.
            fn (string $rail) => PaymentRails::live($context->tenant, $rail),
        ));
    }
}
