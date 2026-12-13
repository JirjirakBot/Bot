<?php

namespace App\Support;

use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\InvoiceScreen;
use App\Bot\Screens\MyServicesScreen;
use App\Bot\Screens\ServiceScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\DiscountCode;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * A shop's on/off settings: which exist, which ship off, and how one is drawn.
 *
 * `Tenant::switch()` reads a flag but cannot say what it should be when nobody has set it, so every
 * caller had to remember the default and pass it. That worked until two callers disagreed — one
 * reading `require_phone` as on, another as off, both correct according to themselves. The default
 * belongs to the switch, not to whoever is asking about it.
 *
 * Everything defaults ON. A shop that installs the bot wants the features; the exceptions are listed
 * below and each is there for a stated reason, because a silent default is how a setting nobody chose
 * ends up governing a shop's money.
 */
final class Switches
{
    /** Switches that ship OFF; everything else defaults ON. */
    public const OFF_BY_DEFAULT = [
        MiniApp::PAY_IN_BOT,
        // «🔁 تمدید با پلن دیگر» — lets a customer renew on another plan of the same category. It
        // changes what a renewal may become, so a shop opts in (InvoiceScreen::renewChoicesFor).
        InvoiceScreen::OTHER_PLAN_SWITCH,
        // «تأیید با اثر انگشت در مینی‌اپ» — makes the mini app's money-out calls need a biometric proof;
        // it changes what EVERY customer must do to transfer, so a shop opts in (Support\MiniAppBiometric).
        MiniAppBiometric::SWITCH,
        // The two Iranian card gateways added after the shops were set up: a shop pasting a key
        // should choose to start selling through it, not find it live the moment the key is saved.
        'payment_hooshpay',
        'payment_tonpays',
        // Variza and CubePay: same reasoning — a shop pasting a key chooses to start selling through it.
        'payment_variza',
        'payment_cubepay',
        // IranPay (Tetra98), AbanGateway, CubePay's crypto side and the manual crypto transfer: same reasoning.
        'payment_iranpay',
        'payment_abangateway',
        'payment_cubecrypto',
        'payment_offlinecrypto',
        // «⏱ تأیید خودکار رسید با تأخیر» — the clock approves a card receipt nobody decided on; the seller's own risk to take.
        AutoReceiptApproval::SWITCH,
        // «💸 بازپرداخت خودکار هنگام پر بودن ظرفیت» — off because it gives up a sale on the shop's
        // behalf: a failed order is normally kept so a retry can finish it once the panel is back.
        ProvisionAccountJob::CAPACITY_REFUND_SWITCH,
        'require_phone',
        'iranian_only',
        'custom_service',
        'cron_autorelocate',
        'notify_outage',
        'notify_usage_digest',
        'support_direct',
        // Off by default because it changes what CUSTOMERS are asked to pay: an exact, slightly-odd
        // figure instead of the round price. A shop that already sells should opt into that, not
        // discover it on their next invoice.
        'card_exact_amount',
        // Off by default: with it on, the card invoice arrives as a new message rather than editing
        // the one the customer tapped, and screenshots/forwards of it are blocked.
        'card_protect',
        // «🔢 اعداد لاتین» — off because it changes how every message of a shop already happy with
        // Persian digits looks. See LatinDigits.
        LatinDigits::SWITCH,
        // «🚪 خروج از کانال اجباری» — off: a busy channel loses people daily, and announcing every one
        // is a choice a shop makes, not a default it discovers.
        'notify_channel_leave',
        // Closes the shop to anyone without an invite link. The only switch here that turns away
        // paying customers, so a shop opts into it deliberately or not at all.
        'invite_only',
        // A refund button in front of customers. Off because it changes what the shop is PROMISING:
        // some sellers want it (cheaper than a ticket, and it turns an argument into a form), others
        // sell services where a refund is not on offer and the button alone would create the
        // expectation that it is. See RefundRequests.
        'refund_request',
        // «📚 دکمهٔ کانال آموزش» under every delivered service. Off: a link button appearing under
        // every shop's configs overnight — pointing nowhere until a link is set — is the shop's call.
        TutorialButton::SWITCH,
        // «🔗 اشتراک از طریق ربات» — the link handed out is served by the bot (BotSubscription). Off:
        // it makes the bot a dependency of every client refresh, which a shop opts into.
        BotSubscription::SWITCH,
    ];

    public static function defaultFor(string $key): bool
    {
        return ! in_array($key, self::OFF_BY_DEFAULT, true);
    }

    /** Is this switch on for this shop, according to its own default? */
    public static function enabled(Tenant $tenant, string $key): bool
    {
        return (bool) $tenant->switch($key, self::defaultFor($key));
    }

    /**
     * The toggle as a button: a dot for the state, and a callback that flips it.
     *
     * State and action on one button rather than a label plus a separate control, because on a phone
     * the second row is where a misread happens — «🔴 اجباری بودن شماره» is unambiguous in a way that
     * «شماره: خاموش» beside a «تغییر» button is not.
     */
    public static function button(Tenant $tenant, string $key, string $label): InlineKeyboardButton
    {
        $enabled = self::enabled($tenant, $key);

        return InlineKeyboardButton::make(
            ($enabled ? '🟢 ' : '🔴 ').$label,
            callback_data: "admin:toggle:{$key}",
            style: $enabled ? Ui::CONFIRM : Ui::DESTRUCTIVE,
        );
    }

    /**
     * The same control for a boolean that is not a shop switch — a flag on one row.
     *
     * `plans.requires_approval` lives on a product, so `button()` cannot draw it: there is no switch
     * key to toggle and no tenant to read it from. What has to be shared is the CONTRACT, not the
     * storage — a dot for the state and a callback that flips it, on one button — because a second
     * spelling of the same control is how a screen ends up with «تأیید: خاموش» beside a «تغییر»
     * button, which is the arrangement the comment above exists to prevent.
     */
    public static function flag(bool $enabled, string $label, string $callback): InlineKeyboardButton
    {
        return InlineKeyboardButton::make(
            ($enabled ? '🟢 ' : '🔴 ').$label,
            callback_data: $callback,
            style: $enabled ? Ui::CONFIRM : Ui::DESTRUCTIVE,
        );
    }

    /** Customer-facing notification switches, and what each is called on the settings screen. */
    public const NOTIFY_USER = [
        // Automatic movements only: an admin's hand-made change is always announced (WalletService::notify).
        'notify_wallet' => '👛 اطلاع خودکار تغییرات کیف پول',
        'notify_outage' => '🚨 گزارش اختلال سرور به کاربر',
        'notify_usage_digest' => '📊 خلاصه مصرف ماهانه',
        // One invitation after a renewal paid by card/gateway/crypto; ON by default — see AutoRenewInvite.
        AutoRenewInvite::SWITCH => '🔁 دعوت به تمدید خودکار پس از تمدید',
    ];

    /** Admin-facing operational alerts. */
    public const NOTIFY_ADMIN = [
        // Who bought and who joined, to the admins — they sit with the other alerts, not on the delivery screen.
        'notify_admin_sales' => '💰 اعلان فروش به ادمین',
        'join_notify' => '👤 اعلان ورود کاربر',
        'notify_low_stock' => '📉 هشدار اتمام موجودی پلن',
        'notify_capacity' => '📦 هشدار نزدیک‌شدن به ظرفیت پنل',
        'notify_reseller_credit' => '💳 هشدار اعتبار نماینده',
        'notify_reseller_stats' => '🤝 آمار نمایندگان در گزارش روزانه',
        'notify_sales_alert' => '📈 هشدار افت فروش / بازگشت وجه',
        'notify_panel_fail' => '🚨 هشدار خطای تحویل سرویس',
        'notify_ticket_sla' => '⏰ هشدار تیکت بی‌پاسخ',
        // A customer leaving a required channel, with a ready «come back» message (ChannelLeaveScreen).
        'notify_channel_leave' => '🚪 خروج از کانال اجباری',
        // A service the bot deleted while the panel kept it — PanelLeftovers. ON by default: it is a
        // user still on the seller's panel that nobody else will ever mention.
        'notify_panel_leftovers' => '🧹 هشدار سرویس مانده روی پنل',
        // An online payment provider our server cannot reach — hidden from customers until it is back
        // (GatewayHealth). ON by default: a shop silently losing a rail is the thing to hear about.
        'notify_gateway_down' => '🔌 هشدار قطعی درگاه پرداخت',
        // A referral link that behaves like a farm — ReferralAlerts. ON by default: alert-only, and
        // silent for a shop whose referrals look like people.
        ReferralAlerts::SWITCH => '🚨 هشدار دعوت مشکوک',
    ];

    /**
     * The scheduled jobs a shop can switch off, and what each one does.
     *
     * Here rather than on the settings screen, for the two reasons the notification maps are here.
     *
     * The screen drew these buttons BY HAND — `"{$mark} {$label}"` with a hand-built callback — so
     * neither half of the switch registry applied to them, and both halves were wrong at once.
     * Some had a button and no entry in toggleable(), which is a control that redraws
     * unchanged and stores nothing; and every row was drawn with a hard-coded default of ON, while
     * `cron_autorelocate` ships OFF. A shop that had never touched it was shown «🟢 انتقال خودکار»
     * for a feature CheckPanelHealthJob was not running — and tapping the green button to turn it
     * «off» switched it on.
     *
     * Folded into toggleable() below, exactly like the alerts, so a cron cannot be added with a
     * button and no way to turn it off.
     *
     * @var array<string,array{0:string,1:string}> key => [label, what it does]
     */
    public const CRONS = [
        'cron_expiry' => ['⏰ یادآوری انقضا', 'اطلاع به کاربر ۳ و ۱ روز مانده به پایان'],
        'cron_monitor' => ['📡 مانیتورینگ پنل', 'بررسی هر ۵ دقیقه؛ اطلاع هنگام قطعی پنل'],
        'cron_cleanup' => ['🧹 پاکسازی تست', 'حذف اکانت‌های تست منقضی از پنل و ربات'],
        'cron_purge' => ['🗑 حذف منقضی‌ها', 'حذف سرویس‌هایی که بیش از ۱۴ روز از انقضایشان گذشته'],
        'cron_traffic' => ['📊 اعلان حجم', 'هشدار ۸۰٪/۹۵٪/۱۰۰٪ و کمتر از ۱ گیگ'],
        'cron_meter' => ['💳 صورتحساب مصرفی', 'کسر خودکار از کیف پول برای پلن‌های مصرف‌محور'],
        'cron_inactive' => ['🔌 اعلان عدم اتصال', 'اطلاع به کاربرانی که هنوز متصل نشده‌اند'],
        'cron_autorelocate' => ['🔄 انتقال خودکار', 'انتقال سرویس‌ها از پنل قطع‌شده به پنل سالم'],
    ];

    /**
     * `cron_purge`'s line with the shop's own window in it. The static text above names the
     * default; a shop that picked another number must not be told fourteen.
     */
    public static function purgeDescription(int $days): string
    {
        return 'حذف سرویس‌هایی که بیش از '.Num::persian((string) $days).' روز از انقضایشان گذشته';
    }

    /**
     * Every switch `admin:toggle:{key}` will actually flip.
     *
     * An allow-list rather than «anything in the switches column», because the callback is an
     * arbitrary key from a button somebody could craft, and it writes to the tenant. But its real
     * job is the other direction: a key MISSING here renders as a live-looking button that does
     * nothing and drops the admin on the settings page — a control that appeared to work and silently
     * did not.
     *
     * The notification keys are folded in from the two maps above rather than restated, so a new
     * alert cannot be added with a button and no way to turn it off.
     *
     * @return list<string>
     */
    public static function toggleable(): array
    {
        return [
            'bot', 'sales', 'renew', 'trial',
            'payment_card', 'payment_gateway', 'payment_customgw', 'payment_crypto', 'payment_nowpay', 'payment_plisio', 'payment_hooshpay', 'payment_tonpays', 'payment_variza', 'payment_cubepay', 'payment_iranpay', 'payment_abangateway', 'payment_cubecrypto', 'payment_offlinecrypto', 'payment_wallet', 'payment_stars',
            MiniApp::PAY_IN_BOT,
            // «تأیید با اثر انگشت در مینی‌اپ» on «⚙️ قوانین پرداخت».
            MiniAppBiometric::SWITCH,
            // «⏱ تأیید خودکار رسید با تأخیر» on its own screen.
            AutoReceiptApproval::SWITCH,
            'custom_service', 'require_phone', 'iranian_only', 'antispam', 'service_name', 'invite_only',
            // The two halves of «پشتیبانی». Tickets default ON — every shop has them today. The
            // direct contact defaults OFF: `branding['support']` has been collected by the setup
            // checklist for months without ever being shown, and publishing an id a seller entered
            // for their own reference is not a change to make on their behalf.
            'support_tickets', 'support_direct',
            'import_config',
            InvoiceScreen::OTHER_PLAN_SWITCH,
            // «🎯 مبلغ دقیق» on the card screen, which keeps its own button (`admin:cardexact`); here
            // so «🎛 مدیریت قابلیت‌ها» can flip it through the same applyToggle as every other switch.
            'card_exact_amount',
            // «🛡 محافظت از پیام شماره کارت» on the card screen (`admin:cardprotect`).
            'card_protect',
            // «🔢 اعداد لاتین» on «🧰 امکانات و تحویل».
            LatinDigits::SWITCH,
            // «درخواست بازگشت وجه توسط مشتری» — «دکمه نمایش داده میشه ها، فعال نمیشه». Shipped with a
            // button on its own screen and no entry here, so the whole feature could never be turned
            // on by anybody. SwitchIntegrityTest exists to make that impossible and did not catch it:
            // its scanner read only a LITERAL key, and this button is drawn from
            // `RefundRequests::SWITCH`. The scanner resolves constants now.
            'refund_request',
            // «تغییر لوکیشن» itself, on «قیمت‌های پایه» beside its fee and its cap. Defaults ON — the
            // feature has always been on, and the way it used to leak (a cheap plan walking onto a
            // premium node for the flat fee) is closed by LocationChange's mode rather than by taking
            // the button away from every shop. The switch is for the seller who wants it off outside
            // «مواقع خاص», which is how it was asked for.
            LocationChange::SWITCH,
            // «🔗 همهٔ لینک‌های ساب» on the customer's service card, on «🧰 امکانات و تحویل» beside the
            // delivery mode. Defaults ON: it only lists what the subscription link already carries.
            SubscriptionLinks::SWITCH,
            // «📚 دکمهٔ کانال آموزش» on its own screen (TutorialButtonScreen), under «🧰 امکانات و تحویل».
            TutorialButton::SWITCH,
            // «🔗 اشتراک از طریق ربات» on «🧰 امکانات و تحویل». Defaults OFF.
            BotSubscription::SWITCH,
            // «🛒 نمایش در «خرید سرویس»» on the «🛍 سرویس‌های آماده» menu button's own screen. Defaults
            // ON — the shelf has always been there — and only takes effect while the shortcut shows.
            MainMenuLayout::STORE_IN_BUY,
            // «سرویس‌های من» two buttons to a row, on «📐 چیدمان منو». Defaults ON.
            MyServicesScreen::TWO_PER_ROW,
            // How limited stock reads to customers, on «🛍 سرویس‌های آماده». Both default ON, which is
            // how they have always behaved; a seller turns them off (PlanStock).
            PlanStock::SCARCITY_SWITCH,
            PlanStock::SOLDOUT_SWITCH,
            // «رد شدن خودکار گزینهٔ تکی در خرید», on the panels list. Defaults ON (BuyScreen::AUTO_SKIP_SWITCH).
            BuyScreen::AUTO_SKIP_SWITCH,
            // «⏸ غیرفعال» inside the customer's «⚙️ مدیریت سرویس» (ServiceScreen). Defaults ON; a service the
            // customer already paused keeps its «▶️ فعال‌سازی» whatever this says.
            ServiceScreen::PAUSE_SWITCH,
            // «📡 وضعیت سرویس‌ها» on the customer's support screen. Defaults ON.
            'service_status',
            // «🧩 پرداخت ترکیبی» on «⚙️ قوانین پرداخت». Defaults ON, as it has always behaved.
            PaymentKeyboard::HYBRID_SWITCH,

            // «🎟 ورود کد تخفیف» on «🎟 مدیریت کدهای تخفیف». Defaults ON: codes have always worked, and a
            // shop that runs only automatic discounts turns the entry off for every customer at once.
            DiscountCode::ENTRY_SWITCH,
            // «💸 بازپرداخت خودکار هنگام پر بودن ظرفیت» on «🎛 مدیریت قابلیت‌ها». Defaults OFF.
            ProvisionAccountJob::CAPACITY_REFUND_SWITCH,

            ...array_keys(self::CRONS),
            ...array_keys(self::NOTIFY_USER),
            ...array_keys(self::NOTIFY_ADMIN),
        ];
    }
}
