<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\CustomGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The stats dashboard and the custom payment gateway — CustomGatewayHandlers, 502 statements at 19%.
 *
 * The name says gateway; nine tenths of it is statistics. That matters for what is worth testing here:
 * these screens move no money, but they are what a seller reads before deciding what to stock, who to
 * chase and whether the shop is growing. A number that is quietly wrong is a decision quietly wrong,
 * and nothing downstream ever contradicts it.
 *
 * Two properties carry most of the value. Every figure must be scoped to ONE shop — a revenue total
 * that includes a neighbour's orders is a data leak wearing a chart — and revenue must count sales
 * only, because the system mints paid zero-amount orders for gifts, trials, family bundles and
 * referral days. Counting those is how the screen came to report «today: 37 orders · 0 toman».
 */
class StatsAndGatewayAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    private function shop(array $paymentConfig = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'payment_config' => $paymentConfig,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'C',
        ]);
    }

    /** A service on a shop. accounts.order_id is NOT NULL, so every one needs an order behind it. */
    private function service(Tenant $tenant, BotUser $customer, array $over = []): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0,
        ], $over));
    }

    /** A completed sale. `meta` decides whether it counts as revenue or as a free delivery. */
    private function sale(Tenant $tenant, int $amount, array $over = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'active', 'amount' => $amount, 'currency' => 'IRT',
            'meta' => [],
        ], $over));
    }

    /** The shop's first custom gateway, read the way the bot reads it. */
    private function gateway(Tenant $tenant): array
    {
        return CustomGateways::all($tenant->fresh())[0] ?? [];
    }

    /** A shop with one custom gateway already configured, and that gateway's id. */
    private function shopWithGateway(array $over = []): array
    {
        $tenant = $this->shop();
        $id = CustomGateways::add($tenant, $over + ['name' => 'GW', 'pay_url' => 'https://pay.example.com/go']);

        return [$tenant->fresh(), $id];
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /**
     * The dashboard is the most expensive read in the bot, so it is cached for a minute.
     *
     * One tap runs 26 queries, 17 carrying a `json_extract` predicate — `meta->wallet_topup`,
     * `meta->reseller_buy`, `meta->imported` — and a JSON path cannot use an index, so each walks
     * a row set that grows with the shop for ever. Re-opening the screen, or paging into a
     * breakdown and back, must not pay that again.
     */
    public function test_the_dashboard_does_not_recompute_its_totals_on_every_tap(): void
    {
        $tenant = $this->shop();
        $this->sale($tenant, 250000);

        $this->tap($tenant, 'admin:stats');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $body = $this->tap($tenant, 'admin:stats');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $json = array_filter($queries, fn ($q) => str_contains($q['query'], 'json_'));

        $this->assertStringContainsString('250,000', $body, 'the cached screen still shows the real figures');
        $this->assertSame([], $json, 'the second tap must not re-run the un-indexable aggregates');
    }

    // ── the dashboard additions ─────────────────────────────────────────

    /** «🖥 سرورها»: each panel's state, its last answer time and the services it carries. */
    public function test_the_dashboard_shows_each_server_with_its_services(): void
    {
        $tenant = $this->shop(['stars' => ['rate' => 15000]]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'آلمان', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
            'health' => ['reachable' => true, 'latencyMs' => 120, 'fails' => 0], 'last_health_at' => now(),
        ]);
        $this->service($tenant, $this->customer($tenant), ['panel_id' => $panel->id]);
        $down = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'هلند', 'base_url' => 'http://q.test',
            'username' => 'u', 'password' => 'p', 'status' => 'unreachable', 'audience' => 'all',
            'health' => ['reachable' => false, 'fails' => 4],
        ]);

        $body = $this->tap($tenant, 'admin:stats');

        $this->assertStringContainsString('🟢 آلمان · ۱۲۰ms · ۱ سرویس فعال', $body);
        $this->assertStringContainsString('🔴 هلند', $body);
        $this->assertStringContainsString('⭐ استارز · 15,000', $body, 'the shop\'s rates as chips');
        $this->assertStringContainsString('"disabled"', $body, 'chips are labels, not buttons that do things');
    }

    /**
     * A down server is listed FIRST, so a shop with more servers than the list shows still sees it;
     * a server never probed is ⚪️ (no state), and one failed probe while still selling is 🟡.
     */
    public function test_a_down_server_is_never_the_one_cut_off(): void
    {
        $tenant = $this->shop();
        $make = fn (string $name, array $over) => Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => $name, 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
            'health' => ['reachable' => true, 'latencyMs' => 90], 'last_health_at' => now(),
        ], $over));
        for ($i = 1; $i <= 9; $i++) {
            $make("S{$i}", []);
        }
        $make('DOWN', ['status' => 'unreachable', 'health' => ['reachable' => false]]);
        $make('FLAKY', ['health' => ['reachable' => false]]);
        $make('NEW', ['health' => null, 'last_health_at' => null]);

        $body = $this->tap($tenant, 'admin:stats');

        $this->assertStringContainsString('🔴 DOWN', $body);
        $this->assertStringContainsString('🟡 FLAKY', $body);
        $this->assertStringContainsString('⚪️ NEW', $body);
        $this->assertStringContainsString('سرور دیگر', $body, 'the rest are counted, not silently dropped');
    }

    /** One line that says whether today is a good day: today's revenue against an ordinary day's. */
    public function test_today_is_compared_with_an_ordinary_day(): void
    {
        $tenant = $this->shop();
        // A shop selling for over a month: its ordinary day is the 30-day total over 30.
        $tenant->forceFill(['created_at' => now()->subDays(60)])->save();
        $this->sale($tenant, 300000, ['created_at' => now()->subDays(10)]);
        $this->sale($tenant, 300000, ['created_at' => now()->subDays(20)]);
        $this->sale($tenant, 10000);

        $this->assertStringContainsString('📈 امروز تا این لحظه نسبت به یک روز معمول: ▰▰▰▰▰▱▱▱▱▱', $this->tap($tenant, 'admin:stats'));

        $busy = $this->shop();
        $busy->forceFill(['created_at' => now()->subDays(60)])->save();
        $this->sale($busy, 300000, ['created_at' => now()->subDays(5)]);
        $this->sale($busy, 900000);
        $this->assertStringContainsString('🔥 امروز', $this->tap($busy, 'admin:stats'));

        // A shop opened TODAY has no ordinary day but this one — not «۲۰۰۰٪ میانگین».
        $new = $this->shop();
        $this->sale($new, 900000);
        $this->assertStringContainsString('▰▰▰▰▰▰▰▰▰▰ ۱۰۰٪', $this->tap($new, 'admin:stats'));
    }

    /**
     * «آمار روز قبل رو بتونیم ببینیم عالی میشه»: the day figures can describe yesterday, midnight to
     * midnight — not today, not the day before, and not «۷ روز اخیر» with yesterday folded inside.
     */
    public function test_the_day_figures_can_be_switched_to_yesterday(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $tenant = $this->shop();
        $this->sale($tenant, 111000);                                                         // today
        $this->sale($tenant, 200000, ['created_at' => now()->subDay()->startOfDay()]);        // yesterday 00:00
        $this->sale($tenant, 50000, ['created_at' => now()->startOfDay()->subSecond()]);      // yesterday 23:59:59
        $this->sale($tenant, 999000, ['created_at' => now()->subDays(2)->setTime(23, 0)]);    // the day before
        $this->customer($tenant)->forceFill(['created_at' => now()->subDay()->setTime(9, 0)])->save();

        $today = $this->tap($tenant, 'admin:stats');
        $this->assertStringContainsString('• امروز: 1 · 111,000 ت', $today);
        $this->assertStringContainsString('✅ 📅 امروز', $today, 'today is the default and says so');

        $body = $this->tap($tenant, 'stats:day:yesterday');
        $this->assertStringContainsString('📈 آمار و گزارش — دیروز', $body);
        $this->assertStringContainsString('• دیروز: 2 · 250,000 ت', $body, 'both edges of yesterday, neither neighbour');
        $this->assertStringContainsString('(دیروز +1)', $body, 'yesterday\'s new customer, not today\'s admin');
        $this->assertStringContainsString('✅ 📅 دیروز', $body);
        $this->assertStringNotContainsString('✅ 📅 امروز', $body);
        // The windows that are not «a day» stay as they were.
        $this->assertStringContainsString('• کل: 4 · 1,360,000 ت', $body);

        $this->assertStringContainsString('• امروز: 1 · 111,000 ت', $this->tap($tenant, 'stats:day:today'));
    }

    /** A finished day is compared as a whole day: no «تا این لحظه». */
    public function test_yesterday_is_compared_with_an_ordinary_day_as_a_whole_day(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $tenant = $this->shop();
        $tenant->forceFill(['created_at' => now()->subDays(60)])->save();
        $this->sale($tenant, 300000, ['created_at' => now()->subDays(10)]);
        $this->sale($tenant, 900000, ['created_at' => now()->subDay()]);

        $body = $this->tap($tenant, 'stats:day:yesterday');

        $this->assertStringContainsString('🔥 دیروز', $body);
        $this->assertStringNotContainsString('تا این لحظه', $body);
    }

    /** A quiet yesterday reads as a bar against a normal day, and its free deliveries are yesterday's. */
    public function test_a_quiet_yesterday_and_its_free_deliveries(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $tenant = $this->shop();
        $tenant->forceFill(['created_at' => now()->subDays(60)])->save();
        $this->sale($tenant, 300000, ['created_at' => now()->subDays(10)]);
        $this->sale($tenant, 300000, ['created_at' => now()->subDays(20)]);
        $this->sale($tenant, 10000, ['created_at' => now()->subDay()]);
        $this->sale($tenant, 0, ['created_at' => now()->subDay(), 'meta' => ['trial' => true]]);
        $this->sale($tenant, 0, ['meta' => ['trial' => true]]);   // today's — not yesterday's

        $body = $this->tap($tenant, 'stats:day:yesterday');

        $this->assertStringContainsString('📈 دیروز نسبت به یک روز معمول: ▰▰▰▰▰▱▱▱▱▱', $body);
        $this->assertStringContainsString('🎁 تحویل رایگان (هدیه/تست): دیروز 1 · کل 2', $body);
    }

    public function test_only_an_admin_can_switch_the_stats_day(): void
    {
        $tenant = $this->shop();
        $this->sale($tenant, 200000, ['created_at' => now()->subDay()]);

        $this->assertStringNotContainsString('آمار و گزارش', $this->tap($tenant, 'stats:day:yesterday', from: 4242));
    }

    // ── the headline numbers ────────────────────────────────────────────

    public function test_revenue_counts_sales_and_not_the_free_deliveries_beside_them(): void
    {
        // The system mints paid zero-amount orders for gifts, trials, family-bundle children and
        // referral free days. Counting them as sales is how this screen came to report «today: 37
        // orders · 0 toman» — a number that reads as a catastrophe and means nothing.
        $tenant = $this->shop();
        $this->sale($tenant, 250000);
        $this->sale($tenant, 150000);
        $this->sale($tenant, 0, ['meta' => ['trial' => true]]);
        $this->sale($tenant, 0, ['meta' => ['gift' => true]]);

        $body = $this->tap($tenant, 'admin:stats');

        $this->assertStringContainsString('400,000', $body, 'revenue is the two real sales');
        $this->assertStringContainsString('تحویل رایگان', $body, 'and the free ones are their own line');
    }

    /**
     * Regression (reported by a seller): «🎁 تحویل رایگان (هدیه/تست)» read 36 on a day the shop had
     * given away exactly two trials, so the one figure on this screen a seller can verify by hand
     * was the one that disagreed with them.
     *
     * Every one of these also writes a zero-amount order in a paid state, and none is a delivery:
     * a bulk gift of DAYS over services the customers already had, a migration to another server,
     * and an account imported from a panel. A production row mixed trials, gifted-day
     * top-ups, migrations and an import.
     */
    public function test_free_deliveries_exclude_gifted_days_migrations_and_imports(): void
    {
        $tenant = $this->shop();

        $this->sale($tenant, 0, ['meta' => ['trial' => true]]);
        $this->sale($tenant, 0, ['meta' => ['trial' => true]]);

        // A 3-service bulk day-gift: three zero-amount top-ups, nothing delivered.
        for ($i = 0; $i < 3; $i++) {
            $this->sale($tenant, 0, ['type' => 'topup', 'meta' => ['bulk_gift' => true, 'add_days' => 30]]);
        }
        $this->sale($tenant, 0, ['type' => 'migrate']);
        $this->sale($tenant, 0, ['meta' => ['imported' => true]]);

        $this->assertSame(
            2,
            Order::where('tenant_id', $tenant->id)->freeFulfilments()->count(),
            'only the two trials were actually handed to a customer',
        );
        $this->assertSame(
            3,
            Order::where('tenant_id', $tenant->id)->freeExtensions()->count(),
            'the gifted days are real activity, counted as extensions',
        );

        $body = $this->tap($tenant, 'admin:stats');

        $this->assertStringContainsString('تحویل رایگان (هدیه/تست): امروز 2', $body);
        $this->assertStringContainsString('تمدید رایگان (روز هدیه): امروز 3', $body);
    }

    public function test_no_figure_on_the_dashboard_includes_another_shop(): void
    {
        // A revenue total that reaches across tenants is a data leak wearing a chart.
        $mine = $this->shop();
        $theirs = $this->shop();
        $this->sale($mine, 100000);
        $this->sale($theirs, 999999);
        $this->service($theirs, $this->customer($theirs));

        $body = $this->tap($mine, 'admin:stats');

        $this->assertStringContainsString('100,000', $body);
        $this->assertStringNotContainsString('999,999', $body, "the neighbour's revenue is not on this screen");
    }

    public function test_the_windows_are_windows_and_an_old_sale_is_only_in_the_total(): void
    {
        // Today / 7 days / 30 days / all. If they all read the same the screen says nothing about
        // whether the shop is growing, which is the only question it exists to answer.
        $tenant = $this->shop();
        $this->sale($tenant, 100000);                                            // today
        $this->sale($tenant, 200000)->update(['created_at' => now()->subDays(3)]);
        $this->sale($tenant, 400000)->update(['created_at' => now()->subDays(60)]);

        $body = $this->tap($tenant, 'admin:stats');

        $this->assertStringContainsString('700,000', $body, 'the all-time total has everything');
        $this->assertStringContainsString('300,000', $body, 'the 30-day window excludes the 60-day-old sale');
    }

    public function test_the_dashboard_survives_a_shop_that_has_sold_nothing(): void
    {
        // A brand-new shop opens this screen before anything else, and a division or a null here
        // would make the seller's first impression a crash.
        $body = $this->tap($this->shop(), 'admin:stats');

        $this->assertStringContainsString('آمار', $body);
        $this->assertStringNotContainsString('تحویل رایگان', $body, 'no free-delivery line when there are none');
    }

    // ── the breakdowns ──────────────────────────────────────────────────

    public function test_the_plan_breakdown_attributes_revenue_to_the_right_plan(): void
    {
        // What a seller reads before deciding what to stock more of.
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $popular = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'POPULAR',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 100000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $quiet = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'QUIET',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 100000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $this->sale($tenant, 300000, ['plan_id' => $popular->id]);
        $this->sale($tenant, 100000, ['plan_id' => $quiet->id]);

        $body = $this->tap($tenant, 'stats:plans');

        $this->assertStringContainsString('POPULAR', $body);
        $this->assertStringContainsString('300,000', $body);
        $this->assertStringContainsString('QUIET', $body);
    }

    public function test_the_payment_rail_breakdown_counts_confirmed_money_only(): void
    {
        // A pending card payment is a customer who has not paid yet. Counting it as rail revenue
        // makes card look like the shop's best rail precisely when it is failing.
        $tenant = $this->shop();
        $paid = $this->sale($tenant, 250000);
        $unpaid = $this->sale($tenant, 900000, ['status' => 'pending']);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $paid->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 250000, 'currency' => 'IRT',
        ]);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $unpaid->id, 'rail' => 'card',
            'status' => 'pending', 'amount' => 900000, 'currency' => 'IRT',
        ]);

        $body = $this->tap($tenant, 'stats:rails');

        $this->assertStringContainsString('250,000', $body);
        $this->assertStringNotContainsString('900,000', $body, 'an unpaid invoice is not revenue');
    }

    /**
     * The group breakdown used to run three queries per group after pulling every member id into
     * PHP; it now reads ShopAnalytics' grouped queries. The screen must print what it always did.
     */
    public function test_the_group_breakdown_prints_members_services_and_revenue_per_group(): void
    {
        $tenant = $this->shop();
        $vip = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'is_default' => true, 'sort_order' => 1]);
        UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'EMPTY', 'sort_order' => 2]);

        $a = $this->customer($tenant);
        $a->update(['group_id' => $vip->id]);
        $b = $this->customer($tenant);
        $b->update(['group_id' => $vip->id]);
        $this->sale($tenant, 300000, ['bot_user_id' => $a->id]);
        $this->service($tenant, $b);
        // Not a sale, so not group revenue.
        $this->sale($tenant, 999000, ['bot_user_id' => $b->id, 'type' => 'topup', 'meta' => ['wallet_topup' => true]]);

        $body = $this->tap($tenant, 'stats:groups');

        $this->assertStringContainsString('• VIP ⭐️: 2 کاربر · 1 سرویس فعال · 301,000 ت', $body);
        $this->assertStringNotContainsString('EMPTY', $body, 'a group with no members is left out');
        $this->assertStringContainsString('• بدون گروه: ', $body);
        $this->assertStringNotContainsString('999,000', $body);
    }

    public function test_the_trial_report_counts_people_who_tried_and_then_bought(): void
    {
        $tenant = $this->shop();
        $tried = $this->customer($tenant);
        $triedOnly = $this->customer($tenant);
        $this->sale($tenant, 0, ['bot_user_id' => $tried->id, 'meta' => ['trial' => true]]);
        $this->sale($tenant, 0, ['bot_user_id' => $triedOnly->id, 'meta' => ['trial' => true]]);
        $this->sale($tenant, 100000, ['bot_user_id' => $tried->id]);

        $body = $this->tap($tenant, 'stats:trial');

        $this->assertStringContainsString('👥 تست‌گرفته‌ها: 2 نفر', $body);
        $this->assertStringContainsString('✅ تبدیل به خرید: 1 نفر', $body);
        $this->assertStringContainsString('📈 نرخ تبدیل: 50٪', $body);
    }

    public function test_the_panel_breakdown_counts_live_and_total_services_per_server(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'GERMANY',
            'base_url' => 'http://de.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $c = $this->customer($tenant);
        $this->service($tenant, $c, ['panel_id' => $panel->id]);
        $this->service($tenant, $c, ['panel_id' => $panel->id, 'status' => 'expired']);

        $body = $this->tap($tenant, 'stats:panels');

        $this->assertStringContainsString('• GERMANY: 1 فعال / 2 کل', $body);
    }

    public function test_the_top_customers_list_is_ordered_by_what_they_actually_spent(): void
    {
        $tenant = $this->shop();
        $big = $this->customer($tenant);
        $small = $this->customer($tenant);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $big->id, 'type' => 'new',
            'status' => 'active', 'amount' => 900000, 'currency' => 'IRT', 'meta' => []]);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $small->id, 'type' => 'new',
            'status' => 'active', 'amount' => 10000, 'currency' => 'IRT', 'meta' => []]);

        // «کاربران برتر» is a menu of leaderboards; the spend one is topu:spend.
        $body = $this->tap($tenant, 'topu:spend');

        $this->assertStringContainsString('900,000', $body);
        $this->assertLessThan(
            mb_strpos($body, '10,000') ?: PHP_INT_MAX,
            mb_strpos($body, '900,000') ?: 0,
            'the biggest spender is listed first',
        );
    }

    public function test_the_expiring_report_looks_forward_not_back(): void
    {
        // The list a seller works through to chase renewals. An already-expired service belongs on a
        // different screen — chasing it as «about to expire» wastes the call.
        $tenant = $this->shop();
        $soon = $this->customer($tenant);
        $gone = $this->customer($tenant);
        $this->service($tenant, $soon, ['external_id' => 'SOON', 'expires_at' => now()->addDay()]);
        $this->service($tenant, $gone, ['external_id' => 'GONE', 'status' => 'expired', 'expires_at' => now()->subMonth()]);

        $body = $this->tap($tenant, 'stats:expiring');

        $this->assertStringContainsString('SOON', $body);
        $this->assertStringNotContainsString('GONE', $body);
    }

    public function test_a_reseller_sees_their_own_figures_and_not_the_owners(): void
    {
        // A reseller's bot has its own dashboard. It must never total the parent shop's sales.
        $owner = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sub-stats', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'substatsbot',
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);
        $this->sale($owner, 777777);
        $this->sale($sub, 120000);

        $body = $this->tap($sub, 'admin:stats');

        $this->assertStringContainsString('120,000', $body);
        $this->assertStringNotContainsString('777,777', $body);
    }

    public function test_a_reseller_is_not_offered_the_owner_level_breakdowns(): void
    {
        // Groups and reseller stats are the owner's view of their whole network; a sub-bot manages
        // neither, so offering the buttons would only produce empty screens.
        $owner = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sub-stats2', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '8:T', 'bot_username' => 'substats2bot',
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);

        $body = $this->tap($sub, 'admin:stats');

        $this->assertStringNotContainsString('stats:resellers', $body);
        $this->assertStringNotContainsString('stats:groups', $body);
    }

    public function test_a_stranger_sees_no_figures(): void
    {
        $tenant = $this->shop();
        $this->sale($tenant, 250000);

        $body = $this->tap($tenant, 'admin:stats', from: 4242);

        $this->assertStringNotContainsString('250,000', $body);
    }

    // ── the custom gateways ─────────────────────────────────────────────

    public function test_a_pay_url_that_telegram_would_reject_is_refused(): void
    {
        // This URL goes straight onto an inline button. Telegram rejects the WHOLE message for a
        // malformed one, so garbage here breaks the buy screen for every customer of the shop — not
        // just the admin's own next tap.
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgset:pay_url:{$gw}");
        $body = $this->type($tenant, 'pay.example.com');

        $this->assertStringContainsString('❌', $body);
        $this->assertSame("cgfield:pay_url:{$gw}", $this->admin()->meta['awaiting'], 'the step stays open');
        $this->assertSame('https://pay.example.com/go', $this->gateway($tenant)['pay_url'], 'the old value survives');
    }

    public function test_a_pay_url_is_validated_with_its_placeholders_substituted(): void
    {
        // `{amount}` and friends are replaced at checkout, and braces are not legal URL characters —
        // so the shape that must be validated is the one the customer is actually sent to.
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgset:pay_url:{$gw}");
        $this->type($tenant, 'https://pay.example.com/start?amount={amount}&order={order}');

        $this->assertSame(
            'https://pay.example.com/start?amount={amount}&order={order}',
            $this->gateway($tenant)['pay_url'],
        );
    }

    public function test_a_verify_url_pointing_inside_the_network_is_refused(): void
    {
        // verify_url is fetched BY THIS SERVER with the tenant's secret in the body. A shop admin is
        // not the server operator, so an internal address here turns the payment settings into an
        // SSRF primitive — the same reason panel URLs are validated.
        [$tenant, $gw] = $this->shopWithGateway();

        foreach (['http://localhost/verify', 'http://127.0.0.1/verify', 'http://169.254.169.254/latest/meta-data'] as $internal) {
            $this->tap($tenant, "cgset:verify_url:{$gw}");
            $this->type($tenant, $internal);

            $this->assertSame('', $this->gateway($tenant)['verify_url'], "{$internal} must be refused");
        }
    }

    /**
     * The SOCKS proxy is the same class of thing as verify_url and gets the same answer.
     *
     * It is a host THIS SERVER CONNECTS TO on a shop admin's say-so, so «socks5://127.0.0.1:1080»
     * would reach whatever else runs beside the bot, and a metadata address would reach cloud
     * credentials — through a proxy rather than as a destination, which changes nothing about who
     * makes the connection.
     */
    public function test_a_proxy_pointing_inside_the_network_is_refused(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        foreach (['socks5://127.0.0.1:1080', 'http://169.254.169.254:80', 'socks5://10.0.0.5:1080'] as $internal) {
            $this->tap($tenant, "cgset:proxy:{$gw}");
            $this->type($tenant, $internal);

            $this->assertSame('', $this->gateway($tenant)['proxy'], "{$internal} must be refused");
        }
    }

    public function test_a_proxy_needs_a_supported_scheme_and_a_port(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        foreach (['ftp://1.2.3.4:1080', 'socks5://1.2.3.4', '1.2.3.4:1080'] as $bad) {
            $this->tap($tenant, "cgset:proxy:{$gw}");
            $this->type($tenant, $bad);

            $this->assertSame('', $this->gateway($tenant)['proxy'], "{$bad} must be refused");
        }

        $this->tap($tenant, "cgset:proxy:{$gw}");
        $this->type($tenant, 'socks5://user:pass@8.8.8.8:1080');

        $this->assertSame('socks5://user:pass@8.8.8.8:1080', $this->gateway($tenant)['proxy']);
    }

    public function test_a_secret_is_stored_whole_and_shown_masked(): void
    {
        // The admin needs to recognise which key is set without the screen becoming a place to read
        // credentials off someone's shoulder.
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgset:secret:{$gw}");
        $this->type($tenant, 'sk_live_abcdefghijklmnop');

        $this->assertSame('sk_live_abcdefghijklmnop', $this->gateway($tenant)['secret'], 'stored intact');

        $body = $this->tap($tenant, "cg:{$gw}");
        $this->assertStringNotContainsString('sk_live_abcdefghij', $body, 'never rendered in full');
        $this->assertStringContainsString('mnop', $body, 'but the last characters identify it');
    }

    public function test_a_dash_clears_a_field(): void
    {
        // The only way to unset one, and it must not be validated as a URL on the way out.
        [$tenant, $gw] = $this->shopWithGateway(['verify_url' => 'https://old.example.com']);

        $this->tap($tenant, "cgset:verify_url:{$gw}");
        $this->type($tenant, '-');

        $this->assertSame('', $this->gateway($tenant)['verify_url']);
    }

    /** A name is the button label, so it is the one field «-» must NOT be able to empty. */
    public function test_a_name_cannot_be_cleared(): void
    {
        [$tenant, $gw] = $this->shopWithGateway(['name' => 'KEEP']);

        $this->tap($tenant, "cgset:name:{$gw}");
        $this->type($tenant, '-');

        $this->assertSame('KEEP', $this->gateway($tenant)['name']);
    }

    public function test_an_unknown_field_from_a_stale_button_writes_nothing(): void
    {
        [$tenant, $gw] = $this->shopWithGateway(['name' => 'KEEP']);
        $this->admin()->update(['meta' => ['awaiting' => "cgfield:enabled:{$gw}"]]);

        $this->type($tenant, 'true');

        $this->assertSame('KEEP', $this->gateway($tenant)['name']);
        $this->assertTrue($this->gateway($tenant)['enabled'], 'a non-field name never becomes one');
    }

    public function test_another_shops_gateway_is_untouched(): void
    {
        [$mine, $mineGw] = $this->shopWithGateway();
        [$theirs] = $this->shopWithGateway(['secret' => 'theirs']);

        $this->tap($mine, "cgset:secret:{$mineGw}");
        $this->type($mine, 'mine');

        $this->assertSame('theirs', $this->gateway($theirs)['secret']);
        $this->assertSame('mine', $this->gateway($mine)['secret']);
    }

    /**
     * An id from a stale button in ANOTHER shop's chat must not resolve.
     *
     * Gateway ids are small integers and restart at 1 per shop, so shop A's «cgset:secret:1» is a
     * perfectly well-formed reference to shop B's first gateway. Everything is looked up through
     * CustomGateways::find(), which reads only the tenant it was handed.
     */
    public function test_a_gateway_id_from_another_shop_does_not_resolve(): void
    {
        [$mine] = $this->shopWithGateway(['secret' => 'mine']);
        [$theirs, $theirGw] = $this->shopWithGateway(['secret' => 'theirs']);
        // Give the neighbour a second gateway so their ids run past what this shop has.
        CustomGateways::add($theirs, ['name' => 'Second', 'pay_url' => 'https://x.example.com/go']);

        $this->tap($mine, 'cgset:secret:2');
        $this->type($mine, 'stolen');

        $this->assertSame('theirs', $this->gateway($theirs)['secret']);
        $this->assertSame('mine', $this->gateway($mine)['secret']);
        $this->assertCount(1, CustomGateways::all($mine->fresh()), 'no gateway was conjured for the wrong shop');
        $this->assertSame($theirGw, CustomGateways::all($theirs->fresh())[0]['id']);
    }

    // ── the list: adding, ordering, deleting ────────────────────────────

    public function test_the_add_wizard_builds_a_gateway_in_three_steps(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cgadd');
        $this->type($tenant, 'پرداخت ریالی');
        $this->type($tenant, 'https://pay.example.com/go?amount={amount}');
        $this->type($tenant, 'sk_top_secret');

        $gateway = $this->gateway($tenant);
        $this->assertSame('پرداخت ریالی', $gateway['name']);
        $this->assertSame('https://pay.example.com/go?amount={amount}', $gateway['pay_url']);
        $this->assertSame('sk_top_secret', $gateway['secret']);
        $this->assertTrue($gateway['enabled']);
        $this->assertArrayNotHasKey('cg_wizard', $this->admin()->meta ?? [], 'the wizard cleans up after itself');
    }

    public function test_a_shop_can_hold_several_gateways_at_once(): void
    {
        // The whole point of the change: adding a second one used to overwrite the first.
        [$tenant] = $this->shopWithGateway(['name' => 'First']);

        $this->tap($tenant, 'cgadd');
        $this->type($tenant, 'Second');
        $this->type($tenant, 'https://second.example.com/go');
        $this->type($tenant, '-');

        $names = array_column(CustomGateways::all($tenant->fresh()), 'name');
        $this->assertSame(['First', 'Second'], $names);
    }

    public function test_the_order_of_the_gateways_can_be_changed(): void
    {
        [$tenant] = $this->shopWithGateway(['name' => 'First']);
        $second = CustomGateways::add($tenant, ['name' => 'Second', 'pay_url' => 'https://s.example.com/go']);

        $this->tap($tenant, "cgmove:{$second}:up");

        $this->assertSame(['Second', 'First'], array_column(CustomGateways::all($tenant->fresh()), 'name'));
    }

    public function test_a_colour_is_stored_and_an_invented_one_is_not(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgcolorset:success:{$gw}");
        $this->assertSame('success', $this->gateway($tenant)['color']);

        $this->tap($tenant, "cgcolorset:chartreuse:{$gw}");
        $this->assertSame('success', $this->gateway($tenant)['color'], 'an unknown style is refused, not stored');

        $this->tap($tenant, "cgcolorset:none:{$gw}");
        $this->assertSame('', $this->gateway($tenant)['color'], '«none» clears it');
    }

    public function test_deleting_one_gateway_leaves_the_others_alone(): void
    {
        [$tenant] = $this->shopWithGateway(['name' => 'First']);
        $second = CustomGateways::add($tenant, ['name' => 'Second', 'pay_url' => 'https://s.example.com/go']);
        $third = CustomGateways::add($tenant, ['name' => 'Third', 'pay_url' => 'https://t.example.com/go']);

        $this->tap($tenant, "cgdel:{$second}");

        $remaining = CustomGateways::all($tenant->fresh());
        $this->assertSame(['First', 'Third'], array_column($remaining, 'name'));
        // The survivor keeps its OWN id. A pending payment holds it, and renumbering would re-point
        // that payment at a different processor's secret.
        $this->assertSame($third, $remaining[1]['id']);
    }

    public function test_a_new_gateway_never_reuses_a_deleted_ones_id(): void
    {
        [$tenant] = $this->shopWithGateway(['name' => 'First']);
        $second = CustomGateways::add($tenant, ['name' => 'Second', 'pay_url' => 'https://s.example.com/go']);

        $this->tap($tenant, "cgdel:{$second}");
        $third = CustomGateways::add($tenant, ['name' => 'Third', 'pay_url' => 'https://t.example.com/go']);

        $this->assertNotSame($second, $third, 'a payment still holding the old id must not resolve to the new gateway');
    }

    public function test_disabling_a_gateway_keeps_its_settings(): void
    {
        [$tenant, $gw] = $this->shopWithGateway(['secret' => 'keepme']);

        $this->tap($tenant, "cgon:{$gw}");

        $this->assertFalse($this->gateway($tenant)['enabled']);
        $this->assertSame('keepme', $this->gateway($tenant)['secret'], 'switching off is not deleting');
        $this->assertSame([], CustomGateways::enabled($tenant->fresh()), 'and it is off the invoice');
    }

    // ── extra fields and headers ────────────────────────────────────────

    public function test_an_extra_field_is_added_by_key_then_value(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgxadd:{$gw}");
        $this->type($tenant, 'terminal_id');
        $this->type($tenant, '99887766');

        $this->assertSame(['terminal_id' => '99887766'], $this->gateway($tenant)['extra']);
    }

    /**
     * The four fields the system owns cannot be shadowed.
     *
     * A shop that could name an extra field `amount` could tell its own verify endpoint a different
     * figure from the one being verified — which is the whole basis on which a payment is confirmed.
     */
    public function test_a_reserved_name_is_refused_as_an_extra_field(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        foreach (['amount', 'secret', 'payment', 'order'] as $reserved) {
            $this->tap($tenant, "cgxadd:{$gw}");
            $body = $this->type($tenant, $reserved);

            $this->assertStringContainsString('❌', $body);
            $this->assertSame([], $this->gateway($tenant)['extra'], "[{$reserved}] must be refused");
        }
    }

    /** A header name is not a field name — «Authorization» is exactly what a seller needs here. */
    public function test_a_reserved_name_is_allowed_as_a_header(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cghadd:{$gw}");
        $this->type($tenant, 'Authorization');
        $this->type($tenant, 'Bearer xyz');

        $this->assertSame(['Authorization' => 'Bearer xyz'], $this->gateway($tenant)['headers']);
    }

    public function test_an_extra_field_can_be_deleted(): void
    {
        [$tenant, $gw] = $this->shopWithGateway(['extra' => ['a' => '1', 'b' => '2']]);

        $this->tap($tenant, "cgxdel:{$gw}:0");

        $this->assertSame(['b' => '2'], $this->gateway($tenant)['extra']);
    }

    public function test_a_field_name_the_api_could_not_use_is_refused(): void
    {
        [$tenant, $gw] = $this->shopWithGateway();

        $this->tap($tenant, "cgxadd:{$gw}");
        $body = $this->type($tenant, 'شناسه ترمینال');

        $this->assertStringContainsString('❌', $body);
        $this->assertSame([], $this->gateway($tenant)['extra']);
    }
}
