<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\TonPaysProvider;
use App\Payments\Providers\VarizaProvider;
use App\Support\PublicUrl;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Settings for the Iranian card gateways — HooshPay (هوش‌پی), TonPays (تون‌پی), Variza and CubePay.
 *
 * Credentials are written to payment_config[rail], the only place the providers read, and are
 * per shop: there is no server-wide fallback, so a shop that has not entered its own key is simply
 * not offered the rail (PaymentKeyboard::railReady).
 *
 * Each credential is its own step. «🧭 راه‌اندازی مرحله‌به‌مرحله» walks them in order — HooshPay:
 * API key → secret → fee mode (a button picker, not typed) — and every prompt is cancelable. Each
 * field can also be edited alone from the screen.
 */
class IranGatewayScreen extends BotScreen
{
    /** Text credentials per rail, in the order the guided setup asks them. */
    private const RAILS = [
        'hooshpay' => [
            'label' => 'هوش‌پی',
            'emoji' => '🏦',
            'switch' => 'payment_hooshpay',
            'health' => HooshPayProvider::class,
            'fields' => [
                'api_key' => ['کلید API', "کلید API را از پنل هوش‌پی (بخش توسعه‌دهندگان) کپی کنید و بفرستید.\nکلید با «hp_live_» شروع می‌شود:"],
                'api_secret' => ['کلید رمز (API Secret)', "مقدار API Secret را از همان بخش پنل هوش‌پی بفرستید.\nبا آن امضای وب‌هوک‌های هوش‌پی بررسی می‌شود:"],
            ],
            'fee_mode' => true,
            'how' => "پس از تأیید پرداخت، هوش‌پی به ربات خبر می‌دهد و ربات یک‌بار هم مستقیم از هوش‌پی می‌پرسد؛ فقط پرداخت تأییدشده سفارش را تحویل می‌دهد.\nحداقل مبلغ سفارش ۱٬۰۰۰ تومان است؛ برای سفارش کمتر، این درگاه به‌صورت غیرفعال با ذکر حداقل مبلغ نشان داده می‌شود.",
        ],
        'tonpays' => [
            'label' => 'تون‌پی',
            'emoji' => '🏦',
            'switch' => 'payment_tonpays',
            'health' => TonPaysProvider::class,
            'fields' => [
                'api_key' => ['کلید API', "کلید API «استاندارد» را از پنل تون‌پی کپی کنید و بفرستید.\n(کلیدهای custom_tg و custom_web اینجا کار نمی‌کنند):"],
            ],
            'fee_mode' => false,
            'how' => "تون‌پی به ربات فقط «خبر» می‌دهد؛ ربات هر پرداخت را مستقیم از تون‌پی استعلام می‌کند و فقط پرداخت تأییدشده سفارش را تحویل می‌دهد.\nمشتری با لینک تلگرامی (و در صورت وجود، لینک مرورگر) پرداخت می‌کند.\n\n⚠️ تون‌پی فاکتور زیر ۲۰٬۰۰۰ تومان نمی‌پذیرد؛ برای خرید کمتر از این مبلغ (مثلاً پلن ۱۰٬۰۰۰ تومانی)، این درگاه به‌صورت غیرفعال با ذکر حداقل مبلغ نشان داده می‌شود و مشتری باید روش دیگری انتخاب کند.",
        ],
        'variza' => [
            'label' => 'واریزا',
            'emoji' => '🏦',
            'switch' => 'payment_variza',
            'health' => VarizaProvider::class,
            'fields' => [
                'api_key' => ['کلید API', "کلید API را از پروفایل واریزا (بخش «API Key») کپی کنید و بفرستید.\nواریزا آن را فقط یک بار نشان می‌دهد:"],
                'webhook_secret' => ['رمز وب‌هوک', "«webhook secret» را از پروفایل واریزا بفرستید.\nامضای هر وب‌هوک با آن بررسی می‌شود و بدون آن هیچ پرداختی تأیید نمی‌شود:"],
            ],
            'fee_mode' => false,
            'how' => "واریزا مسیری برای استعلام ندارد؛ پرداخت فقط با وب‌هوک امضاشدهٔ واریزا تأیید می‌شود. اگر مبلغ وب‌هوک با سفارش جور نباشد، سفارش تحویل نمی‌شود و به شما خبر می‌رسد.\nحداقل مبلغ سفارش ۱٬۰۰۰ تومان است.",
        ],
        'cubepay' => [
            'label' => 'کیوب‌پی',
            'emoji' => '🏦',
            'switch' => 'payment_cubepay',
            'health' => CubePayProvider::class,
            'fields' => [
                'api_token' => ['توکن API', 'توکن API را از ربات کیوب‌پی در تلگرام (بعد از تأیید حساب) بفرستید:'],
            ],
            'fee_mode' => false,
            'how' => "کیوب‌پی فقط «خبر» می‌دهد (وب‌هوکش امضا ندارد)؛ ربات هر پرداخت را مستقیم از کیوب‌پی استعلام می‌کند و فقط پرداخت تأییدشدهٔ هم‌مبلغ سفارش را تحویل می‌دهد.\nآدرس عمومی ربات باید https باشد.",
        ],
        'iranpay' => [
            'label' => 'ایران‌پی (تتراپی)',
            'emoji' => '🏦',
            'switch' => 'payment_iranpay',
            'health' => IranPayProvider::class,
            'fields' => [
                'api_key' => ['کلید API', 'کلید API درگاه را از پنل تتراپی (tetra98.com، جزئیات درگاه) کپی کنید و بفرستید:'],
                'webhook_key' => ['کلید وب‌هوک (اختیاری)', 'اگر در «تنظیمات» درگاه تتراپی کلید وب‌هوک ساخته‌اید (با whsec_ شروع می‌شود) بفرستید تا خبر پرداخت زودتر برسد؛ وگرنه «-» بفرستید:', true],
            ],
            'fee_mode' => false,
            'how' => "ربات هر پرداخت را مستقیم از تتراپی (verify) می‌پرسد و فقط پرداخت «paid» با همان شمارهٔ سفارش و مبلغ، سفارش را تحویل می‌دهد؛ وب‌هوک فقط یک خبر است و امضایش بررسی می‌شود.\nمبلغ‌ها در تتراپی ریالی است و ربات خودش تبدیل می‌کند. کارمزد را در پنل تتراپی تعیین می‌کنید.\n⚠️ شرط لازم: در پنل تتراپی، «تنظیمات» درگاه، آدرس وب‌سایت (https) یا آیدی ربات تلگرام همین فروشگاه را ثبت کنید. تتراپی آدرس بازگشت را فقط روی آن‌ها می‌پذیرد و بدون آن هیچ لینک پرداختی ساخته نمی‌شود (خطای INVALID_CALLBACK)؛ دکمهٔ «🩺 تست اتصال» همین علت را اگر رخ داده باشد نشان می‌دهد.",
        ],
        'abangateway' => [
            'label' => 'آبان‌گیت‌وی',
            'emoji' => '🏦',
            'switch' => 'payment_abangateway',
            'health' => AbanGatewayProvider::class,
            'fields' => [
                'api_token' => ['توکن API', 'توکن را از پنل آبان‌گیت‌وی (افزونه‌ها و اتصال ← کلیدها) بفرستید. توکن زنده با ag_live_ شروع می‌شود؛ ag_test_ آزمایشی است و پولی جابه‌جا نمی‌کند:'],
                'webhook_secret' => ['کلید امضای وب‌هوک', '«کلید امضا» را از همان بخش پنل بفرستید. امضای هر وب‌هوک با آن بررسی می‌شود و بدون آن پرداخت تأیید نمی‌شود:'],
            ],
            'fee_mode' => false,
            'how' => "آبان‌گیت‌وی کارت‌به‌کارت را خودکار تأیید می‌کند. مشتری به صفحهٔ پرداخت می‌رود و «مبلغ دقیق» (چند ریال بیشتر از سفارش) را به کارت شما واریز می‌کند. وب‌هوک امضاشده فقط خبر می‌دهد؛ ربات فاکتور را از آبان‌گیت‌وی می‌خواند و تأیید نهایی می‌گیرد، و فقط پرداخت هم‌مبلغ سفارش را تحویل می‌دهد.\nکارمزد از کیف پول کارمزد پنل آبان‌گیت‌وی کم می‌شود؛ اگر خالی باشد فاکتور ساخته نمی‌شود.",
        ],
        'cubecrypto' => [
            'label' => 'کیوب‌پی (ارز دیجیتال)',
            'emoji' => '🪙',
            'switch' => 'payment_cubecrypto',
            'health' => CubeCryptoProvider::class,
            'fields' => [
                'api_token' => ['توکن API', 'همان توکن API کیوب‌پی را بفرستید (از ربات کیوب‌پی در تلگرام). روش‌های کارت و ارز را در ربات کیوب‌پی، «فروشگاه من ← روش‌های پرداخت»، روشن کنید:'],
            ],
            'fee_mode' => false,
            'how' => "کیوب‌پی با «روتر یکپارچه» کار می‌کند: بسته به تنظیم حساب شما در ربات کیوب‌پی، مشتری در صفحهٔ کیوب‌پی فقط کارت، فقط ارز (USDT-BEP20 / TRX / TON) یا هر دو را می‌بیند و خودش انتخاب می‌کند. ربات وضعیت هر پرداخت را مستقیم از کیوب‌پی می‌پرسد و فقط «تأییدشده» (کارت) یا «finished» (ارز) سفارش را تحویل می‌دهد؛ کال‌بک کیوب‌پی فقط یک خبر است.\nمبلغ به تومان فرستاده می‌شود و تبدیل به ارز را کیوب‌پی انجام می‌دهد. روش «کیوب‌پی» جدا (فقط کارت‌به‌کارت) هم هست؛ هر دو یک توکن دارند.\nآدرس عمومی ربات باید https باشد.",
        ],
    ];

    public function index(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $spec = self::RAILS[$rail];
        $tenant = $context->tenant;
        $config = $tenant->payment_config[$rail] ?? [];
        $on = Switches::enabled($tenant, $spec['switch']);

        $lines = [Ui::field('📌', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش (پیش‌فرض)')];

        foreach ($spec['fields'] as $key => [$label]) {
            $value = trim((string) ($config[$key] ?? ''));
            $lines[] = Ui::field('•', $label, $value === '' ? '❌ تنظیم نشده' : '✅ '.Ui::mask($value));
        }

        if ($spec['fee_mode']) {
            $mode = $this->feeMode($config);
            $lines[] = Ui::field('•', 'کارمزد', HooshPayProvider::FEE_MODES[$mode]);
        }

        $lines[] = '';

        if ($on && ! $this->configured($rail, $config)) {
            $lines[] = '⚠️ این روش روشن است ولی تنظیماتش کامل نیست؛';
            $lines[] = 'تا کامل نشود، مشتری نمی‌تواند با آن پرداخت کند.';
        } elseif (! $on) {
            $lines[] = 'بعد از تکمیل کلیدها، این روش را از «💳 پرداخت‌ها» روشن کنید.';
        } else {
            $lines[] = 'کلیدها فقط روی این فروشگاه اعمال می‌شوند و به کسی نمایش داده نمی‌شوند.';
        }

        $lines[] = '';
        $lines[] = $spec['how'];
        if ($rail === 'variza') {
            // One address per seller: Variza's profile holds a single callback_url.
            $lines[] = '';
            $lines[] = '🔗 آدرس وب‌هوک را در پروفایل واریزا (callback_url) بگذارید:';
            $lines[] = PublicUrl::base().'/webhooks/variza/'.$tenant->id;
        }

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('🧭 راه‌اندازی مرحله‌به‌مرحله', callback_data: "igstart:{$rail}", style: Ui::PRIMARY));

        foreach ($spec['fields'] as $key => [$label]) {
            $kb->addRow(new InlineKeyboardButton('✏️ '.$label, callback_data: "igset:{$rail}:{$key}"));
        }

        if ($spec['fee_mode']) {
            $kb->addRow(new InlineKeyboardButton('✏️ نحوهٔ کارمزد', callback_data: "igfeepick:{$rail}"));
        }

        $kb->addRow(new InlineKeyboardButton('🩺 تست اتصال', callback_data: "igtest:{$rail}"));
        $kb->addRow(SettingsScreen::railBack($tenant, $rail));

        $context->bot->editMessageText(text: Ui::screen($spec['emoji'].' '.$spec['label'], ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Guided setup: the first credential still missing — or the first one, when all are present. */
    public function start(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->prompt($context, $context->user(), $rail, array_key_first(self::RAILS[$rail]['fields']), chain: true, edit: true);
        $context->bot->answerCallbackQuery();
    }

    public function askField(BotContext $context, string $rail, string $field): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail]['fields'][$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->prompt($context, $context->user(), $rail, $field, chain: false, edit: true);
        $context->bot->answerCallbackQuery();
    }

    private function prompt(BotContext $context, BotUser $user, string $rail, string $field, bool $chain, bool $edit): void
    {
        $fields = array_keys(self::RAILS[$rail]['fields']);
        [$label, $prompt] = self::RAILS[$rail]['fields'][$field];
        $step = (int) array_search($field, $fields, true) + 1;
        $total = count($fields) + (self::RAILS[$rail]['fee_mode'] ? 1 : 0);

        $this->ask(
            $context,
            $user,
            "igfield:{$rail}:{$field}:".($chain ? 'c' : 's'),
            Ui::screen('✏️ '.$label, $prompt, '', 'برای پاک‌کردن این مقدار، «-» بفرستید.'),
            $chain ? $step : 0,
            $chain ? $total : 0,
            edit: $edit,
        );
    }

    /** TextRouter step — `igfield:{rail}:{field}:{c|s}`. */
    public function saveField(BotContext $context, BotUser $admin, string $target, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        [$rail, $field, $mode] = array_pad(explode(':', $target, 3), 3, 's');

        if (! isset(self::RAILS[$rail]['fields'][$field])) {
            return;
        }

        [$label] = self::RAILS[$rail]['fields'][$field];
        $value = trim($value);
        $this->forgetTyped($context);
        $clearing = $value === '-';

        // Every key either gateway issues is long; a short string is a mis-paste, and storing it
        // turns into «payment failed» at a customer's checkout rather than an error the seller sees now.
        if (! $clearing && (mb_strlen($value) < 8 || preg_match('/\s/u', $value))) {
            $this->reask($context, $admin, "igfield:{$target}",
                'این مقدار برای یک کلید معتبر نیست (کوتاه است یا فاصله دارد). دوباره کپی کنید و بفرستید:');

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $section = $pc[$rail] ?? [];
        $section[$field] = $clearing ? '' : $value;
        $pc[$rail] = $section;
        $context->tenant->update(['payment_config' => $pc]);

        $context->bot->sendMessage(text: Ui::screen(
            $clearing ? '🗑 پاک شد' : '✅ ذخیره شد',
            Ui::field('•', $label, $clearing ? '—' : Ui::mask($value)),
        ));

        if ($mode !== 'c' || $clearing) {
            $context->bot->sendMessage(text: 'ادامه:', reply_markup: $this->backTo("admin:{$rail}", self::RAILS[$rail]['emoji'].' '.self::RAILS[$rail]['label']));

            return;
        }

        // Guided setup: on to the next credential, then the fee mode, then the screen.
        $fields = array_keys(self::RAILS[$rail]['fields']);
        $next = $fields[(int) array_search($field, $fields, true) + 1] ?? null;

        if ($next !== null) {
            $this->prompt($context, $admin, $rail, $next, chain: true, edit: false);

            return;
        }

        if (self::RAILS[$rail]['fee_mode']) {
            $this->sendFeePicker($context);

            return;
        }

        $context->bot->sendMessage(text: Ui::screen('✅ راه‌اندازی تمام شد', 'حالا این روش را از «💳 پرداخت‌ها» روشن کنید.'),
            reply_markup: $this->backTo("admin:{$rail}", self::RAILS[$rail]['emoji'].' '.self::RAILS[$rail]['label']));
    }

    public function pickFeeMode(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! (self::RAILS[$rail]['fee_mode'] ?? false)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $current = $this->feeMode($context->tenant->payment_config[$rail] ?? []);
        $kb = new InlineKeyboardMarkup;

        foreach (HooshPayProvider::FEE_MODES as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(($mode === $current ? '✅ ' : '').$label, callback_data: "igfee:{$mode}"));
        }

        $back = "admin:{$rail}";
        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: $back));

        $context->bot->editMessageText(text: $this->feePickerText(), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    private function sendFeePicker(BotContext $context): void
    {
        $current = $this->feeMode($context->tenant->fresh()?->payment_config['hooshpay'] ?? []);
        $kb = new InlineKeyboardMarkup;

        foreach (HooshPayProvider::FEE_MODES as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(($mode === $current ? '✅ ' : '').$label, callback_data: "igfee:{$mode}"));
        }

        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'admin:hooshpay'));

        $context->bot->sendMessage(text: $this->feePickerText(), reply_markup: $kb);
    }

    private function feePickerText(): string
    {
        return Ui::screen('✏️ نحوهٔ کارمزد هوش‌پی', 'کارمزد درگاه را چه کسی بپردازد؟', '',
            '• با فروشنده: مشتری دقیقاً مبلغ سفارش را می‌پردازد و کارمزد از اعتبار شما کم می‌شود.',
            '• با مشتری: کارمزد روی مبلغ پرداختی مشتری اضافه می‌شود.',
            '• نصف‌نصف: هر طرف نیمی از کارمزد را می‌پردازد.');
    }

    public function setFeeMode(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(HooshPayProvider::FEE_MODES[$mode])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $pc['hooshpay'] = array_merge($pc['hooshpay'] ?? [], ['fee_mode' => $mode]);
        $context->tenant->update(['payment_config' => $pc]);

        $context->bot->answerCallbackQuery(text: 'ذخیره شد.');
        $this->index($context, 'hooshpay');
    }

    public function test(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail]['health'])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $spec = self::RAILS[$rail];
        $context->bot->answerCallbackQuery(text: 'در حال بررسی…');

        $h = app($spec['health'])->health($context->tenant);

        $context->bot->sendMessage(
            text: Ui::screen(
                $h['ok'] ? '✅ اتصال برقرار است' : '⚠️ هنوز آماده نیست',
                Ui::field('📡', 'دسترسی به سرویس', $h['reachable'] ? '✅ بله' : '❌ خیر'),
                Ui::field('🔑', 'کلید', match ($h['key']) {
                    true => '✅ معتبر',
                    false => '❌ پذیرفته نشد',
                    default => '— بررسی نشد',
                }),
                '',
                $h['message'],
                '',
                'این تست فقط اتصال و کلید را بررسی می‌کند. برای اطمینان از کل مسیر، یک خرید کوچک انجام دهید.',
            ),
            reply_markup: $this->backTo("admin:{$rail}", $spec['emoji'].' '.$spec['label']),
        );
    }

    private function feeMode(array $config): string
    {
        $mode = (string) ($config['fee_mode'] ?? '');

        return isset(HooshPayProvider::FEE_MODES[$mode]) ? $mode : 'seller';
    }

    private function configured(string $rail, array $config): bool
    {
        foreach (self::RAILS[$rail]['fields'] as $key => $field) {
            // A field marked optional (third element) never blocks the rail.
            if (($field[2] ?? false) !== true && trim((string) ($config[$key] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }
}
