<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\PriceTier;
use App\Models\UserGroup;
use App\Panels\PanelType;
use App\Support\AdminNav;
use App\Support\CustomServiceName;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Stepped per-GB / per-day pricing, by customer group and panel type.
 *
 * These tiers are what a custom-built service costs: PricingService::customPrice() picks the most
 * specific tier at or below the requested volume and charges gb × per-GB + days × per-day, falling back
 * to the shop's flat rates when no tier matches. So a tier is a price list, and the five-step wizard
 * that writes one is the most consequential thing on this screen.
 *
 * ── The guard, which was inconsistent ────────────────────────────────────────────────────────
 *
 * The LIST was owner-guarded while every action on it — add, pick group, pick panel type, delete —
 * was merely admin-guarded. Since the buttons only exist on the owner-only list, a reseller could not
 * reach them by tapping; they could only be reached by replaying a callback, and then only against the
 * reseller's own sub-tenant, where tiers are never read. So nothing was exploitable and nothing usable
 * is being removed — but «you may not see this list, yet may write to it» is not a rule anyone chose,
 * and pricing is the wrong place to leave one lying around. The whole family is owner-guarded now.
 */
class PriceTierScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $tiers = PriceTier::where('tenant_id', $context->tenant->id)->with('group')
            ->orderBy('min_gb')->take(40)->get();
        $custom = $context->tenant->switch('custom_service', false);
        $name = CustomServiceName::of($context->tenant);

        $keyboard = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            ($custom ? '🟢' : '🔴').' '.Ui::label($name, 30).' برای مشتری',
            callback_data: 'admin:toggle:custom_service',
        ));
        // What it is called, where it is built, and the user count — the three settings that sit
        // beside the price list rather than in it. The name is a bot text (CustomServiceName), so
        // its button opens that text's own editor.
        $keyboard->addRow(
            new InlineKeyboardButton('✏️ نام و دکمه', callback_data: 'txtedit:bot:'.CustomServiceName::NAME_KEY),
            new InlineKeyboardButton('🖥 سرورها', callback_data: 'cspanels'),
        );
        $keyboard->addRow(
            new InlineKeyboardButton('👥 تعداد کاربر هنگام خرید', callback_data: 'admin:usercount'),
            // Drawn in its own colour, so the button is its own preview — as on a plan's card.
            new InlineKeyboardButton('🎨 رنگ دکمه', callback_data: 'customcolor', style: CustomServiceName::style($context->tenant)),
        );

        $keyboard->addRow(new InlineKeyboardButton('👥 کاربر اضافه بعد از خرید', callback_data: 'ucntafter'));

        foreach ($tiers as $tier) {
            $group = $tier->group?->name ?? 'همه گروه‌ها';
            $panelType = $tier->panel_type ?: 'همه پنل‌ها';
            $keyboard->addRow(new InlineKeyboardButton(
                "≥{$tier->min_gb}GB · {$group} · {$panelType} · گیگ "
                    .number_format($tier->price_per_gb).' روز '.number_format($tier->price_per_day),
                callback_data: "tierdel:{$tier->id}",
            ));
        }

        // The other half of the custom-build price list: how small and how large a build may be.
        $keyboard->addRow(new InlineKeyboardButton('📏 محدودهٔ حجم و مدت مجاز', callback_data: 'cslimits'));

        $keyboard->addRow(new InlineKeyboardButton('➕ افزودن پله قیمت', callback_data: 'tieradd'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(
            text: "🪜 قیمت‌گذاری پلکانی ({$name})\n".Ui::RULE."\n"
                ."قیمت {$name} = حجم×قیمت‌هرگیگ + روز×قیمت‌هرروزِ نزدیک‌ترین پله (قیمت اختصاصی هر سرور بر پله مقدم است).\n"
                .'برای حذف یک پله روی آن بزنید. بدون پله، از «قیمت هر گیگ/روز» در تنظیمات استفاده می‌شود.',
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── the five-step wizard ─────────────────────────────────────────────

    public function addStart(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->take(20)->get();
        $keyboard = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('♾ همه گروه‌ها', callback_data: 'tiergrp:0'));
        foreach ($groups as $group) {
            $keyboard->addRow(new InlineKeyboardButton($group->name, callback_data: "tiergrp:{$group->id}"));
        }
        $keyboard->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:tiers'));

        $context->bot->editMessageText(
            text: '📊 پله جدید (۱ از ۵) — گروه کاربری هدف را انتخاب کنید:',
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickGroup(BotContext $context, int $groupId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        // 0 is «all groups», stored as null so the tier matches every customer.
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'tier_wizard' => ['group_id' => $groupId > 0 ? $groupId : null],
        ])]);

        $keyboard = new InlineKeyboardMarkup;
        $row = [];
        foreach (PanelType::LABELS as $value => $label) {
            $row[] = new InlineKeyboardButton($label, callback_data: "tierpt:{$value}");
            if (count($row) === 2) {
                $keyboard->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard->addRow(...$row);
        }
        $keyboard->addRow(new InlineKeyboardButton('♾ همه پنل‌ها', callback_data: 'tierpt:any'))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'tieradd'));

        $context->bot->editMessageText(
            text: '📊 پله جدید (۲ از ۵) — نوع پنل را انتخاب کنید:',
            reply_markup: $keyboard,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickPanelType(BotContext $context, string $type): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $admin = $context->user();
        $wizard = array_merge($admin->meta['tier_wizard'] ?? [], [
            'panel_type' => $type === 'any' ? null : $type,
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['tier_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'tiermingb',
            '📊 پله جدید — این پله از چه حجمی به بالا اعمال شود؟ حداقل گیگ را بفرستید (۰ برای همه):',
            3,
            5,
            edit: true,
        );
    }

    public function saveMinGb(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $min = Num::intOrNull($input);
        if ($min === null) {
            $this->retry($context, $admin, 'tiermingb', 'یک عدد بفرستید (۰ برای همهٔ حجم‌ها):');

            return;
        }

        $this->remember($admin, ['min_gb' => $min]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'tierpergb',
            '📊 پله جدید — قیمت هر گیگ (تومان) را بفرستید:',
            4,
            5,
        );
    }

    public function savePerGb(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $perGb = Num::intOrNull($input);
        if ($perGb === null) {
            $this->retry($context, $admin, 'tierpergb', 'قیمت را به عدد بفرستید (۰ اگر بر اساس حجم پول نمی‌گیرید):');

            return;
        }

        $this->remember($admin, ['price_per_gb' => $perGb]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'tierperday',
            '📊 پله جدید — قیمت هر روز (تومان) را بفرستید:',
            5,
            5,
        );
    }

    public function savePerDay(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['tier_wizard'] ?? [];
        if (! isset($wizard['min_gb'], $wizard['price_per_gb'])) {
            $context->bot->sendMessage(
                text: 'نشست منقضی شد. دوباره از «قیمت پلکانی» شروع کنید.',
                reply_markup: $this->backTo('admin:tiers'),
            );

            return;
        }

        // A deliberate 0 is a legitimate price here — a shop may charge purely by volume or purely by
        // duration — so the check has to be about DIGITS, not value. «abc» and «0» were once
        // indistinguishable, and a tier saved at 0 per-GB priced custom services off the day rate alone
        // while showing the same confirmation a real price gets.
        $perDay = Num::intOrNull($input);
        if ($perDay === null) {
            $this->retry($context, $admin, 'tierperday', 'قیمت را به عدد بفرستید (۰ اگر بر اساس روز پول نمی‌گیرید):');

            return;
        }

        PriceTier::create([
            'tenant_id' => $context->tenant->id,
            'group_id' => $wizard['group_id'] ?? null,
            'panel_type' => $wizard['panel_type'] ?? null,
            'min_gb' => (int) $wizard['min_gb'],
            'price_per_gb' => (int) $wizard['price_per_gb'],
            'price_per_day' => $perDay,
        ]);

        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: '✅ پله قیمت اضافه شد.',
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('📊 قیمت پلکانی', callback_data: 'admin:tiers'),
            ),
        );
    }

    public function delete(BotContext $context, int $tierId): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        // The id comes from callback data, so the tenant clause is the only scoping.
        PriceTier::where('tenant_id', $context->tenant->id)->whereKey($tierId)->delete();
        $context->bot->answerCallbackQuery(text: 'پله حذف شد.');
        $this->index($context);
    }

    /** Re-ask a step whose answer was refused, keeping the controls the question had. */
    private function retry(BotContext $context, BotUser $admin, string $state, string $message): void
    {
        $this->wizard->arm($admin, $state);
        $context->bot->sendMessage(text: $message, reply_markup: $this->stepKeyboard($admin));
    }

    /** @param array<string,mixed> $fields */
    private function remember(BotUser $admin, array $fields): void
    {
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'tier_wizard' => array_merge($admin->meta['tier_wizard'] ?? [], $fields),
        ])]);
    }
}
