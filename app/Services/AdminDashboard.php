<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Reseller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The Super Admin dashboard's figures, install-wide and real: every number here is a query over
 * the install's own rows, nothing sampled or invented.
 *
 * Cached for five minutes — an overview, not a feed — and only ever as plain arrays: a Collection
 * or a model put in Redis came back as __PHP_Incomplete_Class once, and the dashboard threw until
 * the cache expired (DashboardWidgetCacheTest guards it).
 */
final class AdminDashboard
{
    private const TTL_MINUTES = 5;

    /** Days the KPI cards compare: these thirty against the thirty before. */
    public const WINDOW = 30;

    /** Days drawn in a KPI card's sparkline. */
    public const SPARK_DAYS = 14;

    /**
     * The five headline cards.
     *
     * @return array<string, array{value: int, previous: int|null, series: list<int>, note?: string}>
     */
    public function kpis(): array
    {
        return Cache::remember('admin-dash:kpis', now()->addMinutes(self::TTL_MINUTES), function () {
            [$from, $prevFrom] = $this->windows();
            $sparkFrom = now()->subDays(self::SPARK_DAYS - 1)->startOfDay();

            $revenue = fn (Carbon $a, ?Carbon $b) => (int) Order::query()->sales()
                ->where('created_at', '>=', $a)->when($b, fn ($q) => $q->where('created_at', '<', $b))->sum('amount');
            $orders = fn (Carbon $a, ?Carbon $b) => Order::query()->sales()
                ->where('created_at', '>=', $a)->when($b, fn ($q) => $q->where('created_at', '<', $b))->count();
            $users = fn (Carbon $a, ?Carbon $b) => BotUser::query()
                ->where('created_at', '>=', $a)->when($b, fn ($q) => $q->where('created_at', '<', $b))->count();
            $services = fn (Carbon $a, ?Carbon $b) => Account::query()
                ->where('created_at', '>=', $a)->when($b, fn ($q) => $q->where('created_at', '<', $b))->count();

            return [
                'revenue' => [
                    'value' => $revenue($from, null),
                    'previous' => $revenue($prevFrom, $from),
                    'series' => $this->daily(Order::query()->sales(), 'SUM(amount)', $sparkFrom),
                ],
                'orders' => [
                    'value' => $orders($from, null),
                    'previous' => $orders($prevFrom, $from),
                    'series' => $this->daily(Order::query()->sales(), 'COUNT(*)', $sparkFrom),
                ],
                'services' => [
                    'value' => Account::where('status', 'active')->count(),
                    'previous' => null,
                    'series' => $this->daily(Account::query(), 'COUNT(*)', $sparkFrom),
                    // The trend under a stock figure is what was ADDED, not the stock itself.
                    'added' => $services($from, null),
                    'added_previous' => $services($prevFrom, $from),
                    'total' => Account::count(),
                ],
                'users' => [
                    'value' => BotUser::count(),
                    'previous' => null,
                    'series' => $this->daily(BotUser::query(), 'COUNT(*)', $sparkFrom),
                    'added' => $users($from, null),
                    'added_previous' => $users($prevFrom, $from),
                ],
            ];
        });
    }

    /**
     * Where the money came from in the last [days]: new purchases, renewals, top-ups.
     *
     * @return list<array{key: string, label: string, total: int}>
     */
    public function revenueSources(int $days = self::WINDOW): array
    {
        return Cache::remember("admin-dash:sources:{$days}", now()->addMinutes(self::TTL_MINUTES), function () use ($days) {
            $rows = Order::query()->sales()->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
                ->selectRaw('type, SUM(amount) as total')->groupBy('type')->pluck('total', 'type')->all();
            $labels = ['new' => 'خرید سرویس جدید', 'renew' => 'تمدید', 'topup' => 'افزایش حجم و زمان'];
            $out = [];
            foreach ($labels as $key => $label) {
                $out[] = ['key' => $key, 'label' => $label, 'total' => (int) ($rows[$key] ?? 0)];
            }
            // Anything else the order book holds — told as one honest «سایر», never dropped.
            $other = array_sum(array_map('intval', array_diff_key($rows, $labels)));
            if ($other > 0) {
                $out[] = ['key' => 'other', 'label' => 'سایر', 'total' => $other];
            }

            return $out;
        });
    }

    /**
     * Every server, with what its last health check said and how many live services it carries.
     *
     * @return list<array{id: int, name: string, type: string, state: string, latency: int|null, services: int, checked_at: int|null, tenant: string|null}>
     */
    public function servers(int $limit = 6): array
    {
        return Cache::remember("admin-dash:servers:{$limit}", now()->addMinute(), function () use ($limit) {
            $panels = Panel::query()->with('tenant:id,name')
                // The ones in trouble first: that is why anyone looks at this card.
                ->orderByRaw("CASE WHEN status = 'active' THEN 1 ELSE 0 END")->orderBy('name')
                ->limit($limit)->get(['id', 'tenant_id', 'name', 'type', 'status', 'health', 'last_health_at']);
            $services = Account::where('status', 'active')->whereIn('panel_id', $panels->pluck('id'))
                ->selectRaw('panel_id, COUNT(*) as n')->groupBy('panel_id')->pluck('n', 'panel_id')->all();

            return $panels->map(function (Panel $p) use ($services) {
                $health = is_array($p->health) ? $p->health : [];
                $latency = isset($health['latencyMs']) ? (int) $health['latencyMs'] : null;
                $state = match (true) {
                    $p->status !== 'active' => ($health['reachable'] ?? true) === false ? 'down' : 'off',
                    $latency !== null && $latency >= 1500 => 'slow',
                    default => 'up',
                };

                return [
                    'id' => $p->id,
                    'name' => (string) $p->name,
                    'type' => (string) $p->type,
                    'state' => $state,
                    'latency' => $latency,
                    'services' => (int) ($services[$p->id] ?? 0),
                    'checked_at' => $p->last_health_at?->getTimestamp(),
                    'tenant' => $p->tenant?->name,
                ];
            })->values()->all();
        });
    }

    /**
     * The latest orders, any state — the dashboard's window on what is happening.
     *
     * @return list<array{id: int, tracking: string|null, customer: string, tenant: string|null, plan: string|null, amount: int, status: string, type: string, at: int|null}>
     */
    public function recentOrders(int $limit = 6): array
    {
        // The latest SALES — an unpaid «در انتظار» cart is an abandoned checkout, not something that
        // happened; six of them in a row hid every real sale from the card.
        return Cache::remember("admin-dash:recent-orders:{$limit}", now()->addMinute(), fn () => Order::query()
            ->sales()
            ->with(['botUser:id,first_name,username,telegram_id', 'tenant:id,name', 'plan:id,name'])
            ->latest('id')->limit($limit)->get()
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'tracking' => $o->tracking_number,
                'customer' => self::personName($o->botUser),
                'tenant' => $o->tenant?->name,
                'plan' => $o->plan?->name,
                'amount' => (int) $o->amount,
                'status' => (string) $o->status,
                'type' => (string) $o->type,
                'at' => $o->created_at?->getTimestamp(),
            ])->values()->all());
    }

    /**
     * The latest audited events across the install, in words.
     *
     * @return list<array{title: string, detail: string|null, tone: string, icon: string, at: int|null, times: int}>
     */
    public function activity(int $limit = 6): array
    {
        // Things that CHANGED: an admin opening a report is not an event, and six «viewed» rows in a
        // row pushed every real one off the card. Repeats of the same event in the same shop fold
        // into one row with a count.
        return Cache::remember("admin-dash:activity:{$limit}", now()->addMinute(), function () use ($limit) {
            $rows = [];
            $seen = null;
            $logs = AuditLog::query()
                ->with('tenant:id,name')
                ->where('action', 'not like', '%.viewed')
                ->latest('id')->limit($limit * 4)->get();
            foreach ($logs as $a) {
                $key = $a->action.'|'.$a->tenant_id;
                if ($key === $seen) {
                    $rows[count($rows) - 1]['times']++;

                    continue;
                }
                if (count($rows) === $limit) {
                    break;
                }
                $seen = $key;
                [$title, $tone, $icon] = self::describe($a->action);
                $rows[] = [
                    'title' => $title,
                    'detail' => $a->tenant?->name,
                    'tone' => $tone,
                    'icon' => $icon,
                    'at' => $a->created_at?->getTimestamp(),
                    'times' => 1,
                ];
            }

            return $rows;
        });
    }

    /**
     * What needs a person now: resellers waiting, receipts waiting, servers down.
     *
     * @return array{resellers: int, receipts: int, servers: int}
     */
    public function attention(): array
    {
        return Cache::remember('admin-dash:attention', now()->addMinute(), fn () => [
            'resellers' => Reseller::where('status', 'pending')->count(),
            'receipts' => Payment::query()->awaitingReview()->count(),
            'servers' => Panel::where('status', '!=', 'active')->count(),
        ]);
    }

    /** The audit actions an operator would recognise, in their words; anything else by its code. */
    public const ACTIONS = [
        'provision.failed' => ['ساخت سرویس ناموفق بود', 'rose', 'heroicon-o-exclamation-triangle'],
        'payment.approved' => ['پرداخت تأیید شد', 'green', 'heroicon-o-check-badge'],
        'payment.rejected' => ['پرداخت رد شد', 'rose', 'heroicon-o-x-circle'],
        'offlinecrypto.added' => ['آدرس کیف پول (واریز دستی) اضافه شد', 'green', 'heroicon-o-plus-circle'],
        'offlinecrypto.edited' => ['آدرس کیف پول (واریز دستی) ویرایش شد', 'primary', 'heroicon-o-pencil-square'],
        'offlinecrypto.toggled' => ['کیف پول (واریز دستی) روشن/خاموش شد', 'gray', 'heroicon-o-power'],
        'offlinecrypto.removed' => ['آدرس کیف پول (واریز دستی) حذف شد', 'amber', 'heroicon-o-trash'],
        'offlinecrypto.help_set' => ['راهنمای پرداخت دستی ثبت شد', 'primary', 'heroicon-o-document-text'],
        'offlinecrypto.help_cleared' => ['راهنمای پرداخت دستی حذف شد', 'gray', 'heroicon-o-trash'],
        'auto_receipt.changed' => ['تنظیم تأیید خودکار رسید تغییر کرد', 'primary', 'heroicon-o-clock'],
        'payment.offline_crypto_proof' => ['مدرک پرداخت ارز دیجیتال ارسال شد', 'sky', 'heroicon-o-paper-clip'],
        'payment.held_for_support' => ['پرداخت برای بررسی نگه داشته شد', 'amber', 'heroicon-o-exclamation-triangle'],
        'payment_cashback.saved' => ['کش‌بک پرداخت تنظیم شد', 'primary', 'heroicon-o-gift'],
        'payment_cashback.scope' => ['دامنهٔ کش‌بک تغییر کرد', 'primary', 'heroicon-o-gift'],
        'switch.toggled' => ['تنظیمی روشن یا خاموش شد', 'gray', 'heroicon-o-adjustments-horizontal'],
        'feature.toggled' => ['قابلیتی روشن یا خاموش شد', 'gray', 'heroicon-o-adjustments-horizontal'],
        'storefront.toggled' => ['سرویس‌های آماده روشن یا خاموش شد', 'gray', 'heroicon-o-building-storefront'],
        'emergency.toggled' => ['حالت اضطراری تغییر کرد', 'amber', 'heroicon-o-bolt'],
        'service.deleted' => ['سرویسی حذف شد', 'rose', 'heroicon-o-trash'],
        'service.disruption_reported' => ['قطعی سرویس گزارش شد', 'amber', 'heroicon-o-signal-slash'],
        'service.bulk_gift' => ['هدیهٔ گروهی به سرویس‌ها', 'pink', 'heroicon-o-gift'],
        'service.gift_issued' => ['سرویسی به مشتری هدیه داده شد', 'pink', 'heroicon-o-gift'],
        'service.gift_voided' => ['هدیهٔ سرویس لغو شد', 'rose', 'heroicon-o-gift'],
        'service.diagnosed' => ['سرویسی عیب‌یابی شد', 'sky', 'heroicon-o-wrench-screwdriver'],
        'manual_config.resent' => ['کانفیگ دوباره فرستاده شد', 'sky', 'heroicon-o-paper-airplane'],
        'reseller.credit_added' => ['اعتبار نمایندگی افزایش یافت', 'primary', 'heroicon-o-banknotes'],
        'reseller.credit_adjusted' => ['اعتبار نمایندگی اصلاح شد', 'primary', 'heroicon-o-banknotes'],
        'reseller.credit_deducted' => ['از اعتبار نمایندگی کسر شد', 'amber', 'heroicon-o-banknotes'],
        'reseller.web_login_set' => ['ورود وب نمایندگی تنظیم شد', 'primary', 'heroicon-o-key'],
        'wallet.mass_credit' => ['شارژ گروهی کیف پول', 'primary', 'heroicon-o-wallet'],
        'wallet.mass_debit' => ['کاهش گروهی کیف پول', 'rose', 'heroicon-o-wallet'],
        'wallet.adjusted' => ['موجودی کیف پول تغییر کرد', 'primary', 'heroicon-o-wallet'],
        'wallet.zeroed' => ['کیف پول کاربری صفر شد', 'rose', 'heroicon-o-wallet'],
        'wallet.mass_zero' => ['صفر کردن همگانی کیف پول', 'rose', 'heroicon-o-wallet'],
        'broadcast.sent' => ['پیام همگانی فرستاده شد', 'sky', 'heroicon-o-megaphone'],
        'broadcast.forwarded' => ['پیام همگانی بازارسال شد', 'sky', 'heroicon-o-megaphone'],
        'broadcast.scheduled' => ['پیام همگانی زمان‌بندی شد', 'sky', 'heroicon-o-clock'],
        'channel_post.sent' => ['پست کانال فرستاده شد', 'sky', 'heroicon-o-megaphone'],
        'user.message_sent' => ['پیامی به کاربر فرستاده شد', 'sky', 'heroicon-o-chat-bubble-left-right'],
        'user.banned' => ['کاربری مسدود شد', 'rose', 'heroicon-o-no-symbol'],
        'user.unbanned' => ['مسدودیت کاربری برداشته شد', 'green', 'heroicon-o-check-circle'],
        'plan.deleted' => ['پلنی حذف شد', 'amber', 'heroicon-o-trash'],
        'plan.billing' => ['صورت‌حساب پلن تغییر کرد', 'primary', 'heroicon-o-receipt-percent'],
        'plans.start_on_first_use' => ['شروع پلن از اولین اتصال تنظیم شد', 'gray', 'heroicon-o-play'],
        'panel_seat.created' => ['پنل فروشی ساخته شد', 'green', 'heroicon-o-server'],
        'panel_seat.deleted' => ['پنل فروشی حذف شد', 'rose', 'heroicon-o-server'],
        'panel_seat.expired' => ['مهلت پنل فروشی تمام شد', 'amber', 'heroicon-o-server'],
        'panel_seat.renew' => ['پنل فروشی تمدید شد', 'green', 'heroicon-o-server'],
        'panel_seat.gb' => ['حجم پنل فروشی تغییر کرد', 'primary', 'heroicon-o-server'],
        'panel_seat.users' => ['تعداد کاربر پنل فروشی تغییر کرد', 'primary', 'heroicon-o-server'],
        'panel_seat.branding' => ['ظاهر پنل فروشی تغییر کرد', 'gray', 'heroicon-o-paint-brush'],
        'panel_seat.password_reset' => ['رمز پنل فروشی بازنشانی شد', 'amber', 'heroicon-o-key'],
        'panel_seat.package_created' => ['بستهٔ پنل فروشی ساخته شد', 'green', 'heroicon-o-cube'],
        'panel_seat.role_created' => ['نقش پنل فروشی ساخته شد', 'green', 'heroicon-o-user-group'],
        'panel_node.updated' => ['نود سرور به‌روز شد', 'sky', 'heroicon-o-server-stack'],
        'panel.shop_visibility' => ['نمایش سرور در فروشگاه تغییر کرد', 'gray', 'heroicon-o-eye'],
        'panel.proxy_set' => ['پروکسی سرور تنظیم شد', 'primary', 'heroicon-o-globe-alt'],
        'panel.proxy_removed' => ['پروکسی سرور حذف شد', 'gray', 'heroicon-o-globe-alt'],
        'menu.button.moved' => ['ترتیب دکمه‌های منو تغییر کرد', 'gray', 'heroicon-o-bars-3'],
        'menu.button.style_changed' => ['رنگ دکمهٔ منو تغییر کرد', 'gray', 'heroicon-o-paint-brush'],
        'menu.button.visibility_changed' => ['نمایش دکمهٔ منو تغییر کرد', 'gray', 'heroicon-o-eye'],
        'menu.layout_saved' => ['چیدمان منو ذخیره شد', 'gray', 'heroicon-o-squares-2x2'],
        'migration.mirza' => ['انتقال از ربات میرزا', 'sky', 'heroicon-o-arrow-down-tray'],
        'migration.wizwiz' => ['انتقال از ربات ویزویز', 'sky', 'heroicon-o-arrow-down-tray'],
        'notify_channel.connected' => ['کانال اطلاع‌رسانی وصل شد', 'green', 'heroicon-o-bell'],
        'raffle.created' => ['قرعه‌کشی ساخته شد', 'pink', 'heroicon-o-ticket'],
        'raffle.opened' => ['قرعه‌کشی باز شد', 'pink', 'heroicon-o-ticket'],
        'raffle.drawn' => ['قرعه‌کشی انجام شد', 'pink', 'heroicon-o-ticket'],
        'raffle.announced' => ['برندگان قرعه‌کشی اعلام شدند', 'pink', 'heroicon-o-ticket'],
        'campaign.saved' => ['کمپین ذخیره شد', 'pink', 'heroicon-o-megaphone'],
        'referral_contest.saved' => ['مسابقهٔ دعوت تنظیم شد', 'pink', 'heroicon-o-trophy'],
        'referral_game.leaderboard_toggled' => ['جدول امتیاز دعوت تغییر کرد', 'pink', 'heroicon-o-trophy'],
        'trackedlink.created' => ['لینک ردیابی ساخته شد', 'sky', 'heroicon-o-link'],
        'abandoned_checkout.toggled' => ['یادآوری سبد رهاشده تغییر کرد', 'gray', 'heroicon-o-shopping-cart'],
        'trial_nudge.toggled' => ['یادآوری تست رایگان تغییر کرد', 'gray', 'heroicon-o-bell'],
        'winback.toggled' => ['بازگرداندن مشتری‌ها تغییر کرد', 'gray', 'heroicon-o-arrow-uturn-left'],
        'churn.toggled' => ['هشدار ریزش مشتری تغییر کرد', 'gray', 'heroicon-o-arrow-trending-down'],
        'emoji.auto' => ['ایموجی خودکار تنظیم شد', 'gray', 'heroicon-o-face-smile'],
        'store_console.rotated' => ['دسترسی پنل وب فروشگاه عوض شد', 'amber', 'heroicon-o-key'],
    ];

    /** @return array{0: string, 1: string, 2: string} title, tone, icon */
    public static function describe(string $action): array
    {
        if (isset(self::ACTIONS[$action])) {
            return self::ACTIONS[$action];
        }

        // An action nobody has worded yet still reads as an event, not as a code: what it touched
        // and, when the verb is a known one, what happened to it.
        [$domain, $verb] = array_pad(explode('.', $action, 2), 2, '');
        $noun = self::DOMAINS[$domain] ?? null;
        if ($noun === null) {
            return ['رخداد ثبت شد', 'gray', 'heroicon-o-clipboard-document-list'];
        }
        foreach (self::VERBS as $suffix => [$phrase, $tone]) {
            if ($verb === $suffix || str_ends_with($verb, '_'.$suffix)) {
                return ["{$noun} {$phrase}", $tone, 'heroicon-o-clipboard-document-list'];
            }
        }

        return ["{$noun} تغییر کرد", 'gray', 'heroicon-o-clipboard-document-list'];
    }

    /** What an audit action's prefix is about. */
    private const DOMAINS = [
        'account' => 'سرویس', 'service' => 'سرویس', 'service_order' => 'سفارش خدمت',
        'custom_service' => 'سرویس سفارشی', 'order' => 'سفارش', 'payment' => 'پرداخت', 'payments' => 'تنظیمات پرداخت',
        'payment_cashback' => 'کش‌بک پرداخت', 'deposit' => 'واریز', 'refund_request' => 'درخواست بازپرداخت',
        'replacement' => 'درخواست تعویض', 'receipt_review' => 'بررسی رسید', 'card' => 'کارت بانکی',
        'rail_surcharge' => 'افزایش قیمت درگاه',
        'stars' => 'نرخ استارز', 'price_floor' => 'کف قیمت',
        'plan' => 'پلن', 'plans' => 'پلن‌ها', 'category' => 'دسته‌بندی', 'panel' => 'سرور', 'panel_node' => 'نود سرور',
        'panel_seat' => 'پنل فروشی', 'reseller' => 'نماینده', 'reseller_program' => 'برنامهٔ نمایندگی',
        'supplier' => 'تأمین‌کننده', 'supplier_intake' => 'ورودی تأمین‌کننده', 'user' => 'کاربر', 'user_count' => 'شمارش کاربران',
        'admins' => 'مدیران', 'ticket' => 'تیکت', 'broadcast' => 'پیام همگانی', 'channel' => 'کانال',
        'channel_post' => 'پست کانال', 'post_channel' => 'کانال انتشار', 'notify_channel' => 'کانال اطلاع‌رسانی',
        'menu' => 'منوی ربات', 'emoji' => 'ایموجی', 'raffle' => 'قرعه‌کشی', 'affiliate' => 'همکاری در فروش',
        'referral_contest' => 'مسابقهٔ دعوت', 'referral_milestone' => 'پاداش دعوت', 'loyalty' => 'باشگاه مشتریان',
        'discount' => 'کد تخفیف', 'marketing' => 'پیام‌های تبلیغاتی',
        'api_key' => 'کلید API', 'provision' => 'کلید ساخت فروشگاه',
        'maintenance' => 'تعمیرات', 'shop' => 'فروشگاه',
        'trackedlink' => 'لینک ردیابی', 'topup_presets' => 'بسته‌های شارژ', 'delivery_followup' => 'پیگیری تحویل',
        'contact_budget' => 'سقف پیام‌رسانی', 'orderbump' => 'پیشنهاد کنار خرید',
        'browsenudge' => 'یادآور خرید', 'checkin' => 'پرسش رضایت پس از خرید',
    ];

    /** The verb at the end of an action, as a Persian predicate with its tone. */
    private const VERBS = [
        'created' => ['ساخته شد', 'green'], 'added' => ['اضافه شد', 'green'], 'saved' => ['ذخیره شد', 'primary'],
        'deleted' => ['حذف شد', 'rose'], 'removed' => ['برداشته شد', 'rose'], 'voided' => ['باطل شد', 'rose'],
        'updated' => ['ویرایش شد', 'primary'], 'edited' => ['ویرایش شد', 'primary'], 'set' => ['تنظیم شد', 'primary'],
        'changed' => ['تغییر کرد', 'primary'], 'toggled' => ['روشن یا خاموش شد', 'gray'], 'enabled' => ['روشن شد', 'green'],
        'disabled' => ['خاموش شد', 'gray'], 'approved' => ['تأیید شد', 'green'], 'rejected' => ['رد شد', 'rose'],
        'refused' => ['رد شد', 'rose'], 'suspended' => ['تعلیق شد', 'rose'], 'reactivated' => ['دوباره فعال شد', 'green'],
        'closed' => ['بسته شد', 'gray'], 'reopened' => ['دوباره باز شد', 'amber'], 'scheduled' => ['زمان‌بندی شد', 'sky'],
        'cancelled' => ['لغو شد', 'gray'], 'unscheduled' => ['از زمان‌بندی خارج شد', 'gray'], 'stopped' => ['متوقف شد', 'amber'],
        'reset' => ['بازنشانی شد', 'amber'], 'rotated' => ['عوض شد', 'amber'], 'revoked' => ['باطل شد', 'rose'],
        'imported' => ['وارد شد', 'sky'], 'synced' => ['همگام شد', 'sky'], 'cloned' => ['کپی شد', 'primary'],
        'reordered' => ['جابه‌جا شد', 'gray'], 'repriced' => ['قیمت‌گذاری شد', 'primary'], 'viewed' => ['مشاهده شد', 'gray'],
        'export' => ['خروجی گرفته شد', 'sky'], 'connected' => ['وصل شد', 'green'], 'disconnected' => ['قطع شد', 'amber'],
        'reversed' => ['برگشت خورد', 'amber'], 'refunded' => ['بازپرداخت شد', 'amber'], 'delivered' => ['تحویل شد', 'green'],
        'retried' => ['دوباره تلاش شد', 'sky'], 'promoted' => ['ارتقا یافت', 'green'], 'assigned' => ['واگذار شد', 'sky'],
        'released' => ['آزاد شد', 'gray'], 'resent' => ['دوباره فرستاده شد', 'sky'], 'adjusted' => ['اصلاح شد', 'primary'],
        'matched_by_hand' => ['دستی تطبیق داده شد', 'primary'], 'blocked' => ['مسدود شد', 'rose'],
    ];

    private static function personName(?BotUser $u): string
    {
        if ($u === null) {
            return '—';
        }
        $name = trim((string) ($u->first_name ?? ''));

        return $name !== '' ? $name : ($u->username ? '@'.$u->username : (string) $u->telegram_id);
    }

    /** @return array{0: Carbon, 1: Carbon} the start of this window and of the one before it */
    private function windows(): array
    {
        $from = now()->subDays(self::WINDOW - 1)->startOfDay();

        return [$from, $from->copy()->subDays(self::WINDOW)];
    }

    /**
     * One value per day since [from] — the sparkline. Grouped by the database (DATE() means the
     * same in MySQL and SQLite; the column holds wall-clock time), filled with zeros.
     *
     * @param  Builder<Model>  $query
     * @return list<int>
     */
    private function daily($query, string $aggregate, Carbon $from): array
    {
        $byDay = (clone $query)->where('created_at', '>=', $from)
            ->selectRaw("DATE(created_at) as d, {$aggregate} as v")->groupBy('d')->pluck('v', 'd')->all();
        $out = [];
        for ($day = $from->copy(); $day->lte(now()); $day->addDay()) {
            $out[] = (int) ($byDay[$day->toDateString()] ?? 0);
        }

        return $out;
    }
}
