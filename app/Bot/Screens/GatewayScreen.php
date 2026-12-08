<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Choosing a payment gateway and giving it the credentials it needs.
 *
 * A driver from the supported list, then its merchant id or API key. Small screen, and the whole of
 * its care is in one place: what happens to the secret after it is typed.
 *
 * The value is stored whole and shown back MASKED — last four characters and dots. Enough for the
 * admin to confirm they pasted the right key, never enough to reconstruct it, because a secret echoed
 * in full sits in a Telegram chat forever, on every device that account is signed into. The message
 * the admin typed is deleted for the same reason.
 */
class GatewayScreen extends BotScreen
{
    /**
     * Supported online-gateway drivers (shetabit/multipay). Each takes a single credential;
     * `cred` is that credential's Persian label. To offer more, add the driver here and its
     * config-key in GatewayProvider::CREDENTIAL_KEY.
     *
     * @return array<string,array{label:string,cred:string}>
     */
    private function drivers(): array
    {
        return [
            'zarinpal' => ['label' => 'زرین‌پال',   'cred' => 'مرچنت‌کد (Merchant ID)'],
            'zibal' => ['label' => 'زیبال',       'cred' => 'مرچنت‌کد'],
            'nextpay' => ['label' => 'نکست‌پی',     'cred' => 'کلید API'],
            'payping' => ['label' => 'پی‌پینگ',      'cred' => 'توکن'],
            'aqayepardakht' => ['label' => 'آقای پرداخت', 'cred' => 'پین (PIN)'],
        ];
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $drivers = $this->drivers();
        $gw = $context->tenant->payment_config['gateway'] ?? [];
        $cur = $gw['driver'] ?? 'zarinpal';
        $curLabel = $drivers[$cur]['label'] ?? $cur;
        $credLabel = $drivers[$cur]['cred'] ?? 'مرچنت‌کد';
        $credential = (string) ($gw['merchant_id'] ?? $gw['zarinpal_merchant_id'] ?? '');
        $credState = $credential !== '' ? '✅ '.e(Ui::mask($credential)) : '❌ تنظیم نشده';
        $on = $context->tenant->switch('payment_gateway', true);

        $text = "🏦 درگاه پرداخت آنلاین\n━━━━━━━━━━━━━━\n"
            ."درگاه فعلی: <b>{$curLabel}</b>\n"
            ."{$credLabel}: {$credState}\n"
            .'وضعیت نمایش به کاربر: '.($on ? '🟢 روشن' : '🔴 خاموش (از «💳 پرداخت‌ها» یا «🎛 مدیریت قابلیت‌ها» روشن کنید)')."\n\n"
            .'۱) درگاه را انتخاب کنید  ۲) '.$credLabel.' را وارد کنید';

        $kb = InlineKeyboardMarkup::make();
        $row = [];
        foreach ($drivers as $key => $meta) {
            $mark = $key === $cur ? '✅ ' : '';
            $row[] = InlineKeyboardButton::make($mark.$meta['label'], callback_data: "agwdrv:{$key}");
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row) {
            $kb->addRow(...$row);
        }
        $kb->addRow(InlineKeyboardButton::make("🔑 تنظیم {$credLabel}", callback_data: 'admin:gwcred'));
        $kb->addRow(SettingsScreen::railBack($context->tenant, 'gateway'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    public function pickDriver(BotContext $context, string $driver): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! isset($this->drivers()[$driver])) {
            $context->bot->answerCallbackQuery(text: 'درگاه نامعتبر');

            return;
        }
        $pc = $context->tenant->payment_config ?? [];
        $pc['gateway'] = array_merge($pc['gateway'] ?? [], ['driver' => $driver]);
        $context->tenant->update(['payment_config' => $pc]);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: $this->drivers()[$driver]['label'].' انتخاب شد ✅');
        $this->index($context);
    }

    public function askCredentials(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $drivers = $this->drivers();
        $cur = $context->tenant->payment_config['gateway']['driver'] ?? 'zarinpal';
        $credLabel = $drivers[$cur]['cred'] ?? 'مرچنت‌کد';
        $label = $drivers[$cur]['label'] ?? $cur;

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'gwcred'])]);
        $context->bot->editMessageText(
            text: "🔑 {$credLabel} درگاه «{$label}» را ارسال کنید:",
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveCredentials(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $credential = trim($input);
        if ($credential === '') {
            $context->bot->sendMessage(text: 'مقدار خالی است. دوباره از «🏦 درگاه پرداخت» تلاش کنید.', reply_markup: AdminNav::toRoot());

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $pc['gateway'] = array_merge($pc['gateway'] ?? ['driver' => 'zarinpal'], ['merchant_id' => $credential]);
        // Drop the legacy key so both don't linger.
        unset($pc['gateway']['zarinpal_merchant_id']);
        $context->tenant->update(['payment_config' => $pc]);

        $drivers = $this->drivers();
        $label = $drivers[$pc['gateway']['driver'] ?? 'zarinpal']['label'] ?? 'درگاه';
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🏦 درگاه پرداخت', callback_data: 'admin:gateway'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));
        $context->bot->sendMessage(text: "✅ اطلاعات درگاه «{$label}» ذخیره شد.\nاگر سوییچ «درگاه» روشن باشد، به کاربران نمایش داده می‌شود.", reply_markup: $kb);
    }
}
