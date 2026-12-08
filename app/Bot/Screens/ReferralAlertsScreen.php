<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ReferralAlert;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\ReferralAlerts;
use App\Support\ShopAnalytics;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🚨 هشدار دعوت مشکوک» — the open alerts, each with the referrer's file and «✅ بررسی شد», the switch,
 * and the four thresholds. Behind the marketing scope, like the referral settings it sits under.
 * See Support\ReferralAlerts for what is detected and why it never acts on its own.
 */
class ReferralAlertsScreen extends BotScreen
{
    /** field => [button label, prompt title, hint, unit] */
    private const FIELDS = [
        'burst_count' => ['⚡ تعداد هجوم', 'تعداد عضو تازه برای هشدار هجوم', 'اگر از لینک یک نفر این تعداد عضو تازه در بازهٔ زیر بیاید، هشدار می‌دهیم.', 'نفر'],
        'burst_minutes' => ['⏱ بازهٔ هجوم', 'بازهٔ هشدار هجوم', 'آن تعداد عضو در چند دقیقه مشکوک است؟', 'دقیقه'],
        'idle_count' => ['💤 تعداد بی‌خرید', 'تعداد دعوت‌شدهٔ بی‌خرید برای هشدار', 'اگر از لینک یک نفر این تعداد عضو بیاید و هیچ‌کدام خرید نکنند، هشدار می‌دهیم.', 'نفر'],
        'idle_days' => ['📅 بازهٔ بی‌خرید', 'بازهٔ هشدار بی‌خرید', 'دعوت‌شده‌های چند روز اخیر شمرده شوند؟', 'روز'],
    ];

    private const LIST = 10;

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $tenant = $context->tenant;
        $s = ReferralAlerts::forTenant($tenant);
        $open = ReferralAlert::where('tenant_id', $tenant->id)->where('status', ReferralAlert::OPEN)
            ->with('referrer')->latest('id')->limit(self::LIST)->get();
        $total = ReferralAlert::where('tenant_id', $tenant->id)->where('status', ReferralAlert::OPEN)->count();

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            $s['enabled'] ? '🟢 تشخیص دعوت مشکوک روشن' : '🔴 تشخیص دعوت مشکوک خاموش',
            callback_data: 'refalerttoggle',
            style: $s['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
        ));
        foreach ($open as $a) {
            $kb->addRow(
                InlineKeyboardButton::make('👤 '.Ui::label(ShopAnalytics::personLabel($a->referrer), 24), callback_data: 'auser:'.$a->referrer_id),
                InlineKeyboardButton::make('✅ بررسی شد', callback_data: 'refalertok:'.$a->id),
            );
        }
        $kb->addRow(
            InlineKeyboardButton::make(self::FIELDS['burst_count'][0].': '.Num::persian((string) $s['burst_count']), callback_data: 'refalertset:burst_count'),
            InlineKeyboardButton::make(self::FIELDS['burst_minutes'][0].': '.Num::persian((string) $s['burst_minutes']), callback_data: 'refalertset:burst_minutes'),
        )->addRow(
            InlineKeyboardButton::make(self::FIELDS['idle_count'][0].': '.Num::persian((string) $s['idle_count']), callback_data: 'refalertset:idle_count'),
            InlineKeyboardButton::make(self::FIELDS['idle_days'][0].': '.Num::persian((string) $s['idle_days']), callback_data: 'refalertset:idle_days'),
        )->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:referral'));

        $lines = $open->isEmpty()
            ? ['✅ هشدار بازی نیست.']
            : $open->map(fn (ReferralAlert $a) => '• '.ShopAnalytics::personLabel($a->referrer).' — '.ReferralAlerts::describe($a).' · '.Jalali::dateTime($a->created_at))->all();
        if ($total > self::LIST) {
            $lines[] = '… و '.Num::persian((string) ($total - self::LIST)).' هشدار دیگر';
        }

        $footer = 'ℹ️ فقط هشدار است: هیچ پاداشی نگه داشته یا برگردانده نمی‌شود و کسی خودکار مسدود نمی‌شود.'
            .(Switches::enabled($context->tenant, ReferralAlerts::SWITCH) ? '' : "\n⚠️ پیام هشدار به ادمین‌ها در «🔔 اعلان‌ها» خاموش است؛ هشدارها فقط همین‌جا دیده می‌شوند.");

        $context->bot->editMessageText(
            text: Ui::screen('🚨 هشدار دعوت مشکوک', ...[
                'وقتی لینک دعوت یک نفر شبیه مزرعهٔ حساب می‌شود، خبر می‌دهیم:',
                '⚡ هجوم: '.Num::persian((string) $s['burst_count']).' عضو تازه در '.Num::persian((string) $s['burst_minutes']).' دقیقه',
                '💤 بی‌خرید: '.Num::persian((string) $s['idle_count']).' دعوت‌شده در '.Num::persian((string) $s['idle_days']).' روز، بدون هیچ خرید',
                '',
                ...$lines,
                '',
                $footer,
            ]),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $now = ! ReferralAlerts::forTenant($context->tenant)['enabled'];
        ReferralAlerts::save($context->tenant, ['enabled' => $now]);
        AuditLog::record($context->tenant->id, 'referral_alerts.toggled', (int) $context->bot->userId(), $context->tenant, ['enabled' => $now]);
        $context->bot->answerCallbackQuery(text: $now ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    /** «✅ بررسی شد» — only an open alert of this shop moves; false when there was nothing to move. */
    public static function markReviewed(Tenant $tenant, int $id, int $by): bool
    {
        $done = ReferralAlert::where('tenant_id', $tenant->id)->whereKey($id)->where('status', ReferralAlert::OPEN)
            ->update(['status' => ReferralAlert::REVIEWED, 'reviewed_by' => $by, 'reviewed_at' => now()]);
        if ($done) {
            AuditLog::record($tenant->id, 'referral_alert.reviewed', $by, $tenant, ['alert_id' => $id]);
        }

        return (bool) $done;
    }

    public function review(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $done = self::markReviewed($context->tenant, $id, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(text: $done ? 'ثبت شد ✅' : 'این هشدار قبلاً بررسی شده بود.');
        $this->index($context);
    }

    public function askField(BotContext $context, string $field): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! isset(self::FIELDS[$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }
        [, $title, $hint, $unit] = self::FIELDS[$field];
        [$min, $max] = ReferralAlerts::BOUNDS[$field];
        $now = ReferralAlerts::forTenant($context->tenant)[$field];

        $this->ask($context, $context->user(), "refalertfield:{$field}",
            Ui::screen('✏️ '.$title,
                Ui::field('📌', 'مقدار فعلی', Num::persian((string) $now).' '.$unit),
                '',
                $hint,
                '',
                'عددی بین '.Num::persian((string) $min).' و '.Num::persian((string) $max).' بفرستید:',
            ),
            edit: true,
        );
    }

    public function saveField(BotContext $context, BotUser $admin, string $field, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id) || ! isset(self::FIELDS[$field])) {
            return;
        }
        [$min, $max] = ReferralAlerts::BOUNDS[$field];
        $number = Num::intOrNull($value);
        if ($number === null || $number < $min || $number > $max) {
            $this->reask($context, $admin, "refalertfield:{$field}",
                '❌ عدد باید بین '.Num::persian((string) $min).' و '.Num::persian((string) $max).' باشد. دوباره بفرستید:');

            return;
        }

        ReferralAlerts::save($context->tenant, [$field => $number]);
        AuditLog::record($context->tenant->id, 'referral_alerts.changed', (int) $admin->telegram_id, $context->tenant, [$field => $number]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo('refalerts', '🔙 بازگشت'));
    }
}
