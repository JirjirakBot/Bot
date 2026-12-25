<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\Guards;
use App\Jobs\CheckPanelHealthJob;
use App\Jobs\DeletePanelJob;
use App\Jobs\RefreshPanelAdminLimitsJob;
use App\Jobs\RegisterWgPanelWebhookJob;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\ResellerLevel;
use App\Panels\Ovira\OviraErrors;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Services\PanelNodeSyncService;
use App\Services\PanelServiceSync;
use App\Services\PanelTeardown;
use App\Services\WgPanelWebhooks;
use App\Support\AdminNav;
use App\Support\ClientGroup;
use App\Support\ConnectAddress;
use App\Support\CustomServiceName;
use App\Support\DeviceMode;
use App\Support\InboundMode;
use App\Support\Jalali;
use App\Support\NextPlanRenewal;
use App\Support\Num;
use App\Support\PanelAdminLimits;
use App\Support\PanelConnect;
use App\Support\PanelDisplay;
use App\Support\PanelFirstPurchase;
use App\Support\PanelLeftovers;
use App\Support\PanelNewCustomers;
use App\Support\PanelOrder;
use App\Support\PanelQuota;
use App\Support\PanelUrlValidator;
use App\Support\PremiumEmoji;
use App\Support\ProxyUrlValidator;
use App\Support\RenewMode;
use App\Support\ResellerTrust;
use App\Support\Switches;
use App\Support\TrialPolicy;
use App\Support\Ui;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A seller's panels: the servers everything is provisioned onto.
 *
 * The riskiest screen in the admin, which is why 30 tests were written against the trait before any of
 * this moved. `accounts.panel_id` cascades, so delete() removes the bot's record of every live service
 * on a panel while the customers keep working clients on the seller's box — nothing can then renew, top
 * up, migrate or refund them. That guard, and the «disable first» step that unlocks it, are the two
 * behaviours worth reading this class for.
 *
 * Nodes (the Location rows a panel exposes) are NodeScreen. They were one 1 495-line trait, and the two
 * still call each other — a panel's detail screen offers its node list, and deleting the last node
 * lands back on the panel — but they are separate models with separate lifecycles, and the trait's own
 * naming had already drifted into two vocabularies for it.
 */
class PanelScreen extends BotScreen
{
    /** What reaching the panel depends on: changing one of these is checked against the panel at once. */
    private const CONNECTION_FIELDS = ['url', 'token', 'user', 'pass'];

    private const HIDDIFY_LINK_WRONG = "❌ این لینک ادمین هیدیفای نیست.\n\n"
        ."لینک باید مسیر مخفی و شناسهٔ ادمین را داشته باشد، مثل:\n"
        ."<code>https://panel.example.com/PROXY_PATH/ADMIN_UUID/admin/</code>\n\n"
        .'دوباره بفرستید:';

    private const STALE_STEP = 'این مرحله دیگر معتبر نیست؛ از آخرین پیام ادامه بدهید یا از «➕ افزودن پنل» دوباره شروع کنید.';

    /** How recent a stored health reading has to be for «تست اتصال» to answer from it. */
    private const HEALTH_FRESH_MINUTES = 6;

    /**
     * The fleet at a glance: health, how many locations, how many plans sell there.
     *
     * The row used to be «{type} · {name}» and a dot that only echoed the admin's own enable switch,
     * so the two questions this screen exists to answer — is anything down, and is anything not
     * actually selling — both required opening every panel in turn. A panel with locations but no
     * plan attached is the quiet failure worth surfacing here: it looks completely healthy and earns
     * nothing.
     */
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        // In the order customers see them (PanelOrder), so this list IS the arrangement: a seller
        // who moves a server with «↕️ ترتیب نمایش» sees the result here, not only in the shop.
        $panels = $context->tenant->panels()->withCount('locations')->orderBy('sort_order')->orderBy('id')->get();

        // Two aggregate queries for the whole list, not two per row — a ten-panel fleet was
        // otherwise twenty counts on a screen an admin opens constantly.
        $planCounts = $panels->isEmpty() ? collect() : DB::table('plan_location')
            ->join('locations', 'locations.id', '=', 'plan_location.location_id')
            ->whereIn('locations.panel_id', $panels->pluck('id'))
            ->selectRaw('locations.panel_id as panel_id, COUNT(DISTINCT plan_location.plan_id) as aggregate')
            ->groupBy('locations.panel_id')
            ->pluck('aggregate', 'panel_id');

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('➕ افزودن پنل', callback_data: 'panelnew'));
        $down = 0;
        $idle = 0;

        foreach ($panels as $p) {
            $dot = $this->healthDot($p);
            $plans = (int) ($planCounts[$p->id] ?? 0);
            $locs = (int) $p->locations_count;
            $down += $dot === '🔴' ? 1 : 0;

            // Why it earns nothing, in the order the admin has to fix it.
            //
            // A spent sale quota goes FIRST: `withinSaleQuota()` drops the panel out of the buy menu
            // entirely, so it is the most complete way a healthy server can stop selling, and it was
            // the one this list could not say. The detail card has shown «⛔️» beside the quota since
            // the quota existed; the list showed 🟢 and two counts that were both fine, which is the
            // same shape as a 🟢 on an expired discount code — every visible field correct, and the
            // server selling nothing.
            $note = match (true) {
                $locs === 0 => ' ⚠️ بدون لوکیشن',
                $plans === 0 => ' ⚠️ بدون پلن',
                PanelQuota::exhausted($p) => ' ⛔️ سهمیه تمام شد',
                default => '',
            };
            // Counted only when the panel is otherwise fine, so the two summary numbers are separate
            // problems to go and fix rather than the same panel tallied twice.
            $idle += ($note !== '' && $dot !== '🔴') ? 1 : 0;

            $kb->addRow(new InlineKeyboardButton(
                "{$dot} ".Ui::clip($p->name, 24)." · {$locs} لوکیشن · {$plans} پلن{$note}",
                callback_data: "apanel:{$p->id}",
            ));
        }
        // One option, no question: a menu of one server / one category is skipped in the buy flow.
        $kb->addRow(Switches::button($context->tenant, BuyScreen::AUTO_SKIP_SWITCH, 'رد شدن خودکار گزینهٔ تکی در خرید'));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $summary = $panels->isEmpty()
            ? 'هنوز پنلی اضافه نکرده‌اید. برای شروع «➕ افزودن پنل» را بزنید.'
            : $panels->count().' پنل'
                .($down > 0 ? " · 🔴 {$down} خارج از دسترس" : '')
                .($idle > 0 ? " · ⚠️ {$idle} آمادهٔ فروش نیست" : '')
                ."\n🟢 سالم · 🔴 قطع یا غیرفعال · 🟡 وضعیت نامشخص (هنوز بررسی نشده) · ⛔️ سهمیه تمام"
                .($panels->count() > 1 ? "\n↕️ ترتیب این فهرست همان ترتیب نمایش به مشتری است؛ از داخل هر پنل تغییرش دهید." : '')
                ."\n⏭ «رد شدن خودکار گزینهٔ تکی»: وقتی در خرید فقط یک سرور یا یک دسته باشد، مشتری مستقیم به مرحلهٔ بعد می‌رود.";

        $context->bot->editMessageText(text: "🖥 پنل‌ها\n━━━━━━━━━━━━━━\n{$summary}", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * 🟢 / 🔴 / 🟡 for a panel row.
     *
     * Three states, not two: a panel the admin switched off and a panel that stopped answering both
     * used to show the same red, and a panel nobody has probed yet showed green. The monitor writes
     * its reading onto the panel every five minutes, so a stale one is «unknown», not «fine» —
     * claiming health we have not observed is how an outage stays invisible on this screen.
     */
    private function healthDot(Panel $panel): string
    {
        if ($panel->status !== 'active') {
            return '🔴';
        }
        $health = is_array($panel->health) ? $panel->health : [];
        $fresh = $panel->last_health_at
            && $panel->last_health_at->gt(now()->subMinutes(self::HEALTH_FRESH_MINUTES))
            && $health !== [];

        if (! $fresh) {
            return '🟡';
        }

        return ($health['reachable'] ?? false) ? '🟢' : '🔴';
    }

    /**
     * Per-panel-type setup guidance for the add-panel wizard.
     *
     * Each panel authenticates differently and hides its credential somewhere different, so a
     * bare «send the URL» prompt left the seller guessing. The 3x-ui random web base path is
     * called out loudest on purpose: it is by far the most common reason a freshly added panel
     * cannot connect, and the failure message it produces ("توکن را بررسی کنید") points at the
     * wrong thing.
     *
     * @return array{url: string, credential: string}
     */
    private function setupHints(string $type): array
    {
        return match ($type) {
            'marzban' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:8000\nhttp://198.51.100.10:8000\n\n"
                    ."🔸 آدرس را همان‌طور که در مرورگر باز می‌کنید کپی کنید؛ /dashboard و «/» آخر را خودمان کنار می‌گذاریم — چیزی را دستی از وسط آدرس حذف نکنید.\n"
                    .'🔸 پورت پیش‌فرض مرزبان ۸۰۰۰ است.',
                'credential' => "📍 همان نام کاربری‌ای که با آن وارد داشبورد مرزبان می‌شوید.\n\n"
                    ."اگر هنوز ادمین نساخته‌اید، روی سرور اجرا کنید:\n"
                    ."<code>marzban cli admin create --sudo</code>\n\n"
                    .'📝 نمونه: admin',
            ],
            'alireza' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:54321\nhttp://198.51.100.10:54321/aBcD1234\n\n"
                    .'⚠️ اگر برای پنل «مسیر پایه» (web base path) تعیین کرده‌اید، حتماً آن را هم در انتهای آدرس بیاورید '
                    ."— مثل /aBcD1234؛ رایج‌ترین دلیل وصل‌نشدن پنل همین است.\n"
                    .'🔸 بدون /xui و بدون «/» در انتها.',
                'credential' => "📍 همان نام کاربری‌ای که با آن وارد پنل می‌شوید (پیش‌فرض نصب: admin).\n\n"
                    .'ℹ️ این پنل «توکن API» ندارد؛ ربات با همان نام کاربری و رمز ورود می‌کند، پس اگر رمز را در پنل '
                    ."عوض کنید باید اینجا هم به‌روزرسانی شود.\n\n"
                    .'📝 نمونه: admin',
            ],
            's-ui' => [
                'url' => "📝 نمونه:\nhttp://198.51.100.10:2095\nhttps://panel.example.com:2095\n\n"
                    ."🔸 فقط آدرس پایه — بدون /app و بدون «/» در انتها.\n"
                    .'🔸 پورت پیش‌فرض پنل ۲۰۹۵ است (سرویس اشتراک روی ۲۰۹۶ جداگانه گوش می‌دهد).',
                'credential' => "📍 همان نام کاربری‌ای که با آن وارد پنل S-UI می‌شوید (پیش‌فرض نصب: admin).\n\n"
                    .'ℹ️ این پنل «توکن API» ندارد؛ ربات با نام کاربری و رمز وارد می‌شود، پس اگر رمز را عوض کنید '
                    ."باید اینجا هم به‌روزرسانی شود.\n\n"
                    ."⚠️ برای فروش، دست‌کم یک Inbound در پنل بسازید؛ هر Inbound یک «لوکیشن» در ربات است.\n\n"
                    .'📝 نمونه: admin',
            ],
            'marzneshin' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:8000\nhttp://198.51.100.10:8000\n\n"
                    ."🔸 آدرس را همان‌طور که در مرورگر باز می‌کنید کپی کنید؛ /dashboard و «/» آخر را خودمان کنار می‌گذاریم — چیزی را دستی از وسط آدرس حذف نکنید.\n"
                    .'🔸 پورت پیش‌فرض ۸۰۰۰ است.',
                'credential' => "📍 نام کاربری مدیر (sudo) که با آن وارد داشبورد می‌شوید.\n\n"
                    ."ℹ️ اگر هنوز مدیری نساخته‌اید، روی سرور اجرا کنید:\n"
                    ."<code>marzneshin cli admin create --sudo</code>\n\n"
                    .'⚠️ این پنل برای فروش به دست‌کم یک «Service» نیاز دارد (مجموعه‌ای از Inbound‌ها) '
                    ."و هر Service یک «لوکیشن» در ربات است. بدون Node سالم، Inbound و در نتیجه Service وجود ندارد.\n\n"
                    .'📝 نمونه: admin',
            ],
            'vpn-ui' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:2083/aX9k2m\nhttp://198.51.100.10:2083/aX9k2m\n\n"
                    .'⚠️ اسکریپت نصب vpn-ui یک «مسیر پایه» (base path) تصادفی می‌سازد و آن را حتماً باید در انتهای '
                    ."آدرس بیاورید — مثل /aX9k2m؛ رایج‌ترین دلیل وصل‌نشدن این پنل همین است.\n"
                    ."🔸 پورت پیش‌فرض ۲۰۸۳ است (سرویس اشتراک روی پورت خودش جداگانه گوش می‌دهد).\n"
                    .'🔸 بدون /panel و بدون «/» در انتها.',
                'credential' => "📍 همان نام کاربری‌ای که با آن وارد پنل vpn-ui می‌شوید.\n\n"
                    .'ℹ️ این پنل «توکن API» ندارد؛ ربات با نام کاربری و رمز وارد می‌شود، پس اگر رمز را در پنل '
                    ."عوض کنید باید اینجا هم به‌روزرسانی شود.\n\n"
                    .'⚠️ اگر روی این ادمین «ورود دو مرحله‌ای» (2FA) روشن باشد ربات نمی‌تواند وارد شود — '
                    ."برای ادمینی که ربات استفاده می‌کند آن را خاموش کنید یا یک ادمین جدا بسازید.\n\n"
                    .'⚠️ برای فروش دست‌کم یک Inbound در پنل بسازید؛ هر Inbound یک «لوکیشن» در ربات است — '
                    .'از vless و vmess تا L2TP و WireGuard و OpenVPN، همه به یک شکل فروخته می‌شوند. '
                    ."یک سرویس می‌تواند هم‌زمان روی چند پروتکل باشد.\n\n"
                    .'📝 نمونه: admin',
            ],
            'rebecca' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:8000\nhttp://198.51.100.10:8000\n\n"
                    .'🔸 آدرس را همان‌طور که در مرورگر باز می‌کنید کپی کنید؛ /dashboard و «/» آخر را خودمان کنار می‌گذاریم — چیزی را دستی از وسط آدرس حذف نکنید.',
                'credential' => "📍 نام کاربری مدیری که با آن وارد داشبورد ربکا می‌شوید.\n\n"
                    ."ℹ️ اگر هنوز مدیری نساخته‌اید، روی سرور اجرا کنید:\n"
                    ."<code>rebecca cli admin create --sudo</code>\n\n"
                    .'⚠️ این پنل برای فروش به دست‌کم یک «Service» نیاز دارد و هر Service یک «لوکیشن» در ربات است؛ '
                    ."سرویسی که Host فعال نداشته باشد نمایش داده نمی‌شود.\n\n"
                    .'📝 نمونه: admin',
            ],
            'hiddify' => [
                'url' => "📝 لینک ادمین پنل هیدیفای را کامل بفرستید — همان لینکی که با آن وارد پنل مدیریت می‌شوید:\n"
                    ."<code>https://panel.example.com/PROXY_PATH/ADMIN_UUID/admin/</code>\n\n"
                    ."🔸 هر سه چیزِ لازم در همین یک لینک هست (آدرس، مسیر مخفی، کلید API)، پس مرحلهٔ جداگانه‌ای برای توکن نداریم.\n"
                    ."🔸 لینک ادمین را از پنل: «تنظیمات ← ادمین‌ها» یا از پیام نصب بردارید.\n\n"
                    .'⚠️ هیدیفای مدت سرویس را «روزشمار» نگه می‌دارد، پس پلن‌های ساعتی (تست چندساعته) روی این پنل حداقل یک روز حساب می‌شوند.',
                'credential' => '📍 کلید API همان UUID ادمین است و از لینک ادمین خوانده می‌شود؛ چیزی برای وارد کردن نمانده.',
            ],
            'pasarguard' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:8000\nhttp://198.51.100.10:8800\n\n"
                    ."🔸 آدرس را همان‌طور که در مرورگر باز می‌کنید کپی کنید؛ /dashboard و «/» آخر را خودمان کنار می‌گذاریم — چیزی را دستی از وسط آدرس حذف نکنید.\n"
                    .'🔸 پورت پیش‌فرض ۸۰۰۰ است؛ در نصب داکری معمولاً ۸۸۰۰.',
                'credential' => "📍 همان نام کاربری حساب مالک (owner) که با آن وارد داشبورد می‌شوید.\n\n"
                    ."اگر هنوز حسابی نساخته‌اید، روی سرور اجرا کنید:\n"
                    ."<code>pasarguard cli generate-temp-key</code>\n"
                    ."سپس با کلیدی که می‌دهد، در صفحهٔ ورود داشبورد حساب مالک را بسازید.\n\n"
                    .'🔐 WireGuard: یک هستهٔ WireGuard در پنل بسازید، در یک گروه بگذارید و برایش Host تعریف کنید. '
                    ."آن گروه در ربات لوکیشنی با برچسب WIREGUARD می‌شود و ربات فایل ‎.conf‎ را به مشتری می‌دهد.\n\n"
                    .'📝 نمونه: admin',
                'token' => "📍 مسیر ساخت کلید در پنل:\n"
                    ."۱) وارد داشبورد PasarGuard شوید\n"
                    ."۲) Settings ← API Tokens\n"
                    ."۳) یک توکن از نوع SERVICE بسازید و کپی کنید\n\n"
                    ."ℹ️ کلید سرویس با عوض‌شدن رمز عبور ادمین از کار نمی‌افتد، پس برای اتصال دائمی ربات بهتر از نام کاربری و رمز است.\n\n"
                    .'⚠️ کلید باید دسترسی کامل داشته باشد؛ با یک کلید محدود، ساخت سرویس کار می‌کند ولی خواندن گروه‌ها و مصرف رد می‌شود.',
            ],
            'wgdashboard' => [
                'url' => "📝 نمونه:\nhttp://198.51.100.10:10086\nhttps://wg.example.com\n\n"
                    ."🔸 همان آدرسی که داشبورد را با آن باز می‌کنید؛ پورت پیش‌فرض ۱۰۰۸۶ است.\n"
                    .'🔸 اگر داشبورد را زیر یک مسیر (APP_PREFIX) گذاشته‌اید، آن مسیر را هم بیاورید؛ «/#/…» آخر آدرس را خودمان کنار می‌گذاریم.',
                'credential' => "📍 مسیر ساخت کلید API در داشبورد:\n"
                    ."۱) وارد WGDashboard شوید\n"
                    ."۲) Settings ← بخش «API Keys» را روشن کنید\n"
                    ."۳) یک کلید بسازید (بدون تاریخ انقضا) و کپی کنید\n\n"
                    .'ℹ️ هر «Configuration» (مثل wg0) یک لوکیشن در ربات می‌شود؛ کانفیگ‌های AmneziaWG هم پشتیبانی می‌شوند. '
                    ."مشتری فایل ‎.conf‎ می‌گیرد که مستقیم در اپ WireGuard یا AmneziaVPN وارد می‌شود.\n\n"
                    .'⚠️ این داشبورد انقضا و حجم را با «Schedule Job» اعمال می‌کند؛ ربات آن‌ها را خودش برای هر سرویس می‌سازد، '
                    .'فقط ساعت سرور داشبورد را درست نگه دارید.',
            ],
            // «WGPanel جیرجیرک»: WireGuard only, and every request signed with an API key's id + secret.
            'wgpanel' => [
                'url' => "📝 نمونه:\nhttps://wg.example.com\n\n"
                    .'🔸 همان آدرسی که پنل را با آن باز می‌کنید، بدون مسیر صفحه‌ها (/accounts و …).',
                'credential' => "📍 ربات با یک «کلید API» به پنل وصل می‌شود، نه با رمز ادمین. با حساب خودتان در پنل (ادمین یا نماینده):\n"
                    ."۱) بخش API Keys ← کلید جدید\n"
                    ."۲) هر پنج دسترسی: read، create، update، suspend، delete (و برای اعلان لحظه‌ای هشدار حجم و انقضا، دسترسی «webhooks» هم)\n"
                    ."۳) «Key ID» و «Secret» را کپی کنید — Secret فقط همین یک بار نشان داده می‌شود\n\n"
                    .'ℹ️ هر سرویس روی همهٔ نودهای پنل ساخته می‌شود و پنل بهترین نود را خودش انتخاب می‌کند؛ '
                    ."مشتری فایل ‎.conf‎ و QR آن را می‌گیرد که مستقیم در اپ WireGuard وارد می‌شود.\n\n"
                    .'📝 نمونه Key ID: wgk_…',
            ],
            // «نکسورا» (NX Panel): bearer API token, every route under the panel's secret base path.
            'nexora' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com:28431/secret-path\n\n"
                    .'🔸 آدرس را همان‌طور که پنل را باز می‌کنید بفرستید و مسیر مخفی (base path) پنل را هم در انتها بیاورید؛ '
                    ."بدون «/» آخر و بدون /api.\n"
                    .'🔸 مسیر و پورت در پیام نصب یا در تنظیمات ← آدرس‌ها (Addresses) پنل هست.',
                'credential' => "📍 مسیر ساخت توکن در پنل:\n"
                    ."۱) وارد پنل نکسورا شوید\n"
                    ."۲) بخش «API tokens» ← توکن جدید\n"
                    .'۳) دسترسی خواندن/نوشتن «users» و خواندن «templates» را بدهید (یا توکن بدون محدودیت دسترسی)؛ '
                    ."خواندن «stats» اختیاری است و فقط نسخهٔ پنل را در وضعیت نشان می‌دهد\n"
                    ."۴) توکن را کپی کنید — فقط همین یک بار نشان داده می‌شود\n\n"
                    ."ℹ️ هر «Template» پنل یک لوکیشن در ربات می‌شود؛ قالبی که اینباند ندارد نمایش داده نمی‌شود.\n"
                    .'🔸 اگر توکن به یک نمایندهٔ (reseller) پنل وصل باشد، فقط کاربران همان نماینده دیده و ساخته می‌شوند.',
            ],
            // «رم‌ناوه» (Remnawave): bearer API token, locations are internal squads.
            'remnawave' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com\n\n"
                    .'🔸 آدرس را همان‌طور که داشبورد پنل را باز می‌کنید بفرستید؛ بدون «/» آخر و بدون /api.',
                'credential' => "📍 مسیر ساخت توکن در پنل:\n"
                    ."۱) وارد داشبورد Remnawave شوید\n"
                    ."۲) Settings ← API Tokens ← توکن جدید\n"
                    ."۳) دسترسی کاربران (users)، خواندن internal-squads و (اختیاری) system را بدهید\n"
                    ."۴) توکن را کپی کنید — فقط همین یک بار نشان داده می‌شود\n\n"
                    ."ℹ️ توکن ورود ادمین برای API پذیرفته نمی‌شود؛ حتماً «API Token» بسازید.\n"
                    .'🔸 هر «Internal Squad» پنل یک لوکیشن در ربات می‌شود؛ اسکوادی که اینباند ندارد نمایش داده نمی‌شود.',
            ],
            // «MikroTik»: RouterOS v7 REST API + the built-in User Manager; a console user and its password.
            'mikrotik' => [
                'url' => "📝 نمونه:\nhttps://198.51.100.10\nhttps://router.example.com:8729\n\n"
                    ."🔸 آدرس سرویس REST روتر: سرویس www-ssl (یا www از نسخهٔ ۷٫۹) باید روشن باشد؛ بدون «/rest» و بدون «/» آخر.\n"
                    .'🔸 فقط RouterOS نسخهٔ ۷ پشتیبانی می‌شود و بستهٔ user-manager باید نصب باشد.',
                'credential' => "📍 نام کاربری یک کاربر روتر (System ← Users) که به User Manager و REST دسترسی دارد.\n\n"
                    .'ℹ️ پروفایل‌هایی که در User Manager برای پلن‌هایتان ساخته‌اید خودکار به‌عنوان لوکیشن شناسایی می‌شوند؛ '
                    ."هر خرید یک کاربر با رمز تصادفی روی همان پروفایل می‌گیرد. لوکیشن «حجم و زمان اختصاصی» برای هر سرویس پروفایل جدا می‌سازد.\n"
                    ."مشتری «نام کاربری و رمز» می‌گیرد (و آدرس سرور، اگر بعداً از «تنظیمات پیشرفته» بگذارید).\n\n"
                    .'⚠️ روی پروفایل خودتان، حجم و مدت را خود روتر اعمال می‌کند؛ حجم اضافه و ریست مصرف فقط در ربات ثبت می‌شود.',
            ],
            // «IBSng»: the admin web pages, logged in as an admin; a location is a GROUP the seller prepared.
            'ibsng' => [
                'url' => "📝 نمونه:\nhttp://198.51.100.10\nhttps://ibs.example.com\n\n"
                    ."🔸 آدرس سایت IBSng؛ بدون «/IBSng/admin» و بدون «/» آخر.\n"
                    .'🔸 اگر روی پورت دیگری است، پورت را هم بیاورید.',
                'credential' => "📍 نام کاربری یک ادمین IBSng (مثلاً system) که با آن وارد /IBSng/admin می‌شوید.\n\n"
                    .'ℹ️ حجم و مدت هر سرویس را «گروه» تعیین می‌کند: برای هر پلن یک گروه در IBSng بسازید (محدودیت ترافیک و انقضای آن را همان‌جا بگذارید)، '
                    ."سپس نام دقیق گروه را از «➕ لوکیشن» اضافه کنید — IBSng فهرست گروه‌ها را به ربات نمی‌دهد.\n"
                    ."مشتری «نام کاربری و رمز» می‌گیرد.\n\n"
                    ."🌐 آدرس سروری که مشتری به آن وصل می‌شود را بعداً از «تنظیمات پیشرفته» همین پنل بگذارید (اختیاری).\n\n"
                    .'⚠️ تمدید، حجم اضافه، ریست مصرف و قفل‌کردن از ربات روی IBSng ممکن نیست و ارائه نمی‌شود؛ این کارها را داخل خود IBSng انجام دهید.',
            ],
            // «WG-Mate»: an API key header; locations are server ids (or «auto»).
            'wgmate' => [
                'url' => "📝 نمونه:\nhttps://wg.example.com\nhttp://198.51.100.10:8080\n\n"
                    .'🔸 آدرسی که پنل با آن باز می‌شود؛ بدون /api و بدون «/» آخر.',
                'credential' => "📍 کلید API را از بخش تنظیمات/API پنل WG-Mate بسازید و کامل کپی کنید.\n\n"
                    .'ℹ️ لوکیشن «auto» را ربات خودش می‌سازد (پنل سرور را انتخاب می‌کند)؛ برای قفل‌کردن روی یک سرور، '
                    ."از «➕ لوکیشن» شناسهٔ سرور (serverId) را اضافه کنید.\n"
                    .'🔸 مشتری لینک اشتراک پنل و لینک‌های WireGuard/AmneziaWG را می‌گیرد.',
            ],
            // «Ovira» (اویرا): bearer API token (ovk_…); every route under the panel's secret base path + /api;
            // locations are GROUPS (g:<id>) or single INBOUNDS (i:<id>).
            'ovira' => [
                'url' => "📝 نمونه:\nhttps://panel.example.com/ovira-7f3c\nhttps://panel.example.com:8443/ovira-7f3c/api\n\n"
                    ."🔸 آدرس پنل همراه با «مسیر مخفی» (secret path) پنل؛ ساده‌ترینش این است که در Ovira به Settings ← API بروید و مقدار «API base URL» را با دکمهٔ کپی بردارید و همان را بفرستید (پایانش /api باشد یا نباشد، مهم نیست).\n"
                    .'🔸 بدون «/» آخر و بدون نام صفحه‌ها (مثل /clients).',
                'credential' => "📍 مسیر ساخت توکن در پنل:\n"
                    ."۱) وارد Ovira شوید (ترجیحاً با حساب «نماینده/Reseller» مخصوص ربات)\n"
                    ."۲) Settings ← API ← «Create API token»\n"
                    .'۳) «Full access» را خاموش کنید و این دسترسی‌ها را بدهید: clients.view، clients.create، clients.edit، clients.reset، groups.view و inbounds.view. '
                    ."برای حذف سرویس از ربات clients.delete و برای پایش نودها nodes.view را هم اضافه کنید (فقط حساب مدیر nodes.view دارد)\n"
                    ."   اگر توکن را با حساب مدیر (Owner) و با دسترسی سفارشی می‌سازید، «Scope» دسترسی‌ها را روی «All» بگذارید\n"
                    ."۴) «Allowed IPs» را روی آی‌پی عمومی سرور ربات بگذارید؛ یعنی آدرس همان سروری که ربات روی آن نصب شده (در پنل VPS یا با اجرای curl ifconfig.me روی همان سرور پیدا می‌شود). اگر مطمئن نیستید، خالی بگذارید\n"
                    ."   «Expiry» را «Never» یا بلندمدت انتخاب کنید — توکن منقضی‌شده یعنی فروش متوقف\n"
                    ."۵) رمز حساب را وارد و توکن را کپی کنید — فقط همین یک بار نشان داده می‌شود و با ovk_ شروع می‌شود\n\n"
                    .'ℹ️ هر «گروه» (Group) و هر «اینباند» (Inbound) پنل یک لوکیشن در ربات می‌شود؛ گروه‌ها بهترین انتخاب‌اند چون چند اینباند را یکجا می‌دهند. '
                    ."مشتری لینک اشتراک (و QR آن) را می‌گیرد؛ برنامه‌ها و فایل‌های هر پروتکل داخل همان صفحهٔ اشتراک است.\n"
                    .'⚠️ حساب نماینده باید دست‌کم یک گروه یا اینباند مجاز، و حجم و مدت باقی‌مانده داشته باشد؛ وگرنه پنل ساخت و تمدید را رد می‌کند (account_blocked).',
            ],
            default => [ // 3x-ui
                'url' => "📝 نمونه:\nhttps://panel.example.com:2053/aBcD1234\nhttp://198.51.100.10:2053\n\n"
                    .'⚠️ نصب‌کنندهٔ 3x-ui معمولاً یک «مسیر تصادفی» می‌سازد (web base path) — مثل /aBcD1234. '
                    .'اگر پنل شما چنین مسیری دارد، حتماً آن را هم در انتهای آدرس بیاورید؛ '
                    ."رایج‌ترین دلیل وصل‌نشدن پنل همین است.\n"
                    .'🔸 بدون /panel و بدون «/» در انتها.',
                'credential' => "📍 مسیر دریافت توکن در پنل:\n"
                    ."۱) وارد پنل 3x-ui شوید\n"
                    ."۲) تنظیمات ← امنیت (Settings ← Security)\n"
                    ."۳) بخش API Token → یک توکن بسازید و کپی کنید\n\n"
                    .'ℹ️ فقط 3x-ui نسخهٔ ۳.۰.۰ به بالا پشتیبانی می‌شود؛ نسخه‌های قدیمی‌تر اصلاً گزینهٔ API Token ندارند.',
            ],
        };
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'step_trail' => [], 'panel_wizard' => []])]);
        // On the trail, so «◀️ مرحله قبل» from the name step comes back here: a wrong type tapped out of
        // seventeen used to cost leaving the wizard.
        $this->wizard->pushNav($admin, 'panelnew');
        // Derived from PanelType, so an adapter added to the factory is selectable the same day.
        // A hardcoded row of buttons is how `marzneshin` shipped fully implemented and unpickable.
        $kb = new InlineKeyboardMarkup;
        $row = [];
        foreach (PanelType::LABELS as $value => $label) {
            $row[] = new InlineKeyboardButton($label, callback_data: "paneltype:{$value}");
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));
        $context->bot->editMessageText(
            text: "🖥 افزودن پنل جدید\n━━━━━━━━━━━━━━\n"
                ."روی سرورتان کدام پنل نصب است؟\n\n"
                .'بعد از این، فقط آدرس پنل و اطلاعات ورودش را می‌خواهیم. اتصال پیش از ذخیره امتحان می‌شود؛ اگر چیزی اشتباه باشد همان‌جا می‌گوییم کدام بخش.',
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickType(BotContext $context, string $type): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! PanelType::supported($type)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['panel_wizard' => ['type' => $type]])]);
        // 3x-ui uses an API token (4 steps), hiddify pastes one admin link (3), the rest are
        // username+password (5). PanelType owns the count so the three places that draw a progress
        // line cannot disagree about it.
        $total = PanelType::wizardSteps($type);
        $this->ask(
            $context,
            $u->fresh() ?? $u,
            'panelname',
            '🖥 افزودن پنل · '.PanelType::label($type)."\n━━━━━━━━━━━━━━\n"
                ."نام این سرور را بفرستید. مشتری موقع خرید همین نام را می‌بیند.\n\n"
                ."📝 نمونه: آلمان · هلند ویژه\n"
                .'⏭ نام پیشنهادی: «'.$this->suggestedName($context).'»',
            2,
            $total,
            edit: true,
        );
    }

    /** «سرور ۲» — the first such name this shop does not use yet; short, and fit for a customer to read. */
    private function suggestedName(BotContext $context): string
    {
        $taken = $context->tenant->panels()->pluck('name')->map(fn ($n) => trim((string) $n))->all();
        for ($n = count($taken) + 1; in_array($name = 'سرور '.Num::persian((string) $n), $taken, true); $n++);

        return $name;
    }

    /** `panelnamedef` — the suggested name, one tap. */
    public function useSuggestedName(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $admin = $context->user();
        if ($this->wizard->awaiting($admin) !== 'panelname') {
            $context->bot->answerCallbackQuery(text: self::STALE_STEP, show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
        $this->saveName($context, $admin, $this->suggestedName($context));
    }

    public function saveName(BotContext $context, BotUser $admin, string $name): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        if (trim(PremiumEmoji::strip(Ui::clean($name))) === '') {
            $this->reask($context, $admin, 'panelname', '❌ نام خالی است. یک نام کوتاه بفرستید:');

            return;
        }
        // PremiumEmoji::truncate() rather than Ui::label(): the name may now carry a
        // `<tg-emoji …>` tag, and mb_substr counts its ~50 characters of markup instead of the
        // one glyph a reader sees — stopping inside them leaves `<tg-emoji emoji-id="5">🛒</tg-emo`
        // on screen, which Telegram prints verbatim.
        $w = array_merge($admin->meta['panel_wizard'] ?? [], [
            'name' => PremiumEmoji::truncate(Ui::clean($name), 60),
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'panelurl',
            "🖥 افزودن پنل\n━━━━━━━━━━━━━━\n"
                ."آدرس پنل را دقیقاً همان‌طور که در مرورگر باز می‌کنید بفرستید (با http/https و پورت).\n\n"
                .$this->setupHints((string) ($w['type'] ?? '3x-ui'))['url'],
            3,
            PanelType::wizardSteps((string) ($w['type'] ?? '')),
            parseMode: 'HTML',
        );
    }

    public function saveUrl(BotContext $context, BotUser $admin, string $url): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $w = $admin->meta['panel_wizard'] ?? [];
        $type = (string) ($w['type'] ?? '');
        if ($type === 'hiddify') {
            $this->forgetTyped($context);   // its admin link carries the panel's key
        }
        $typed = $url;
        $url = self::withScheme($url);
        if ($error = PanelUrlValidator::validate($url)) {
            $this->wizard->arm($admin, 'panelurl');
            $context->bot->sendMessage(text: "❌ {$error}\n\nآدرس صحیح پنل را دوباره بفرستید:", reply_markup: $this->stepKeyboard($admin));

            return;
        }
        if (empty($w['name'])) {
            $this->incomplete($context);

            return;
        }
        $w['base_url'] = self::tidyBaseUrl($type, $url);
        $w['https_assumed'] = $url !== trim($typed);

        // Hiddify's admin link is the whole credential set — host, secret proxy path and API key in
        // one string — so this step finishes the wizard instead of leading to a token step. Asking
        // for the three parts separately would be asking a seller to take their own URL apart, and
        // the proxy path is the piece they would get wrong.
        if ($type === 'hiddify') {
            $parsed = self::parseHiddifyAdminLink($url);

            if ($parsed === null) {
                $this->wizard->arm($admin, 'panelurl');
                $context->bot->sendMessage(text: self::HIDDIFY_LINK_WRONG, reply_markup: $this->stepKeyboard($admin), parse_mode: 'HTML');

                return;
            }

            $w['base_url'] = $parsed['base_url'];
            $w['meta'] = array_merge((array) ($w['meta'] ?? []), ['proxy_path' => $parsed['proxy_path']]);
            $this->connect($context, $admin, $w, ['token' => $parsed['api_key']]);

            return;
        }

        // The address was all that was wrong: the login typed a minute ago is tried on the new one.
        if (($secret = self::heldSecret($w)) !== []) {
            $this->connect($context, $admin, $w, $secret);

            return;
        }

        if (PanelType::tokenOnly((string) ($w['type'] ?? ''))) {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
            $this->ask(
                $context,
                $admin->fresh() ?? $admin,
                'paneltoken',
                "🖥 افزودن پنل\n━━━━━━━━━━━━━━\n"
                    .match ($w['type']) {
                        'wgdashboard' => 'کلید API داشبورد WGDashboard',
                        'nexora' => 'توکن API پنل نکسورا',
                        'remnawave' => 'توکن API پنل Remnawave',
                        'wgmate' => 'کلید API پنل WG-Mate',
                        'ovira' => 'توکن API پنل Ovira (با ovk_ شروع می‌شود)',
                        default => 'توکن API پنل 3x-ui',
                    }." را بفرستید.\n\n"
                    .$this->setupHints((string) $w['type'])['credential'],
                4,
                4,
                parseMode: 'HTML',
            );
        } elseif (PanelType::tokenOrLogin((string) ($w['type'] ?? ''))) {
            // PasarGuard accepts EITHER, and which one a seller holds is not something the bot can
            // guess — so it asks, once, instead of demanding a username from somebody who only ever
            // issued themselves a service key.
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
            $this->credentialChoice($context, $admin->fresh() ?? $admin);
        } else {
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
            $this->askUsername($context, $admin->fresh() ?? $admin);
        }
    }

    /**
     * «panel.example.com:2053/abc» without its `https://` — which is how a phone's address bar copies it.
     * Only something shaped like a host is completed; «my panel» is still refused as no address at all.
     */
    private static function withScheme(string $url): string
    {
        $url = trim($url);

        return preg_match('~^[a-z0-9][a-z0-9.-]*\.[a-z0-9-]{2,}(:\d{1,5})?([/?#]\S*)?$~i', $url) === 1
            || preg_match('~^\d{1,3}(\.\d{1,3}){3}(:\d{1,5})?([/?#]\S*)?$~', $url) === 1
                ? 'https://'.$url
                : $url;
    }

    private function incomplete(BotContext $context): void
    {
        $context->bot->sendMessage(
            text: "اطلاعات این پنل کامل نیست، پس ذخیره نشد.\n"
                .'از «➕ افزودن پنل» دوباره شروع کنید و مراحل را پشت‌هم کامل کنید.',
            reply_markup: $this->backTo('admin:panels'),
        );
    }

    /**
     * The login kept from an attempt that failed, so correcting the address does not cost retyping it.
     * Encrypted, like the panel's own columns: the wizard bag is plain JSON.
     *
     * @return array{token?:string, username?:string, password?:string}
     */
    private static function heldSecret(array $w): array
    {
        if (! is_string($w['secret'] ?? null)) {
            return [];
        }
        try {
            return (array) json_decode(Crypt::decryptString($w['secret']), true);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Try the wizard's answers with this login. The bag is written BEFORE the attempt, so a failure — or a
     * request that dies in the middle of one — leaves everything typed so far in place.
     *
     * @param  array{token?:string, username?:string, password?:string}  $secret
     */
    private function connect(BotContext $context, BotUser $admin, array $w, #[\SensitiveParameter] array $secret): void
    {
        $w['secret'] = Crypt::encryptString((string) json_encode($secret));
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'panel_wizard' => $w])]);

        $this->createAndDiscover($context, array_filter([
            'type' => $w['type'] ?? null, 'name' => $w['name'] ?? null, 'base_url' => $w['base_url'] ?? null,
            'meta' => $w['meta'] ?? null,
        ]) + $secret);
    }

    /**
     * `panelfix:{what}` — the ways on from a connection that failed: try again, correct one answer, accept
     * a certificate nobody signed, or go through a proxy. Every other answer is kept.
     */
    public function fixConnection(BotContext $context, string $what): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['panel_wizard'] ?? [];
        $secret = is_array($w) ? self::heldSecret($w) : [];
        $type = (string) ($w['type'] ?? '');
        if ($secret === [] || empty($w['name']) || empty($w['base_url'])) {
            $context->bot->answerCallbackQuery(text: self::STALE_STEP, show_alert: true);

            return;
        }

        if ($what === 'url') {
            $this->ask(
                $context, $admin, 'panelurl',
                "🌐 آدرس درست پنل را بفرستید.\n\nآدرسی که امتحان شد:\n<code>".e((string) $w['base_url'])."</code>\n\n"
                    .$this->setupHints($type)['url'],
                edit: true, parseMode: 'HTML',
            );

            return;
        }
        if ($what === 'cred') {
            if (PanelType::tokenOrLogin($type)) {
                $context->bot->answerCallbackQuery();
                $this->credentialChoice($context, $admin);
            } elseif (PanelType::tokenOnly($type)) {
                $this->ask($context, $admin, 'paneltoken', "🔑 توکن درست را بفرستید.\n\n".$this->setupHints($type)['credential'], edit: true, parseMode: 'HTML');
            } else {
                $context->bot->answerCallbackQuery();
                $this->askUsername($context, $admin);
            }

            return;
        }
        if ($what === 'proxy') {
            $this->ask(
                $context, $admin, 'panelproxy',
                "🧦 آدرس پروکسی را بفرستید تا ربات از آن به پنل وصل شود.\n\nنمونه: socks5://user:pass@1.2.3.4:1080\n\n"
                    .'همهٔ درخواست‌های ربات به این پنل از همین پروکسی می‌گذرد؛ بعداً از «⚙️ تنظیمات پیشرفته»ی پنل عوض می‌شود.',
                edit: true,
            );

            return;
        }
        if (! in_array($what, ['retry', 'tls'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->answerCallbackQuery(text: '⏳ در حال امتحان اتصال…');
        if ($what === 'tls') {
            $w['meta'] = array_merge((array) ($w['meta'] ?? []), ['verify_tls' => false]);
        }
        $this->connect($context, $admin, $w, $secret);
    }

    /** TextRouter `panelproxy` — the add wizard's «from a proxy» way on. */
    public function saveWizardProxy(BotContext $context, BotUser $admin, string $proxy): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $this->forgetTyped($context);
        $w = $admin->meta['panel_wizard'] ?? [];
        $secret = self::heldSecret($w);
        if ($secret === []) {
            $this->incomplete($context);

            return;
        }
        if (($error = ProxyUrlValidator::validate($proxy)) !== null) {
            $this->reask($context, $admin, 'panelproxy', "❌ {$error}\nدوباره بفرستید:");

            return;
        }
        $w['meta'] = array_merge((array) ($w['meta'] ?? []), ['proxy' => trim($proxy)]);
        $this->connect($context, $admin, $w, $secret);
    }

    /**
     * «با کدام روش وصل شویم؟» — the one step only the token-or-login panels get.
     *
     * Drawn rather than asked, because the answer is a choice and not a value: there is nothing to
     * type, and arming a step for it would leave an admin staring at a prompt with no question in
     * it. It keeps the cancel control every wizard step has; «back» from the step AFTER this replays
     * the URL question, which lands here again.
     */
    private function credentialChoice(BotContext $context, BotUser $admin): void
    {
        $type = (string) ($admin->meta['panel_wizard']['type'] ?? '');

        $context->bot->sendMessage(
            text: Ui::screen(
                '🔑 روش اتصال به پنل '.PanelType::label($type),
                'با کدام اطلاعات به پنل وصل شویم؟',
                '',
                '🔑 <b>کلید API</b> — اگر در پنل یک توکن سرویس (SERVICE token) ساخته‌اید. پیشنهاد می‌شود: '
                    .'با رمز عبورِ ادمین عوض‌شونده از کار نمی‌افتد.',
                '👤 <b>نام کاربری و رمز</b> — همان چیزی که با آن وارد پنل می‌شوید.',
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('🔑 کلید API', callback_data: 'panelcred:token', style: Ui::PRIMARY))
                ->addRow(new InlineKeyboardButton('👤 نام کاربری و رمز', callback_data: 'panelcred:pass'))
                ->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel')),
            parse_mode: 'HTML',
        );
    }

    /** Take the branch the admin chose on credentialChoice(). */
    public function pickCredential(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $admin = $context->user();
        $w = $admin->meta['panel_wizard'] ?? [];
        if (empty($w['base_url']) || ! PanelType::tokenOrLogin((string) ($w['type'] ?? ''))) {
            $context->bot->answerCallbackQuery(text: 'نشست منقضی شد. دوباره از «➕ افزودن پنل» شروع کنید.', show_alert: true);

            return;
        }

        if ($mode === 'token') {
            $this->ask(
                $context,
                $admin,
                'paneltoken',
                "🖥 افزودن پنل\n━━━━━━━━━━━━━━\n"
                    ."کلید API پنل را بفرستید.\n\n"
                    .$this->setupHints((string) $w['type'])['token'],
                4,
                4,
                edit: true,
                parseMode: 'HTML',
            );

            return;
        }

        $context->bot->answerCallbackQuery();
        $this->askUsername($context, $admin);
    }

    private function askUsername(BotContext $context, BotUser $admin): void
    {
        $w = $admin->meta['panel_wizard'] ?? [];
        $this->ask(
            $context,
            $admin,
            'paneluser',
            "🖥 افزودن پنل\n━━━━━━━━━━━━━━\n"
                .(PanelType::keyPair((string) ($w['type'] ?? '')) ? 'شناسهٔ کلید API (Key ID) را بفرستید.' : 'نام کاربری ادمین پنل را بفرستید.')."\n\n"
                .$this->setupHints((string) ($w['type'] ?? ''))['credential']
                ."\n\n💡 می‌توانید هر دو را در یک پیام بفرستید: ".(PanelType::keyPair((string) ($w['type'] ?? '')) ? 'خط اول Key ID، خط دوم Secret.' : 'خط اول نام کاربری، خط دوم رمز.'),
            4,
            5,
            parseMode: 'HTML',
        );
    }

    /**
     * Pull a Hiddify panel apart into the three things its API needs.
     *
     * `https://panel.example.com/aBcD1234/8e5f…-uuid/admin/` is the link a Hiddify operator already
     * has, and it contains everything: the base URL, the secret proxy path every admin route is
     * mounted under, and the admin UUID that IS the API key. Anything without a uuid segment is
     * refused rather than guessed at — a panel saved with the wrong proxy path answers 404 to every
     * call and looks like a dead host.
     *
     * The uuid is found by shape rather than by position, because installs differ about what sits
     * around it (`/admin/`, `/admin/settings/admin/`, a trailing language segment).
     *
     * @return array{base_url: string, proxy_path: string, api_key: string}|null
     */
    /**
     * The address as the adapters want it: no trailing slash, and — for the panels whose API lives at
     * the root — without the dashboard route a browser's address bar carries (`/dashboard`, `/panel`,
     * `/login`, `/#/…`). The hint used to ask the SELLER to take that off, and one did it by hand,
     * taking the slash with it: `panel.example.ir/panel/` became the host `panel.example.irpanel`. Anything
     * else in the path stays: a 3x-ui web base path IS the API's address, and a custom sub-path is
     * not ours to guess at (absoluteSubUrl() joins it onto subscription links).
     */
    public static function tidyBaseUrl(string $type, string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($type === 'ibsng') {
            // The admin pages live under /IBSng/admin; the address is the site that serves them.
            return rtrim((string) preg_replace('~/IBSng(/.*)?$~i', '', $url), '/');
        }
        if ($type === 'wgmate') {
            return rtrim((string) preg_replace('~/(api|sub)(/.*)?$~i', '', (string) preg_replace('~/?#.*$~', '', $url)), '/');
        }
        if ($type === 'ovira') {
            // «API base URL» on Settings → API ends in /api; the adapter adds it itself. The secret base path in
            // front of it is the address, so only the SPA's own hash route and the /api tail come off.
            return rtrim((string) preg_replace('~/api(/.*)?$~i', '', (string) preg_replace('~/?#.*$~', '', $url)), '/');
        }
        if ($type === 'mikrotik') {
            // The REST API lives at the router's root; the web UI's own routes and /rest never belong to the address.
            return rtrim((string) preg_replace('~/(rest|webfig|winbox)(/[^?#]*)?$~i', '', (string) preg_replace('~/?#.*$~', '', $url)), '/');
        }
        if (! in_array($type, ['pasarguard', 'marzban', 'marzneshin', 'rebecca', 'wgdashboard', 'wgpanel'], true)) {
            return $url;
        }
        if ($type === 'wgpanel') {
            // Its API lives at the root of the host; whatever page of the panel was open comes off.
            $p = parse_url($url);

            return isset($p['scheme'], $p['host']) ? $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '') : $url;
        }
        if ($type === 'wgdashboard') {
            // A Vue app on a hash router: «/#/configuration/wg0» is the page, never the address.
            // Its API lives under the address itself (plus any APP_PREFIX), so nothing else comes off.
            return rtrim((string) preg_replace('~/?#.*$~', '', $url), '/');
        }
        $url = (string) preg_replace('~/?#.*$~', '', $url);   // the SPA's own route, never part of an address

        return rtrim((string) preg_replace('~/(dashboard|panel|admin|login)(/[^?#]*)?$~i', '', $url), '/');
    }

    private static function parseHiddifyAdminLink(string $url): ?array
    {
        $parts = parse_url(trim($url));

        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? '')), fn ($s) => $s !== ''));
        $uuidAt = null;

        foreach ($segments as $i => $segment) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment)) {
                $uuidAt = $i;
                break;
            }
        }

        // The proxy path is what precedes the uuid, and there must be something there: the uuid
        // cannot be the first segment, or there is no path for the API to live under.
        if ($uuidAt === null || $uuidAt < 1) {
            return null;
        }

        $base = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return [
            'base_url' => $base,
            // Everything before the uuid, so an install behind a sub-path keeps it.
            'proxy_path' => implode('/', array_slice($segments, 0, $uuidAt)),
            'api_key' => strtolower($segments[$uuidAt]),
        ];
    }

    public function saveToken(BotContext $context, BotUser $admin, #[\SensitiveParameter] string $token): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $this->forgetTyped($context);
        $w = $admin->meta['panel_wizard'] ?? [];
        if (empty($w['name']) || empty($w['base_url'])) {
            $this->incomplete($context);

            return;
        }
        // The type comes from the WIZARD, not from a literal. This step is no longer 3x-ui's alone —
        // PasarGuard reaches it through the credential picker — and hardcoding it here would file a
        // seller's PasarGuard panel as a 3x-ui one, which then fails every call it makes.
        $type = (string) ($w['type'] ?? '3x-ui');
        $token = trim($token);
        // An Ovira secret always starts with «ovk_» (the panel answers token_invalid for anything else) — a
        // pasted password or a half-copied token is caught here, with the step still armed, not after a probe.
        if ($type === 'ovira' && ! str_starts_with($token, 'ovk_')) {
            $this->wizard->arm($admin, 'paneltoken');
            $context->bot->sendMessage(
                text: "❌ این توکن Ovira نیست؛ توکن API با «ovk_» شروع می‌شود.\n\n"
                    .'توکن را کامل از Settings ← API کپی کنید (فقط هنگام ساخت نشان داده می‌شود) و دوباره بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }
        $this->connect($context, $admin, ['type' => $type] + $w, ['token' => $token]);
    }

    public function saveUsername(BotContext $context, BotUser $admin, string $username): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        // Both on one message, a line each: the way a login is kept in a note, and one step less.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $username) ?: []), fn ($l) => $l !== ''));
        if (count($lines) === 2) {
            $w = array_merge($admin->meta['panel_wizard'] ?? [], ['username' => $lines[0]]);
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
            $this->savePassword($context, $admin->fresh() ?? $admin, $lines[1]);

            return;
        }
        $w = array_merge($admin->meta['panel_wizard'] ?? [], ['username' => $username]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_wizard' => $w])]);
        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'panelpass',
            "🖥 افزودن پنل\n━━━━━━━━━━━━━━\n"
                .(PanelType::keyPair((string) ($w['type'] ?? '')) ? 'Secret همان کلید API را بفرستید.' : 'رمز عبور همان ادمین را بفرستید.')."\n\n"
                .'🔒 پیام شما همان لحظه از گفتگو پاک می‌شود و رمز، رمزنگاری‌شده ذخیره می‌شود.',
            5,
            5,
        );
    }

    public function savePassword(BotContext $context, BotUser $admin, #[\SensitiveParameter] string $password): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $this->forgetTyped($context);
        $w = $admin->meta['panel_wizard'] ?? [];
        if (empty($w['name']) || empty($w['base_url']) || empty($w['username'])) {
            $this->incomplete($context);

            return;
        }
        // x-ui (علیرضا), PasarGuard and Marzban all authenticate with username/password — keep
        // whichever the admin chose.
        $w['type'] = PanelType::needsLogin((string) ($w['type'] ?? '')) ? $w['type'] : 'pasarguard';
        $this->connect($context, $admin, $w, ['username' => $w['username'], 'password' => $password]);
    }

    public function createAndDiscover(BotContext $context, array $data): void
    {
        // ── One address, two admin accounts ──────────────────────────────────────────────────
        //
        // Adding the SAME CONNECTION twice is still refused: node discovery would run on both, every
        // inbound would exist as two Location rows describing one thing, capacity would be counted
        // per row so each half looks half-loaded, and the health monitor would probe and alert on the
        // same server twice. Nothing is gained, and it is tedious to unpick afterwards.
        //
        // But «same address» was standing in for «same connection», and they are not the same
        // question. A seller running two admin accounts on one Marzban — each owning its own
        // customers, which is how capacity gets split between a shop and its reseller — has a second,
        // real panel that happens to live at the same host, and the bot simply refused to hold it.
        // The advice it gave («ویرایش کنید») was wrong for that case too: editing replaces the first
        // account instead of adding the second.
        //
        // So the identity is the address AND the credential. Locations carry `panel_id`, so a second
        // account gets its own set of rows and nothing collides; what it does get is two of
        // everything to look at, and the message after creation says so.
        $sameHost = $context->tenant->panels()->where('base_url', $data['base_url'] ?? '')->get();

        // Compared in PHP, not SQL: `token` is an encrypted cast, so a WHERE on it matches nothing —
        // every save writes fresh ciphertext for the same value.
        $twin = $sameHost->first(fn (Panel $p) => isset($data['token'])
            ? $p->token === $data['token']
            : ($data['username'] ?? null) !== null && $p->username === $data['username']);

        if ($twin) {
            $this->endWizard($context);
            $context->bot->sendMessage(
                text: "⚠️ همین پنل با همین حساب قبلاً ثبت شده است: «{$twin->name}».\n\n"
                    .'ثبت دوبارهٔ یک حساب، لوکیشن‌ها را تکراری می‌کند و چیزی به فروشگاه اضافه نمی‌کند. '
                    ."اگر رمز یا توکن عوض شده، از همان پنل «✏️ ویرایش» را بزنید.\n\n"
                    .'اگر می‌خواهید حساب ادمین «دیگری» از همین پنل را اضافه کنید، نام کاربری متفاوتی بدهید.',
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🖥 مشاهدهٔ همان پنل', callback_data: "apanel:{$twin->id}"))
                    ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:panels')),
            );

            return;
        }

        // Every type is probed before it is saved: what the seller typed IS the credential, and a wrong one
        // saved happily surfaces only as a customer's failed order. Marzban, PasarGuard, Marzneshin, S-UI,
        // Rebecca and VPN-UI used to be saved unprobed, answered «✅ اضافه شد» and failed a minute later.
        $type = (string) ($data['type'] ?? '');
        $probe = new Panel(array_merge(['tenant_id' => $context->tenant->id, 'status' => 'active', 'audience' => 'all'], $data));
        $ok = false;
        $health = null;
        $probeError = null;
        try {
            $health = app(PanelAdapterFactory::class)->make($probe)->health();
            $ok = $health->reachable;
            $probeError = $health->error;
        } catch (Throwable $e) {
            report($e);
            $probeError = $e->getMessage();
        }
        if (! $ok) {
            $this->connectionFailed($context, $type, $probeError, $probe);

            return;
        }

        // With the reading just taken: a panel that has this second answered is not «🟡 هنوز بررسی نشده».
        $panel = Panel::create(array_merge([
            'tenant_id' => $context->tenant->id, 'status' => 'active', 'audience' => 'all',
            'health' => ['reachable' => true, 'version' => $health?->version, 'latencyMs' => $health?->latencyMs, 'error' => null, 'fails' => 0],
            'last_health_at' => now(),
        ], $data));

        // A second account on a host the shop already has is allowed, but it is worth saying out
        // loud: the seller is about to see two of every location and will wonder which is which.
        $sibling = $sameHost->first();
        $note = $sibling
            ? "\n\n⚠️ «{$sibling->name}» هم روی همین آدرس ثبت است. لوکیشن‌های این حساب جداگانه شناسایی می‌شوند، "
                .'پس دو مجموعه لوکیشن خواهید داشت؛ آن‌هایی را که نمی‌فروشید از داخل همین پنل خاموش کنید.'
            : '';

        // The credential probe above has to be synchronous — it decides whether to save the panel at
        // all, and an admin who has just typed a password deserves the verdict rather than a maybe.
        // Discovering the nodes does not: the panel exists either way, and the discovery is several
        // more sequential calls to the same remote. So it reports separately.
        SyncPanelNodesJob::dispatch($panel->id, (int) $context->bot->userId(), justAdded: true);
        $this->endWizard($context);
        // WGPanel can push quota and expiry events instead of waiting for the next poll. Registered here,
        // off the request; the seller hears about it only if something needs them (a key without the
        // `webhooks` permission, an older panel) — the panel works either way.
        if ($panel->type === 'wgpanel') {
            RegisterWgPanelWebhookJob::dispatch($panel->id, (int) $context->bot->userId(), quietWhenOk: true);
        }

        if ($panel->type === 'ibsng') {
            // IBSng cannot list its groups, so the step a seller would otherwise wait for never comes: say what to do.
            $note .= "\n\nℹ️ IBSng فهرست گروه‌هایش را به ربات نمی‌دهد. برای هر پلن، از «لوکیشن‌ها ← ➕ افزودن»، نام دقیق گروه را وارد کنید.";
        }

        $context->bot->sendMessage(
            text: "✅ اتصال برقرار شد و پنل «{$panel->name}» اضافه شد.\n\n⏳ در حال شناسایی لوکیشن‌های آن؛ نتیجه و قدم بعدی را در پیام بعدی می‌فرستیم.".$note,
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$panel->id}"),
            ),
        );
    }

    /** The wizard is over: nothing of it — the encrypted login least of all — outlives the panel it made. */
    private function endWizard(BotContext $context): void
    {
        // Re-read: the step that got here may have written the bag through another copy of this user.
        $admin = $context->user()->refresh();
        if (isset($admin->meta['panel_wizard'])) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        }
    }

    /** What went wrong, and a button for each way on. */
    private function connectionFailed(BotContext $context, string $type, ?string $error, Panel $probe): void
    {
        $w = $context->user()->refresh()->meta['panel_wizard'] ?? [];
        $kind = PanelConnect::kind($error);
        $kb = new InlineKeyboardMarkup;
        if (is_array($w) && self::heldSecret($w) !== []) {
            if ($kind === PanelConnect::CERTIFICATE && ($probe->meta['verify_tls'] ?? true)) {
                $kb->addRow(new InlineKeyboardButton('🔓 وصل شو بدون بررسی گواهی', callback_data: 'panelfix:tls', style: Ui::PRIMARY));
            }
            if ($type === 'hiddify') {
                $kb->addRow(new InlineKeyboardButton('🔗 اصلاح لینک ادمین', callback_data: 'panelfix:url'));
            } else {
                $kb->addRow(
                    new InlineKeyboardButton('🌐 اصلاح آدرس', callback_data: 'panelfix:url'),
                    new InlineKeyboardButton('🔑 اصلاح ورود', callback_data: 'panelfix:cred'),
                );
            }
            $kb->addRow(new InlineKeyboardButton('🔄 دوباره امتحان کن', callback_data: 'panelfix:retry'));
            if (in_array($kind, [PanelConnect::UNREACHABLE, null], true)) {
                $kb->addRow(new InlineKeyboardButton('🧦 اتصال از پروکسی', callback_data: 'panelfix:proxy'));
            }
        }
        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));

        $context->bot->sendMessage(
            text: PanelConnect::failure($type, $error, (bool) ($w['https_assumed'] ?? false)),
            reply_markup: $kb,
        );
    }

    public function askField(BotContext $context, string $field, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! in_array($field, ['name', 'url', 'token', 'user', 'pass', 'pergb', 'perday', 'cgb', 'cday', 'quota', 'sort', 'proxy', 'note', 'group', 'lcmul', 'host'], true) || ! $context->tenant->panels()->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);

            return;
        }
        $target = $context->tenant->panels()->find($id);
        // «آدرس سرور» belongs to username + password services only; a stale button or a hand-made callback on any
        // other panel type must not write it.
        if ($field === 'host' && ($target === null || ! ConnectAddress::applies($target))) {
            $context->bot->answerCallbackQuery(text: 'این پنل آدرس سرور اتصال ندارد.', show_alert: true);

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "pefield:{$field}:{$id}"])]);
        $labels = [
            'name' => "نام جدید پنل را بفرستید. مشتری هم همین نام را می‌بیند.\n\n✏️ الان: ".PremiumEmoji::strip((string) $target?->name),
            'url' => $target?->type === 'hiddify'
                ? "🔗 لینک ادمین تازهٔ هیدیفای را کامل بفرستید (آدرس، مسیر مخفی و کلید همه در همین لینک است):\nhttps://panel.example.com/PROXY_PATH/ADMIN_UUID/admin/"
                : "آدرس جدید پنل را همان‌طور که در مرورگر باز می‌کنید بفرستید (مثال: https://panel.com:2053).\n\n✏️ الان: ".$target?->base_url,
            'token' => "توکن API جدید پنل را بفرستید.\n\n🔒 پیام شما همان لحظه از گفتگو پاک می‌شود.",
            'user' => PanelType::keyPair((string) $target?->type) ? 'شناسهٔ کلید API جدید (Key ID) را بفرستید:' : 'نام کاربری ادمین جدید را بفرستید:',
            'pass' => PanelType::keyPair((string) $target?->type) ? 'Secret کلید API را بفرستید (پس از rotate، Secret جدید):' : 'رمز عبور ادمین جدید را بفرستید:',
            // «-» is how a panel goes back to following the shop, and it has to be said out loud:
            // the column is nullable precisely so that «follow the shop» and «free» stay different
            // answers, and a seller with no way to clear a number can only ever guess at zero.
            'pergb' => "قیمت هر گیگابایت اضافه روی این پنل را بفرستید (تومان).\n\nبرای پیروی از قیمت کلی فروشگاه، «-» بفرستید:",
            'perday' => "قیمت هر روز اضافه روی این پنل را بفرستید (تومان).\n\nبرای پیروی از قیمت کلی فروشگاه، «-» بفرستید:",
            // The CUSTOM BUILD's own price on this server — a different product from the extra
            // volume above, and it outranks the price tiers (PricingService::customPrice).
            'cgb' => '«'.CustomServiceName::of($context->tenant)."» روی این سرور: قیمت هر گیگ را بفرستید (تومان).\n\nبرای پیروی از پله‌های قیمت و قیمت فروشگاه، «-» بفرستید:",
            'cday' => '«'.CustomServiceName::of($context->tenant)."» روی این سرور: قیمت هر روز را بفرستید (تومان).\n\nبرای پیروی از پله‌های قیمت و قیمت فروشگاه، «-» بفرستید:",
            // Gigabytes, and fractional ones are real — a seller with a 500 GB package types 500, a
            // seller testing the feature types 0.5. «-» and «۰» both mean «no ceiling», because a
            // ceiling of zero would be a panel that can never sell anything, which nobody means.
            'quota' => "چه مقدار حجم مجازید روی این سرور بفروشید؟ عدد را به گیگابایت بفرستید (اعشاری مجاز است).\n\n"
                ."با تمام‌شدن این حجم، سرور خودکار از فروشگاه و از تست رایگان پنهان می‌شود؛ سرویس‌های فعلی رویش کار می‌کنند.\n"
                .'برای برداشتن سهمیه (نامحدود)، «-» یا ۰ بفرستید:',
            // A POSITION, not a sort number: «put it second» is how a seller thinks about a list of
            // five servers, and the others close the gap on their own (PanelOrder::moveTo).
            'sort' => $this->sortPrompt($context->tenant->panels()->find($id)),
            'note' => "📝 توضیح پلن‌های این سرور\n\nیک متن کوتاه که مشتری بالای فهرست پلن‌های این سرور می‌بیند — برای چیزی که دربارهٔ همهٔ پلن‌هایش درست است.\nمثال: همهٔ پلن‌ها بدون محدودیت کاربر\n\n"
                .(($current = $target?->shelfNote()) !== null ? '✏️ الان: '.$current."\n\n" : '')
                .'متن را بفرستید (حداکثر '.Num::persian((string) Panel::SHELF_NOTE_MAX).' حرف)؛ برای پاک‌کردن «-» بفرستید:',
            // A factor on the shop's change fee for moves ONTO this server; «-» is back to 1 (no change).
            'lcmul' => "ضریب هزینهٔ «تغییر لوکیشن» برای انتقال به این سرور را بفرستید.\n\nمثال: ۱ = همان هزینهٔ فروشگاه، ۲ = دو برابر، ۰٫۵ = نصف، ۰ = رایگان.\n"
                .'الان: '.Num::persian((string) ($target?->locationChangeMultiplier() ?? 1.0))."\n\nبرای برگشت به ۱، «-» بفرستید:",
            'proxy' => "🌐 آدرس پروکسی این پنل را بفرستید.\n\nنمونه: socks5://user:pass@1.2.3.4:1080\n\n"
                .'همهٔ درخواست‌های ربات به این پنل، و خواندن لینک اشتراکش، از این پروکسی می‌گذرد — برای پنلی که از سرور ربات در دسترس نیست.',
            'host' => "🌐 آدرس سرور اتصال مشتری\n\nهمان آدرسی که مشتری در برنامهٔ VPN خود به‌عنوان «سرور» می‌زند؛ همراه با اطلاعات ورود برایش فرستاده می‌شود.\n"
                ."نمونه: vpn.example.com یا 198.51.100.10:1194\n\n"
                .(($current = ConnectAddress::of($target)) !== null ? '✏️ الان: '.$current."\n\n" : '')
                .'آدرس را بفرستید؛ برای پاک‌کردن «-» بفرستید:',
            'group' => '🏷 نام گروه کاربری کلاینت‌های این سرور در پنل را بفرستید (حداکثر '.Num::persian((string) ClientGroup::MAX)." حرف).\n\n"
                .(($current = $target ? ClientGroup::nameFor($target) : null) !== null ? '✏️ الان: '.$current."\n\n" : '')
                .'برای برگشت به پیش‌فرض (نام همین سرور در ربات)، «-» بفرستید.',
        ];
        $context->bot->editMessageText(text: $labels[$field], reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    /** «این سرور الان سوم از پنج است» — the list as it stands, then the question. */
    private function sortPrompt(?Panel $panel): string
    {
        if (! $panel) {
            return 'شمارهٔ جایگاه جدید را بفرستید:';
        }
        [$at, $of] = PanelOrder::position($panel);
        $names = PanelOrder::siblings((int) $panel->tenant_id)
            ->map(fn (Panel $p, int $i) => ($i + 1).'. '.Ui::label((string) $p->name, 24).((int) $p->id === (int) $panel->id ? ' ◀️' : ''))
            ->implode("\n");

        return Ui::screen('↕️ ترتیب نمایش سرورها',
            'ترتیب فعلی سرورها در «خرید سرویس»، «تست رایگان» و مینی‌اپ:',
            '',
            $names,
            '',
            'سرور «'.Ui::label((string) $panel->name, 24).'» الان '.Num::persian((string) $at).' از '.Num::persian((string) $of).' است.',
            'شمارهٔ جایگاه جدیدش را بفرستید (۱ = اول)؛ بقیه خودشان جابه‌جا می‌شوند:',
        );
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        [$field, $id] = array_pad(explode(':', $payload, 2), 2, null);
        $panel = $context->tenant->panels()->find((int) $id);
        if (! $panel) {
            $context->bot->sendMessage(text: 'پنل یافت نشد.', reply_markup: $this->backTo('admin:panels'));

            return;
        }
        $value = trim($value);
        if (in_array($field, ['token', 'pass', 'proxy'], true) || ($field === 'url' && $panel->type === 'hiddify')) {
            $this->forgetTyped($context);
        }

        $hiddifyLink = null;
        if ($field === 'url') {
            $value = self::withScheme($value);
            if ($error = PanelUrlValidator::validate($value)) {
                $this->wizard->arm($admin, "pefield:url:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}\nدوباره بفرستید:", reply_markup: $this->stepKeyboard($admin));

                return;
            }
            // Hiddify moves its secret path whenever its settings change, and the link is how the seller
            // brings the new one. Saved as a plain address it kept the old path and key, and broke the panel.
            if ($panel->type === 'hiddify' && ($hiddifyLink = self::parseHiddifyAdminLink($value)) === null) {
                $this->wizard->arm($admin, "pefield:url:{$id}");
                $context->bot->sendMessage(text: self::HIDDIFY_LINK_WRONG, reply_markup: $this->stepKeyboard($admin), parse_mode: 'HTML');

                return;
            }
        }
        if ($field === 'name' && trim(PremiumEmoji::strip(Ui::clean($value))) === '') {
            $this->reask($context, $admin, "pefield:name:{$id}", '❌ نام خالی است. یک نام کوتاه بفرستید:');

            return;
        }

        if ($field === 'sort') {
            [, $of] = PanelOrder::position($panel);
            $digits = preg_replace('/\D+/', '', Num::normalize($value));
            $position = $digits === '' ? 0 : (int) $digits;

            if ($position < 1 || $position > $of) {
                $this->wizard->arm($admin, "pefield:sort:{$id}");
                $context->bot->sendMessage(
                    text: 'عددی بین ۱ و '.Num::persian((string) $of).' بفرستید:',
                    reply_markup: $this->stepKeyboard($admin),
                );

                return;
            }

            PanelOrder::moveTo($panel, $position);
            AuditLog::record($context->tenant->id, 'panel.reordered', (int) $admin->telegram_id, $panel, ['position' => $position, 'of' => $of]);

            $names = PanelOrder::siblings($context->tenant->id)
                ->map(fn (Panel $p, int $i) => ($i + 1).'. '.Ui::label((string) $p->name, 24).((int) $p->id === (int) $panel->id ? ' ◀️' : ''))
                ->implode("\n");
            $context->bot->sendMessage(
                text: Ui::screen('✅ ترتیب نمایش سرورها', 'سرورها حالا به این ترتیب به مشتری نشان داده می‌شوند:', '', $names),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow($this->fieldBack($field, $panel))
                    ->addRow(new InlineKeyboardButton('🖥 لیست پنل‌ها', callback_data: 'admin:panels')),
            );

            return;
        }

        if ($field === 'host') {
            if (! ConnectAddress::applies($panel)) {
                $context->bot->sendMessage(text: 'این پنل آدرس سرور اتصال ندارد.', reply_markup: $this->backTo("apanel:{$panel->id}"));

                return;
            }
            $clear = in_array($value, ['-', '–', '—', ''], true);
            if (! $clear && ($error = ConnectAddress::validate($value)) !== null) {
                $this->wizard->arm($admin, "pefield:host:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}\nدوباره بفرستید، یا «-» برای پاک‌کردن:", reply_markup: $this->stepKeyboard($admin));

                return;
            }

            $meta = $panel->meta ?? [];
            if ($clear) {
                unset($meta[ConnectAddress::KEY]);
            } else {
                $meta[ConnectAddress::KEY] = $value;
            }
            $panel->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.connect_host_'.($clear ? 'cleared' : 'set'), (int) $admin->telegram_id, $panel, ['host' => $clear ? null : $value]);

            $context->bot->sendMessage(
                text: $clear
                    ? '✅ آدرس سرور پاک شد؛ از این پس در پیام اطلاعات اتصال نمایش داده نمی‌شود.'
                    : "✅ آدرس سرور ثبت شد: {$value}\nاز این پس همراه نام کاربری و رمز برای مشتری فرستاده می‌شود (سرویس‌های قبلی هم هنگام «دریافت اطلاعات اتصال» آن را می‌بینند).",
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    new InlineKeyboardButton('🔙 تنظیمات پیشرفته', callback_data: "apaneladv:{$panel->id}"),
                ),
            );

            return;
        }

        if ($field === 'proxy') {
            if (($error = ProxyUrlValidator::validate($value)) !== null) {
                $this->wizard->arm($admin, "pefield:proxy:{$id}");
                $context->bot->sendMessage(text: "❌ {$error}\nدوباره بفرستید:", reply_markup: $this->stepKeyboard($admin));

                return;
            }

            $panel->update(['meta' => array_merge($panel->meta ?? [], ['proxy' => $value])]);
            AuditLog::record($context->tenant->id, 'panel.proxy_set', (int) $admin->telegram_id, $panel, ['proxy' => self::proxyLabel($value)]);

            $context->bot->sendMessage(
                text: '✅ از این پس درخواست‌های ربات به این پنل از پروکسی '.self::proxyLabel($value).' می‌گذرد.',
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    new InlineKeyboardButton('🔙 بازگشت', callback_data: "apaneladv:{$panel->id}"),
                ),
            );

            return;
        }

        if ($field === 'group') {
            $clear = in_array($value, ['-', '–', '—', ''], true);
            $name = $clear ? null : trim(mb_substr(Ui::clean($value), 0, ClientGroup::MAX));
            if (! $clear && $name === '') {
                $this->wizard->arm($admin, "pefield:group:{$id}");
                $context->bot->sendMessage(text: 'نام معتبر نیست. یک نام کوتاه بفرستید، یا «-» برای پیش‌فرض:', reply_markup: $this->stepKeyboard($admin));

                return;
            }

            $panel->update(['meta' => ClientGroup::metaAfter($panel, $name)]);
            $panel->refresh();
            AuditLog::record($context->tenant->id, 'panel.client_group_set', (int) $admin->telegram_id, $panel, ['group' => ClientGroup::nameFor($panel)]);
            $this->groupSaved($context, $panel);

            return;
        }

        if ($field === 'quota') {
            $clear = $value === '-';
            // Digits and dots kept, everything else dropped: the ceiling is in gigabytes and a
            // fractional one is real, so the `\D+` strip the money fields use would read «۰.۵» as 5.
            // is_numeric then rejects what survives but is not a number («1.2.3», a lone dot) rather
            // than letting (float) silently make something of it.
            $digits = (string) preg_replace('/[^0-9.]/', '', Num::normalize($value));

            if (! $clear && ! is_numeric($digits)) {
                $this->wizard->arm($admin, "pefield:quota:{$id}");
                $context->bot->sendMessage(
                    text: 'عدد معتبر نیست. حجم را به گیگ بفرستید، یا «-» برای برداشتن سهمیه:',
                    reply_markup: $this->stepKeyboard($admin),
                );

                return;
            }

            $gb = $clear ? 0.0 : (float) $digits;

            // Zero is «no ceiling», stored as null. See the prompt: a real ceiling of zero would be a
            // server that refuses every sale, and a seller typing 0 means the opposite.
            $panel->update(['sale_quota_gb' => $gb > 0 ? round($gb, 3) : null]);

            $context->bot->sendMessage(
                text: $gb > 0
                    ? '✅ سهمیهٔ فروش این سرور: '.Ui::gb(round($gb, 3)).' گیگ (تا حالا '.Ui::gb(PanelQuota::soldGb($panel->fresh())).' گیگ فروخته‌شده).'
                    : '✅ سهمیهٔ فروش این سرور برداشته شد؛ محدودیتی اعمال نمی‌شود.',
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    new InlineKeyboardButton('🔙 بازگشت', callback_data: "panelquota:{$panel->id}"),
                ),
            );

            return;
        }

        // «ضریب هزینهٔ تغییر لوکیشن»: a number in `meta`, absent meaning 1 (the shop's fee unchanged).
        if ($field === 'lcmul') {
            $meta = $panel->meta ?? [];
            if ($value === '-') {
                unset($meta['location_change_multiplier']);
            } else {
                $number = str_replace(['٫', ','], '.', Num::normalize($value));
                if (! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $number) || (float) $number > Panel::LOCATION_CHANGE_MULTIPLIER_MAX) {
                    $this->wizard->arm($admin, "pefield:{$field}:{$id}");
                    $context->bot->sendMessage(
                        text: 'عدد معتبر نیست. یک عدد بین ۰ و '.Num::persian((string) (int) Panel::LOCATION_CHANGE_MULTIPLIER_MAX).' بفرستید (مثلاً ۱٫۵)، یا «-» برای برگشت به ۱:',
                        reply_markup: $this->stepKeyboard($admin),
                    );

                    return;
                }
                $meta['location_change_multiplier'] = (float) $number;
            }
            $panel->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.location_change_multiplier', (int) $admin->telegram_id, $panel, ['location_change_multiplier' => $meta['location_change_multiplier'] ?? null]);
            $context->bot->sendMessage(
                text: '✅ ضریب هزینهٔ تغییر لوکیشن به «'.$panel->name.'»: '.Num::persian((string) $panel->fresh()->locationChangeMultiplier()),
                reply_markup: new InlineKeyboardMarkup()->addRow($this->fieldBack($field, $panel)),
            );

            return;
        }

        // «📝 توضیح پلن‌ها» — a line above this server's plan list (BuyScreen::plansOf).
        if ($field === 'note') {
            $meta = $panel->meta ?? [];
            if (in_array($value, ['-', '–', '—', ''], true)) {
                unset($meta['shelf_note']);
            } else {
                $meta['shelf_note'] = Ui::clip(Ui::clean($value), Panel::SHELF_NOTE_MAX);
            }
            $panel->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.shelf_note', (int) $admin->telegram_id, $panel, ['shelf_note' => $meta['shelf_note'] ?? null]);
            $context->bot->sendMessage(
                text: isset($meta['shelf_note'])
                    ? "✅ توضیح پلن‌های «{$panel->name}» ذخیره شد. مشتری بالای فهرست پلن‌های این سرور می‌بیند:\n\n📝 ".$meta['shelf_note']
                    : "✅ توضیح پلن‌های «{$panel->name}» پاک شد.",
                reply_markup: new InlineKeyboardMarkup()->addRow($this->fieldBack($field, $panel)),
            );

            return;
        }

        // The custom build's per-server price lives in `meta`, null meaning «follow the tiers».
        if (in_array($field, ['cgb', 'cday'], true)) {
            $key = $field === 'cgb' ? 'custom_per_gb' : 'custom_per_day';
            $meta = $panel->meta ?? [];
            if ($value === '-') {
                unset($meta[$key]);
            } else {
                $digits = preg_replace('/\D+/', '', Num::normalize($value));
                // Refused above the ceiling rather than stored and clamped: a price the seller did not
                // mean is better asked again than quietly turned into a different one.
                if ($digits === '' || strlen(ltrim($digits, '0')) > 10 || (int) $digits > Panel::CUSTOM_PRICE_MAX) {
                    $this->wizard->arm($admin, "pefield:{$field}:{$id}");
                    $context->bot->sendMessage(
                        text: 'عدد معتبر نیست. فقط رقم بفرستید (حداکثر '.Num::persian(number_format(Panel::CUSTOM_PRICE_MAX)).' تومان)، یا «-» برای پیروی از پله‌های قیمت:',
                        reply_markup: $this->stepKeyboard($admin),
                    );

                    return;
                }
                $meta[$key] = (int) $digits;
            }
            $panel->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.custom_price_set', (int) $admin->telegram_id, $panel, [$key => $meta[$key] ?? null]);

            $context->bot->sendMessage(
                text: '✅ قیمت «'.CustomServiceName::of($context->tenant).'» روی این سرور به‌روزرسانی شد.',
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow($this->fieldBack($field, $panel))
                    ->addRow(new InlineKeyboardButton('🖥 سرورهای '.Ui::label(CustomServiceName::of($context->tenant), 24), callback_data: 'cspanels')),
            );

            return;
        }

        if (in_array($field, ['pergb', 'perday'], true)) {
            $column = $field === 'pergb' ? 'price_per_gb' : 'price_per_day';

            if ($value === '-') {
                $panel->update([$column => null]);
            } else {
                $digits = preg_replace('/\D+/', '', Num::normalize($value));

                // The same ceiling as the custom build's price beside it: the column is an unsigned
                // INT, and «20 nines» was stored as PHP_INT_MAX (or, on MySQL, refused with no reply).
                if ($digits === '' || strlen(ltrim($digits, '0')) > 10 || (int) $digits > Panel::CUSTOM_PRICE_MAX) {
                    $this->wizard->arm($admin, "pefield:{$field}:{$id}");
                    $context->bot->sendMessage(
                        text: 'عدد معتبر نیست. فقط رقم بفرستید، یا «-» برای پیروی از قیمت فروشگاه:',
                        reply_markup: $this->stepKeyboard($admin),
                    );

                    return;
                }

                $panel->update([$column => (int) $digits]);
            }

            $context->bot->sendMessage(
                text: '✅ قیمت این پنل به‌روزرسانی شد.',
                reply_markup: new InlineKeyboardMarkup()->addRow($this->fieldBack($field, $panel)),
            );

            return;
        }

        // A WGPanel key sees only the accounts it made itself, so a DIFFERENT key on a panel that
        // already sells is every existing service turning «not found»: vanished alerts, renewals
        // failing after payment. The same key's new secret (rotate) is the way to change credentials.
        if ($field === 'user' && PanelType::keyPair((string) $panel->type) && trim($value) !== (string) $panel->username
            && Account::where('panel_id', $panel->id)->where('status', '!=', 'deleted')->exists()) {
            $context->bot->sendMessage(
                text: "⛔ Key ID عوض نشد.\n\n"
                    ."این پنل سرویس فعال دارد و هر کلید API فقط سرویس‌هایی را می‌بیند که خودش ساخته؛ با کلید دیگر، همهٔ سرویس‌های فعلی از دید ربات «ناپدید» می‌شوند.\n\n"
                    .'برای عوض کردن رمز کلید، در پنل همین کلید را rotate کنید و Secret جدید را از «🔒 Secret» بدهید.',
                reply_markup: new InlineKeyboardMarkup()->addRow($this->fieldBack($field, $panel)),
            );

            return;
        }

        // Same guard as the add wizard: an Ovira secret always starts with «ovk_». A pasted password or a half-copied token
        // saved here would be asked about by every health check and sweep (and a handful of refused requests lock the
        // bot's address out of the panel for ten minutes), so it is refused with the step still armed.
        if ($field === 'token' && $panel->type === 'ovira') {
            $value = trim($value);
            if (! str_starts_with($value, 'ovk_')) {
                $this->wizard->arm($admin, "pefield:{$field}:{$id}");
                $context->bot->sendMessage(
                    text: "❌ این توکن Ovira نیست؛ توکن API با «ovk_» شروع می‌شود.\n\n"
                        .'توکن را کامل از Settings ← API کپی کنید (فقط هنگام ساخت نشان داده می‌شود) و دوباره بفرستید:',
                    reply_markup: $this->stepKeyboard($admin),
                );

                return;
            }
        }

        match ($field) {
            'name' => $panel->update(['name' => PremiumEmoji::truncate(Ui::clean($value), 60)]),
            'url' => $panel->update($hiddifyLink !== null
                ? [
                    'base_url' => $hiddifyLink['base_url'], 'token' => $hiddifyLink['api_key'],
                    'meta' => array_merge($panel->meta ?? [], ['proxy_path' => $hiddifyLink['proxy_path']]),
                ]
                : ['base_url' => self::tidyBaseUrl((string) $panel->type, $value)]),
            'token' => $panel->update(['token' => $value]),
            'user' => $panel->update(['username' => $value]),
            'pass' => $panel->update(['password' => $value]),
            default => null,
        };

        $kb = new InlineKeyboardMarkup;
        $note = '';
        if (in_array($field, self::CONNECTION_FIELDS, true)) {
            [$note, $connected] = $this->editCheck($panel->refresh());
            // The name alone was changed and the old password does not fit it: ask for the other half here.
            if (! $connected && $field === 'user') {
                $kb->addRow(new InlineKeyboardButton(PanelType::keyPair((string) $panel->type) ? '🔒 Secret جدید' : '🔒 رمز جدید', callback_data: "peset:pass:{$panel->id}", style: Ui::PRIMARY));
            }
        }
        $context->bot->sendMessage(
            text: '✅ پنل به‌روزرسانی شد.'.$note,
            reply_markup: $kb->addRow($this->fieldBack($field, $panel)),
        );
    }

    /**
     * A panel that already sells has every service behind its address and login, so a changed one is asked
     * once, right away: a wrong secret path or a refused password is told to the admin now, not found by
     * the first customer's renewal. One request; the answer never undoes the edit.
     *
     * The reading is kept: «تست اتصال» and the list showed the OLD address's health for minutes after it.
     *
     * @return array{0:string, 1:bool} the line to add, and whether the panel answered
     */
    private function editCheck(Panel $panel): array
    {
        $health = null;
        $error = null;
        try {
            $health = app(PanelAdapterFactory::class)->make($panel)->health();
            $error = $health->error;
        } catch (Throwable $e) {
            report($e);
            $error = $e->getMessage();
        }
        $ok = (bool) $health?->reachable;
        $panel->update([
            // The failure streak and the status stay the monitor's (CheckPanelHealthJob).
            'health' => [
                'reachable' => $ok, 'version' => $health?->version, 'latencyMs' => $health?->latencyMs,
                'error' => $error === null ? null : mb_scrub($error), 'fails' => (int) ($panel->health['fails'] ?? 0),
            ],
            'last_health_at' => now(),
        ]);
        if ($ok) {
            // Fixed: reopen the sales of a panel the monitor had closed now, not at its next tick.
            if ($panel->status === 'unreachable') {
                CheckPanelHealthJob::dispatch($panel->id, onDemand: true);
            }

            return ["\n🟢 ارتباط با پنل برقرار است.", true];
        }

        $why = $panel->type === 'ovira'
            ? OviraErrors::persian(OviraErrors::keyIn($error), $error)
            : PanelConnect::reason(PanelConnect::kind($error), (string) $panel->type);

        return ["\n\n⚠️ با این مقدار، ارتباط با پنل برقرار نشد؛ سرویس‌های فعلی تا اصلاح آن از پنل خوانده نمی‌شوند.\n"
            .($why ?? 'آدرس (همراه با مسیر مخفی، اگر دارد) و اطلاعات ورود را بررسی کنید.'), false];
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $audienceLabels = ['all' => 'همه', 'reseller' => 'نماینده', 'customer' => 'مشتری'];
        $creds = match (true) {
            // Its key came with the admin link; there is no login to show or to change.
            $p->type === 'hiddify' => '🔗 لینک ادمین: '.($p->token ? 'ثبت شده ••••'.mb_substr((string) $p->token, -4) : '—')."\n",
            // A PasarGuard on an API key shows the key: its login is empty, and read as «not set up».
            PanelType::tokenOnly($p->type) || (PanelType::tokenOrLogin($p->type) && $p->token) => '🔑 توکن: '.($p->token ? '••••'.mb_substr((string) $p->token, -4) : '—')."\n",
            PanelType::keyPair($p->type) => '🔑 Key ID: '.($p->username ?: '—')."\n🔒 Secret: ".($p->password ? '••••••' : '—')."\n",
            default => '👤 نام کاربری: '.($p->username ?: '—')."\n🔒 رمز عبور: ".($p->password ? '••••••' : '—')."\n",
        };

        // Per-panel delivery buttons (fall back to the tenant delivery mode when not overridden).
        $meta = $p->meta ?? [];
        $dmode = $context->tenant->branding['delivery_mode'] ?? 'both';
        $delOverride = array_key_exists('send_sub', $meta) || array_key_exists('send_config', $meta);
        $subOn = $delOverride ? (bool) ($meta['send_sub'] ?? true) : in_array($dmode, ['sublink', 'both'], true);
        $cfgOn = $delOverride ? (bool) ($meta['send_config'] ?? true) : in_array($dmode, ['configs', 'both'], true);

        // «جایی نگفته این سرور چندتا پلن داره و هیچ لینکی هم به مدیریت پلن‌هاش نیست» — a plan
        // belongs to a server through its locations, so these are the plans sold on at least one of
        // this panel's locations: the same set the plan list's server filter shows.
        $planCount = $context->tenant->plans()->whereHas('locations', fn ($l) => $l->where('panel_id', $p->id))->count();
        $transferRules = PanelTransferRule::where('tenant_id', $context->tenant->id)->where('from_panel_id', $p->id)->count();
        $activePlans = $context->tenant->plans()->where('is_active', true)
            ->whereHas('locations', fn ($l) => $l->where('panel_id', $p->id))->count();

        $text = "🖥 پنل: {$p->name}\n━━━━━━━━━━━━━━\n"
            .'🔖 نوع: '.PanelType::label((string) $p->type)."\n"
            ."🌐 آدرس: {$p->base_url}\n"
            .$creds
            .'👥 دسترسی: '.($audienceLabels[$p->audience] ?? $p->audience)."\n"
            .'🧩 لوکیشن‌ها: '.$p->locations()->count().' · منبع: '.PanelNodeSyncService::resourceLabel($p)."\n"
            .'📦 پلن‌ها: '.$planCount.($planCount > 0 ? " ({$activePlans} فعال)" : '')."\n"
            // How old the location list is, and whether the last attempt to refresh it failed. The
            // screen presented the list as current no matter what, and until there was a schedule
            // for it that could mean «as of the day this panel was added».
            .PanelNodeSyncService::freshnessLine($p)
            // The MODE, not the legacy boolean underneath it.
            //
            // This read `meta['all_inbounds']` and printed «همه لوکیشن‌ها: 🟢 روشن», which is a
            // wrong answer for two of the three modes: `all_inbounds` is stored true for «📦 همهٔ
            // تیک‌های پلن» as well, because it is what tells the adapters to fan out at all. So a
            // seller who had chosen «the plan's ticks» was told on this screen that every location
            // of the panel was being handed out — the exact confusion the three-way picker was
            // built to end, reintroduced one screen away from it.
            .($p->supportsAllNodes() ? '📡 لوکیشن سرویس: '.InboundMode::summary($p)."\n" : '')
            .'🔐 بررسی گواهی SSL: '.(($p->meta['verify_tls'] ?? true) ? '🟢 روشن' : '🔴 خاموش (گواهی self-signed)')."\n"
            .'📤 تحویل: ساب '.($subOn ? '🟢' : '🔴').' · کانفیگ '.($cfgOn ? '🟢' : '🔴').($delOverride ? '' : ' (پیش‌فرض ربات)')."\n"
            // What may be SOLD on top of a service that already lives here, beside the two prices
            // it is sold at. Off, the button disappears from the customer's service screen and
            // «🔄 تمدید» is the only way forward — see Panel::sellsExtraGb().
            .'➕ فروش افزودنی: حجم '.($p->sellsExtraGb() ? '🟢' : '🔴').' · زمان '.($p->sellsExtraDays() ? '🟢' : '🔴')."\n"
            .'🔄 تمدید '.($p->status === 'disabled' ? '🔴 (سرور غیرفعال)' : ($p->allowsRenew() ? '🟢' : '🔴')).' · 🧩 انتقال به این سرور '.($p->allowsMoveIn() ? '🟢' : '🔴')
            .' · 🚪 خروج از این سرور '.($p->allowsMoveOut() ? '🟢' : '🔴')."\n"
            .($transferRules > 0 ? '🔀 قوانین انتقال: '.$transferRules." مسیر\n" : '')
            .(($note = $p->shelfNote()) !== null ? '📝 توضیح پلن‌ها: '.Ui::clip($note, 60)."\n" : '')
            .$this->connectionLine($p)
            .'وضعیت فروش: '.match ($p->status) {
                'active' => '🟢 فعال',
                'unreachable' => '🔴 تا وصل‌شدن دوبارهٔ پنل متوقف است',
                default => '🔴 غیرفعال (خودتان خاموش کرده‌اید)',
            }
        // What the panel allows the bot's admin — quota, expiry cap, delete right (PanelAdminLimits).
        .implode('', array_map(fn (string $l) => "\n".$l, PanelAdminLimits::cardLines($p)));

        // Nine flat rows mixing connectivity, credentials, audience, TLS, delivery and deletion is a
        // wall to read and a mis-tap away from «🗑 حذف پنل». What an admin comes here to do — check
        // it, sync it, open its locations, fix a credential — is above the fold; the five toggles
        // that are set once and then left alone live one tap down.
        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('🔌 تست اتصال', callback_data: "paneltest:{$p->id}"),
                new InlineKeyboardButton('🔄 همگام‌سازی', callback_data: "paneldisc:{$p->id}"),
            )
            // «لوکیشن‌های سرور», not «لوکیشن‌ها»: the plan screen has a button by that name too and
            // they are different questions — this one is what EXISTS on the server and may be sold
            // at all; the plan's is which of them that product is made of. Two identical labels in
            // one admin panel is how «مگه همین نیست که من انتخاب کردم توی پنل؟» happens.
            ->addRow(new InlineKeyboardButton(
                '🧩 لوکیشن‌های سرور ('.$p->locations()->count().')',
                callback_data: "panelloc:{$p->id}",
            ));

        // «🧹 مانده روی پنل» — only while there is something on it: services the bot deleted and the
        // panel kept (PanelLeftovers). An empty list is not worth a row on this screen.
        if (($leftovers = PanelLeftovers::count($p)) > 0) {
            $kb->addRow(new InlineKeyboardButton(
                '🧹 مانده روی پنل ('.Num::persian((string) $leftovers).')',
                callback_data: "plo:{$p->id}",
                style: Ui::DESTRUCTIVE,
            ));
        }

        $kb
            ->addRow(
                new InlineKeyboardButton('✏️ نام', callback_data: "peset:name:{$p->id}"),
                new InlineKeyboardButton($p->type === 'hiddify' ? '🔗 لینک ادمین' : '🌐 آدرس', callback_data: "peset:url:{$p->id}"),
            );

        // Straight into the plan list, filtered to this server — PlanScreen::setServerFilter(). Only for
        // an admin who may open that list: this screen is `panels`, the list is `catalog`, and a
        // button that answers «دسترسی ندارید» teaches an operator to distrust the ones beside it.
        if ($this->guards->hasScope($context->tenant, $context->telegramId(), 'catalog')) {
            $kb->addRow(new InlineKeyboardButton(
                '📦 پلن‌های این سرور ('.$planCount.')',
                callback_data: "aplansrv:{$p->id}",
            ));
        }

        // WGPanel's instant notifications (webhook) — its state, and the way to set it up or retry.
        if ($p->type === 'wgpanel') {
            $kb->addRow(new InlineKeyboardButton('🔔 اعلان لحظه‌ای'.(WgPanelWebhooks::active($p) ? ' ✅' : ''), callback_data: "pwh:{$p->id}"));
        }

        // PasarGuard gets BOTH: it accepts either credential, and a seller who added the panel with a
        // login must be able to move it onto a service key later without deleting and re-adding it
        // (which would take every service record on the panel with it).
        if (PanelType::acceptsToken($p->type)) {
            $kb->addRow(new InlineKeyboardButton('🔑 توکن API', callback_data: "peset:token:{$p->id}"));
        }
        if (! PanelType::tokenOnly($p->type) && $p->type !== 'hiddify') {
            $kb->addRow(
                new InlineKeyboardButton(PanelType::keyPair($p->type) ? '🔑 Key ID' : '👤 نام کاربری', callback_data: "peset:user:{$p->id}"),
                new InlineKeyboardButton(PanelType::keyPair($p->type) ? '🔒 Secret' : '🔒 رمز', callback_data: "peset:pass:{$p->id}"),
            );
        }

        // Everything about what this server SELLS and COSTS — add-on prices, what may be bought or
        // moved here, the custom builder, costs, how it looks and where it sits for customers, who
        // it is hidden from — is one tap down on «💵 فروش و هزینه» (sale()). It was 28 buttons on
        // one card, the second-largest screen in the panel after payments.
        // The three numbers a seller reaches for most, straight on the card: the add-on prices (what a
        // customer pays per extra GB / day on this server) and what a free test here gives.
        $kb->addRow(
            new InlineKeyboardButton(
                '➕ قیمت هر گیگ: '.($p->price_per_gb === null ? 'پیرو فروشگاه' : Ui::toman((int) $p->price_per_gb)),
                callback_data: "peset:pergb:{$p->id}",
            ),
            new InlineKeyboardButton(
                '📅 قیمت هر روز: '.($p->price_per_day === null ? 'پیرو فروشگاه' : Ui::toman((int) $p->price_per_day)),
                callback_data: "peset:perday:{$p->id}",
            ),
        );
        $cardQuota = null;
        if (TrialPolicy::panelDiffers($p)) {
            $own = TrialPolicy::forPanel($this->source($context), $p);
            $cardQuota = Ui::gb($own['gb']).' گیگ · '.Ui::duration($own['days'], $own['hours']);
        }
        $kb->addRow(new InlineKeyboardButton(
            '🎁 سهمیهٔ تست: '.($cardQuota ?? 'پیش‌فرض'),
            callback_data: "attpq:{$p->id}",
        ));
        $kb->addRow(new InlineKeyboardButton('💵 فروش و هزینهٔ این سرور', callback_data: "panelsale:{$p->id}"));

        $kb->addRow(new InlineKeyboardButton('⚙️ تنظیمات پیشرفته', callback_data: "apaneladv:{$p->id}"))
            ->addRow(new InlineKeyboardButton(
                $p->status === 'disabled' ? '🟢 فعال کن' : '🔴 غیرفعال کن',
                // The state the tap asks FOR, not «flip it»: a second tap, or a tap on an older copy
                // of this card, used to turn a panel the owner had just switched off back on.
                // An unreachable panel offers «off» too: «on» was all it offered, and it is not off.
                callback_data: $p->status === 'disabled' ? "panelon:{$p->id}" : "paneloff:{$p->id}",
            ))
            // Alone on its row, and last: it cascades every service record on the panel.
            ->addRow(new InlineKeyboardButton('🗑 حذف پنل', callback_data: "paneldelask:{$p->id}", style: Ui::DESTRUCTIVE))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:panels'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «💵 فروش و هزینهٔ این سرور» — what this server sells and how it shows, off the panel card.
     *
     * The add-on prices and switches, the custom builder, renew and transfers, the 3x-ui → PasarGuard
     * move, how it looks to customers, its place in their lists, which groups it
     * is hidden from and the note above its plans.
     */
    /** The `peset:`/`pefield:` fields whose button is on sale(): their wizard returns there. */
    public const SALE_FIELDS = ['cgb', 'cday', 'sort', 'note', 'lcmul'];

    /**
     * Does the panel answer, as last read. The card said «🟢 فعال» — the seller's own switch — of a server
     * that had been down for an hour, while the list beside it was already red.
     */
    private function connectionLine(Panel $p): string
    {
        $health = is_array($p->health) ? $p->health : [];
        if (! $p->last_health_at || $health === []) {
            return "🔌 اتصال: 🟡 هنوز بررسی نشده\n";
        }
        $when = ' ('.$p->last_health_at->diffForHumans().')';
        if ($health['reachable'] ?? false) {
            return "🔌 اتصال: 🟢 برقرار{$when}\n";
        }
        $why = PanelConnect::reason(PanelConnect::kind($health['error'] ?? null), (string) $p->type);

        return "🔌 اتصال: 🔴 قطع{$when}\n".($why !== null ? '   └ '.$why."\n" : '');
    }

    /** Back after a field is saved: to the page its button is on. */
    private function fieldBack(?string $field, Panel $panel): InlineKeyboardButton
    {
        return in_array($field, self::SALE_FIELDS, true)
            ? new InlineKeyboardButton('🔙 بازگشت', callback_data: "panelsale:{$panel->id}")
            : new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$panel->id}");
    }

    public function sale(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $transferRules = PanelTransferRule::where('tenant_id', $context->tenant->id)->where('from_panel_id', $p->id)->count();
        $kb = new InlineKeyboardMarkup;

        // And whether those two add-ons are sold here at all. Directly under their prices, because
        // the price is what makes a seller close one: on an unlimited service a day costs
        // `price_per_day` while the volume it extends is worth the plan's whole price.
        $kb->addRow(
            new InlineKeyboardButton(
                ($p->sellsExtraGb() ? '🟢' : '🔴').' فروش حجم اضافه',
                callback_data: "panelxgb:{$p->id}",
                style: $p->sellsExtraGb() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ),
            new InlineKeyboardButton(
                ($p->sellsExtraDays() ? '🟢' : '🔴').' فروش زمان اضافه',
                callback_data: "panelxday:{$p->id}",
                style: $p->sellsExtraDays() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ),
        );

        // «سرویس دلخواه» on this server — whether it is built here at all, and at what price. Shown
        // whether or not the shop-wide switch is on, so a seller preparing the feature can set the
        // servers up first; the list of all servers at once is «🖥 سرورهای سرویس دلخواه».
        $customName = Ui::label(CustomServiceName::of($context->tenant), 24);
        $kb->addRow(new InlineKeyboardButton(
            ($p->sellsCustom() ? '🟢' : '🔴').' '.$customName.' روی این سرور',
            callback_data: "panelcustom:{$p->id}",
            style: $p->sellsCustom() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
        ));
        if ($p->sellsCustom()) {
            $kb->addRow(
                new InlineKeyboardButton(
                    '🛠 گیگ: '.($p->customPerGb() === null ? 'پیرو پله‌ها' : Ui::toman($p->customPerGb())),
                    callback_data: "peset:cgb:{$p->id}",
                ),
                new InlineKeyboardButton(
                    '🛠 روز: '.($p->customPerDay() === null ? 'پیرو پله‌ها' : Ui::toman($p->customPerDay())),
                    callback_data: "peset:cday:{$p->id}",
                ),
            );
        }

        // The two actions a per-user-licensed server cannot honour. Separate from the add-ons above
        // because closing «حجم اضافه» explicitly leaves renewal on offer — see Panel::allowsRenew().
        $kb->addRow(
            new InlineKeyboardButton(
                ($p->allowsRenew() ? '🟢' : '🔴').' امکان تمدید',
                callback_data: "panelnorenew:{$p->id}",
                style: $p->allowsRenew() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ),
            new InlineKeyboardButton(
                ($p->allowsMoveIn() ? '🟢' : '🔴').' انتقال به این سرور',
                callback_data: "panelmovein:{$p->id}",
                style: $p->allowsMoveIn() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ),
        );

        // The mirror of «انتقال به این سرور», and the per-route rules that outrank both — a one-way
        // route, or a coefficient on what a moved service keeps. See App\Support\TransferRules.
        $kb->addRow(
            new InlineKeyboardButton(
                ($p->allowsMoveOut() ? '🟢' : '🔴').' خروج از این سرور',
                callback_data: "panelmoveout:{$p->id}",
                style: $p->allowsMoveOut() ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ),
            new InlineKeyboardButton(
                '🔀 قوانین انتقال'.($transferRules > 0 ? ' ('.$transferRules.')' : ''),
                callback_data: "ptrlist:{$p->id}",
            ),
        );

        // How this server's button looks where customers pick it (the free test, the buy list).
        $kb->addRow(new InlineKeyboardButton(
            '🎨 نمایش برای مشتری: '.PanelDisplay::label($p, 16),
            callback_data: "paneldisp:{$p->id}",
            style: PanelDisplay::style($p),
        ));
        // …and WHERE in those lists it sits. Only when there is something to order: a lone server
        // has no position to move to.
        [$at, $of] = PanelOrder::position($p);
        if ($of > 1) {
            $kb->addRow(new InlineKeyboardButton(
                '↕️ ترتیب نمایش: '.Num::persian((string) $at).' از '.Num::persian((string) $of),
                callback_data: "peset:sort:{$p->id}",
            ));
        }

        // The line shown above this server's plans in the buy menu, and the colour of «سرویس دلخواه» on it.
        $kb->addRow(
            new InlineKeyboardButton(
                '📝 توضیح پلن‌ها'.($p->shelfNote() !== null ? ' ✅' : ''),
                callback_data: "peset:note:{$p->id}",
            ),
            new InlineKeyboardButton(
                '🛠 رنگ دکمهٔ سرویس دلخواه',
                callback_data: "pcsc:{$p->id}",
                style: CustomServiceName::style($context->tenant, $p),
            ),
        );
        // Only people who joined the bot after this was switched on are offered the server (PanelNewCustomers).
        $newSince = PanelNewCustomers::since($p);
        $kb->addRow(new InlineKeyboardButton(
            '🆕 فقط مشتری‌های جدید: '.($newSince !== null ? 'روشن، از '.Jalali::date($newSince) : 'خاموش'),
            callback_data: "pnewc:{$p->id}",
        ));
        // A newcomer's first purchase is offered on this server only; afterwards every server (PanelFirstPurchase).
        $firstSince = PanelFirstPurchase::since($p);
        $kb->addRow(new InlineKeyboardButton(
            '🎯 ویژهٔ خرید اول: '.($firstSince !== null ? 'روشن، از '.Jalali::date($firstSince) : 'خاموش'),
            callback_data: "pfirst:{$p->id}",
        ));
        // What a «تغییر لوکیشن» onto this server costs, as a factor on the shop's fee (1 = unchanged).
        $kb->addRow(new InlineKeyboardButton(
            '🧩 ضریب هزینهٔ تغییر لوکیشن: '.Num::persian((string) $p->locationChangeMultiplier()),
            callback_data: "peset:lcmul:{$p->id}",
        ));
        // The lowest reseller level that is offered this server (Support\ResellerTrust::gatedPanels).
        $needLevel = (int) ($p->meta[ResellerTrust::PANEL_KEY] ?? 0);
        $kb->addRow(new InlineKeyboardButton(
            '🎖 حداقل سطح نماینده: '.($needLevel > 0 ? Ui::clip((string) (ResellerLevel::whereKey($needLevel)->value('name') ?? '—'), 18) : 'بدون شرط'),
            callback_data: "pmlvl:{$p->id}",
        ));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$p->id}"));

        $context->bot->editMessageText(
            text: "💵 فروش و هزینهٔ سرور «{$p->name}»\n━━━━━━━━━━━━━━\n"
                ."قیمت حجم و زمان اضافه، اینکه چه چیزی روی این سرور فروخته یا به آن منتقل شود، و نمایشش برای مشتری.\n"
                .'وضعیت فعلی هرکدام روی همین دکمه‌ها و روی کارت پنل نوشته شده است.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    // ── How the server looks to customers (Support\PanelDisplay) ────────────────────────────

    /**
     * «🎨 نمایش برای مشتری» — the button colour and the emoji this server is picked by, in the free
     * test list and the buy list. The first row IS the button as a customer will see it.
     */
    public function display(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $current = (string) (($p->meta ?? [])['display_color'] ?? '');
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(PanelDisplay::label($p), callback_data: "paneldisp:{$p->id}", style: PanelDisplay::style($p)));
        foreach (array_chunk(PanelDisplay::COLORS, 2, true) as $pair) {
            $row = [];
            foreach ($pair as $value => $label) {
                // «none» rather than an empty segment — see CustomGatewayScreen::colors().
                $choice = $value === '' ? 'none' : $value;
                $row[] = new InlineKeyboardButton(
                    ($current === (string) $value ? '✅ ' : '').$label,
                    callback_data: "pdcolor:{$choice}:{$p->id}",
                    style: $value === '' ? null : $value,
                );
            }
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton(PanelDisplay::emoji($p) !== null ? '😀 تغییر ایموجی' : '😀 انتخاب ایموجی', callback_data: "pdemoji:{$p->id}"));
        if (! PanelDisplay::hidesEmoji($p)) {
            $kb->addRow(new InlineKeyboardButton('🚫 بدون ایموجی', callback_data: "pdemojinone:{$p->id}"));
        }
        if (PanelDisplay::emoji($p) !== null || PanelDisplay::hidesEmoji($p)) {
            $kb->addRow(new InlineKeyboardButton('🗑 برگرداندن به '.PanelDisplay::DEFAULT_EMOJI, callback_data: "pdemojiclear:{$p->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$p->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🎨 نمایش سرور برای مشتری',
                'دکمهٔ این سرور در «تست رایگان» و «خرید سرویس» با این رنگ و ایموجی نمایش داده می‌شود؛ دکمهٔ اول همین حالا پیش‌نمایش آن است.',
                '',
                Ui::field('🎨', 'رنگ', PanelDisplay::COLORS[$current] ?? PanelDisplay::COLORS['']),
                Ui::field('😀', 'ایموجی', PanelDisplay::hidesEmoji($p) ? '🚫 بدون ایموجی' : (PanelDisplay::emoji($p) ?? PanelDisplay::DEFAULT_EMOJI.' (پیش‌فرض)')),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setDisplayColor(BotContext $context, string $color, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $color = $color === 'none' ? '' : $color;
        $p = $context->tenant->panels()->find($id);
        if (! $p || ! array_key_exists($color, PanelDisplay::COLORS)) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر.', show_alert: true);

            return;
        }
        $p->update(['meta' => array_merge($p->meta ?? [], ['display_color' => $color])]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->display($context, $id);
    }

    /**
     * «🛠 رنگ دکمهٔ سرویس دلخواه» — this server's own colour for the custom-service button, where it is
     * drawn for this server. «پیش‌فرض فروشگاه» removes it: the shop-wide colour applies again.
     */
    public function customServiceColor(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $own = CustomServiceName::panelStyle($p);
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(CustomServiceName::button($context->tenant), callback_data: "pcsc:{$p->id}", style: CustomServiceName::style($context->tenant, $p)));
        foreach (array_chunk(PanelDisplay::COLORS, 2, true) as $pair) {
            $row = [];
            foreach ($pair as $value => $label) {
                $choice = $value === '' ? 'none' : $value;
                $selected = $value === '' ? $own === null : $own === $value;
                $row[] = new InlineKeyboardButton(
                    ($selected ? '✅ ' : '').$label,
                    callback_data: "pcscs:{$choice}:{$p->id}",
                    style: $value === '' ? null : $value,
                );
            }
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton(($own === false ? '✅ ' : '').'♻️ پیش‌فرض فروشگاه', callback_data: "pcscs:shop:{$p->id}"));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "panelsale:{$p->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🛠 رنگ دکمهٔ «'.CustomServiceName::of($context->tenant).'»',
                'جایی که این دکمه برای این سرور نمایش داده می‌شود (مثلاً کنار لوکیشن‌های آن)، با رنگ زیر دیده می‌شود. دکمهٔ اول پیش‌نمایش است.',
                '',
                Ui::field('🎨', 'رنگ این سرور', $own === false ? 'پیش‌فرض فروشگاه' : ($own === null ? PanelDisplay::COLORS[''] : (PanelDisplay::COLORS[$own] ?? $own))),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function setCustomServiceColor(BotContext $context, string $color, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        $valid = $color === 'shop' || $color === 'none' || (isset(PanelDisplay::COLORS[$color]) && $color !== '');
        if (! $p || ! $valid) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر.', show_alert: true);

            return;
        }
        $meta = $p->meta ?? [];
        if ($color === 'shop') {
            unset($meta[CustomServiceName::PANEL_STYLE_KEY]);
        } else {
            $meta[CustomServiceName::PANEL_STYLE_KEY] = $color;
        }
        $p->update(['meta' => $meta]);
        $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
        $this->customServiceColor($context, $id);
    }

    public function askDisplayEmoji(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! $context->tenant->panels()->whereKey($id)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $this->wizard->arm($context->user(), "pdemojiset:{$id}");
        $context->bot->editMessageText(
            text: "😀 یک ایموجی برای دکمهٔ این سرور بفرستید (مثلاً 🇩🇪 یا ⚡️).\nایموجی پریمیوم هم پذیرفته است.",
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `pdemojiset:{id}` (KEYED_PREMIUM): a premium emoji arrives as its tag. */
    public function saveDisplayEmoji(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find((int) $payload);
        if (! $p) {
            $context->bot->sendMessage(text: 'پنل یافت نشد.', reply_markup: $this->backTo('admin:panels'));

            return;
        }
        $value = trim($value);
        if (! PanelDisplay::validEmoji($value)) {
            $this->reask($context, $admin, "pdemojiset:{$p->id}", '❌ فقط یک ایموجی بفرستید (بدون متن):');

            return;
        }
        $p->update(['meta' => array_merge($p->meta ?? [], ['display_emoji' => mb_substr($value, 0, 120)])]);

        $context->bot->sendMessage(
            text: '✅ ایموجی ذخیره شد: '.PanelDisplay::label($p->fresh()),
            reply_markup: $this->backTo("paneldisp:{$p->id}", '🔙 بازگشت'),
        );
    }

    /** «🚫 بدون ایموجی»: the server's button shows its name alone. */
    public function hideDisplayEmoji(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $p->update(['meta' => array_merge($p->meta ?? [], ['display_emoji' => PanelDisplay::NO_EMOJI])]);
        $context->bot->answerCallbackQuery(text: 'ایموجی دکمه حذف شد ✅');
        $this->display($context, $id);
    }

    public function clearDisplayEmoji(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if ($p) {
            $meta = $p->meta ?? [];
            unset($meta['display_emoji']);
            $p->update(['meta' => $meta]);
        }
        $context->bot->answerCallbackQuery(text: 'ایموجی برداشته شد.');
        $this->display($context, $id);
    }

    /**
     * The set-once switches, off the main panel screen: audience, TLS verification, the all-locations
     * fan-out and the per-panel delivery overrides.
     *
     * Each line says what the setting does, because none of these are self-evident from a label and
     * getting them wrong is quiet: an audience nobody matches, a TLS check that blocks a self-signed
     * panel, a delivery override that sends a customer nothing.
     */
    public function advanced(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $audienceLabels = ['all' => 'همه', 'reseller' => 'نماینده', 'customer' => 'مشتری'];
        $meta = $p->meta ?? [];
        $trialOn = TrialPolicy::allowsPanel($this->source($context), (int) $p->id);
        // What a test on THIS server gives, when the seller has set it apart from the shop default.
        // A licence-limited panel that may only hand out 200 MB is a fact about the panel, so it is
        // reachable from the panel as well as from the trial section.
        $trialQuota = null;
        if (TrialPolicy::panelDiffers($p)) {
            $own = TrialPolicy::forPanel($this->source($context), $p);
            $trialQuota = Ui::gb($own['gb']).' گیگ · '.Ui::duration($own['days'], $own['hours']);
        }
        $renew = RenewMode::of($p);
        $dmode = $context->tenant->branding['delivery_mode'] ?? 'both';
        $delOverride = array_key_exists('send_sub', $meta) || array_key_exists('send_config', $meta);
        $subOn = $delOverride ? (bool) ($meta['send_sub'] ?? true) : in_array($dmode, ['sublink', 'both'], true);
        $cfgOn = $delOverride ? (bool) ($meta['send_config'] ?? true) : in_array($dmode, ['configs', 'both'], true);

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(
                '👥 دسترسی: '.($audienceLabels[$p->audience] ?? $p->audience),
                callback_data: "panelaud:{$p->id}",
            ))
            ->addRow(new InlineKeyboardButton(
                ($meta['verify_tls'] ?? true) ? '🔐 بررسی SSL: روشن' : '🔓 بررسی SSL: خاموش',
                callback_data: "panelverify:{$p->id}",
            ));
        $proxy = (string) ($meta['proxy'] ?? '');
        $kb->addRow(...array_filter([
            new InlineKeyboardButton('✏️ پروکسی', callback_data: "peset:proxy:{$p->id}"),
            $proxy !== '' ? new InlineKeyboardButton('🗑 حذف پروکسی', callback_data: "panelproxyclear:{$p->id}") : null,
        ]));

        if (ConnectAddress::applies($p)) {
            $host = ConnectAddress::of($p);
            $kb->addRow(...array_filter([
                new InlineKeyboardButton('🌐 آدرس سرور: '.($host !== null ? Ui::label($host, 28) : 'ثبت نشده'), callback_data: "peset:host:{$p->id}"),
                $host !== null ? new InlineKeyboardButton('🗑', callback_data: "panelhostclear:{$p->id}") : null,
            ]));
        }

        if ($p->supportsAllNodes()) {
            $kb->addRow(new InlineKeyboardButton(
                '📡 لوکیشن سرویس: '.InboundMode::summary($p),
                callback_data: "panelallib:{$p->id}",
            ));
        }
        if (PanelServiceSync::locationsSupported($p)) {
            $kb->addRow(new InlineKeyboardButton(
                (PanelServiceSync::autoEnabled($p) ? '🟢' : '🔴').' تیک تازهٔ پلن → سرویس‌های فعلی',
                callback_data: "panelautoloc:{$p->id}",
            ));
            $kb->addRow(new InlineKeyboardButton(
                (PanelServiceSync::autoDetachEnabled($p) ? '🟢' : '🔴').' برداشتن تیک پلن → سرویس‌های فعلی',
                callback_data: "panelautodet:{$p->id}",
            ));
        }
        if (ClientGroup::supports($p)) {
            $kb->addRow(new InlineKeyboardButton(
                '🏷 گروه کاربری: '.(ClientGroup::nameFor($p) !== null ? Ui::label((string) ClientGroup::nameFor($p), 28) : 'خاموش'),
                callback_data: "panelgrp:{$p->id}",
            ));
        }

        $kb->addRow(
            new InlineKeyboardButton(($subOn ? '🟢' : '🔴').' ارسال ساب', callback_data: "panelsub:{$p->id}"),
            new InlineKeyboardButton(($cfgOn ? '🟢' : '🔴').' ارسال کانفیگ', callback_data: "panelcfg:{$p->id}"),
        );
        // Two switches, kept apart on purpose — see the text below.
        $kb->addRow(
            new InlineKeyboardButton(($p->sellsInShop() ? '🟢' : '🔴').' نمایش در فروشگاه', callback_data: "panelshop:{$p->id}"),
            new InlineKeyboardButton(($trialOn ? '🟢' : '🔴').' تست از این پنل', callback_data: "paneltrial:{$p->id}"),
        );
        $kb->addRow(new InlineKeyboardButton(
            '📉 سهمیهٔ فروش: '.self::quotaLabel($p),
            callback_data: "panelquota:{$p->id}",
        ));
        $kb->addRow(new InlineKeyboardButton(
            '🔄 نوع تمدید: '.RenewMode::label($renew),
            callback_data: "panelrenew:{$p->id}",
        ));
        if (NextPlanRenewal::supported($p)) {
            $kb->addRow(new InlineKeyboardButton(
                '🗓 تمدید رزروی: '.NextPlanRenewal::label(NextPlanRenewal::of($p)),
                callback_data: "panelnext:{$p->id}",
            ));
        }
        if (DeviceMode::supported($p)) {
            $kb->addRow(new InlineKeyboardButton(
                '📱 محدودیت دستگاه: '.DeviceMode::label(DeviceMode::of($p)),
                callback_data: "paneldev:{$p->id}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$p->id}"));

        $context->bot->editMessageText(
            text: "⚙️ تنظیمات پیشرفتهٔ پنل «{$p->name}»\n━━━━━━━━━━━━━━\n"
                .'👥 دسترسی: '.($audienceLabels[$p->audience] ?? $p->audience)." — چه کسی می‌تواند از این پنل بخرد.\n"
                .'🔐 بررسی SSL: '.(($meta['verify_tls'] ?? true) ? '🟢 روشن' : '🔴 خاموش')
                ." — اگر گواهی پنل self-signed است، خاموش کنید.\n"
                .'🌐 پروکسی: '.($proxy === '' ? 'ندارد (اتصال مستقیم)' : self::proxyLabel($proxy))
                ." — اگر پنل از سرور ربات در دسترس نیست، درخواست‌ها از این پروکسی می‌روند.\n"
                .($p->supportsAllNodes()
                    ? '📡 لوکیشن سرویس: '.InboundMode::summary($p)
                        .' — '.InboundMode::help(InboundMode::of($p))."\n"
                    : '')
                .(PanelServiceSync::locationsSupported($p)
                    ? '🔄 تیک تازهٔ پلن → سرویس‌های فعلی: '.(PanelServiceSync::autoEnabled($p) ? '🟢 روشن' : '🔴 خاموش')
                        ." — روشن باشد، لوکیشنی که روی پلن تیک می‌زنید ظرف ۲ دقیقه به سرویس‌های قبلیِ همان پلن هم اضافه می‌شود (مثل گروه در پاسارگارد).\n"
                        .'🧹 برداشتن تیک پلن → سرویس‌های فعلی: '.(PanelServiceSync::autoDetachEnabled($p) ? '🟢 روشن' : '🔴 خاموش')
                        ." — روشن باشد، تیکی که از پلن برمی‌دارید ظرف ۲ دقیقه از سرویس‌های قبلیِ همان پلن هم برداشته می‌شود و سرویس‌ها با تیک‌های پلن یکی می‌شوند. سرویسی بدون لوکیشن نمی‌ماند.\n"
                    : '')
                .(ClientGroup::supports($p)
                    ? '🏷 گروه کاربری: '.(ClientGroup::nameFor($p) ?? 'خاموش')
                        ." — کلاینت‌های این سرور در پنل با این گروه ساخته می‌شوند تا از هم جدا شوند.\n"
                    : '')
                .'📤 تحویل: ساب '.($subOn ? '🟢' : '🔴').' · کانفیگ '.($cfgOn ? '🟢' : '🔴')
                .($delOverride ? " (اختصاصی این پنل)\n" : " (پیش‌فرض ربات)\n")
                .'🏪 نمایش در فروشگاه: '.($p->sellsInShop() ? '🟢 روشن' : '🔴 خاموش')
                ." — خاموش باشد، این پنل به مشتری فروخته نمی‌شود؛ سرویس‌های فعلی رویش کار می‌کنند.\n"
                .'🎁 تست از این پنل: '.($trialOn ? '🟢 روشن' : '🔴 خاموش')
                ." — مستقل از فروشگاه. پنلی که لایسنس یوزری دارد را خاموش کنید تا تست رویش ساخته نشود.\n"
                .'🎁 سهمیهٔ تست: '.($trialQuota ?? 'پیش‌فرض فروشگاه')
                ." — می‌توانید به این سرور حجم و مدت تست جداگانه بدهید.\n"
                .'📉 سهمیهٔ فروش: '.self::quotaLabel($p)
                ." — حجمی که مجازید روی این سرور بفروشید؛ با تمام‌شدنش، سرور از فروشگاه و از تست رایگان پنهان می‌شود.\n"
                .'🔄 نوع تمدید: '.RenewMode::label($renew).' — '.RenewMode::help($renew)."\n"
                .(NextPlanRenewal::supported($p)
                    ? '🗓 تمدید رزروی: '.NextPlanRenewal::label(NextPlanRenewal::of($p))
                        .' — '.NextPlanRenewal::help(NextPlanRenewal::of($p))."\n"
                    : '')
                .(DeviceMode::supported($p)
                    ? '📱 محدودیت دستگاه: '.DeviceMode::label(DeviceMode::of($p))
                        .' — '.DeviceMode::help(DeviceMode::of($p))."\n"
                    : '')

                ."\nبرای تغییر، روی هرکدام بزنید:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «🔄 تیک تازهٔ پلن → سرویس‌های فعلی» — see PanelServiceSync::schedule(). */
    public function toggleAutoLocations(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $on = ! PanelServiceSync::autoEnabled($p);
        $p->update(['meta' => array_merge($p->meta ?? [], [PanelServiceSync::AUTO => $on])]);
        AuditLog::record($context->tenant->id, 'panel.location_autosync', $context->telegramId(), $p, ['on' => $on]);
        $context->bot->answerCallbackQuery(text: $on
            ? 'روشن شد: تیک تازه به سرویس‌های فعلی همان پلن هم اضافه می‌شود.'
            : 'خاموش شد: تیک تازه فقط برای فروش‌های جدید است.');
        $this->advanced($context, $id);
    }

    /** «🧹 برداشتن تیک پلن → سرویس‌های فعلی» — see PanelServiceSync::scheduleRemoval(). */
    public function toggleAutoDetach(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p || ! PanelServiceSync::locationsSupported($p)) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد یا از این قابلیت پشتیبانی نمی‌کند.', show_alert: true);

            return;
        }

        $on = ! PanelServiceSync::autoDetachEnabled($p);
        $p->update(['meta' => array_merge($p->meta ?? [], [PanelServiceSync::AUTO_DETACH => $on])]);
        AuditLog::record($context->tenant->id, 'panel.location_autodetach', $context->telegramId(), $p, ['on' => $on]);
        $context->bot->answerCallbackQuery(text: $on
            ? 'روشن شد: از این به بعد تیکی که از پلن برمی‌دارید، ۲ دقیقه بعد از سرویس‌های فعلی همان پلن هم برداشته می‌شود.'
            : 'خاموش شد: برداشتن تیک فقط فروش‌های جدید را عوض می‌کند.', show_alert: $on);
        $this->advanced($context, $id);
    }

    /**
     * «🏷 گروه کاربری» — which label this server's clients carry on the panel, and the way to give it
     * to the ones sold before. See ClientGroup.
     */
    public function groupSettings(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p || ! ClientGroup::supports($p)) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $name = ClientGroup::nameFor($p);
        $kb = new InlineKeyboardMarkup;
        if ($name !== null) {
            $kb->addRow(new InlineKeyboardButton('✏️ تغییر نام گروه', callback_data: "peset:group:{$p->id}"));
            $kb->addRow(new InlineKeyboardButton('🔗 گروه دادن به کلاینت‌های قبلی', callback_data: "svcsync:{$p->id}"));
        }
        $kb->addRow(new InlineKeyboardButton(
            $name !== null ? '🔴 خاموش کردن گروه کاربری' : '🟢 روشن کردن گروه کاربری',
            callback_data: "panelgrptog:{$p->id}",
        ));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('🏷 گروه کاربری کلاینت‌ها در پنل',
                'هر کلاینتی که ربات روی سرور «'.Ui::label((string) $p->name, 32).'» می‌سازد، در پنل 3x-ui این گروه را می‌گیرد؛ این‌طوری وقتی چند سرورِ ربات (مثلاً حجمی و نامحدود) روی یک پنل‌اند، کلاینت‌هایشان در خود پنل از هم جدا می‌شوند.',
                '',
                $name !== null
                    ? '🟢 گروه: «'.$name.'»'.(ClientGroup::isCustom($p) ? '' : ' (همان نام سرور در ربات)')
                    : '🔴 خاموش — کلاینت‌های جدید گروهی نمی‌گیرند.',
                '',
                'کلاینت‌های قبلی با «🔗 گروه دادن به کلاینت‌های قبلی» گروه می‌گیرند. کلاینتی که خودتان در پنل گروه دیگری به آن داده‌اید دست نمی‌خورد.',
                'گروه کاربری از نسخهٔ 3.4 پنل 3x-ui به بعد وجود دارد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleGroup(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p || ! ClientGroup::supports($p)) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Back on = the server's name again; a custom name typed earlier is not resurrected.
        $p->update(['meta' => ClientGroup::metaAfter($p, ClientGroup::enabled($p) ? false : null)]);
        $p->refresh();
        AuditLog::record($context->tenant->id, 'panel.client_group_set', $context->telegramId(), $p, ['group' => ClientGroup::nameFor($p)]);
        $this->groupSettings($context, $id);
    }

    /** After «✏️ تغییر نام گروه»: what changed, and the one-tap way to carry the clients across. */
    private function groupSaved(BotContext $context, Panel $panel): void
    {
        $name = ClientGroup::nameFor($panel);
        $kb = new InlineKeyboardMarkup;
        if ($name !== null && PanelServiceSync::groupsSupported($panel)) {
            $kb->addRow(new InlineKeyboardButton('🔗 اعمال روی کلاینت‌های قبلی', callback_data: "svcsync:{$panel->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "panelgrp:{$panel->id}"));

        $context->bot->sendMessage(
            text: '✅ گروه کاربری کلاینت‌های جدید این سرور: «'.($name ?? '—')."»\n"
                .'کلاینت‌های قبلی (از جمله آن‌هایی که نام قبلی گروه را دارند) با «🔗 اعمال روی کلاینت‌های قبلی» منتقل می‌شوند.',
            reply_markup: $kb,
        );
    }

    /** «socks5://•••@1.2.3.4:1080» — where a proxy is, never its username or password. */
    private static function proxyLabel(string $proxy): string
    {
        $parts = parse_url($proxy) ?: [];

        return ($parts['scheme'] ?? '').'://'.(isset($parts['user']) ? '•••@' : '')
            .($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** «🗑» beside «🌐 آدرس سرور» — back to a credentials message with no address line. */
    public function clearHost(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! ConnectAddress::applies($p)) {
            $context->bot->answerCallbackQuery(text: 'این پنل آدرس سرور اتصال ندارد.', show_alert: true);

            return;
        }

        $meta = $p->meta ?? [];
        if (array_key_exists(ConnectAddress::KEY, $meta)) {
            unset($meta[ConnectAddress::KEY]);
            $p->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.connect_host_cleared', $context->telegramId(), $p);
        }

        $context->bot->answerCallbackQuery(text: 'آدرس سرور پاک شد.');
        $this->advanced($context, $id);
    }

    /** «🗑 حذف پروکسی» — back to connecting to the panel directly. */
    public function clearProxy(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $meta = $p->meta ?? [];
        if (array_key_exists('proxy', $meta)) {
            unset($meta['proxy']);
            $p->update(['meta' => $meta]);
            AuditLog::record($context->tenant->id, 'panel.proxy_removed', $context->telegramId(), $p);
        }

        $context->bot->answerCallbackQuery(text: 'پروکسی حذف شد؛ اتصال به این پنل مستقیم است.');
        $this->advanced($context, $id);
    }

    /** «۵۰۰ گیگ · ۱۲۰ فروخته‌شده» / «نامحدود» — the same phrase on the button and in the text. */
    private static function quotaLabel(Panel $p): string
    {
        $limit = PanelQuota::limitGb($p);

        if ($limit === null) {
            return 'نامحدود';
        }

        return Ui::gb($limit).' گیگ · '.Ui::gb(PanelQuota::soldGb($p)).' فروخته‌شده'
            .(PanelQuota::exhausted($p) ? ' ⛔️' : '');
    }

    /**
     * «چقدر اجازه داریم روی این سرور حجم بفروشیم» — the panel's own sellable-volume ceiling.
     *
     * A shop that rents capacity on somebody else's box has bought a finite traffic package on it, and
     * the bot had no idea. It kept selling and kept handing out free tests until the upstream cut the
     * seller off mid-month, with paying customers on the server. The only lever was «نمایش در فروشگاه»,
     * switched off by hand at whatever moment the seller happened to notice.
     *
     * Its own screen rather than another row of buttons on «تنظیمات پیشرفته», because it is the one
     * setting here that has a RUNNING FIGURE beside it: the ceiling is set once and the meter is what
     * the seller comes back to look at. The two live together, and the reset — the thing they press
     * when they buy more capacity — has to be next to the number that made them press it.
     */
    public function quota(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $limit = PanelQuota::limitGb($p);
        $sold = PanelQuota::soldGb($p);
        $remaining = PanelQuota::remainingGb($p);

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✏️ تعیین سهمیه', callback_data: "peset:quota:{$p->id}"));

        if ($limit !== null) {
            $kb->addRow(new InlineKeyboardButton('♾ برداشتن سهمیه', callback_data: "panelqclear:{$p->id}"));
        }
        if ($sold > 0) {
            $kb->addRow(new InlineKeyboardButton('♻️ صفر کردن مصرف', callback_data: "panelqresetask:{$p->id}"));
        }

        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $lines = [
            '🖥 سرور: '.Ui::label((string) $p->name, 32),
            Ui::field('📦', 'سهمیهٔ فروش', $limit === null ? 'نامحدود' : Ui::gb($limit).' گیگ'),
            Ui::field('📤', 'فروخته‌شده', Ui::gb($sold).' گیگ'),
        ];
        if ($remaining !== null) {
            $lines[] = Ui::field('🧮', 'باقی‌مانده', Ui::gb($remaining).' گیگ');
        }
        $lines[] = '';
        $lines[] = PanelQuota::exhausted($p)
            ? '⛔️ سهمیه تمام شده است: این سرور در فروشگاه و در تست رایگان نمایش داده نمی‌شود. سرویس‌های فعلی رویش دست‌نخورده کار می‌کنند.'
            : ($limit === null
                ? 'اگر روی این سرور حجم محدودی خریده‌اید، سهمیه را تعیین کنید تا فروش پس از اتمام آن خودکار متوقف شود.'
                : 'با اتمام سهمیه، این سرور خودکار از فروشگاه و از تست رایگان پنهان می‌شود.');
        $lines[] = 'شمارنده حجمِ تحویل‌داده‌شده را می‌شمارد — خرید، تست، شارژ حجم و تمدید. اگر حجم تازه خریده‌اید، «♻️ صفر کردن مصرف» را بزنید.';

        $context->bot->editMessageText(text: Ui::screen('📉 سهمیهٔ فروش', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Back to «no ceiling» — one tap, because it can only ever ALLOW more selling. */
    public function clearQuota(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $p->update(['sale_quota_gb' => null]);
        $context->bot->answerCallbackQuery(text: 'سهمیهٔ فروش این سرور برداشته شد ✅');
        $this->quota($context, $id);
    }

    /**
     * Zeroing the meter is confirmed, because it RE-OPENS a server the bot has closed.
     *
     * A mis-tap here puts a spent panel back in the shop and back in the free-test menu, and the
     * seller finds out the way they found out before this feature existed.
     */
    public function confirmQuotaReset(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "♻️ صفر کردن مصرف «{$p->name}»؟\n".Ui::RULE."\n"
                .'شمارنده از '.Ui::gb(PanelQuota::soldGb($p))." گیگ به صفر برمی‌گردد.\n"
                .'این کار را وقتی بزنید که واقعاً حجم تازه خریده‌اید — وگرنه فروش روی سروری ادامه پیدا می‌کند که حجمش تمام شده است.',
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('✅ بله، صفر کن', callback_data: "panelqreset:{$p->id}"),
                new InlineKeyboardButton('❌ انصراف', callback_data: "panelquota:{$p->id}"),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function resetQuota(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        PanelQuota::reset($p);
        $context->bot->answerCallbackQuery(text: 'شمارندهٔ مصرف صفر شد ✅');
        $this->quota($context, $id);
    }

    /**
     * WHAT a renewal does on this panel — the list, with the current choice ticked.
     *
     * A list of four modes rather than a cycling toggle, because they are not on a scale: a shop
     * picks one and then never thinks about it again, and a toggle would make them tap through
     * «فقط زمان» — which is a live setting, not a step on the way somewhere — to reach «افزودن».
     * Each line says what the mode DOES, since none of the four is self-evident from its name and
     * getting it wrong is quiet: the customer pays, the panel is written, and the wrong half of
     * their service comes back.
     */
    public function renewModes(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $current = RenewMode::of($p);
        $kb = new InlineKeyboardMarkup;
        $lines = ["🔄 نوع تمدید پنل «{$p->name}»", '━━━━━━━━━━━━━━'];
        foreach (RenewMode::MODES as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(
                ($mode === $current ? '✅ ' : '⬜️ ').$label,
                callback_data: "panelrenewset:{$p->id}:{$mode}",
            ));
            $lines[] = ($mode === $current ? '✅ ' : '• ').$label.' — '.RenewMode::help($mode);
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $lines[] = '';
        // The worked example, because the labels alone left one question open and it is the question
        // that decides how much time a paying customer gets: «۱۰ روز مونده... ۴۰ روز میشه یا ۳۰ روز؟»
        $lines[] = RenewMode::EXAMPLE;
        $lines[] = '';
        $lines[] = 'این تنظیم فقط روی تمدید سرویس‌های همین پنل اثر دارد و پنل‌های دیگر جدا تنظیم می‌شوند.';
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setRenewMode(BotContext $context, int $id, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // An unknown mode is a stale button from an older keyboard, not something to write: storing
        // it would have every renewal on the panel silently fall back to the default instead.
        if (! RenewMode::save($p, $mode)) {
            $context->bot->answerCallbackQuery(text: 'این گزینه شناخته نشد؛ یکی از موارد روی صفحه را بزنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'نوع تمدید: '.RenewMode::label($mode).' ✅');
        $this->renewModes($context, $id);
    }

    /** «🟢 فعال» / «🟡 فعال نشده (بررسی دوره‌ای)» for the panel card. */
    private function webhookLabel(Panel $p): string
    {
        return WgPanelWebhooks::active($p)
            ? '🟢 فعال'
            : '🟡 غیرفعال — هشدارها با بررسی دوره‌ای ارسال می‌شوند';
    }

    /**
     * `pwh:{id}` — «🔔 اعلان لحظه‌ای»: what it is, whether it is on, and how to turn it on or retry.
     *
     * A panel added before the feature (or whose key lacked the `webhooks` permission) gets here from
     * the panel card. Registering is a call to the panel, so it runs as a job and answers in a message.
     */
    public function webhook(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->where('type', 'wgpanel')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $active = WgPanelWebhooks::active($p);
        $status = WgPanelWebhooks::status($p);
        $text = "🔔 اعلان لحظهٔ پنل «{$p->name}»\n━━━━━━━━━━━━━━\n"
            ."به‌جای اینکه ربات هر چند دقیقه پنل را بررسی کند، خود پنل همان لحظه خبر می‌دهد: ۸۰٪ حجم، تمام‌شدن حجم، نزدیک‌شدن انقضا، انقضا و غیرفعال‌شدن توسط مدیر پنل. مشتری فقط یک بار پیام می‌گیرد.\n\n"
            .'وضعیت: '.$this->webhookLabel($p)."\n\n"
            .($active ? '' : (WgPanelWebhooks::hint($status) ?? 'برای فعال‌سازی «ثبت روی پنل» را بزنید. اگر کلید API دسترسی «webhooks» ندارد، آن را در صفحهٔ «کلیدهای API» پنل اضافه کنید.')."\n");

        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton(
            $active ? '🔄 ثبت دوباره' : ($status === null ? '✅ ثبت روی پنل' : '🔄 تلاش مجدد'),
            callback_data: "pwhgo:{$p->id}",
        ));
        if (WgPanelWebhooks::webhookId($p) !== null) {
            $kb->addRow(new InlineKeyboardButton('🗑 غیرفعال‌کردن اعلان لحظه‌ای', callback_data: "pwhask:{$p->id}"));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$p->id}"));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** `pwhgo:{id}` — register (or repair) the webhook now. */
    public function webhookRegister(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->where('type', 'wgpanel')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        RegisterWgPanelWebhookJob::dispatch($p->id, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(
            text: "⏳ در حال ثبت اعلان لحظه‌ای روی «{$p->name}»…\n\nنتیجه را در پیام بعدی برایتان می‌فرستیم.",
            show_alert: true,
        );
    }

    /** `pwhask:{id}` — «are you sure?» before the webhook is taken off the panel. */
    public function webhookAskOff(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->where('type', 'wgpanel')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "🗑 اعلان لحظه‌ای «{$p->name}» غیرفعال شود؟\n\nوب‌هوک از روی پنل وایرگارد برداشته می‌شود و هشدار حجم و انقضا فقط با بررسی دوره‌ای (هر چند دقیقه) ارسال می‌شود. هر وقت خواستید دوباره ثبتش کنید.",
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('✅ بله، غیرفعال شود', callback_data: "pwhoff:{$p->id}"))
                ->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: "pwh:{$p->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** `pwhoff:{id}` — take the webhook off the panel; alerts go back to the periodic check alone. */
    public function webhookOff(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->where('type', 'wgpanel')->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $removed = app(WgPanelWebhooks::class)->unregister($p);
        $context->bot->answerCallbackQuery(
            text: $removed
                ? 'اعلان لحظه‌ای غیرفعال شد؛ هشدارها فقط با بررسی دوره‌ای ارسال می‌شوند.'
                : 'پنل در دسترس نبود و اعلان حذف نشد. چند دقیقه بعد دوباره امتحان کنید.',
            show_alert: true,
        );
        $this->webhook($context, $id);
    }

    public function test(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // The admin's quota is re-read on every test, queued: an owner who has just had it raised
        // taps «تست اتصال» to reopen sales now rather than at the next fifteen-minute read.
        if (PanelAdminLimits::supports($p)) {
            RefreshPanelAdminLimitsJob::dispatch($p->id);
        }

        // Serve the reading bot:monitor-panels already took, rather than probing here.
        //
        // Probing inline held the webhook request for up to the adapter's 15-second timeout, which is
        // long enough for Telegram to expire the callback query — so a panel that answered fine could
        // still show the admin a spinner and then an error — and long enough for Telegram to
        // re-deliver the update and probe the panel twice. The monitor runs every five minutes and
        // writes what it finds onto the panel, so the answer is almost always already here.
        $health = is_array($p->health) ? $p->health : [];
        $takenAt = $p->last_health_at;

        if ($takenAt && $takenAt->gt(now()->subMinutes(self::HEALTH_FRESH_MINUTES)) && $health !== []) {
            $latency = (int) ($health['latencyMs'] ?? 0);
            $context->bot->answerCallbackQuery(
                text: ($health['reachable'] ?? false)
                    ? '✅ متصل'.($latency > 0 ? " ({$latency}ms)" : '').' · '.$takenAt->diffForHumans()
                    : '❌ در دسترس نیست · '.$takenAt->diffForHumans()."\n".(string) ($health['error'] ?? ''),
                show_alert: true,
            );

            return;
        }

        // Nothing recent enough to trust. Kick off the same check the monitor runs and let them look
        // again in a moment — the job writes onto the panel, so the next tap reads the result.
        //
        // `onDemand`, because the admin is standing here asking: a shop with «📡 مانیتورینگ پنل»
        // switched off has no five-minute tick to produce a reading, and without this the button
        // promised one that never came.
        CheckPanelHealthJob::dispatch($p->id, onDemand: true);
        $context->bot->answerCallbackQuery(
            text: "⏳ در حال بررسی اتصال…\n\nچند لحظه بعد دوباره «تست اتصال» را بزنید تا نتیجه را ببینید.",
            show_alert: true,
        );
    }

    public function rediscover(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // A node sync is several sequential calls to the panel, each with its own timeout — far too
        // long to hold a webhook request open. Acknowledge the tap now; the job reports back.
        SyncPanelNodesJob::dispatch($p->id, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(
            text: "⏳ همگام‌سازی لوکیشن‌های «{$p->name}» شروع شد.\n\nنتیجه را در پیام بعدی برایتان می‌فرستیم.",
            show_alert: true,
        );
    }

    public function toggle(BotContext $context, int $id, ?string $to = null): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if ($p = $context->tenant->panels()->find($id)) {
            $target = match ($to) {
                'on' => 'active',
                'off' => 'disabled',
                default => null,
            };
            if ($target === null) {
                $context->bot->answerCallbackQuery(text: 'این دکمه قدیمی بود و کاری نکرد. وضعیت فعلی پنل را ببینید و دوباره بزنید.', show_alert: true);
                $this->detail($context, $id);

                return;
            }
            // Already there — a double tap, or a second admin's older card. Nothing to change.
            if ($target === 'disabled' ? $p->status !== 'active' : $p->status === 'active') {
                $context->bot->answerCallbackQuery(text: $p->status === 'active' ? 'این پنل همین حالا فعال است.' : 'این پنل همین حالا غیرفعال است.');
                $this->detail($context, $id);

                return;
            }
            $p->update(['status' => $target]);
            AuditLog::record($context->tenant->id, 'panel.status', $context->telegramId(), $p, ['to' => $target, 'via' => 'bot']);
            $context->bot->answerCallbackQuery(text: $p->status === 'active' ? 'فعال شد ✅' : 'غیرفعال شد');
            $this->detail($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    public function cycleAudience(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if ($p = $context->tenant->panels()->find($id)) {
            $next = ['all' => 'reseller', 'reseller' => 'customer', 'customer' => 'all'];
            $p->update(['audience' => $next[$p->audience] ?? 'all']);
            $context->bot->answerCallbackQuery(text: 'دسترسی تغییر کرد ✅');
            $this->advanced($context, $id);   // these switches live there now
        } else {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /** Toggle whether new clients are attached to EVERY inbound on the panel (3x-ui / Marzban). */
    public function toggleAllInbounds(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if ($p = $context->tenant->panels()->find($id)) {
            // The button is hidden for panels that cannot fan out, but the callback_data can be
            // sent directly — and a flag set here would promise multi-node coverage the panel
            // refuses (x-ui علیرضا rejects the same client on a second inbound outright).
            if (! $p->supportsAllNodes()) {
                $context->bot->answerCallbackQuery(text: 'این پنل ساخت یک کاربر روی چند لوکیشن را پشتیبانی نمی‌کند.', show_alert: true);

                return;
            }
            $this->inboundModes($context, $id);
        } else {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /**
     * WHICH locations a service on this panel is built on — the list, with the current choice ticked.
     *
     * A picker rather than the boolean it replaces, because the boolean could only say «one» or
     * «all of them» and the answer a seller means is usually «the ones I ticked on the plan». See
     * InboundMode for the two reports that produced it.
     */
    public function inboundModes(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! $p->supportsAllNodes()) {
            $context->bot->answerCallbackQuery(text: 'این پنل ساخت یک کاربر روی چند لوکیشن را پشتیبانی نمی‌کند.', show_alert: true);

            return;
        }

        $current = InboundMode::of($p);
        $modes = InboundMode::MODES;
        $kb = new InlineKeyboardMarkup;
        foreach ($modes as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(
                ($mode === $current ? '✅ ' : '').$label,
                // The seller's own two need something chosen first, so they open their screen
                // (PanelPlacementScreen) rather than switching on empty.
                callback_data: match ($mode) {
                    InboundMode::FIXED => "panelpin:{$p->id}",
                    InboundMode::TEMPLATE => "paneltpl:{$p->id}",
                    default => "panelallibset:{$p->id}:{$mode}",
                },
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $lines = [];
        foreach ($modes as $mode => $label) {
            $lines[] = $label.' — '.InboundMode::help($mode);
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '📡 لوکیشن سرویس‌های پنل «'.Ui::label((string) $p->name, 24).'»',
                ...$lines,
                ...['', InboundMode::exampleFor($p)],
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Store the chosen mode. Rejects anything not in the table rather than writing a dead value. */
    public function setInboundMode(BotContext $context, int $id, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // A seller's own placement is chosen on its screen, which has the picks / the template it needs.
        if ($mode === InboundMode::FIXED) {
            app(PanelPlacementScreen::class)->pinned($context, $id);

            return;
        }
        if ($mode === InboundMode::TEMPLATE) {
            app(PanelPlacementScreen::class)->template($context, $id);

            return;
        }

        if (! InboundMode::save($p, $mode)) {
            $context->bot->answerCallbackQuery(text: 'این گزینه معتبر نیست.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'ثبت شد ✅');
        $this->inboundModes($context, $id);
    }

    /** Toggle TLS-certificate verification for this panel (turn OFF for self-signed panels). */
    public function toggleVerifyTls(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if ($p = $context->tenant->panels()->find($id)) {
            $meta = $p->meta ?? [];
            $meta['verify_tls'] = ! ($meta['verify_tls'] ?? true);
            $p->update(['meta' => $meta]);
            $context->bot->answerCallbackQuery(text: $meta['verify_tls'] ? 'بررسی SSL روشن شد 🔐' : 'بررسی SSL خاموش شد (self-signed) 🔓');
            $this->advanced($context, $id);   // these switches live there now
        } else {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /**
     * «🆕 فقط مشتری‌های جدید» on and off. On: from this moment only people who join the bot are offered
     * the server; everyone already there — customers and users who never bought — no longer sees it.
     * Services already on the server keep renewing there.
     */
    public function toggleNewCustomers(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $on = PanelNewCustomers::set($p, ! PanelNewCustomers::restricted($p));
        AuditLog::record($context->tenant->id, 'panel.new_customers_only', (int) $context->bot->userId(), $p, [
            'on' => $on,
            'since' => PanelNewCustomers::since($p)?->toIso8601String(),
        ]);

        $context->bot->answerCallbackQuery(
            text: $on
                ? 'از همین حالا فقط کاربرانی که تازه وارد ربات می‌شوند این پنل را می‌بینند. سرویس‌های فعلی روی این پنل مثل قبل تمدید می‌شوند.'
                : 'این پنل دوباره به همه نمایش داده می‌شود ✅',
            show_alert: $on,
        );
        $this->sale($context, $id);
    }

    /**
     * «🎯 ویژهٔ خرید اول» on and off. On: from this moment, someone who joins the bot and has not bought
     * yet is offered only this server; after their first purchase they are offered every server. Old
     * members keep seeing every server, this one included. Switching it on switches
     * «🆕 فقط مشتری‌های جدید» off on this server.
     */
    public function toggleFirstPurchase(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $on = PanelFirstPurchase::set($p, ! PanelFirstPurchase::enabled($p));
        AuditLog::record($context->tenant->id, 'panel.first_purchase', (int) $context->bot->userId(), $p, [
            'on' => $on,
            'since' => PanelFirstPurchase::since($p)?->toIso8601String(),
        ]);

        $context->bot->answerCallbackQuery(
            text: $on
                ? 'از همین حالا کسی که تازه وارد ربات می‌شود، خرید اولش را فقط از این پنل می‌تواند بزند. بعد از خرید اول همهٔ پنل‌ها را می‌بیند. مشتری‌های فعلی مثل قبل همهٔ پنل‌ها، از جمله همین پنل، را می‌بینند.'
                : 'خرید اول دیگر به این پنل محدود نیست ✅',
            show_alert: $on,
        );
        $this->sale($context, $id);
    }

    /**
     * Toggle a per-panel delivery button (send_sub / send_config) shown in "my services".
     * Initialises the override from the current effective state, then flips the requested flag;
     * refuses to turn BOTH off so the customer always receives something.
     *
     * «نمایش در فروشگاه» — stop SELLING from this panel without touching what runs on it.
     *
     * The third state a seller needs and did not have. `disabled` means «do not touch this server» and
     * takes its accounts out of every sync; this means «no new sales from here», which is what a panel
     * being retired, migrated away from or held in reserve actually needs. Deliberately NOT wired to
     * the free-test list: hiding a panel from the catalogue used to hide its test too, and a shop that
     * wants tests on a cheap panel it does not sell from had no way to say so.
     */
    public function toggleShopVisible(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $meta = $p->meta ?? [];
        $meta['shop_hidden'] = $p->sellsInShop();   // visible until now → hide it
        $p->update(['meta' => $meta]);
        AuditLog::record($context->tenant->id, 'panel.shop_visibility', (int) $context->bot->userId(), $p, [
            'hidden' => (bool) $meta['shop_hidden'],
        ]);

        $context->bot->answerCallbackQuery(text: $meta['shop_hidden']
            ? 'این پنل دیگر در فروشگاه نمایش داده نمی‌شود'
            : 'این پنل در فروشگاه نمایش داده می‌شود ✅');
        $this->advanced($context, $id);
    }

    /**
     * «تست از این پنل» — the same set the trial screen ticks, edited from the panel's own page.
     *
     * One decision, two places to make it, so TrialPolicy owns the arithmetic: «all panels» stays
     * stored as an empty list, which is what keeps a panel added next month in the test menu.
     */
    public function toggleTrial(BotContext $context, int $id): void
    {
        // The owner's only: it writes the PARENT's trial set, and a reseller is a full admin of their sub-bot.
        if (! $this->requireOwner($context, 'panels')) {
            return;
        }
        $source = $this->source($context);
        $panels = $source->panels()->where('status', 'active')->orderBy('id')
            ->pluck('id')->map(fn ($pid) => (int) $pid)->all();

        if (! in_array($id, $panels, true)) {
            $context->bot->answerCallbackQuery(text: 'این پنل فعال نیست.', show_alert: true);

            return;
        }

        TrialPolicy::togglePanel($source, $id, $panels);
        $context->bot->answerCallbackQuery(text: TrialPolicy::allowsPanel($source->fresh(), $id)
            ? 'تست از این پنل روشن شد 🎁'
            : 'تست از این پنل خاموش شد');
        $this->advanced($context, $id);
    }

    /**
     * «🟢/🔴 فروش حجم اضافه» / «فروش زمان اضافه» — whether this server sells that add-on.
     *
     * Written explicitly rather than as «absent means on», so a seller who turns one off and looks
     * again is reading their own answer and not a default that happens to agree with it.
     */
    public function toggleTopUp(BotContext $context, int $id, string $flag): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $meta = $p->meta ?? [];
        $on = ! (bool) ($meta[$flag] ?? true);
        $meta[$flag] = $on;
        $p->update(['meta' => $meta]);

        $what = $flag === 'sell_extra_gb' ? 'حجم اضافه' : 'زمان اضافه';
        $context->bot->answerCallbackQuery(text: $on
            ? "فروش {$what} روی این سرور روشن شد ✅"
            : "فروش {$what} روی این سرور خاموش شد — سرویس‌های فعلی دست‌نخورده‌اند و تمدید همچنان در دسترس است.",
            show_alert: ! $on);
        $this->sale($context, $id);
    }

    /**
     * «🟢/🔴 سرویس دلخواه روی این سرور» — whether the custom build may land here (Panel::sellsCustom).
     * Stored as the negative `custom_off`, like `no_renew`. The same switch is on the all-servers
     * list in the custom-build settings (CustomServersScreen), under the catalogue scope.
     */
    public function toggleCustom(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $meta = $p->meta ?? [];
        $off = ! (bool) ($meta['custom_off'] ?? false);
        $meta['custom_off'] = $off;
        $p->update(['meta' => $meta]);
        AuditLog::record($context->tenant->id, 'panel.custom_toggled', $context->telegramId(), $p, ['enabled' => ! $off]);

        $name = CustomServiceName::of($context->tenant);
        $context->bot->answerCallbackQuery(text: $off
            ? "{$name} روی این سرور خاموش شد — سرویس‌های فعلی و پلن‌هایش دست‌نخورده‌اند."
            : "{$name} روی این سرور روشن شد ✅",
            show_alert: $off);
        $this->sale($context, $id);
    }

    /**
     * «تمدید سرویس» / «انتقال به این سرور» — the two actions a locked, per-user-licensed server
     * cannot honour. Stored as NEGATIVES (`no_renew`, `no_move_in`); see Panel::allowsRenew().
     */
    public function toggleAction(BotContext $context, int $id, string $flag): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $meta = $p->meta ?? [];
        $blocked = ! (bool) ($meta[$flag] ?? false);   // toggling: on → blocked, blocked → on
        $meta[$flag] = $blocked;
        $p->update(['meta' => $meta]);

        $what = match ($flag) {
            'no_renew' => 'تمدید',
            'no_move_out' => 'خروج از این سرور',
            default => 'انتقال به این سرور',
        };
        $context->bot->answerCallbackQuery(text: $blocked
            ? "{$what} روی این سرور خاموش شد — سرویس‌های فعلی دست‌نخورده‌اند و کار می‌کنند."
            : "{$what} روی این سرور روشن شد ✅",
            show_alert: $blocked);
        $this->sale($context, $id);
    }

    public function toggleDelivery(BotContext $context, int $id, string $flag): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $meta = $p->meta ?? [];
        $dmode = $context->tenant->branding['delivery_mode'] ?? 'both';
        $curSub = array_key_exists('send_sub', $meta) ? (bool) $meta['send_sub'] : in_array($dmode, ['sublink', 'both'], true);
        $curCfg = array_key_exists('send_config', $meta) ? (bool) $meta['send_config'] : in_array($dmode, ['configs', 'both'], true);

        if ($flag === 'send_sub') {
            $newSub = ! $curSub;
            if (! $newSub && ! $curCfg) {
                $context->bot->answerCallbackQuery(text: 'حداقل یکی از «ساب» یا «کانفیگ» باید روشن بماند.', show_alert: true);

                return;
            }
            $curSub = $newSub;
        } else {
            $newCfg = ! $curCfg;
            if (! $newCfg && ! $curSub) {
                $context->bot->answerCallbackQuery(text: 'حداقل یکی از «ساب» یا «کانفیگ» باید روشن بماند.', show_alert: true);

                return;
            }
            $curCfg = $newCfg;
        }

        // Persist both flags explicitly so the panel is a clear override of the tenant default.
        $meta['send_sub'] = $curSub;
        $meta['send_config'] = $curCfg;
        $p->update(['meta' => $meta]);
        $context->bot->answerCallbackQuery(text: 'حالت تحویل این پنل به‌روزرسانی شد ✅');
        $this->advanced($context, $id);   // these switches live there now
    }

    public function confirmDelete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        // Counted before anything is touched, because these numbers ARE the confirmation: «۴۱۲
        // سرویس» and «۲ سرویس» are the same screen and very different decisions.
        $what = PanelTeardown::preview($panel);

        if ($what['active'] > 0) {
            // No «✅ بله» here: deleteWith() refuses while services are live, and a screen offering a
            // confirmation for something that cannot happen reads as a bug. The way past the refusal
            // is its own flow, which spells out what it costs before anything is confirmed — offered
            // only to an admin who may take it (mayForceDelete).
            $may = $this->mayForceDelete($context);
            $kb = new InlineKeyboardMarkup;
            if ($may) {
                $kb->addRow(new InlineKeyboardButton('⚠️ حذف بدون انتقال سرویس‌ها', callback_data: "paneldelf:{$id}:1", style: Ui::DESTRUCTIVE));
            }
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ حذف پنل «'.e($panel->name).'»', ...[
                    Ui::field('📦', 'سرویس‌های این پنل', $what['accounts'].' مورد ('.$what['active'].' فعال)'),
                    ...($what['reseller'] > 0 ? [Ui::field('🤝', 'از این تعداد، مشتریان نماینده‌ها', $what['reseller'].' مورد')] : []),
                    '',
                    self::liveRefusal($what['active']),
                    '',
                    $may
                        ? 'اگر انتقال ممکن یا لازم نیست (مثلاً سرور از دست رفته یا سرویس‌ها را جای دیگری ساخته‌اید)، '
                            .'«حذف بدون انتقال سرویس‌ها» را بزنید؛ پیش از حذف، همهٔ پیامدهایش را می‌بینید.'
                        : 'حذف بدون انتقال سرویس‌ها فقط از دست ادمینی برمی‌آید که به «'.Guards::SCOPES['users'].'» هم دسترسی دارد.',
                ]),
                reply_markup: $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "apanel:{$id}")),
                parse_mode: 'HTML',
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✅ بله، فقط پنل و سرویس‌ها', callback_data: "paneldel:{$id}"));
        if ($what['plans'] > 0) {
            $kb->addRow(new InlineKeyboardButton(
                "✅ بله، + محصولات ({$what['plans']})",
                callback_data: "paneldelx:{$id}:plans",
            ));
        }
        if ($what['orders'] > 0) {
            $kb->addRow(new InlineKeyboardButton(
                "✅ بله، + سفارش‌ها ({$what['orders']})".($what['plans'] > 0 ? ' و محصولات' : ''),
                callback_data: "paneldelx:{$id}:all",
                style: Ui::DESTRUCTIVE,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: "apanel:{$id}"));

        $lines = [
            Ui::field('📦', 'سرویس‌های این پنل', $what['accounts'].' مورد ('.$what['active'].' فعال)'),
            ...($what['reseller'] > 0 ? [Ui::field('🤝', 'از این تعداد، مشتریان نماینده‌ها', $what['reseller'].' مورد')] : []),
        ];
        if ($what['plans'] > 0) {
            $lines[] = Ui::field('🏷', 'محصولاتی که فقط روی این پنل فروخته می‌شوند', $what['plans'].' مورد');
        }
        if ($what['orders'] > 0) {
            $lines[] = Ui::field('🧾', 'سفارش‌های مربوط به این پنل', $what['orders'].' مورد');
        }

        $lines[] = '';
        $lines[] = 'با حذف پنل، سرویس‌ها از ربات پاک می‌شوند (روی خود پنل باقی می‌مانند و تمدید/افزایش حجم آن‌ها ناممکن می‌شود). بهتر است ابتدا سرویس‌ها را منتقل کنید.';

        if ($what['plans'] > 0) {
            $names = array_slice($what['planNames'], 0, 5);
            $more = $what['plans'] - count($names);
            $lines[] = '';
            $lines[] = '🏷 «+ محصولات» پلن‌هایی را حذف می‌کند که هیچ لوکیشن دیگری ندارند و بعد از حذف این پنل قابل تحویل نیستند: '
                .e(implode('، ', $names)).($more > 0 ? ' و '.$more.' مورد دیگر' : '');
        }
        if ($what['orders'] > 0) {
            $lines[] = '';
            $lines[] = '⚠️ «+ سفارش‌ها» سوابق فروش را هم پاک می‌کند — '.Ui::toman($what['revenue'])
                .' از آمار و گزارش‌های فروشگاه حذف می‌شود و برگشت‌پذیر نیست. اگر در حال انتقال به پنل دیگری هستید، این گزینه را نزنید.';
        }
        // An expired service cascades away like a live one, and a renewal paid for it fails once
        // the panel is gone: named here as on the other delete.
        $money = PanelTeardown::inFlight($panel);
        if ($money['services'] > 0) {
            $lines[] = '';
            array_push($lines, ...self::inFlightLines($money['services']));
        }

        $context->bot->editMessageText(
            text: Ui::screen('⚠️ حذف پنل «'.e($panel->name).'»', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Guarded here as well as inside deleteWith(), and not merely as belt-and-braces: `paneldel:{id}`
     * is separately registered, so this is its own entry point into the most destructive action in
     * the admin. A delegating shim with no scope in its own body is precisely the shape
     * AdminScopeTest exists to catch — its docblock records that these very panel entries once got
     * there that way.
     */
    public function delete(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }

        $this->deleteWith($context, $id, 'panel');
    }

    /**
     * Delete a panel and, optionally, the paperwork it leaves behind.
     *
     * `plans` also removes the products this panel was the only way to sell — otherwise they stay on
     * the storefront, buyable, and fail at provision because the only server they name is gone.
     * `all` additionally removes the ORDERS, which is the one irreversible choice on the screen: it
     * deletes the shop's own sales history for that server, so the revenue leaves the digest, the
     * stats and every report with it. Named plainly on the button, never the default, and the guard
     * below applies to all three modes equally.
     *
     * Delete a panel — and refuse while it is still selling into live services.
     *
     * `accounts.panel_id` is `cascadeOnDelete`, so this removes every service record on the panel:
     * the customers keep working clients on the seller's server, and the bot forgets they exist, so
     * they cannot be renewed, topped up, migrated or refunded, and they stop appearing in
     * «سرویس‌های من». The confirmation screen says so, but the screen was the ONLY protection —
     * `paneldel:{id}` reaches here directly, and a single location with one active service is
     * refused outright by nodeDelete while a panel with five hundred was waved through.
     *
     * So the destructive step refuses while ANY live service (active, limited or admin-disabled —
     * PanelTeardown::LIVE) remains on the panel, whichever bot sold it: a reseller sub-bot's
     * customers are on the parent's panels too. It once only refused while the panel itself was
     * `active`, so following its own advice («disable it first») unlocked the cascade. A panel whose
     * services have all expired or been moved stays deletable, which is the case sellers need.
     */
    public function deleteWith(BotContext $context, int $id, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! in_array($mode, ['panel', 'plans', 'all'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $panel = $context->tenant->panels()->find($id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Across tenants and regardless of the panel's own status — see PanelTeardown::accounts().
        // Disabling the panel stops new sales; it does not make the services on it any less live,
        // and the cascade takes them all the same.
        $live = PanelTeardown::liveServices($panel);
        if ($live > 0) {
            $context->bot->answerCallbackQuery(
                text: self::liveRefusal($live),
                show_alert: true,
            );
            $this->detail($context, $id);

            return;
        }

        $name = (string) $panel->name;
        $removed = PanelTeardown::run($panel, withOrders: $mode === 'all', withPlans: $mode !== 'panel');
        if ($removed === null) {
            // A second tap, landing while the first was deleting it: nothing left to do or audit.
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Audited because «where did four hundred orders go» has to be answerable, and this is the
        // only action in the bot that can delete paid orders in bulk.
        AuditLog::record($context->tenant->id, 'panel.deleted', (int) $context->bot->userId(), $context->tenant, [
            'panel' => $name,
            'mode' => $mode,
        ] + $removed);

        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $context->bot->sendMessage(text: Ui::screen(
            '🗑 پنل حذف شد',
            Ui::field('🖥', 'پنل', e($name)),
            Ui::field('📦', 'سرویس‌های پاک‌شده', $removed['accounts']),
            ...($removed['plans'] > 0 ? [Ui::field('🏷', 'محصولات پاک‌شده', $removed['plans'])] : []),
            ...($removed['orders'] > 0 ? [Ui::field('🧾', 'سفارش‌های پاک‌شده', $removed['orders'])] : []),
        ), parse_mode: 'HTML');
        $this->index($context);
    }

    /**
     * «⚠️ حذف بدون انتقال سرویس‌ها» — the delete the ordinary flow refuses, with its whole cost on screen.
     *
     * The refusal is right as a default and wrong as the only answer: a server that is gone cannot
     * have its services moved off it, so the panel stayed in the list for ever, and a seller who had
     * already rebuilt their customers elsewhere by hand was told to move services that no longer
     * mattered. This screen names what the ordinary one only hinted at — how many people lose a
     * service, that nothing comes back to them or to a reseller, that the users stay on the server,
     * the money still in flight — and then offers the same three scopes as the ordinary delete.
     *
     * `$notify` is the one extra decision, carried in the callback data so the toggle redraws this
     * screen rather than storing anything: on by default, because a service vanishing without a word
     * reads as the shop having taken the money; off for a seller who will write to them in person.
     *
     * The owner's, with «👥 کاربران» as well as «🖥 پنل‌ها» (mayForceDelete): one service deleted from
     * its card already asks for the customers' section, and this deletes hundreds of them at once.
     */
    public function forceConfirm(BotContext $context, int $id, bool $notify = true): void
    {
        if (! $this->requireOwner($context, 'panels') || ! $this->requireOwner($context, 'users')) {
            return;
        }
        $panel = $context->tenant->panels()->find($id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $what = PanelTeardown::preview($panel);
        $force = PanelTeardown::forcePreview($panel);
        if ($force['live'] === 0) {
            // Everything expired or moved since the warning was drawn: the ordinary delete fits now.
            $this->confirmDelete($context, $id);

            return;
        }

        $n = $notify ? 1 : 0;
        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(
                $notify ? '📣 اطلاع به مشتریان: روشن' : '🔕 اطلاع به مشتریان: خاموش',
                callback_data: "paneldelf:{$id}:".($notify ? 0 : 1),
            ))
            ->addRow(new InlineKeyboardButton('✅ بله، پنل و سرویس‌هایش', callback_data: "paneldelfx:{$id}:panel:{$n}", style: Ui::DESTRUCTIVE));
        if ($what['plans'] > 0) {
            $kb->addRow(new InlineKeyboardButton("✅ بله، + محصولات ({$what['plans']})", callback_data: "paneldelfx:{$id}:plans:{$n}", style: Ui::DESTRUCTIVE));
        }
        if ($what['orders'] > 0) {
            $kb->addRow(new InlineKeyboardButton(
                "✅ بله، + سفارش‌ها ({$what['orders']})".($what['plans'] > 0 ? ' و محصولات' : ''),
                callback_data: "paneldelfx:{$id}:all:{$n}",
                style: Ui::DESTRUCTIVE,
            ));
        }
        $kb->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: "apanel:{$id}"));

        $lines = [
            Ui::field('📦', 'سرویس‌های فعالی که حذف می‌شوند', $force['live'].' مورد، از '.$force['customers'].' مشتری'),
            // Live, beside the live count: preview()'s figure counts the expired ones too.
            ...($force['reseller'] > 0 ? [Ui::field('🤝', 'سرویس‌های مشتریان نماینده‌ها', $force['reseller'].' مورد')] : []),
            Ui::field('🗂', 'کل سرویس‌های این پنل (با منقضی‌ها)', $what['accounts'].' مورد'),
            ...($what['plans'] > 0 ? [Ui::field('🏷', 'محصولاتی که فقط روی این پنل فروخته می‌شوند', $what['plans'].' مورد')] : []),
            ...($what['orders'] > 0 ? [Ui::field('🧾', 'سفارش‌های مربوط به این پنل', $what['orders'].' مورد')] : []),
            '',
            '<b>با این کار:</b>',
            '• سرویس‌ها از ربات و از «سرویس‌های من» مشتریان پاک می‌شوند و دیگر تمدید، افزایش حجم، انتقال یا بازپرداخت آن‌ها از ربات ممکن نیست.',
            '• روی خود سرور دست به چیزی زده نمی‌شود: کانفیگ‌ها تا وقتی سرور روشن است با همان حجم و تاریخ انقضای روی پنل کار می‌کنند. '
                .'اگر باید قطع شوند، روی خود پنل حذفشان کنید.',
            '• پولی به کسی برنمی‌گردد'.($force['reseller'] > 0 ? '، به اعتبار نماینده‌ها هم' : '').'. '
                .'اگر برای سرویسی باید مبلغ مصرف‌نشده برگردد، پیش از این کار از کارت همان سرویس «♻️ حذف سرویس + بازگشت مبلغ» را بزنید.',
            ...self::inFlightLines($force['inFlight']),
            '• فروش این سرویس‌ها در گزارش‌ها می‌ماند، مگر «+ سفارش‌ها» را بزنید.',
            '',
            $notify
                ? '📣 به هر مشتری یک پیام می‌رسد که سرویسش حذف شد (مشتریان نماینده از ربات خود نماینده).'
                : '🔕 به مشتریان پیامی فرستاده نمی‌شود.',
        ];

        $context->bot->editMessageText(
            text: Ui::screen('⚠️ حذف پنل «'.e($panel->name).'» بدون انتقال سرویس‌ها', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Do it: the panel, its live services, and whatever else the seller picked — without
     * moving anything and without calling the panel.
     *
     * Queued, not done here (DeletePanelJob → PanelTeardown::forceRun): a big panel is hundreds of
     * audit rows and the cascade of every account on it, which a 30-second webhook cannot hold. The
     * tap answers at once and the job sends the summary when it is done. A double tap queues nothing
     * more — the job is unique per panel.
     */
    public function forceDelete(BotContext $context, int $id, string $mode, bool $notify): void
    {
        if (! $this->requireOwner($context, 'panels') || ! $this->requireOwner($context, 'users')) {
            return;
        }
        if (! in_array($mode, ['panel', 'plans', 'all'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $panel = $context->tenant->panels()->find($id);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $name = (string) $panel->name;
        DeletePanelJob::dispatch((int) $panel->id, $mode, $notify, (int) $context->bot->userId());

        $context->bot->answerCallbackQuery(text: '⏳ در حال حذف…');
        $context->bot->editMessageText(
            text: Ui::screen('⏳ پنل «'.e($name).'» در حال حذف است',
                'پنل از فروش خارج می‌شود و سرویس‌هایش یکی‌یکی پاک می‌شوند. وقتی تمام شد، نتیجه را در پیامی جدا برایتان می‌فرستیم.',
            ),
            reply_markup: $this->backTo('admin:panels', '🔙 بازگشت'),
            parse_mode: 'HTML',
        );
    }

    /**
     * May this admin delete a panel without moving its services? The owner's call — not a reseller's
     * bot — and only with both «🖥 پنل‌ها» and «👥 کاربران»: it deletes every customer on the server.
     */
    private function mayForceDelete(BotContext $context): bool
    {
        return $context->tenant->type !== 'reseller'
            && $this->guards->hasScope($context->tenant, $context->telegramId(), 'panels')
            && $this->guards->hasScope($context->tenant, $context->telegramId(), 'users');
    }

    /**
     * The money still on its way to what a panel's delete takes — both delete screens name it.
     *
     * @return list<string>
     */
    private static function inFlightLines(int $services): array
    {
        return [
            ...($services > 0 ? [
                '• ⚠️ برای '.$services.' سرویس، سفارش پرداخت‌شده یا رسیدِ در انتظار بررسی هست؛ آن سفارش‌ها دیگر انجام نمی‌شوند و باید مبلغشان را دستی برگردانید.',
            ] : []),
        ];
    }

    /** Why a panel with live services cannot go — shared by the confirmation screen and the guard. */
    private static function liveRefusal(int $live): string
    {
        return "این پنل {$live} سرویس فعال دارد (شامل مشتریان نماینده‌ها). با حذف پنل همهٔ آن‌ها از ربات پاک می‌شوند؛ "
            .'ابتدا پنل را «غیرفعال» کنید تا فروش جدید متوقف شود، سرویس‌ها را به پنل دیگری منتقل کنید، بعد حذف کنید.';
    }
}
