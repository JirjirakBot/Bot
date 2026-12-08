<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Plan;
use App\Support\BotText;
use App\Support\DeliveryText;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📨 متن تحویل» on a VPN plan's card — the plan's own «سرویس شما فعال شد».
 *
 * View → ✏️ edit (one premium-emoji-safe text step) → ♻️ back to the shop-wide text. A single field,
 * so no wizard bag: the plan id rides in the `awaiting` payload, as `pfield` does.
 *
 * Only for panel plans. A hand-delivered product already has «📝 راهنمای پس از تحویل», which is a
 * guide APPENDED to what the seller hands over; this one REPLACES the activation message, and the two
 * are deliberately separate columns so neither is read as the other.
 */
class PlanDeliveryTextScreen extends BotScreen
{
    public function show(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $own = DeliveryText::ofPlan($plan);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($own !== null ? '✏️ ویرایش متن' : '✏️ نوشتن متن اختصاصی', callback_data: "pdtextset:{$plan->id}", style: Ui::PRIMARY));
        if ($own !== null) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگشت به متن سراسری', callback_data: "pdtextdel:{$plan->id}", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}"));

        // No parse_mode: the seller's wording is escaped by the outgoing normaliser, and only their
        // premium-emoji tags render — exactly how the customer will see it.
        $context->bot->editMessageText(
            text: "📨 متن تحویل پلن «{$plan->name}»\n".Ui::RULE."\n"
                .($own !== null
                    ? "✅ این پلن متن اختصاصی دارد و به‌جای متن سراسری فرستاده می‌شود:\n\n".$own
                    : "ℹ️ این پلن فعلاً از متن سراسری «پیام فعال‌سازی سرویس» پیروی می‌کند:\n\n".BotText::get($context->tenant, 'purchase_activated'))
                ."\n\n".Ui::RULE."\n"
                ."این متن درست پیش از کانفیگ/لینک اشتراک برای مشتری فرستاده می‌شود.\n"
                ."جای‌نگهدارها:\n".DeliveryText::legend(),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askText(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $this->wizard->arm($context->user(), "pdtext:{$plan->id}");
        $context->bot->editMessageText(
            text: "📨 متن تحویل پلن «{$plan->name}»\n".Ui::RULE."\n"
                ."متن پیامی را بفرستید که پس از خرید این پلن، پیش از کانفیگ به مشتری نشان داده شود.\n"
                ."می‌توانید چند خط بنویسید.\n\n"
                ."جای‌نگهدارها (خودکار پر می‌شوند):\n".DeliveryText::legend()."\n\n"
                .'حداکثر '.number_format(DeliveryText::MAX).' نویسه. «-» = بازگشت به متن سراسری.',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'pdtext' => KEYED_PREMIUM — untrimmed, premium emoji re-attached. */
    public function save(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, (int) $payload);
        if (! $plan) {
            $context->bot->sendMessage(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:plans'));

            return;
        }
        if (trim($text) === '') {
            $this->reask($context, $admin, "pdtext:{$plan->id}", '❌ متن خالی است. متن را بفرستید (یا «-» برای بازگشت به متن سراسری):');

            return;
        }
        if (mb_strlen($text) > DeliveryText::MAX) {
            $this->reask($context, $admin, "pdtext:{$plan->id}", '❌ متن بلندتر از '.number_format(DeliveryText::MAX).' نویسه است. کوتاه‌ترش کنید و دوباره بفرستید:');

            return;
        }

        $plan->update(['activation_text' => trim($text) === '-' ? null : $text]);

        $context->bot->sendMessage(
            text: trim($text) === '-'
                ? '♻️ این پلن دوباره از متن سراسری پیروی می‌کند.'
                : "✅ ذخیره شد.\n".Ui::RULE."\n".$plan->activation_text,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📨 متن تحویل', callback_data: "pdtext:{$plan->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aplan:{$plan->id}")),
        );
    }

    public function reset(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $plan = $this->plan($context, $planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $plan->update(['activation_text' => null]);
        $context->bot->answerCallbackQuery(text: '♻️ به متن سراسری برگشت.');
        $this->show($context, $plan->id);
    }

    /** A panel plan of THIS shop — a pooled product has its own guide and never reaches here. */
    private function plan(BotContext $context, int $id): ?Plan
    {
        return $context->tenant->plans()->where('is_manual', false)->find($id);
    }
}
