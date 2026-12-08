<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\BulkServiceGiftJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Giving every customer in a segment extra days or gigabytes at once.
 *
 * The apology button. A shop that had an outage owes its customers something, and doing it one
 * service at a time is a job nobody finishes — so this takes a segment, a kind, and an amount, and
 * runs.
 *
 * ── It confirms with a headcount, because it cannot be undone ───────────────────────────────
 *
 * There is no «take it back» for traffic already granted, so the last step states how many people
 * this will reach before anything happens. A wizard that ran on the fourth tap would eventually
 * gift a month of service to every customer of a shop whose admin misread the segment.
 */
class BulkGiftScreen extends BotScreen
{
    /** Step 1 — who gets the gift: everyone, or one server's customers. */
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $total = BulkServiceGiftJob::targets($context->tenant, 'all')->count();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make("🌐 همه سرویس‌ها ({$total})", callback_data: 'bgscope:all'));

        foreach ($context->tenant->panels()->where('status', 'active')->orderBy('id')->get() as $panel) {
            $count = BulkServiceGiftJob::targets($context->tenant, (string) $panel->id)->count();
            $kb->addRow(InlineKeyboardButton::make("🖥 {$panel->name} ({$count})", callback_data: "bgscope:{$panel->id}"));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: "🎊 افزایش گروهی حجم و زمان\n━━━━━━━━━━━━━━\n"
                ."به سرویس‌های فعال مشتریان، هم حجم (گیگ) و هم زمان (روز) اضافه هدیه بدهید — روی همه پنل‌ها یا فقط یک پنل. هر بار یکی را انتخاب می‌کنید و مقدارش را می‌نویسید.\n\n"
                ."ℹ️ سرویس‌های تست، کانفیگ‌های اضطراری، سرویس‌های آماده (بدون پنل) و کاربران مسدود شامل هدیه نمی‌شوند.\n\n"
                .'دامنه هدیه را انتخاب کنید:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 2 — volume or time. */
    public function pickScope(BotContext $context, string $scope): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $panel = $scope === 'all' ? null : $context->tenant->panels()->find((int) $scope);
        if ($scope !== 'all' && ! $panel) {
            $context->bot->answerCallbackQuery(text: 'پنل نامعتبر است.', show_alert: true);

            return;
        }
        $label = $panel ? "پنل «{$panel->name}»" : 'همه پنل‌ها';

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null,
            'bulkgift_wizard' => ['scope' => $scope, 'scope_label' => $label],
        ])]);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('📊 حجم اضافه (گیگ)', callback_data: 'bgkind:gb'),
                InlineKeyboardButton::make('📅 زمان اضافه (روز)', callback_data: 'bgkind:days'),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:bulkgift'));

        $context->bot->editMessageText(
            text: "🎊 افزایش گروهی حجم و زمان (۲ از ۳)\n━━━━━━━━━━━━━━\n🎯 دامنه: {$label}\n\nنوع هدیه را انتخاب کنید:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 3 — how much. */
    public function pickKind(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }
        if (! in_array($kind, BulkServiceGiftJob::KINDS, true)) {
            $context->bot->answerCallbackQuery(text: 'نوع هدیه نامعتبر است.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $wizard = $admin->meta['bulkgift_wizard'] ?? null;
        if (! is_array($wizard) || ! isset($wizard['scope'])) {
            $context->bot->answerCallbackQuery(text: 'ابتدا دامنه هدیه را انتخاب کنید.', show_alert: true);
            $this->index($context);

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => 'bulkgiftamount',
            'bulkgift_wizard' => array_merge($wizard, ['kind' => $kind]),
        ])]);

        $prompt = $kind === 'gb'
            ? 'چند گیگابایت به هر سرویس اضافه شود؟ (۱ تا ۱۰۰۰)'
            : 'چند روز به هر سرویس اضافه شود؟ (۱ تا ۳۶۵)';

        $context->bot->editMessageText(
            text: "🎊 افزایش گروهی حجم و زمان (۳ از ۳)\n━━━━━━━━━━━━━━\n🎯 دامنه: {$wizard['scope_label']}\n\n{$prompt}",
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Typed amount → a confirmation screen stating exactly what will happen, to how many people. */
    public function saveAmount(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['bulkgift_wizard'] ?? null;
        if (! is_array($wizard) || ! isset($wizard['scope'], $wizard['kind'])) {
            $context->bot->sendMessage(text: 'اطلاعات هدیه ناقص است. دوباره از ابتدا شروع کنید.', reply_markup: $this->backTo('admin:bulkgift'));

            return;
        }

        $max = $wizard['kind'] === 'gb' ? 1000 : 365;
        $amount = (int) preg_replace('/\D+/', '', Num::normalize($value));
        if ($amount < 1 || $amount > $max) {
            $this->reask($context, $admin, 'bulkgiftamount', "مقدار نامعتبر است. عددی بین ۱ تا {$max} بفرستید:");

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'bulkgift_wizard' => array_merge($wizard, ['amount' => $amount]),
        ])]);

        $unit = $wizard['kind'] === 'gb' ? 'گیگابایت' : 'روز';
        $count = BulkServiceGiftJob::targets($context->tenant, (string) $wizard['scope'])->count();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید و ارسال هدیه', callback_data: 'bgrun', style: Ui::CONFIRM))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:bulkgift'));

        $context->bot->sendMessage(
            text: "🎊 تأیید افزایش گروهی\n━━━━━━━━━━━━━━\n"
                ."🎯 دامنه: {$wizard['scope_label']}\n"
                ."📦 هدیه هر سرویس: {$amount} {$unit}\n"
                ."👥 تعداد سرویس‌های مشمول: {$count}\n\n"
                .'این هدیه بلافاصله روی پنل اعمال و به مشتریان اطلاع داده می‌شود. مطمئن هستید؟',
            reply_markup: $kb,
        );
    }

    /** Confirmed — hand off to the queue and clear the wizard so the button can't be re-fired. */
    public function run(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $wizard = $admin->meta['bulkgift_wizard'] ?? null;
        if (! is_array($wizard) || ! isset($wizard['scope'], $wizard['kind'], $wizard['amount'])) {
            $context->bot->answerCallbackQuery(text: 'اطلاعات هدیه یافت نشد. دوباره تلاش کنید.', show_alert: true);
            $this->index($context);

            return;
        }

        // Clear FIRST: a double-tap must not queue the campaign twice.
        $meta = $admin->meta ?? [];
        unset($meta['bulkgift_wizard']);
        $meta['awaiting'] = null;
        $admin->update(['meta' => $meta]);

        BulkServiceGiftJob::dispatch(
            $context->tenant->id,
            (string) $wizard['scope'],
            (string) $wizard['kind'],
            (int) $wizard['amount'],
            (int) $admin->telegram_id,
        );
        AuditLog::record($context->tenant->id, 'service.bulk_gift', (int) $context->bot->userId(), $context->tenant, [
            'scope' => $wizard['scope'], 'kind' => $wizard['kind'], 'amount' => $wizard['amount'],
        ]);

        $context->bot->editMessageText(
            text: "⏳ افزایش گروهی آغاز شد.\nپس از پایان، گزارش نتیجه برای شما ارسال می‌شود.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                AdminNav::sectionBack($context->tenant, 'admin:growth'),
            ),
        );
        $context->bot->answerCallbackQuery();
    }
}
