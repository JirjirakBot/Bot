<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\TopUpTier;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\TopUpPrice;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🪜 قیمت پلکانی افزایش حجم و زمان» — brackets for the extra gigabytes and days a customer buys on a
 * service they already have.
 *
 * A bracket says «from N units, every unit costs P»: the biggest bracket at or below what was bought
 * sets the unit price for the WHOLE purchase (TopUpPrice::perGbFor), which is how a seller expresses
 * «۵۰ گیگ به بالا ارزان‌تر». A shop with no brackets keeps its one flat price; a server with its own
 * price keeps that too. Adding a bracket at a size that already has one replaces its price rather
 * than creating a second answer for the same quantity.
 *
 * Owner-only like the custom-service price list beside it: it is a price list, and a reseller's bot
 * quotes its owner's.
 */
class TopUpTierScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $kb = InlineKeyboardMarkup::make();
        $lines = [];
        foreach (TopUpTier::KINDS as $kind => $label) {
            $unit = $kind === TopUpTier::GB ? 'گیگ' : 'روز';
            $flat = $kind === TopUpTier::GB ? TopUpPrice::perGb($context->tenant) : TopUpPrice::perDay($context->tenant);
            $lines[] = "▫️ {$label}: قیمت پایه هر {$unit} ".number_format($flat).' تومان';
            foreach (TopUpPrice::brackets($context->tenant, $kind) as $tier) {
                $kb->addRow(InlineKeyboardButton::make(
                    '🗑 '.$label.' ≥ '.Num::persian((string) $tier->min_qty).' '.$unit.' · '.number_format($tier->unit_price),
                    callback_data: "tpbrkdelask:{$tier->id}",
                ));
            }
        }
        $kb->addRow(
            InlineKeyboardButton::make('➕ پلهٔ حجم', callback_data: 'tpbrkadd:gb'),
            InlineKeyboardButton::make('➕ پلهٔ زمان', callback_data: 'tpbrkadd:days'),
        );
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:values'));

        $context->bot->editMessageText(
            text: Ui::screen('🪜 قیمت پلکانی افزایش حجم و زمان',
                'از یک مقدار به بالا، قیمت هر واحد برای کل خرید ارزان‌تر می‌شود.',
                '',
                ...[...$lines, '', 'ℹ️ بدون پله، همان قیمت پایه (از «قیمت‌های پایه») اعمال می‌شود. سروری که قیمت اختصاصی خودش را دارد، پله‌ها را نمی‌گیرد. برای حذف یک پله روی آن بزنید.'],
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function addStart(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (! isset(TopUpTier::KINDS[$kind])) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['topup_tier_wizard' => ['kind' => $kind]])]);
        $unit = $kind === TopUpTier::GB ? 'گیگ' : 'روز';
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'tpbrkmin',
            "🪜 پلهٔ جدید ({$unit}) — از چند {$unit} به بالا اعمال شود؟ عدد را بفرستید (مثلاً ۵۰):",
            1,
            2,
            edit: true,
        );
    }

    public function saveMin(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        $kind = (string) ($admin->meta['topup_tier_wizard']['kind'] ?? '');
        if (! isset(TopUpTier::KINDS[$kind])) {
            $this->expired($context);

            return;
        }
        $min = Num::intOrNull($input);
        if ($min === null || $min < 1 || $min > 1_000_000) {
            $this->reask($context, $admin, 'tpbrkmin', 'یک عدد صحیح بین ۱ و ۱٬۰۰۰٬۰۰۰ بفرستید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['topup_tier_wizard' => ['kind' => $kind, 'min' => $min]])]);
        $unit = $kind === TopUpTier::GB ? 'گیگ' : 'روز';
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'tpbrkprice',
            "🪜 پلهٔ جدید — قیمت هر {$unit} (تومان) برای خریدهای ".Num::persian((string) $min)." {$unit} و بیشتر را بفرستید:",
            2,
            2,
        );
    }

    public function savePrice(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        $wizard = $admin->meta['topup_tier_wizard'] ?? [];
        $kind = (string) ($wizard['kind'] ?? '');
        $min = (int) ($wizard['min'] ?? 0);
        if (! isset(TopUpTier::KINDS[$kind]) || $min < 1) {
            $this->expired($context);

            return;
        }
        // Zero is a real price (a free bracket is a gift the seller chose), but «abc» is not zero.
        $price = Num::intOrNull($input);
        if ($price === null || $price > 1_000_000_000) {
            $this->reask($context, $admin, 'tpbrkprice', 'قیمت را به عدد بفرستید (تومان):');

            return;
        }

        TopUpTier::updateOrCreate(
            ['tenant_id' => $context->tenant->id, 'kind' => $kind, 'min_qty' => $min],
            ['unit_price' => $price],
        );
        AuditLog::record($context->tenant->id, 'topup_tier.set', (int) $admin->telegram_id, $context->tenant, ['kind' => $kind, 'min_qty' => $min, 'unit_price' => $price]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: '✅ پله ذخیره شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🪜 قیمت پلکانی', callback_data: 'admin:tptiers')),
        );
    }

    /** «🗑» asks first: a bracket is a price somebody typed with a customer's invoice depending on it. */
    public function deleteAsk(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $tier = TopUpTier::where('tenant_id', $context->tenant->id)->find($id);
        if (! $tier) {
            $context->bot->answerCallbackQuery(text: 'این پله پیدا نشد.', show_alert: true);

            return;
        }
        $unit = $tier->kind === TopUpTier::GB ? 'گیگ' : 'روز';
        $context->bot->editMessageText(
            text: 'پلهٔ «از '.Num::persian((string) $tier->min_qty)." {$unit} به بالا، هر {$unit} ".number_format($tier->unit_price)." تومان» حذف شود؟\nبعد از حذف، آن خریدها به پلهٔ پایین‌تر یا قیمت پایه برمی‌گردند.",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "tpbrkdel:{$tier->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('انصراف', callback_data: 'admin:tptiers')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        // The id comes from callback data, so the tenant clause is the only scoping.
        $tier = TopUpTier::where('tenant_id', $context->tenant->id)->find($id);
        if ($tier) {
            AuditLog::record($context->tenant->id, 'topup_tier.deleted', (int) $context->user()->telegram_id, $context->tenant, ['kind' => $tier->kind, 'min_qty' => $tier->min_qty]);
            $tier->delete();
        }
        $context->bot->answerCallbackQuery(text: 'پله حذف شد.');
        $this->index($context);
    }

    private function expired(BotContext $context): void
    {
        $context->bot->sendMessage(
            text: 'نشست منقضی شد. دوباره از «قیمت پلکانی» شروع کنید.',
            reply_markup: $this->backTo('admin:tptiers'),
        );
    }
}
