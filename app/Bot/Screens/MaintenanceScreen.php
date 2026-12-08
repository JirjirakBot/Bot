<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Jalali;
use App\Support\MaintenanceSettings;
use App\Support\Ui;
use App\Support\When;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Telling customers the shop is down before they find out by failing to buy.
 *
 * A window with both ends and a message. Both ends, not just a start: an open-ended «we are down»
 * that somebody forgets to clear is worse than the outage, because it keeps turning away customers
 * after service returns. The end is what makes the notice expire on its own.
 *
 * The times are parsed by Support\When, which round-trips the format rather than trusting Carbon —
 * «2026-02-31 20:00» silently becomes March otherwise, and a maintenance window on a day that does
 * not exist is one nobody can explain afterwards.
 */
class MaintenanceScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $m = MaintenanceSettings::forTenant($context->tenant);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($m['active'] ? '🔄 تعریف مجدد تعمیرات' : '➕ تعریف تعمیرات', callback_data: 'mtnew'));
        if ($m['active']) {
            $kb->addRow(InlineKeyboardButton::make('🗑 لغو تعمیرات', callback_data: 'mtclear', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:tools'));

        if ($m['active'] && $m['starts_at'] && $m['ends_at']) {
            $status = ! $m['announced_start'] ? '🟡 زمان‌بندی‌شده' : (! $m['announced_end'] ? '🟢 در حال اجرا' : '⚪️ پایان‌یافته');
            // Shown on the shop's own calendar, not as the raw «2026-07-25 02:00:00» that came out of
            // storage — seconds and all, in a calendar the seller does not schedule their week in.
            $text = "🛠 تعمیرات برنامه‌ریزی‌شده\n━━━━━━━━━━━━━━\n"
                ."وضعیت: {$status}\n"
                .'شروع: '.Jalali::dateTime($m['starts_at'])."\n"
                .'پایان: '.Jalali::dateTime($m['ends_at'])."\n\n"
                .$m['message'];
        } else {
            $text = "🛠 تعمیرات برنامه‌ریزی‌شده\n━━━━━━━━━━━━━━\nیک بازه تعمیرات تعریف کنید؛ در شروع و پایان به‌صورت خودکار به همه کاربران اطلاع داده می‌شود و روی «وضعیت سرویس‌ها» بنر نمایش داده می‌شود.";
        }
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['maintenance_wizard' => []])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'mtstart', "🛠 تعریف تعمیرات\n━━━━━━━━━━━━━━\nزمان شروع را بفرستید — شمسی یا میلادی، هر کدام راحت‌تر است:\n۱۴۰۵/۰۵/۰۳ ۰۲:۰۰\n2026-07-25 02:00", 1, 3, edit: true);
    }

    public function saveStart(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $date = When::parse($value);
        if (! $date) {
            $this->reask($context, $admin, 'mtstart', "تاریخ نامعتبر است. این‌گونه بفرستید:\n۱۴۰۵/۰۵/۰۳ ۰۲:۰۰  یا  2026-07-25 02:00");

            return;
        }
        $wizard = array_merge($admin->meta['maintenance_wizard'] ?? [], ['starts_at' => $date->toDateTimeString()]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['maintenance_wizard' => $wizard])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'mtend', "🛠 تعریف تعمیرات\nزمان پایان را با همان قالب بفرستید:", 2, 3);
    }

    public function saveEnd(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $date = When::parse($value);
        $startRaw = (string) ($admin->meta['maintenance_wizard']['starts_at'] ?? '');
        $start = $startRaw !== '' ? Carbon::parse($startRaw) : null;
        if (! $date || ! $start || $date->lte($start)) {
            $this->reask($context, $admin, 'mtend', 'زمان پایان باید بعد از شروع باشد. دوباره بفرستید:');

            return;
        }
        $wizard = array_merge($admin->meta['maintenance_wizard'] ?? [], ['ends_at' => $date->toDateTimeString()]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['maintenance_wizard' => $wizard])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'mtmsg', "🛠 تعریف تعمیرات\nمتن اطلاعیه تعمیرات را بفرستید:", 3, 3);
    }

    public function saveMessage(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $value = trim($value);
        $wizard = $admin->meta['maintenance_wizard'] ?? [];
        if ($value === '') {
            $this->reask($context, $admin, 'mtmsg', 'متن خالی است. دوباره بفرستید:');

            return;
        }
        if (empty($wizard['starts_at']) || empty($wizard['ends_at'])) {
            $context->bot->sendMessage(
                text: "اطلاعات این اعلان کامل نیست، پس ذخیره نشد.\n"
                    .'دوباره از ابتدا بسازید و مراحل را پشت‌هم کامل کنید.',
                reply_markup: $this->backTo('admin:maintenance'),
            );

            return;
        }
        MaintenanceSettings::save($context->tenant, [
            'active' => true,
            'starts_at' => $wizard['starts_at'],
            'ends_at' => $wizard['ends_at'],
            'message' => mb_substr($value, 0, 800),
            'announced_start' => false,
            'announced_end' => false,
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['maintenance_wizard' => null])]);
        AuditLog::record($context->tenant->id, 'maintenance.scheduled', (int) $admin->telegram_id, $context->tenant);
        $context->bot->sendMessage(text: '✅ تعمیرات ثبت شد و در زمان شروع به کاربران اطلاع داده می‌شود.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:maintenance')));
    }

    public function clear(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        MaintenanceSettings::clear($context->tenant);
        $context->bot->answerCallbackQuery(text: 'تعمیرات لغو شد.');
        $this->index($context);
    }

    // ── Sharing detection (اشتراک‌گذاری سرویس) ──────────────────────────

}
