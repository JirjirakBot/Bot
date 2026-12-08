<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ResellerApplication;
use App\Support\Num;
use App\Support\ResellerAutoApproval;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «⚡️ تأیید خودکار» — the switch and criteria of ResellerAutoApproval, one prompt per criterion, each
 * cancelable and each clearable with «بدون شرط». The switch is OFF until the owner turns it on.
 */
class ResellerAutoApprovalScreen extends BotScreen
{
    private const SCOPE = 'users';

    /** The yes/no criteria and their button labels. */
    private const FLAGS = ['phone' => '📱 تأیید شماره', 'not_banned' => '⛔️ مسدود نباشد'];

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $s = ResellerAutoApproval::settings($context->tenant);

        $kb = InlineKeyboardMarkup::make()->addRow(Switches::flag($s['on'], 'تأیید خودکار', 'rautotoggle'));
        foreach (ResellerAutoApproval::NUMBERS as $key => [$label, , , $unit]) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ '.$label.': '.($s[$key] > 0 ? number_format($s[$key]).' '.$unit : 'بدون شرط'), callback_data: "rautonum:{$key}"),
            );
        }
        foreach (self::FLAGS as $key => $label) {
            $kb->addRow(Switches::flag($s[$key], $label, "rautoflag:{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔄 بررسی دوبارهٔ درخواست‌های در انتظار', callback_data: 'rautorun'));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rappset'));

        $context->bot->editMessageText(
            text: Ui::screen('⚡️ تأیید خودکار درخواست نمایندگی', ...[
                Ui::field('🤖', 'وضعیت', $s['on'] ? 'روشن' : 'خاموش'),
                '',
                ...ResellerAutoApproval::summary($context->tenant),
                '',
                'درخواستی که همهٔ شرط‌های بالا را داشته باشد همان لحظه با همان شرایط پیش‌فرض برنامهٔ نمایندگی تأیید می‌شود؛ متقاضی خبر می‌گیرد و به مدیران «✅ تأیید خودکار» می‌آید. بقیه در انتظار می‌مانند و کارت درخواست شرط‌های ناموفقشان را نشان می‌دهد.',
            ]),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $s = ResellerAutoApproval::settings($context->tenant);
        $on = ! $s['on'];
        if ($on && ! ResellerAutoApproval::hasEvidence($s)) {
            $context->bot->answerCallbackQuery(
                text: 'اول دست‌کم یکی از «حداقل سن حساب»، «حداقل خرید» یا «حداقل مجموع خرید» را تعیین کنید؛ بدون آن هر متقاضی‌ای تأیید می‌شود.',
                show_alert: true,
            );

            return;
        }
        ResellerAutoApproval::save($context->tenant, 'on', $on);
        AuditLog::record($context->tenant->id, 'reseller_auto_approve.toggled', $context->telegramId(), $context->tenant, ['on' => $on]);
        $context->bot->answerCallbackQuery(text: $on ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    public function flag(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(self::FLAGS[$key])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $value = ! ResellerAutoApproval::settings($context->tenant)[$key];
        ResellerAutoApproval::save($context->tenant, $key, $value);
        AuditLog::record($context->tenant->id, 'reseller_auto_approve.updated', $context->telegramId(), $context->tenant, [$key => $value]);
        $context->bot->answerCallbackQuery(text: $value ? 'شرط فعال شد' : 'شرط برداشته شد');
        $this->index($context);
    }

    /** `rautonum:{key}` — one prompt, with «بدون شرط» beside ❌ لغو. */
    public function askNumber(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(ResellerAutoApproval::NUMBERS[$key])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        [$label, , $max, $unit] = ResellerAutoApproval::NUMBERS[$key];
        $now = ResellerAutoApproval::settings($context->tenant)[$key];
        $this->ask($context, $context->user(), "rautonum:{$key}",
            "⚡️ {$label}\nالان: ".($now > 0 ? number_format($now)." {$unit}" : 'بدون شرط')."\nمقدار تازه را بفرستید (۰ تا ".number_format($max)." {$unit}):",
            edit: true,
            extraRows: [[InlineKeyboardButton::make('➖ بدون شرط', callback_data: "rautoclear:{$key}")]]);
    }

    /** TextRouter `rautonum` => KEYED. */
    public function saveNumber(BotContext $context, BotUser $admin, string $key, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE) || ! isset(ResellerAutoApproval::NUMBERS[$key])) {
            return;
        }
        $max = ResellerAutoApproval::NUMBERS[$key][2];
        $number = Num::wholeOrNull($value);
        if ($number === null || $number < 0 || $number > $max) {
            $this->reask($context, $admin, "rautonum:{$key}", '❌ فقط یک عدد صحیح بین ۰ و '.number_format($max).' بفرستید (۰ = بدون شرط):');

            return;
        }
        ResellerAutoApproval::save($context->tenant, $key, $number);
        AuditLog::record($context->tenant->id, 'reseller_auto_approve.updated', (int) $admin->telegram_id, $context->tenant, [$key => $number]);
        $this->wizard->clear($admin);
        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo('rauto', '🔙 بازگشت'));
    }

    public function clear(BotContext $context, string $key): void
    {
        if (! $this->requireOwner($context, self::SCOPE) || ! isset(ResellerAutoApproval::NUMBERS[$key])) {
            return;
        }
        $this->wizard->clear($context->user());
        ResellerAutoApproval::save($context->tenant, $key, 0);
        AuditLog::record($context->tenant->id, 'reseller_auto_approve.updated', $context->telegramId(), $context->tenant, [$key => 0]);
        $context->bot->answerCallbackQuery(text: 'بدون شرط شد ✅');
        $this->index($context);
    }

    /** «🔄 بررسی دوبارهٔ درخواست‌های در انتظار» — after the criteria change, the waiting ones are judged again. */
    public function recheck(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! ResellerAutoApproval::settings($context->tenant)['on']) {
            $context->bot->answerCallbackQuery(text: 'تأیید خودکار خاموش است.', show_alert: true);

            return;
        }
        $approved = 0;
        ResellerApplication::where('tenant_id', $context->tenant->id)->where('status', ResellerApplication::PENDING)
            ->with(['tenant', 'botUser', 'reseller'])->orderBy('id')->limit(200)->get()
            ->each(function (ResellerApplication $app) use ($context, &$approved): void {
                if (ResellerAutoApproval::attempt($context->bot, $app)) {
                    $approved++;
                }
            });
        $context->bot->answerCallbackQuery(text: Num::persian((string) $approved).' درخواست تأیید شد ✅', show_alert: true);
        $this->index($context);
    }
}
