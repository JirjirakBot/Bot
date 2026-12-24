<?php

namespace Tests\Feature;

use App\Accounting\Period;
use App\Filament\Store\Support\AnalyticsRange;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\ShopAnalytics;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The figures behind the shop's statistics — the bot's «📊 آمار و گزارش» and the web dashboard.
 *
 * These move no money, but they are what a seller reads before deciding what to stock and who to
 * chase, and nothing downstream ever contradicts a number that is quietly wrong. So the properties
 * pinned here are the ones a wrong number would break: revenue counts sales only, every split adds
 * up to it, a window ends at the app timezone's midnight, and no figure ever includes another shop.
 */
class ShopAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private int $people = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Midday on a Saturday in Tehran — far enough from midnight that «today» is unambiguous.
        $this->travelTo(Carbon::parse('2026-10-10 12:00:00', config('app.timezone')));
    }

    private function shop(): Tenant
    {
        $i = ++$this->n;

        return Tenant::create([
            'slug' => "an{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:AN{$i}", 'bot_username' => "anbot{$i}",
            'branding' => ['name' => "Shop {$i}", 'admin_ids' => [900]],
        ]);
    }

    private function customer(Tenant $tenant, array $over = []): BotUser
    {
        return BotUser::create(array_merge([
            'tenant_id' => $tenant->id, 'telegram_id' => 7000 + (++$this->people), 'first_name' => 'C'.$this->people,
        ], $over));
    }

    private function order(Tenant $tenant, int $amount, array $over = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $over['bot_user_id'] ?? $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'active', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ], $over));
    }

    private function plan(Tenant $tenant, string $name): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Cat'], ['is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function panel(Tenant $tenant, string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function account(Order $order, ?Panel $panel, array $over = []): Account
    {
        return Account::create(array_merge([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id, 'order_id' => $order->id,
            'panel_id' => $panel?->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0,
        ], $over));
    }

    private function pay(Order $order, string $rail, string $status = 'confirmed', array $over = []): Payment
    {
        return Payment::create(array_merge([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => $rail,
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => $status,
            'confirmed_at' => $status === 'confirmed' ? now() : null,
        ], $over));
    }

    private function last30(): Period
    {
        return AnalyticsRange::preset('30d');
    }

    // ── what revenue is ─────────────────────────────────────────────────────────────────────

    public function test_revenue_counts_sales_and_nothing_that_only_looks_like_one(): void
    {
        $shop = $this->shop();
        $this->order($shop, 100000);
        $this->order($shop, 50000, ['type' => 'renew', 'status' => 'paid']);

        // None of these is a sale.
        $this->order($shop, 200000, ['type' => 'topup', 'meta' => ['wallet_topup' => true]]);   // wallet load
        $this->order($shop, 70000, ['status' => 'pending']);                                     // unpaid
        $this->order($shop, 30000, ['status' => 'canceled']);                                    // never paid
        $this->order($shop, 0, ['meta' => ['trial' => true]]);                                   // free trial
        $this->order($shop, 40000, ['meta' => ['reseller_buy' => true]]);                        // reseller's own stock
        $this->order($shop, 20000, ['status' => 'refunded', 'refunded_at' => now()]);           // handed back

        $k = ShopAnalytics::forTenant($shop)->kpis($this->last30());

        $this->assertSame(150000, $k['revenue']);
        $this->assertSame(2, $k['orders']);
        $this->assertSame(75000, $k['aov']);
        $this->assertSame(1, $k['renewals']);
        $this->assertSame(50.0, $k['renewal_rate']);
        $this->assertSame(20000, $k['refunds'], 'the refund is reported beside revenue, by its refund date');
    }

    public function test_a_buy_paid_from_the_wallet_counts_once_and_the_top_up_not_at_all(): void
    {
        $shop = $this->shop();
        $buyer = $this->customer($shop);
        $this->order($shop, 200000, ['bot_user_id' => $buyer->id, 'type' => 'topup', 'meta' => ['wallet_topup' => true]]);
        $spend = $this->order($shop, 200000, ['bot_user_id' => $buyer->id]);
        $this->pay($spend, 'wallet');

        $analytics = ShopAnalytics::forTenant($shop);

        $this->assertSame(200000, $analytics->kpis($this->last30())['revenue']);
        $this->assertSame(1, $analytics->kpis($this->last30())['paying_customers']);
        $this->assertSame(200000, $analytics->salesWindow(null)['topup'], 'the load is still visible, on its own line');
    }

    // ── every split adds up ─────────────────────────────────────────────────────────────────

    public function test_the_plan_server_rail_source_and_group_splits_each_sum_to_the_revenue(): void
    {
        $shop = $this->shop();
        $basic = $this->plan($shop, 'Basic');
        $pro = $this->plan($shop, 'Pro');
        $de = $this->panel($shop, 'DE');
        $nl = $this->panel($shop, 'NL');
        $vip = UserGroup::create(['tenant_id' => $shop->id, 'name' => 'VIP', 'sort_order' => 1]);
        $vipUser = $this->customer($shop, ['group_id' => $vip->id]);

        $a = $this->order($shop, 100000, ['plan_id' => $basic->id, 'source' => 'broadcast', 'bot_user_id' => $vipUser->id]);
        $this->account($a, $de);
        $this->pay($a, 'card');

        $b = $this->order($shop, 300000, ['plan_id' => $pro->id, 'source' => 'organic']);
        $this->account($b, $nl);
        $this->pay($b, 'gateway');

        // A location beats the account: chosen on DE, provisioned (or since moved) to NL.
        $loc = Location::create(['tenant_id' => $shop->id, 'panel_id' => $de->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true, 'capacity' => 10]);
        $c = $this->order($shop, 50000, ['plan_id' => $pro->id, 'meta' => ['location_id' => $loc->id]]);
        $this->account($c, $nl);
        $this->pay($c, 'wallet');

        // A traffic top-up bought on its own: no plan, no settling payment row, no server.
        $this->order($shop, 25000, ['type' => 'topup']);

        $analytics = ShopAnalytics::forTenant($shop);
        $period = $this->last30();
        $k = $analytics->kpis($period);
        $this->assertSame(475000, $k['revenue']);

        $splits = [
            'plan' => $analytics->salesByPlan($period, limit: null, withUnplanned: true),
            'server' => $analytics->salesByPanel($period),
            'rail' => $analytics->salesByRail($period),
            'source' => $analytics->salesBySource($period),
            'group' => $analytics->salesByGroup($period),
        ];

        foreach ($splits as $name => $rows) {
            $this->assertSame($k['revenue'], array_sum(array_column($rows, 'revenue')), "the {$name} split does not add up to revenue");
            $this->assertSame($k['orders'], array_sum(array_column($rows, 'orders')), "the {$name} split does not add up to the order count");
            $this->assertSame(count($rows), count(array_unique(array_column($rows, 'key'))), "the {$name} split repeats a row key");
        }

        $byServer = array_column($splits['server'], 'revenue', 'label');
        $this->assertSame(150000, $byServer['DE'], 'the chosen location decides the server');
        $this->assertSame(300000, $byServer['NL']);
        $this->assertSame(25000, $byServer['بدون سرور (مخزن آماده/سایر)']);

        $byRail = [];
        foreach ($splits['rail'] as $row) {
            $byRail[$row['rail'] ?? 'none'] = $row['revenue'];
        }
        $this->assertSame(['gateway' => 300000, 'card' => 100000, 'wallet' => 50000, 'none' => 25000], $byRail,
            'each sale under the rail of its settling payment, and the one with none on its own row');

        $byPlan = array_column($splits['plan'], 'revenue', 'label');
        $this->assertSame(350000, $byPlan['Pro']);
        $this->assertSame(100000, $byPlan['Basic']);

        $byGroup = array_column($splits['group'], 'revenue', 'label');
        $this->assertSame(100000, $byGroup['VIP']);
        $this->assertSame(375000, $byGroup['بدون گروه']);
    }

    // ── one shop only ───────────────────────────────────────────────────────────────────────

    public function test_no_figure_ever_includes_another_shop(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $plan = $this->plan($mine, 'Mine');

        $o = $this->order($mine, 100000, ['plan_id' => $plan->id]);
        $this->pay($o, 'card', 'confirmed', ['receipt_path' => 'r1']);
        $this->account($o, $this->panel($mine, 'M'), ['used_traffic_bytes' => 5 * 1073741824]);

        // A busier neighbour, on every table a figure reads.
        $theirPlan = $this->plan($theirs, 'Theirs');
        for ($i = 0; $i < 3; $i++) {
            $t = $this->order($theirs, 900000, ['plan_id' => $theirPlan->id, 'meta' => ['trial' => $i === 0]]);
            $this->pay($t, 'card', 'pending', ['receipt_path' => "x{$i}"]);
            $this->account($t, $this->panel($theirs, "T{$i}"), ['used_traffic_bytes' => 50 * 1073741824]);
        }
        $this->order($theirs, 50000, ['status' => 'canceled', 'created_at' => now()->subDay()]);

        $period = $this->last30();
        $check = function () use ($mine, $period) {
            $a = ShopAnalytics::forTenant($mine);
            $k = $a->kpis($period);

            $this->assertSame(100000, $k['revenue']);
            $this->assertSame(1, $k['orders']);
            $this->assertSame(1, $k['new_customers']);
            $this->assertSame(1, $k['receipts']);
            $this->assertSame(0, $a->pendingReceipts());
            $this->assertSame(['Mine'], array_column($a->salesByPlan($period, null, true), 'label'));
            $this->assertSame(['M'], array_column($a->salesByPanel($period), 'label'));
            $this->assertSame(1, $a->services()['total']);
            $this->assertCount(1, $a->topTraffic());
            $this->assertSame(0, $a->trialConversion($period)['trials']);
            $this->assertSame(['count' => 0, 'value' => 0], $a->abandoned($period));
            $this->assertSame(1, $a->receipts($period)['filed']);
            $this->assertSame(100000, array_sum(array_column($a->daily($period), 'revenue')));
        };

        $check();
        // And again the way the bot asks, inside the shop's own bound tenant context.
        TenantContext::for($mine, $check);
    }

    public function test_a_reseller_reading_several_bots_gets_exactly_those_bots(): void
    {
        $a = $this->shop();
        $b = $this->shop();
        $other = $this->shop();
        $this->order($a, 10000);
        $this->order($b, 20000);
        $this->order($other, 40000);

        $this->assertSame(30000, ShopAnalytics::forTenants([$a->id, $b->id])->kpis($this->last30())['revenue']);
        $this->assertSame(0, ShopAnalytics::forTenants([])->kpis($this->last30())['revenue'], 'no bots is no figures, never all of them');
    }

    // ── windows end at the app timezone's midnight ──────────────────────────────────────────

    public function test_today_and_the_rolling_windows_cut_at_local_midnight(): void
    {
        $shop = $this->shop();
        $midnight = now()->startOfDay();   // 2026-10-10 00:00 Tehran

        $this->order($shop, 1, ['created_at' => $midnight->copy()->subSecond()]);          // yesterday 23:59:59
        $this->order($shop, 10, ['created_at' => $midnight->copy()]);                      // today 00:00:00
        $this->order($shop, 100, ['created_at' => $midnight->copy()->subDays(6)]);         // first second of the 7-day window
        $this->order($shop, 1000, ['created_at' => $midnight->copy()->subDays(6)->subSecond()]);  // one second before it

        $a = ShopAnalytics::forTenant($shop);

        $this->assertSame(10, $a->kpis(AnalyticsRange::preset('today'))['revenue']);
        $this->assertSame(111, $a->kpis(AnalyticsRange::preset('7d'))['revenue']);
        $this->assertSame(1111, $a->kpis(AnalyticsRange::preset('30d'))['revenue']);

        // «Yesterday» as the comparison window for today holds exactly the 23:59:59 sale.
        $this->assertSame(1, $a->kpis(AnalyticsRange::preset('today')->previous())['revenue']);

        // The daily series puts each sale on its local day.
        $days = array_column($a->daily(AnalyticsRange::preset('7d')), 'revenue', 'date');
        $this->assertCount(7, $days);
        $this->assertSame(10, $days['2026-10-10']);
        $this->assertSame(1, $days['2026-10-09']);
        $this->assertSame(100, $days['2026-10-04']);
    }

    public function test_a_custom_range_is_two_jalali_days_inclusive(): void
    {
        $shop = $this->shop();
        // ۱۴۰۵/۰۷/۱۸ is 2026-10-10.
        $this->order($shop, 5, ['created_at' => Carbon::parse('2026-10-08 23:59:59', config('app.timezone'))]);
        $this->order($shop, 50, ['created_at' => Carbon::parse('2026-10-09 00:00:00', config('app.timezone'))]);
        $this->order($shop, 500, ['created_at' => Carbon::parse('2026-10-09 23:59:59', config('app.timezone'))]);

        $range = AnalyticsRange::fromFilters(['range' => 'custom', 'from' => '۱۴۰۵/۰۷/۱۷', 'until' => '1405/7/17']);

        $this->assertSame('2026-10-09 00:00:00', $range->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-10 00:00:00', $range->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame(550, ShopAnalytics::forTenant($shop)->kpis($range)['revenue']);

        // Unreadable input falls back to the default window instead of throwing in a render.
        $fallback = AnalyticsRange::fromFilters(['range' => 'custom', 'from' => 'nonsense', 'until' => '']);
        $this->assertSame(30, $fallback->days());
        $this->assertSame(1, AnalyticsRange::fromFilters(['range' => 'today'])->days());
    }

    // ── conversion ──────────────────────────────────────────────────────────────────────────

    public function test_the_funnel_follows_the_people_who_joined_in_the_window(): void
    {
        $shop = $this->shop();

        $triedBoughtRenewed = $this->customer($shop);
        $this->order($shop, 0, ['bot_user_id' => $triedBoughtRenewed->id, 'meta' => ['trial' => true]]);
        $this->order($shop, 100000, ['bot_user_id' => $triedBoughtRenewed->id]);
        $this->order($shop, 100000, ['bot_user_id' => $triedBoughtRenewed->id, 'type' => 'renew']);

        $boughtStraightAway = $this->customer($shop);
        $this->order($shop, 100000, ['bot_user_id' => $boughtStraightAway->id]);

        $this->customer($shop);   // only looked

        // Joined long before the window: their purchase today is not part of this cohort.
        $veteran = $this->customer($shop, ['created_at' => now()->subYear()]);
        $this->order($shop, 100000, ['bot_user_id' => $veteran->id, 'type' => 'renew']);

        $a = ShopAnalytics::forTenant($shop);

        $this->assertSame(
            ['started' => 3, 'trial' => 1, 'purchased' => 2, 'renewed' => 1],
            $a->funnel($this->last30()),
        );
        $this->assertSame(['trials' => 1, 'converted' => 1, 'rate' => 100], $a->trialConversion($this->last30()));
    }

    public function test_an_abandoned_invoice_is_unpaid_old_enough_and_not_waiting_on_a_reviewer(): void
    {
        $shop = $this->shop();

        $this->order($shop, 100000, ['status' => 'pending', 'created_at' => now()->subHours(3)]);     // abandoned
        $this->order($shop, 40000, ['status' => 'canceled', 'created_at' => now()->subDays(2)]);      // abandoned
        $this->order($shop, 70000, ['status' => 'pending', 'created_at' => now()->subMinutes(10)]);   // still at checkout
        $this->order($shop, 90000, ['status' => 'pending', 'type' => 'topup', 'meta' => ['wallet_topup' => true], 'created_at' => now()->subDay()]);
        $receipt = $this->order($shop, 60000, ['status' => 'pending', 'created_at' => now()->subDay()]);
        $this->pay($receipt, 'card', 'pending', ['receipt_path' => 'photo']);   // says they paid

        $this->assertSame(
            ['count' => 2, 'value' => 140000],
            ShopAnalytics::forTenant($shop)->abandoned($this->last30()),
        );
    }

    // ── services and receipts ───────────────────────────────────────────────────────────────

    public function test_services_are_counted_by_state_with_the_three_day_horizon(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'P');
        $mk = fn (array $over) => $this->account($this->order($shop, 1000), $panel, $over);

        $mk(['expires_at' => now()->addDays(2), 'used_traffic_bytes' => 3 * 1073741824]);   // expiring
        $mk(['expires_at' => now()->addDays(10), 'used_traffic_bytes' => 9 * 1073741824]);
        $mk(['status' => 'expired', 'expires_at' => now()->subDay(), 'used_traffic_bytes' => 99 * 1073741824]);
        $mk(['status' => 'limited', 'used_traffic_bytes' => 1073741824]);

        $a = ShopAnalytics::forTenant($shop);

        $this->assertSame(
            ['active' => 2, 'expiring' => 1, 'expired' => 1, 'limited' => 1, 'disabled' => 0, 'total' => 4],
            $a->services(),
        );

        // Current services only: the expired one's counter is history.
        $top = $a->topTraffic();
        $this->assertSame([9 * 1073741824, 3 * 1073741824, 1073741824], array_column($top, 'bytes'));
    }

    public function test_receipts_split_by_outcome_with_the_average_wait(): void
    {
        $shop = $this->shop();
        $receipt = fn (string $status, array $over) => $this->pay(
            $this->order($shop, 100000, ['status' => $status === 'confirmed' ? 'active' : 'pending']),
            'card',
            $status,
            array_merge(['receipt_path' => 'photo'], $over),
        );

        $receipt('confirmed', [
            'receipt_delivered_at' => now()->subMinutes(40),
            'confirmed_at' => now()->subMinutes(10),
            'payload' => ['approved_via' => 'manual'],
        ]);   // 30 minutes
        $receipt('confirmed', [
            'receipt_delivered_at' => now()->subMinutes(5),
            'confirmed_at' => now()->subMinutes(4),
            'payload' => ['approved_via' => 'auto'],
        ]);   // 1 minute
        // Filed 20 minutes before approval, recorded on the payload: 20 minutes, and that start wins
        // over a later reviewer hand-off.
        $receipt('confirmed', [
            'receipt_delivered_at' => now()->subMinutes(2),
            'confirmed_at' => now()->subMinute(),
            'payload' => ['approved_via' => 'manual', 'receipt_at' => now()->subMinutes(21)->toIso8601String()],
        ]);
        // No recorded filing time at all: the invoice's created_at is NOT a filing time, so this one
        // is left out of the average rather than read as a two-hour review.
        $receipt('confirmed', [
            'created_at' => now()->subHours(2),
            'confirmed_at' => now()->subMinute(),
            'payload' => ['approved_via' => 'manual'],
        ]);
        $receipt('failed', ['payload' => ['rejected_by' => 900, 'rejected_at' => now()->toIso8601String()]]);
        $receipt('failed', []);   // an expired invoice, not a rejection
        $receipt('pending', []);
        // A gateway payment is not a receipt anybody reviews.
        $this->pay($this->order($shop, 5000), 'gateway');

        $r = ShopAnalytics::forTenant($shop)->receipts($this->last30());

        $this->assertSame(7, $r['filed']);
        $this->assertSame(4, $r['approved']);
        $this->assertSame(1, $r['rejected']);
        $this->assertSame(1, $r['pending']);
        // (1800 + 60 + 1200) / 3 — the receipt with no recorded start is not in it.
        $this->assertSame(1020, $r['avg_seconds']);
        $this->assertSame(3, $r['timed']);
        $this->assertSame(1, ShopAnalytics::forTenant($shop)->pendingReceipts());
    }

    // ── what is safe to cache ───────────────────────────────────────────────────────────────

    public function test_plans_that_share_a_name_are_told_apart_by_their_duration(): void
    {
        $shop = $this->shop();
        $month = $this->plan($shop, '50 گیگ');
        $quarter = $this->plan($shop, '50 گیگ');
        $quarter->update(['duration_days' => 90]);
        $alone = $this->plan($shop, 'نامحدود');
        foreach ([[$month, 300], [$quarter, 200], [$alone, 100]] as [$plan, $amount]) {
            $this->order($shop, $amount, ['plan_id' => $plan->id]);
        }

        $this->assertSame(
            ['50 گیگ · '.$month->fresh()->durationLabel(), '50 گیگ · '.$quarter->fresh()->durationLabel(), 'نامحدود'],
            array_column(ShopAnalytics::forTenant($shop)->salesByPlan($this->last30()), 'label'),
        );
    }

    public function test_every_figure_is_plain_data_that_survives_serialization(): void
    {
        $shop = $this->shop();
        $plan = $this->plan($shop, 'P');
        $o = $this->order($shop, 1000, ['plan_id' => $plan->id]);
        $this->account($o, $this->panel($shop, 'X'), ['used_traffic_bytes' => 10]);
        $this->pay($o, 'card', 'confirmed', ['receipt_path' => 'r']);

        $a = ShopAnalytics::forTenant($shop);
        $p = $this->last30();

        $figures = [
            $a->kpis($p), $a->daily($p), $a->salesByPlan($p, null, true), $a->salesByPanel($p),
            $a->salesByRail($p), $a->salesBySource($p), $a->salesByGroup($p), $a->funnel($p),
            $a->abandoned($p), $a->services(), $a->topTraffic(), $a->receipts($p), $a->trialConversion($p),
        ];

        array_walk_recursive($figures, function ($value) {
            $this->assertTrue($value === null || is_scalar($value), 'a figure carried an object: '.get_debug_type($value));
        });

        // And the cache returns what was put in.
        $this->assertSame($a->kpis($p), $a->remember('kpis', $p, fn () => $a->kpis($p)));
        $this->assertSame($a->kpis($p), $a->remember('kpis', $p, fn () => ['stale']));
    }
}
