<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Plan;
use App\Support\CategoryTree;
use App\Support\PlanOrder;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📂 تغییر دسته» on a VPN plan's card — move an existing plan to another category.
 *
 * The create wizard chose the category once and nothing could change it afterwards, so a plan filed
 * under the wrong shelf had to be deleted and rebuilt — losing its sales history and its renew path.
 * A ready product already had this («📂 دسته» in ManualSaleScreen); this is the same move for a plan.
 *
 * Only internet-service categories are offered: a plan filed under a ready-product shelf would be
 * listed as a product the buy flow cannot deliver. The plan lands at the END of its new category —
 * the one placement that cannot disturb an arrangement the seller has already made there — and the
 * category it left keeps its own order untouched (PlanOrder numbers per category).
 */
class PlanCategoryScreen extends BotScreen
{
    public function picker(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $categories = $context->tenant->categories()->orderBy('sort_order')->orderBy('id')->get();
        $kb = InlineKeyboardMarkup::make();
        $offered = 0;
        foreach (CategoryTree::rows($categories) as [$category, $nested]) {
            if ((int) $category->id === (int) $plan->category_id) {
                continue;   // already here
            }
            $kb->addRow(InlineKeyboardButton::make(
                CategoryTree::label($category, $nested, withKind: false),
                callback_data: "plancatmvset:{$plan->id}:{$category->id}",
            ));
            $offered++;
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('📂 تغییر دستهٔ پلن',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name, 30)),
                Ui::field('📂', 'الان', Ui::label((string) ($plan->category?->name ?? '—'), 24)),
                '',
                $offered > 0
                    ? 'دستهٔ تازه را انتخاب کنید. پلن به انتهای آن دسته می‌رود و مشتری بلافاصله آن را همان‌جا می‌بیند.'
                    : 'دستهٔ دیگری برای پلن‌های VPN ندارید. از «کاتالوگ → دسته‌ها» یکی بسازید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function move(BotContext $context, int $planId, int $categoryId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        // Both ids arrive in callback data: scoped to this shop, so a plan cannot be filed on another
        // shop's shelf.
        $category = $context->tenant->categories()->whereKey($categoryId)->first();
        if (! $plan || ! $category) {
            $context->bot->answerCallbackQuery(text: 'این مورد پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ((int) $plan->category_id === (int) $category->id) {
            $context->bot->answerCallbackQuery(text: 'پلن همین حالا در این دسته است.');
            app(PlanScreen::class)->detail($context, $plan->id);

            return;
        }

        $plan->update([
            'category_id' => $category->id,
            'sort_order' => PlanOrder::nextFor((int) $context->tenant->id, (int) $category->id),
        ]);

        $context->bot->answerCallbackQuery(text: '📂 به «'.Ui::label((string) $category->name, 30).'» منتقل شد.');
        app(PlanScreen::class)->detail($context, $plan->id);
    }

    /** A panel plan of THIS shop — a ready product moves through ManualSaleScreen. */
    private function plan(BotContext $context, int $id): ?Plan
    {
        return $context->tenant->plans()->with('category')->where('is_manual', false)->find($id);
    }
}
