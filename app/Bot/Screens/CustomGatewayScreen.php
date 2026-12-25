<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\CustomGateways;
use App\Support\Num;
use App\Support\PanelUrlValidator;
use App\Support\ProxyUrlValidator;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Pointing the shop at payment gateways that are not one of the built-in drivers.
 *
 * A seller with their own processor gives a start URL, a verify URL and a key, and the bot posts to
 * them instead of to a named driver. A COLLECTION rather than a settings form, because a shop
 * routinely has more than one: a Rial processor and a foreign one, or a spare for the days the first
 * is down. It used to hold exactly one, so adding the second meant overwriting the first — and a
 * seller who did that mid-day broke every invoice already sitting in a customer's chat.
 *
 * Small screens, real teeth: these are URLs the SERVER will fetch, supplied by whoever can reach the
 * admin menu.
 *
 * ── verify_url is validated against private addresses, and pay_url is not ───────────────────
 *
 * Not an oversight, and the asymmetry is the point. `pay_url` is handed to the CUSTOMER's browser —
 * it never touches the server, so a private address there is merely a broken link. `verify_url` is
 * fetched BY the server, which makes an unvalidated one a request the shop's own network will make on
 * an admin's behalf: `http://169.254.169.254/…` reads cloud instance credentials, and a localhost
 * port reaches whatever else runs beside the bot.
 *
 * This was open at one point behind a comment claiming it was closed, which is why the block is
 * spelled out here rather than left to be inferred from a boolean at the call site. The SOCKS proxy
 * added alongside it is the same class of thing and gets the same answer — see ProxyUrlValidator.
 */
class CustomGatewayScreen extends BotScreen
{
    /** Per-gateway fields a seller edits by typing. Each maps to a prompt and a validation rule. */
    private const FIELDS = ['name', 'emoji', 'pay_url', 'verify_url', 'secret', 'proxy'];

    /** The list of a shop's custom gateways — the screen «🏧 درگاه سفارشی» now opens on. */
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $gateways = CustomGateways::all($context->tenant);
        $on = $context->tenant->switch('payment_customgw', true);

        $kb = new InlineKeyboardMarkup;
        foreach ($gateways as $i => $gateway) {
            $ready = ($gateway['pay_url'] ?? '') !== '';
            $mark = match (true) {
                ! $ready => '⚠️',
                ! $gateway['enabled'] => '🔴',
                default => '🟢',
            };
            $row = [new InlineKeyboardButton(
                $mark.' '.CustomGateways::label($gateway),
                callback_data: "cg:{$gateway['id']}",
            )];
            if ($i > 0) {
                $row[] = new InlineKeyboardButton('⬆️', callback_data: "cgmove:{$gateway['id']}:up");
            }
            if ($i < count($gateways) - 1) {
                $row[] = new InlineKeyboardButton('⬇️', callback_data: "cgmove:{$gateway['id']}:down");
            }
            $kb->addRow(...$row);
        }

        if (count($gateways) < CustomGateways::MAX) {
            $kb->addRow(new InlineKeyboardButton('➕ افزودن درگاه', callback_data: 'cgadd', style: $gateways === [] ? Ui::PRIMARY : null));
        }
        $kb->addRow(SettingsScreen::railBack($context->tenant, 'customgw'));

        $lines = [
            'وضعیت کلی درگاه‌های سفارشی: '.($on ? '🟢 روشن' : '🔴 خاموش (از «💳 پرداخت‌ها» یا «🎛 مدیریت قابلیت‌ها» روشن کنید)'),
            '',
        ];
        if ($gateways === []) {
            $lines[] = 'هنوز درگاهی تعریف نکرده‌اید.';
            $lines[] = '';
            $lines[] = 'با «➕ افزودن درگاه» می‌توانید هر تعداد درگاه اختصاصی بسازید — هر کدام با نام، رنگ و تنظیمات خودش.';
        } else {
            $lines[] = 'تعداد درگاه‌ها: '.Num::persian((string) count($gateways)).' از '.Num::persian((string) CustomGateways::MAX);
            $lines[] = '';
            $lines[] = 'برای ویرایش روی نام درگاه بزنید. ترتیب دکمه‌ها در صفحهٔ پرداخت را با ⬆️⬇️ تغییر دهید.';
            $lines[] = '';
            $lines[] = '🟢 فعال · 🔴 غیرفعال · ⚠️ لینک پرداخت تنظیم نشده (به مشتری نمایش داده نمی‌شود)';
        }

        $context->bot->editMessageText(text: Ui::screen('🏧 درگاه‌های سفارشی', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One gateway: everything it is configured with, and every way to change it. */
    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $verify = ($gateway['verify_url'] ?? '') !== '';
        $lines = [
            Ui::field('🏷', 'نام', e(CustomGateways::label($gateway))),
            Ui::field('🎨', 'رنگ دکمه', CustomGateways::COLORS[$gateway['color']] ?? CustomGateways::COLORS['']),
            Ui::field('🔗', 'لینک پرداخت', ($gateway['pay_url'] ?? '') !== '' ? '✅ تنظیم شده' : '❌ تنظیم نشده'),
            Ui::field('✅', 'لینک تأیید', $verify ? '✅ تنظیم شده' : '— (روش توکن)'),
            Ui::field('🔐', 'کلید امنیتی', ($gateway['secret'] ?? '') !== '' ? '✅ '.Ui::mask($gateway['secret']) : '❌ تنظیم نشده'),
            Ui::field('🔃', 'روش ارسال به API', 'POST (JSON)'),
            Ui::field('🧩', 'گزینه‌های فرعی', Num::persian((string) count($gateway['extra'])).' مورد'),
            Ui::field('📋', 'هدرهای اختصاصی', Num::persian((string) count($gateway['headers'])).' مورد'),
            Ui::field('🌐', 'پروکسی', ($gateway['proxy'] ?? '') !== '' ? '✅ فعال' : '— بدون پروکسی'),
            Ui::field('⚡️', 'وضعیت', $gateway['enabled'] ? '🟢 فعال' : '🔴 غیرفعال'),
            ...(CustomGateways::confirmable($gateway) ? [] : ['', '⚠️ نه «لینک تأیید» دارد نه «کلید امنیتی»؛ ربات خودش نمی‌فهمد مشتری پرداخت کرده یا نه. هر پرداخت این درگاه در «💳 روش‌های پرداخت ← ⚠️ پرداخت‌های معطل» منتظر تأیید دستی شما می‌ماند.']),
            '',
            "در «لینک پرداخت» می‌توانید از این جای‌گذاری‌ها استفاده کنید:\n"
                .'<code>{amount}</code> مبلغ · <code>{order}</code> کد سفارش · <code>{payment}</code> شناسه پرداخت · <code>{callback}</code> آدرس بازگشت',
            '',
            '⚠️ «کلید امنیتی» عمداً در لینک پرداخت قرار نمی‌گیرد؛ اگر به کاربر نشان داده شود، هر کسی می‌تواند پرداخت را جعل کند.',
            '',
            'تأیید پرداخت به دو روش انجام می‌شود:',
            '۱) «لینک تأیید» (پیشنهادی): ما یک درخواست <code>POST</code> با بدنهٔ JSON می‌فرستیم شامل <code>payment</code> و '
                .'<code>order</code> و <code>amount</code> و <code>secret</code> (به‌همراه گزینه‌های فرعی شما)، و سرور شما باید در پاسخ JSON '
                .'مقدار <code>status</code> را برابر <code>paid</code> برگرداند.',
            'ℹ️ ارسال با <code>GET</code> حذف شد: کلید امنیتی در query-string داخل لاگ سرور و پروکسی‌ها ثبت می‌شد. اگر سرور شما تا امروز '
                .'مقادیر را از query می‌خواند، آن را به خواندن بدنهٔ JSON تغییر دهید.',
            '۲) بدون «لینک تأیید»: سرور شما پس از پرداخت موفق، کاربر را به آدرس بازگشت با <code>?token=</code> هدایت می‌کند که مقدار آن '
                .'<code>hmac_sha256("{شناسه پرداخت}:{مبلغ}", کلید امنیتی)</code> است — این توکن باید روی سرور شما ساخته شود، نه در مرورگر.',
        ];

        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('✏️ نام', callback_data: "cgset:name:{$id}"),
                new InlineKeyboardButton('😀 آیکون', callback_data: "cgset:emoji:{$id}"),
                new InlineKeyboardButton('🎨 رنگ', callback_data: "cgcolor:{$id}"),
            )
            ->addRow(
                new InlineKeyboardButton('🔗 لینک پرداخت', callback_data: "cgset:pay_url:{$id}"),
                new InlineKeyboardButton('✅ لینک تأیید', callback_data: "cgset:verify_url:{$id}"),
            )
            ->addRow(new InlineKeyboardButton('🔐 کلید امنیتی', callback_data: "cgset:secret:{$id}"))
            ->addRow(
                new InlineKeyboardButton('🧩 گزینه‌های فرعی', callback_data: "cgx:{$id}"),
                new InlineKeyboardButton('📋 هدرها', callback_data: "cgh:{$id}"),
            )
            ->addRow(new InlineKeyboardButton('🌐 پروکسی ساکس', callback_data: "cgset:proxy:{$id}"))
            ->addRow(new InlineKeyboardButton(
                $gateway['enabled'] ? '🔴 غیرفعال کردن' : '🟢 فعال کردن',
                callback_data: "cgon:{$id}",
                style: $gateway['enabled'] ? Ui::DESTRUCTIVE : Ui::CONFIRM,
            ))
            ->addRow(new InlineKeyboardButton('🗑 حذف درگاه', callback_data: "cgdelask:{$id}"))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:customgw'));

        $context->bot->editMessageText(
            text: Ui::screen('🏧 '.CustomGateways::label($gateway), ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    // ── Adding one ──────────────────────────────────────────────────────────────────────────

    /**
     * Three steps, not ten. Name, pay URL, secret — the minimum a gateway needs to take money.
     *
     * Everything else (verify URL, colour, extra fields, headers, proxy) is on the detail screen,
     * because a seller adding their second gateway at 2am should not have to answer questions about
     * HTTP headers before the thing works at all.
     */
    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (count(CustomGateways::all($context->tenant)) >= CustomGateways::MAX) {
            $context->bot->answerCallbackQuery(
                text: 'به حداکثر تعداد درگاه ('.CustomGateways::MAX.') رسیده‌اید. برای افزودن، یکی را حذف کنید.',
                show_alert: true,
            );

            return;
        }

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['cg_wizard' => []])]);
        $this->ask(
            $context,
            $user->fresh() ?? $user,
            'cgname',
            "🏧 افزودن درگاه سفارشی\nنامی که به مشتری نمایش داده می‌شود را بفرستید (مثلاً: پرداخت ریالی):",
            1,
            3,
            edit: true,
        );
    }

    public function saveNewName(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (($error = $this->nameError($input)) !== null) {
            $this->reask($context, $admin, 'cgname', "❌ {$error}");

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cg_wizard' => ['name' => trim($input)]])]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cgpayurl',
            "🔗 لینک صفحهٔ پرداخت را بفرستید.\n\nمی‌توانید از جای‌گذاری‌ها استفاده کنید؛ نمونه:\n"
                .'https://pay.example.com/?amount={amount}&order={order}&callback={callback}',
            2,
            3,
        );
    }

    public function saveNewPayUrl(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (($error = $this->urlError('pay_url', trim($input))) !== null) {
            $this->reask($context, $admin, 'cgpayurl', "❌ {$error}");

            return;
        }

        $wizard = $admin->meta['cg_wizard'] ?? [];
        $wizard['pay_url'] = trim($input);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cg_wizard' => $wizard])]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cgsecret',
            "🔐 کلید امنیتی را بفرستید — یک رشتهٔ تصادفی و محرمانه که فقط سرور شما آن را می‌داند.\n\n"
                .'اگر فعلاً ندارید «-» بفرستید؛ بعداً می‌توانید از صفحهٔ همان درگاه تنظیمش کنید.',
            3,
            3,
        );
    }

    public function saveNewSecret(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $wizard = $admin->meta['cg_wizard'] ?? [];
        if (($wizard['pay_url'] ?? '') === '') {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره از «🏧 درگاه سفارشی» شروع کنید.', reply_markup: AdminNav::toRoot());

            return;
        }

        $secret = trim($input);
        $id = CustomGateways::add($context->tenant, [
            'name' => $wizard['name'] ?? '',
            'pay_url' => $wizard['pay_url'],
            'secret' => $secret === '-' ? '' : $secret,
        ]);

        $meta = $admin->meta ?? [];
        unset($meta['cg_wizard']);
        $admin->update(['meta' => $meta]);

        if ($id === null) {
            $context->bot->sendMessage(text: '❌ به حداکثر تعداد درگاه رسیده‌اید.', reply_markup: $this->backTo('admin:customgw', '🏧 درگاه‌های سفارشی'));

            return;
        }

        // The secret typed into a chat is deleted for the same reason the gateway screen masks it:
        // a credential echoed in full sits in Telegram forever, on every device that account is
        // signed into.
        $this->forgetSecretMessage($context, $secret);

        $context->bot->sendMessage(
            text: Ui::screen(
                '✅ درگاه اضافه شد',
                'حالا می‌توانید رنگ دکمه، لینک تأیید، گزینه‌های فرعی و پروکسی را تنظیم کنید.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('⚙️ تنظیمات این درگاه', callback_data: "cg:{$id}", style: Ui::PRIMARY))
                ->addRow(new InlineKeyboardButton('🏧 درگاه‌های سفارشی', callback_data: 'admin:customgw')),
        );
    }

    // ── Editing one field ───────────────────────────────────────────────────────────────────

    public function askField(BotContext $context, string $field, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! in_array($field, self::FIELDS, true) || ! CustomGateways::find($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);

            return;
        }

        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "cgfield:{$field}:{$id}"])]);
        $context->bot->editMessageText(text: $this->prompt($field), reply_markup: $this->cancelRow(false), parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        [$field, $id] = array_pad(explode(':', $payload, 2), 2, null);
        $id = (int) $id;
        if (! in_array((string) $field, self::FIELDS, true) || ! CustomGateways::find($context->tenant, $id)) {
            return;
        }

        $value = trim($value);
        $clearing = $value === '-';

        // Name is the button label and cannot be empty; the rest may be cleared with «-».
        if ($field === 'name') {
            if (($error = $this->nameError($value)) !== null) {
                $this->wizard->arm($admin, "cgfield:{$field}:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}", reply_markup: $this->stepKeyboard($admin));

                return;
            }
        } elseif (! $clearing && in_array($field, ['pay_url', 'verify_url'], true)) {
            if (($error = $this->urlError($field, $value)) !== null) {
                $this->wizard->arm($admin, "cgfield:{$field}:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}\nمقدار درست را بفرستید:", reply_markup: $this->stepKeyboard($admin));

                return;
            }
        } elseif (! $clearing && $field === 'proxy') {
            if (($error = ProxyUrlValidator::validate($value)) !== null) {
                $this->wizard->arm($admin, "cgfield:{$field}:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}\nمقدار درست را بفرستید:", reply_markup: $this->stepKeyboard($admin));

                return;
            }
        } elseif (! $clearing && $field === 'emoji' && mb_strlen($value) > 4) {
            $this->wizard->arm($admin, "cgfield:{$field}:{$id}");
            $context->bot->sendMessage(text: '❌ فقط یک ایموجی بفرستید.', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        CustomGateways::put($context->tenant, $id, $field, $clearing ? '' : $value);

        if ($field === 'secret' || $field === 'proxy') {   // a proxy address carries its password
            $this->forgetSecretMessage($context, $value);
        }

        $context->bot->sendMessage(
            text: '✅ ذخیره شد.',
            reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('⚙️ تنظیمات درگاه', callback_data: "cg:{$id}")),
        );
    }

    // ── Colour, method, status, order ───────────────────────────────────────────────────────

    /**
     * «تغییر رنگ درگاه». Telegram gives inline buttons three styles, so a seller can make the rail
     * they want used stand out — the same lever Ui documents, handed to the shop for its own rails.
     */
    public function colors(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach (CustomGateways::COLORS as $value => $label) {
            $current = (string) $gateway['color'] === (string) $value;
            // «none» rather than an empty segment: callback data is split on colons, so an empty one
            // would make `cgcolorset::7` — a route with a missing field, which nothing matches.
            $choice = $value === '' ? 'none' : $value;
            $kb->addRow(new InlineKeyboardButton(
                ($current ? '✅ ' : '').$label,
                callback_data: "cgcolorset:{$choice}:{$id}",
                style: $value === '' ? null : $value,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "cg:{$id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                '🎨 رنگ دکمهٔ درگاه',
                'رنگ دکمهٔ «'.e(CustomGateways::label($gateway)).'» در صفحهٔ پرداخت.',
                '',
                'ℹ️ اگر همهٔ درگاه‌ها را رنگی کنید، دیگر هیچ‌کدام به چشم نمی‌آید. معمولاً بهتر است فقط درگاهی که می‌خواهید بیشتر استفاده شود رنگی باشد.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function setColor(BotContext $context, string $color, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $color = $color === 'none' ? '' : $color;
        if (! array_key_exists($color, CustomGateways::COLORS) || ! CustomGateways::find($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر.', show_alert: true);

            return;
        }

        CustomGateways::put($context->tenant, $id, 'color', $color);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->colors($context, $id);
    }

    /**
     * Switch one gateway off without deleting it.
     *
     * The reason this is separate from delete: a processor having a bad afternoon should be one tap
     * to remove from the invoice and one tap to restore, with its secret and its extra fields intact.
     */
    public function toggle(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);

            return;
        }

        CustomGateways::put($context->tenant, $id, 'enabled', ! $gateway['enabled']);
        $context->bot->answerCallbackQuery(text: $gateway['enabled'] ? 'غیرفعال شد 🔴' : 'فعال شد 🟢');
        $this->detail($context, $id);
    }

    public function move(BotContext $context, int $id, string $direction): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! in_array($direction, ['up', 'down'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        CustomGateways::move($context->tenant, $id, $direction);
        $context->bot->answerCallbackQuery();
        $this->index($context);
    }

    // ── Deleting one ────────────────────────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✅ بله، حذف کن', callback_data: "cgdel:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('🔴 فقط غیرفعالش کن', callback_data: "cgon:{$id}"))
            ->addRow(new InlineKeyboardButton('↩️ انصراف', callback_data: "cg:{$id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                '🗑 حذف درگاه',
                Ui::field('🏧', 'درگاه', e(CustomGateways::label($gateway))),
                '',
                'کلید امنیتی و همهٔ تنظیمات این درگاه پاک می‌شوند.',
                '',
                '⚠️ اگر مشتری‌ای همین حالا در صفحهٔ پرداخت این درگاه باشد، پرداختش دیگر به‌صورت خودکار تأیید نمی‌شود '
                    .'و باید دستی از «💳 روش‌های پرداخت ← ⚠️ پرداخت‌های معطل» تأییدش کنید.',
                '',
                'اگر فقط می‌خواهید موقتاً از صفحهٔ پرداخت برداشته شود، «غیرفعال کردن» بهتر است.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! CustomGateways::find($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این درگاه قبلاً حذف شده است.', show_alert: true);
            $this->index($context);

            return;
        }

        CustomGateways::forget($context->tenant, $id);
        $context->bot->answerCallbackQuery(text: 'درگاه حذف شد 🗑');
        $this->index($context);
    }

    // ── Extra fields and headers ────────────────────────────────────────────────────────────

    /**
     * «گزینه‌های فرعی» — extra key/value pairs sent alongside the payment's own facts.
     *
     * Processors differ in what they need beyond an amount and a reference: a terminal id, a
     * currency, a callback method, a store code. Rather than a driver per processor, the seller
     * names the fields their own API expects. The four the bot owns (payment, order, amount,
     * secret) are refused as keys — a shop that could shadow `amount` could tell its own endpoint a
     * different figure from the one being verified.
     *
     * They double as `{key}` placeholders in the pay URL, so the same pair can travel on the
     * redirect and on the verification without being typed twice.
     */
    public function extras(BotContext $context, int $id): void
    {
        $this->pairScreen($context, $id, 'extra');
    }

    public function headers(BotContext $context, int $id): void
    {
        $this->pairScreen($context, $id, 'headers');
    }

    public function askPairKey(BotContext $context, string $kind, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        if (! in_array($kind, ['extra', 'headers'], true) || ! CustomGateways::find($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);

            return;
        }

        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['cg_wizard' => ['gw' => $id, 'kind' => $kind]])]);
        $this->ask(
            $context,
            $u->fresh() ?? $u,
            ($kind === 'extra' ? 'cgxkey' : 'cghkey').":{$id}",
            $kind === 'extra'
                ? "🧩 نام فیلد را بفرستید (همان چیزی که API شما انتظار دارد).\n\nمثال: <code>terminal_id</code> یا <code>currency</code>"
                : "📋 نام هدر را بفرستید.\n\nمثال: <code>Authorization</code> یا <code>X-Api-Key</code>",
            1,
            2,
            edit: true,
            parseMode: 'HTML',
        );
    }

    public function savePairKey(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $wizard = $admin->meta['cg_wizard'] ?? [];
        $kind = (string) ($wizard['kind'] ?? 'extra');
        $id = (int) $payload;
        if (! CustomGateways::find($context->tenant, $id)) {
            $context->bot->sendMessage(text: 'این درگاه پیدا نشد.', reply_markup: $this->backTo('admin:customgw', '🏧 درگاه‌های سفارشی'));

            return;
        }

        $key = trim($value);
        $state = ($kind === 'extra' ? 'cgxkey' : 'cghkey').":{$id}";
        if (! preg_match('/^[A-Za-z0-9_.\-]{1,40}$/', $key)) {
            $this->reask($context, $admin, $state, '❌ نام فیلد فقط می‌تواند شامل حروف انگلیسی، عدد، «_»، «-» و «.» باشد (حداکثر ۴۰ کاراکتر).');

            return;
        }
        if ($kind === 'extra' && in_array(strtolower($key), CustomGateways::RESERVED_FIELDS, true)) {
            $this->reask($context, $admin, $state, '❌ این نام رزرو شده است ('.implode(' · ', CustomGateways::RESERVED_FIELDS).'). نام دیگری انتخاب کنید.');

            return;
        }

        $wizard['gw'] = $id;
        $wizard['kind'] = $kind;
        $wizard['key'] = $key;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cg_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            ($kind === 'extra' ? 'cgxval' : 'cghval').":{$id}",
            'مقدار «<code>'.e($key).'</code>» را بفرستید:',
            2,
            2,
            parseMode: 'HTML',
        );
    }

    public function savePairValue(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $wizard = $admin->meta['cg_wizard'] ?? [];
        $kind = (string) ($wizard['kind'] ?? 'extra');
        $key = (string) ($wizard['key'] ?? '');
        $id = (int) $payload;

        $gateway = CustomGateways::find($context->tenant, $id);
        if ($key === '' || ! $gateway) {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره تلاش کنید.', reply_markup: $this->backTo('admin:customgw', '🏧 درگاه‌های سفارشی'));

            return;
        }

        // A header or an extra field is where an «Authorization: Bearer …» goes.
        $this->forgetTyped($context);
        $pairs = $gateway[$kind] ?? [];
        $pairs[$key] = trim($value);
        CustomGateways::put($context->tenant, $id, $kind, $pairs);

        $meta = $admin->meta ?? [];
        unset($meta['cg_wizard']);
        $admin->update(['meta' => $meta]);

        $back = $kind === 'extra' ? "cgx:{$id}" : "cgh:{$id}";
        $context->bot->sendMessage(
            text: '✅ ذخیره شد.',
            reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
                $kind === 'extra' ? '🧩 گزینه‌های فرعی' : '📋 هدرها',
                callback_data: $back,
            )),
        );
    }

    public function deletePair(BotContext $context, string $kind, int $id, int $index): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! in_array($kind, ['extra', 'headers'], true) || ! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);

            return;
        }

        // Addressed by POSITION rather than by name, because a header name can be 40 characters and
        // callback data has 64 bytes for everything. The list is re-read here, so the index is only
        // ever resolved against the same order the screen that drew it used.
        $pairs = $gateway[$kind] ?? [];
        $keys = array_keys($pairs);
        if (! isset($keys[$index])) {
            $context->bot->answerCallbackQuery(text: 'این مورد قبلاً حذف شده است.', show_alert: true);
            $this->pairScreen($context, $id, $kind);

            return;
        }

        unset($pairs[$keys[$index]]);
        CustomGateways::put($context->tenant, $id, $kind, $pairs);
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->pairScreen($context, $id, $kind);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────────

    private function pairScreen(BotContext $context, int $id, string $kind): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $gateway = CustomGateways::find($context->tenant, $id);
        if (! $gateway) {
            $context->bot->answerCallbackQuery(text: 'این درگاه پیدا نشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $isExtra = $kind === 'extra';
        $pairs = $gateway[$kind] ?? [];

        $kb = new InlineKeyboardMarkup;
        $i = 0;
        foreach ($pairs as $key => $value) {
            // Masked like every other credential here: a header's value usually is one.
            $shown = $kind === 'headers' || preg_match('/key|token|secret|pass|auth/i', (string) $key)
                ? Ui::mask((string) $value)
                : (mb_strlen((string) $value) > 18 ? mb_substr((string) $value, 0, 18).'…' : (string) $value);
            // Each callback is spelled out WHOLE in both branches rather than assembled from a
            // prefix and a computed tail: BotUiIntegrityTest scans this file for literal callback
            // strings, and a bare `'cgxdel'` next to a separate `":{$id}:{$i}"` reads to it as a
            // route with no arguments — which is exactly the typo the scan exists to catch.
            // Both branches spelled out WHOLE, and not folded into a ternary on `callback_data`:
            // BotUiIntegrityTest scans this file for the literal beside a 🗑 label, and a computed
            // one is invisible to it — which is how a one-tap delete slips past the guard that
            // exists to notice one.
            if ($isExtra) {
                $kb->addRow(
                    new InlineKeyboardButton("{$key} = {$shown}", callback_data: "cgx:{$id}"),
                    new InlineKeyboardButton('🗑', callback_data: "cgxdel:{$id}:{$i}"),
                );
            } else {
                $kb->addRow(
                    new InlineKeyboardButton("{$key} = {$shown}", callback_data: "cgh:{$id}"),
                    new InlineKeyboardButton('🗑', callback_data: "cghdel:{$id}:{$i}"),
                );
            }
            $i++;
        }
        $kb->addRow(new InlineKeyboardButton(
            $isExtra ? '➕ افزودن گزینه' : '➕ افزودن هدر',
            callback_data: $isExtra ? "cgxadd:{$id}" : "cghadd:{$id}",
            style: $pairs === [] ? Ui::PRIMARY : null,
        ));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "cg:{$id}"));

        $lines = $isExtra
            ? [
                'مقادیری که علاوه بر اطلاعات پرداخت به API شما فرستاده می‌شوند.',
                '',
                'این مقادیر در «لینک تأیید» ارسال می‌شوند و در «لینک پرداخت» هم می‌توانید با '
                    .'<code>{نام فیلد}</code> از آن‌ها استفاده کنید.',
                '',
                '⚠️ این نام‌ها رزرو شده‌اند و قابل استفاده نیستند: <code>'.implode('</code> · <code>', CustomGateways::RESERVED_FIELDS).'</code>',
            ]
            : [
                'هدرهای HTTP که هنگام تماس با «لینک تأیید» فرستاده می‌شوند.',
                '',
                'معمولاً برای احراز هویت لازم است — مثلاً <code>Authorization</code> با مقدار <code>Bearer …</code>.',
            ];

        if ($pairs === []) {
            array_unshift($lines, $isExtra ? 'هنوز گزینه‌ای اضافه نکرده‌اید.' : 'هنوز هدری اضافه نکرده‌اید.', '');
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                ($isExtra ? '🧩 گزینه‌های فرعی · ' : '📋 هدرها · ').e(CustomGateways::label($gateway)),
                ...$lines,
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    private function prompt(string $field): string
    {
        return match ($field) {
            'name' => '🏷 نام درگاه (که به مشتری نمایش داده می‌شود) را بفرستید:',
            'emoji' => '😀 ایموجی دکمهٔ درگاه را بفرستید («-» برای حذف):',
            'pay_url' => "🔗 لینک پرداخت با جای‌گذاری‌ها؛ نمونه:\nhttps://pay.example.com/?amount={amount}&order={order}&callback={callback}",
            'verify_url' => '✅ لینک تأیید server-to-server را بفرستید («-» برای حذف و استفاده از روش توکن):',
            'secret' => '🔐 کلید امنیتی (رشته‌ای تصادفی و محرمانه) را بفرستید:',
            'proxy' => "🌐 آدرس پروکسی را بفرستید («-» برای حذف).\n\nنمونه: <code>socks5://user:pass@1.2.3.4:1080</code>\n\n"
                .'فقط برای تماس با «لینک تأیید» استفاده می‌شود — وقتی سرور درگاه شما از محل میزبانی ربات در دسترس نیست.',
            default => 'مقدار را بفرستید:',
        };
    }

    private function nameError(string $name): ?string
    {
        $name = trim($name);

        return match (true) {
            $name === '' || $name === '-' => 'نام نمی‌تواند خالی باشد.',
            mb_strlen($name) > 40 => 'نام حداکثر ۴۰ کاراکتر باشد.',
            default => null,
        };
    }

    /**
     * Both URLs need checking before they are stored, for different reasons.
     *
     * `pay_url` goes straight onto a Telegram inline button, and Telegram rejects the whole message
     * for a malformed url — so garbage here breaks the buy screen for every customer of this shop,
     * not just this admin's own next tap.
     *
     * `verify_url` is fetched BY THIS SERVER, with the tenant's secret in the body. A shop admin is
     * not the server operator, so letting them point it at an internal address turns the payment
     * settings into an SSRF primitive (the same reason panel URLs are validated). It ALWAYS refuses
     * an internal address, whatever a deployment allows for panels: the panel gate exists so a
     * self-hosted install can reach http://3x-ui:2053 — its own machine, described by its own
     * operator — and this is a different thing.
     */
    private function urlError(string $field, string $value): ?string
    {
        $probe = $field === 'pay_url'
            // Placeholders are substituted at checkout, and `{`/`}` are not valid URL characters —
            // validate the shape the customer will actually be sent to.
            ? preg_replace('/\{[^}]*\}/', 'x', $value)
            : $value;

        return PanelUrlValidator::validate(
            (string) $probe,
            'آدرس نامعتبر است. با http:// یا https:// شروع شود. نمونه: https://pay.example.com/start',
            $field === 'verify_url' ? true : null,
        );
    }

    /**
     * Delete the message the admin typed a secret into.
     *
     * Best-effort: a bot may delete a message in a private chat for 48 hours, and the failure mode
     * of not being able to is a secret left in a chat — worth attempting, never worth throwing over.
     */
    private function forgetSecretMessage(BotContext $context, string $secret): void
    {
        if ($secret === '' || $secret === '-') {
            return;
        }

        $messageId = $context->bot->message()?->message_id;
        if ($messageId !== null) {
            try {
                $context->bot->deleteMessage($context->bot->chatId(), $messageId);
            } catch (\Throwable) {
                // The admin can delete it themselves; the value is already stored either way.
            }
        }
    }
}
