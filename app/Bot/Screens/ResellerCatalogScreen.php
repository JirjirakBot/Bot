<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Panel;
use App\Models\Plan;
use App\Support\OfferCode;
use App\Support\Pager;
use App\Support\ResellerCatalog;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📦 پلن‌ها و ترتیب» — a reseller choosing, in their own sub-bot, which of the shop's products they
 * sell and in what order products and servers are listed. See ResellerCatalog: it narrows and orders,
 * it never adds.
 */
final class ResellerCatalogScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $hidden = count(ResellerCatalog::hiddenPlans($context->tenant));
        $context->bot->editMessageText(text: Ui::screen(
            '📦 پلن‌ها و ترتیب',
            'اینجا مشخص می‌کنید کدام محصولات فروشگاه اصلی در ربات شما فروخته شود و به چه ترتیبی نمایش داده شود.',
            '',
            Ui::field('🙈', 'محصولات مخفی', (string) $hidden),
        ), reply_markup: InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📦 محصولات (نمایش، مخفی، ترتیب)', callback_data: 'rcat:p:0'))
            ->addRow(InlineKeyboardButton::make('🖥 ترتیب سرورها', callback_data: 'rcat:s:0'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rgrp:sales')));
        $context->bot->answerCallbackQuery();
    }

    /** One page of the products, each with 👁/🙈 and ⬆️⬇️. */
    public function products(BotContext $context, int $page = 0): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $all = $this->plans($context);
        $page = Pager::clamp($page, $all->count());
        $kb = InlineKeyboardMarkup::make();
        foreach ($all->slice(Pager::offset($page), Pager::PER_PAGE) as $plan) {
            $hidden = ResellerCatalog::isHidden($context->tenant, (int) $plan->id);
            $kb->addRow(
                InlineKeyboardButton::make(($hidden ? '🙈 ' : '👁 ').Ui::label((string) $plan->name, 24), callback_data: "rcath:{$plan->id}:{$page}"),
                InlineKeyboardButton::make('⬆️', callback_data: "rcatm:p:{$plan->id}:-1:{$page}"),
                InlineKeyboardButton::make('⬇️', callback_data: "rcatm:p:{$plan->id}:1:{$page}"),
            );
        }
        Pager::addNav($kb, $all->count(), $page, fn (int $p) => "rcat:p:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rcat'));

        $context->bot->editMessageText(text: Ui::screen(
            '📦 محصولات ربات شما',
            $all->isEmpty()
                ? 'فروشگاه اصلی فعلاً محصولی برای فروش ندارد.'
                : '👁 = در ربات شما فروخته می‌شود · 🙈 = مخفی. روی نام بزنید تا عوض شود؛ با ⬆️⬇️ ترتیب نمایش را تغییر دهید.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context, int $planId, int $page): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        if (! $this->plans($context)->contains('id', $planId)) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد.', show_alert: true);

            return;
        }
        ResellerCatalog::setHidden($context->tenant, $planId, ! ResellerCatalog::isHidden($context->tenant, $planId));
        $this->products($context, $page);
    }

    /** The servers, in the order the sub-bot lists them, with ⬆️⬇️. */
    public function servers(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach ($this->panels($context) as $panel) {
            $kb->addRow(
                InlineKeyboardButton::make('🖥 '.Ui::label((string) $panel->name, 26), callback_data: 'rcat:s:0'),
                InlineKeyboardButton::make('⬆️', callback_data: "rcatm:s:{$panel->id}:-1:0"),
                InlineKeyboardButton::make('⬇️', callback_data: "rcatm:s:{$panel->id}:1:0"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rcat'));
        $context->bot->editMessageText(text: Ui::screen(
            '🖥 ترتیب سرورها',
            'سرورها در منوی خرید ربات شما به همین ترتیب نمایش داده می‌شوند.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function move(BotContext $context, string $kind, int $id, int $step, int $page): void
    {
        if (! $this->allowed($context) || ! in_array($kind, ['p', 's'], true) || ! in_array($step, [-1, 1], true)) {
            return;
        }
        $rows = $kind === 'p' ? $this->plans($context) : $this->panels($context);
        ResellerCatalog::move($context->tenant, $kind === 'p' ? 'plan' : 'panel', $rows->pluck('id')->map(fn ($v) => (int) $v)->all(), $id, $step);
        $kind === 'p' ? $this->products($context, $page) : $this->servers($context);
    }

    /** @return Collection<int, Plan> the shop's products this sub-bot could sell, in the reseller's order */
    private function plans(BotContext $context): Collection
    {
        $rows = OfferCode::source($context->tenant)->plans()
            ->where('is_active', true)->where('visibility', 'public')
            ->orderBy('sort_order')->orderBy('id')->get();

        return ResellerCatalog::ordered($context->tenant, 'plan', $rows);
    }

    /** @return Collection<int, Panel> */
    public function panels(BotContext $context): Collection
    {
        return ResellerCatalog::sellablePanels($context->tenant);
    }

    private function allowed(BotContext $context): bool
    {
        if ($context->tenant->type !== 'reseller') {
            $context->bot->answerCallbackQuery(text: 'این بخش مخصوص ربات نماینده است.', show_alert: true);

            return false;
        }

        return $this->requireAdmin($context);
    }
}
