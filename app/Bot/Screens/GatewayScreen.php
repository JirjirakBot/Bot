<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Payments\Providers\GatewayProvider;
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
        $credential = GatewayProvider::credentialFor($context->tenant, $cur);
        $credState = $credential !== '' ? '✅ '.e(Ui::mask($credential)) : '❌ تنظیم نشده';
        $on = $context->tenant->switch('payment_gateway', true);

        $text = "🏦 درگاه پرداخت آنلاین\n━━━━━━━━━━━━━━\n"
            ."درگاه فعلی: <b>{$curLabel}</b>\n"
            ."{$credLabel}: {$credState}\n"
            .'وضعیت نمایش به کاربر: '.($on ? '🟢 روشن' : '🔴 خاموش (از «💳 پرداخت‌ها» یا «🎛 مدیریت قابلیت‌ها» روشن کنید)')."\n\n"
            .'۱) درگاه را انتخاب کنید  ۲) '.$credLabel.' را وارد کنید';

        $kb = new InlineKeyboardMarkup;
        $row = [];
        foreach ($drivers as $key => $meta) {
            $mark = $key === $cur ? '✅ ' : '';
            $row[] = new InlineKeyboardButton($mark.$meta['label'], callback_data: "agwdrv:{$key}");
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row) {
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton("🔑 تنظیم {$credLabel}", callback_data: 'admin:gwcred', style: $credential === '' ? Ui::PRIMARY : null));
        if ($credential !== '') {
            $kb->addRow(new InlineKeyboardButton('🩺 تست اتصال', callback_data: 'admin:gwtest'));
        }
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
        $gw = $pc['gateway'] ?? [];
        // Each driver keeps its own key: the one being left behind is set aside (its open invoices are still verified
        // with it) and the one being picked brings back its own, or none.
        $old = (string) ($gw['driver'] ?? 'zarinpal');
        $keys = array_filter([...($gw['keys'] ?? []), $old => GatewayProvider::credentialFor($context->tenant, $old)], fn ($k) => $k !== '');
        unset($gw['zarinpal_merchant_id']);
        $pc['gateway'] = array_merge($gw, ['driver' => $driver, 'keys' => $keys, 'merchant_id' => (string) ($keys[$driver] ?? '')]);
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
            text: "🔑 {$credLabel} درگاه «{$label}» را بفرستید:\n\nپیام شما بعد از ذخیره از چت پاک می‌شود. برای حذف کلید فعلی، «-» بفرستید.",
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

        $this->forgetTyped($context);
        $clearing = $credential === '-';
        // Every key these gateways issue is longer than this and has no space in it; anything else is a mis-paste
        // that would be found by a customer at the checkout.
        if (! $clearing && (mb_strlen($credential) < 6 || preg_match('/\s/u', $credential))) {
            $this->reask($context, $admin, 'gwcred', 'این مقدار شبیه کلید درگاه نیست (کوتاه است یا فاصله دارد). دوباره کپی کنید و بفرستید:');

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $gw = $pc['gateway'] ?? [];
        $driver = (string) ($gw['driver'] ?? 'zarinpal');
        $gw['keys'] = array_filter([...($gw['keys'] ?? []), $driver => $clearing ? '' : $credential], fn ($k) => $k !== '');
        $pc['gateway'] = array_merge($gw, ['driver' => $driver, 'merchant_id' => $clearing ? '' : $credential]);
        // Drop the legacy key so both don't linger.
        unset($pc['gateway']['zarinpal_merchant_id']);
        $context->tenant->update(['payment_config' => $pc]);

        $drivers = $this->drivers();
        $label = $drivers[$pc['gateway']['driver'] ?? 'zarinpal']['label'] ?? 'درگاه';
        AuditLog::record((int) $context->tenant->id, 'payment.gateway_key_changed', (int) $admin->telegram_id, null, ['driver' => $driver, 'cleared' => $clearing]);
        $kb = new InlineKeyboardMarkup;
        if (! $clearing) {
            $kb->addRow(new InlineKeyboardButton('🩺 تست اتصال', callback_data: 'admin:gwtest', style: Ui::PRIMARY));
        }
        $kb->addRow(new InlineKeyboardButton('🏦 درگاه پرداخت', callback_data: 'admin:gateway'));
        $context->bot->sendMessage(text: $clearing
            ? "🗑 کلید درگاه «{$label}» پاک شد. تا کلید تازه ندهید، این درگاه به مشتری نشان داده نمی‌شود."
            : "✅ کلید درگاه «{$label}» ذخیره شد.\nبا «🩺 تست اتصال» مطمئن شوید درگاه آن را می‌پذیرد.", reply_markup: $kb);
    }

    /** «🩺 تست اتصال» — see GatewayProvider::health(). */
    public function test(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $context->bot->answerCallbackQuery(text: 'در حال بررسی…');
        $h = app(GatewayProvider::class)->health($context->tenant);

        $context->bot->sendMessage(
            text: Ui::screen($h['ok'] ? '✅ درگاه آماده است' : '⚠️ درگاه هنوز کار نمی‌کند', $h['message']),
            reply_markup: $this->backTo('admin:gateway', '🏦 درگاه پرداخت'),
        );
    }
}
