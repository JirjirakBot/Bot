<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Payments\Providers\CryptomusProvider;
use App\Payments\Providers\NowPaymentsProvider;
use App\Payments\Providers\PlisioProvider;
use App\Services\ExchangeRate;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Settings for the crypto rails — NowPayments, Cryptomus and Plisio.
 *
 * The first two shipped as a bare on/off switch, under a comment in the payments hub asserting that
 * «both are a key pasted into the gateway credentials, so the rail row is the toggle and nothing
 * else». That was not true of either. The gateway credential screen writes
 * `payment_config['gateway']['merchant_id']`; NowPayments reads `payment_config['nowpay']`
 * and Cryptomus reads `payment_config['crypto']`. Nothing in the bot ever wrote to either key, so a
 * seller could turn a crypto rail on and had no way at all to tell it whose account to pay into.
 *
 * ── Which is the half that made it urgent ───────────────────────────────────────────────────
 *
 * The two original providers used to fall back to a server-wide key from the environment when the
 * tenant had none. On a single-tenant install that is a convenience. When the install hosts reseller
 * sub-bots it meant a seller who switched Cryptomus on, with nothing configured, took their
 * customers' money into the SERVER OPERATOR'S merchant account — silently, with a successful
 * checkout and a happy customer. This screen used to WARN about that, which is the wrong tool for a
 * state that should not be reachable: the fallback is gone, the providers refuse to build an invoice
 * without the shop's own key, and the rail's button is not drawn until one is set.
 *
 * Plisio never had the fallback, which is why the state it describes is now the only one all three
 * rails have: configured, or not offered.
 *
 * One screen for all of them because they are the same shape — a credential or two and a conversion
 * rate — and a shop that has configured one should not have to learn a different screen for the
 * next. What differs between them is declared in RAILS rather than branched on by name: whether the
 * provider has a sandbox to switch to, and whether it can be asked whether it is working.
 */
class CryptoRailScreen extends BotScreen
{
    /**
     * What each rail is called, which switch gates it, and the fields it actually reads.
     */
    private const RAILS = [
        'nowpay' => [
            'label' => 'NowPayments',
            'emoji' => '🪙',
            'switch' => 'payment_nowpay',
            'sandbox' => true,
            'health' => NowPaymentsProvider::class,
            'fields' => [
                'api_key' => ['کلید API', 'کلید API را از پنل NowPayments کپی کنید و بفرستید:', 'secret'],
                'ipn_secret' => ['کلید IPN (اختیاری)', "مقدار IPN Secret را از بخش Payment Settings پنل NowPayments بفرستید.\n\nاختیاری است: بدون آن هم پرداخت‌ها تأیید می‌شوند، اما ربات مجبور است برای هر پرداخت یک‌بار دیگر از NowPayments بپرسد. با آن، سریع‌تر و مطمئن‌تر است.", 'optional_secret'],
                'usd_irt_rate' => ['نرخ دلار', 'هر دلار چند تومان حساب شود؟ فقط عدد بفرستید:', 'rate'],
            ],
        ],
        'plisio' => [
            'label' => 'Plisio',
            'emoji' => '🟣',
            'switch' => 'payment_plisio',
            'health' => PlisioProvider::class,
            'fields' => [
                // One credential, and the screen says which one it is: Plisio's dashboard shows a
                // «Secret key» and a «Shop ID», and pasting the id is the mistake this label exists
                // to prevent. The same key signs the callback, so there is no second field.
                'api_key' => ['کلید مخفی (Secret key)', "مقدار «Secret key» را از صفحهٔ API » Api settings پنل Plisio کپی کنید و بفرستید:\n\nهمین یک کلید هم برای ساخت فاکتور و هم برای تأیید پرداخت استفاده می‌شود.", 'secret'],
                'usd_irt_rate' => ['نرخ دلار', 'هر دلار چند تومان حساب شود؟ فقط عدد بفرستید:', 'rate'],
                // Optional, and left to Plisio when unset: the sensible window depends on how long
                // the chosen coin takes to confirm, which Plisio knows and this bot does not.
                'expire_min' => ['مهلت پرداخت فاکتور', "فاکتور کریپتو چند دقیقه معتبر بماند؟ فقط عدد بفرستید (مثلاً ۶۰).\n\nاگر تنظیمش نکنید، خود Plisio تصمیم می‌گیرد — مهلت مناسب به سرعت تأیید همان ارز بستگی دارد.", 'optional_number'],
            ],
        ],
        'crypto' => [
            'label' => 'Cryptomus',
            'emoji' => '💠',
            'switch' => 'payment_crypto',
            'health' => CryptomusProvider::class,
            'fields' => [
                'cryptomus_merchant_id' => ['شناسهٔ مرچنت', 'Merchant ID را از پنل Cryptomus بفرستید:', 'plain'],
                'cryptomus_api_key' => ['کلید API', 'کلید API پرداخت (Payment API key) را بفرستید:', 'secret'],
                'usdt_irt_rate' => ['نرخ تتر', 'هر تتر چند تومان حساب شود؟ فقط عدد بفرستید:', 'rate'],
            ],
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
        $on = $tenant->switch($spec['switch'], true);

        $lines = [Ui::field('📌', 'وضعیت', $on ? '🟢 روشن' : '🔴 خاموش')];

        $rates = app(ExchangeRate::class);

        foreach ($spec['fields'] as $key => [$label, , $kind]) {
            $value = trim((string) ($config[$key] ?? ''));

            // «❌ تنظیم نشده» on the rate was the report that started this. It was also a lie about
            // what happens next: an unset rate never stopped an invoice, it just priced it against a
            // constant in .env. Now the gap is filled by the market price bot:fetch-rate keeps
            // current, and the line says which of the two the shop is actually using.
            if ($kind === 'rate' && $value === '') {
                $market = $rates->market();
                $lines[] = Ui::field('•', $label, $market === null
                    ? '❌ نرخ بازار خوانده نشده — تا نرخ ندهید، این روش به مشتری نشان داده نمی‌شود'
                    : '🔄 خودکار: '.Ui::toman($market).match (true) {
                        ! $rates->sells($tenant, $rail) => ' — ⚠️ خیلی قدیمی است و این روش موقتاً به مشتری نشان داده نمی‌شود؛ نرخ خودتان را وارد کنید',
                        $rates->isStale() => ' (قدیمی)',
                        default => '',
                    });

                continue;
            }

            $lines[] = Ui::field('•', $label, match (true) {
                $value === '' && $kind === 'optional_secret' => '➖ تنظیم نشده (تأیید از راه دیگر انجام می‌شود)',
                $value === '' && $kind === 'optional_number' => '➖ پیش‌فرض خود سرویس',
                $value === '' => '❌ تنظیم نشده',
                str_contains($kind, 'secret') => '✅ '.Ui::mask($value),
                $kind === 'rate' => '✏️ دستی: '.Ui::toman((int) $value),
                $kind === 'optional_number' => '✅ '.Num::persian((int) $value).' دقیقه',
                default => '✅ '.Ui::clip($value, 40),
            });
        }

        if ($spec['sandbox'] ?? false) {
            $lines[] = Ui::field('🧪', 'حالت', ! empty($config['sandbox'])
                ? 'تست (Sandbox) — پول واقعی جابه‌جا نمی‌شود و فقط ادمین‌ها این روش را می‌بینند'
                : 'واقعی (Live)');
        }

        $lines[] = '';

        if ($on && ! $this->configured($rail, $config)) {
            // Not «پرداخت مشتری شکست می‌خورد»: for the rails whose button is drawn only once the
            // credential exists, the customer never gets as far as a failure — the method simply is
            // not offered, and a seller told to expect an error goes looking for the wrong thing.
            $lines[] = '⚠️ این روش روشن است ولی تنظیماتش کامل نیست؛';
            $lines[] = 'تا کامل نشود، مشتری نمی‌تواند با آن پرداخت کند.';
        } else {
            $lines[] = 'کلیدها فقط روی این فروشگاه اعمال می‌شوند و به کسی نمایش داده نمی‌شوند.';
        }

        $lines[] = '';
        $lines[] = 'ℹ️ نرخ خودکار هر پنج دقیقه از قیمت تتر در نوبیتکس، والکس و بیت‌پین خوانده می‌شود؛ اگر جواب ندهند، از بن‌بست.';
        $lines[] = 'اگر نرخ دلخواه خودتان را وارد کنید، همان استفاده می‌شود و خودکار به‌روز نمی‌شود.';

        if (($fetched = $rates->fetchedAt()) !== null) {
            $lines[] = Ui::field('🕐', 'آخرین به‌روزرسانی نرخ', Jalali::dateTime($fetched));
        }
        if (($source = $rates->sourceLabel()) !== null) {
            $lines[] = Ui::field('📡', 'منبع نرخ', $source);
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($spec['fields'] as $key => [$label]) {
            $kb->addRow(new InlineKeyboardButton('✏️ '.$label, callback_data: "cryset:{$rail}:{$key}"));
        }

        if ($spec['sandbox'] ?? false) {
            $sandbox = ! empty($config['sandbox']);
            $kb->addRow(new InlineKeyboardButton(
                $sandbox ? '🧪 حالت تست: روشن' : '🚀 حالت تست: خاموش',
                callback_data: "crysandbox:{$rail}",
                style: $sandbox ? Ui::DESTRUCTIVE : Ui::CONFIRM,
            ));
        }

        if (isset($spec['health'])) {
            $kb->addRow(new InlineKeyboardButton('🩺 تست اتصال', callback_data: "crytest:{$rail}", style: Ui::PRIMARY));
        }

        $kb->addRow(SettingsScreen::railBack($tenant, $rail));

        $context->bot->editMessageText(
            text: Ui::screen($spec['emoji'].' '.$spec['label'], ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Every credential the provider reads, present. The rate has a documented default and does not count. */
    private function configured(string $rail, array $config): bool
    {
        foreach (self::RAILS[$rail]['fields'] as $key => [, , $kind]) {
            // The rate has a live default, the IPN secret has a working fallback and an invoice
            // expiry left blank is simply the provider's own. None of those absences stops a sale;
            // only a genuinely missing credential does.
            if (in_array($kind, ['rate', 'optional_secret', 'optional_number'], true)) {
                continue;
            }

            if (trim((string) ($config[$key] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function askField(BotContext $context, string $rail, string $field): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail]['fields'][$field])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        [$label, $prompt] = self::RAILS[$rail]['fields'][$field];

        $this->ask(
            $context,
            $context->user(),
            "cryfield:{$rail}:{$field}",
            Ui::screen('✏️ '.$label, $prompt, '', 'برای پاک‌کردن این مقدار، «-» بفرستید.'),
            edit: true,
        );
    }

    public function saveField(BotContext $context, BotUser $admin, string $target, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        [$rail, $field] = array_pad(explode(':', $target, 2), 2, '');

        if (! isset(self::RAILS[$rail]['fields'][$field])) {
            return;
        }

        [$label, $prompt, $kind] = self::RAILS[$rail]['fields'][$field];
        if (str_contains($kind, 'secret')) {
            $this->forgetTyped($context);
        }
        $value = trim($value);
        $clearing = $value === '-';

        if ($kind === 'optional_number' && ! $clearing) {
            $minutes = (int) preg_replace('/\D+/', '', Num::normalize($value));

            if ($minutes < 5 || $minutes > 10080) {
                $this->reask($context, $admin, "cryfield:{$rail}:{$field}",
                    'عدد معتبر نیست. بین ۵ دقیقه تا ۷ روز (۱۰۰۸۰ دقیقه) بفرستید — مثال: ۶۰');

                return;
            }

            $value = (string) $minutes;
        }

        if ($kind === 'rate' && ! $clearing) {
            // Persian digits and thousands separators are how a seller types a price everywhere else
            // in this bot, so they must work here too — «۹۰,۰۰۰» is the same number as 90000.
            $rate = (int) Num::intOrNull($value);

            if ($rate <= 0) {
                $this->reask($context, $admin, "cryfield:{$rail}:{$field}",
                    'عدد معتبر نیست. فقط رقم بفرستید — مثال: ۹۰۰۰۰');

                return;
            }
            if (($problem = app(ExchangeRate::class)->rateProblem($rate)) !== null) {
                $this->reask($context, $admin, "cryfield:{$rail}:{$field}", "❌ {$problem}\nنرخ هر دلار را به تومان بفرستید:");

                return;
            }

            $value = (string) $rate;
        }

        // Numeric fields are short by nature; this guard is for credentials only.
        if (! in_array($kind, ['rate', 'optional_number'], true) && ! $clearing && mb_strlen($value) < 8) {
            // Not validation theatre: every key either provider issues is far longer than this, so a
            // short string is a mis-paste, and storing it turns into «payment failed» at a customer's
            // checkout rather than an error the seller sees now.
            $this->reask($context, $admin, "cryfield:{$rail}:{$field}",
                'این مقدار برای یک کلید معتبر خیلی کوتاه است. دوباره کپی کنید و بفرستید:');

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $section = $pc[$rail] ?? [];
        $section[$field] = $clearing ? '' : $value;
        $pc[$rail] = $section;
        $context->tenant->update(['payment_config' => $pc]);
        // Which field, never its value.
        AuditLog::record($context->tenant->id, 'payment_rail.updated', (int) $admin->telegram_id, $context->tenant, ['rail' => $rail, 'field' => $field, 'cleared' => $clearing]);

        $context->bot->sendMessage(
            text: Ui::screen(
                $clearing ? '🗑 پاک شد' : '✅ ذخیره شد',
                Ui::field('•', $label, $clearing ? '—' : (str_contains($kind, 'secret') ? Ui::mask($value) : $value)),
            ),
            reply_markup: $this->backTo("admin:{$rail}", self::RAILS[$rail]['emoji'].' '.self::RAILS[$rail]['label']),
        );
    }

    /** Live ↔ sandbox, for the rails that have one. NowPayments does; Cryptomus and Plisio do not. */
    public function toggleSandbox(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! (self::RAILS[$rail]['sandbox'] ?? false)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $pc = $context->tenant->payment_config ?? [];
        $section = $pc[$rail] ?? [];
        $section['sandbox'] = empty($section['sandbox']);
        $pc[$rail] = $section;
        $context->tenant->update(['payment_config' => $pc]);
        AuditLog::record($context->tenant->id, 'payment_rail.updated', $context->telegramId(), $context->tenant, ['rail' => $rail, 'field' => 'sandbox', 'on' => $section['sandbox']]);

        $context->bot->answerCallbackQuery(
            text: $section['sandbox']
                ? 'حالت تست روشن شد. تا خاموشش نکنید فقط ادمین‌ها این روش را می‌بینند. کلید Sandbox جداست و کلید واقعی در آن کار نمی‌کند.'
                : 'حالت واقعی روشن شد.',
            show_alert: true,
        );

        $this->index($context, $rail);
    }

    /**
     * «از کجا بدانم کار می‌کند؟» — answered by asking the provider, not by asserting it.
     */
    public function test(BotContext $context, string $rail): void
    {
        if (! $this->requireAdmin($context, 'finance') || ! isset(self::RAILS[$rail]['health'])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $spec = self::RAILS[$rail];

        $context->bot->answerCallbackQuery(text: 'در حال بررسی…');

        $h = app($spec['health'])->health($context->tenant);

        $lines = [];

        // The Live/Sandbox line is printed only by a rail that HAS the two, so a provider with one
        // mode is not made to look as though it might be in the wrong one.
        if (array_key_exists('sandbox', $h)) {
            $lines[] = Ui::field('🌐', 'حالت', $h['sandbox'] ? 'تست (Sandbox)' : 'واقعی (Live)');
        }

        $lines[] = Ui::field('📡', 'دسترسی به سرویس', $h['reachable'] ? '✅ بله' : '❌ خیر');
        $lines[] = Ui::field('🔑', 'کلید', match ($h['key']) {
            true => '✅ معتبر',
            false => '❌ پذیرفته نشد',
            default => '— بررسی نشد',
        });
        $lines[] = '';
        $lines[] = $h['message'];
        $lines[] = '';
        $lines[] = 'این تست فقط اتصال و کلید را بررسی می‌کند. برای اطمینان از کل مسیر،';
        $lines[] = 'یک خرید کوچک انجام دهید تا رسیدنِ تأیید پرداخت هم دیده شود.';

        $context->bot->sendMessage(
            text: Ui::screen($h['ok'] ? '✅ اتصال برقرار است' : '⚠️ هنوز آماده نیست', ...$lines),
            reply_markup: $this->backTo("admin:{$rail}", $spec['emoji'].' '.$spec['label']),
        );
    }
}
