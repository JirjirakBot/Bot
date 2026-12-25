<?php

namespace App\Http\Controllers;

use App\Accounting\Period;
use App\Bot\Screens\AdminSearchScreen;
use App\Bot\Screens\StatsScreen;
use App\Bot\Screens\UserAdminScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\AdminPanelScope;
use App\Support\CustomerSearch;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\RequiredChannels;
use App\Support\ShopAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The mini app's seller pages that read the shop's numbers and people: stats, servers, customers and
 *
 * Scopes are the bot screens' own — `stats` (StatsScreen), `panels` (the servers the «امروز» block
 * counts), owner + `users` (UserAdminScreen / AdminSearchScreen, which a reseller's own bot does not
 * open),. Customers
 * are looked up through the caller's tenant id, so another shop's customer id is a 404.
 */
class MiniAppStaffOpsController extends MiniAppStaffController
{
    // ── A4: stats ───────────────────────────────────────────────────────

    /**
     * Today and yesterday against the 30-day average, the rolling windows, and the breakdowns.
     *
     * The figures are StatsScreen::headline()/yesterdayFigures() — the same cached read the bot's
     * dashboard draws — and the breakdowns are ShopAnalytics' own, the queries behind the bot's
     * «به تفکیک» screens. `days` (7, 30 or 90) is for the channel breakdown only, as in the bot; the
     * plan, server and payment-method views are all-time, as the bot's are.
     */
    public function staffStats(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'stats');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $days = (int) Num::normalize(self::text($request, 'days'));
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;

        $allowed = AdminPanelScope::panelsFor($tenant, (int) $user->telegram_id);
        if ($allowed !== null) {
            return response()->json(self::limitedStats($tenant, $allowed, $days));
        }

        [$today, $w7, $w30, $all, $customers, $customersToday, $active, $expired, $pending, $blocked] = StatsScreen::headline($tenant);
        [$yesterday, $customersYesterday] = StatsScreen::yesterdayFigures($tenant->id);
        // The breakdowns are of the period on the screen: «امروز» used to stand over the plans and rails of the shop's whole life.
        $dayBefore = now()->subDay()->startOfDay();
        $when = match (self::text($request, 'period')) {
            'today' => now()->startOfDay(),
            'yesterday' => Period::between($dayBefore, $dayBefore->copy()->addDay()),
            'last7' => now()->subDays(7),
            'last30' => now()->subDays(30),
            default => now()->subDays($days),
        };
        $analytics = ShopAnalytics::forTenant($tenant->id);

        return response()->json([
            'ok' => true,
            'today' => self::sales($today),
            'yesterday' => self::sales($yesterday),
            'last7' => self::sales($w7),
            'last30' => self::sales($w30),
            'all' => self::sales($all),
            // 1.0 is a normal day; null while the shop has no history to compare with.
            'vsAverage' => [
                'today' => StatsScreen::dayRatio((int) $today['s'], (int) $w30['s'], $tenant),
                'yesterday' => StatsScreen::dayRatio((int) $yesterday['s'], (int) $w30['s'], $tenant),
            ],
            'customers' => ['total' => (int) $customers, 'today' => (int) $customersToday, 'yesterday' => (int) $customersYesterday, 'blockedBot' => (int) $blocked],
            'services' => ['active' => (int) $active, 'expired' => (int) $expired],
            'pendingOrders' => (int) $pending,
            'days' => $days,
            'bySource' => array_map(fn (array $r) => [
                'label' => (string) $r['label'], 'orders' => (int) $r['orders'], 'revenue' => (int) $r['revenue'], 'average' => (int) $r['aov'],
            ], $analytics->salesBySource($when)),
            'byPlan' => array_map(fn (array $r) => ['label' => $r['label'], 'orders' => $r['orders'], 'revenue' => $r['revenue']], $analytics->salesByPlan($when, 12)),
            'byPanel' => array_map(fn (array $r) => ['label' => $r['label'], 'active' => $r['active'], 'total' => $r['total']], $analytics->servicesByPanel()),
            'byRail' => array_map(fn (array $r) => ['label' => $r['label'], 'payments' => $r['payments'], 'amount' => $r['amount']], $analytics->paymentsByRail($when)),
        ]);
    }

    /**
     * The stats of an admin the owner limited to some panels (AdminPanelScope): the same shape, with
     * only those panels' sales and services, and nothing the shop cannot split by panel — new
     * customers, pending orders, the day against the shop's average, and the plan, channel and
     * payment-method breakdowns all stay empty. `limited` tells the app to leave those tiles out.
     *
     * @param  list<int>  $allowed
     * @return array<string, mixed>
     */
    private static function limitedStats(Tenant $tenant, array $allowed, int $days): array
    {
        [$today, $w7, $w30, $all, $active, $expired] = StatsScreen::limitedHeadline($tenant, $allowed);
        [$yesterday] = StatsScreen::limitedHeadline($tenant, $allowed, true);
        $window = fn (array $w): array => ['count' => (int) $w['n'], 'revenue' => (int) $w['s'], 'free' => 0, 'freeExtensions' => 0, 'walletLoads' => 0];
        $panels = array_values(array_filter(
            ShopAnalytics::forTenant($tenant->id)->servicesByPanel(),
            fn (array $r) => $r['panel_id'] !== null && in_array((int) $r['panel_id'], $allowed, true),
        ));

        return [
            'ok' => true,
            'limited' => true,
            'today' => $window($today),
            'yesterday' => $window($yesterday),
            'last7' => $window($w7),
            'last30' => $window($w30),
            'all' => $window($all),
            'vsAverage' => ['today' => null, 'yesterday' => null],
            'customers' => ['total' => 0, 'today' => 0, 'yesterday' => 0, 'blockedBot' => 0],
            'services' => ['active' => $active, 'expired' => $expired],
            'pendingOrders' => 0,
            'days' => $days,
            'bySource' => [],
            'byPlan' => [],
            'byPanel' => array_map(fn (array $r) => ['label' => $r['label'], 'active' => $r['active'], 'total' => $r['total']], $panels),
            'byRail' => [],
        ];
    }

    /**
     * @param  array<string, int>  $w  ShopAnalytics::salesWindow()
     * @return array{count: int, revenue: int, free: int, freeExtensions: int, walletLoads: int}
     */
    private static function sales(array $w): array
    {
        return ['count' => (int) $w['n'], 'revenue' => (int) $w['s'], 'free' => (int) $w['free'], 'freeExtensions' => (int) $w['ext'], 'walletLoads' => (int) $w['topup']];
    }

    // ── A7: servers ─────────────────────────────────────────────────────

    /**
     * The shop's servers and how they are doing — trouble first, as the bot's «🖥 سرورها» block lists
     * them. `down` is the bot's own «🔴 N سرور در دسترس نیست» test (a status other than active), `health`
     * the probe's reading (StatsScreen::panelState).
     *
     * Only a name, a state and a count leave: never the panel's address, its token or its credentials.
     */
    public function staffPanels(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'panels');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $page = self::pageOf($request);
        // A limited admin sees their own servers only, as the bot's «🖥 سرورها» block lists them (AdminPanelScope).
        $allowed = AdminPanelScope::panelsFor($tenant, (int) $user->telegram_id);
        $all = Panel::where('tenant_id', $tenant->id)->get()
            ->filter(fn (Panel $p): bool => $allowed === null || in_array((int) $p->id, $allowed, true))
            ->sortBy(fn (Panel $p) => [StatsScreen::panelState($p)['rank'], $p->id])->values();
        $rows = $all->slice($page * self::PER_PAGE, self::PER_PAGE);
        $active = Account::where('tenant_id', $tenant->id)->where('status', 'active')->whereIn('panel_id', $rows->pluck('id'))
            ->selectRaw('panel_id, count(*) as n')->groupBy('panel_id')->pluck('n', 'panel_id');

        return response()->json([
            'ok' => true,
            'down' => $all->where('status', '!=', 'active')->count(),
            'panels' => $rows->map(function (Panel $p) use ($active) {
                $state = StatsScreen::panelState($p);

                return [
                    'id' => $p->id,
                    'name' => PremiumEmoji::strip((string) $p->name),
                    'status' => (string) $p->status,
                    'down' => $p->status !== 'active',
                    'health' => $state['key'],
                    'latencyMs' => $state['latencyMs'],
                    'checked' => self::whenOf($p->last_health_at),
                    'activeServices' => (int) ($active[$p->id] ?? 0),
                ];
            })->values(),
            'page' => $page,
            'total' => $all->count(),
            'more' => ($page + 1) * self::PER_PAGE < $all->count(),
        ]);
    }

    // ── A6: customers ───────────────────────────────────────────────────

    /** @return array<string, mixed> a customer as a search result */
    private static function customerRow(BotUser $u): array
    {
        return self::personOf($u) + [
            'id' => $u->id,
            'wallet' => (int) $u->wallet_balance,
            'banned' => (bool) $u->is_banned,
        ];
    }

    /**
     * Find a customer the way «🔍 جستجوی مشتری» does — Telegram id, username, phone, part of a name, the
     * admin's note or a service name (CustomerSearch) — and by an order's tracking code, as the admin
     * search does. A match by tracking code is listed first and says which order led there.
     */
    public function staffCustomerSearch(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'users', owner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $q = mb_substr(trim(ltrim(self::text($request, 'q'), '@')), 0, 100);
        if ($q === '') {
            return response()->json(['error' => 'عبارت جستجو را بنویسید.', 'code' => 'query'], 422);
        }

        $page = self::pageOf($request);
        $base = CustomerSearch::query($tenant->id, $q);
        $total = (clone $base)->count();
        $rows = $base->latest('id')->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        $byOrder = $page === 0 ? AdminSearchScreen::orderByTracking($tenant, $q) : null;
        $results = $rows->map(fn (BotUser $u) => self::customerRow($u))->values();
        if ($byOrder?->botUser && ! $rows->contains('id', $byOrder->botUser->id)) {
            $results->prepend(self::customerRow($byOrder->botUser) + ['viaOrder' => $byOrder->tracking_number]);
            $total++;
        }

        return response()->json([
            'ok' => true,
            'customers' => $results->values(),
            'page' => $page,
            'total' => $total,
            'more' => ($page + 1) * self::PER_PAGE < $total,
        ]);
    }

    private function customerOf(Tenant $tenant, Request $request): ?BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->with('group')->find(self::scalar($request, 'id'));
    }

    /** The customer's file: what the bot's user card shows, plus their first page of services. */
    public function staffCustomer(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'users', owner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $u = $this->customerOf($tenant, $request);
        if (! $u) {
            return response()->json(['error' => 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.'], 404);
        }

        $facts = UserAdminScreen::facts($tenant, $u);
        $services = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $u->id)->with('order.plan', 'panel')
            ->latest('id')->limit(self::PER_PAGE)->get();

        return response()->json([
            'ok' => true,
            // array_merge, not `+`: the file's `wallet` is a breakdown and replaces the row's plain number.
            'customer' => array_merge(self::customerRow($u), [
                'phone' => $u->phone,
                'group' => $u->group?->name,
                'wallet' => ['total' => (int) $u->wallet_balance],
                'joined' => self::whenOf($u->created_at),
                'note' => $facts['note'],
                'trusted' => $facts['trustedByAdmin'] ? 'marked' : ($facts['trustedAuto'] ? 'auto' : null),
                'joinExempt' => RequiredChannels::exempt($u),
                'gatewaysHidden' => in_array('gateway', $u->meta['hidden_rails'] ?? [], true),
                'banReason' => $u->is_banned ? ($u->meta['ban_reason'] ?? null) : null,
                'receipts' => ['rejected' => $facts['receiptRejections'], 'suspicious' => $facts['fraudStrikes'], 'lastReason' => $facts['lastReceiptReason']],
                'orders' => ['count' => $facts['orders'], 'total' => $facts['totalPaid']],
                'payments' => ['count' => $facts['paymentCount'], 'total' => $facts['paymentSum']],
                'services' => [
                    'active' => $facts['activeAccounts'],
                    'total' => $facts['accounts'],
                    'recent' => $services->map(fn (Account $a) => [
                        'id' => $a->id,
                        'label' => PremiumEmoji::strip($a->displayName()),
                        'status' => $a->status,
                        'expires' => self::whenOf($a->expires_at),
                        'usedGb' => round($a->used_traffic_bytes / 1073741824, 2),
                        'limitGb' => $a->data_limit_gb ? (float) $a->data_limit_gb : null,
                    ])->values(),
                ],
            ]),
        ]);
    }

    /** «🧾 گردش کیف پول»: every movement of the customer's balance, newest first, with the balance after each. */
    public function staffCustomerLedger(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'users', owner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $u = $this->customerOf($tenant, $request);
        if (! $u) {
            return response()->json(['error' => 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.'], 404);
        }

        $page = self::pageOf($request);
        $base = WalletTransaction::where('bot_user_id', $u->id);
        $total = (clone $base)->count();
        $rows = $base->latest('id')->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        return response()->json([
            'ok' => true,
            'balance' => (int) $u->wallet_balance,
            'entries' => $rows->map(fn (WalletTransaction $t) => [
                'id' => $t->id,
                'amount' => (int) $t->amount,
                'type' => (string) $t->type,
                'typeLabel' => WalletTransaction::typeLabel((string) $t->type),
                'balanceAfter' => (int) $t->balance_after,
                'description' => trim((string) $t->description) ?: null,
                'when' => self::whenOf($t->created_at),
            ])->values(),
            'page' => $page,
            'total' => $total,
            'more' => ($page + 1) * self::PER_PAGE < $total,
        ]);
    }

    /** The largest single change this page will make: past it a typo is more likely than an intention. */
    private const MAX_ADJUST = 999_999_999_999;

    /**
     * «💰 تنظیم اعتبار»: add to or take from a customer's wallet, with a reason — through the bot's own
     * UserAdminScreen::adjustWallet (the ledger row, the audit line `wallet.adjusted`, the customer's
     * message, and the refusal when the balance cannot cover a debit).
     *
     * `key` is a client-generated idempotency key, required: a wallet change is exactly the write a
     * dropped response gets retried on. The first request claims it for ten minutes; a repeat gets the
     * FIRST answer back marked `duplicate` and changes nothing, and a repeat while the first is still
     * running is refused 409. A refused adjustment releases the key, so the corrected request can be
     * sent again under it.
     */
    public function staffWalletAdjust(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'users', owner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $admin] = $auth;

        $key = self::keyOf($request);
        if ($key === null) {
            return response()->json(['error' => 'کلید یکتای درخواست لازم است.', 'code' => 'key'], 422);
        }
        $typed = trim(Num::normalize(self::text($request, 'amount')));
        $signed = preg_match('/^[\x{2D}\x{2212}]?\d{1,18}$/u', $typed) === 1 ? UserAdminScreen::parseAdjustment($typed) : null;
        if ($signed === null || abs($signed) > self::MAX_ADJUST) {
            return response()->json(['error' => 'مبلغ نامعتبر است.', 'code' => 'amount'], 422);
        }
        $reason = mb_substr(trim(self::text($request, 'reason')), 0, 200);
        if ($reason === '') {
            return response()->json(['error' => 'دلیل تغییر اعتبار را بنویسید.', 'code' => 'reason'], 422);
        }

        $u = $this->customerOf($tenant, $request);
        if (! $u) {
            return response()->json(['error' => 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.'], 404);
        }

        $lock = Cache::lock('miniapp:staffwallet:'.$tenant->id.':'.$u->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        $claim = "miniapp:staffwallet:key:{$tenant->id}:{$admin->id}:".hash('sha256', $key);
        try {
            // The key is bound to WHAT it was first used for: replaying it with another customer,
            // amount or reason is a client bug (or a probe), not a retry, and must not echo the
            // first answer back as if this request had been served.
            $fingerprint = hash('sha256', $u->id.'|'.$signed.'|'.$reason);
            if (! Cache::add($claim, 'running', 600)) {
                if (Cache::get($claim.':fp') !== $fingerprint) {
                    return response()->json(['error' => 'این کلید درخواست قبلاً برای تغییر دیگری استفاده شده است.', 'code' => 'key_reused'], 409);
                }
                $first = Cache::get($claim);

                return is_array($first)
                    ? response()->json($first + ['duplicate' => true])
                    : response()->json(['error' => 'این درخواست در حال انجام است.', 'code' => 'duplicate'], 409);
            }

            Cache::put($claim.':fp', $fingerprint, 600);
            $result = UserAdminScreen::adjustWallet($tenant, (int) $admin->telegram_id, $u, $signed, $reason);
            if (! $result['ok']) {
                Cache::forget($claim);
                Cache::forget($claim.':fp');

                return response()->json(['error' => $result['message'], 'code' => 'refused', 'balance' => $result['balance']], 422);
            }

            $answer = ['ok' => true, 'balance' => $result['balance'], 'amount' => $signed, 'message' => $result['message']];
            Cache::put($claim, $answer, 600);
        } finally {
            $lock->release();
        }

        return response()->json($answer);
    }
}
