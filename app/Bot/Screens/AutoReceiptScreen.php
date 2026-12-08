<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AutoReceiptApproval;
use App\Support\Num;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «⏱ تأیید خودکار رسید با تأخیر» — the switch and its three knobs (delay, largest amount, customer's approved payments). Each knob is
 * its own one-prompt step, cancelable, and a setting can be put back to «none» with its own button. The logic is
 * Support\AutoReceiptApproval; the sweep is `bot:auto-approve-receipts`.
 */
class AutoReceiptScreen extends BotScreen
{
    private const BACK = 'admin:autoreceipt';

    /** field => [button label, prompt, min, max, unit] */
    private const FIELDS = [
        'delay' => ['⏳ مهلت (دقیقه)', 'چند دقیقه بعد از ارسال رسید، اگر هیچ ادمینی تصمیم نگرفت، خودکار تأیید شود؟ یک عدد بین ۱ تا ۱۴۴۰ بفرستید:', AutoReceiptApproval::MIN_DELAY, AutoReceiptApproval::MAX_DELAY, 'دقیقه'],
        'max_amount' => ['💰 سقف مبلغ', 'بیشترین مبلغ (تومان) که خودکار تأیید شود چقدر باشد؟ رسیدهای بالاتر همیشه دستی می‌مانند. فقط عدد بفرستید:', 1, 100_000_000_000, 'تومان'],
        'min_prior' => ['🧾 حداقل خرید قبلی', 'مشتری باید حداقل چند پرداخت تأییدشدهٔ قبلی داشته باشد تا رسیدش خودکار تأیید شود؟ فقط عدد بفرستید:', 1, 1000, 'پرداخت'],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $on = AutoReceiptApproval::enabled($tenant);
        $s = AutoReceiptApproval::settings($tenant);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(Switches::button($tenant, AutoReceiptApproval::SWITCH, 'تأیید خودکار رسید با تأخیر'));
        foreach (self::FIELDS as $field => [$label]) {
            $kb->addRow(InlineKeyboardButton::make('✏️ '.$label, callback_data: "arset:{$field}"));
        }
        if ($s['max_amount'] > 0 || $s['min_prior'] > 0) {
            $kb->addRow(
                ...array_values(array_filter([
                    $s['max_amount'] > 0 ? InlineKeyboardButton::make('🗑 برداشتن سقف مبلغ', callback_data: 'arclear:max_amount') : null,
                    $s['min_prior'] > 0 ? InlineKeyboardButton::make('🗑 برداشتن شرط خرید قبلی', callback_data: 'arclear:min_prior') : null,
                ])),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 قوانین پرداخت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen('⏱ تأیید خودکار رسید با تأخیر',
                Ui::field('📌', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش (پیش‌فرض)'),
                Ui::field('⏳', 'مهلت', Num::persian((string) $s['delay']).' دقیقه پس از ارسال رسید'),
                Ui::field('💰', 'سقف مبلغ', $s['max_amount'] > 0 ? Ui::toman($s['max_amount']) : 'بدون سقف'),
                Ui::field('🧾', 'حداقل خرید قبلی', $s['min_prior'] > 0 ? Num::persian((string) $s['min_prior']).' پرداخت تأییدشده' : 'بدون شرط'),
                '',
                'رسید کارت‌به‌کارتی که تا پایان مهلت هیچ ادمینی دربارهٔ آن تصمیم نگرفته باشد، خودکار تأیید می‌شود. تا آن موقع تأیید یا رد شما مقدم است و روی کارت رسید شمارش معکوس دیده می‌شود.',
                'فقط رسیدی خودکار تأیید می‌شود که: به ادمین‌ها نشان داده شده، تصویرش تکراری یا مصرف‌شده نیست، مشتری مسدود یا دارای سابقهٔ رسید جعلی نیست و سقف و شرط بالا را دارد.',
                'واریز دستی ارز دیجیتال خودکار تأیید نمی‌شود، چون ربات تراکنش را در شبکه نمی‌خواند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `arset:{field}` */
    public function askField(BotContext $context, string $field): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::FIELDS[$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->ask($context, $context->user(), "ar{$field}", Ui::screen('✏️ '.self::FIELDS[$field][0], self::FIELDS[$field][1]), edit: true);
    }

    /** TextRouter `ardelay` / `armax_amount` / `armin_prior` — the target carries the field name. */
    public function saveDelay(BotContext $context, BotUser $admin, string $text): void
    {
        $this->save($context, $admin, 'delay', $text);
    }

    public function saveMaxAmount(BotContext $context, BotUser $admin, string $text): void
    {
        $this->save($context, $admin, 'max_amount', $text);
    }

    public function saveMinPrior(BotContext $context, BotUser $admin, string $text): void
    {
        $this->save($context, $admin, 'min_prior', $text);
    }

    private function save(BotContext $context, BotUser $admin, string $field, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'finance')) {
            return;
        }
        [, $prompt, $min, $max, $unit] = self::FIELDS[$field];
        $value = Num::intOrNull($text);
        if ($value === null || $value < $min || $value > $max) {
            $this->reask($context, $admin, "ar{$field}", '❌ عدد معتبر نیست؛ باید بین '.Num::persian((string) $min).' و '.Num::persian(number_format($max))." {$unit} باشد. دوباره بفرستید:");

            return;
        }

        AutoReceiptApproval::set($context->tenant, $field, $value);
        AuditLog::record($context->tenant->id, 'auto_receipt.changed', (int) $admin->telegram_id, $context->tenant, ['field' => $field, 'value' => $value]);
        $meta = $admin->meta ?? [];
        unset($meta['awaiting'], $meta['step_trail']);
        $admin->update(['meta' => $meta]);

        $context->bot->sendMessage(text: '✅ ذخیره شد.', reply_markup: $this->backTo(self::BACK, '⏱ تأیید خودکار با تأخیر'));
    }

    /** `arclear:{field}` — put a limit back to «none». */
    public function clear(BotContext $context, string $field): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! in_array($field, ['max_amount', 'min_prior'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        AutoReceiptApproval::set($context->tenant, $field, 0);
        AuditLog::record($context->tenant->id, 'auto_receipt.changed', $context->telegramId(), $context->tenant, ['field' => $field, 'value' => 0]);
        $context->bot->answerCallbackQuery(text: 'برداشته شد');
        $this->index($context);
    }
}
