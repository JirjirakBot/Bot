<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Services\PricingService;
use App\Support\AdminNav;
use App\Support\ResellerApplications;
use App\Support\Num;
use App\Support\ResellerDiscountCodes;
use App\Support\ResellerProgram;
use App\Support\ResellerTrust;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\MessageOriginHiddenUser;
use SergiX44\Nutgram\Telegram\Types\Message\MessageOriginUser;

/**
 * «⚙️ تنظیمات نمایندگی» — the reseller programme's settings, gathered on one screen.
 *
 * They were in five places: accepting applications was a customer-menu button on «چیدمان منو», the
 * two reseller alerts were on «اعلان‌ها», wholesale prices on each plan, and what a new reseller
 * started with was not a setting at all — approval wrote 15٪ inline. This screen shows each of them
 * where a seller running a reseller programme looks, and flips the SAME state the original screens
 * do: the applications switch is ResellerApplications::closed() (the offer inside «👤 حساب کاربری»), the alerts are
 * the shop switches (SettingsScreen::applyToggle). Only the defaults and the applicant's texts are
 * new, and they live in Support\ResellerProgram.
 *
 * ── «➕ افزودن نماینده» ──────────────────────────────────────────────────────────────────────
 *
 * A two-step wizard: who (a numeric id, or a forwarded message from them), then a confirmation that
 * shows what they will start with. It creates the reseller through ResellerProgram::enroll — the
 * same activate() an approved application goes through — so a reseller added by hand and one who
 * applied are indistinguishable the moment they exist.
 */
class ResellerSettingsScreen extends BotScreen
{
    private const SCOPE = 'users';

    /** The two alerts about resellers, as they are named on «اعلان‌ها». */
    private const NOTIFY = ['notify_reseller_credit', 'notify_reseller_stats'];

    /** The typed defaults, and how each is asked for. */
    private const NUMBERS = [
        'disc' => ['٪ تخفیف پیش‌فرض (۰ تا '.ResellerProgram::MAX_DISCOUNT.'؛ ۰ = قیمت کامل، حتی روی پلن‌های «🤝 قیمت نماینده»)', 'discount_percent', ResellerProgram::MAX_DISCOUNT],
        'ceil' => ['سقف بدهی پیش‌فرض نمایندهٔ N2 (تومان، ۰ = بدون بدهی)', 'credit_ceiling', PHP_INT_MAX],
        'bots' => ['سقف ربات پیش‌فرض (۰ تا '.Reseller::MAX_BOTS_CAP.')', 'max_bots', Reseller::MAX_BOTS_CAP],
        // «📥 درخواست‌ها و فرم» (ResellerApplicationSettingsScreen) — typed here, shown there.
        'gord' => ['حداقل تعداد خرید برای ثبت درخواست (۰ = بدون شرط)', 'gate_orders', ResellerProgram::MAX_GATE],
        'gday' => ['حداقل روزهای عضویت در ربات برای ثبت درخواست (۰ = بدون شرط)', 'gate_days', ResellerProgram::MAX_GATE],
        'trial' => ['روزهای دورهٔ آزمایشی (۱ تا '.ResellerProgram::MAX_TRIAL_DAYS.')', 'trial_days', ResellerProgram::MAX_TRIAL_DAYS, 1],
        'remind' => ['یادآوری درخواست بی‌جواب بعد از چند ساعت (۰ = خاموش، حداکثر '.ResellerProgram::MAX_REMIND_HOURS.')', 'remind_hours', ResellerProgram::MAX_REMIND_HOURS],
    ];

    /** The typed numbers that belong to «📥 درخواست‌ها و فرم», which is where they return to. */
    public const APPLICATION_NUMBERS = ['gord', 'gday', 'trial', 'remind'];

    private const TEXTS = [
        'intro' => ['📝 متن معرفی نمایندگی', 'متنی که مشتری پیش از ثبت درخواست می‌بیند'],
        'req' => ['📋 شرایط نمایندگی', 'زیر متن معرفی، با عنوان «شرایط نمایندگی»'],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $tenant = $context->tenant;
        $program = ResellerProgram::forTenant($tenant);
        $open = ! ResellerApplications::closed($tenant);
        $panels = $tenant->panels()->count();
        $allowed = $tenant->panels()->whereNotIn('id', $program['hidden_panels'] ?: [0])->count();
        $advanced = $program['tier'] === 'advanced';
        $tid = $context->telegramId();

        $pending = ResellerApplicationScreen::pendingCount((int) $tenant->id);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(Switches::flag($open, 'پذیرش درخواست نمایندگی', 'rshapps'))
            ->addRow(InlineKeyboardButton::make(
                '📥 درخواست‌ها و فرم'.($pending > 0 ? ' ('.Num::persian((string) $pending).' در انتظار)' : ''),
                callback_data: 'rappset',
            ))
            ->addRow(InlineKeyboardButton::make('🎖 امتیاز و سطح خودکار: '.(ResellerTrust::settings($tenant)['auto_level'] ? 'روشن' : 'خاموش'), callback_data: 'rtrust'))
            ->addRow(InlineKeyboardButton::make('🎖 سطح پیش‌فرض: '.($advanced ? 'پیشرفته (N2)' : 'عادی (N)'), callback_data: 'rshtier'))
            ->addRow(
                InlineKeyboardButton::make('٪ تخفیف: '.Num::persian((string) $program['discount_percent']).'٪', callback_data: 'rshnum:disc'),
                InlineKeyboardButton::make('🔢 سقف ربات: '.Num::persian((string) $program['max_bots']), callback_data: 'rshnum:bots'),
            );
        if ($advanced) {
            $kb->addRow(InlineKeyboardButton::make('🧾 سقف بدهی: '.number_format($program['credit_ceiling']).' ت', callback_data: 'rshnum:ceil'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔐 پنل‌های مجاز ('.Num::persian((string) $allowed).' از '.Num::persian((string) $panels).')', callback_data: 'rshpanels'))
            // The two discount-code switches, each on its own row: the labels are too long to pair,
            // and they are two separate decisions (see ResellerDiscountCodes).
            ->addRow(Switches::flag($program['codes_own'], '🎟 '.ResellerDiscountCodes::LABELS[ResellerDiscountCodes::OWN], 'rshcode:own'))
            ->addRow(Switches::flag($program['codes_sub'], '🎟 '.ResellerDiscountCodes::LABELS[ResellerDiscountCodes::SUB], 'rshcode:sub'))
            ->addRow(
                InlineKeyboardButton::make(self::TEXTS['intro'][0], callback_data: 'rshtxt:intro'),
                InlineKeyboardButton::make(self::TEXTS['req'][0], callback_data: 'rshtxt:req'),
            );

        // The alerts are shop switches guarded by `settings` on their own screen; shown here only to
        // an admin who could flip them there.
        if ($this->guards->hasScope($tenant, $tid, app(SettingsScreen::class)->scopeFor(self::NOTIFY[0]))) {
            $kb->addRow(
                Switches::flag(Switches::enabled($tenant, 'notify_reseller_credit'), 'هشدار اعتبار', 'rshnt:notify_reseller_credit'),
                Switches::flag(Switches::enabled($tenant, 'notify_reseller_stats'), 'آمار روزانه', 'rshnt:notify_reseller_stats'),
            );
        }

        // Links to where the rest of the programme is set, each only for an admin who may open it.
        $links = [];
        if ($this->guards->hasScope($tenant, $tid, 'catalog')) {
            $links[] = InlineKeyboardButton::make('📦 قیمت نماینده پلن‌ها', callback_data: 'admin:plans');
            $links[] = InlineKeyboardButton::make('💱 تغییر گروهی قیمت', callback_data: 'bulkprice');
        }
        if ($links !== []) {
            $kb->addRow(...$links);
        }
        // The price list by level, and the plans only resellers see — owner-only like every price list.
        if ($this->guards->owner($tenant, $tid, 'catalog')->allowed) {
            $kb->addRow(
                InlineKeyboardButton::make('💲 سطح‌های قیمت', callback_data: 'rlvls'),
                InlineKeyboardButton::make('📦 پلن‌های نمایندگی', callback_data: 'rlvlplans'),
            );
        }
        if ($this->guards->hasScope($tenant, $tid, 'marketing')) {
            $kb->addRow(InlineKeyboardButton::make('🧪 تست رایگان (مشترک با ربات نمایندگان)', callback_data: 'admin:trial'));
        }

        $kb->addRow(
            InlineKeyboardButton::make('📋 فهرست نمایندگان', callback_data: 'admin:resellers'),
            InlineKeyboardButton::make('➕ افزودن نماینده', callback_data: 'rshadd', style: Ui::PRIMARY),
        );
        $kb->addRow(AdminNav::sectionBack($tenant, 'admin:people'));

        $lines = [
            'قوانین برنامهٔ نمایندگی، در یک صفحه.',
            '',
            Ui::field('📥', 'پذیرش درخواست', $open
                ? '🟢 باز — دکمهٔ «🤝 درخواست نمایندگی» در «👤 حساب کاربری» مشتری هست'
                : '🔴 بسته — دکمه از حساب کاربری مشتری برداشته شده؛ نمایندگان فعلی دست‌نخورده می‌مانند'),
        ];
        $lines[] = '';
        $lines[] = '🆕 نمایندهٔ تازه (با تأیید درخواست یا «➕ افزودن نماینده») با این‌ها شروع می‌کند:';
        $lines[] = Ui::field('🎖', 'سطح', $advanced ? 'پیشرفته (N2) — با سقف بدهی و انقضا' : 'عادی (N)');
        $lines[] = Ui::field('٪', 'تخفیف خرید', Num::persian((string) $program['discount_percent']).'٪');
        if ($advanced) {
            $lines[] = Ui::field('🧾', 'سقف بدهی', number_format($program['credit_ceiling']).' تومان');
        }
        $lines[] = Ui::field('🤖', 'سقف ربات', Num::persian((string) $program['max_bots']));
        $lines[] = Ui::field('🔐', 'پنل‌های مجاز', Num::persian((string) $allowed).' از '.Num::persian((string) $panels));
        $lines[] = '';
        $lines[] = '🎟 کد تخفیف برای نماینده‌ها (روی همهٔ نمایندگانی که «پیش‌فرض» دارند، همین حالا اثر می‌کند):';
        $lines[] = Ui::field('🛒', 'خرید خود نماینده در این ربات', $program['codes_own']
            ? '🟢 روشن — روی قیمت نمایندگی هم کد می‌زند'
            : '🔴 خاموش — دکمهٔ کد تخفیف برای نماینده دیده نمی‌شود');
        $lines[] = Ui::field('🤖', 'مشتریان ربات نماینده', $program['codes_sub']
            ? '🟢 روشن — کدهای شما و خود نماینده آنجا کار می‌کنند'
            : '🔴 خاموش — هیچ کدی در ربات نماینده اعمال نمی‌شود');
        $lines[] = '';
        $lines[] = Ui::field('📝', 'متن معرفی', $program['intro'] === null ? 'پیش‌فرض' : 'سفارشی');
        $lines[] = Ui::field('📋', 'شرایط', $program['requirements'] === null ? 'تعیین نشده' : 'تعیین شده');
        $lines[] = '';
        $lines[] = 'تغییر پیش‌فرض‌های نمایندهٔ تازه روی نمایندگان فعلی اثری ندارد؛ هرکدام از صفحهٔ خودش تنظیم می‌شود. فقط دو کلید کد تخفیف زنده‌اند و روی نمایندگانِ «پیش‌فرض» فوراً اعمال می‌شوند.';

        $context->bot->editMessageText(text: Ui::screen('⚙️ تنظیمات نمایندگی', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** «پذیرش درخواست نمایندگی» — whether «🤝 درخواست نمایندگی» is offered inside the customer's «👤 حساب کاربری». */
    public function toggleApplications(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $open = ResellerApplications::closed($context->tenant);
        ResellerApplications::setClosed($context->tenant, ! $open);
        AuditLog::record($context->tenant->id, 'reseller_program.applications_switched', $context->telegramId(), $context->tenant, ['open' => $open]);
        $context->bot->answerCallbackQuery(text: $open ? 'پذیرش درخواست باز شد ✅' : 'پذیرش درخواست بسته شد');
        $this->index($context);
    }

    public function cycleTier(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $tier = ResellerProgram::forTenant($context->tenant)['tier'] === 'advanced' ? 'normal' : 'advanced';
        ResellerProgram::save($context->tenant, ['tier' => $tier]);
        AuditLog::record($context->tenant->id, 'reseller_program.updated', $context->telegramId(), $context->tenant, ['tier' => $tier]);
        $context->bot->answerCallbackQuery(text: 'سطح پیش‌فرض تغییر کرد ✅');
        $this->index($context);
    }

    /**
     * «🎟 کد تخفیف …» — the programme default for one of the two cases. Live: every reseller left
     * on «پیش‌فرض» follows it at once, and an invoice already holding a code loses it at the charge.
     */
    public function toggleCodes(BotContext $context, string $case): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! in_array($case, ResellerDiscountCodes::CASES, true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $key = 'codes_'.$case;
        $on = ! ResellerProgram::forTenant($context->tenant)[$key];
        ResellerProgram::save($context->tenant, [$key => $on]);
        AuditLog::record($context->tenant->id, 'reseller_program.updated', $context->telegramId(), $context->tenant, [$key => $on]);
        $context->bot->answerCallbackQuery(text: $on ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    public function toggleNotify(BotContext $context, string $key): void
    {
        if (! in_array($key, self::NOTIFY, true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        if (! $this->requireOwner($context, self::SCOPE) || ! $this->requireAdmin($context, app(SettingsScreen::class)->scopeFor($key))) {
            return;
        }
        app(SettingsScreen::class)->applyToggle($context, $key);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: Switches::enabled($context->tenant, $key) ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    // ── Typed defaults ──────────────────────────────────────────────────

    public function askNumber(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(self::NUMBERS[$field])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "rshnum:{$field}");
        $context->bot->editMessageText(
            text: "⚙️ تنظیمات نمایندگی\n━━━━━━━━━━━━━━\nمقدار «".self::NUMBERS[$field][0].'» را بفرستید:',
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rshnum' => KEYED — the field rides in the payload. */
    public function saveNumber(BotContext $context, BotUser $admin, string $field, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE) || ! isset(self::NUMBERS[$field])) {
            return;
        }
        [$label, $column, $max] = self::NUMBERS[$field];
        $min = self::NUMBERS[$field][3] ?? 0;
        $number = Num::wholeOrNull($value);
        if ($number === null || $number < $min || $number > $max) {
            $this->reask($context, $admin, "rshnum:{$field}", "❌ فقط یک عدد صحیح بفرستید — «{$label}»:");

            return;
        }
        ResellerProgram::save($context->tenant, [$column => $number]);
        AuditLog::record($context->tenant->id, 'reseller_program.updated', (int) $admin->telegram_id, $context->tenant, [$column => $number]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: match (true) {
            in_array($field, self::APPLICATION_NUMBERS, true) => $this->backTo('rappset', '🔙 بازگشت'),
            default => $this->backTo('rshub', '🔙 بازگشت'),
        });
    }

    // ── Allowed panels (a list of toggles) ──────────────────────────────

    public function panels(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $hidden = ResellerProgram::forTenant($context->tenant)['hidden_panels'];
        $kb = InlineKeyboardMarkup::make();
        $list = $context->tenant->panels()->orderBy('name')->get();
        foreach ($list as $panel) {
            $kb->addRow(Switches::flag(! in_array((int) $panel->id, $hidden, true), (string) $panel->name, "rshpan:{$panel->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $empty = $list->isEmpty();
        $context->bot->editMessageText(
            text: Ui::screen('🔐 پنل‌های مجاز نمایندهٔ تازه',
                $empty
                    ? 'هنوز پنلی ندارید. پنل‌ها را از «🖥 پنل‌ها و سرورها» اضافه کنید.'
                    : '🟢 نمایندهٔ تازه از این پنل می‌فروشد · 🔴 برایش مخفی است. روی هر پنل بزنید تا عوض شود.',
                'نمایندگان فعلی را از صفحهٔ خودشان («🔐 پنل‌های مجاز») تنظیم کنید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function togglePanel(BotContext $context, int $panelId): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! $context->tenant->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $hidden = ResellerProgram::forTenant($context->tenant)['hidden_panels'];
        $hidden = in_array($panelId, $hidden, true)
            ? array_values(array_diff($hidden, [$panelId]))
            : [...$hidden, $panelId];
        ResellerProgram::save($context->tenant, ['hidden_panels' => $hidden]);
        $context->bot->answerCallbackQuery(text: 'به‌روزرسانی شد ✅');
        $this->panels($context);
    }

    // ── The applicant's texts ───────────────────────────────────────────

    public function text(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(self::TEXTS[$field])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $program = ResellerProgram::forTenant($context->tenant);
        $current = $field === 'intro' ? $program['intro'] : $program['requirements'];
        $shown = $current ?? ($field === 'intro' ? ResellerProgram::DEFAULT_INTRO."\n\n(متن پیش‌فرض)" : '— تعیین نشده —');

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('✏️ ویرایش', callback_data: "rshtxtset:{$field}"));
        if ($current !== null) {
            $kb->addRow(InlineKeyboardButton::make(
                $field === 'intro' ? '♻️ بازگردانی به پیش‌فرض' : '🗑 حذف شرایط',
                callback_data: "rshtxtdel:{$field}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $context->bot->editMessageText(
            text: Ui::screen(self::TEXTS[$field][0], self::TEXTS[$field][1].':', '', $shown),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askText(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(self::TEXTS[$field])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "rshtext:{$field}");
        $context->bot->editMessageText(
            text: self::TEXTS[$field][0]."\n━━━━━━━━━━━━━━\nمتن تازه را بفرستید (حداکثر ".Num::persian((string) ResellerProgram::TEXT_MAX).' حرف):',
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rshtext' => KEYED_RAW — the applicant's text keeps its line breaks. */
    public function saveText(BotContext $context, BotUser $admin, string $field, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE) || ! isset(self::TEXTS[$field])) {
            return;
        }
        $value = trim($value);
        if ($value === '') {
            $this->reask($context, $admin, "rshtext:{$field}", '❌ متن خالی است. دوباره بفرستید:');

            return;
        }
        ResellerProgram::save($context->tenant, [$field === 'intro' ? 'intro' : 'requirements' => mb_substr($value, 0, ResellerProgram::TEXT_MAX)]);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo('rshub', '🔙 بازگشت'));
    }

    public function clearText(BotContext $context, string $field): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (isset(self::TEXTS[$field])) {
            ResellerProgram::save($context->tenant, [$field === 'intro' ? 'intro' : 'requirements' => null]);
            $context->bot->answerCallbackQuery(text: $field === 'intro' ? 'به متن پیش‌فرض برگشت ✅' : 'شرایط حذف شد');
        }
        $this->text($context, $field);
    }

    // ── «➕ افزودن نماینده» ──────────────────────────────────────────────

    public function askAdd(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['rshadd_wizard' => []])]);
        $this->wizard->arm($user->fresh() ?? $user, 'rshaddid');
        $context->bot->editMessageText(
            text: "➕ افزودن نماینده (۱ از ۲)\n━━━━━━━━━━━━━━\n"
                ."شناسهٔ عددی تلگرام فرد را بفرستید (مثال: 123456789)، یا یک پیام از او را همین‌جا فوروارد کنید.\n\n"
                .'او باید قبلاً یک‌بار ربات را استارت کرده باشد.',
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rshaddid' => ANSWER — a typed numeric id. */
    public function saveAddId(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $id = Num::normalize($value);
        if (! ctype_digit($id)) {
            $this->reask($context, $admin, 'rshaddid', "❌ این یک شناسهٔ عددی نیست.\nشناسهٔ عددی تلگرام را بفرستید (نه نام کاربری)، یا یک پیام از او را فوروارد کنید:");

            return;
        }
        $this->pick($context, $admin, (int) $id);
    }

    /**
     * A message forwarded from the person while 'rshaddid' is armed — grabbed in BotHandlers before the
     * text router, because a forwarded text would otherwise be read as a typed id.
     *
     * Only the forward ORIGIN is read, and only a visible one: a person who hides their account from
     * forwards arrives as a bare name, and guessing a customer from a name is how the wrong person
     * gets wholesale prices.
     */
    public function captureForward(BotContext $context, BotUser $admin, $message): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $origin = $message?->forward_origin ?? null;
        if ($origin instanceof MessageOriginUser && $origin->sender_user?->id) {
            $this->pick($context, $admin, (int) $origin->sender_user->id);

            return;
        }

        $this->reask($context, $admin, 'rshaddid', $origin instanceof MessageOriginHiddenUser
            ? "❌ این فرد فوروارد پیام‌هایش را مخفی کرده و شناسه‌اش معلوم نیست.\nشناسهٔ عددی تلگرامش را بفرستید:"
            : "❌ این پیام از یک شخص فوروارد نشده بود.\nیک پیام از خود او را فوروارد کنید، یا شناسهٔ عددی‌اش را بفرستید:");
    }

    /** Step 2: the person is known — show who, and what they will start with. */
    private function pick(BotContext $context, BotUser $admin, int $telegramId): void
    {
        $user = BotUser::where('tenant_id', $context->tenant->id)->where('telegram_id', $telegramId)->first();
        if ($user === null) {
            $this->reask($context, $admin, 'rshaddid', "❌ کاربری با شناسهٔ {$telegramId} در این ربات نیست — باید اول ربات را استارت کند.\nشناسهٔ دیگری بفرستید:");

            return;
        }
        $existing = Reseller::where('bot_user_id', $user->id)->first();
        if ($existing !== null && $existing->status !== 'pending') {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(
                text: '⚠️ '.($user->first_name ?: $telegramId).' از قبل نماینده است ('.Ui::resellerStatus((string) $existing->status).').',
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('👁 مشاهدهٔ نماینده', callback_data: "adminres:{$existing->id}"))
                    ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub')),
            );

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['rshadd_wizard' => ['bot_user_id' => $user->id]])]);
        $this->wizard->disarm($admin->fresh() ?? $admin);

        // What activate() will write: the programme's defaults, except what the owner already set on a
        // pending application's card — which enroll() keeps.
        $terms = ResellerProgram::startingTerms($existing, $context->tenant);
        $context->bot->sendMessage(
            text: Ui::screen('➕ افزودن نماینده (۲ از ۲)',
                Ui::field('👤', 'کاربر', ($user->first_name ?: '-')." ({$telegramId})"),
                $existing !== null ? '⏳ درخواست نمایندگی این کاربر در انتظار است؛ با تأیید، همان درخواست فعال می‌شود.' : '',
                '',
                'با این شرایط شروع می‌کند:',
                Ui::field('🎖', 'سطح', $terms['tier'] === 'advanced' ? 'پیشرفته (N2)' : 'عادی (N)'),
                Ui::field('٪', 'تخفیف', Num::persian((string) PricingService::percentFigure((float) $terms['discount_percent'])).'٪'),
                Ui::field('🤖', 'سقف ربات', Num::persian((string) $terms['max_bots'])),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ نماینده شود', callback_data: 'rshaddok', style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'rshub')),
        );
    }

    public function confirmAdd(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $userId = (int) ($admin->meta['rshadd_wizard']['bot_user_id'] ?? 0);
        $user = $userId > 0 ? BotUser::where('tenant_id', $context->tenant->id)->find($userId) : null;
        if ($user === null) {
            $context->bot->answerCallbackQuery(text: 'این درخواست از یک پیام قدیمی است. دوباره «➕ افزودن نماینده» را بزنید.', show_alert: true);

            return;
        }
        $this->wizard->clear($admin);
        [$reseller, $activated] = ResellerProgram::enroll($user, $context->tenant);
        if (! $activated) {
            $context->bot->answerCallbackQuery(text: 'این کاربر از قبل نماینده است.', show_alert: true);
            app(ResellerAdminScreen::class)->detail($context, $reseller->id);

            return;
        }

        AuditLog::record($context->tenant->id, 'reseller.added', $context->telegramId(), $reseller);
        BotHandlers::tellUserFrom($context->bot, $user, '🎉 شما به‌عنوان نمایندهٔ فروشگاه فعال شدید! از این پس می‌توانید با قیمت ویژه خرید کنید.');
        $context->bot->answerCallbackQuery(text: 'نماینده افزوده شد ✅');
        app(ResellerAdminScreen::class)->detail($context, $reseller->id);
    }
}
