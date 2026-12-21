<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Editable bot + mini-app texts (تغییر متن‌های ربات و مینی‌اپ). Each key has a Persian label and a
 * default; a seller may override any of them per-tenant (stored in branding['texts'] / branding
 * ['miniapp_texts']). Defaults match the shipped strings, so nothing changes until an override is set.
 *
 * Premium/custom emoji: a value may contain <tg-emoji emoji-id="…">✨</tg-emoji>, or a `:name:`
 * shortcode from the shop's own emoji library. Nothing here has to act on that — App\Support
 * \PremiumEmoji rewrites it at the API boundary, for every send in the application rather than the
 * handful of screens that used to remember to ask.
 *
 * That is the whole reason the old `parseMode()` helper is gone. It answered «HTML» whenever a tag
 * was present, which turned the WHOLE message into HTML while leaving the seller's own wording
 * unescaped — so one «&» in a shop name and Telegram refused the entire send.
 */
class BotText
{
    /** @var array<string,array{0:string,1:string}> key => [label, default] */
    public const BOT = [
        'welcome' => ['متن خوش‌آمد منوی اصلی ({name} = نام برند، {user} = نام مشتری، {username} = آیدی مشتری)', "🤖 {name}\n━━━━━━━━━━━━━━\nبه فروشگاه سرویس خوش آمدید 🌐\nبرای ادامه، یکی از گزینه‌های زیر را انتخاب کنید 👇"],
        'buy_intro' => ['عنوان انتخاب سرور (خرید)', "🛒 خرید سرویس\n━━━━━━━━━━━━━━\nسرور موردنظر خود را انتخاب کنید:"],
        'services_list' => ['عنوان لیست سرویس‌ها', "📦 سرویس‌های من\n━━━━━━━━━━━━━━\nبرای مشاهده جزئیات، یکی از سرویس‌ها را انتخاب کنید:"],
        'services_empty' => ['متن نبود سرویس', "📦 سرویس‌های من\n━━━━━━━━━━━━━━\nهنوز سرویسی در حساب شما ثبت نشده است. می‌توانید سرویس جدید بخرید یا سرویس قبلی خود را اضافه کنید."],
        'wallet_intro' => ['متن کیف پول ({balance} = موجودی)', "👛 کیف پول\n━━━━━━━━━━━━━━\n💰 موجودی فعلی: {balance} تومان\n\nعملیات موردنظر را انتخاب کنید:"],
        'support_new' => ['متن تیکت جدید', "🆘 تیکت جدید\n━━━━━━━━━━━━━━\nلطفاً پیام خود را بنویسید تا برای تیم پشتیبانی ارسال شود:"],
        // No `{link}` in the default any more: the invite link now travels inside the forwardable
        // card above this text, as a link behind the bot's @username, and printing the raw URL here
        // as well invites the customer to send THAT instead — which is the one thing that loses the
        // referral. The placeholder still works for a seller who wants it.
        'invite' => ['متن دعوت دوستان ({reward}=پاداش، {count}=تعداد، {link}=لینک)', "👥 دعوت دوستان\n━━━━━━━━━━━━━━\n🎁 پاداش شما برای هر دوستی که بخرد: {reward}\n\n👤 تعداد دعوت‌شدگان: {count}"],
        'gift_prompt' => ['متن درخواست کد هدیه', "🎁 ثبت کد هدیه\n━━━━━━━━━━━━━━\nکد هدیه خود را ارسال کنید:"],
        'import_prompt' => ['متن افزودن سرویس قبلی', "➕ افزودن سرویس قبلی\n━━━━━━━━━━━━━━\n«لینک اشتراک» سرویس (با https شروع می‌شود)، لینک کامل یکی از کانفیگ‌هایش (vless / vmess / trojan / ss) یا UUID کانفیگ را از داخل برنامهٔ خود کپی کنید و در یک پیام بفرستید. برای اطمینان از مالکیت، باید با سرویس روی سرور ما مطابقت داشته باشد؛ فقط نام کاربری کافی نیست:"],
        'banned' => ['پیام کاربر مسدود', '⛔️ دسترسی شما به این ربات مسدود شده است.'],
        'phone_request' => ['متن درخواست شماره تلفن', 'برای ادامه، لطفاً شماره تلفن خود را با دکمهٔ زیر تأیید کنید:'],
        'help_header' => ['عنوان راهنما (وقتی محتوا هست)', "📚 راهنما و آموزش\n━━━━━━━━━━━━━━\nسؤالات متداول و لینک دانلود اپلیکیشن‌ها:"],
        'help_empty' => ['متن راهنمای خالی', "📚 راهنما و آموزش\n━━━━━━━━━━━━━━\nهنوز محتوایی در این بخش اضافه نشده است."],
        'transfer_prompt' => ['متن شروع انتقال موجودی', "🔄 انتقال موجودی\n━━━━━━━━━━━━━━\nشناسهٔ عددی تلگرام گیرنده را ارسال کنید:"],
        'topup_amount' => ['متن انتخاب مبلغ شارژ', "💳 شارژ کیف پول\n━━━━━━━━━━━━━━\nمبلغ موردنظر را انتخاب کنید:"],
        'discount_prompt' => ['متن درخواست کد تخفیف', "🎟 ثبت کد تخفیف\n━━━━━━━━━━━━━━\nکد تخفیف خود را ارسال کنید:"],
        // Card-to-card. Two invoices because they ask for different things: with «🎯 مبلغ دقیق» on,
        // the figure carries a per-invoice offset the customer must not round, and the text says so.
        // {exact_note} is the rounding warning below when that switch is on and nothing when it is
        // off, so one wording pasted into both keys still reads right. The defaults are, to the
        // character, what CardToCardProvider printed before these were editable.
        'card_invoice' => ['متن پرداخت کارت‌به‌کارت ({amount} یا {price_toman} = مبلغ، {card} = شماره کارت، {holder} = نام صاحب کارت)', "مبلغ {amount} تومان را به کارت زیر واریز و سپس رسید را ارسال کنید:\n\n💳 {card}\n👤 {holder}"],
        'card_invoice_exact' => ['متن پرداخت کارت‌به‌کارت وقتی «مبلغ دقیق» روشن است ({amount} یا {price_toman} = مبلغ دقیق به تومان، {amount_rial} = همان مبلغ به ریال، {card}، {holder}، {exact_note} = هشدار رند نکردن)', "لطفاً «دقیقاً» مبلغ زیر را به کارت زیر واریز کنید و سپس رسید را بفرستید:\n\n💰 مبلغ دقیق: {amount_rial} ریال\n({amount} تومان)\n💳 {card}\n👤 {holder}\n\n{exact_note}"],
        'card_exact_note' => ['هشدار «مبلغ را رند نکنید» در کارت‌به‌کارت با مبلغ دقیق ({exact_note})', '⚠️ مبلغ را رَند نکنید — همین عدد دقیق باعث می‌شود پرداخت شما سریع‌تر شناسایی و تأیید شود.'],
        'card_receipt_hint' => ['یادآوری ارسال رسید زیر فاکتور کارت‌به‌کارت', '📸 پس از واریز، عکس رسید را همین‌جا ارسال کنید.'],
        'receipt_received' => ['پیام دریافت رسید کارت‌به‌کارت (خط بعدی آن، نتیجهٔ پس از تأیید، خودکار اضافه می‌شود)', '✅ رسید شما دریافت شد و برای بررسی به مدیر ارسال شد.'],
        // The question asked before a purchase is invoiced. {example} is the name as it will really be
        // built for THIS customer (ServiceUsername::preview, so «فقط نام» shops show no id tail). The
        // blank lines either side of it are deliberate: a seller reported the example running into the
        // sentences around it and asked for room.
        'service_name_prompt' => ['متن درخواست نام اشتراک، پیش از صدور پیش‌فاکتور ({example} = نمونهٔ نام نهایی اشتراک مشتری)', "🏷 نام اشتراک\n━━━━━━━━━━━━━━\nیک نام کوتاه با حروف انگلیسی برای این اشتراک بفرستید؛ مثلاً ali\n\nنام نهایی اشتراک شما این‌گونه ساخته می‌شود:\n\n{example}\n\nاینطوری اشتراک‌هایتان را از هم تشخیص می‌دهید و پشتیبانی هم سریع‌تر پیدایش می‌کند."],
        'purchase_activated' => ['پیام فعال‌سازی سرویس (پس از خرید) ({service} = نام سرویس، {plan} = نام پلن، {volume} = حجم، {expires} = انقضا، {user} = نام مشتری؛ هر پلن می‌تواند متن خودش را داشته باشد)', "✅ سرویس شما با موفقیت فعال شد.\nاطلاعات اتصال در ادامه ارسال می‌شود 👇"],
        // The force-join / rules gate (OnboardingGate). The two buttons keep the check wording the
        // other gate lines point at («✅ بررسی و ادامه»), so rename them together.
        'gate_channels_prompt' => ['متن دعوت به عضویت در کانال اجباری ({channel_word} = «کانال» یا «کانال‌های»)', '📢 برای ادامه، در {channel_word} زیر عضو شوید:'],
        'gate_join_button' => ['دکمهٔ عضویت در هر کانال اجباری ({title} = نام کانال)', '➕ عضویت در {title}'],
        'gate_check_button' => ['دکمهٔ بررسی عضویت و ادامه', '✅ بررسی و ادامه'],
        // The test account's own delivery message. Empty-by-default in effect: until the shop edits it,
        // a trial is delivered exactly as before (plan text, else «purchase_activated») — see DeliveryText.
        'trial_activated' => ['پیام فعال‌سازی سرویس تست رایگان ({service} = نام سرویس، {plan} = نام پلن، {volume} = حجم، {expires} = انقضا، {user} = نام مشتری؛ تا وقتی ویرایش نشود، همان متن «فعال‌سازی سرویس» به تست هم ارسال می‌شود)', "✅ سرویس شما با موفقیت فعال شد.\nاطلاعات اتصال در ادامه ارسال می‌شود 👇"],
        // Lucky wheel: the line a customer reads when the prize is a whole service.
        'lottery_config_won' => ['گردونه شانس: برد سرویس ({prize} = عنوان جایزه)', "🎉 تبریک! شما {prize} بردید.\n\n📦 سرویس شما در حال آماده شدن است و به‌محض ساخته شدن، همین‌جا تحویل داده می‌شود."],
        // Referral rewards that are a whole free service ({service} = نام سرویس، {volume}، {expires}).
        'referral_milestone_service' => ['هدیهٔ پلهٔ دعوت: تحویل سرویس رایگان ({count} = تعداد دعوت، {service}، {volume}، {expires})', "🏅 جایزهٔ پلهٔ دعوت!\n━━━━━━━━━━━━━━\nبا دعوت {count} نفر به این پله رسیدید، و این سرویس هدیهٔ شماست — رایگان.\n\n📦 سرویس: {service}\n📊 حجم: {volume}\n📅 اعتبار تا: {expires}\n\nاطلاعات اتصال در ادامه ارسال می‌شود 👇"],
        'referral_config_reward' => ['پاداش معرفی دوستان: تحویل سرویس رایگان ({service}، {expires})', "🎁 پاداش معرفی دوستان!\n━━━━━━━━━━━━━━\nدوستی که دعوت کرده بودید خرید کرد، و این سرویس هدیهٔ شماست — رایگان.\n\n📦 سرویس: {service}\n📅 اعتبار تا: {expires}\n\nاطلاعات اتصال در ادامه ارسال می‌شود 👇"],
        // What the shop calls «سرویس دلخواه», and its button in the buy menu — see CustomServiceName.
        // The name is what every invoice, receipt, admin alert and service card prints; the button
        // defaults to «🛠 {name}» so one rename covers both.
        'custom_service_name' => ['نام «سرویس دلخواه» (در دکمه، فاکتور، رسید، اعلان مدیر و کارت سرویس)', 'سرویس دلخواه'],
        'custom_service_button' => ['دکمهٔ «سرویس دلخواه» در منوی خرید ({name} = نام بالا)', '🛠 {name}'],
    ];

    /** @var array<string,array{0:string,1:string}> */
    public const MINIAPP = [
        'greeting' => ['سلام صفحه اصلی ({name})', 'سلام {name} 👋'],
        'support_ttl' => ['عنوان بخش پشتیبانی', 'پشتیبانی'],
        'buy_secure' => ['یادداشت امنیت پرداخت', 'پرداخت برای امنیت داخل ربات انجام می‌شود.'],
    ];

    /**
     * The default locale, and the one every table above is written in.
     *
     * `BOT`/`MINIAPP` hold the Persian wording, so Persian needs no translation table and can never
     * be missing a key. Anything else resolves through TRANSLATIONS and falls back here per key,
     * which means a partly-translated locale degrades one string at a time instead of failing.
     */
    public const FALLBACK_LOCALE = 'fa';

    /** Locales with authored wording. Matches the choices offered on the tenant form. */
    public const LOCALES = ['fa' => 'فارسی', 'en' => 'English'];

    /**
     * Per-locale wording, keyed exactly like BOT/MINIAPP.
     *
     * `tenants.locale` existed, was set on the tenant form, and was read exactly once in the whole
     * application — to copy the parent's value onto a new reseller sub-tenant. Nothing ever consulted
     * it to choose a message, so the column was a promise the bot did not keep and every shop spoke
     * Persian whatever it said.
     *
     * Only the strings a customer sees are here. The admin panel stays Persian: it is the seller's
     * own workspace, and translating it would be a much larger job with no customer facing it.
     *
     * @var array<string, array{bot?: array<string,string>, mini?: array<string,string>}>
     */
    public const TRANSLATIONS = [
        'en' => [
            'bot' => [
                'welcome' => "🤖 {name}\n━━━━━━━━━━━━━━\nWelcome 🌐\nPick an option below to get started 👇",
                'buy_intro' => "🛒 Buy a service\n━━━━━━━━━━━━━━\nChoose a server:",
                'services_list' => "📦 My services\n━━━━━━━━━━━━━━\nPick a service to see its details:",
                'services_empty' => "📦 My services\n━━━━━━━━━━━━━━\nYou don't have a service yet. Buy a new one, or add a service you already own.",
                'wallet_intro' => "👛 Wallet\n━━━━━━━━━━━━━━\n💰 Balance: {balance}\n\nWhat would you like to do?",
                'support_new' => "🆘 New ticket\n━━━━━━━━━━━━━━\nWrite your message and we'll pass it to the support team:",
                'invite' => "👥 Invite friends\n━━━━━━━━━━━━━━\n🎁 Your reward for each friend who buys: {reward}\n\n👤 Friends joined: {count}",
                'gift_prompt' => "🎁 Redeem a gift code\n━━━━━━━━━━━━━━\nSend your gift code:",
                'import_prompt' => "➕ Add an existing service\n━━━━━━━━━━━━━━\nCopy the service's subscription link (starts with https), the FULL link of one of its configs (vless / vmess / trojan / ss) or the config's UUID from your app and send it in one message. It must match the service on our server — the username alone is not enough:",
                'banned' => '⛔️ Your access to this bot has been blocked.',
                'phone_request' => 'To continue, please confirm your phone number with the button below:',
                'help_header' => "📚 Help and guides\n━━━━━━━━━━━━━━\nCommon questions and app download links:",
                'help_empty' => "📚 Help and guides\n━━━━━━━━━━━━━━\nNothing has been added here yet.",
                'transfer_prompt' => "🔄 Transfer balance\n━━━━━━━━━━━━━━\nSend the recipient's numeric Telegram id:",
                'topup_amount' => "💳 Top up wallet\n━━━━━━━━━━━━━━\nChoose an amount:",
                'discount_prompt' => "🎟 Apply a discount code\n━━━━━━━━━━━━━━\nSend your discount code:",
                'card_invoice' => "Transfer {amount} Toman to the card below, then send the receipt:\n\n💳 {card}\n👤 {holder}",
                'card_invoice_exact' => "Please transfer EXACTLY the amount below to the card below, then send the receipt:\n\n💰 Exact amount: {amount_rial} Rial\n({amount} Toman)\n💳 {card}\n👤 {holder}\n\n{exact_note}",
                'card_exact_note' => "⚠️ Don't round the amount — this exact figure is what lets us find and approve your payment quickly.",
                'card_receipt_hint' => '📸 After paying, send a photo of the receipt right here.',
                'receipt_received' => '✅ Your receipt was received and sent to the admin for review.',
                'service_name_prompt' => "🏷 Subscription name\n━━━━━━━━━━━━━━\nSend a short name in English letters for this subscription, e.g. ali\n\nYour final subscription name will be built like this:\n\n{example}\n\nThat way you can tell your subscriptions apart and support can find yours faster.",
                'purchase_activated' => "✅ Your service is active.\nConnection details follow 👇",
                'custom_service_name' => 'Custom service',
            ],
            'mini' => [
                'greeting' => 'Hi {name} 👋',
                'support_ttl' => 'Support',
                'buy_secure' => 'Payment happens inside the bot, for your security.',
            ],
        ],
    ];

    /** The locale this tenant speaks, narrowed to one we actually have wording for. */
    public static function locale(Tenant $tenant): string
    {
        $locale = strtolower(trim((string) ($tenant->locale ?? '')));

        return isset(self::LOCALES[$locale]) ? $locale : self::FALLBACK_LOCALE;
    }

    /**
     * Resolve a bot text: seller override → this tenant's locale → the Persian default.
     *
     * The override wins over the locale on purpose. A seller who has written their own wording has
     * said something more specific about their shop than the language setting does.
     */
    public static function get(Tenant $tenant, string $key, array $rep = []): string
    {
        $b = $tenant->branding ?? [];
        $value = $b['texts'][$key] ?? null;
        // Honour the pre-CMS welcome_text override so existing tenants keep their welcome.
        if ($value === null && $key === 'welcome' && trim((string) ($b['welcome_text'] ?? '')) !== '') {
            $value = $b['welcome_text'];
        }
        $value ??= self::translated($tenant, 'bot', $key);
        $value ??= self::BOT[$key][1] ?? '';

        return self::interpolate($value, $rep);
    }

    /**
     * The authored wording for this tenant's locale, or null to fall back.
     *
     * @param  'bot'|'mini'  $scope
     */
    private static function translated(Tenant $tenant, string $scope, string $key): ?string
    {
        $locale = self::locale($tenant);
        if ($locale === self::FALLBACK_LOCALE) {
            return null;
        }

        $value = self::TRANSLATIONS[$locale][$scope][$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Has the seller actually written their own version of this text, or are they still on the default?
     *
     * Lives here because THIS class owns where an override is stored, including the pre-CMS
     * `welcome_text` fallback that `get()` above honours. Callers that reimplement the lookup get it
     * wrong: the setup checklist checked only the legacy key, so a seller who edited their welcome
     * through «📝 متن‌های ربات» — which writes `branding['texts']['welcome']` — was told the job was
     * still outstanding after doing it.
     *
     * @param  'bot'|'mini'  $scope
     */
    public static function isOverridden(Tenant $tenant, string $key, string $scope = 'bot'): bool
    {
        $branding = $tenant->branding ?? [];
        $bucket = $scope === 'mini' ? 'miniapp_texts' : 'texts';

        if (is_string($branding[$bucket][$key] ?? null) && trim($branding[$bucket][$key]) !== '') {
            return true;
        }

        return $scope === 'bot'
            && $key === 'welcome'
            && trim((string) ($branding['welcome_text'] ?? '')) !== '';
    }

    /**
     * Every mini-app text — seller override → this tenant's locale → the Persian default — as
     * key => value, with any Telegram-only markup resolved to something a browser can show.
     *
     * The mini-app is a web page. `<tg-emoji …>` and `:name:` are instructions to the Telegram
     * client and mean nothing to a browser, so a seller who wrote one into a shared text would see
     * it printed as-is on the mini-app while it rendered properly in the bot. Reduced to the
     * fallback glyph here — the same thing a non-premium Telegram user sees, which is the closest
     * honest equivalent the web has.
     */
    public static function miniappTexts(Tenant $tenant): array
    {
        $over = $tenant->branding['miniapp_texts'] ?? [];
        $library = PremiumEmoji::library($tenant);
        $out = [];
        foreach (self::MINIAPP as $key => [, $default]) {
            $value = is_string($over[$key] ?? null) && $over[$key] !== ''
                ? $over[$key]
                : (self::translated($tenant, 'mini', $key) ?? $default);
            $out[$key] = PremiumEmoji::strip(PremiumEmoji::expand($value, $library));
        }

        return $out;
    }

    private static function interpolate(string $value, array $rep): string
    {
        foreach ($rep as $k => $v) {
            $value = str_replace('{'.$k.'}', (string) $v, $value);
        }

        return $value;
    }

    /**
     * A text's name for its button: the label without the placeholder guide in brackets.
     *
     * The labels carry their own help — «({service} = نام سرویس، {plan} = …)» — and on a button that
     * help is 150 characters a phone cuts after the first 30, so the list of texts read as a column
     * of «🤖 پیام فعال‌سازی سرویس (پس از خرید) ({serv…». The guide is shown where it is used instead:
     * on the text's own screen and in the prompt that asks for it (hint()).
     */
    public static function title(string $label): string
    {
        return trim((string) preg_replace('/\s*\([^()]*\{[^()]*\)/u', '', $label));
    }

    /** The placeholder guide title() leaves off the button, or null when the text has none. */
    public static function hint(string $label): ?string
    {
        if (preg_match_all('/\(([^()]*\{[^()]*)\)/u', $label, $m) === 0) {
            return null;
        }

        return implode('؛ ', array_map('trim', $m[1]));
    }
}
