<?php

namespace App\Bot\Screens;

use App\Accounting\Period;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\ExchangeRate;
use App\Support\AdminNav;
use App\Support\AdminPanelScope;
use App\Support\BroadcastReach;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\SaleSource;
use App\Support\ShopAnalytics;
use App\Support\Stars;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * What the shop actually did — by plan, by panel, by payment rail, by person.
 *
 * Nine tenths of the file called «custom gateway handlers» was this, which is the sort of thing that
 * happens when a screen has no obvious home and lands in whatever file was open.
 *
 * ── Every figure is scoped and every list is bounded ────────────────────────────────────────
 *
 * These are read-only screens, so the whole risk surface is the two things read-only screens get
 * wrong. Every query is scoped to the tenant, because a leaderboard is exactly the shape that leaks
 * another shop's customers if a `where tenant_id` goes missing; and every list has a limit, because
 * «top users» on a shop with 40 000 of them is a message Telegram will not send and a query the
 * database will feel.
 *
 * The breakdowns exist in this particular set because each answers a decision a seller makes: which
 * plan to promote, which panel is carrying the load, which payment rail to keep paying for, and which
 * customers to look after.
 */
class StatsScreen extends BotScreen
{
    /**
     * @param  string  $day  `today` or `yesterday` — which day the «day» figures describe
     */
    public function index(BotContext $context, string $day = 'today'): void
    {
        if (! $this->requireAdmin($context, 'stats')) {
            return;
        }
        $yesterday = $day === 'yesterday';

        // An admin the owner limited to some panels gets a dashboard of those panels only.
        if (($allowed = AdminPanelScope::panelsFor($context->tenant, $context->telegramId())) !== null) {
            $this->limitedIndex($context, $allowed, $yesterday);

            return;
        }

        $tid = $context->tenant->id;
        $f = fn ($n) => number_format((int) $n);
        // The figures are headline()'s: one definition for this screen and the mini app's stats page.
        [$today, $w7, $w30, $all, $users, $usersToday, $activeSvc, $expiredSvc, $pending, $blocked] = self::headline($context->tenant);

        // «آمار روز قبل رو بتونیم ببینیم عالی میشه» — a seller who opens this in the morning finds
        // «امروز» nearly empty, and yesterday, the day they actually want to judge, was nowhere: only
        // folded into «۷ روز اخیر». So the day the «day» figures describe is a choice. Yesterday is a
        // closed window (midnight to midnight), so it is compared as a whole day, not «تا این لحظه».
        $dayName = 'امروز';
        if ($yesterday) {
            $dayName = 'دیروز';
            [$today, $usersToday] = self::yesterdayFigures($tid);
        }

        $text = '📈 آمار و گزارش'.($yesterday ? ' — دیروز '.Jalali::date(now()->subDay()) : '')."\n━━━━━━━━━━━━━━\n"
            ."💰 فروش (تعداد · درآمد):\n"
            ."• {$dayName}: {$f($today['n'])} · {$f($today['s'])} ت\n"
            ."• ۷ روز اخیر: {$f($w7['n'])} · {$f($w7['s'])} ت\n"
            ."• ۳۰ روز اخیر: {$f($w30['n'])} · {$f($w30['s'])} ت\n"
            ."• کل: {$f($all['n'])} · {$f($all['s'])} ت\n"
            // Free deliveries are real activity but not revenue, so they get their own line rather
            // than inflating the sales count.
            .($all['free'] > 0
                ? "🎁 تحویل رایگان (هدیه/تست): {$dayName} {$f($today['free'])} · کل {$f($all['free'])}\n"
                : '')
            .($all['ext'] > 0
                ? "➕ تمدید رایگان (روز هدیه): {$dayName} {$f($today['ext'])} · کل {$f($all['ext'])}\n"
                : '')
            .($all['topup'] > 0
                ? "👛 شارژ کیف پول (فروش نیست): {$dayName} {$f($today['topup'])} · کل {$f($all['topup'])} ت\n"
                : '')
            .self::todayVsAverage((int) $today['s'], (int) $w30['s'], $context->tenant, $yesterday)
            ."━━━━━━━━━━━━━━\n"
            ."👥 کاربران: {$f($users)} ({$dayName} +{$f($usersToday)})\n"
            // Who the shop can no longer write to. Said here because it is the one figure that
            // explains a broadcast reaching fewer people than «کاربران» — see BroadcastReach. Only
            // when there is someone: a zero line is a figure with nothing to act on.
            .($blocked > 0 ? "🚫 ربات را بلاک کرده‌اند: {$f($blocked)}\n" : '')
            ."🟢 سرویس فعال: {$f($activeSvc)}  ·  ⛔️ منقضی: {$f($expiredSvc)}\n"
            ."⏳ در انتظار پرداخت: {$f($pending)}\n"
            .self::servers($context->tenant)
            ."\n".'برای گزارش دقیق‌تر، یکی را انتخاب کنید 👇';

        $kb = new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton(($yesterday ? '' : '✅ ').'📅 امروز', callback_data: 'stats:day:today'),
            new InlineKeyboardButton(($yesterday ? '✅ ' : '').'📅 دیروز', callback_data: 'stats:day:yesterday'),
        );
        // Today's rates as chips — read-only labels the seller glances at, not buttons that do things.
        if (($rates = self::rateChips($context->tenant)) !== []) {
            $kb->addRow(...$rates);
        }
        $kb
            ->addRow(
                new InlineKeyboardButton('📦 به تفکیک پلن', callback_data: 'stats:plans'),
                new InlineKeyboardButton('🖥 به تفکیک پنل', callback_data: 'stats:panels'),
            )
            ->addRow(
                new InlineKeyboardButton('💳 روش پرداخت', callback_data: 'stats:rails'),
                new InlineKeyboardButton('🏆 کاربران برتر', callback_data: 'stats:top'),
            );
        // Group + reseller breakdowns are an owner-level view (a reseller sub-bot doesn't manage them).
        if ($context->tenant->type !== 'reseller') {
            $kb->addRow(
                new InlineKeyboardButton('👥 آمار گروه‌ها', callback_data: 'stats:groups'),
                new InlineKeyboardButton('🤝 آمار نمایندگان', callback_data: 'stats:resellers'),
            );
        }
        // Wide and on its own row, because it is the question the other nine breakdowns cannot
        // answer: they all say WHAT sold, and none of them says what made it sell.
        $kb->addRow(new InlineKeyboardButton('📣 فروش از کدام کانال', callback_data: 'stats:sources'));
        $kb->addRow(
            new InlineKeyboardButton('🎁 تبدیل تست→خرید', callback_data: 'stats:trial'),
            new InlineKeyboardButton('⏳ رو‌به‌انقضا', callback_data: 'stats:expiring'),
        )
            ->addRow(new InlineKeyboardButton('🌟 نظرسنجی مشتریان', callback_data: 'stats:feedback'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:money'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The figures every day-view starts from — windows of sales, customers, services — as the bot's
     * stats screen and the mini app's staff stats page both read them.
     *
     * SALES only, with free deliveries, gifted days and wallet loads as figures of their own. The
     * definitions live in ShopAnalytics, which the web dashboard reads too, so the two can never
     * disagree about the same shop. The system mints paid zero-amount orders for bulk gifts, gift
     * claims, family children, referral days and trials; counting those as sales is how this screen
     * once reported «امروز: ۳۷ · ۰ ت». Wallet loads are money that arrived and is not a sale — inside
     * the sales figure they were counted twice, once as the load and again as the purchase it funded —
     * so they get a line of their own instead of vanishing.
     *
     * Cached for a minute, because this is the most expensive read in the bot: one tap ran 26
     * queries, 17 of which carry a `json_extract` predicate that cannot use an index. A minute is
     * chosen against what the number is FOR — a seller reads it to see how the day is going, not to
     * confirm an individual sale — and it means re-opening the dashboard, or paging into a breakdown
     * and back, costs nothing at all. The durable fix is promoting those JSON flags to indexed
     * columns, which is a migration and a backfill; this is the part that helps every shop today.
     *
     * @return list<mixed> today, 7 days, 30 days, all time (sales windows), customers, new customers today,
     *                     active services, expired services, pending orders, blocked customers
     */
    public static function headline(Tenant $tenant): array
    {
        $analytics = ShopAnalytics::forTenant($tenant->id);
        $win = fn (?Carbon $since) => $analytics->salesWindow($since);

        return Cache::remember(
            "stats:head:{$tenant->id}",
            now()->addMinute(),
            function () use ($win, $analytics, $tenant) {
                $services = $analytics->services();

                return [
                    $win(now()->startOfDay()),
                    $win(now()->subDays(7)),
                    $win(now()->subDays(30)),
                    $win(null),
                    $analytics->newCustomers(),
                    $analytics->newCustomers(now()->startOfDay()),
                    $services['active'],
                    $services['expired'],
                    $analytics->pendingOrders(),
                    BroadcastReach::count($tenant),
                ];
            },
        );
    }

    /**
     * The dashboard for an admin the owner limited to some panels (AdminPanelScope).
     *
     * Sales and services on those panels only, and none of the figures that cannot be split by panel —
     * customers, pending orders, wallet loads, free deliveries, the day-against-average line. A
     * shop-wide figure beside a filtered one would let the hidden panels be worked out by subtraction.
     * The only breakdown offered is «🖥 به تفکیک پنل», filtered the same way; every other one refuses
     * (requireWholeShopView), because they all read the whole shop.
     *
     * @param  list<int>  $allowed
     */
    private function limitedIndex(BotContext $context, array $allowed, bool $yesterday): void
    {
        [$day, $w7, $w30, $all, $activeSvc, $expiredSvc] = self::limitedHeadline($context->tenant, $allowed, $yesterday);
        $f = fn ($n) => number_format((int) $n);
        $dayName = $yesterday ? 'دیروز' : 'امروز';

        $text = '📊 آمار و گزارش'.($yesterday ? ' — دیروز '.Jalali::date(now()->subDay()) : '')."\n━━━━━━━━━━━━━━\n"
            ."🖥 فقط پنل‌هایی که مدیر ربات برای شما باز کرده است.\n\n"
            ."💰 فروش (تعداد · درآمد):\n"
            ."• {$dayName}: {$f($day['n'])} · {$f($day['s'])} ت\n"
            ."• ۷ روز اخیر: {$f($w7['n'])} · {$f($w7['s'])} ت\n"
            ."• ۳۰ روز اخیر: {$f($w30['n'])} · {$f($w30['s'])} ت\n"
            ."• کل: {$f($all['n'])} · {$f($all['s'])} ت\n"
            ."━━━━━━━━━━━━━━\n"
            ."🟢 سرویس فعال: {$f($activeSvc)}  ·  ⛔️ منقضی: {$f($expiredSvc)}\n"
            .self::servers($context->tenant, $allowed)
            .($allowed === [] ? "\nهنوز هیچ پنلی برای شما باز نشده است.\n" : '');

        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton(($yesterday ? '' : '✅ ').'📅 امروز', callback_data: 'stats:day:today'),
                new InlineKeyboardButton(($yesterday ? '✅ ' : '').'📅 دیروز', callback_data: 'stats:day:yesterday'),
            )
            ->addRow(new InlineKeyboardButton('🖥 به تفکیک پنل', callback_data: 'stats:panels'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:money'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * headline()'s sales windows and service counts, for the panels one limited admin may see.
     *
     * Read from panelSales(), so revenue is credited to a panel by the one rule the statement and the
     * web dashboard use (Order::panelIds). A sale on no panel is in nobody's allowed list.
     *
     * Returns, in order: the day (today or yesterday), 7 days, 30 days, all time, active services,
     * expired services.
     *
     * @param  list<int>  $allowed
     * @return array{0: array{n:int,s:int}, 1: array{n:int,s:int}, 2: array{n:int,s:int}, 3: array{n:int,s:int}, 4: int, 5: int}
     */
    public static function limitedHeadline(Tenant $tenant, array $allowed, bool $yesterday = false): array
    {
        $sum = function (string $window) use ($tenant, $allowed): array {
            $n = 0;
            $s = 0;
            foreach (self::panelSales($tenant, $window) as $row) {
                if ($row['panel_id'] !== null && in_array((int) $row['panel_id'], $allowed, true)) {
                    $n += (int) $row['orders'];
                    $s += (int) $row['revenue'];
                }
            }

            return ['n' => $n, 's' => $s];
        };

        $services = $allowed === []
            ? collect()
            : Account::where('tenant_id', $tenant->id)->whereIn('panel_id', $allowed)
                ->whereIn('status', ['active', 'expired'])
                ->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            $sum($yesterday ? 'yesterday' : 'today'),
            $sum('7'),
            $sum('30'),
            $sum('all'),
            (int) ($services['active'] ?? 0),
            (int) ($services['expired'] ?? 0),
        ];
    }

    /**
     * Sales per panel for one of the dashboard's windows — `today`, `yesterday`, `7`, `30` or `all`.
     *
     * Cached for a minute per shop, like headline(): ShopAnalytics::salesByPanel() walks the window's
     * orders in PHP, which is the price of its attribution rule, and every limited admin of the shop
     * reads the same rows and filters them.
     *
     * @return list<array{key:string, panel_id:?int, label:string, orders:int, revenue:int}>
     */
    public static function panelSales(Tenant $tenant, string $window): array
    {
        $when = match ($window) {
            'today' => now()->startOfDay(),
            'yesterday' => Period::between(now()->subDay()->startOfDay(), now()->startOfDay()),
            '7' => now()->subDays(7),
            '30' => now()->subDays(30),
            default => null,
        };
        $key = "stats:panelsales:{$tenant->id}:{$window}".($window === 'yesterday' ? ':'.now()->subDay()->toDateString() : '');

        return Cache::remember($key, now()->addMinute(), fn (): array => ShopAnalytics::forTenant($tenant->id)->salesByPanel($when));
    }

    /**
     * Yesterday's sales window and new customers — a closed window (midnight to midnight), compared
     * as a whole day, not «تا این لحظه».
     *
     * @return array{0: array<string,int>, 1: int}
     */
    public static function yesterdayFigures(int $tenantId): array
    {
        $analytics = ShopAnalytics::forTenant($tenantId);
        $from = now()->subDay()->startOfDay();

        return Cache::remember(
            "stats:yesterday:{$tenantId}:".$from->toDateString(),
            now()->addMinute(),
            function () use ($analytics, $from) {
                $window = Period::between($from, $from->copy()->addDay());

                return [$analytics->salesWindow($window), $analytics->newCustomers($window)];
            },
        );
    }

    /**
     * A day's revenue against the average day of the last 30 — 1.0 is a normal day, null when the
     * shop has no history to compare with.
     *
     * Over the days the shop has actually been selling, up to 30: a shop opened last week divided by
     * 30 reads every ordinary day as «۲۰۰۰٪ میانگین».
     */
    public static function dayRatio(int $day, int $last30, Tenant $tenant): ?float
    {
        $days = max(1, min(30, (int) ($tenant->created_at?->startOfDay()->diffInDays(now()->startOfDay()) ?? 29) + 1));
        $average = $last30 / $days;

        return $average <= 0 ? null : $day / $average;
    }

    /**
     * «How is today going?» as one line: today's revenue against the daily average of the last 30
     * days. A total on its own — «امروز ۴۵۰٬۰۰۰ ت» — says nothing until it is compared with a normal day.
     */
    private static function todayVsAverage(int $today, int $last30, Tenant $tenant, bool $yesterday = false): string
    {
        $ratio = self::dayRatio($today, $last30, $tenant);
        if ($ratio === null) {
            return '';
        }

        // A finished day is compared as one: no «تا این لحظه».
        if ($yesterday) {
            return $ratio > 1
                ? '🔥 دیروز '.Num::persian((string) (int) round($ratio * 100)).'٪ یک روز معمول — بهتر از معمول'."\n"
                : '📈 دیروز نسبت به یک روز معمول: '.Ui::bar($ratio)."\n";
        }

        // «تا این لحظه»: a morning is a part of a day, compared with whole days.
        return $ratio > 1
            ? '🔥 امروز تا این لحظه '.Num::persian((string) (int) round($ratio * 100)).'٪ یک روز معمول — بهتر از معمول'."\n"
            : '📈 امروز تا این لحظه نسبت به یک روز معمول: '.Ui::bar($ratio)."\n";
    }

    /**
     * One panel's state as the bot's «🖥 سرورها» block reads it — shared with the mini app's server list.
     *
     * `rank` sorts trouble first. One failed probe is not «down» yet (the panel still sells until it
     * fails again), and a server never probed — or not probed for hours — has no state to show.
     *
     * @return array{rank: int, key: string, icon: string, ms: string, latencyMs: int|null}
     */
    public static function panelState(Panel $p): array
    {
        $health = is_array($p->health) ? $p->health : [];
        $stale = $p->last_health_at === null || $p->last_health_at->lt(now()->subHours(3));
        $latency = isset($health['latencyMs']) ? (int) $health['latencyMs'] : null;

        [$rank, $key, $icon] = match (true) {
            $p->status === 'disabled' => [4, 'disabled', '⏸'],
            $p->status === 'unreachable' => [0, 'down', '🔴'],
            ($health['reachable'] ?? null) === false => [1, 'degraded', '🟡'],
            $health === [] || $stale => [2, 'unknown', '⚪️'],
            default => [3, 'up', '🟢'],
        };

        return [
            'rank' => $rank, 'key' => $key, 'icon' => $icon,
            'ms' => $key === 'up' && $latency !== null ? ' · '.Num::persian((string) $latency).'ms' : '',
            'latencyMs' => $latency,
        ];
    }

    /**
     * «🖥 سرورها»: each panel's state, how fast it last answered and how many services it carries —
     * the «System Status» an owner opens the dashboard to check, from what the health check stored.
     */
    /** @param  list<int>|null  $only  the panels a limited admin may see (AdminPanelScope) */
    private static function servers(Tenant $tenant, ?array $only = null): string
    {
        $all = $tenant->panels()->get();
        if ($only !== null) {
            $all = $all->filter(fn (Panel $p): bool => in_array((int) $p->id, $only, true))->values();
        }
        if ($all->isEmpty()) {
            return '';
        }

        // Trouble first, so a down server is never the one cut off by the limit below.
        $state = function (Panel $p): array {
            $state = self::panelState($p);

            return [$state['rank'], $state['icon'], $state['ms']];
        };
        $panels = $all->sortBy(fn ($p) => [$state($p)[0], $p->id])->values();
        $shown = $panels->take(8);

        $active = Account::where('tenant_id', $tenant->id)->where('status', 'active')
            ->whereIn('panel_id', $shown->pluck('id'))
            ->selectRaw('panel_id, count(*) as n')->groupBy('panel_id')->pluck('n', 'panel_id');

        $lines = ['━━━━━━━━━━━━━━', '🖥 سرورها:'];
        foreach ($shown as $p) {
            [, $icon, $ms] = $state($p);
            $lines[] = $icon.' '.Ui::label((string) $p->name, 24).$ms.' · '.Num::persian((string) (int) ($active[$p->id] ?? 0)).' سرویس فعال';
        }
        if ($panels->count() > $shown->count()) {
            $lines[] = '… و '.Num::persian((string) ($panels->count() - $shown->count())).' سرور دیگر — «🖥 به تفکیک پنل»';
        }

        return implode("\n", $lines)."\n";
    }

    /** @return list<InlineKeyboardButton> */
    private static function rateChips(Tenant $tenant): array
    {
        $rates = app(ExchangeRate::class);
        $chips = [];
        if (($usd = (int) ($rates->market() ?? 0)) > 0) {
            $chips[] = Ui::inert('💵 دلار · '.number_format($usd));
        }
        if (($ton = (int) ($rates->ton() ?? 0)) > 0) {
            $chips[] = Ui::inert('💎 TON · '.number_format($ton));
        }
        if (($star = Stars::rate($tenant)) > 0) {
            $chips[] = Ui::inert('⭐ استارز · '.number_format($star));
        }

        return $chips;
    }

    private function backRow(): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:stats'),
        );
    }

    /**
     * «📣 فروش از کدام کانال» — revenue by the thing that earned it.
     *
     * One list covering every channel, including the broadcast, which is what sellers actually use.
     *
     * One grouped aggregate whatever the shop's volume, because the source is a column stamped when
     * the order was paid rather than something reconstructed from joined tables at read time.
     * See Support\SaleSource, which also states the precedence the screen quotes below.
     */
    public function bySource(BotContext $context, int $days = 30): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }

        $days = max(1, min(365, $days));
        $rows = SaleSource::report($context->tenant, $days);
        $total = array_sum(array_column($rows, 'revenue'));

        $lines = [
            Ui::field('🗓', 'بازه', Num::persian((string) $days).' روز اخیر'),
            '',
        ];

        if ($rows === []) {
            $lines[] = 'در این بازه فروشی ثبت نشده است.';
        } else {
            foreach ($rows as $row) {
                $share = $total > 0 ? (int) round($row['revenue'] / $total * 100) : 0;
                $lines[] = $row['label'];
                $lines[] = '   '.Num::persian((string) $row['orders']).' فروش · '
                    .Num::persian(number_format($row['revenue'])).' ت ('.Num::persian((string) $share).'٪)'
                    .' · میانگین '.Num::persian(number_format($row['aov'])).' ت';
            }
            $lines[] = '';
            $lines[] = Ui::field('💰', 'جمع', Num::persian(number_format($total)).' تومان');
        }

        $lines[] = '';
        // The rule, stated, because it is a judgement and not a measurement: an order can honestly
        // belong to three channels and this picks one of them.
        $lines[] = 'هر فروش فقط به یک کانال نسبت داده می‌شود، به این ترتیب: کدی که مشتری زده، بعد پیام همگانی '
            .Num::persian((string) SaleSource::BROADCAST_WINDOW_HOURS).' ساعت اخیر، بعد همکار فروش، لینک ردیاب، معرف، و در آخر مستقیم.';
        $lines[] = 'سفارش‌های قدیمی‌تر از این قابلیت «نامشخص» گزارش می‌شوند.';

        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('۷ روز', callback_data: 'stats:sources:7'),
                new InlineKeyboardButton('۳۰ روز', callback_data: 'stats:sources:30'),
                new InlineKeyboardButton('۹۰ روز', callback_data: 'stats:sources:90'),
            )
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:stats'));

        $context->bot->editMessageText(text: Ui::screen('📣 فروش از کدام کانال', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Sales grouped by plan (top 12 by revenue). */
    public function byPlan(BotContext $context, int $days = 30): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $rows = ShopAnalytics::forTenant($context->tenant)->salesByPlan($this->rangeStart($days), limit: 12);

        $lines = ['📦 فروش به تفکیک پلن — '.$this->rangeLabel($days), '━━━━━━━━━━━━━━'];
        foreach ($rows as $r) {
            $lines[] = "• {$r['label']}: {$r['orders']} فروش · ".number_format($r['revenue']).' ت';
        }
        if ($rows === []) {
            $lines[] = 'در این بازه فروشی ثبت نشده.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->rangeRows('stats:plans', $days));
        $context->bot->answerCallbackQuery();
    }

    /** Null is «از ابتدا»: 0, or anything a hand-made callback puts there. */
    private function rangeStart(int $days): ?Carbon
    {
        return in_array($days, [7, 30, 90], true) ? now()->subDays($days) : null;
    }

    private function rangeLabel(int $days): string
    {
        return $this->rangeStart($days) === null ? 'از ابتدا' : Num::persian((string) $days).' روز اخیر';
    }

    /** These breakdowns only ever showed the shop's whole life, where last month's change is invisible. */
    private function rangeRows(string $of, int $days): InlineKeyboardMarkup
    {
        $button = fn (int $d, string $label): InlineKeyboardButton => new InlineKeyboardButton(($d === $days ? '✅ ' : '').$label, callback_data: $of.':'.$d);

        return new InlineKeyboardMarkup()
            ->addRow($button(7, '۷ روز'), $button(30, '۳۰ روز'), $button(90, '۹۰ روز'), $button(0, 'همه'))
            ->addRow(new InlineKeyboardButton('🔙 آمار و گزارش', callback_data: 'admin:stats'));
    }

    /** Active/total services grouped by server (panel). */
    public function byPanel(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'stats')) {
            return;
        }
        // A limited admin sees their own panels' rows and nothing else — not even «بدون سرور».
        $allowed = AdminPanelScope::panelsFor($context->tenant, $context->telegramId());
        $mine = fn (array $r): bool => $allowed === null
            || ($r['panel_id'] !== null && in_array((int) $r['panel_id'], $allowed, true));

        $rows = array_values(array_filter(ShopAnalytics::forTenant($context->tenant)->servicesByPanel(), $mine));
        $sales30 = array_values(array_filter(self::panelSales($context->tenant, '30'), $mine));
        $today = [];
        foreach (self::panelSales($context->tenant, 'today') as $r) {
            $today[$r['key']] = $r;
        }

        $f = fn ($n) => number_format((int) $n);
        $lines = ['🖥 به تفکیک پنل', '━━━━━━━━━━━━━━'];
        if ($allowed !== null) {
            $lines[] = 'فقط پنل‌هایی که مدیر ربات برای شما باز کرده است.';
            $lines[] = '';
        }
        // Sales per panel — what the owner asked to see split — then the services each one carries.
        $lines[] = '💰 فروش ۳۰ روز اخیر (تعداد · درآمد):';
        foreach ($sales30 as $r) {
            $t = $today[$r['key']] ?? null;
            $lines[] = "• {$r['label']}: {$f($r['orders'])} · {$f($r['revenue'])} ت"
                .($t ? " (امروز {$f($t['orders'])} · {$f($t['revenue'])} ت)" : '');
        }
        if ($sales30 === []) {
            $lines[] = 'فروشی در این ۳۰ روز ثبت نشده.';
        }
        $lines[] = '━━━━━━━━━━━━━━';
        $lines[] = '🟢 سرویس‌ها (فعال / کل):';
        foreach ($rows as $r) {
            $lines[] = "• {$r['label']}: {$r['active']} فعال / {$r['total']} کل";
        }
        if ($rows === []) {
            $lines[] = 'سرویسی ثبت نشده.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->backRow());
        $context->bot->answerCallbackQuery();
    }

    /** Sales by the rail that settled them, so the rows add up to the revenue on the page before. */
    public function byRail(BotContext $context, int $days = 30): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $rows = ShopAnalytics::forTenant($context->tenant)->salesByRail($this->rangeStart($days));
        $total = array_sum(array_column($rows, 'revenue'));
        $lines = ['💳 فروش به تفکیک روش پرداخت — '.$this->rangeLabel($days), '━━━━━━━━━━━━━━'];
        foreach ($rows as $r) {
            $share = $total > 0 ? (int) round($r['revenue'] / $total * 100) : 0;
            $lines[] = "• {$r['label']}: {$r['orders']} فروش · ".number_format($r['revenue'])." ت ({$share}٪)";
        }
        if ($rows === []) {
            $lines[] = 'در این بازه فروشی ثبت نشده.';
        } else {
            $lines[] = '';
            $lines[] = '💰 جمع: '.number_format($total).' تومان';
            $lines[] = 'ℹ️ شارژ کیف پول فروش نیست و اینجا نمی‌آید؛ خریدی که از کیف پول پرداخت شده زیر «کیف پول» است.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->rangeRows('stats:rails', $days));
        $context->bot->answerCallbackQuery();
    }

    /** Menu of top-user leaderboards (برترین کاربران). */
    public function leaderboards(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $kb = new InlineKeyboardMarkup()
            ->addRow(
                new InlineKeyboardButton('💳 بیشترین خرید', callback_data: 'topu:spend'),
                new InlineKeyboardButton('📦 بیشترین سرویس فعال', callback_data: 'topu:active'),
            )
            ->addRow(
                new InlineKeyboardButton('💰 بیشترین شارژ حساب', callback_data: 'topu:charge'),
                new InlineKeyboardButton('👛 بیشترین موجودی', callback_data: 'topu:balance'),
            )
            ->addRow(
                new InlineKeyboardButton('👥 بیشترین دعوت موفق', callback_data: 'topu:refs'),
            )
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:stats'));
        $context->bot->editMessageText(text: "🏆 کاربران برتر\n━━━━━━━━━━━━━━\nیک فهرست را انتخاب کنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Top-10 users for one metric: spend / active-services / wallet-charge / balance. */
    public function topUsers(BotContext $context, string $kind): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $tid = $context->tenant->id;

        // Each kind → [title, rows(collection of {bot_user_id, val}), value-formatter].
        [$title, $rows, $fmt] = match ($kind) {
            'active' => [
                '📦 بیشترین سرویس فعال',
                Account::where('tenant_id', $tid)->where('status', 'active')
                    ->selectRaw('bot_user_id, COUNT(*) val')->groupBy('bot_user_id')->orderByDesc('val')->limit(10)->get(),
                fn ($v) => number_format((int) $v).' سرویس',
            ],
            'charge' => [
                '💰 بیشترین شارژ حساب',
                WalletTransaction::where('tenant_id', $tid)->where('type', 'topup')->where('amount', '>', 0)
                    ->selectRaw('bot_user_id, SUM(amount) val')->groupBy('bot_user_id')->orderByDesc('val')->limit(10)->get(),
                fn ($v) => number_format((int) $v).' ت',
            ],
            // Who actually brings people in — the one report that says whether the referral settings
            // are doing anything. Counted on `referrer_id`, so it is «invited», not «invited and
            // bought»: the reward has its own gate for that.
            'refs' => [
                '👥 بیشترین دعوت موفق',
                BotUser::where('tenant_id', $tid)->whereNotNull('referrer_id')
                    ->selectRaw('referrer_id as bot_user_id, COUNT(*) val')
                    ->groupBy('referrer_id')->orderByDesc('val')->limit(10)->get(),
                fn ($v) => number_format((int) $v).' نفر',
            ],
            'balance' => [
                '👛 بیشترین موجودی کیف پول',
                BotUser::where('tenant_id', $tid)->where('wallet_balance', '>', 0)
                    ->selectRaw('id as bot_user_id, wallet_balance val')->orderByDesc('wallet_balance')->limit(10)->get(),
                fn ($v) => number_format((int) $v).' ت',
            ],
            default => [
                '💳 بیشترین خرید',
                // `sales()` rather than an inline status list: this leaderboard had its own copy and
                // ranked a customer who charged a wallet twice for the same money.
                collect(ShopAnalytics::forTenant($tid)->topSpenders())->map(fn (array $r) => (object) $r),
                fn ($v) => number_format((int) $v).' ت',
            ],
        };

        $users = BotUser::whereIn('id', $rows->pluck('bot_user_id'))->get()->keyBy('id');
        $lines = [$title, '━━━━━━━━━━━━━━'];
        $rank = 1;
        foreach ($rows as $r) {
            $u = $users[$r->bot_user_id] ?? null;
            $who = trim((string) ($u?->first_name ?? '')) ?: 'کاربر';
            $who .= $u?->username ? ' @'.$u->username : '';
            $lines[] = "{$rank}) {$who} — ".$fmt($r->val);
            $rank++;
        }
        if ($rows->isEmpty()) {
            $lines[] = 'داده‌ای ثبت نشده.';
        }
        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'stats:top'));
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Sales / members / active services grouped by customer user-group (آمار به تفکیک گروه‌ها). */
    public function byGroup(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        // Each group, plus a synthetic «بدون گروه» bucket; groups with no members are left out.
        $rows = ShopAnalytics::forTenant($context->tenant)->salesByGroup();

        $lines = ['👥 آمار به تفکیک گروه کاربری', '━━━━━━━━━━━━━━'];
        foreach ($rows as $r) {
            $lines[] = "• {$r['label']}: {$r['members']} کاربر · {$r['active']} سرویس فعال · ".number_format($r['revenue']).' ت';
        }
        if ($rows === []) {
            $lines[] = 'کاربری ثبت نشده.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->backRow());
        $context->bot->answerCallbackQuery();
    }

    /** Reseller statistics section (آمار نمایندگان) — list by credit, owner only. */
    public function resellers(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $resellers = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')
            ->orderByDesc('credit')->limit(30)->get();

        $active = $resellers->where('status', 'active')->count();
        $totalCredit = (int) $resellers->sum('credit');
        $lines = [
            '🤝 آمار نمایندگان',
            '━━━━━━━━━━━━━━',
            'تعداد: '.number_format($resellers->count())." (فعال: {$active})",
            'مجموع اعتبار: '.number_format($totalCredit).' تومان',
            '',
        ];
        $kb = new InlineKeyboardMarkup;
        foreach ($resellers as $r) {
            $u = $r->botUser;
            $who = trim((string) ($u?->first_name ?? '')) ?: ('کاربر '.($u?->telegram_id ?? '?'));
            $badge = $r->status === 'active' ? '🟢' : '🔴';
            $tier = $r->isAdvanced() ? 'N2' : 'N';
            $lines[] = "{$badge} {$who} [{$tier}] — اعتبار ".number_format((int) $r->credit).' ت';
            $kb->addRow(new InlineKeyboardButton("📊 {$who}", callback_data: "rstat:{$r->id}"));
        }
        if ($resellers->isEmpty()) {
            $lines[] = 'نماینده‌ای ثبت نشده.';
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:stats'));
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Full detail for one reseller: credit, tier, ceiling/expiry, and their own-bot activity. */
    public function resellerDetail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $r = Reseller::where('parent_tenant_id', $context->tenant->id)->with('botUser')->find($id);
        if (! $r) {
            $context->bot->answerCallbackQuery(text: 'این نماینده پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $u = $r->botUser;
        $who = trim((string) ($u?->first_name ?? '')) ?: 'کاربر';
        $who .= $u?->username ? ' @'.$u->username : '';

        // Own-bot activity, if the reseller runs a white-label sub-bot.
        $customers = $sales = $revenue = 0;
        $botIds = $r->botIds();   // every bot they run — a reseller may have several
        $liveBots = $r->liveBots()->count();
        if ($botIds !== []) {
            // Read from the owner's bot, about the reseller's SUB-tenants — so the automatic
            // scope (bound to the owner) would report every reseller as having zero customers.
            $customers = BotUser::acrossTenants()->whereIn('tenant_id', $botIds)->count();
            $sub = Order::acrossTenants()->whereIn('tenant_id', $botIds)->sales();
            $sales = (clone $sub)->count();
            $revenue = (int) $sub->sum('amount');
        }
        $expiry = $r->isAdvanced() && $r->expires_at ? Jalali::date($r->expires_at) : '—';
        $ceiling = $r->isAdvanced() && $r->credit_ceiling > 0 ? number_format((int) $r->credit_ceiling).' ت' : '—';

        $text = "📊 نماینده: {$who}\n━━━━━━━━━━━━━━\n"
            .'🆔 '.($u?->telegram_id ?? '—')."\n"
            .'نوع: '.$r->tierLabel().'  ·  وضعیت: '.($r->status === 'active' ? '🟢 فعال' : '🔴 معلق')."\n"
            .'💳 اعتبار: '.number_format((int) $r->credit)." تومان\n"
            ."🧾 سقف بدهی: {$ceiling}  ·  ⏳ انقضا: {$expiry}\n"
            .'🎯 کف خرید ماهانه: '.number_format((int) $r->monthly_min)." تومان\n"
            .($botIds !== []
                ? "🤖 ربات‌های اختصاصی ({$liveBots}): {$customers} کاربر · {$sales} فروش · ".number_format($revenue).' ت'
                : '🤖 ربات اختصاصی ندارد');
        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'stats:resellers'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Full statistics for a single customer (جزئیات کامل آمار کاربر). */
    public function forUser(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->with('group')->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // A customer's spend, by the one definition of a sale — a top-up they later spent is not two
        // purchases, and `$totalCharged` below already reports what they loaded.
        $paidOrders = Order::where('bot_user_id', $u->id)->sales();
        $orderCount = (clone $paidOrders)->count();
        $totalSpent = (int) (clone $paidOrders)->sum('amount');
        $firstBuy = (clone $paidOrders)->min('created_at');
        $lastBuy = (clone $paidOrders)->max('created_at');
        $totalCharged = (int) WalletTransaction::where('bot_user_id', $u->id)->where('type', 'topup')->where('amount', '>', 0)->sum('amount');
        $activeSvc = Account::where('bot_user_id', $u->id)->where('status', 'active')->count();
        $expiredSvc = Account::where('bot_user_id', $u->id)->where('status', 'expired')->count();
        $totalSvc = Account::where('bot_user_id', $u->id)->count();
        $referrals = BotUser::where('tenant_id', $context->tenant->id)->where('referrer_id', $u->id)->count();
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : '')) ?: '—';

        $text = "📊 آمار کامل کاربر\n━━━━━━━━━━━━━━\n"
            ."👤 {$name}\n🆔 {$u->telegram_id}\n"
            .'👥 گروه: '.($u->group?->name ?? 'ندارد')."\n"
            ."━━━━━━━━━━━━━━\n"
            .'💳 مجموع خرید: '.number_format($totalSpent)." ت ({$orderCount} سفارش)\n"
            .'💰 مجموع شارژ: '.number_format($totalCharged)." ت\n"
            .'👛 موجودی فعلی: '.number_format((int) $u->wallet_balance)." ت\n"
            ."📦 سرویس‌ها: {$activeSvc} فعال · {$expiredSvc} منقضی · {$totalSvc} کل\n"
            ."👥 زیرمجموعه‌ها: {$referrals} نفر\n"
            .'🛒 اولین خرید: '.($firstBuy ? Jalali::date($firstBuy) : '—')."\n"
            .'🕒 آخرین خرید: '.($lastBuy ? Jalali::date($lastBuy) : '—')."\n"
            .'📅 عضویت: '.Jalali::date($u->created_at);
        $kb = new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "auser:{$u->id}"));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Trial → paid conversion. */
    public function trials(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        ['trials' => $trials, 'converted' => $converted, 'rate' => $rate] = ShopAnalytics::forTenant($context->tenant)->trialConversion();

        $text = "🎁 تبدیل تست رایگان → خرید\n━━━━━━━━━━━━━━\n"
            .'👥 تست‌گرفته‌ها: '.number_format($trials)." نفر\n"
            .'✅ تبدیل به خرید: '.number_format($converted)." نفر\n"
            ."📈 نرخ تبدیل: {$rate}٪";
        $context->bot->editMessageText(text: $text, reply_markup: $this->backRow());
        $context->bot->answerCallbackQuery();
    }

    /**
     * Active services expiring within 3 days.
     *
     * The cap used to be a bare `limit(20)` and this screen is a WORKLIST — the shop opens it to
     * decide who to chase before they lapse. A shop with twenty-five services expiring saw twenty
     * and had no way to know the other five existed, so the five nobody called were selected by
     * nothing but the sort order. A truncation that silently drops customers about to stop paying is
     * the most expensive kind this bot has.
     *
     * Still capped — thirty rows of Persian dates is already the most a Telegram message should
     * carry, and paging a list whose whole point is «all of it, now» is the wrong shape. But the cap
     * ANNOUNCES itself, with the real total beside it, so the seller knows to work the list down and
     * come back rather than believing they have seen everything.
     */
    private const EXPIRING_ROWS = 30;

    public function expiring(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }
        $base = ShopAnalytics::forTenant($context->tenant)->expiringServices();

        $total = (clone $base)->count();
        $rows = $base->orderBy('expires_at')->limit(self::EXPIRING_ROWS)->get();

        $lines = ['⏳ سرویس‌های رو‌به‌انقضا (۳ روز آینده)', '━━━━━━━━━━━━━━'];
        if ($total > 0) {
            $lines[] = '📄 مجموع: '.Num::persian((string) $total).' سرویس';
            $lines[] = '';
        }
        foreach ($rows as $a) {
            $label = trim((string) ($a->meta['label'] ?? '')) ?: $a->external_id;
            // 👻 here too: a service the panel has lost is not one to chase for a renewal, it is one
            // to go and fix. Without the mark it sits in this list looking like ordinary churn.
            $lines[] = ($a->hasVanished() ? '👻 ' : '• ').$label.' — '.Jalali::dateTime($a->expires_at);
        }
        if ($total > self::EXPIRING_ROWS) {
            $lines[] = '';
            $lines[] = '… و '.Num::persian((string) ($total - self::EXPIRING_ROWS)).' سرویس دیگر که اینجا جا نشد'
                .' (زودترین‌ها بالا هستند — بعد از رسیدگی به این‌ها دوباره باز کنید).';
        }
        if ($total === 0) {
            $lines[] = 'سرویسی در ۳ روز آینده منقضی نمی‌شود.';
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->backRow());
        $context->bot->answerCallbackQuery();
    }

    /**
     * The satisfaction report: the end-of-trial star survey, and the post-purchase check-in.
     */
    public function feedback(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'stats') || ! $this->requireWholeShopView($context)) {
            return;
        }

        $trial = Feedback::where('tenant_id', $context->tenant->id)->where('kind', 'trial');
        $asked = (clone $trial)->count();
        $rated = (clone $trial)->whereNotNull('score');
        $total = (clone $rated)->count();
        $avg = $total ? round((clone $rated)->avg('score'), 2) : 0;
        $dist = (clone $rated)->selectRaw('score, COUNT(*) c')->groupBy('score')->pluck('c', 'score');

        $lines = [
            '🌟 نظرسنجی مشتریان',
            '━━━━━━━━━━━━━━',
            '🎁 تست رایگان',
            "📨 ارسال‌شده: {$asked}  ·  ✍️ پاسخ‌داده: {$total}",
            '📈 میانگین رضایت: '.($total ? "{$avg} از ۵" : '—'),
        ];
        for ($n = 5; $n >= 1; $n--) {
            $c = (int) ($dist[$n] ?? 0);
            $pct = $total ? (int) round($c / $total * 100) : 0;
            $bar = str_repeat('█', (int) round($pct / 10)) ?: '▁';
            $lines[] = str_repeat('⭐️', $n)." {$bar} {$c} ({$pct}٪)";
        }

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $this->backRow());
        $context->bot->answerCallbackQuery();
    }

    /** Customer taps a 1–5 star on the end-of-trial survey. */
    public function rateTrial(BotContext $context, int $id, int $score): void
    {
        if ($score < 1 || $score > 5) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $user = $context->user();
        $fb = Feedback::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($id);
        if (! $fb) {
            $context->bot->answerCallbackQuery(text: 'نظرسنجی یافت نشد.', show_alert: true);

            return;
        }
        if ($fb->score) {
            $context->bot->answerCallbackQuery(text: 'قبلاً امتیاز داده‌اید. ممنون! 🙏', show_alert: true);

            return;
        }
        $fb->update(['score' => $score]);

        try {
            $context->bot->editMessageText(text: "🙏 ممنون از امتیازت!\nامتیاز شما: ".str_repeat('⭐️', $score)." ({$score}/۵)");
        } catch (Throwable) {
        }
        $context->bot->answerCallbackQuery(text: 'ثبت شد ✅');
    }
}
