<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\ResellerCredit;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * A reseller's own admin home — and the screen that unblocks the rest of the migration.
 *
 * The `owner` guard refuses a reseller by DRAWING this menu rather than popping an alert, because a
 * reseller reaching for the owner's catalog is being redirected, not told off. While this lived as a
 * static method on BotHandlers, no screen could use that guard: BotScreen would have had to depend on
 * BotHandlers, which composes every screen. Migrating it first is what lets the ~30 owner-guarded
 * admin domains follow — see BotScreen::requireOwner(), which resolves this from the container so the
 * dependency is deferred rather than circular.
 *
 * It shows what a reseller actually controls: their credit, buying from the owner's catalog against
 * it, their own receipts and stats, their own payment rails and branding. Everything the OWNER owns —
 * the catalog, the panels, retail pricing — is deliberately absent.
 */
class ResellerMenuScreen extends BotScreen
{
    public function show(BotContext $context): void
    {
        // Any admin of this sub-bot may see it; there is no narrower scope, because this IS the
        // reseller's whole administrative surface.
        if (! $this->requireAdmin($context)) {
            return;
        }

        $reseller = $this->reseller($context);

        // Receipts waiting on a human. Surfaced as a count on the button because an unreviewed
        // card payment is a customer who has paid and is waiting.
        $pending = Payment::where('tenant_id', $context->tenant->id)
            ->whereIn('rail', Payment::REVIEWED_RAILS)
            ->awaitingReview()
            ->count();

        $context->bot->editMessageText(
            text: $this->body($reseller, ResellerCredit::topUpUrl($context->tenant) !== null),
            reply_markup: $this->keyboard($pending, ResellerCredit::topUpUrl($context->tenant), $context->tenant),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The reseller record behind this sub-bot.
     *
     * Keyed on the sub-tenant rather than on the person: their Reseller row belongs to the parent
     * seller's tenant, so `$user->reseller` is null inside their own bot.
     */
    private function reseller(BotContext $context): ?Reseller
    {
        return $context->isReseller()
            ? Reseller::owning($context->tenant)
            : null;
    }

    private function body(?Reseller $reseller, bool $hasTopUp = false): string
    {
        $credit = $reseller ? number_format((int) $reseller->credit) : '0';

        // The debt ceiling is an advanced-tier feature, so it is only mentioned when they have one.
        $ceiling = $reseller?->isAdvanced() && (int) $reseller->credit_ceiling > 0
            ? '🧾 سقف بدهی: '.number_format((int) $reseller->credit_ceiling)." تومان\n"
            : '';

        return "🤝 مدیریت نمایندگی\n━━━━━━━━━━━━━━\n"
            ."💳 اعتبار شما: {$credit} تومان\n{$ceiling}"
            ."\nشما سرویس‌ها را از کاتالوگ فروشنده اصلی می‌سازید؛ هزینه از اعتبار شما کسر می‌شود."
            // Only when the button is there — without a parent bot to link to there is nothing to tap.
            .($hasTopUp ? "\nبرای شارژ اعتبار، به «🛒 فروش» و «💳 شارژ اعتبار» بروید." : '');
    }

    /** The four groups of the reseller's menu, in the order they are drawn. */
    public const GROUPS = [
        'sales' => ['🛒 فروش', 'خرید از اعتبار، مشتریان، پلن‌ها، قیمت و آمار'],
        'pay' => ['💳 پرداخت', 'رسیدها، کارت‌به‌کارت و درگاه'],
        'promo' => ['📣 تبلیغ', 'کد تخفیف، دعوت دوستان و پیام همگانی'],
        'settings' => ['⚙️ تنظیمات', 'تحویل، قوانین، کانال‌ها، اعلان‌ها، برند و پشتیبانی'],
    ];

    private function keyboard(int $pending, ?string $topUpUrl = null, ?Tenant $tenant = null): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make("📥 رسیدهای در انتظار ({$pending})", callback_data: 'admin:requests'));
        foreach (self::GROUPS as $key => [$label]) {
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "rgrp:{$key}"));
        }

        return $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));
    }

    /**
     * One of the four groups, drawn as its own screen. Every row keeps the callback it had on the old
     * flat menu, so the screens behind them are untouched.
     */
    public function group(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }
        if (! isset(self::GROUPS[$key]) || $context->tenant->type !== 'reseller') {
            $context->bot->answerCallbackQuery(text: 'این بخش پیدا نشد.', show_alert: true);

            return;
        }

        $tenant = $context->tenant;
        $topUpUrl = ResellerCredit::topUpUrl($tenant);
        $kb = InlineKeyboardMarkup::make();

        switch ($key) {
            case 'sales':
                $kb->addRow(InlineKeyboardButton::make('🛒 خرید سرویس (از اعتبار)', callback_data: 'rbuy'));
                // Paid in the shop's bot, so it is a link there (ResellerCredit).
                if ($topUpUrl !== null) {
                    $kb->addRow(InlineKeyboardButton::make('💳 شارژ اعتبار', url: $topUpUrl));
                }
                $kb->addRow(
                    InlineKeyboardButton::make('👥 مشتریان من', callback_data: 'rcu'),
                    InlineKeyboardButton::make('📦 پلن‌ها و ترتیب', callback_data: 'rcat'),
                )->addRow(
                    InlineKeyboardButton::make('💰 قیمت‌گذاری من', callback_data: 'rprice'),
                    InlineKeyboardButton::make('📈 آمار فروش', callback_data: 'admin:stats'),
                )->addRow(
                    InlineKeyboardButton::make('🎫 تیکت‌ها', callback_data: 'admin:tickets'),
                    InlineKeyboardButton::make('🎖 سطح و محدودیت‌ها', callback_data: 'reseller:limits'),
                );
                break;
            case 'pay':
                $kb->addRow(InlineKeyboardButton::make('📥 رسیدهای در انتظار', callback_data: 'admin:requests'))
                    ->addRow(
                        InlineKeyboardButton::make('💳 کارت‌به‌کارت', callback_data: 'admin:paycard'),
                        InlineKeyboardButton::make('🏦 درگاه آنلاین', callback_data: 'admin:gateway'),
                    );
                break;
            case 'promo':
                $kb->addRow(InlineKeyboardButton::make('🎟 کدهای تخفیف من', callback_data: 'admin:discounts'))
                    // The referral programme of THIS bot: its settings screen edits the sub-tenant's own branding.
                    ->addRow(InlineKeyboardButton::make('🫂 دعوت دوستان', callback_data: 'admin:referral'))
                    ->addRow(InlineKeyboardButton::make('📢 پیام همگانی', callback_data: 'admin:broadcast'));
                // The bot's own switch, read on THIS tenant everywhere a test is offered or claimed, so
                // flipping it here closes the entry, the callback and the API together.
                $kb->addRow(Switches::button($tenant, 'trial', '🎁 تست رایگان'));
                break;
            case 'settings':
                $kb->addRow(
                    InlineKeyboardButton::make('🧰 تحویل و امکانات', callback_data: 'admin:settings'),
                    InlineKeyboardButton::make('🔗 کانال‌های اجباری', callback_data: 'admin:channels'),
                )->addRow(
                    InlineKeyboardButton::make('📜 قوانین ربات', callback_data: 'admin:rules'),
                    InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'),
                )->addRow(
                    InlineKeyboardButton::make('✏️ نام برند فروشگاه', callback_data: 'reseller:brand'),
                    InlineKeyboardButton::make('🆘 آیدی پشتیبانی', callback_data: 'setval:support'),
                )->addRow(InlineKeyboardButton::make('📦 خروجی کامل اطلاعات', callback_data: 'admin:dataexport'));
                break;
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        [$title, $blurb] = self::GROUPS[$key];
        $context->bot->editMessageText(text: Ui::screen($title, $blurb), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }
}
