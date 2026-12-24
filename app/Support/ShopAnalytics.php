<?php

namespace App\Support;

use App\Accounting\Money;
use App\Accounting\Period;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Every figure a shop's statistics show, defined once — for the bot's «📊 آمار و گزارش» and for the
 * web dashboard alike.
 *
 * ── Why one class serves both ───────────────────────────────────────────────────────────────
 *
 * The bot grew its breakdowns first, each as a query inlined into the screen that printed it. A web
 * dashboard that copied those queries would have been the second definition of «revenue by plan»,
 * and the first time somebody fixed one of them — the way `sales()` was taught to drop wallet
 * top-ups — the two surfaces would start disagreeing about the same shop on the same day. So the
 * queries live here, and the screen and the widgets only render what comes back.
 *
 * ── The definitions ─────────────────────────────────────────────────────────────────────────
 *
 * A SALE is `Order::sales()`: a paid state, a real amount, not a wallet top-up (that money is
 * counted when it is spent) and not a reseller's own stock purchase (their cost, not their sale).
 * Revenue is the sum of those, dated by `orders.created_at`. A refunded order drops out of it, and
 * the refund itself is reported beside it from `Accounting\Money::refunds()`, dated by when the
 * money went back — the same figure the profit-and-loss statement subtracts.
 *
 * ── Scoping ─────────────────────────────────────────────────────────────────────────────────
 *
 * Every query names its tenants explicitly, and through `acrossTenants()` so the automatic scope
 * neither hides a reseller's sub-bots from the reseller panel nor empties the figures when a bot
 * request has a different tenant bound. The id list is fixed at construction and there is no way to
 * build one without it — a statistics class with an «all shops» default is the shape of a leak.
 *
 * The figures borrowed from elsewhere — `Money::refunds()`, `Order::panelIds()`, the `payments`
 * relation behind an abandoned invoice — query through the models' own scope, which a bound tenant
 * narrows to ITSELF: asked inside another shop's context they came back empty, so refunds read zero
 * and every sale fell into «بدون سرور». Those calls run through `unscoped()`, with the context
 * cleared; they are already confined to this class's tenants by the ids or the rows they are given.
 *
 * ── Windows ─────────────────────────────────────────────────────────────────────────────────
 *
 * A window is a `Period` (half-open, whole days in the app timezone — the dashboard's ranges) or a
 * bare `Carbon` meaning «since this instant» (the bot's rolling «۷ روز اخیر»), or null for all time.
 * Timestamps are stored as wall-clock time in the app timezone, so `DATE(created_at)` is already the
 * local day and no conversion happens in SQL.
 */
final class ShopAnalytics
{
    /** How long the web dashboard reuses a figure — an overview, not a live feed. */
    public const CACHE_MINUTES = 5;

    /** «رو‌به‌انقضا» — the same three-day horizon the bot's worklist uses. */
    public const EXPIRING_DAYS = 3;

    /** @param  non-empty-list<int>  $tenantIds */
    private function __construct(private readonly array $tenantIds) {}

    public static function forTenant(Tenant|int $tenant): self
    {
        return new self([(int) ($tenant instanceof Tenant ? $tenant->id : $tenant)]);
    }

    /**
     * Several bots read as one shop — a reseller who runs more than one sub-bot.
     *
     * An empty list becomes `[0]`, which matches no tenant: the pathological case is an empty
     * dashboard, never the whole install.
     *
     * @param  list<int>  $tenantIds
     */
    public static function forTenants(array $tenantIds): self
    {
        $ids = array_values(array_unique(array_map('intval', $tenantIds)));
        // Sorted, so the same bots in another order are the same cache entry rather than a second one.
        sort($ids);

        return new self($ids === [] ? [0] : $ids);
    }

    // ── caching ─────────────────────────────────────────────────────────────────────────────

    /**
     * One figure, cached per shop, per window and per metric.
     *
     * The value must be plain data: the store serializes it, and an Eloquent object comes back out
     * as __PHP_Incomplete_Class (see DashboardWidgetCacheTest). Every method below returns arrays
     * and scalars for that reason.
     */
    public function remember(string $metric, Period|Carbon|null $when, Closure $compute): mixed
    {
        $window = match (true) {
            $when instanceof Period => $when->startsAt->format('YmdHi').'-'.$when->endsAt->format('YmdHi'),
            $when instanceof Carbon => 'since'.$when->format('YmdHi'),
            default => 'all',
        };

        return Cache::remember(
            'shop-analytics:'.implode('-', $this->tenantIds).":{$metric}:{$window}",
            now()->addMinutes(self::CACHE_MINUTES),
            $compute,
        );
    }

    // ── headline figures ────────────────────────────────────────────────────────────────────

    /**
     * The bot dashboard's rolling window: sales, free deliveries, free extensions and top-ups.
     *
     * Free deliveries and wallet loads are real activity that is not revenue, so they come back as
     * their own figures instead of being folded into `n`/`s`. Gifted days over an EXISTING service
     * (`ext`) are kept apart from `free` too: adding them together once reported a bulk day-gift
     * over 31 services as 31 free deliveries.
     *
     * @return array{n:int, s:int, free:int, ext:int, topup:int}
     */
    public function salesWindow(Period|Carbon|null $since): array
    {
        $sales = $this->within($this->orders()->sales(), $since);

        return [
            'n' => (clone $sales)->count(),
            's' => (int) (clone $sales)->sum('amount'),
            'free' => $this->within($this->orders()->freeFulfilments(), $since)->count(),
            'ext' => $this->within($this->orders()->freeExtensions(), $since)->count(),
            'topup' => (int) $this->within($this->orders()->walletTopUps(), $since)->sum('amount'),
        ];
    }

    /** Customers who started the bot in the window. */
    public function newCustomers(Period|Carbon|null $when = null): int
    {
        return $this->within($this->users(), $when, 'bot_users.created_at')->count();
    }

    /** Orders still waiting for money, right now. */
    public function pendingOrders(): int
    {
        return $this->orders()->where('status', 'pending')->count();
    }

    /**
     * The dashboard's key figures for one window.
     *
     *  - revenue / orders / aov: sales, as defined in the class docblock
     *  - new_customers: bot users created in the window
     *  - paying_customers: distinct customers with at least one sale in the window
     *  - renewals / renewal_rate: sales of type `renew`, and their share of all sales (percent)
     *  - refunds: Money::refunds() — what was handed back in the window, by refund date
     *  - receipts: card/USDT receipts (a photo or a TXID) customers filed in the window
     *
     * @return array{revenue:int, orders:int, aov:int, new_customers:int, paying_customers:int, renewals:int, renewal_rate:float, refunds:int, receipts:int}
     */
    public function kpis(Period $period): array
    {
        $sales = $period->scope($this->orders()->sales(), 'orders.created_at');

        $orders = (clone $sales)->count();
        $revenue = (int) (clone $sales)->sum('amount');
        $renewals = (clone $sales)->where('orders.type', 'renew')->count();

        $refunds = $this->unscoped(fn (): int => array_sum(array_map(
            fn (int $id): int => Money::refunds($period, $id),
            $this->tenantIds,
        )));

        return [
            'revenue' => $revenue,
            'orders' => $orders,
            'aov' => $orders > 0 ? (int) round($revenue / $orders) : 0,
            'new_customers' => $this->newCustomers($period),
            'paying_customers' => (clone $sales)->distinct()->count('orders.bot_user_id'),
            'renewals' => $renewals,
            'renewal_rate' => $orders > 0 ? round($renewals / $orders * 100, 1) : 0.0,
            'refunds' => $refunds,
            'receipts' => $period->scope($this->receiptPayments(), 'payments.created_at')->count(),
        ];
    }

    /** Receipts filed and not yet decided — the reviewer's queue as it stands. */
    public function pendingReceipts(): int
    {
        return $this->receiptPayments()->where('payments.status', 'pending')->count();
    }

    /**
     * Sales, revenue and new customers per day, with the empty days filled in.
     *
     * Two grouped queries whatever the length of the window; the days the shop sold nothing are
     * zeros rather than gaps, because a line chart that skips a day draws a slope across it.
     *
     * @return list<array{date:string, orders:int, revenue:int, users:int}>
     */
    public function daily(Period $period): array
    {
        $sales = $period->scope($this->orders()->sales(), 'orders.created_at')
            ->selectRaw('DATE(orders.created_at) as d, COUNT(*) as c, COALESCE(SUM(orders.amount), 0) as s')
            ->groupBy('d')
            ->get()
            ->keyBy(fn ($row) => (string) $row->d);

        $users = $period->scope($this->users(), 'bot_users.created_at')
            ->selectRaw('DATE(bot_users.created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $out = [];
        // Up to the end of the window or the end of today, whichever comes first: a custom range
        // that runs into the future would otherwise draw a row of zeros that reads as a collapse.
        $last = $period->lastMoment()->min(now()->endOfDay());
        for ($day = $period->startsAt->copy(); $day->lessThanOrEqualTo($last); $day->addDay()) {
            $key = $day->toDateString();
            $out[] = [
                'date' => $key,
                'orders' => (int) ($sales[$key]->c ?? 0),
                'revenue' => (int) ($sales[$key]->s ?? 0),
                'users' => (int) ($users[$key] ?? 0),
            ];
        }

        return $out;
    }

    // ── breakdowns ──────────────────────────────────────────────────────────────────────────

    /**
     * Sales grouped by plan, largest revenue first.
     *
     * `$withUnplanned` adds the sales that carry no plan — a traffic or days top-up bought on its
     * own — as a bucket of their own, so the rows add up to the window's revenue. The bot's list is
     * plans only and leaves it off.
     *
     * @return list<array{key:string, plan_id:?int, label:string, orders:int, revenue:int}>
     */
    public function salesByPlan(Period|Carbon|null $when = null, ?int $limit = 12, bool $withUnplanned = false): array
    {
        $query = $this->within($this->orders()->sales(), $when)
            ->selectRaw('plan_id, COUNT(*) as c, SUM(amount) as s')
            ->groupBy('plan_id')
            ->orderByDesc('s');

        if (! $withUnplanned) {
            $query->whereNotNull('plan_id');
        }
        if ($limit !== null) {
            $query->limit($limit);
        }

        $rows = $query->get();
        $plans = Plan::whereIn('id', $rows->pluck('plan_id')->filter())->get()->keyBy('id');
        // Shops name a plan by its volume and sell it for one, three and six months: rows that would read
        // the same carry the duration too.
        $shared = $plans->countBy('name')->filter(fn (int $count): bool => $count > 1);
        $names = $plans->map(fn (Plan $plan): string => $shared->has($plan->name)
            ? $plan->name.' · '.$plan->durationLabel()
            : (string) $plan->name);

        return $rows->map(fn ($r): array => [
            'key' => 'plan-'.($r->plan_id ?? 'none'),
            'plan_id' => $r->plan_id !== null ? (int) $r->plan_id : null,
            'label' => $r->plan_id !== null ? (string) ($names[$r->plan_id] ?? "پلن #{$r->plan_id}") : 'بدون پلن (افزایش حجم/روز)',
            'orders' => (int) $r->c,
            'revenue' => (int) $r->s,
        ])->values()->all();
    }

    /**
     * Services per server — how many are live and how many exist. A snapshot; no window.
     *
     * @return list<array{key:string, panel_id:?int, label:string, active:int, total:int}>
     */
    public function servicesByPanel(): array
    {
        $rows = $this->accounts()
            ->selectRaw("panel_id, COUNT(*) as total, SUM(CASE WHEN status='active' THEN 1 ELSE 0 END) as act")
            ->groupBy('panel_id')
            ->get();
        $names = Panel::whereIn('id', $rows->pluck('panel_id')->filter())->pluck('name', 'id');

        return $rows->map(fn ($r): array => [
            'key' => 'panel-'.($r->panel_id ?? 'none'),
            'panel_id' => $r->panel_id ? (int) $r->panel_id : null,
            'label' => $r->panel_id ? (string) ($names[$r->panel_id] ?? "پنل #{$r->panel_id}") : 'بدون پنل (دستی)',
            'active' => (int) $r->act,
            'total' => (int) $r->total,
        ])->values()->all();
    }

    /**
     * Revenue per server, attributed the way the profit-and-loss statement attributes it.
     *
     * Through `Order::panelIds()`, so the chosen location beats the provisioned account and a moved
     * service stays credited to the server that sold it — a second rule here would credit the
     * migrated orders differently from the statement. That rule reads JSON, so this walks the
     * window's sales in chunks of three columns rather than grouping in SQL; the dashboard caches it.
     *
     * Sales with no server (a config from the ready-made pool) are a row of their own, so the rows
     * sum to the window's revenue.
     *
     * @return list<array{key:string, panel_id:?int, label:string, orders:int, revenue:int}>
     */
    public function salesByPanel(Period|Carbon|null $when = null): array
    {
        $orders = [];
        $revenue = [];

        $this->within($this->orders()->sales(), $when)
            ->select(['id', 'amount', 'meta'])
            ->chunkById(500, function ($chunk) use (&$orders, &$revenue) {
                $panels = $this->unscoped(fn (): array => Order::panelIds($chunk));
                foreach ($chunk as $order) {
                    $key = $panels[$order->id] ?? 0;
                    $orders[$key] = ($orders[$key] ?? 0) + 1;
                    $revenue[$key] = ($revenue[$key] ?? 0) + (int) $order->amount;
                }
            });

        $names = Panel::whereIn('id', array_filter(array_keys($revenue)))->pluck('name', 'id');

        $rows = [];
        foreach ($revenue as $panelId => $sum) {
            $rows[] = [
                'key' => 'panel-'.($panelId ?: 'none'),
                'panel_id' => $panelId ?: null,
                'label' => $panelId ? (string) ($names[$panelId] ?? "سرور #{$panelId}") : 'بدون سرور (مخزن آماده/سایر)',
                'orders' => $orders[$panelId],
                'revenue' => $sum,
            ];
        }
        usort($rows, fn (array $a, array $b) => $b['revenue'] <=> $a['revenue']);

        return $rows;
    }

    /**
     * Confirmed PAYMENTS grouped by rail — money that arrived, top-ups included.
     *
     * This is the bot's «💳 روش پرداخت» and it answers «which rail is carrying my cash». It is not a
     * split of revenue: a wallet top-up paid by card is here, and so is the wallet payment that later
     * spends it. For a split that adds up to revenue, see salesByRail().
     *
     * @return list<array{key:string, rail:?string, label:string, payments:int, amount:int}>
     */
    public function paymentsByRail(Period|Carbon|null $when = null): array
    {
        return $this->within($this->payments()->where('status', 'confirmed'), $when, 'payments.confirmed_at')
            ->selectRaw('rail, COUNT(*) as c, SUM(amount) as s')
            ->groupBy('rail')
            ->orderByDesc('s')
            ->get()
            ->map(fn ($r): array => [
                'key' => 'rail-'.($r->rail ?? 'none'),
                'rail' => $r->rail,
                'label' => Payment::railLabel($r->rail, (string) $r->rail),
                'payments' => (int) $r->c,
                'amount' => (int) $r->s,
            ])->values()->all();
    }

    /**
     * SALES grouped by the rail that settled them — a split of revenue, so the rows add up to it.
     *
     * The rail is the order's settling payment: its FIRST confirmed one, the same choice
     * `Order::settlingPayment()` makes and for the same reason (imported history hangs later renewals
     * off the original order). A sale with no confirmed payment at all — written by an admin, or
     * migrated without its payment rows — is a bucket of its own.
     *
     * One grouped query, with the rail read by a correlated subquery on `payments.order_id`.
     *
     * @return list<array{key:string, rail:?string, label:string, orders:int, revenue:int}>
     */
    public function salesByRail(Period|Carbon|null $when = null): array
    {
        $rail = "(select p.rail from payments p where p.order_id = orders.id and p.tenant_id = orders.tenant_id and p.status = 'confirmed' order by p.id limit 1)";

        return $this->within($this->orders()->sales(), $when)
            ->selectRaw("{$rail} as settled_rail, COUNT(*) as c, SUM(orders.amount) as s")
            ->groupBy('settled_rail')
            ->orderByDesc('s')
            ->get()
            ->map(fn ($r): array => [
                'key' => 'rail-'.($r->settled_rail ?? 'none'),
                'rail' => $r->settled_rail,
                'label' => $r->settled_rail !== null
                    ? Payment::railLabel($r->settled_rail, (string) $r->settled_rail)
                    : 'بدون پرداخت ثبت‌شده (دستی/انتقالی)',
                'orders' => (int) $r->c,
                'revenue' => (int) $r->s,
            ])->values()->all();
    }

    /**
     * Sales by the channel that earned them — see Support\SaleSource for the attribution rule.
     *
     * One grouped aggregate, because the source is stamped on the order when it is paid.
     *
     * @return list<array{key:string, source:?string, label:string, orders:int, revenue:int, aov:int}>
     */
    public function salesBySource(Period|Carbon|null $when = null): array
    {
        $rows = $this->within($this->orders()->sales(), $when)
            ->selectRaw('source, COUNT(*) as orders_count, COALESCE(SUM(amount), 0) as revenue')
            ->groupBy('source')
            ->get();

        $out = $rows->map(function ($row): array {
            $orders = (int) $row->orders_count;
            $revenue = (int) $row->revenue;

            return [
                'key' => 'source-'.($row->source ?? 'none'),
                'source' => $row->source,
                'label' => SaleSource::label($row->source),
                'orders' => $orders,
                'revenue' => $revenue,
                'aov' => $orders > 0 ? (int) round($revenue / $orders) : 0,
            ];
        })->all();

        usort($out, fn (array $a, array $b) => $b['revenue'] <=> $a['revenue']);

        return $out;
    }

    /**
     * Members, live services and revenue per customer group, plus a «بدون گروه» bucket.
     *
     * Members and live services are snapshots; revenue honours the window. Three grouped queries,
     * each reading the customer's group through a correlated lookup on the primary key — the bot
     * used to run three queries PER GROUP, after dragging every member id through PHP.
     *
     * Groups with no members are left out, as the bot always did; their revenue is then zero too,
     * because a sale is filed under its customer's CURRENT group. (Left out is «nothing to show»: a
     * bucket with sales or live services in it is listed even with no member, so no sale can drop
     * out of the split.) A customer whose `group_id` names no group of this shop's — a group deleted where the foreign
     * key did not null it, or imported rows — is priced as having none, so that is where they are
     * counted: dropped instead, their sales would vanish from a split whose rows must add up to the
     * revenue.
     *
     * @return list<array{key:string, group_id:?int, label:string, members:int, active:int, orders:int, revenue:int}>
     */
    public function salesByGroup(Period|Carbon|null $when = null): array
    {
        $groups = UserGroup::whereIn('tenant_id', $this->tenantIds)->orderBy('sort_order')->get();
        $known = $groups->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $groupOf = '(select bu.group_id from bot_users bu where bu.id = %s.bot_user_id)';
        $bucket = fn ($id): string => $id === null || $id === '' || ! $known->has((int) $id) ? 'none' : (string) (int) $id;
        // Summed rather than keyed: several unknown ids fold into the one «none» bucket.
        $tally = function (iterable $rows, string $id, string ...$fields) use ($bucket): array {
            $out = [];
            foreach ($rows as $r) {
                $k = $bucket($r->{$id});
                foreach ($fields as $f) {
                    $out[$k][$f] = ($out[$k][$f] ?? 0) + (int) $r->{$f};
                }
            }

            return $out;
        };

        $members = $tally($this->users()
            ->selectRaw('group_id, COUNT(*) as c')
            ->groupBy('group_id')
            ->get(), 'group_id', 'c');

        $active = $tally($this->accounts()
            ->where('status', 'active')
            ->selectRaw(sprintf($groupOf, 'accounts').' as gid, COUNT(*) as c')
            ->groupBy('gid')
            ->get(), 'gid', 'c');

        $sales = $tally($this->within($this->orders()->sales(), $when)
            ->selectRaw(sprintf($groupOf, 'orders').' as gid, COUNT(*) as c, SUM(orders.amount) as s')
            ->groupBy('gid')
            ->get(), 'gid', 'c', 's');

        $buckets = $groups->map(fn ($g) => ['id' => (int) $g->id, 'name' => $g->name.($g->is_default ? ' ⭐️' : '')])
            ->push(['id' => null, 'name' => 'بدون گروه']);

        $out = [];
        foreach ($buckets as $b) {
            $k = $bucket($b['id']);
            $row = [
                'members' => $members[$k]['c'] ?? 0,
                'active' => $active[$k]['c'] ?? 0,
                'orders' => $sales[$k]['c'] ?? 0,
                'revenue' => $sales[$k]['s'] ?? 0,
            ];
            if ($row['members'] === 0 && $row['active'] === 0 && $row['orders'] === 0) {
                continue;
            }
            $out[] = ['key' => 'group-'.$k, 'group_id' => $b['id'], 'label' => $b['name']] + $row;
        }

        return $out;
    }

    /**
     * The customers who spent the most, as `bot_user_id` + total.
     *
     * @return list<array{bot_user_id:int, val:int}>
     */
    public function topSpenders(Period|Carbon|null $when = null, int $limit = 10): array
    {
        return $this->within($this->orders()->sales(), $when)
            ->selectRaw('bot_user_id, SUM(amount) as val')
            ->groupBy('bot_user_id')
            ->orderByDesc('val')
            ->limit($limit)
            ->get()
            ->map(fn ($r): array => ['bot_user_id' => (int) $r->bot_user_id, 'val' => (int) $r->val])
            ->all();
    }

    // ── conversion ──────────────────────────────────────────────────────────────────────────

    /**
     * Free trial → paid: people who took a trial, and how many of them have bought.
     *
     * The trial flag lives in JSON, so the scan cannot be indexed away — but both figures are counted
     * in the database, with the trial set as a subquery rather than a giant IN(...) built in PHP.
     * With a window, the trial must have been taken in it; the purchase may come at any time.
     *
     * @return array{trials:int, converted:int, rate:int}
     */
    public function trialConversion(Period|Carbon|null $when = null): array
    {
        $trialUsers = fn () => $this->within($this->orders()->where('meta->trial', true), $when)->select('bot_user_id');

        $trials = $this->within($this->orders()->where('meta->trial', true), $when)->distinct()->count('bot_user_id');
        $converted = $trials
            ? $this->orders()->sales()->whereIn('bot_user_id', $trialUsers())->distinct()->count('bot_user_id')
            : 0;

        return [
            'trials' => $trials,
            'converted' => $converted,
            'rate' => $trials ? (int) round($converted / $trials * 100) : 0,
        ];
    }

    /**
     * The acquisition funnel, read as a COHORT: the people who started the bot in the window, and
     * how far each of them has got since.
     *
     * A cohort rather than four unrelated window counts, because «۱۲۰ عضو جدید، ۹۰ خرید» from two
     * different populations can show more buyers than joiners and a conversion above 100%. Here
     * every later stage is a subset of the people in the first one. «took a trial» and «bought» are
     * not nested in each other — plenty buy without a trial — so each is a share of the cohort.
     *
     * @return array{started:int, trial:int, purchased:int, renewed:int}
     */
    public function funnel(Period $period): array
    {
        $cohort = fn () => $period->scope($this->users(), 'bot_users.created_at')->select('bot_users.id');

        return [
            'started' => $period->scope($this->users(), 'bot_users.created_at')->count(),
            'trial' => $this->orders()->where('meta->trial', true)
                ->whereIn('bot_user_id', $cohort())->distinct()->count('bot_user_id'),
            'purchased' => $this->orders()->sales()
                ->whereIn('bot_user_id', $cohort())->distinct()->count('bot_user_id'),
            'renewed' => $this->orders()->sales()->where('orders.type', 'renew')
                ->whereIn('bot_user_id', $cohort())->distinct()->count('bot_user_id'),
        ];
    }

    /**
     * Invoices opened in the window and never paid.
     *
     * An order with a price that is still pending, or was canceled or failed — minus the two kinds
     * that are not abandonment: a checkout opened in the last hour (the customer may still be paying)
     * and one with a receipt waiting on a reviewer (the customer says they DID pay). Wallet top-ups
     * and a reseller's stock purchases are left out for the reason they are not sales.
     *
     * @return array{count:int, value:int}
     */
    public function abandoned(Period $period): array
    {
        // Built unscoped as well as counted: the relation's subquery takes Payment's tenant scope at
        // the moment `whereDoesntHave()` compiles it.
        return $this->unscoped(function () use ($period): array {
            $query = $period->scope($this->orders(), 'orders.created_at')
                ->whereIn('status', ['pending', 'canceled', 'failed'])
                ->where('amount', '>', 0)
                ->notWalletTopUp()
                ->notResellerStock()
                ->where('orders.created_at', '<', now()->subHour())
                ->whereDoesntHave('payments', fn (Builder $p) => $p->awaitingReview());

            return [
                'count' => (clone $query)->count(),
                'value' => (int) (clone $query)->sum('amount'),
            ];
        });
    }

    // ── services ────────────────────────────────────────────────────────────────────────────

    /**
     * Services by state, right now, and how many live ones run out within three days.
     *
     * @return array{active:int, expiring:int, expired:int, limited:int, disabled:int, total:int}
     */
    public function services(): array
    {
        $byStatus = $this->accounts()
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        return [
            'active' => (int) ($byStatus['active'] ?? 0),
            'expiring' => $this->expiringServices()->count(),
            'expired' => (int) ($byStatus['expired'] ?? 0),
            'limited' => (int) ($byStatus['limited'] ?? 0),
            'disabled' => (int) ($byStatus['disabled'] ?? 0),
            'total' => (int) $byStatus->sum(),
        ];
    }

    /** Live services whose time runs out within EXPIRING_DAYS — a query, so a caller can page it. */
    public function expiringServices(): Builder
    {
        return $this->accounts()
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addDays(self::EXPIRING_DAYS)]);
    }

    /**
     * The customers using the most traffic on their current services.
     *
     * Current means live or over-quota: an expired service's counter is history and a renewal may
     * already have reset it. Empty when the panels report no usage at all.
     *
     * @return list<array{key:string, bot_user_id:int, label:string, services:int, bytes:int}>
     */
    public function topTraffic(int $limit = 10): array
    {
        $rows = $this->accounts()
            ->whereIn('status', ['active', 'limited'])
            ->where('used_traffic_bytes', '>', 0)
            ->selectRaw('bot_user_id, COUNT(*) as n, SUM(used_traffic_bytes) as b')
            ->groupBy('bot_user_id')
            ->orderByDesc('b')
            ->limit($limit)
            ->get();

        $users = $this->users()->whereIn('id', $rows->pluck('bot_user_id'))->get(['id', 'first_name', 'username', 'telegram_id'])->keyBy('id');

        return $rows->map(function ($r) use ($users): array {
            $u = $users[$r->bot_user_id] ?? null;

            return [
                'key' => 'user-'.$r->bot_user_id,
                'bot_user_id' => (int) $r->bot_user_id,
                'label' => self::personLabel($u),
                'services' => (int) $r->n,
                'bytes' => (int) $r->b,
            ];
        })->values()->all();
    }

    // ── payments under review ───────────────────────────────────────────────────────────────

    /**
     * What happened to the receipts customers filed in the window.
     *
     *  - approved: confirmed, by anybody; `auto` is the part the deposit matcher confirmed itself
     *  - rejected: failed with a reviewer's rejection stamped on it (not an expired invoice)
     *  - pending: still waiting on a decision
     *  - avg_seconds: filing to confirmation, over the approved ones — measured from when the receipt
     *    was filed (or reached a reviewer) where that is recorded; `timed` is how many it covers
     *
     * @return array{filed:int, approved:int, auto:int, rejected:int, pending:int, avg_seconds:?int, timed:int}
     */
    public function receipts(Period $period): array
    {
        $base = $period->scope($this->receiptPayments(), 'payments.created_at');
        $approved = (clone $base)->where('payments.status', 'confirmed');

        // Measured from an EXPLICIT start only: when the customer filed the receipt (`receipt_at` /
        // `txid_at`), else when it reached a reviewer (`receipt_delivered_at`). It used to fall back to
        // `created_at`, which is when the INVOICE was drawn — a customer who opened an invoice at noon
        // and paid at nine read as a nine-hour review. Rows with neither are left out and counted in
        // `timed` so the average says how many it stands on.
        $durations = [];
        foreach ((clone $approved)->whereNotNull('confirmed_at')
            ->select(['payments.id', 'payments.confirmed_at', 'payments.receipt_delivered_at', 'payments.payload'])
            ->lazyById(500, 'payments.id', 'id') as $p) {
            $start = $p->submittedAt() ?? $p->receipt_delivered_at;
            if ($start !== null && $start->lte($p->confirmed_at)) {
                $durations[] = $start->diffInSeconds($p->confirmed_at);
            }
        }
        $avg = $durations === [] ? null : array_sum($durations) / count($durations);

        return [
            'filed' => (clone $base)->count(),
            'approved' => (clone $approved)->count(),
            'rejected' => (clone $base)->where('payments.status', 'failed')->whereNotNull('payload->rejected_at')->count(),
            'pending' => (clone $base)->where('payments.status', 'pending')->count(),
            'avg_seconds' => $avg !== null ? max(0, (int) round((float) $avg)) : null,
            'timed' => count($durations),
        ];
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────

    /** «نام @username», or the Telegram id when there is neither. */
    public static function personLabel(?BotUser $u): string
    {
        $who = trim((string) ($u?->first_name ?? '')) ?: 'کاربر';
        $who .= $u?->username ? ' @'.$u->username : '';

        return $u ? $who : 'کاربر حذف‌شده';
    }

    private function orders(): Builder
    {
        return $this->scoped(Order::acrossTenants(), 'orders');
    }

    private function users(): Builder
    {
        return $this->scoped(BotUser::acrossTenants(), 'bot_users');
    }

    private function accounts(): Builder
    {
        return $this->scoped(Account::acrossTenants(), 'accounts');
    }

    private function payments(): Builder
    {
        return $this->scoped(Payment::acrossTenants(), 'payments');
    }

    /** The payments a human reviews, with proof filed — the population every receipt figure reads. */
    private function receiptPayments(): Builder
    {
        return $this->payments()
            ->whereIn('payments.rail', Payment::REVIEWED_RAILS)
            ->where(fn (Builder $q) => $q->whereNotNull('payments.receipt_path')->orWhereNotNull('payments.txid'));
    }

    /**
     * Run a borrowed query with no tenant bound — see «Scoping» in the class docblock.
     *
     * @template T
     *
     * @param  Closure():T  $compute
     * @return T
     */
    private function unscoped(Closure $compute): mixed
    {
        return TenantContext::for(null, $compute);
    }

    /** A plain equality for one shop, so the (tenant_id, …) indexes are used as written. */
    private function scoped(Builder $query, string $table): Builder
    {
        return count($this->tenantIds) === 1
            ? $query->where("{$table}.tenant_id", $this->tenantIds[0])
            : $query->whereIn("{$table}.tenant_id", $this->tenantIds);
    }

    private function within(Builder $query, Period|Carbon|null $when, string $column = 'orders.created_at'): Builder
    {
        return match (true) {
            $when instanceof Period => $when->scope($query, $column),
            $when instanceof Carbon => $query->where($column, '>=', $when),
            default => $query,
        };
    }
}
