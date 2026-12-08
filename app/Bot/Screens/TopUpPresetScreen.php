<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\Num;
use App\Support\TopUpPresets;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔢 گزینه‌های افزایش حجم / زمان» — the quick-pick buttons a customer sees when they top up a service.
 *
 * Under «💵 قیمت‌های پایه», beside the per-GB and per-day price they are chosen for. One list per kind
 * (gigabytes, days) and the same screen for both: the numbers, a 🗑 on each, ➕ to add one — typed as
 * one number per step, cancelable — and «♻️ بازگشت به پیش‌فرض». See Support\TopUpPresets for the rules.
 *
 * Callbacks are literal per kind (`tpgb…` / `tpdays…`) rather than `tp:{kind}:…`, so none is a prefix
 * of another that could swallow it.
 */
class TopUpPresetScreen extends BotScreen
{
    public const SCOPE = 'catalog';

    /** kind => [list title, unit, add / delete / reset callbacks, the typed step's awaiting token]. */
    private const KINDS = [
        TopUpPresets::GB => ['➕ گزینه‌های افزایش حجم', 'گیگ', ['add' => 'tpgbadd', 'del' => 'tpgbdel', 'def' => 'tpgbdef'], 'tpgbval'],
        TopUpPresets::DAYS => ['📅 گزینه‌های افزایش زمان', 'روز', ['add' => 'tpdaysadd', 'del' => 'tpdaysdel', 'def' => 'tpdaysdef'], 'tpdaysval'],
    ];

    public function gb(BotContext $context): void
    {
        $this->index($context, TopUpPresets::GB);
    }

    public function days(BotContext $context): void
    {
        $this->index($context, TopUpPresets::DAYS);
    }

    public function askGb(BotContext $context): void
    {
        $this->askAdd($context, TopUpPresets::GB);
    }

    public function askDays(BotContext $context): void
    {
        $this->askAdd($context, TopUpPresets::DAYS);
    }

    public function saveGb(BotContext $context, BotUser $admin, string $text): void
    {
        $this->saveAdd($context, $admin, TopUpPresets::GB, $text);
    }

    public function saveDays(BotContext $context, BotUser $admin, string $text): void
    {
        $this->saveAdd($context, $admin, TopUpPresets::DAYS, $text);
    }

    public function removeGb(BotContext $context, int $value): void
    {
        $this->remove($context, TopUpPresets::GB, $value);
    }

    public function removeDays(BotContext $context, int $value): void
    {
        $this->remove($context, TopUpPresets::DAYS, $value);
    }

    public function resetGb(BotContext $context): void
    {
        $this->resetKind($context, TopUpPresets::GB);
    }

    public function resetDays(BotContext $context): void
    {
        $this->resetKind($context, TopUpPresets::DAYS);
    }

    private function index(BotContext $context, string $kind, ?string $notice = null): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $this->draw($context, $kind, $notice);
        $context->bot->answerCallbackQuery();
    }

    private function draw(BotContext $context, string $kind, ?string $notice = null, bool $send = false): void
    {
        [$title, $unit, $cb] = self::KINDS[$kind];
        $list = TopUpPresets::get($context->tenant, $kind);
        $custom = TopUpPresets::isCustom($context->tenant, $kind);

        $text = Ui::screen(
            $title,
            'دکمه‌های آماده‌ای که مشتری هنگام افزایش سرویس می‌بیند؛ «✏️ مقدار دلخواه» همیشه کنارشان هست.',
            '',
            Ui::field('🔢', 'گزینه‌ها', implode('، ', array_map(fn (int $n) => Num::persian((string) $n).' '.$unit, $list))),
            Ui::field('📌', 'وضعیت', $custom ? 'سفارشی' : 'پیش‌فرض'),
            'حداکثر '.Num::persian((string) TopUpPresets::MAX).' گزینه؛ همیشه از کم به زیاد نمایش داده می‌شوند.',
            ...($notice !== null ? ['', $notice] : []),
        );

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن گزینه', callback_data: $cb['add']));
        foreach (array_chunk($list, 2) as $chunk) {
            $kb->addRow(...array_map(
                fn (int $n) => InlineKeyboardButton::make('🗑 '.Num::persian((string) $n).' '.$unit, callback_data: $cb['del'].':'.$n),
                $chunk,
            ));
        }
        if ($custom) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگشت به پیش‌فرض', callback_data: $cb['def']));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:values'));

        if ($send) {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        } else {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
        }
    }

    private function askAdd(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        [, $unit, , $step] = self::KINDS[$kind];
        if (count(TopUpPresets::get($context->tenant, $kind)) >= TopUpPresets::MAX) {
            $context->bot->answerCallbackQuery(
                text: 'حداکثر '.Num::persian((string) TopUpPresets::MAX).' گزینه مجاز است؛ ابتدا یکی را حذف کنید.',
                show_alert: true,
            );

            return;
        }
        [$min, $max] = TopUpPresets::range($kind);
        $this->ask(
            $context,
            $context->user(),
            $step,
            '➕ گزینهٔ جدید ('.$unit.")\nیک عدد صحیح بین ".Num::persian((string) $min).' و '.Num::persian((string) $max).' بفرستید:',
            edit: true,
        );
        $context->bot->answerCallbackQuery();
    }

    private function saveAdd(BotContext $context, BotUser $admin, string $kind, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        [, , , $step] = self::KINDS[$kind];

        // A WHOLE number, exactly as typed. Num::intOrNull() would read «2.5» as 25 and «1,2» as 12 —
        // a misread preset is a button that sells ten times what it says. decimalOrNull() refuses
        // anything that is not one plain number, and a fraction is refused here.
        $value = Num::decimalOrNull($text);
        if ($value === null || $value != floor($value)) {
            $this->reask($context, $admin, $step, '❌ فقط یک عدد صحیح بفرستید؛ مثلاً 20');

            return;
        }

        $why = TopUpPresets::add($context->tenant, $kind, (int) $value);
        if ($why !== null) {
            if (count(TopUpPresets::get($context->tenant, $kind)) >= TopUpPresets::MAX) {
                // Full: re-asking can never succeed, so end the step on the list instead of looping.
                $this->wizard->clear($admin);
                $this->draw($context, $kind, '⚠️ '.$why, send: true);

                return;
            }
            $this->reask($context, $admin, $step, '❌ '.$why);

            return;
        }

        AuditLog::record($context->tenant->id, 'topup_presets.add', (int) $admin->telegram_id, null, ['kind' => $kind, 'value' => (int) $value]);
        $this->wizard->clear($admin);
        $this->draw($context, $kind, '✅ اضافه شد.', send: true);
    }

    private function remove(BotContext $context, string $kind, int $value): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $why = TopUpPresets::remove($context->tenant, $kind, $value);
        if ($why !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);
            $this->draw($context, $kind);

            return;
        }
        AuditLog::record($context->tenant->id, 'topup_presets.remove', (int) $context->bot->userId(), null, ['kind' => $kind, 'value' => $value]);
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->draw($context, $kind);
    }

    private function resetKind(BotContext $context, string $kind): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        TopUpPresets::reset($context->tenant, $kind);
        AuditLog::record($context->tenant->id, 'topup_presets.reset', (int) $context->bot->userId(), null, ['kind' => $kind]);
        $context->bot->answerCallbackQuery(text: 'به پیش‌فرض برگشت ♻️');
        $this->draw($context, $kind);
    }
}
