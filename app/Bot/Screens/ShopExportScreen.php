<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ShopExportJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Services\ShopExport\ExportGate;
use App\Services\ShopExport\ExportPackager;
use App\Support\AdminNav;
use App\Support\ExportSchedule;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «📦 خروجی کامل اطلاعات» — everything the shop owns, as a ZIP in the owner's chat.
 *
 * ── Who may ─────────────────────────────────────────────────────────────────────────────────
 *
 * The file is every customer's phone number and the shop's whole sales history, so this is the
 * shop OWNER's, and a full admin's at that: a scoped admin given «settings» to edit texts must not
 * be able to walk out with the customer list. In a reseller's own bot the owner is the reseller, and
 * the export they get is their bot's own data (Services\ShopExport\ShopExporter) — so there the
 * full-admin check is the whole guard, since requireOwner() would send them to their menu.
 *
 * ── The flow ────────────────────────────────────────────────────────────────────────────────
 *
 *   index (what is and is not included) → «📦 ساخت خروجی» → confirm
 *     → «✅ بله، بساز»                   → ⏳ message, job queued
 *     → «🔐 با رمز فایل» → password step → ⏳ message, job queued
 *                            («📦 بدون رمز» and «❌ لغو» on the step)
 *
 * The password is read, the owner's message carrying it is deleted, and it goes into the job and
 * nowhere else — it is never written to meta, never echoed, never logged.
 */
class ShopExportScreen extends BotScreen
{
    public const MIN_PASSWORD = 8;

    public const MAX_PASSWORD = 64;

    public function index(BotContext $context): void
    {
        if (! $this->mayExport($context)) {
            return;
        }

        $lines = [
            'یک فایل ZIP از همهٔ اطلاعات فروشگاه، برای نگهداری یا بردن به جای دیگر.',
            '',
            '✅ داخل فایل:',
            '• مشتریان: آیدی، نام، شماره، موجودی کیف پول، گروه، یادداشت و معرف',
            '• سرویس‌ها، سفارش‌ها، پرداخت‌ها و تراکنش‌های کیف پول',
            '• کاتالوگ: دسته‌ها، پلن‌ها و قیمت‌ها، توضیح‌ها و متن تحویل',
            '• کدهای تخفیف و هدیه'.($context->isReseller() ? '' : '، نمایندگان و اعتبارشان'),
            '• سرویس‌های آماده با هزینه و سود، بازپرداخت و تعویض',
            '• انبار کانفیگ‌ها و محصولات آماده، با متن کامل (حساس)',
            '• تأمین‌کننده‌ها',
            '• تیکت‌ها و پیام‌ها، همراه یادداشت‌های داخلی (با برچسب «داخلی»)',
            '• دعوت دوستان، همکاری در فروش، قرعه‌کشی‌ها، لینک‌های ردیابی، کش‌بک',
            '• ادمین‌ها و دسترسی‌ها، گزارش فعالیت ۱۲ ماه اخیر',
            '• متن‌ها، سؤالات متداول، برنامه‌ها، قوانین، چیدمان منو و کلیدها',
            '',
            '🚫 داخل فایل نیست:',
            '• توکن ربات، رمز و توکن پنل‌ها',
            '• کلید درگاه‌ها و تأمین‌کننده‌ها',
            '• عکس رسیدها و پیوست‌ها',
            '• کانفیگ سرویس‌های روی پنل (لینک اشتراک هر سرویس هست)',
            '',
            '📄 JSON برای همه، و CSV (باز شدن مستقیم در اکسل) برای جدول‌های اصلی.',
            '⏱ هر ساعت یک خروجی. فایل همین‌جا در چت برایتان فرستاده می‌شود.',
        ];

        if (ExportGate::running($context->tenant->id)) {
            $lines[] = '';
            $lines[] = '⏳ یک خروجی همین حالا در حال ساخت است.';
        } elseif (($left = ExportGate::cooldownLeft($context->tenant->id)) > 0) {
            $lines[] = '';
            $lines[] = '⏱ خروجی بعدی تا '.Num::persian((string) max(1, (int) ceil($left / 60))).' دقیقهٔ دیگر.';
        }

        $auto = ExportSchedule::forTenant($context->tenant);

        $context->bot->editMessageText(
            text: Ui::screen('📦 خروجی کامل اطلاعات', ...$lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📦 ساخت خروجی', callback_data: 'dxask', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make(
                    $auto['enabled']
                        ? '⏱ بکاپ خودکار: هر '.Num::persian((string) $auto['every_hours']).' ساعت'
                        : '⏱ بکاپ خودکار: خاموش',
                    callback_data: 'dxauto',
                ))
                ->addRow($this->back($context)),
        );
        $context->bot->answerCallbackQuery();
    }

    /** «Are you sure» — and the one place the password option is offered. */
    public function confirm(BotContext $context): void
    {
        if (! $this->mayExport($context) || ! $this->mayStartNow($context)) {
            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، بساز', callback_data: 'dxgo', style: Ui::CONFIRM));
        if (ExportPackager::supportsEncryption()) {
            $kb->addRow(InlineKeyboardButton::make('🔐 با رمز فایل', callback_data: 'dxpass'));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:dataexport'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '📦 ساخت خروجی',
                'فایلی با همهٔ اطلاعات مشتریان و فروش ساخته و در همین چت فرستاده می‌شود.',
                '',
                '⚠️ هر کسی این فایل را داشته باشد، شماره و اطلاعات مشتریان شما را دارد. آن را جای امن نگه دارید.',
                ExportPackager::supportsEncryption() ? '🔐 اگر بخواهید، فایل را با رمز می‌سازیم.' : '',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «✅ بله، بساز» and «📦 بدون رمز» — start without a password. */
    public function start(BotContext $context): void
    {
        if (! $this->mayExport($context)) {
            return;
        }

        // «بدون رمز» is tapped from the armed password step; the step is over either way.
        $user = $context->user();
        if (($user->meta['awaiting'] ?? null) === 'dxpassword') {
            $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        }

        $owner = $this->begin($context);
        if ($owner === null) {
            return;
        }

        $context->bot->editMessageText(text: $this->preparing(false));
        $context->bot->answerCallbackQuery();

        $this->dispatch($context, $owner, $context->bot->messageId(), null);
    }

    /** «🔐 با رمز فایل» — arm the one-step password prompt. */
    public function askPassword(BotContext $context): void
    {
        if (! $this->mayExport($context) || ! $this->mayStartNow($context)) {
            return;
        }
        if (! ExportPackager::supportsEncryption()) {
            $context->bot->answerCallbackQuery(text: 'این سرور ساخت فایل رمزدار را پشتیبانی نمی‌کند.', show_alert: true);

            return;
        }

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'dxpassword'])]);

        $context->bot->editMessageText(text: $this->passwordPrompt(), reply_markup: $this->passwordKeyboard());
        $context->bot->answerCallbackQuery();
    }

    /**
     * TextRouter: 'dxpassword' — RAW, because a password is exactly what was typed.
     *
     * The message is deleted before anything else happens, so the password does not sit in the chat
     * history, and nothing sent back ever contains it.
     */
    public function savePassword(BotContext $context, BotUser $typist, #[\SensitiveParameter] string $text): void
    {
        try {
            $context->bot->deleteMessage($context->bot->chatId(), (int) $context->bot->messageId());
        } catch (Throwable $e) {
            report($e);
        }

        if (! $this->typistMayExport($context, $typist)) {
            return;
        }

        $length = mb_strlen($text);
        if ($length < self::MIN_PASSWORD || $length > self::MAX_PASSWORD || preg_match('/[\r\n]/', $text)) {
            $this->askAgain($typist, $context, '⚠️ رمز باید در یک خط و بین '.Num::persian((string) self::MIN_PASSWORD).' تا '
                .Num::persian((string) self::MAX_PASSWORD).' نویسه باشد. رمز دیگری بفرستید:');

            return;
        }

        // Only what every unzipper reads the same way. «۱۲۳۴۵۶۷۸» typed on a phone is not the
        // «12345678» typed into 7-Zip on a PC, and zip tools disagree on how to encode a Persian
        // password at all — such a file is one its owner cannot open.
        if (! preg_match('/^[\x20-\x7E]+$/', $text)) {
            $this->askAgain($typist, $context, '⚠️ رمز فقط با حروف و عددهای انگلیسی و نشانه‌های صفحه‌کلید انگلیسی باشد؛ '
                .'عدد و حرف فارسی را برنامه‌های باز کردن ZIP یکسان نمی‌خوانند و فایل باز نمی‌شود. رمز دیگری بفرستید:');

            return;
        }

        if (! ExportPackager::supportsEncryption()) {
            $context->bot->sendMessage(text: 'این سرور ساخت فایل رمزدار را پشتیبانی نمی‌کند.');

            return;
        }

        $owner = $this->begin($context, alert: false);
        if ($owner === null) {
            return;
        }

        $status = $context->bot->sendMessage(text: $this->preparing(true));

        $this->dispatch($context, $owner, $status?->message_id, $text);
    }

    // ── ⏱ automatic backups ─────────────────────────────────────────────

    /**
     * «⏱ بکاپ خودکار» — every N hours, the same export, to the «💾 بکاپ اطلاعات» channel.
     *
     * Behind mayExport() like everything on this screen: turning it on decides that a copy of every
     * customer goes somewhere on a timer, which is the owner's call and nobody else's.
     */
    public function autoMenu(BotContext $context): void
    {
        if (! $this->mayExport($context)) {
            return;
        }

        $tenant = $context->tenant;
        $s = ExportSchedule::forTenant($tenant);
        $last = ExportSchedule::lastRun($tenant);
        $next = ExportSchedule::nextRun($tenant);

        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(ExportSchedule::HOURS, 3) as $row) {
            $kb->addRow(...array_map(fn (int $h) => InlineKeyboardButton::make(
                ($s['enabled'] && $s['every_hours'] === $h ? '✅ ' : '').'هر '.Num::persian((string) $h).' ساعت',
                callback_data: "dxautoset:{$h}",
            ), $row));
        }
        if ($s['enabled']) {
            $kb->addRow(InlineKeyboardButton::make('🔴 خاموش کردن بکاپ خودکار', callback_data: 'dxautooff', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('📡 تعیین کانال بکاپ', callback_data: 'ncstream:backups'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:dataexport'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '⏱ بکاپ خودکار',
                'همان فایل «📦 خروجی کامل اطلاعات» در فاصلهٔ زمانی که انتخاب می‌کنید خودکار ساخته و فرستاده می‌شود.',
                '',
                Ui::field('⚙️', 'وضعیت', $s['enabled'] ? '🟢 هر '.Num::persian((string) $s['every_hours']).' ساعت' : '🔴 خاموش'),
                Ui::field('📍', 'مقصد', ExportSchedule::destinationLabel($tenant)),
                Ui::field('🕒', 'آخرین بکاپ', $last ? Jalali::dateTime($last) : '—'),
                $s['enabled'] ? Ui::field('⏭', 'بکاپ بعدی', $next && $next->isFuture() ? Jalali::dateTime($next) : 'تا چند دقیقهٔ دیگر') : '',
                '',
                '📡 مقصد را از «📡 مقصد اعلان‌ها ← 💾 بکاپ اطلاعات» تعیین کنید. تا تعیین نشود، فایل به پیوی مالک و ادمین‌های کامل می‌رود.',
                '⚠️ فایل بکاپ خودکار رمز ندارد و اطلاعات همهٔ مشتریان در آن است. کانال بکاپ باید خصوصی باشد و فقط افراد مورد اعتماد در آن باشند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function autoSet(BotContext $context, int $hours): void
    {
        if (! $this->mayExport($context)) {
            return;
        }
        if (! in_array($hours, ExportSchedule::HOURS, true)) {
            $context->bot->answerCallbackQuery(text: 'این بازهٔ زمانی معتبر نیست.', show_alert: true);

            return;
        }
        if (ExportSchedule::destinations($context->tenant) === []) {
            $context->bot->answerCallbackQuery(text: 'مقصدی برای بکاپ نیست؛ اول «📡 تعیین کانال بکاپ» را بزنید.', show_alert: true);

            return;
        }

        $wasOn = ExportSchedule::forTenant($context->tenant)['enabled'];
        ExportSchedule::save($context->tenant, ['enabled' => true, 'every_hours' => $hours]);
        AuditLog::record($context->tenant->id, 'shop.export.schedule_set', $context->telegramId(), $context->tenant, [
            'every_hours' => $hours, 'was_on' => $wasOn,
        ]);

        $context->bot->answerCallbackQuery(text: '✅ بکاپ خودکار هر '.Num::persian((string) $hours).' ساعت');
        $this->autoMenu($context);
    }

    public function autoOff(BotContext $context): void
    {
        if (! $this->mayExport($context)) {
            return;
        }
        ExportSchedule::save($context->tenant, ['enabled' => false]);
        AuditLog::record($context->tenant->id, 'shop.export.schedule_off', $context->telegramId(), $context->tenant);

        $context->bot->answerCallbackQuery(text: 'بکاپ خودکار خاموش شد');
        $this->autoMenu($context);
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** The password step stays armed; the refusal never repeats what was typed. */
    private function askAgain(BotUser $typist, BotContext $context, string $why): void
    {
        $typist->update(['meta' => array_merge($typist->meta ?? [], ['awaiting' => 'dxpassword'])]);
        $context->bot->sendMessage(text: $why, reply_markup: $this->passwordKeyboard());
    }

    private function mayExport(BotContext $context): bool
    {
        if ($context->isReseller()) {
            return $this->requireFullAdmin($context);
        }

        return $this->requireOwner($context, 'settings') && $this->requireFullAdmin($context);
    }

    /** The text-step twin: the step sits armed for half an hour, and access can change in that time. */
    private function typistMayExport(BotContext $context, BotUser $typist): bool
    {
        $id = (int) $typist->telegram_id;

        if (! $this->guards->fullAdmin($context->tenant, $id)->allowed) {
            return false;
        }

        return $context->isReseller() || $this->answeredByOwner($context, $typist, 'settings');
    }

    /** Refuse early, on the buttons, what begin() would refuse later. */
    private function mayStartNow(BotContext $context): bool
    {
        $refusal = ExportGate::running($context->tenant->id) ? 'running'
            : (ExportGate::cooldownLeft($context->tenant->id) > 0 ? 'cooldown' : null);

        if ($refusal !== null) {
            $context->bot->answerCallbackQuery(text: $this->refusal($context, $refusal), show_alert: true);

            return false;
        }

        return true;
    }

    /** Take the lock and the hour; null (with the reason said) when either is already taken. */
    private function begin(BotContext $context, bool $alert = true): ?string
    {
        [$owner, $refusal] = ExportGate::begin($context->tenant->id);

        if ($owner === null) {
            $text = $this->refusal($context, (string) $refusal);
            $alert
                ? $context->bot->answerCallbackQuery(text: $text, show_alert: true)
                : $context->bot->sendMessage(text: $text);
        }

        return $owner;
    }

    private function refusal(BotContext $context, string $reason): string
    {
        if ($reason === 'running') {
            return '⏳ یک خروجی همین حالا در حال ساخت است. وقتی آماده شد، در همین چت فرستاده می‌شود.';
        }

        $minutes = max(1, (int) ceil(ExportGate::cooldownLeft($context->tenant->id) / 60));

        return '⏱ هر ساعت یک خروجی ساخته می‌شود. '.Num::persian((string) $minutes).' دقیقهٔ دیگر دوباره امتحان کنید.';
    }

    private function dispatch(BotContext $context, string $owner, ?int $statusMessageId, ?string $password): void
    {
        $encrypted = $password !== null;

        AuditLog::record($context->tenant->id, 'shop.export.requested', $context->telegramId(), $context->tenant, [
            'encrypted' => $encrypted,
        ]);

        try {
            ShopExportJob::dispatch($context->tenant->id, $context->telegramId(), $statusMessageId, $owner, $password);
        } catch (Throwable $e) {
            // The queue itself refused (Redis down). Nothing will run, so nothing may stay held.
            report($e);
            ExportGate::release($context->tenant->id, $owner);
            ExportGate::forgiveCooldown($context->tenant->id);
            $context->bot->sendMessage(text: '❌ ساخت خروجی شروع نشد. چند دقیقه بعد دوباره امتحان کنید.');
        }
    }

    private function preparing(bool $encrypted): string
    {
        return Ui::screen(
            '⏳ در حال آماده‌سازی…',
            'خروجی در حال ساخت است. برای فروشگاه بزرگ ممکن است چند دقیقه طول بکشد.',
            'فایل در همین چت فرستاده می‌شود و این پیام به‌روز می‌شود.',
            $encrypted ? '🔐 فایل با رمزی که فرستادید قفل می‌شود.' : '',
        );
    }

    private function passwordPrompt(): string
    {
        return Ui::screen(
            '🔐 رمز فایل',
            'رمزی برای فایل بفرستید ('.Num::persian((string) self::MIN_PASSWORD).' تا '.Num::persian((string) self::MAX_PASSWORD).' نویسه، فقط حروف و عددهای انگلیسی).',
            '',
            '• فایل با AES-256 قفل می‌شود. برای باز کردنش 7-Zip، WinRAR یا ZArchiver لازم است؛ بازکنندهٔ پیش‌فرض ویندوز آن را باز نمی‌کند.',
            '• پیام رمز بلافاصله از چت پاک می‌شود و ربات آن را نگه نمی‌دارد. اگر فراموشش کنید، فایل باز نمی‌شود.',
        );
    }

    private function passwordKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📦 بدون رمز', callback_data: 'dxgo'))
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
    }

    private function back(BotContext $context): InlineKeyboardButton
    {
        // «⚙️ تنظیمات» for a shop, «مدیریت نمایندگی» (their own menu) in a reseller's bot.
        return AdminNav::sectionBack($context->tenant, 'admin:config');
    }
}
