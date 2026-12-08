<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\OnboardingGate;
use App\Support\ShopRules;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📜 قوانین ربات» — the terms a customer must accept, written and switched by the seller.
 *
 * One text, so this is a settings screen rather than a collection: write/edit it, see it exactly as a
 * customer will, switch the gate on or off, decide whether an edit asks everyone again, and delete
 * it. See Support\ShopRules for how versions decide who is asked.
 *
 * `settings` scope and requireAdmin (not owner), like the force-join channels it sits beside: a
 * reseller's own bot has its own customers, and may state its own terms to them.
 */
class RulesScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $own = ShopRules::own($context->tenant);
        $inherited = $own['text'] === '' && ShopRules::holder($context->tenant)->id !== $context->tenant->id;
        $hasText = $own['text'] !== '';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $hasText ? '✏️ ویرایش متن قوانین' : '➕ نوشتن متن قوانین',
                callback_data: 'rulesedit',
                style: $hasText ? null : Ui::PRIMARY,
            ));

        if ($hasText) {
            $kb->addRow(InlineKeyboardButton::make(
                ($own['enabled'] ? '🟢' : '🔴').' الزام پذیرش قوانین',
                callback_data: 'rulestoggle',
                style: $own['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))->addRow(InlineKeyboardButton::make(
                ($own['reaccept'] ? '🟢' : '🔴').' پذیرش دوباره پس از ویرایش',
                callback_data: 'rulesreaccept',
            ))->addRow(
                InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'rulesview'),
                InlineKeyboardButton::make('🔁 همه دوباره بپذیرند', callback_data: 'rulesbumpask'),
            )->addRow(InlineKeyboardButton::make('🗑 حذف قوانین', callback_data: 'rulesdelask', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:config'));

        $lines = [
            'مشتری پیش از منوی اصلی و هر خرید، متن قوانین را می‌بیند و با «✅ قوانین را می‌پذیرم» ادامه می‌دهد. '
                .'پذیرش هر مشتری با نسخه و زمانش ثبت می‌شود؛ ادمین‌ها معاف‌اند.',
            '',
            Ui::field('📜', 'متن', $hasText ? '✅ نوشته شده ('.Num::persian((string) mb_strlen($own['text'])).' نویسه)' : ($inherited ? 'از فروشگاه اصلی' : '—')),
            Ui::field('🚦', 'وضعیت', $own['enabled'] && $hasText ? '🟢 فعال' : '🔴 غیرفعال'),
            Ui::field('🔁', 'پذیرش دوباره پس از ویرایش', $own['reaccept'] ? 'بله' : 'خیر'),
        ];
        if ($hasText) {
            $lines[] = Ui::field('🔖', 'نسخهٔ فعلی', Num::persian((string) $own['version']));
            $lines[] = Ui::field('✅', 'پذیرفته‌اند (این نسخه)', Num::persian((string) ShopRules::acceptedCount($context->tenant)).' نفر');
        }
        if ($inherited) {
            $lines[] = '';
            $lines[] = 'ℹ️ تا وقتی متن خودتان را ننوشته‌اید، قوانین فروشگاه اصلی برای مشتریان این ربات اعمال می‌شود.';
        }

        $context->bot->editMessageText(text: Ui::screen('📜 قوانین ربات', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askText(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $this->wizard->arm($context->user(), 'rulestext');
        $context->bot->editMessageText(
            text: Ui::screen('📜 متن قوانین',
                'متن کامل قوانین را در یک پیام بفرستید (حداکثر '.Num::persian((string) ShopRules::MAX_LENGTH).' نویسه).',
                '',
                ShopRules::own($context->tenant)['reaccept']
                    ? 'ℹ️ «پذیرش دوباره پس از ویرایش» روشن است: با ذخیرهٔ متن جدید، همهٔ مشتریان باید دوباره بپذیرند.'
                    : 'ℹ️ «پذیرش دوباره پس از ویرایش» خاموش است: کسانی که قبلاً پذیرفته‌اند دوباره پرسیده نمی‌شوند.',
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `rulestext` (PREMIUM): the text, with any premium emoji the admin typed. */
    public function saveText(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        if ($text === '') {
            $this->reask($context, $admin, 'rulestext', '❌ متن خالی است. متن قوانین را بفرستید:');

            return;
        }
        if (mb_strlen($text) > ShopRules::MAX_LENGTH) {
            $this->reask($context, $admin, 'rulestext', '❌ متن بیش از '.Num::persian((string) ShopRules::MAX_LENGTH).' نویسه است. کوتاه‌ترش کنید و دوباره بفرستید:');

            return;
        }

        $first = ShopRules::own($context->tenant)['text'] === '';
        $config = ShopRules::saveText($context->tenant, $text);
        // The first text switches the gate on: writing rules and then hunting for a second switch to
        // make them mean anything is the step every seller would miss.
        if ($first) {
            $config = ShopRules::setEnabled($context->tenant, true);
        }

        $context->bot->sendMessage(
            text: '✅ قوانین ذخیره شد (نسخهٔ '.Num::persian((string) $config['version']).').'
                .($config['enabled'] ? '' : "\n⚠️ الزام پذیرش خاموش است؛ برای اعمال، آن را روشن کنید."),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'rulesview'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:rules')),
        );
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $own = ShopRules::own($context->tenant);
        if (! $own['enabled'] && ($why = ShopRules::cannotEnable($context->tenant)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        ShopRules::setEnabled($context->tenant, ! $own['enabled']);
        $this->index($context);
    }

    public function toggleReaccept(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        ShopRules::setReaccept($context->tenant, ! ShopRules::own($context->tenant)['reaccept']);
        $this->index($context);
    }

    /** The gate exactly as a customer sees it, as a new message — its button inert for an admin. */
    public function preview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $own = ShopRules::own($context->tenant);
        if ($own['text'] === '') {
            $context->bot->answerCallbackQuery(text: 'متنی برای نمایش نیست.', show_alert: true);

            return;
        }

        $pending = ['rules' => ['text' => $own['text'], 'version' => $own['version']], 'channels' => []];
        $context->bot->sendMessage(
            text: OnboardingGate::text($pending),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:rules')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function confirmBump(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🔁 پذیرش دوباره',
                'نسخهٔ قوانین یکی بالا می‌رود و همهٔ مشتریان (حتی کسانی که قبلاً پذیرفته‌اند) پیش از ادامه باید دوباره بپذیرند. مطمئنید؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، همه دوباره بپذیرند', callback_data: 'rulesbumpok', style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:rules')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function bump(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (ShopRules::own($context->tenant)['text'] === '') {
            $context->bot->answerCallbackQuery(text: 'ابتدا متن قوانین را بنویسید.', show_alert: true);

            return;
        }
        ShopRules::bump($context->tenant);
        $context->bot->answerCallbackQuery(text: '✅ همه باید دوباره بپذیرند.');
        $this->index($context);
    }

    public function confirmDelete(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف قوانین', 'متن قوانین پاک و الزام پذیرش خاموش می‌شود. مطمئنید؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: 'rulesdelok', style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:rules')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        ShopRules::clear($context->tenant);
        $context->bot->answerCallbackQuery(text: 'قوانین حذف شد 🗑');
        $this->index($context);
    }
}
