<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\NotificationSettings;
use App\Support\Num;
use App\Support\StaffQuietHours;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Which alerts a shop sends, and the numbers that trigger them.
 *
 * Two audiences with opposite defaults, which is the whole design. Customer-facing notices ship OFF —
 * a bot that starts messaging people about things they did not ask about is a bot that gets muted,
 * and once muted it cannot deliver the messages that matter either. Admin-facing alerts ship ON,
 * because an operator who is not told their panel is full finds out from customers.
 *
 * The thresholds are separate from the switches for the same reason: «warn me about low stock» is a
 * decision, «warn me below 5» is a number, and folding them together makes turning an alert on
 * require choosing a figure nobody has an opinion about yet.
 */
class NotificationScreen extends BotScreen
{
    /** @var array<string,array{0:string,1:int,2:int}> key => [prompt, min, max] */
    private const NOTIFY_THRESHOLDS = [
        'low_stock_threshold' => ['آستانه موجودی کم را بفرستید (۱ تا ۱۰۰۰):', 1, 1000],
        'capacity_threshold' => ['آستانه ظرفیت را به درصد بفرستید (۵۰ تا ۱۰۰):', 50, 100],
        'ticket_sla_hours' => ['مهلت پاسخ تیکت را به ساعت بفرستید (۱ تا ۱۶۸):', 1, 168],
        'ticket_autoclose_days' => ['تیکتی که این‌قدر روز بی‌حرکت بماند خودکار بسته شود. تعداد روز را بفرستید (۳ تا ۳۶۵)، یا ۰ برای خاموش کردن:', 0, 365],
        'ticket_autoarchive_days' => ['تیکتی که جوابش را داده‌اید و این‌قدر روز بی‌حرکت مانده، بی‌سروصدا به آرشیو برود (بسته نمی‌شود، به مشتری پیامی نمی‌رسد و با پیام تازهٔ او برمی‌گردد). تیکتی که مشتری‌اش منتظر پاسخ است آرشیو نمی‌شود. تعداد روز را بفرستید (۱ تا ۳۶۵)، یا ۰ برای خاموش کردن:', 0, 365],
        'sales_drop_percent' => ['آستانه افت فروش را به درصد بفرستید (۱۰ تا ۱۰۰):', 10, 100],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (Switches::NOTIFY_USER as $key => $label) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
        }
        foreach (Switches::NOTIFY_ADMIN as $key => $label) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
        }
        // «🚧 تعمیرات» is not here: announcing an outage is not a notification setting, it is an
        // outage. It lives in «🧰 ابزارها و نگهداری».
        $kb->addRow(InlineKeyboardButton::make('🎚 آستانه‌ها و مقادیر اعلان‌ها', callback_data: 'admin:notifythresholds'))
            ->addRow(
                InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'),
                InlineKeyboardButton::make('📍 مقصد رسیدها', callback_data: 'ncrcpt'),
            )
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:config'));

        $context->bot->editMessageText(
            text: Ui::screen('🔔 اعلان‌ها',
                'چه خبرهایی فرستاده شود — و به چه کسی.',
                '',
                '👤 گروه اول: پیام‌هایی که به مشتری می‌رسد.',
                '🛡 گروه دوم: هشدارهایی که به شما و ادمین‌ها می‌رسد.',
                '',
                'اعلان‌های مشتری پیش‌فرض خاموش‌اند تا ناخواسته پیام انبوه ارسال نشود؛ هشدارهای مدیریتی پیش‌فرض روشن‌اند.',
                '',
                '👛 تغییر دستی موجودی توسط ادمین همیشه به مشتری اطلاع داده می‌شود؛ این کلید فقط پیام‌های خودکار کیف پول (انتقال بین کاربران، تأیید شارژ کیف پول و تسویهٔ پورسانت همکاری) را کنترل می‌کند.',
                '',
                'ℹ️ «آستانه‌ها» تعیین می‌کند هشدار از چه عددی به بعد فرستاده شود.',
                'ℹ️ «مقصد اعلان‌ها» و «مقصد رسیدها» تعیین می‌کند خبر به پیوی برود یا کانال و تاپیک.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── Numeric thresholds ──────────────────────────────────────────────

    public function thresholds(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $s = NotificationSettings::forTenant($context->tenant);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📉 آستانه موجودی کم: '.$s['low_stock_threshold'], callback_data: 'nfset:low_stock_threshold'))
            ->addRow(InlineKeyboardButton::make('📦 آستانه ظرفیت: '.$s['capacity_threshold'].'٪', callback_data: 'nfset:capacity_threshold'))
            ->addRow(InlineKeyboardButton::make('⏰ مهلت پاسخ تیکت: '.$s['ticket_sla_hours'].' ساعت', callback_data: 'nfset:ticket_sla_hours'))
            ->addRow(InlineKeyboardButton::make('🧹 بستن خودکار تیکت‌های بی‌حرکت: '.($s['ticket_autoclose_days'] > 0 ? $s['ticket_autoclose_days'].' روز' : 'خاموش'), callback_data: 'nfset:ticket_autoclose_days'))
            ->addRow(InlineKeyboardButton::make('🗄 آرشیو خودکار تیکت‌های پاسخ‌داده‌شده: '.($s['ticket_autoarchive_days'] > 0 ? $s['ticket_autoarchive_days'].' روز' : 'خاموش'), callback_data: 'nfset:ticket_autoarchive_days'))
            ->addRow(InlineKeyboardButton::make('📈 آستانه افت فروش: '.$s['sales_drop_percent'].'٪', callback_data: 'nfset:sales_drop_percent'))
            // Quiet hours sit with the thresholds rather than on a screen of their own: both answer
            // «چقدر و کِی به من خبر بده», and a seller tuning one is tuning the other.
            ->addRow(InlineKeyboardButton::make('🌙 ساعات سکوت: '.StaffQuietHours::label($context->tenant), callback_data: 'admin:quiethours'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:notifications'));
        $context->bot->editMessageText(
            text: Ui::screen('🎚 آستانه‌های اعلان',
                'هر هشدار از چه عددی به بعد فرستاده شود.',
                '',
                'روی هر مورد بزنید تا مقدارش را عوض کنید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🌙 ساعات سکوت» — the window in which routine alerts are not sent at all.
     *
     * Two numbers and a switch, because there is nothing else to decide: which hour it starts, which
     * hour it ends, and whether it is on. What is NOT offered is a per-stream choice — an order and a
     * ticket are a person waiting, and a setting that could silence those is a setting somebody will
     * regret at nine the next morning. The screen says so rather than leaving it to be discovered.
     */
    public function quietHours(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $s = StaffQuietHours::forTenant($context->tenant);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $s['enabled'] ? '🔴 خاموش کردن سکوت شبانه' : '🟢 روشن کردن سکوت شبانه',
                callback_data: 'quiettoggle',
            ))
            ->addRow(
                InlineKeyboardButton::make('🌙 شروع: '.Num::persian((string) $s['from']), callback_data: 'quietset:from'),
                InlineKeyboardButton::make('☀️ پایان: '.Num::persian((string) $s['to']), callback_data: 'quietset:to'),
            )
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:notifythresholds'));

        $context->bot->editMessageText(
            text: Ui::screen('🌙 ساعات سکوت',
                'در این بازه، هشدارهای روزمره (موجودی، ظرفیت، سلامت سرور) فرستاده نمی‌شوند.',
                '',
                Ui::field('🌙', 'بازه', StaffQuietHours::label($context->tenant)),
                '',
                '✅ سفارش و تیکت همیشه فرستاده می‌شوند — پشتشان یک آدم منتظر است.',
                'ℹ️ چیزی از بین نمی‌رود: هرچه در این ساعت‌ها پیش بیاید، صبح در «📌 امروز» روی صفحهٔ مدیریت هست.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleQuiet(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $on = ! StaffQuietHours::forTenant($context->tenant)['enabled'];
        StaffQuietHours::save($context->tenant, ['enabled' => $on]);

        $context->bot->answerCallbackQuery(text: $on ? 'سکوت شبانه روشن شد 🌙' : 'سکوت شبانه خاموش شد');
        $this->quietHours($context);
    }

    public function askQuietHour(BotContext $context, string $edge): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! in_array($edge, ['from', 'to'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "quiethour:{$edge}");
        $context->bot->editMessageText(
            text: Ui::screen($edge === 'from' ? '🌙 شروع سکوت' : '☀️ پایان سکوت',
                'ساعت را به عدد بفرستید (۰ تا ۲۳).',
                '',
                'مثلاً ۲۳ برای یازده شب و ۹ برای نه صبح.',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveQuietHour(BotContext $context, BotUser $admin, string $edge, string $value): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'settings')) {
            return;
        }
        if (! in_array($edge, ['from', 'to'], true)) {
            return;
        }

        $hour = Num::intOrNull($value);
        if ($hour === null || $hour < 0 || $hour > 23) {
            $this->reask($context, $admin, "quiethour:{$edge}", '❌ ساعت باید عددی بین ۰ و ۲۳ باشد. دوباره بفرستید:');

            return;
        }

        StaffQuietHours::save($context->tenant, [$edge => $hour]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);

        $context->bot->sendMessage(
            text: '✅ ساعات سکوت: '.StaffQuietHours::label($context->tenant->fresh()),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🌙 ساعات سکوت', callback_data: 'admin:quiethours')),
        );
    }

    public function askThreshold(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! isset(self::NOTIFY_THRESHOLDS[$key])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "notifyset:{$key}");
        $context->bot->editMessageText(text: "🎚 تنظیم آستانه\n━━━━━━━━━━━━━━\n".self::NOTIFY_THRESHOLDS[$key][0], reply_markup: $this->stepKeyboard($admin));
        $context->bot->answerCallbackQuery();
    }

    public function saveThreshold(BotContext $context, BotUser $admin, string $key, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id) || ! isset(self::NOTIFY_THRESHOLDS[$key])) {
            return;
        }
        [, $min, $max] = self::NOTIFY_THRESHOLDS[$key];
        // «Did they type a number at all» is Num::intOrNull's whole job — a hand-rolled
        // `(int) preg_replace(…)` is 0 for «هر عددی», and 0 would be stored as «off» under an
        // «✅ ذخیره شد».
        $number = Num::intOrNull($value);
        if ($number === null || $number < $min || $number > $max) {
            $this->wizard->arm($admin, "notifyset:{$key}");
            $context->bot->sendMessage(text: 'مقدار خارج از محدوده است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        // 1 and 2 are neither «off» nor a sensible idle period: a customer is not silent for a day.
        if ($key === 'ticket_autoclose_days' && $number > 0 && $number < NotificationSettings::AUTOCLOSE_MIN_DAYS) {
            $this->wizard->arm($admin, "notifyset:{$key}");
            $context->bot->sendMessage(text: 'حداقل ۳ روز؛ یا ۰ برای خاموش کردن. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        NotificationSettings::save($context->tenant, [$key => $number]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:notifythresholds')));
    }

    // ── Planned maintenance ─────────────────────────────────────────────
}
