<?php

namespace App\Bot\Screens;

use App\Accounting\RailSurcharge;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Payment;
use App\Support\Jalali;
use App\Support\PaymentRails;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🧾 کارمزد درگاه با مشتری» — whether the customer pays some of an online rail's fee, per rail.
 *
 * A list (one row per online rail, its setting beside it), a rail's own screen with the two modes as
 * a radio group, and one typed number for the two modes that need one. The number is asked on its own
 * step, never alongside the mode. What the setting does to money is Accounting\RailSurcharge's; this
 * only edits it, and shows a worked example so a seller can see what their customer will be asked.
 */
class RailSurchargeScreen extends BotScreen
{
    /** The amount the worked example is priced on — a round, typical invoice. */
    private const EXAMPLE = 500000;

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $kb = new InlineKeyboardMarkup;
        $lines = [
            'درگاه‌های آنلاین از هر پرداخت کارمزد می‌گیرند. می‌توانید تمام یا بخشی از آن را به مشتری بسپارید؛ روی فاکتور جدا با عنوان «کارمزد درگاه» نوشته می‌شود.',
            '',
        ];
        foreach (RailSurcharge::RAILS as $rail) {
            // Only rails this shop takes money on, and any that still carries a surcharge.
            if (! PaymentRails::live($tenant, $rail) && RailSurcharge::for($tenant, $rail)['mode'] === RailSurcharge::OFF) {
                continue;
            }
            $shown = true;
            $label = Payment::railLabel($rail, $rail);
            $lines[] = '• '.$label.': '.RailSurcharge::describe($tenant, $rail);
            $on = RailSurcharge::for($tenant, $rail)['mode'] !== RailSurcharge::OFF;
            $kb->addRow(new InlineKeyboardButton(
                Ui::label(($on ? '🟢 ' : '🔴 ').$label.' — '.RailSurcharge::describe($tenant, $rail)),
                callback_data: "rsur:{$rail}",
            ));
        }
        if (! isset($shown)) {
            $lines[] = 'هنوز درگاه آنلاینی روشن و آماده ندارید. اول یکی را از «💳 روش‌های پرداخت» راه بیندازید.';
        }
        $lines[] = '';
        $lines[] = 'تخفیف‌ها پیش از کارمزد اعمال می‌شوند؛ شارژ کیف پول به‌اندازهٔ مبلغ اصلی است، نه با کارمزد. کارت‌به‌کارت و استارز کارمزدی ندارند.';

        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(text: Ui::screen('🧾 کارمزد درگاه با مشتری', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function rail(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->known($context, $rail)) {
            return;
        }

        $tenant = $context->tenant;
        $config = RailSurcharge::for($tenant, $rail);
        $kb = new InlineKeyboardMarkup;
        foreach (RailSurcharge::MODES as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(
                ($mode === $config['mode'] ? '🔘 ' : '⚪️ ').$label,
                callback_data: "rsurmode:{$rail}:{$mode}",
                style: $mode === $config['mode'] ? Ui::CONFIRM : null,
            ));
        }
        if ($config['mode'] !== RailSurcharge::OFF) {
            $kb->addRow(new InlineKeyboardButton('✏️ تغییر درصد: '.RailSurcharge::describe($tenant, $rail), callback_data: "rsurval:{$rail}"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:railsurcharge'));

        $surcharge = RailSurcharge::on($tenant, $rail, self::EXAMPLE);
        $lines = [
            Ui::field('📌', 'وضعیت', RailSurcharge::describe($tenant, $rail)),
            '',
            '• ٪ درصد ثابت از مبلغ — مثلاً ۱٪ یعنی روی هر پرداخت، ۱٪ مبلغ جدا از مشتری گرفته می‌شود (حداکثر '
                .Jalali::digits((string) (int) RailSurcharge::MAX_PERCENT).'٪).',
            '',
            'نمونه روی سفارش '.Ui::toman(self::EXAMPLE).': مشتری '.($surcharge > 0
                ? Ui::toman(self::EXAMPLE + $surcharge).' می‌پردازد ('.Ui::toman($surcharge).' کارمزد درگاه).'
                : 'همان '.Ui::toman(self::EXAMPLE).' را می‌پردازد.'),
        ];
        $context->bot->editMessageText(
            text: Ui::screen('🧾 کارمزد '.Payment::railLabel($rail, $rail), ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Pick a mode. A mode that needs a number and has none yet goes straight to asking for it. */
    public function pickMode(BotContext $context, string $rail, string $mode): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->known($context, $rail)) {
            return;
        }
        if (! isset(RailSurcharge::MODES[$mode])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $had = RailSurcharge::for($context->tenant, $rail);

        // A mode that needs a number is NOT switched on here — only once its number is saved
        // (saveValue). Switching first and asking second left a cancelled prompt with the row green
        // at «۰٪»: a surcharge that looked on and charged nothing. Re-picking the mode already in
        // force with a value just redraws.
        if ($mode !== RailSurcharge::OFF) {
            if ($had['mode'] === $mode && $had['value'] > 0) {
                $this->rail($context, $rail);

                return;
            }
            $this->askValue($context, $rail, $mode);

            return;
        }

        RailSurcharge::set($context->tenant, $rail, $mode, $had['mode'] === $mode ? null : 0.0);
        AuditLog::record($context->tenant->id, 'rail_surcharge.mode', $context->telegramId(), $context->tenant, ['rail' => $rail, 'mode' => $mode]);
        $this->rail($context, $rail);
    }

    /**
     * Ask for the percent — for the mode in force («✏️ تغییر درصد»), or for one being switched to.
     *
     * The mode travels in `rsur_wizard` until the number arrives, so ❌ لغو (which clears every
     * *_wizard bag) leaves the rail exactly as it was.
     */
    public function askValue(BotContext $context, string $rail, ?string $pendingMode = null): void
    {
        if (! $this->requireOwner($context, 'finance') || ! $this->known($context, $rail)) {
            return;
        }
        $mode = $pendingMode ?? RailSurcharge::for($context->tenant, $rail)['mode'];
        if ($mode === RailSurcharge::OFF) {
            $this->rail($context, $rail);

            return;
        }
        $max = RailSurcharge::MAX_PERCENT;
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['rsur_wizard' => ['rail' => $rail, 'mode' => $mode]])]);

        $this->ask(
            $context,
            $user,
            "rsurval:{$rail}",
            Ui::screen('🧾 کارمزد '.Payment::railLabel($rail, $rail),
                'چند درصدِ مبلغ به‌عنوان کارمزد درگاه از مشتری گرفته شود؟ (مثلاً ۱ یا ۱٫۵)',
                '',
                'عددی بزرگ‌تر از ۰ و حداکثر '.Jalali::digits((string) (int) $max).' بفرستید. برای خاموش‌کردن، «🔴 خاموش» را بزنید.'),
            edit: true,
        );
    }

    /** TextRouter: 'rsurval' => KEYED — the rail rides in the payload. */
    public function saveValue(BotContext $context, BotUser $admin, string $rail, string $input): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance') || ! in_array($rail, RailSurcharge::RAILS, true)) {
            return;
        }
        // The mode being switched to rides in the bag (see askValue); without one — an old prompt —
        // it is the mode already in force.
        $bag = $admin->meta['rsur_wizard'] ?? [];
        $pending = is_array($bag) && ($bag['rail'] ?? null) === $rail && isset(RailSurcharge::MODES[$bag['mode'] ?? '']) ? $bag['mode'] : null;
        $mode = $pending ?? RailSurcharge::for($context->tenant, $rail)['mode'];
        $max = RailSurcharge::MAX_PERCENT;
        $value = RailSurcharge::parsePercent($input);
        // Zero is refused too: «on at ۰٪» is a green row that charges nothing — that is «خاموش».
        if ($mode === RailSurcharge::OFF || $value === null || $value <= 0 || $value > $max) {
            $this->reask($context, $admin, "rsurval:{$rail}", '❌ عددی بزرگ‌تر از ۰ و حداکثر '.Jalali::digits((string) (int) $max).' بفرستید (مثلاً ۱٫۵):');

            return;
        }

        RailSurcharge::set($context->tenant, $rail, $mode, $value);
        $meta = $admin->meta ?? [];
        unset($meta['rsur_wizard']);
        $admin->update(['meta' => $meta]);
        if ($pending !== null) {
            AuditLog::record($context->tenant->id, 'rail_surcharge.mode', (int) $admin->telegram_id, $context->tenant, ['rail' => $rail, 'mode' => $mode]);
        }
        AuditLog::record($context->tenant->id, 'rail_surcharge.value', (int) $admin->telegram_id, $context->tenant, ['rail' => $rail, 'value' => $value]);
        $context->bot->sendMessage(
            text: '✅ ذخیره شد: '.Payment::railLabel($rail, $rail).' — '.RailSurcharge::describe($context->tenant, $rail),
            reply_markup: $this->backTo("rsur:{$rail}", '🔙 بازگشت'),
        );
    }

    private function known(BotContext $context, string $rail): bool
    {
        if (in_array($rail, RailSurcharge::RAILS, true)) {
            return true;
        }
        $context->bot->answerCallbackQuery(text: 'این روش پرداخت شناخته نشد.', show_alert: true);

        return false;
    }
}
