<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\Num;
use App\Support\ResellerApplications;
use App\Support\ResellerAutoApproval;
use App\Support\ResellerProgram;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📥 درخواست‌ها و فرم» — everything about HOW the shop takes reseller applications, in one place:
 * the waiting list and the decided ones, the form, who may apply («🚪 شرط درخواست»), the trial a
 * «🧪 تأیید آزمایشی» starts, the reminder for an application left waiting, and the saved reasons a
 * refusal is one tap with.
 *
 * The numbers are typed through ResellerSettingsScreen's «rshnum» step like the programme's other
 * defaults; the reasons are a list with ➕, ✏️ and 🗑 here.
 */
class ResellerApplicationSettingsScreen extends BotScreen
{
    private const SCOPE = 'users';

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $tenant = $context->tenant;
        $program = ResellerProgram::forTenant($tenant);
        $pending = ResellerApplicationScreen::pendingCount((int) $tenant->id);
        $questions = ResellerApplications::questions($tenant);
        $active = $questions->where('is_active', true)->count();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('📥 در انتظار ('.Num::persian((string) $pending).')', callback_data: 'rapps', style: $pending > 0 ? Ui::PRIMARY : null),
                InlineKeyboardButton::make('📜 بررسی‌شده‌ها', callback_data: 'rappsh:0'),
            )
            ->addRow(InlineKeyboardButton::make('⚡️ تأیید خودکار: '.(ResellerAutoApproval::settings($tenant)['on'] ? 'روشن' : 'خاموش'), callback_data: 'rauto'))
            ->addRow(InlineKeyboardButton::make('📝 فرم درخواست ('.Num::persian((string) $active).' سؤال)', callback_data: 'rform'))
            ->addRow(
                InlineKeyboardButton::make('🛒 حداقل خرید: '.($program['gate_orders'] > 0 ? Num::persian((string) $program['gate_orders']) : 'ندارد'), callback_data: 'rshnum:gord'),
                InlineKeyboardButton::make('🗓 حداقل عضویت: '.($program['gate_days'] > 0 ? Num::persian((string) $program['gate_days']).' روز' : 'ندارد'), callback_data: 'rshnum:gday'),
            )
            ->addRow(
                InlineKeyboardButton::make('🧪 آزمایشی: '.Num::persian((string) $program['trial_days']).' روز', callback_data: 'rshnum:trial'),
                InlineKeyboardButton::make('⏰ یادآوری: '.($program['remind_hours'] > 0 ? Num::persian((string) $program['remind_hours']).' ساعت' : 'خاموش'), callback_data: 'rshnum:remind'),
            )
            ->addRow(InlineKeyboardButton::make('📋 دلیل‌های رد آماده ('.Num::persian((string) count($program['reject_reasons'])).')', callback_data: 'rshrr'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rshub'));

        $gate = [];
        if ($program['gate_orders'] > 0) {
            $gate[] = 'حداقل '.Num::persian((string) $program['gate_orders']).' خرید';
        }
        if ($program['gate_days'] > 0) {
            $gate[] = 'حداقل '.Num::persian((string) $program['gate_days']).' روز عضویت';
        }

        $context->bot->editMessageText(
            text: Ui::screen('📥 درخواست‌ها و فرم',
                Ui::field('⏳', 'در انتظار تصمیم', Num::persian((string) $pending)),
                Ui::field('📝', 'فرم', $active === 0 ? 'بدون سؤال — با یک دکمه ثبت می‌شود' : Num::persian((string) $active).' سؤال، یکی‌یکی'),
                Ui::field('🚪', 'شرط درخواست', $gate === [] ? 'ندارد — هر مشتری می‌تواند درخواست بدهد' : implode(' و ', $gate)),
                Ui::field('🧪', 'تأیید آزمایشی', 'نمایندهٔ N2 با '.Num::persian((string) $program['trial_days']).' روز اعتبار؛ بعدش خودتان تمدید یا رها می‌کنید'),
                Ui::field('⏰', 'یادآوری', $program['remind_hours'] > 0
                    ? 'درخواستی که '.Num::persian((string) $program['remind_hours']).' ساعت بی‌جواب بماند دوباره خبر داده می‌شود'
                    : 'خاموش'),
                '',
                'هر درخواست یک گفتگو دارد (در «🎫 تیکت‌ها» و از دکمهٔ «💬 گفتگو با متقاضی»)، حتی اگر تیکت عمومی فروشگاه خاموش باشد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── «📋 دلیل‌های رد آماده» ────────────────────────────────────────────────────────────────

    public function reasons(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }

        $reasons = ResellerProgram::forTenant($context->tenant)['reject_reasons'];
        $kb = InlineKeyboardMarkup::make();
        foreach ($reasons as $i => $reason) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ '.Ui::label($reason, 34), callback_data: "rshrred:{$i}"),
                InlineKeyboardButton::make('🗑', callback_data: "rshrrdel:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        if (count($reasons) < ResellerProgram::MAX_REASONS) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن دلیل', callback_data: 'rshrrnew', style: Ui::PRIMARY));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rappset'));

        $context->bot->editMessageText(
            text: Ui::screen('📋 دلیل‌های رد آماده',
                $reasons === []
                    ? 'هنوز دلیلی ندارید.'
                    : Ui::field('📋', 'دلیل‌ها', Num::persian((string) count($reasons))),
                '',
                'موقع «❌ رد» هر کدام یک دکمه است و همان متن برای متقاضی فرستاده می‌شود. مثلاً «فعلاً نماینده در شهر شما داریم» یا «حداقل ۱۰ خرید از فروشگاه لازم است».',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askNewReason(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (count(ResellerProgram::forTenant($context->tenant)['reject_reasons']) >= ResellerProgram::MAX_REASONS) {
            $context->bot->answerCallbackQuery(text: 'بیشتر از '.Num::persian((string) ResellerProgram::MAX_REASONS).' دلیل نمی‌شود.', show_alert: true);

            return;
        }

        $this->ask($context, $context->user(), 'rshrradd', "➕ دلیل تازه\nمتن دلیل را بفرستید — همان‌طور که متقاضی باید بخواند:", edit: true);
    }

    /** TextRouter `rshrradd`. */
    public function saveNewReason(BotContext $context, BotUser $admin, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $reason = Ui::clean($value);
        $reasons = ResellerProgram::forTenant($context->tenant)['reject_reasons'];
        if ($refusal = $this->refusal($reason, $reasons)) {
            $this->reask($context, $admin, 'rshrradd', $refusal);

            return;
        }

        $this->store($context, $admin, [...$reasons, $reason]);
        $context->bot->sendMessage(text: '✅ دلیل اضافه شد.', reply_markup: $this->backTo('rshrr', '📋 دلیل‌های رد آماده'));
    }

    /** `rshrred:{index}`. */
    public function askEditReason(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $reason = ResellerProgram::forTenant($context->tenant)['reject_reasons'][$index] ?? null;
        if ($reason === null) {
            $context->bot->answerCallbackQuery(text: 'این دلیل دیگر در فهرست نیست.', show_alert: true);
            $this->reasons($context);

            return;
        }

        $this->ask($context, $context->user(), "rshrred:{$index}", "✏️ ویرایش دلیل\nالان: «{$reason}»\n\nمتن تازه را بفرستید:", edit: true);
    }

    /** TextRouter `rshrred` (KEYED_INT). */
    public function saveEditReason(BotContext $context, BotUser $admin, int $index, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $reasons = ResellerProgram::forTenant($context->tenant)['reject_reasons'];
        if (! isset($reasons[$index])) {
            $context->bot->sendMessage(text: 'این دلیل دیگر در فهرست نیست.', reply_markup: $this->backTo('rshrr', '📋 دلیل‌های رد آماده'));

            return;
        }
        $reason = Ui::clean($value);
        $others = $reasons;
        unset($others[$index]);
        if ($refusal = $this->refusal($reason, array_values($others), editing: true)) {
            $this->reask($context, $admin, "rshrred:{$index}", $refusal);

            return;
        }

        $reasons[$index] = $reason;
        $this->store($context, $admin, $reasons);
        $context->bot->sendMessage(text: '✅ دلیل ویرایش شد.', reply_markup: $this->backTo('rshrr', '📋 دلیل‌های رد آماده'));
    }

    /** `rshrrdel:{index}`. */
    public function deleteReason(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $reasons = ResellerProgram::forTenant($context->tenant)['reject_reasons'];
        if (isset($reasons[$index])) {
            unset($reasons[$index]);
            $this->store($context, $context->user(), array_values($reasons));
            $context->bot->answerCallbackQuery(text: 'دلیل حذف شد 🗑');
        }
        $this->reasons($context);
    }

    /** @param  list<string>  $reasons */
    private function store(BotContext $context, BotUser $admin, array $reasons): void
    {
        ResellerProgram::save($context->tenant, ['reject_reasons' => array_values($reasons)]);
        AuditLog::record($context->tenant->id, 'reseller_program.updated', (int) $admin->telegram_id, $context->tenant, ['reject_reasons' => count($reasons)]);
    }

    /** @param  list<string>  $reasons */
    private function refusal(string $reason, array $reasons, bool $editing = false): ?string
    {
        return match (true) {
            mb_strlen($reason) < 3 => '❌ دلیل خیلی کوتاه است. کامل بنویسید:',
            mb_strlen($reason) > ResellerProgram::REASON_MAX => '❌ دلیل حداکثر '.Num::persian((string) ResellerProgram::REASON_MAX).' نویسه باشد:',
            in_array($reason, $reasons, true) => '❌ این دلیل از قبل در فهرست هست:',
            ! $editing && count($reasons) >= ResellerProgram::MAX_REASONS => '❌ فهرست پر است.',
            default => null,
        };
    }
}
