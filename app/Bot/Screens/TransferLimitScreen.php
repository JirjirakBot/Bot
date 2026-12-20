<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminFormat;
use App\Support\Num;
use App\Support\TransferLimits;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔁 انتقال بین کاربران» — whether customers may send each other money at all, the daily cap on what
 * one customer sends others, and how many different senders into one wallet in a week make the owner
 * hear about it (TransferLimits). The two numbers are each one typed number, one step, cancelable;
 * 0 turns that limit off. The switch is one tap.
 */
class TransferLimitScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $set = TransferLimits::forTenant($context->tenant);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                ($set['enabled'] ? '🟢 ' : '🔴 ').'انتقال موجودی بین کاربران',
                callback_data: 'xferlimtog',
                style: $set['enabled'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(InlineKeyboardButton::make('✏️ سقف انتقال روزانه‌ی هر نفر', callback_data: 'xferlimcap'))
            ->addRow(InlineKeyboardButton::make('✏️ هشدار جمع شدن پول', callback_data: 'xferlimpool'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen('🔁 انتقال بین کاربران',
                $set['enabled']
                    ? 'مشتری‌ها می‌توانند از کیف پول‌شان به هم تومان منتقل کنند. موجودی هدیه و جایزه با انتقال هدیه می‌ماند و ارز نمی‌خرد.'
                    : 'انتقال موجودی خاموش است: دکمهٔ «🔄 انتقال موجودی» به مشتری‌ها نشان داده نمی‌شود و هیچ انتقالی انجام نمی‌شود.',
                '',
                Ui::field('🔄', 'انتقال موجودی', $set['enabled'] ? 'روشن' : 'خاموش'),
                Ui::field('💸', 'سقف انتقال روزانه‌ی هر نفر', self::cap($set['daily_cap'])),
                Ui::field('👥', 'هشدار جمع شدن پول', self::pool($set['pool_senders'])),
                '',
                'ℹ️ هشدار یعنی: اگر از این تعداد حساب مختلف یا بیشتر در '.Num::persian((string) TransferLimits::POOL_DAYS).' روز به یک نفر پول رسید، به شما خبر می‌دهیم (برای هر کیف پول هفته‌ای یک بار).',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «🟢/🔴 انتقال موجودی بین کاربران» — one tap flips it and redraws the screen. */
    public function toggle(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $on = ! TransferLimits::forTenant($context->tenant)['enabled'];
        TransferLimits::save($context->tenant, ['enabled' => $on]);
        AuditLog::record($context->tenant->id, 'wallet.transfer_limits', $context->telegramId(), $context->tenant, ['enabled' => $on]);
        $this->index($context);
    }

    public function askCap(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->wizard->arm($context->user(), 'xfercap');
        $context->bot->editMessageText(
            text: Ui::screen('💸 سقف انتقال روزانه‌ی هر نفر',
                Ui::field('📌', 'مقدار فعلی', self::cap(TransferLimits::forTenant($context->tenant)['daily_cap'])),
                '',
                'هر مشتری در روز حداکثر چند تومان به دیگران منتقل کند؟',
                'مبلغ را به تومان بفرستید؛ مثلاً 2000000. صفر یعنی بدون سقف.',
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `xfercap`. */
    public function saveCap(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $value = Num::intOrNull($text);
        if ($value === null || $value < 0) {
            $this->reask($context, $admin, 'xfercap', '❌ مبلغ را به تومان و فقط با عدد بفرستید؛ صفر یعنی بدون سقف:');

            return;
        }
        $this->store($context, $admin, 'daily_cap', $value, Ui::field('💸', 'سقف انتقال روزانه‌ی هر نفر', self::cap($value)));
    }

    public function askPool(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->wizard->arm($context->user(), 'xferpool');
        $context->bot->editMessageText(
            text: Ui::screen('👥 هشدار جمع شدن پول',
                Ui::field('📌', 'مقدار فعلی', self::pool(TransferLimits::forTenant($context->tenant)['pool_senders'])),
                '',
                'وقتی چند حساب مختلف در '.Num::persian((string) TransferLimits::POOL_DAYS).' روز به یک نفر پول منتقل کردند خبرتان کنیم؟',
                'یک عدد بین ۲ تا ۵۰ بفرستید؛ مثلاً 3. صفر یعنی خاموش.',
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `xferpool`. */
    public function savePool(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $value = Num::intOrNull($text);
        if ($value === null || ! ($value === 0 || ($value >= 2 && $value <= 50))) {
            $this->reask($context, $admin, 'xferpool', '❌ عددی بین ۲ تا ۵۰ بفرستید؛ صفر یعنی خاموش:');

            return;
        }
        $this->store($context, $admin, 'pool_senders', $value, Ui::field('👥', 'هشدار جمع شدن پول', self::pool($value)));
    }

    private function store(BotContext $context, BotUser $admin, string $key, int $value, string $line): void
    {
        TransferLimits::save($context->tenant, [$key => $value]);
        $this->wizard->disarm($admin);
        AuditLog::record($context->tenant->id, 'wallet.transfer_limits', (int) $admin->telegram_id, $context->tenant, [$key => $value]);
        $context->bot->sendMessage(
            text: Ui::screen('✅ ذخیره شد', $line),
            reply_markup: $this->backTo('admin:xferlim', '🔙 بازگشت'),
        );
    }

    private static function cap(int $value): string
    {
        return $value > 0 ? AdminFormat::money($value) : 'بدون سقف';
    }

    private static function pool(int $value): string
    {
        return $value > 0 ? 'از '.Num::persian((string) $value).' فرستنده' : 'خاموش';
    }
}
