<?php

namespace App\Bot\Screens;

use App\Accounting\Period;
use App\Accounting\RailSurcharge;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Payment;
use App\Models\PaymentCashbackRule;
use App\Models\Tenant;
use App\Services\ExchangeRate;
use App\Support\AdminFormat;
use App\Support\AdminNav;
use App\Support\AutoReceiptApproval;
use App\Support\BotSubscription;
use App\Support\ExpiredPurge;
use App\Support\HeldPayments;
use App\Support\Jalali;
use App\Support\LatinDigits;
use App\Support\LocationChange;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use App\Support\MiniAppBiometric;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\PaymentMessages;
use App\Support\PaymentRails;
use App\Support\PhoneGate;
use App\Support\PlanStock;
use App\Support\RailLimits;
use App\Support\SubscriptionLinks;
use App\Support\Switches;
use App\Support\TransferLimits;
use App\Support\TrustedCustomers;
use App\Support\TutorialButton;
use App\Support\Ui;
use App\Support\UsernameStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The shop's own settings — grouped, because a flat list of forty toggles is not a screen.
 *
 * Core, access, features, crons, payments, delivery. The grouping is not cosmetic: these are read by
 * a seller looking for one specific thing, and the hub they came from is what the back button has to
 * return them to.
 *
 * ── Each screen states what its switches DO ─────────────────────────────────────────────────
 *
 * A toggle's label is a name, not an explanation, and «🔴 تمدید سرویس» does not tell a seller whether
 * turning it off cancels anything. So each of these screens carries a line per switch above the
 * keyboard. That is the difference between a settings page an operator reads and one they experiment
 * on with their own shop.
 *
 * ── Toggling is allow-listed, and the danger is the omission ────────────────────────────────
 *
 * `admin:toggle:{key}` carries an arbitrary key from a button and writes to the tenant, so the
 * allow-list in Support\Switches is the boundary. Its more common failure is the other direction: a
 * key missing from the list renders as a live-looking button that does nothing and dumps the admin on
 * the settings page — a control that appeared to work.
 */
class SettingsScreen extends BotScreen
{
    /**
     * What each rail is called on «💳 روش‌های پرداخت» — its button, its page and the «روشن ولی ناتمام» line.
     *
     * The screen's own wording rather than PaymentKeyboard::RAIL_LABELS, which names the buttons a
     * CUSTOMER sees on an invoice. They are the same rails and deliberately not the same words: a
     * seller chose «درگاه آنلاین» here and their customer reads «🏦 درگاه پرداخت» there.
     *
     * @var array<string,string>
     */
    private const RAIL_NAMES = [
        'card' => 'کارت‌به‌کارت',
        'gateway' => 'درگاه آنلاین',
        'customgw' => 'درگاه سفارشی',
        'crypto' => 'کریپتو (Cryptomus)',
        'nowpay' => 'NowPayments',
        'plisio' => 'Plisio',
        'hooshpay' => 'هوش‌پی',
        'tonpays' => 'تون‌پی',
        'variza' => 'واریزا',
        'cubepay' => 'کیوب‌پی',
        'iranpay' => 'ایران‌پی',
        'abangateway' => 'آبان‌گیت‌وی',
        'cubecrypto' => 'کیوب‌پی (ارز دیجیتال)',
        'offlinecrypto' => 'ارز دیجیتال (واریز دستی)',
        'stars' => 'استارز تلگرام',
        'wallet' => 'پرداخت با کیف پول',
    ];

    /**
     * Every rail the two screens offer, by the switch that turns it on, in the order they are drawn.
     *
     * @var array<string, list<string>>
     */
    private const RAIL_GROUPS = [
        'direct' => ['payment_card', 'payment_wallet'],
        'rial' => ['payment_gateway', 'payment_hooshpay', 'payment_tonpays', 'payment_variza', 'payment_cubepay', 'payment_iranpay', 'payment_abangateway', 'payment_customgw'],
        'crypto' => ['payment_nowpay', 'payment_plisio', 'payment_crypto', 'payment_cubecrypto', 'payment_offlinecrypto'],
        'telegram' => ['payment_stars'],
    ];

    /** @var array<string, string> */
    private const RAIL_GROUP_HINTS = [
        'direct' => '',
        'rial' => '🏦 درگاه ریالی: مشتری با کارت بانکی و رمز پویا می‌پردازد و سفارش خودکار تأیید می‌شود. «درگاه آنلاین» یعنی زرین‌پال، زیبال، نکست‌پی، پی‌پینگ یا آقای پرداخت.',
        'crypto' => '🪙 ارز دیجیتال: با حساب یک سرویس (NowPayments، Plisio و …) خودکار تأیید می‌شود؛ «واریز دستی» فقط آدرس کیف پول می‌خواهد و خودتان تأییدش می‌کنید.',
        'telegram' => '⭐ داخل تلگرام: با استارز، مشتری از خود تلگرام خارج نمی‌شود.',
    ];

    /**
     * The settings screens behind each rail, in the order they are offered on its page.
     *
     * Stars is not here: «⭐ استارز تلگرام» has its own on/off and its rate on one screen, so the
     * list goes straight to it instead of through a page that would only point at it.
     *
     * @var array<string, list<array{0:string,1:string}>>
     */
    private const RAIL_SETTINGS = [
        'card' => [['⚙️ شماره کارت‌ها', 'admin:paycard']],
        'gateway' => [['⚙️ انتخاب درگاه', 'admin:gateway'], ['🔑 مرچنت‌کد یا کلید API درگاه', 'admin:gwcred']],
        'customgw' => [['⚙️ درگاه‌های سفارشی', 'admin:customgw']],
        'crypto' => [['⚙️ تنظیم Cryptomus', 'admin:crypto']],
        'nowpay' => [['⚙️ تنظیم NowPayments', 'admin:nowpay']],
        'plisio' => [['⚙️ تنظیم Plisio', 'admin:plisio']],
        'hooshpay' => [['⚙️ تنظیم هوش‌پی', 'admin:hooshpay']],
        'tonpays' => [['⚙️ تنظیم تون‌پی', 'admin:tonpays']],
        'variza' => [['⚙️ تنظیم واریزا', 'admin:variza']],
        'cubepay' => [['⚙️ تنظیم کیوب‌پی', 'admin:cubepay']],
        'iranpay' => [['⚙️ تنظیم ایران‌پی', 'admin:iranpay']],
        'abangateway' => [['⚙️ تنظیم آبان‌گیت‌وی', 'admin:abangateway']],
        'cubecrypto' => [['⚙️ تنظیم کیوب‌پی (ارز دیجیتال)', 'admin:cubecrypto']],
        'offlinecrypto' => [['⚙️ کیف پول‌ها', 'admin:offlinecrypto']],
    ];

    /**
     * «💳 روش‌های پرداخت» — every way a customer can pay, one button each, with its state.
     *
     * It used to draw every rail as TWO buttons — the coloured toggle and a ⚙️ beside it — with every
     * rule about the rails underneath: 34 buttons on one screen, the largest hub in the panel, and the
     * one sellers named when they said the bot was too complicated. A rail now opens its own page (its
     * state, on/off and its settings, rail()), and the rules moved to «⚙️ قوانین پرداخت» (payRules()).
     *
     * A rail needs BOTH: switched on AND configured. «🟢 درگاه آنلاین» with no merchant code sells
     * nothing, so such a rail is marked ⚠️, and the body names it rather than letting the seller find
     * out from a customer. See Support\PaymentRails for what each rail counts as configured.
     */
    public function payments(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        // Only the rails this shop uses or has started setting up. All nineteen used to be here, most of them names the
        // seller had never heard of, each marked «⚠️» because the switches start on: the screen read as a list of faults.
        $kb = new InlineKeyboardMarkup;
        $broken = [];
        foreach (self::RAIL_GROUPS as $keys) {
            foreach ($keys as $key) {
                $name = substr($key, strlen('payment_'));
                if (! $this->railInUse($context, $name)) {
                    continue;
                }
                $kb->addRow($this->railButton($context, $name));
                if (Switches::enabled($context->tenant, $key) && ! PaymentRails::configured($context->tenant, $name)) {
                    $broken[] = self::RAIL_NAMES[$name] ?? $name;
                }
            }
        }

        // Said in the body too, because a ⚠️ on a button reports that something is wrong and not what.
        $body = [
            'مشتری با این روش‌ها پول می‌دهد. روی هرکدام بزنید تا روشن/خاموشش کنید یا تنظیماتش را ببینید.',
            '',
            '🟢 آماده · ⚠️ روشن ولی ناقص · 🔴 خاموش',
        ];
        if ($broken !== []) {
            $body[] = '';
            $body[] = '⚠️ «'.implode('» و «', $broken).'» هنوز کامل تنظیم نشده و مشتری آن را نمی‌بیند.';
        }
        if (! PaymentRails::anyLive($context->tenant)) {
            $body[] = '';
            $body[] = '❗️ الان هیچ راهی برای پرداخت مشتری نیست. ساده‌ترین شروع: «کارت‌به‌کارت» را بزنید و شماره کارتتان را ثبت کنید.';
        }
        if (($held = HeldPayments::query($context->tenant)->count()) > 0) {
            $body[] = '';
            $body[] = '⚠️ '.Num::persian((string) $held).' پرداخت آنلاین منتظر تصمیم شماست.';
            $kb->addRow(new InlineKeyboardButton('⚠️ پرداخت‌های معطل ('.Num::persian((string) $held).')', callback_data: 'admin:heldpays', style: Ui::PRIMARY));
        }

        $kb->addRow(new InlineKeyboardButton('➕ افزودن روش پرداخت', callback_data: 'admin:railadd'))
            ->addRow(new InlineKeyboardButton('⚙️ قوانین پرداخت', callback_data: 'admin:payrules'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:money'));

        $context->bot->editMessageText(
            text: Ui::screen('💳 روش‌های پرداخت', ...$body),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «➕ افزودن روش پرداخت» — the rails this shop has not set up yet, grouped by what they are. */
    public function addRail(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $kb = new InlineKeyboardMarkup;
        $body = [];
        foreach (self::RAIL_GROUPS as $group => $keys) {
            $row = [];
            $any = false;
            foreach ($keys as $key) {
                $name = substr($key, strlen('payment_'));
                if ($this->railInUse($context, $name)) {
                    continue;
                }
                $any = true;
                $label = self::RAIL_NAMES[$name] ?? $name;
                $button = new InlineKeyboardButton($label, callback_data: $name === 'stars' ? 'admin:stars' : "payrail:{$name}");
                // Two to a row, unless the name is too long for half of one.
                if (mb_strlen($label) > 16) {
                    $kb->addRow($button);

                    continue;
                }
                $row[] = $button;
                if (count($row) === 2) {
                    $kb->addRow(...$row);
                    $row = [];
                }
            }
            if ($row !== []) {
                $kb->addRow(...$row);
            }
            if ($any) {
                $body[] = self::RAIL_GROUP_HINTS[$group];
                $body[] = '';
            }
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:payments'));

        $context->bot->editMessageText(
            text: Ui::screen('➕ افزودن روش پرداخت', ...($body === [] ? ['همهٔ روش‌ها را راه انداخته‌اید.'] : [...$body, 'روشی را که حسابش را دارید انتخاب کنید و کلیدش را وارد کنید؛ بعد از آن مشتری همان لحظه می‌بیندش.'])),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    private function railButton(BotContext $context, string $name): InlineKeyboardButton
    {
        return new InlineKeyboardButton(
            $this->railMark($context, $name).' '.(self::RAIL_NAMES[$name] ?? $name),
            callback_data: $name === 'stars' ? 'admin:stars' : "payrail:{$name}",
        );
    }

    /** Set up, or at least begun: a shop that pasted half of a provider's keys must still see the «⚠️». */
    private function railInUse(BotContext $context, string $name): bool
    {
        if (in_array($name, ['card', 'wallet'], true)) {
            return true;
        }
        if (PaymentRails::configured($context->tenant, $name)) {
            return true;
        }
        $section = $context->tenant->payment_config[$name] ?? [];
        unset($section['driver'], $section['sandbox'], $section['fee_mode'], $section['next_id']);

        return is_array($section) && array_filter($section, fn ($v) => is_array($v) ? $v !== [] : trim((string) $v) !== '') !== [];
    }

    /**
     * One rail's page: what state it is in, the switch, and the screens that configure it.
     *
     * The switch is the shared `admin:toggle:payment_<rail>`, which returns here (returnAfterToggle).
     */
    public function rail(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! isset(self::RAIL_NAMES[$rail]) || $rail === 'stars') {
            // An unknown rail is an old or hand-made button; Stars has its own screen.
            $rail === 'stars' ? app(StarsScreen::class)->index($context) : $this->payments($context);

            return;
        }

        $key = 'payment_'.$rail;
        $on = $context->tenant->switch($key, Switches::defaultFor($key));
        $ready = PaymentRails::configured($context->tenant, $rail);
        $name = self::RAIL_NAMES[$rail];

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            $on ? '🔴 خاموش کن' : '🟢 روشن کن',
            callback_data: "admin:toggle:{$key}",
            style: $on ? Ui::DESTRUCTIVE : Ui::CONFIRM,
        ));
        foreach (self::RAIL_SETTINGS[$rail] ?? [] as [$label, $callback]) {
            $kb->addRow(new InlineKeyboardButton($label, callback_data: $callback));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:payments'));

        $state = match (true) {
            ! $on => '🔴 خاموش — مشتری این روش را نمی‌بیند.',
            $ready => '🟢 روشن و آماده — مشتری می‌تواند با آن پرداخت کند.',
            ! app(ExchangeRate::class)->sells($context->tenant, $rail) => '⚠️ نرخ دلار تازه نداریم — تا نرخ بازار برسد یا نرخ خودتان را وارد کنید، مشتری این روش را نمی‌بیند.',
            default => '⚠️ روشن ولی تنظیم نشده — تا تنظیماتش کامل نشود، مشتری نمی‌تواند با آن پرداخت کند.',
        };

        // Does it actually work, and is it worth keeping? The two things a seller opens this page to judge.
        $paid = Payment::where('tenant_id', $context->tenant->id)->where('rail', $rail)->where('status', 'confirmed');
        $last = (clone $paid)->max('confirmed_at');
        $stats = $last === null
            ? ($ready ? ['', 'هنوز هیچ پرداخت موفقی از این روش ثبت نشده است.'] : [])
            : ['',
                Ui::field('💰', 'این ماه', AdminFormat::money((int) Period::currentMonth()->scope(clone $paid, 'confirmed_at')->sum('amount'))),
                Ui::field('🕓', 'آخرین پرداخت موفق', Jalali::dateTime($last))];

        $context->bot->editMessageText(
            text: Ui::screen('💳 '.$name, $state, ...$stats),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⚙️ قوانین پرداخت» — the rules around the rails rather than the rails themselves.
     *
     * They sat under the rails on one screen; split off so that the rails screen answers its one
     * question — which ways can a customer pay — at a glance.
     */
    public function payRules(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }

        $t = $context->tenant;
        $state = fn (bool $on, string $detail = ''): string => $on ? '🟢 روشن'.($detail !== '' ? '، '.$detail : '') : '🔴 خاموش';
        $n = fn (int $v): string => Num::persian(number_format($v));
        $delay = AutoReceiptApproval::settings($t);
        $afterN = (int) ($t->branding['gateway_after_n'] ?? 0);
        $afterDays = (int) ($t->branding['gateway_after_days'] ?? 0);
        $trusted = array_filter(array_keys(TrustedCustomers::RAILS), fn (string $rail): bool => TrustedCustomers::restricts($t, $rail));
        $surcharged = count(array_filter(RailSurcharge::RAILS, fn (string $rail): bool => RailSurcharge::for($t, $rail)['mode'] !== RailSurcharge::OFF));
        $limited = count(array_filter(RailLimits::rails(), fn (string $rail): bool => RailLimits::stored($t, $rail, RailLimits::DEFAULT) !== null || RailLimits::overrides($t, $rail) !== []));
        $cashback = PaymentCashbackRule::where('tenant_id', $t->id)->where('is_active', true)->count();

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('⏱ تأیید خودکار رسید با تأخیر', callback_data: 'admin:autoreceipt'))
            // Who may see which rail, and when.
            ->addRow(
                new InlineKeyboardButton('🏦 درگاه پس از N خرید', callback_data: 'setval:gateway_after_n'),
                new InlineKeyboardButton('⏳ درگاه پس از N روز', callback_data: 'setval:gateway_after_days'),
            )
            ->addRow(
                new InlineKeyboardButton('⭐ کاربران قابل اعتماد', callback_data: 'admin:paytrust'),
                new InlineKeyboardButton('↕️ ترتیب نمایش', callback_data: 'admin:railorder'),
            )
            // What the customer pays, up and down.
            ->addRow(
                new InlineKeyboardButton('📏 حداقل و حداکثر مبلغ', callback_data: 'admin:raillimits'),
                new InlineKeyboardButton('🧾 کارمزد با مشتری', callback_data: 'admin:railsurcharge'),
            )
            ->addRow(
                new InlineKeyboardButton('💰 کش‌بک', callback_data: 'admin:cashback'),
                new InlineKeyboardButton('🧩 پرداخت ترکیبی', callback_data: 'admin:hybrid'),
            )
            ->addRow(
                new InlineKeyboardButton('🔁 انتقال بین کاربران', callback_data: 'admin:xferlim'),
                new InlineKeyboardButton('🧹 حذف پیام‌های پرداخت', callback_data: 'admin:paymsg'),
            )
            ->addRow(Switches::button($t, MiniApp::PAY_IN_BOT, 'ادامهٔ پرداخت مینی‌اپ در ربات'))
            // Optional fingerprint/face confirmation of the mini app's money-out calls (Support\MiniAppBiometric).
            ->addRow(Switches::button($t, MiniAppBiometric::SWITCH, 'تأیید با اثر انگشت در مینی‌اپ'))
            ->addRow(new InlineKeyboardButton('💳 روش‌های پرداخت', callback_data: 'admin:payments'))
            ->addRow(AdminNav::sectionBack($t, 'admin:money'));

        // What is in force now, not what each button is for: a seller opens this to see how receipts get approved and who
        // is offered what, and had to open twelve screens to find out.
        $context->bot->editMessageText(
            text: Ui::screen(
                '⚙️ قوانین پرداخت',
                '<b>رسیدهای کارت‌به‌کارت چطور تأیید می‌شوند؟</b>',
                Ui::field('⏱', 'خودکار بعد از مهلت', $state(AutoReceiptApproval::enabled($t), $n((int) $delay['delay']).' دقیقه پس از رسید'
                    .($delay['max_amount'] > 0 ? '، تا '.Ui::toman((int) $delay['max_amount']) : ''))),
                'هرچه با این تأیید نشود، منتظر دست شما می‌ماند.',
                '',
                '<b>مشتری کدام روش را می‌بیند؟</b>',
                Ui::field('🏦', 'درگاه آنلاین', match (true) {
                    $afterN > 0 && $afterDays > 0 => 'پس از '.$n($afterN).' خرید و '.$n($afterDays).' روز عضویت',
                    $afterN > 0 => 'پس از '.$n($afterN).' خرید',
                    $afterDays > 0 => 'پس از '.$n($afterDays).' روز عضویت',
                    default => 'برای همه',
                }),
                Ui::field('⭐', 'فقط قابل اعتمادها', $trusted === [] ? 'هیچ روشی محدود نیست' : implode('، ', array_map(fn (string $rail): string => TrustedCustomers::RAILS[$rail], $trusted))),
                '',
                '<b>چقدر می‌پردازد؟</b>',
                Ui::field('📏', 'حداقل و حداکثر', $limited > 0 ? 'روی '.$n($limited).' روش' : 'تعیین نشده'),
                Ui::field('🧾', 'کارمزد با مشتری', $surcharged > 0 ? 'روی '.$n($surcharged).' درگاه' : '🔴 خاموش'),
                Ui::field('💰', 'کش‌بک', $cashback > 0 ? $n($cashback).' قانون فعال' : 'قانونی ندارید'),
                Ui::field('🧩', 'پرداخت ترکیبی', $state(Switches::enabled($t, PaymentKeyboard::HYBRID_SWITCH), 'کسری کیف پول با روش دیگر')),
                '',
                '<b>بقیه</b>',
                Ui::field('🔁', 'انتقال بین کاربران', $state(TransferLimits::forTenant($t)['enabled'])),
                Ui::field('🧹', 'حذف پیام پرداخت', $state(PaymentMessages::enabled($t), 'پس از '.$n(PaymentMessages::hours($t)).' ساعت')),
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🔙 کارت‌به‌کارت» — back from a rail's own settings screen to that rail's page (rail()), where
     * the admin came from, rather than to the list of every rail. A reseller's bot has no rails of
     * its own; there it is their panel.
     */
    public static function railBack(Tenant $tenant, string $rail): InlineKeyboardButton
    {
        return $tenant->type === 'reseller' || ! isset(self::RAIL_NAMES[$rail])
            ? AdminNav::sectionBack($tenant, 'admin:payments')
            : new InlineKeyboardButton('🔙 بازگشت', callback_data: "payrail:{$rail}");
    }

    /** 🟢 on and configured, ⚠️ on but not, 🔴 off. */
    private function railMark(BotContext $context, string $rail): string
    {
        $key = 'payment_'.$rail;
        if (! $context->tenant->switch($key, Switches::defaultFor($key))) {
            return '🔴';
        }

        return PaymentRails::configured($context->tenant, $rail) ? '🟢' : '⚠️';
    }

    /**
     * «🤖 تنظیمات ربات» — the four bot-settings screens, gathered.
     *
     * A shop owner does not come through here any more: «⚙️ تنظیمات» lists the four directly, because
     * an intermediate screen whose only content is four links is a tap that tells the operator
     * nothing. It stays for a reseller's own bot, which has no config hub and reaches these from its
     * own panel — and for any old message still carrying the callback.
     */
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $owner = $context->tenant->type !== 'reseller';
        $kb = new InlineKeyboardMarkup;
        // The shop owner's one-screen view of every switch. Not on a reseller's bot: most of the
        // features on it are the parent shop's to decide, and its guard would bounce them.
        if ($owner) {
            $kb->addRow(new InlineKeyboardButton('🎛 مدیریت قابلیت‌ها', callback_data: 'admin:featurehub', style: Ui::PRIMARY));
        }
        $kb->addRow(
            new InlineKeyboardButton('🤖 ربات و فروش', callback_data: 'admin:core'),
            new InlineKeyboardButton('📐 چیدمان منو', callback_data: 'admin:menulayout'),
        )
            ->addRow(
                new InlineKeyboardButton('🔐 عضویت و امنیت', callback_data: 'admin:access'),
                new InlineKeyboardButton('🧰 امکانات و تحویل', callback_data: 'admin:features'),
            )
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: AdminNav::settingsBack($context->tenant)));

        $lines = [
            '• 🤖 ربات و فروش — روشن/خاموش‌کردن کل ربات، فروش و تمدید',
            '• 📐 چیدمان منو — کدام دکمه‌ها در منوی مشتری باشد',
            '• 🔐 عضویت و امنیت — تأیید شماره، ضد اسپم، ورود با دعوت',
            '• 🧰 امکانات و تحویل — نام‌گذاری اشتراک، شکل تحویل و دکمه‌های کارت سرویس',
        ];
        if ($owner) {
            array_unshift($lines, '• 🎛 مدیریت قابلیت‌ها — همهٔ کلیدهای روشن/خاموش فروشگاه در یک صفحه');
        }

        $context->bot->editMessageText(
            text: Ui::screen('🤖 تنظیمات ربات', ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function core(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach (['bot' => 'کل ربات', 'sales' => 'فروش سرویس', 'renew' => 'تمدید سرویس'] as $key => $label) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
        }
        if ($context->tenant->type !== 'reseller') {
            // The sale's owner decides: a failed paid order whose server was full is refunded at once.
            $kb->addRow(Switches::button($context->tenant, ProvisionAccountJob::CAPACITY_REFUND_SWITCH, 'بازپرداخت خودکار هنگام پر بودن ظرفیت'));
        }
        // Delivery, naming and the service card's buttons — what happens AFTER a sale.
        $kb->addRow(new InlineKeyboardButton('🧰 امکانات و تحویل', callback_data: 'admin:features'));
        $kb->addRow(...$this->footer($context));

        $context->bot->editMessageText(
            text: Ui::screen('🤖 ربات و فروش',
                'روی هر مورد بزنید تا روشن یا خاموش شود.',
                '',
                Ui::field('🤖', 'کل ربات', 'خاموش که باشد ربات به مشتری پاسخ نمی‌دهد — ادمین‌ها همچنان وارد پنل می‌شوند و می‌توانند دوباره روشنش کنند'),
                Ui::field('🛒', 'فروش سرویس', 'خرید جدید بسته می‌شود؛ سرویس‌های فعلی دست‌نخورده می‌مانند'),
                Ui::field('🔄', 'تمدید سرویس', 'تمدید بسته می‌شود؛ برای وقتی پنل مشکل دارد و نمی‌خواهید تعهد تازه بدهید'),
                Ui::field('🧰', 'امکانات و تحویل', 'نام‌گذاری اشتراک، شکل تحویل سرویس و دکمه‌های کارت سرویس'),
                Ui::field('💸', 'بازپرداخت خودکار', 'اگر سرویسی که مشتری پولش را داده فقط به‌خاطر پر بودن ظرفیت همهٔ سرورها ساخته نشود، مبلغ بلافاصله به کیف پولش برمی‌گردد (پیش‌فرض: خاموش — سفارش می‌ماند تا با «تلاش مجدد» کامل شود)'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function access(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $kb = new InlineKeyboardMarkup;
        // The phone requirement is a per-section checklist now — its own page (PhoneGateScreen).
        $kb->addRow(new InlineKeyboardButton(
            (PhoneGate::sections($context->tenant) !== [] ? '🟢 ' : '🔴 ').'📱 احراز شماره',
            callback_data: 'phonegate',
        ));
        foreach (['iranian_only' => 'فقط شماره ایران', 'antispam' => 'محافظ ضد اسپم'] as $key => $label) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
        }
        // The third term of entry, beside the phone and the channels: an invite link.
        $kb->addRow(Switches::button($context->tenant, 'invite_only', 'ورود فقط با لینک دعوت'));
        $kb->addRow(
            new InlineKeyboardButton('🔗 کانال‌های اجباری', callback_data: 'admin:channels'),
            new InlineKeyboardButton('📜 قوانین ربات', callback_data: 'admin:rules'),
        );
        $kb->addRow(...$this->footer($context));

        $context->bot->editMessageText(
            text: Ui::screen('🔐 عضویت و امنیت',
                'چه کسی اجازهٔ ورود به فروشگاه را دارد.',
                '',
                Ui::field('📱', 'احراز شماره', 'انتخاب کنید کدام بخش‌ها (خرید، تمدید، شارژ، … یا کل ربات) شمارهٔ تأییدشده بخواهند'),
                Ui::field('🇮🇷', 'فقط شماره ایران', 'شمارهٔ غیرایرانی پذیرفته نمی‌شود'),
                Ui::field('🛡', 'محافظ ضد اسپم', 'جلوی پیام پشت‌سرهم و ساخت انبوه تست را می‌گیرد'),
                Ui::field('🔒', 'ورود فقط با لینک دعوت', 'بدون لینک دعوت، فروشگاه دیده نمی‌شود — مشتریان فعلی، ادمین‌ها و نمایندگان مستثنا هستند'),
                Ui::field('🔗', 'کانال‌های اجباری', 'عضویت در کانال، شرط استفاده از ربات'),
                Ui::field('📜', 'قوانین ربات', 'متنی که مشتری پیش از استفاده می‌پذیرد'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function features(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach (['import_config' => 'افزودن سرویس قبلی'] as $key => $label) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
        }
        // «🔁 تمدید با پلن دیگر» on the renewal invoice: another plan of the same category and server.
        $kb->addRow(Switches::button($context->tenant, InvoiceScreen::OTHER_PLAN_SWITCH, 'تمدید با پلن دیگرِ همان دسته'));
        // On: the buyer names each subscription and it is built as «ali_6788755». Off: named from
        // their Telegram handle without asking. The switch decides whether the buyer is ASKED; the
        // style below decides what the username is made OF — and two of the styles use no name at
        // all, which is why they sit next to each other.
        $kb->addRow(Switches::button($context->tenant, 'service_name', 'انتخاب نام اشتراک توسط کاربر'));
        // «⏸ غیرفعال» in the customer's «⚙️ مدیریت سرویس». Off: nobody can pause, but a service already
        // paused can still be resumed.
        $kb->addRow(Switches::button($context->tenant, ServiceScreen::PAUSE_SWITCH, 'دکمهٔ «غیرفعال کردن سرویس» برای مشتری'));
        // «📡 وضعیت سرویس‌ها» (and «🐞 گزارش مشکل» beside it) on the customer's support screen.
        $kb->addRow(Switches::button($context->tenant, 'service_status', 'صفحهٔ وضعیت سرویس‌ها'));
        $kb->addRow(new InlineKeyboardButton(
            '🏷 الگوی نام اشتراک: '.UsernameStyle::label(UsernameStyle::of($context->tenant)),
            callback_data: 'admin:usernamestyle',
        ));
        $kb->addRow(Switches::button($context->tenant, LatinDigits::SWITCH, 'اعداد لاتین (0-9) در کل ربات'));

        $mode = $context->tenant->branding['delivery_mode'] ?? 'both';
        $modeLabel = ['sublink' => 'فقط لینک اشتراک', 'configs' => 'فقط کانفیگ‌ها', 'both' => 'هر دو'][$mode] ?? 'هر دو';
        $kb->addRow(new InlineKeyboardButton("📦 حالت تحویل: {$modeLabel}", callback_data: 'admin:deliverymode'));
        // The filename and caption of the WireGuard / OpenVPN files a service is delivered as.
        // The shop owner's: a reseller's bot reaching for it was sent back to the reseller menu.
        if ($context->tenant->type !== 'reseller') {
            $kb->addRow(new InlineKeyboardButton('📄 نام و توضیح فایل کانفیگ', callback_data: 'admin:cfgfile'));
        }
        // Beside the delivery mode because it is the other half of the same question: on «فقط لینک
        // اشتراک» this is what still lets a customer list (and copy) the configs inside the link.
        $kb->addRow(Switches::button($context->tenant, SubscriptionLinks::SWITCH, 'دکمهٔ «همهٔ لینک‌های ساب» برای مشتری'));
        // On, the link customers receive is the bot's own (usage bar and expiry for every panel type).
        $kb->addRow(Switches::button($context->tenant, BotSubscription::SWITCH, 'لینک اشتراک از طریق ربات (نوار مصرف در برنامه)'));
        // A link button ON each delivered service's own message (TutorialButtonScreen).
        $kb->addRow(new InlineKeyboardButton(
            (Switches::enabled($context->tenant, TutorialButton::SWITCH) ? '🟢' : '🔴').' 📚 دکمهٔ کانال آموزش زیر سرویس',
            callback_data: 'admin:tutbtn',
        ));
        $kb->addRow(...$this->footer($context));

        $context->bot->editMessageText(
            text: Ui::screen('🧰 امکانات و تحویل',
                'نام‌گذاری اشتراک‌ها، شکل تحویل سرویس و دکمه‌های کارت سرویس.',
                '',
                Ui::field('📥', 'افزودن سرویس قبلی', 'مشتری می‌تواند سرویسی که جای دیگر خریده را وارد ربات کند'),
                Ui::field('⏸', 'غیرفعال کردن سرویس', 'مشتری سرویس خودش را موقتاً متوقف و دوباره فعال کند'),
                Ui::field('📡', 'صفحهٔ وضعیت سرویس‌ها', 'کدام سرورها در دسترس‌اند، و «گزارش مشکل» برای مشتری'),
                Ui::field('🔗', 'لینک‌های ساب', 'دکمهٔ «همهٔ لینک‌ها» و لینک اشتراک از طریق ربات'),
                Ui::field('🏷', 'نام اشتراک', 'مشتری نام اکانتش را خودش بگذارد، یا الگویی که شما تعیین می‌کنید'),
                Ui::field('🔢', 'اعداد لاتین', 'همهٔ اعداد پیام‌ها و دکمه‌ها به‌صورت 123 نمایش داده شود، نه ۱۲۳'),
                Ui::field('📦', 'حالت تحویل', 'لینک اشتراک، کانفیگ‌های جدا، یا هر دو'),
                Ui::field('📚', 'دکمهٔ کانال آموزش', 'دکمه‌ای زیر پیام لینک و کانفیگ هر سرویس که مستقیم کانال آموزش شما را باز می‌کند'),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The last row of the three bot-settings screens: back, and — for a shop owner — the hub that
     * shows these same switches beside every other one, so the two never read as rival places.
     *
     * @return list<InlineKeyboardButton>
     */
    private function footer(BotContext $context): array
    {
        $back = AdminNav::botSettingsBack($context->tenant);

        return $context->tenant->type === 'reseller'
            ? [$back]
            : [$back, new InlineKeyboardButton('🎛 همهٔ قابلیت‌ها', callback_data: 'admin:featurehub')];
    }

    public function crons(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        // Drawn through Switches::button, not by hand: the dot then comes from the SAME default the
        // job itself reads (Switches::defaultFor), and the key is one the allow-list has seen. Both
        // halves were wrong while this screen built its own buttons — «🔄 انتقال خودکار» showed green
        // for a feature that ships off, and «🧾 ثبت هزینه‌ها» was a switch nothing could flip.
        $kb = new InlineKeyboardMarkup;
        $purgeDays = ExpiredPurge::days($context->tenant);
        foreach (Switches::CRONS as $key => [$label]) {
            $kb->addRow(Switches::button($context->tenant, $key, $label));
            // The purge's own number sits under its switch, and only while it is on: a window for
            // a sweep that does not run is a setting that changes nothing.
            if ($key === 'cron_purge' && $context->tenant->switch('cron_purge', true)) {
                $kb->addRow(new InlineKeyboardButton('🗓 حذف منقضی‌ها پس از: '.ExpiredPurge::label($purgeDays), callback_data: 'admin:purgedays'));
            }
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:tools'));

        $lines = ['کارهایی که ربات خودش، بدون شما، در زمان مقرر انجام می‌دهد.', '', 'روی هر مورد بزنید تا روشن/خاموش شود:', ''];
        foreach (Switches::CRONS as $key => [$label, $desc]) {
            $lines[] = '• '.$label.' — '.($key === 'cron_purge' ? Switches::purgeDescription($purgeDays) : $desc);
        }

        $context->bot->editMessageText(text: Ui::screen('⏱ کرون‌ها', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🗓 حذف پس از» — how many days an expired service waits for its renewal before bot:purge
     * removes it from the panel and the bot. Quick picks plus a typed number.
     */
    public function purgeDays(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $current = ExpiredPurge::days($context->tenant);
        $kb = new InlineKeyboardMarkup;
        $row = [];
        foreach (ExpiredPurge::PRESETS as $days) {
            $row[] = new InlineKeyboardButton(($days === $current ? '✅ ' : '').Num::persian((string) $days), callback_data: "purgeday:{$days}");
        }
        $kb->addRow(...$row)
            ->addRow(new InlineKeyboardButton('✏️ عدد دلخواه', callback_data: 'purgedayask'))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:crons'));

        $context->bot->editMessageText(text: Ui::screen(
            '🗓 حذف سرویس منقضی',
            'سرویسی که تمدید نشود، چند روز بعد از انقضا از پنل و ربات حذف شود؟',
            '',
            'الان: '.ExpiredPurge::label($current),
            '',
            'تا آن روز مشتری هنوز می‌تواند همان سرویس را تمدید کند؛ بعدش باید سرویس تازه بخرد.',
            'سرویسی که با «➕ افزودن سرویس قبلی» یا از ربات قبلی آمده فقط از ربات حذف می‌شود، نه از پنل.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** A quick pick on «🗓 حذف پس از». */
    public function setPurgeDays(BotContext $context, int $days): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! ExpiredPurge::valid($days)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        $this->storePurgeDays($context, (int) $context->bot->userId(), $days);
        $context->bot->answerCallbackQuery(text: '✅ حذف پس از '.ExpiredPurge::label($days));
        $this->crons($context);
    }

    public function askPurgeDays(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $this->ask($context, $context->user(), 'purgedays', Ui::screen(
            '🗓 حذف سرویس منقضی',
            'چند روز بعد از انقضا حذف شود؟',
            'یک عدد بین '.Num::persian((string) ExpiredPurge::MIN_DAYS).' و '.Num::persian((string) ExpiredPurge::MAX_DAYS).' بفرستید.',
        ), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'purgedays'. */
    public function savePurgeDays(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'settings')) {
            return;
        }
        // wholeOrNull, not intOrNull: «1.5» is fifteen days to the stripping parser and «-3» three.
        $days = Num::wholeOrNull($text);
        if ($days === null || ! ExpiredPurge::valid($days)) {
            $this->reask($context, $admin, 'purgedays', 'یک عدد بین '.Num::persian((string) ExpiredPurge::MIN_DAYS).' و '.Num::persian((string) ExpiredPurge::MAX_DAYS).' بفرستید:');

            return;
        }
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $this->storePurgeDays($context, (int) $admin->telegram_id, $days);
        $context->bot->sendMessage(
            text: '✅ سرویس‌های منقضی '.ExpiredPurge::label($days).' بعد از انقضا حذف می‌شوند.',
            reply_markup: $this->backTo('admin:crons', '🔙 بازگشت'),
        );
    }

    private function storePurgeDays(BotContext $context, int $by, int $days): void
    {
        $before = ExpiredPurge::days($context->tenant);
        ExpiredPurge::save($context->tenant, $days);
        AuditLog::record($context->tenant->id, 'purge.days', $by, $context->tenant, ['from' => $before, 'to' => $days]);
    }

    public function deliveryMode(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $next = ['configs' => 'sublink', 'sublink' => 'both', 'both' => 'configs'];
        $cur = $context->tenant->branding['delivery_mode'] ?? 'both';
        $context->tenant->update(['branding' => array_merge($context->tenant->branding ?? [], ['delivery_mode' => $next[$cur] ?? 'both'])]);
        $this->features($context);
    }

    /**
     * Which scope owns each switch — the section whose screen the toggle sits on.
     *
     * `admin:toggle:{key}` is ONE callback shared by every switch in the bot, so a single scope on it
     * is wrong in both directions. Guarded by `settings` alone, an admin trusted with the settings
     * section could flip the payment rails «💳 پرداخت‌ها» keeps behind `finance` — and, worse for the
     * people it happens to, a `catalog` admin tapping «سرویس دلخواه» on their own pricing screen, or a
     * `tickets` admin tapping the two support switches on «تنظیمات پشتیبانی», was refused by a scope
     * belonging to a screen they never see.
     *
     * Prefixes are matched longest-first by scopeFor(); anything unlisted is `settings`, which is what
     * the switches on this file's own screens are.
     *
     * @var array<string,string>
     */
    protected const SCOPES = [
        'payment_' => 'finance',
        MiniApp::PAY_IN_BOT => 'finance',
        MiniAppBiometric::SWITCH => 'finance',
        'refund_request' => 'finance',
        'card_exact_amount' => 'finance',
        'card_protect' => 'finance',
        AutoReceiptApproval::SWITCH => 'finance',
        'custom_service' => 'catalog',
        DiscountCode::ENTRY_SWITCH => 'marketing',
        // The «تغییر لوکیشن» switch sits on «قیمت‌های پایه» with its fee and its cap, so it belongs
        // to whoever holds the catalogue — not to `settings`, whose screen it is nowhere near.
        LocationChange::SWITCH => 'catalog',
        PlanStock::SCARCITY_SWITCH => 'catalog',
        PlanStock::SOLDOUT_SWITCH => 'catalog',
        BuyScreen::AUTO_SKIP_SWITCH => 'panels',
        PaymentKeyboard::HYBRID_SWITCH => 'finance',
        'trial' => 'marketing',
        'support_tickets' => 'tickets',
        'support_direct' => 'tickets',
    ];

    /**
     * The scope a switch belongs to — an exact key, then a prefix, then `settings`.
     *
     * Public because «🎛 مدیریت قابلیت‌ها» draws every switch on one screen and must refuse exactly
     * what the switch's own screen refuses — not a scope of its own.
     */
    public function scopeFor(string $key): string
    {
        if (isset(self::SCOPES[$key])) {
            return self::SCOPES[$key];
        }

        foreach (self::SCOPES as $prefix => $scope) {
            if (str_ends_with($prefix, '_') && str_starts_with($key, $prefix)) {
                return $scope;
            }
        }

        return 'settings';
    }

    public function toggle(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context, $this->scopeFor($key))) {
            return;
        }

        if (! $this->applyToggle($context, $key) && $key === DiscountCode::ENTRY_SWITCH) {
            $context->bot->answerCallbackQuery(text: 'ورود کد تخفیف را فروشگاه اصلی تعیین می‌کند.', show_alert: true);

            return;
        }

        // Return to the screen the toggle lives on.
        $this->returnAfterToggle($context, $key);
    }

    /**
     * Flip one allow-listed switch and do what flipping it entails — without drawing anything.
     *
     * Split from toggle() so «🎛 مدیریت قابلیت‌ها» flips a switch exactly as its own screen does: the
     * monitor clearing its verdicts, the storefront minting its link, the audit line. A second copy of
     * these lines in the hub is how the two would drift, and the hub then has a switch that «works»
     * everywhere except where it matters. The caller has already checked the admin's scope.
     *
     * Returns false for a key that is not on the allow-list, which changes nothing.
     */
    public function applyToggle(BotContext $context, string $key): bool
    {
        return self::flipSwitch($context->tenant, $key, (int) $context->bot->userId());
    }

    /**
     * applyToggle() without a chat: the one write behind every `tenant.switches` flip, side
     * effects included.
     */
    public static function flipSwitch(Tenant $tenant, string $key, int $actorId): bool
    {
        // Read from the owner shop for a reseller's sub-bot, so a write here would be a success that
        // changes nothing.
        if ($key === DiscountCode::ENTRY_SWITCH && $tenant->isReseller()) {
            return false;
        }

        if (in_array($key, Switches::toggleable(), true)) {
            $switches = $tenant->switches ?? [];
            $switches[$key] = ! ($switches[$key] ?? Switches::defaultFor($key));
            $tenant->update(['switches' => $switches]);
            $tenant->refresh();
            AuditLog::record($tenant->id, 'switch.toggled', $actorId, $tenant, [$key => $switches[$key]]);

            // Switching the monitor OFF stops the probe entirely (CheckPanelHealthJob returns before
            // it runs), and that leaves anything currently marked `unreachable` marked forever —
            // which is not «stop checking», it is «close that panel's shop permanently». Nothing
            // would ever set it back, because the only thing that does is the probe.
            //
            // So turning it off also clears the verdict it left behind. A seller who turns off
            // monitoring is saying the panel is fine; taking them at their word is the whole point of
            // the switch.
            if ($key === 'cron_monitor' && $switches[$key] === false) {
                $tenant->panels()->where('status', 'unreachable')->update(['status' => 'active']);
            }

            return true;
        }

        return false;
    }

    /** The screen a switch's own button lives on — where toggle() lands the admin afterwards. */
    private function returnAfterToggle(BotContext $context, string $key): void
    {
        if (in_array($key, [PlanStock::SCARCITY_SWITCH, PlanStock::SOLDOUT_SWITCH], true)) {
            // All of them live in «⚙️ تنظیمات فروشگاه» now; a stale `admin:toggle:` lands there too.
            app(ManualSaleScreen::class)->settings($context);
        } elseif ($key === PaymentKeyboard::HYBRID_SWITCH) {
            app(HybridPayScreen::class)->index($context);
        } elseif (in_array($key, [MiniApp::PAY_IN_BOT, MiniAppBiometric::SWITCH], true)) {
            $this->payRules($context);
        } elseif ($key === BuyScreen::AUTO_SKIP_SWITCH) {
            app(PanelScreen::class)->index($context);
        } elseif ($key === MainMenuLayout::STORE_IN_BUY) {
            app(MainMenuScreen::class)->button($context, 'store');
        } elseif ($key === TutorialButton::SWITCH) {
            app(TutorialButtonScreen::class)->index($context);
        } elseif ($key === MyServicesScreen::TWO_PER_ROW) {
            app(MainMenuScreen::class)->index($context);
        } elseif (str_starts_with($key, 'cron_')) {
            $this->crons($context);
        } elseif ($key === 'custom_service' && $context->isReseller()) {
            // The tiers are the shop's; a reseller's switch sits beside their own tariff.
            app(ResellerPricingScreen::class)->customTariff($context);
        } elseif ($key === 'custom_service') {
            app(PriceTierScreen::class)->index($context);
        } elseif ($key === DiscountCode::ENTRY_SWITCH) {
            app(DiscountScreen::class)->index($context);
        } elseif ($key === LocationChange::SWITCH) {
            app(ShopValuesScreen::class)->index($context);
        } elseif ($key === AutoReceiptApproval::SWITCH) {
            app(AutoReceiptScreen::class)->index($context);
        } elseif (in_array($key, ['card_exact_amount', 'card_protect'], true)) {
            app(PayCardScreen::class)->index($context);
        } elseif ($key === 'payment_stars') {
            app(StarsScreen::class)->index($context);
        } elseif (str_starts_with($key, 'payment_')) {
            $this->rail($context, substr($key, strlen('payment_')));
        } elseif ($key === 'trial' && $context->isReseller()) {
            // The test settings are the shop's own (TrialScreen is owner-only); a reseller owns just
            // the switch, which sits on their own menu.
            app(ResellerMenuScreen::class)->show($context);
        } elseif ($key === 'trial') {
            app(TrialScreen::class)->index($context);
        } elseif (in_array($key, ['bot', 'sales', 'renew', ProvisionAccountJob::CAPACITY_REFUND_SWITCH], true)) {
            $this->core($context);
        } elseif (in_array($key, ['require_phone', 'iranian_only'], true)) {
            app(PhoneGateScreen::class)->index($context);
        } elseif (in_array($key, ['antispam', 'invite_only'], true)) {
            $this->access($context);
        } elseif (in_array($key, ['notify_admin_sales', 'join_notify', 'import_config', InvoiceScreen::OTHER_PLAN_SWITCH, 'service_name', ServiceScreen::PAUSE_SWITCH, 'service_status', LatinDigits::SWITCH, SubscriptionLinks::SWITCH, BotSubscription::SWITCH], true)) {
            $this->features($context);
        } elseif (in_array($key, ['support_tickets', 'support_direct'], true)) {
            app(SupportConfigScreen::class)->index($context);
        } elseif ($key === 'refund_request') {
            app(RefundRequestScreen::class)->index($context);
        } elseif (str_starts_with($key, 'notify_')) {
            app(NotificationScreen::class)->index($context);
        } else {
            $this->index($context);
        }
    }
}
