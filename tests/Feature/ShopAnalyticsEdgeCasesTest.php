<?php

namespace Tests\Feature;

use App\Accounting\Period;
use App\Bot\BotHandlers;
use App\Filament\Reseller\Widgets\ResellerPeriodStats;
use App\Filament\Store\Support\AnalyticsRange;
use App\Filament\Store\Widgets\AnalyticsKpis;
use App\Filament\Store\Widgets\ConversionFunnelChart;
use App\Filament\Store\Widgets\ConversionStats;
use App\Filament\Store\Widgets\NewCustomersChart;
use App\Filament\Store\Widgets\OrdersTrendChart;
use App\Filament\Store\Widgets\ReceiptStats;
use App\Filament\Store\Widgets\RevenueTrendChart;
use App\Filament\Store\Widgets\SalesByGroupTable;
use App\Filament\Store\Widgets\SalesByPanelTable;
use App\Filament\Store\Widgets\SalesByPlanTable;
use App\Filament\Store\Widgets\SalesByRailTable;
use App\Filament\Store\Widgets\SalesBySourceTable;
use App\Filament\Store\Widgets\ServicesStats;
use App\Filament\Store\Widgets\TopTrafficTable;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Models\UserGroup;
use App\Support\ShopAnalytics;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The corners of the shop statistics that the main suite (ShopAnalyticsTest,
 * StoreAnalyticsDashboardTest) walks past: a bound tenant that is not the shop being read, random
 * shops whose splits must still add up, empty shops, hostile filter input, the cache shared by
 * every shop, a widget addressed without the dashboard in front of it, and the bot's screens, which
 * must print what they printed before ShopAnalytics took their queries over.
 */
class ShopAnalyticsEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private int $people = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-10 12:00:00', config('app.timezone')));
    }

    // ── fixtures ────────────────────────────────────────────────────────────────────────────

    private function shop(array $branding = []): Tenant
    {
        $i = ++$this->n;

        return Tenant::create([
            'slug' => "edge{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:EDGE{$i}", 'bot_username' => "edgebot{$i}",
            'branding' => $branding + ['name' => "Shop {$i}", 'admin_ids' => [900]],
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

    private function admin(Tenant $tenant, int $telegramId = 900): TenantAdmin
    {
        [$admin] = TenantAdmin::issueFor($tenant, $telegramId, 'Owner');

        return $admin;
    }

    private function signIn(TenantAdmin $admin): void
    {
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);
        $this->actingAs($admin, 'store');
    }

    /** @return list<class-string> */
    private static function widgets(): array
    {
        return [
            AnalyticsKpis::class, RevenueTrendChart::class, OrdersTrendChart::class, NewCustomersChart::class,
            SalesByPlanTable::class, SalesByPanelTable::class, SalesByRailTable::class, SalesBySourceTable::class,
            ConversionStats::class, ConversionFunnelChart::class, SalesByGroupTable::class, ServicesStats::class,
            ReceiptStats::class, TopTrafficTable::class,
        ];
    }

    // ── a bound tenant is not the shop being read ───────────────────────────────────────────

    /**
     * Regression: refunds, server attribution and abandoned invoices went through the models' own
     * tenant scope, so read inside ANOTHER shop's bound context they shrank — refunds to zero, every
     * sale into «بدون سرور», and an invoice with a receipt waiting on a reviewer counted as abandoned.
     */
    public function test_a_bound_tenant_context_never_changes_another_shops_figures(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $de = $this->panel($mine, 'DE');

        $sale = $this->order($mine, 300000);
        $this->account($sale, $de);
        $this->order($mine, 80000, ['status' => 'refunded', 'refunded_at' => now()]);
        $waiting = $this->order($mine, 60000, ['status' => 'pending', 'created_at' => now()->subHours(3)]);
        $this->pay($waiting, 'card', 'pending', ['receipt_path' => 'photo']);
        $this->order($mine, 40000, ['status' => 'canceled', 'created_at' => now()->subDay()]);

        $this->order($other, 5000, ['status' => 'refunded', 'refunded_at' => now()]);

        $period = AnalyticsRange::preset('30d');
        $read = fn (): array => [
            'refunds' => ShopAnalytics::forTenant($mine)->kpis($period)['refunds'],
            'servers' => array_column(ShopAnalytics::forTenant($mine)->salesByPanel($period), 'revenue', 'label'),
            'abandoned' => ShopAnalytics::forTenant($mine)->abandoned($period),
            'both' => ShopAnalytics::forTenants([$mine->id, $other->id])->kpis($period)['refunds'],
        ];

        $expected = [
            'refunds' => 80000,
            'servers' => ['DE' => 300000],
            'abandoned' => ['count' => 1, 'value' => 40000],
            'both' => 85000,
        ];

        $this->assertSame($expected, $read(), 'with no tenant bound');
        $this->assertSame($expected, TenantContext::for($other, $read), "inside the other shop's context");
        $this->assertSame($expected, TenantContext::for($mine, $read), "inside the shop's own context");
        $this->assertSame($other->id, TenantContext::for($other, function () use ($read) {
            $read();

            return TenantContext::currentId();
        }), 'and the caller gets its own context back');
    }

    // ── every split adds up, on shops nobody designed ───────────────────────────────────────

    /**
     * Random shops, checked against an oracle written from the definition rather than from the
     * queries: revenue is a paid state, a positive amount, not a wallet load and not reseller stock,
     * dated by created_at. Every split, the daily series and the bot's rolling window must agree with
     * it, and adding a busy neighbour afterwards must not move a single figure.
     */
    public function test_random_shops_add_up_and_ignore_their_neighbours(): void
    {
        for ($seed = 1; $seed <= 6; $seed++) {
            mt_srand($seed);
            $shop = $this->shop();
            $rows = $this->randomShop($shop);

            $periods = [
                AnalyticsRange::preset('today'),
                AnalyticsRange::preset('7d'),
                AnalyticsRange::preset('30d'),
                AnalyticsRange::preset('90d'),
                Period::range(now()->subDays(75), now()->subDays(20)),
            ];

            $before = [];
            foreach ($periods as $i => $period) {
                $before[$i] = $figures = $this->allFigures(ShopAnalytics::forTenant($shop), $period);
                $label = "seed {$seed}, ".$period->rangeLabel();

                // The oracle.
                $sales = array_filter($rows, fn (array $o) => in_array($o['status'], Order::PAID_STATES, true)
                    && $o['amount'] > 0
                    && ! ($o['type'] === 'topup' && ! empty($o['meta']['wallet_topup']))
                    && empty($o['meta']['reseller_buy'])
                    && $period->contains($o['created_at']));
                $k = $figures['kpis'];
                $this->assertSame(array_sum(array_column($sales, 'amount')), $k['revenue'], "{$label}: revenue");
                $this->assertSame(count($sales), $k['orders'], "{$label}: orders");
                $this->assertSame(count(array_unique(array_column($sales, 'bot_user_id'))), $k['paying_customers'], "{$label}: paying customers");
                $this->assertSame($k['orders'] > 0 ? (int) round($k['revenue'] / $k['orders']) : 0, $k['aov'], "{$label}: aov");

                foreach (['plan', 'server', 'rail', 'source', 'group'] as $split) {
                    $this->assertSame($k['revenue'], array_sum(array_column($figures[$split], 'revenue')), "{$label}: {$split} revenue");
                    $this->assertSame($k['orders'], array_sum(array_column($figures[$split], 'orders')), "{$label}: {$split} orders");
                    $keys = array_column($figures[$split], 'key');
                    $this->assertSame($keys, array_values(array_unique($keys)), "{$label}: {$split} repeats a key");
                }

                $this->assertSame($k['revenue'], array_sum(array_column($figures['daily'], 'revenue')), "{$label}: daily revenue");
                $this->assertSame($k['orders'], array_sum(array_column($figures['daily'], 'orders')), "{$label}: daily orders");
                $this->assertSame($k['new_customers'], array_sum(array_column($figures['daily'], 'users')), "{$label}: daily users");

                $f = $figures['funnel'];
                $this->assertLessThanOrEqual($f['started'], $f['trial'], "{$label}: funnel trial");
                $this->assertLessThanOrEqual($f['started'], $f['purchased'], "{$label}: funnel purchased");
                $this->assertLessThanOrEqual($f['purchased'], $f['renewed'], "{$label}: funnel renewed");
                $this->assertSame($k['new_customers'], $f['started'], "{$label}: the cohort is the new customers");
                $this->assertLessThanOrEqual($figures['trial']['trials'], $figures['trial']['converted'], "{$label}: trial");
                $this->assertGreaterThanOrEqual(0, $figures['abandoned']['value'], "{$label}: abandoned");
            }

            // The bot's rolling window and the dashboard's preset are the same figure when nothing
            // is dated in the future.
            $this->assertSame(
                $before[2]['kpis']['revenue'],
                ShopAnalytics::forTenant($shop)->salesWindow(AnalyticsRange::preset('30d')->startsAt)['s'],
                "seed {$seed}: bot window vs dashboard",
            );

            // A busy neighbour, then every figure again.
            $this->randomShop($this->shop());
            foreach ($periods as $i => $period) {
                $this->assertSame($before[$i], $this->allFigures(ShopAnalytics::forTenant($shop), $period), "seed {$seed}: a neighbour moved a figure");
            }
        }
    }

    /** @return array<string, mixed> */
    private function allFigures(ShopAnalytics $a, Period $p): array
    {
        return [
            'kpis' => $a->kpis($p),
            'daily' => $a->daily($p),
            'plan' => $a->salesByPlan($p, limit: null, withUnplanned: true),
            'server' => $a->salesByPanel($p),
            'rail' => $a->salesByRail($p),
            'source' => $a->salesBySource($p),
            'group' => $a->salesByGroup($p),
            'funnel' => $a->funnel($p),
            'trial' => $a->trialConversion($p),
            'abandoned' => $a->abandoned($p),
            'receipts' => $a->receipts($p),
            'services' => $a->services(),
            'traffic' => $a->topTraffic(),
            'rails' => $a->paymentsByRail($p),
        ];
    }

    /**
     * A shop with plans, servers, a location, groups and a mess of orders — and returns the orders
     * as plain rows for the oracle.
     *
     * @return list<array{status:string, type:string, amount:int, meta:array, created_at:Carbon, bot_user_id:int}>
     */
    private function randomShop(Tenant $shop): array
    {
        $plans = [$this->plan($shop, 'P1'), $this->plan($shop, 'P2'), $this->plan($shop, 'P3')];
        $panels = [$this->panel($shop, 'S1x'.$shop->id), $this->panel($shop, 'S2x'.$shop->id)];
        $location = Location::create(['tenant_id' => $shop->id, 'panel_id' => $panels[1]->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true, 'capacity' => 10]);
        $groups = [
            UserGroup::create(['tenant_id' => $shop->id, 'name' => 'G1', 'is_default' => true, 'sort_order' => 2]),
            UserGroup::create(['tenant_id' => $shop->id, 'name' => 'G2', 'sort_order' => 1]),
            UserGroup::create(['tenant_id' => $shop->id, 'name' => 'Nobody', 'sort_order' => 3]),
        ];

        $users = [];
        for ($i = 0; $i < 15; $i++) {
            $users[] = $this->customer($shop, [
                'group_id' => [null, $groups[0]->id, $groups[1]->id][mt_rand(0, 2)],
                'created_at' => now()->subDays(mt_rand(0, 120))->subMinutes(mt_rand(0, 1400)),
            ]);
        }

        $metas = [[], [], [], ['trial' => true], ['wallet_topup' => true], ['reseller_buy' => true], ['gift' => true],
            ['imported' => true], ['bulk_gift' => true, 'add_days' => 5], ['location_id' => $location->id]];
        $statuses = ['active', 'paid', 'provisioning', 'pending', 'canceled', 'failed', 'refunded', 'active'];

        $rows = [];
        for ($i = 0; $i < 70; $i++) {
            $status = $statuses[mt_rand(0, count($statuses) - 1)];
            $meta = $metas[mt_rand(0, count($metas) - 1)];
            $o = $this->order($shop, [0, 1000, 25000, 99000, 150000][mt_rand(0, 4)], [
                'bot_user_id' => $users[mt_rand(0, 14)]->id,
                'plan_id' => mt_rand(0, 3) ? $plans[mt_rand(0, 2)]->id : null,
                'type' => ['new', 'renew', 'topup', 'migrate'][mt_rand(0, 3)],
                'status' => $status,
                'meta' => $meta,
                'source' => [null, 'organic', 'broadcast', 'referral', 'campaign'][mt_rand(0, 4)],
                'created_at' => now()->subDays(mt_rand(0, 120))->subMinutes(mt_rand(0, 1400)),
                'refunded_at' => $status === 'refunded' ? now()->subDays(mt_rand(0, 60)) : null,
            ]);
            $rows[] = [
                'status' => $o->status, 'type' => $o->type, 'amount' => (int) $o->amount, 'meta' => $meta,
                'created_at' => $o->created_at->copy(), 'bot_user_id' => (int) $o->bot_user_id,
            ];

            if (mt_rand(0, 2)) {
                $this->account($o, mt_rand(0, 4) ? $panels[mt_rand(0, 1)] : null, [
                    'status' => ['active', 'active', 'expired', 'limited', 'disabled'][mt_rand(0, 4)],
                    'expires_at' => mt_rand(0, 1) ? now()->addHours(mt_rand(-48, 200)) : null,
                    'used_traffic_bytes' => mt_rand(0, 5) * 1000000,
                ]);
            }
            for ($p = mt_rand(0, 2); $p > 0; $p--) {
                $payStatus = ['confirmed', 'pending', 'failed'][mt_rand(0, 2)];
                $this->pay($o, ['card', 'gateway', 'wallet', 'usdt'][mt_rand(0, 3)], $payStatus, [
                    'receipt_path' => mt_rand(0, 1) ? 'photo' : null,
                    'confirmed_at' => $payStatus === 'confirmed' ? now()->subDays(mt_rand(0, 100)) : null,
                    'created_at' => now()->subDays(mt_rand(0, 100)),
                ]);
            }
        }

        return $rows;
    }

    /**
     * A customer whose group is not one of the shop's own was dropped from the group split — their
     * sales then vanished from a table that promises to add up to the revenue. They are priced as
     * having no group, so that is where they are counted.
     */
    public function test_a_customer_in_a_group_the_shop_does_not_own_counts_as_ungrouped(): void
    {
        $mine = $this->shop();
        $foreignGroup = UserGroup::create(['tenant_id' => $this->shop()->id, 'name' => 'NotMine', 'sort_order' => 1]);
        $vip = UserGroup::create(['tenant_id' => $mine->id, 'name' => 'VIP', 'sort_order' => 1]);

        $this->order($mine, 100000, ['bot_user_id' => $this->customer($mine, ['group_id' => $vip->id])->id]);
        $stray = $this->customer($mine, ['group_id' => $foreignGroup->id]);
        $this->account($this->order($mine, 50000, ['bot_user_id' => $stray->id]), null);

        $rows = ShopAnalytics::forTenant($mine)->salesByGroup(AnalyticsRange::preset('30d'));

        $this->assertSame(150000, array_sum(array_column($rows, 'revenue')));
        $this->assertSame(['VIP', 'بدون گروه'], array_column($rows, 'label'));
        $this->assertSame(['members' => 1, 'active' => 1, 'orders' => 1, 'revenue' => 50000],
            array_intersect_key($rows[1], array_flip(['members', 'active', 'orders', 'revenue'])));
        $this->assertNotContains('NotMine', array_column($rows, 'label'), "another shop's group is never named");
    }

    // ── nothing to divide by ────────────────────────────────────────────────────────────────

    public function test_an_empty_shop_answers_zeros_and_never_divides_by_zero(): void
    {
        $shop = $this->shop();
        $period = AnalyticsRange::preset('30d');

        foreach ([ShopAnalytics::forTenant($shop), ShopAnalytics::forTenants([])] as $a) {
            $this->assertSame([
                'revenue' => 0, 'orders' => 0, 'aov' => 0, 'new_customers' => 0, 'paying_customers' => 0,
                'renewals' => 0, 'renewal_rate' => 0.0, 'refunds' => 0, 'receipts' => 0,
            ], $a->kpis($period));
            $this->assertSame(['trials' => 0, 'converted' => 0, 'rate' => 0], $a->trialConversion($period));
            $this->assertSame(['started' => 0, 'trial' => 0, 'purchased' => 0, 'renewed' => 0], $a->funnel($period));
            $this->assertSame(['count' => 0, 'value' => 0], $a->abandoned($period));
            $this->assertSame(['filed' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0, 'avg_seconds' => null, 'timed' => 0], $a->receipts($period));
            $this->assertSame(['active' => 0, 'expiring' => 0, 'expired' => 0, 'limited' => 0, 'disabled' => 0, 'total' => 0], $a->services());
            foreach (['salesByPanel', 'salesByRail', 'salesBySource', 'salesByGroup', 'paymentsByRail', 'topSpenders'] as $split) {
                $this->assertSame([], $a->{$split}($period), $split);
            }
            $this->assertSame([], $a->salesByPlan($period, null, true));
            $this->assertSame([], $a->topTraffic());
            $daily = $a->daily($period);
            $this->assertCount(30, $daily);
            $this->assertSame(0, array_sum(array_column($daily, 'revenue')));
        }

        // And every widget renders it, rather than a division error.
        $this->signIn($this->admin($shop));
        foreach (self::widgets() as $widget) {
            if ($widget === TopTrafficTable::class) {
                $this->assertFalse($widget::canView(), 'no usage reported: the traffic table hides rather than reads «nobody uses it»');

                continue;
            }
            Livewire::test($widget, ['pageFilters' => ['range' => '30d']])->assertSuccessful();
        }
        Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '30d']])->assertSee('بدون تغییر');
        Livewire::test(ReceiptStats::class, ['pageFilters' => ['range' => '30d']])->assertSee('—');
    }

    /** A refund figure is never negative and never more than was paid, however the row was written. */
    public function test_refunds_are_clamped_to_what_was_paid(): void
    {
        $shop = $this->shop();
        $refund = fn (int $amount, array $meta) => $this->order($shop, $amount, ['status' => 'refunded', 'refunded_at' => now(), 'meta' => $meta]);

        $refund(100000, ['refund_partial' => true, 'refund_amount' => 40000]);    // 40,000
        $refund(100000, ['refund_partial' => true, 'refund_amount' => -5000]);    // 0, not −5,000
        $refund(100000, ['refund_partial' => true, 'refund_amount' => 900000]);   // 100,000, not 900,000
        $refund(50000, []);                                                       // 50,000
        $refund(0, []);                                                           // a free order: nothing
        // A wallet load handed back: revenue never counted it, so its reversal is not a refund of it.
        $this->order($shop, 70000, ['type' => 'topup', 'status' => 'refunded', 'refunded_at' => now(), 'meta' => ['wallet_topup' => true]]);

        $k = ShopAnalytics::forTenant($shop)->kpis(AnalyticsRange::preset('today'));

        $this->assertSame(190000, $k['refunds']);
        $this->assertSame(0, $k['revenue'], 'a refunded order is not revenue');
    }

    public function test_the_change_against_the_previous_window_reads_both_ways(): void
    {
        $shop = $this->shop();
        $this->order($shop, 100000, ['created_at' => now()->subDays(40)]);   // previous 30 days
        $this->order($shop, 100000, ['created_at' => now()->subDays(45)]);
        $this->order($shop, 100000);                                         // this window

        $this->signIn($this->admin($shop));

        Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '30d']])
            ->assertSee('−۵۰.۰٪ نسبت به بازهٔ قبل');

        // Nothing before, something now: no percentage of zero.
        Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '7d']])
            ->assertSee('در بازهٔ قبل صفر بود')
            ->assertDontSee('INF')
            ->assertDontSee('NAN');
    }

    // ── the date filter ─────────────────────────────────────────────────────────────────────

    public function test_unreadable_or_impossible_dates_fall_back_to_the_default_window(): void
    {
        $default = AnalyticsRange::preset(AnalyticsRange::DEFAULT);
        $custom = fn (mixed $from, mixed $until) => AnalyticsRange::fromFilters(['range' => 'custom', 'from' => $from, 'until' => $until]);

        foreach ([
            ['۱۴۰۵/۱۳/۰۱', '۱۴۰۵/۰۷/۰۱'],   // no 13th month
            ['۱۴۰۵/۰۷/۳۲', '۱۴۰۵/۰۷/۰۱'],   // no 32nd day
            ['۱۴۰۵/۰۸/۳۱', '۱۴۰۵/۰۸/۳۰'],   // آبان has 30 days
            ['2026/10/01', '2026/10/09'],     // Gregorian typed into a Jalali field
            ['۱۴۰۵/۰۷', '۱۴۰۵/۰۷/۰۱'],
            ['', '۱۴۰۵/۰۷/۰۱'],
            ['۱۴۰۵/۰۷/۰۱', ''],
            ['DROP TABLE orders', '۱۴۰۵/۰۷/۰۱'],
            [['۱۴۰۵/۰۷/۰۱'], '۱۴۰۵/۰۷/۰۱'],   // Livewire state the browser set to an array
            [null, null],
        ] as [$from, $until]) {
            $range = $custom($from, $until);
            $this->assertEquals($default->startsAt, $range->startsAt, json_encode([$from, $until], JSON_UNESCAPED_UNICODE));
            $this->assertEquals($default->endsAt, $range->endsAt);
        }

        $this->assertSame(30, AnalyticsRange::fromFilters(null)->days());
        $this->assertSame(30, AnalyticsRange::fromFilters([])->days());
        $this->assertSame(30, AnalyticsRange::fromFilters(['range' => 'forever'])->days());
        $this->assertSame(30, AnalyticsRange::fromFilters(['range' => ['7d']])->days());
        $this->assertSame([1, 7, 30, 90], array_map(fn ($k) => AnalyticsRange::preset($k)->days(), ['today', '7d', '30d', '90d']));
    }

    public function test_a_custom_range_is_ordered_padded_and_capped(): void
    {
        // Typed the wrong way round: the same days.
        $swapped = AnalyticsRange::custom('۱۴۰۵/۰۷/۱۰', ' 1405-07-01 ');
        $this->assertSame('2026-09-23 00:00:00', $swapped->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-03 00:00:00', $swapped->endsAt->format('Y-m-d H:i:s'));
        $this->assertSame(10, $swapped->days());

        // A single day.
        $this->assertSame(1, AnalyticsRange::custom('۱۴۰۵/۰۷/۱۸', '۱۴۰۵/۰۷/۱۸')->days());

        // Five years asked for: the last MAX_DAYS of them, ending where the seller said.
        $huge = AnalyticsRange::custom('۱۴۰۰/۰۱/۰۱', '۱۴۰۵/۰۷/۱۸');
        $this->assertSame(AnalyticsRange::MAX_DAYS, $huge->days());
        $this->assertSame('2026-10-11 00:00:00', $huge->endsAt->format('Y-m-d H:i:s'));

        // Exactly MAX_DAYS is allowed through untouched; one more is trimmed from the start.
        $end = Carbon::parse('2026-10-10', config('app.timezone'));
        $this->assertSame(AnalyticsRange::MAX_DAYS, Period::range($end->copy()->subDays(AnalyticsRange::MAX_DAYS - 1), $end)->days());
        $this->assertSame(AnalyticsRange::MAX_DAYS, AnalyticsRange::custom('۱۴۰۴/۰۷/۱۷', '۱۴۰۵/۰۷/۱۸')->days());
    }

    public function test_a_window_that_runs_into_the_future_stops_the_chart_at_today(): void
    {
        $shop = $this->shop();
        $this->order($shop, 7000);
        $a = ShopAnalytics::forTenant($shop);

        $ahead = Period::range(now()->subDays(2), now()->addDays(10));
        $days = $a->daily($ahead);
        $this->assertSame(['2026-10-08', '2026-10-09', '2026-10-10'], array_column($days, 'date'));
        $this->assertSame(7000, $a->kpis($ahead)['revenue']);

        $future = Period::range(now()->addDays(5), now()->addDays(10));
        $this->assertSame([], $a->daily($future));
        $this->assertSame(0, $a->kpis($future)['revenue']);
    }

    public function test_the_day_is_cut_at_the_app_timezones_midnight_whatever_it_is(): void
    {
        $tz = config('app.timezone');
        $phpTz = date_default_timezone_get();

        try {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');

            $range = AnalyticsRange::custom('۱۴۰۵/۰۷/۱۷', '۱۴۰۵/۰۷/۱۷');
            $this->assertSame('2026-10-09 00:00:00 UTC', $range->startsAt->format('Y-m-d H:i:s T'));
            $this->assertSame('2026-10-10 00:00:00 UTC', $range->endsAt->format('Y-m-d H:i:s T'));

            $today = AnalyticsRange::preset('today');
            $this->assertSame('00:00:00 UTC', $today->startsAt->format('H:i:s T'));
        } finally {
            config(['app.timezone' => $tz]);
            date_default_timezone_set($phpTz);
        }
    }

    // ── the cache every shop shares ─────────────────────────────────────────────────────────

    public function test_no_two_shops_or_windows_ever_share_a_cached_figure(): void
    {
        $a = $this->shop();
        $b = $this->shop();
        $p = AnalyticsRange::preset('30d');

        $this->assertSame('A', ShopAnalytics::forTenant($a)->remember('kpis', $p, fn () => 'A'));
        $this->assertSame('B', ShopAnalytics::forTenant($b)->remember('kpis', $p, fn () => 'B'));
        $this->assertSame('AB', ShopAnalytics::forTenants([$a->id, $b->id])->remember('kpis', $p, fn () => 'AB'));
        $this->assertSame('AB', ShopAnalytics::forTenants([$b->id, $a->id, $b->id])->remember('kpis', $p, fn () => 'wrong'), 'the same bots in any order are one entry');
        $this->assertSame('none', ShopAnalytics::forTenants([])->remember('kpis', $p, fn () => 'none'));

        $this->assertSame('7d', ShopAnalytics::forTenant($a)->remember('kpis', AnalyticsRange::preset('7d'), fn () => '7d'));
        $this->assertSame('prev', ShopAnalytics::forTenant($a)->remember('kpis', $p->previous(), fn () => 'prev'));
        $this->assertSame('since', ShopAnalytics::forTenant($a)->remember('kpis', $p->startsAt, fn () => 'since'));
        $this->assertSame('all', ShopAnalytics::forTenant($a)->remember('kpis', null, fn () => 'all'));
        $this->assertSame('daily', ShopAnalytics::forTenant($a)->remember('daily', $p, fn () => 'daily'));
        $this->assertSame('A', ShopAnalytics::forTenant($a)->remember('kpis', $p, fn () => 'wrong'));
    }

    /** With the cache warm from one shop's dashboard, the next shop's admin still reads their own. */
    public function test_a_warm_cache_from_one_shop_never_reaches_the_next_shops_dashboard(): void
    {
        $first = $this->shop();
        $this->order($first, 123456, ['plan_id' => $this->plan($first, 'FirstPlan')->id]);
        $second = $this->shop();
        $this->order($second, 777000, ['plan_id' => $this->plan($second, 'SecondPlan')->id]);

        $this->signIn($this->admin($first));
        foreach (self::widgets() as $widget) {
            if ($widget::canView()) {
                Livewire::test($widget, ['pageFilters' => ['range' => '30d']])->assertSuccessful();
            }
        }

        auth('store')->logout();
        $this->signIn($this->admin($second));

        Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '30d']])
            ->assertSee('۷۷۷,۰۰۰')
            ->assertDontSee('۱۲۳,۴۵۶');
        Livewire::test(SalesByPlanTable::class, ['pageFilters' => ['range' => '30d']])
            ->assertSee('SecondPlan')
            ->assertDontSee('FirstPlan');
    }

    // ── who may look ────────────────────────────────────────────────────────────────────────

    /**
     * The component itself refuses, not only the dashboard's list of widgets: a widget addressed
     * directly — or an open tab whose admin has since lost `stats` — must not render the shop's
     * revenue to someone the shop limited to tickets. Filament's CanAuthorizeAccess re-asks canView()
     * on every mount and hydrate today; these pin that, so an upgrade that stops doing it fails here.
     */
    public function test_every_widget_refuses_an_admin_without_the_stats_scope_when_called_directly(): void
    {
        $shop = $this->shop(['admin_scopes' => ['900' => ['tickets']]]);
        $this->order($shop, 123456);
        $this->signIn($this->admin($shop));

        foreach (self::widgets() as $widget) {
            Livewire::test($widget, ['pageFilters' => ['range' => '30d']])->assertForbidden();
        }
    }

    public function test_every_widget_refuses_when_nobody_is_signed_in(): void
    {
        $this->order($this->shop(), 123456);
        Filament::setCurrentPanel('store');

        foreach (self::widgets() as $widget) {
            Livewire::test($widget, ['pageFilters' => ['range' => '30d']])->assertForbidden();
        }
    }

    public function test_an_open_tab_stops_answering_once_the_stats_scope_is_withdrawn(): void
    {
        $shop = $this->shop();
        $this->order($shop, 123456);
        $admin = $this->admin($shop);
        $this->signIn($admin);

        $kpis = Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '30d']])->assertSee('۱۲۳,۴۵۶');

        $shop->update(['branding' => array_merge($shop->branding, ['admin_scopes' => ['900' => ['tickets']]])]);
        auth('store')->setUser($admin->fresh());

        $kpis->call('$refresh')->assertForbidden();
    }

    /** The shop comes from the signed-in admin's row, never from anything the browser can send. */
    public function test_the_shop_is_never_read_from_the_session_or_the_request(): void
    {
        $mine = $this->shop();
        $this->order($mine, 123456);
        $theirs = $this->shop();
        $this->order($theirs, 777000);

        $this->signIn($this->admin($mine));
        session(['tenant_id' => $theirs->id, 'store_tenant_id' => $theirs->id, 'filament.store.tenant' => $theirs->id]);
        request()->merge(['tenant_id' => $theirs->id, 'tenant' => $theirs->id]);

        Livewire::test(AnalyticsKpis::class, ['pageFilters' => ['range' => '30d', 'tenant_id' => $theirs->id]])
            ->assertSee('۱۲۳,۴۵۶')
            ->assertDontSee('۷۷۷,۰۰۰');

        $this->get('/store?tenant_id='.$theirs->id)->assertSuccessful()->assertDontSee('Shop 2');
    }

    public function test_a_reseller_with_no_bot_reads_nothing_rather_than_the_parents_shop(): void
    {
        $parent = $this->shop();
        $this->order($parent, 999000);
        $me = $this->customer($parent);
        $reseller = Reseller::create(['bot_user_id' => $me->id, 'parent_tenant_id' => $parent->id, 'tenant_id' => null, 'status' => 'active']);
        $this->assertSame([], $reseller->botIds());

        Filament::setCurrentPanel('reseller');
        auth('reseller')->login($reseller);

        Livewire::test(ResellerPeriodStats::class)
            ->assertSuccessful()
            ->assertDontSee('۹۹۹,۰۰۰')
            ->assertSee('بدون تغییر');
    }

    // ── no polling ──────────────────────────────────────────────────────────────────────────

    public function test_no_statistics_widget_polls(): void
    {
        $shop = $this->shop();
        $o = $this->order($shop, 1000);
        $this->account($o, $this->panel($shop, 'P'), ['used_traffic_bytes' => 5]);
        $this->signIn($this->admin($shop));

        foreach (self::widgets() as $widget) {
            $html = Livewire::test($widget, ['pageFilters' => ['range' => '30d']])->html();
            $this->assertStringNotContainsString('wire:poll', $html, "{$widget} polls");
        }

        Filament::setCurrentPanel('reseller');
        $this->assertStringNotContainsString('wire:poll', Livewire::test(ResellerPeriodStats::class)->html());
    }

    // ── large shops ─────────────────────────────────────────────────────────────────────────

    /**
     * Every figure is a fixed number of queries whatever the size of the shop — grouped in SQL, never
     * a row per customer or per order — except the server split, which walks the window in chunks of
     * 500 and so grows by one chunk's lookups per 500 sales, never per sale.
     */
    public function test_the_number_of_queries_does_not_grow_with_the_shop(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'P');
        $plan = $this->plan($shop, 'Plan');
        $group = UserGroup::create(['tenant_id' => $shop->id, 'name' => 'G', 'sort_order' => 1]);
        $grow = function (int $n) use ($shop, $panel, $plan, $group) {
            for ($i = 0; $i < $n; $i++) {
                $o = $this->order($shop, 1000 + $i, [
                    'plan_id' => $plan->id, 'meta' => $i % 3 === 0 ? ['trial' => true] : [],
                    'bot_user_id' => $this->customer($shop, ['group_id' => $i % 2 ? $group->id : null])->id,
                ]);
                $this->account($o, $panel, ['used_traffic_bytes' => $i]);
                $this->pay($o, 'card', 'confirmed', ['receipt_path' => 'r']);
            }
        };
        $count = function () use ($shop): array {
            $out = [];
            $period = AnalyticsRange::preset('30d');
            foreach (array_keys($this->allFigures(ShopAnalytics::forTenant($shop), $period)) as $figure) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->allFigures(ShopAnalytics::forTenant($shop), $period)[$figure];
                $out[$figure] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }

            return $out;
        };

        $grow(3);
        $small = $count();
        $grow(40);
        $large = $count();

        $this->assertSame($small, $large, 'a figure ran more queries for a bigger shop');
    }

    // ── MySQL's spelling ────────────────────────────────────────────────────────────────────

    /**
     * The suite runs on sqlite, production on MySQL, and two figures branch on the driver. Every
     * query is compiled here by the MySQL grammar (pretended — nothing connects), so a sqlite-only
     * function leaking into the MySQL branch, or a builder call MySQL's grammar cannot compile,
     * fails here instead of on the live dashboard.
     */
    public function test_every_query_compiles_for_mysql_without_a_sqlite_function_in_it(): void
    {
        $shop = $this->shop();
        config(['database.connections.mysql_probe' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'probe',
            'username' => 'probe', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
        ]]);
        $default = DB::getDefaultConnection();

        try {
            DB::setDefaultConnection('mysql_probe');
            // Only ever asked to QUOTE a value for the query log; under pretend nothing is executed.
            $quoter = new \PDO('sqlite::memory:');
            DB::connection('mysql_probe')->setPdo($quoter)->setReadPdo($quoter);
            $queries = DB::connection('mysql_probe')->pretend(function () use ($shop) {
                $a = ShopAnalytics::forTenant($shop);
                $p = AnalyticsRange::preset('30d');
                $this->allFigures($a, $p);
                $a->salesWindow(now()->subDays(7));
                $a->topSpenders($p);
                $a->pendingReceipts();
                $a->pendingOrders();
                $a->servicesByPanel();
                $a->newCustomers();
            });
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('mysql_probe');
        }

        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertGreaterThan(30, count($queries));
        // The approval-time average is measured in PHP from explicit timestamps (no engine-specific
        // date arithmetic at all); its read still has to compile under the MySQL grammar.
        $this->assertStringContainsString('`payments`.`payload`', $sql, 'the approval-time read compiled for MySQL');
        $this->assertStringContainsString('`orders`.`tenant_id`', $sql, 'compiled by the MySQL grammar');
        foreach (['julianday', 'strftime', 'EXTRACT(EPOCH'] as $foreign) {
            $this->assertStringNotContainsStringIgnoringCase($foreign, $sql);
        }
    }

    // ── the index migration ─────────────────────────────────────────────────────────────────

    // ── the bot prints what it always printed ───────────────────────────────────────────────

    /**
     * StatsScreen's breakdowns moved onto ShopAnalytics. The expected text below was produced by the
     * screen as it stood BEFORE that refactor (53d3ca2) on exactly this data, so any difference is a
     * change in what a seller reads in the bot, not a matter of taste.
     *
     * One deliberate change since: «🖥 به تفکیک پنل» now leads with each panel's 30-day sales (the
     * per-panel breakdown the owner asked for with per-admin panel limits). The 80,000 renewal has
     * no panel and is 60 days old, so neither line counts it.
     */
    public function test_the_bot_screens_print_exactly_what_they_printed_before_the_refactor(): void
    {
        $shop = $this->shop();
        BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        $basic = $this->plan($shop, 'Basic');
        $pro = $this->plan($shop, 'Pro');
        $de = $this->panel($shop, 'DE');
        $nl = $this->panel($shop, 'NL');
        $vip = UserGroup::create(['tenant_id' => $shop->id, 'name' => 'VIP', 'is_default' => true, 'sort_order' => 1]);
        UserGroup::create(['tenant_id' => $shop->id, 'name' => 'Empty', 'sort_order' => 2]);

        $ali = $this->customer($shop, ['first_name' => 'Ali', 'username' => 'ali', 'group_id' => $vip->id]);
        $sara = $this->customer($shop, ['first_name' => 'Sara', 'created_at' => now()->subDays(3)]);
        $old = $this->customer($shop, ['first_name' => 'Old', 'created_at' => now()->subDays(90)]);

        $a = $this->order($shop, 300000, ['bot_user_id' => $ali->id, 'plan_id' => $pro->id, 'source' => 'broadcast']);
        $this->account($a, $de, ['expires_at' => now()->addDays(2)]);
        $this->pay($a, 'card');
        $b = $this->order($shop, 120000, ['bot_user_id' => $sara->id, 'plan_id' => $basic->id, 'created_at' => now()->subDays(5)]);
        $this->account($b, $nl, ['expires_at' => now()->addDays(20)]);
        $this->pay($b, 'gateway');
        $c = $this->order($shop, 80000, ['bot_user_id' => $old->id, 'plan_id' => $basic->id, 'type' => 'renew', 'created_at' => now()->subDays(60)]);
        $this->account($c, null, ['status' => 'expired']);
        $this->pay($c, 'wallet');
        $this->order($shop, 0, ['bot_user_id' => $sara->id, 'meta' => ['trial' => true], 'created_at' => now()->subDays(6)]);
        $this->order($shop, 50000, ['bot_user_id' => $ali->id, 'type' => 'topup', 'meta' => ['wallet_topup' => true]]);
        $this->order($shop, 70000, ['bot_user_id' => $old->id, 'status' => 'pending']);
        $this->order($shop, 0, ['bot_user_id' => $old->id, 'type' => 'topup', 'meta' => ['bulk_gift' => true, 'add_days' => 5]]);

        $screens = [];
        foreach (['admin:stats', 'stats:plans', 'stats:plans:0', 'stats:panels', 'stats:rails:0', 'topu:buy', 'stats:groups', 'stats:trial', 'stats:expiring', 'stats:sources'] as $callback) {
            $screens[$callback] = $this->screenText($shop, $callback);
        }

        $this->assertSame(self::LEGACY_SCREENS, $screens);
    }

    /**
     * Captured from StatsScreen at 53d3ca2 — the screen before ShopAnalytics — on the data above,
     * plus the two additions since (today against an ordinary day, «🖥 سرورها»), which ShopAnalytics
     * did not change and this snapshot now pins too.
     */
    private const LEGACY_SCREENS = [
        'admin:stats' => '📈 آمار و گزارش
━━━━━━━━━━━━━━
💰 فروش (تعداد · درآمد):
• امروز: 1 · 300,000 ت
• ۷ روز اخیر: 2 · 420,000 ت
• ۳۰ روز اخیر: 2 · 420,000 ت
• کل: 3 · 500,000 ت
🎁 تحویل رایگان (هدیه/تست): امروز 0 · کل 1
➕ تمدید رایگان (روز هدیه): امروز 1 · کل 1
👛 شارژ کیف پول (فروش نیست): امروز 50,000 · کل 50,000 ت
📈 امروز تا این لحظه نسبت به یک روز معمول: ▰▰▰▰▰▰▰▱▱▱ ۷۱٪
━━━━━━━━━━━━━━
👥 کاربران: 4 (امروز +2)
🟢 سرویس فعال: 2  ·  ⛔️ منقضی: 1
⏳ در انتظار پرداخت: 1
━━━━━━━━━━━━━━
🖥 سرورها:
⚪️ DE · ۱ سرویس فعال
⚪️ NL · ۱ سرویس فعال

برای گزارش دقیق‌تر، یکی را انتخاب کنید 👇',
        // The two with a range (2026-12-25): thirty days unless asked otherwise, and the rails split SALES, not payments.
        'stats:plans' => '📦 فروش به تفکیک پلن — ۳۰ روز اخیر
━━━━━━━━━━━━━━
• Pro: 1 فروش · 300,000 ت
• Basic: 1 فروش · 120,000 ت',
        'stats:plans:0' => '📦 فروش به تفکیک پلن — از ابتدا
━━━━━━━━━━━━━━
• Pro: 1 فروش · 300,000 ت
• Basic: 2 فروش · 200,000 ت',
        'stats:panels' => '🖥 به تفکیک پنل
━━━━━━━━━━━━━━
💰 فروش ۳۰ روز اخیر (تعداد · درآمد):
• DE: 1 · 300,000 ت (امروز 1 · 300,000 ت)
• NL: 1 · 120,000 ت
━━━━━━━━━━━━━━
🟢 سرویس‌ها (فعال / کل):
• بدون پنل (دستی): 0 فعال / 1 کل
• DE: 1 فعال / 1 کل
• NL: 1 فعال / 1 کل',
        'stats:rails:0' => '💳 فروش به تفکیک روش پرداخت — از ابتدا
━━━━━━━━━━━━━━
• کارت‌به‌کارت: 1 فروش · 300,000 ت (60٪)
• درگاه آنلاین: 1 فروش · 120,000 ت (24٪)
• کیف پول: 1 فروش · 80,000 ت (16٪)

💰 جمع: 500,000 تومان
ℹ️ شارژ کیف پول فروش نیست و اینجا نمی‌آید؛ خریدی که از کیف پول پرداخت شده زیر «کیف پول» است.',
        'topu:buy' => '💳 بیشترین خرید
━━━━━━━━━━━━━━
1) Ali @ali — 300,000 ت
2) Sara — 120,000 ت
3) Old — 80,000 ت',
        'stats:groups' => '👥 آمار به تفکیک گروه کاربری
━━━━━━━━━━━━━━
• VIP ⭐️: 1 کاربر · 1 سرویس فعال · 300,000 ت
• بدون گروه: 3 کاربر · 1 سرویس فعال · 200,000 ت',
        'stats:trial' => '🎁 تبدیل تست رایگان → خرید
━━━━━━━━━━━━━━
👥 تست‌گرفته‌ها: 1 نفر
✅ تبدیل به خرید: 1 نفر
📈 نرخ تبدیل: 100٪',
        'stats:expiring' => '⏳ سرویس‌های رو‌به‌انقضا (۳ روز آینده)
━━━━━━━━━━━━━━
📄 مجموع: ۱ سرویس

• e1 — ۱۴۰۵/۰۷/۲۰ - ۱۲:۰۰',
        'stats:sources' => '📣 فروش از کدام کانال
━━━━━━━━━━━━━━
🗓 بازه: ۳۰ روز اخیر

📢 پیام همگانی
   ۱ فروش · ۳۰۰,۰۰۰ ت (۷۱٪) · میانگین ۳۰۰,۰۰۰ ت
❔ نامشخص (پیش از این نسخه)
   ۱ فروش · ۱۲۰,۰۰۰ ت (۲۹٪) · میانگین ۱۲۰,۰۰۰ ت

💰 جمع: ۴۲۰,۰۰۰ تومان

هر فروش فقط به یک کانال نسبت داده می‌شود، به این ترتیب: کدی که مشتری زده، بعد پیام همگانی ۷۲ ساعت اخیر، بعد همکار فروش، لینک ردیاب، معرف، و در آخر مستقیم.
سفارش‌های قدیمی‌تر از این قابلیت «نامشخص» گزارش می‌شوند.',
    ];

    private function screenText(Tenant $tenant, string $callback): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $callback,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private'],
                'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]));

        foreach ($bot->getRequestHistory() as $r) {
            $sent = TelegramRequests::decode($r['request'] ?? null);
            if (isset($sent['text'])) {
                return $sent['text'];
            }
        }

        return '';
    }
}
