<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Category;
use App\Models\Plan;
use App\Support\ButtonColor;
use App\Support\CategoryLabel;
use App\Support\CustomServiceName;
use App\Support\PlanLabel;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎨 رنگ دکمه» — the inline colour picker on a plan's card and on a category's card.
 *
 * Four choices, the custom-gateway palette: none, blue, green, red. Each option is drawn IN its own
 * colour, so the picker is its own preview. The default stays «بدون رنگ» — see ButtonColor for why.
 */
class CatalogColorScreen extends BotScreen
{
    // ── plan ─────────────────────────────────────────────────────────────────────────────────

    public function planPicker(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "🎨 رنگ دکمهٔ «{$plan->name}» در فروشگاه\n".Ui::RULE."\n"
                .'فعلاً: '.ButtonColor::label(ButtonColor::ofPlan($plan))."\n\n"
                .'👁 روی دکمه: '.PlanLabel::button($plan)."\n\n"
                .'رنگ فقط برای جلب توجه است؛ بهتر است فقط یکی دو پلن ویژه رنگ داشته باشند.',
            reply_markup: $this->keyboard(
                ButtonColor::ofPlan($plan),
                fn (string $key) => "pcolorset:{$plan->id}:{$key}",
                $this->planBack($plan),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function setPlan(BotContext $context, int $planId, string $key): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $context->tenant->plans()->find($planId);
        $style = ButtonColor::fromKey($key);
        if (! $plan || $style === false) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر معتبر نیست.', show_alert: true);

            return;
        }

        $plan->update(['button_style' => $style]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $plan->is_manual
            ? app(ManualSaleScreen::class)->more($context, $plan->id)
            : app(PlanScreen::class)->detail($context, $plan->id);
    }

    // ── category ─────────────────────────────────────────────────────────────────────────────

    public function categoryPicker(BotContext $context, int $categoryId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $category = $this->category($context, $categoryId);
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: '🎨 رنگ دکمهٔ دستهٔ «'.trim(($category->icon ?? '').' '.$category->name)."» در فروشگاه\n".Ui::RULE."\n"
                .'فعلاً: '.ButtonColor::label(ButtonColor::ofCategory($category))."\n\n"
                .'👁 روی دکمه: '.CategoryLabel::button($category),
            reply_markup: $this->keyboard(
                ButtonColor::ofCategory($category),
                fn (string $key) => "catcolorset:{$category->id}:{$key}",
                "acat:{$category->id}",
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function setCategory(BotContext $context, int $categoryId, string $key): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $category = $this->category($context, $categoryId);
        $style = ButtonColor::fromKey($key);
        if (! $category || $style === false) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر معتبر نیست.', show_alert: true);

            return;
        }

        $category->update(['button_style' => $style]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        app(CategoryScreen::class)->detail($context, $category->id);
    }

    // ── «سرویس دلخواه» ───────────────────────────────────────────────────────────────────────

    /** The custom-build button in «خرید سرویس», under the servers — its colour, like a plan's. */
    public function customPicker(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $context->bot->editMessageText(
            text: '🎨 رنگ دکمهٔ «'.CustomServiceName::of($context->tenant)."» در خرید سرویس\n".Ui::RULE."\n"
                .'فعلاً: '.ButtonColor::label(CustomServiceName::style($context->tenant))."\n\n"
                .'👁 روی دکمه: '.CustomServiceName::button($context->tenant),
            reply_markup: $this->keyboard(
                CustomServiceName::style($context->tenant),
                fn (string $key) => "customcolorset:{$key}",
                'admin:tiers',
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function setCustom(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $style = ButtonColor::fromKey($key);
        if ($style === false) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر معتبر نیست.', show_alert: true);

            return;
        }

        $tenant = $context->tenant;
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [CustomServiceName::STYLE_KEY => $style])]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        app(PriceTierScreen::class)->index($context);
    }

    // ── shared ───────────────────────────────────────────────────────────────────────────────

    /** @param  callable(string): string  $callback */
    private function keyboard(?string $current, callable $callback, string $back): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (ButtonColor::choices() as $key => $label) {
            $style = ButtonColor::fromKey($key);
            $kb->addRow(InlineKeyboardButton::make(
                ($style === $current ? '✅ ' : '').$label,
                callback_data: $callback($key),
                style: $style ?: null,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $back));

        return $kb;
    }

    private function planBack(Plan $plan): string
    {
        return $plan->is_manual ? "manualmore:{$plan->id}" : "aplan:{$plan->id}";
    }

    private function category(BotContext $context, int $id): ?Category
    {
        return $context->tenant->categories()->find($id);
    }
}
