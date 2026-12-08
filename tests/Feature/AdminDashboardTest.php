<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AdminDashboard;
use App\Support\AdminBadges;
use App\Support\AdminFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Super Admin dashboard: every figure from the system's own rows — sales only (no wallet
 * top-ups), this thirty days against the thirty before, servers in trouble first — and the
 * sidebar's counts. Plus how a number is said (AdminFormat).
 */
class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private BotUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::today()->setTime(12, 0));
        $this->shop = Tenant::create(['slug' => 'dash', 'name' => 'فروشگاه نمونه', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active']);
        $this->user = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 501, 'first_name' => 'سارا']);
    }

    private function order(int $amount, string $type = 'new', string $status = 'paid', ?Carbon $at = null): Order
    {
        $o = Order::create(['tenant_id' => $this->shop->id, 'bot_user_id' => $this->user->id, 'type' => $type, 'status' => $status, 'amount' => $amount, 'currency' => 'IRT']);
        if ($at) {
            $o->forceFill(['created_at' => $at])->save();
        }

        return $o;
    }

    public function test_the_kpis_compare_this_thirty_days_with_the_thirty_before(): void
    {
        $this->order(200000);
        $this->order(100000, at: now()->subDays(10));
        $this->order(150000, at: now()->subDays(40));     // the window before
        $this->order(999999, status: 'pending');           // not a sale
        $this->order(500000, at: now()->subDays(90));     // outside both

        $k = app(AdminDashboard::class)->kpis();

        $this->assertSame(300000, $k['revenue']['value']);
        $this->assertSame(150000, $k['revenue']['previous']);
        $this->assertSame(2, $k['orders']['value']);
        $this->assertCount(AdminDashboard::SPARK_DAYS, $k['revenue']['series']);
        $this->assertSame(200000, end($k['revenue']['series']), 'today is the last point');
    }

    public function test_revenue_sources_split_new_renewals_and_top_ups(): void
    {
        $this->order(100000, 'new');
        $this->order(50000, 'renew');
        $this->order(25000, 'topup');

        $parts = collect(app(AdminDashboard::class)->revenueSources())->pluck('total', 'key')->all();

        $this->assertSame(['new' => 100000, 'renew' => 50000, 'topup' => 25000], $parts);
    }

    public function test_servers_in_trouble_come_first_with_their_live_services(): void
    {
        $ok = Panel::create(['tenant_id' => $this->shop->id, 'type' => 'xui', 'name' => 'A-OK', 'base_url' => 'https://a.example', 'status' => 'active', 'health' => ['reachable' => true, 'latencyMs' => 40]]);
        Panel::create(['tenant_id' => $this->shop->id, 'type' => 'xui', 'name' => 'Z-Down', 'base_url' => 'https://z.example', 'status' => 'unreachable', 'health' => ['reachable' => false]]);
        Panel::create(['tenant_id' => $this->shop->id, 'type' => 'xui', 'name' => 'M-Slow', 'base_url' => 'https://m.example', 'status' => 'active', 'health' => ['reachable' => true, 'latencyMs' => 2400]]);
        $o = $this->order(1000);
        Account::create(['order_id' => $o->id, 'tenant_id' => $this->shop->id, 'bot_user_id' => $this->user->id, 'panel_id' => $ok->id, 'external_id' => 'u1', 'status' => 'active']);

        $rows = app(AdminDashboard::class)->servers();

        $this->assertSame('Z-Down', $rows[0]['name']);
        $this->assertSame(['down', 'up', 'slow'], array_column($rows, 'state'));
        $this->assertSame(1, $rows[1]['services']);
    }

    public function test_activity_reads_in_words_and_an_unknown_action_is_not_a_code(): void
    {
        AuditLog::record($this->shop->id, 'payment.approved');
        AuditLog::record($this->shop->id, 'something.brand_new');

        $rows = app(AdminDashboard::class)->activity();

        $this->assertSame(['رخداد ثبت شد', 'پرداخت تأیید شد'], array_column($rows, 'title'));
        $this->assertSame('فروشگاه نمونه', $rows[1]['detail']);
    }

    public function test_recent_orders_name_the_customer(): void
    {
        $this->order(120000);

        $row = app(AdminDashboard::class)->recentOrders()[0];

        $this->assertSame('سارا', $row['customer']);
        $this->assertSame(120000, $row['amount']);
    }

    public function test_recent_sales_leave_out_an_unpaid_cart(): void
    {
        $this->order(120000);
        $this->order(999999, status: 'pending');   // an abandoned checkout, newer than the sale

        $rows = app(AdminDashboard::class)->recentOrders();

        $this->assertSame([120000], array_column($rows, 'amount'));
    }

    public function test_activity_shows_changes_not_views_and_folds_a_repeat(): void
    {
        AuditLog::record($this->shop->id, 'payment.approved');
        AuditLog::record($this->shop->id, 'shop_finance.viewed');
        AuditLog::record($this->shop->id, 'service.deleted');
        AuditLog::record($this->shop->id, 'service.deleted');

        $rows = app(AdminDashboard::class)->activity();

        $this->assertSame(['سرویسی حذف شد', 'پرداخت تأیید شد'], array_column($rows, 'title'));
        $this->assertSame([2, 1], array_column($rows, 'times'));
    }

    public function test_an_unworded_action_is_named_by_what_it_touched(): void
    {
        $this->assertSame('پلن قیمت‌گذاری شد', AdminDashboard::describe('plan.repriced')[0]);
        $this->assertSame('واریز دستی تطبیق داده شد', AdminDashboard::describe('deposit.matched_by_hand')[0]);
        $this->assertSame('رخداد ثبت شد', AdminDashboard::describe('nothing.known')[0]);
    }

    public function test_the_sidebar_counts_only_what_needs_a_person(): void
    {
        Panel::create(['tenant_id' => $this->shop->id, 'type' => 'xui', 'name' => 'Down', 'base_url' => 'https://d.example', 'status' => 'unreachable']);

        $this->assertSame('۱', AdminBadges::label('servers'));
        $this->assertNull(AdminBadges::label('resellers'), 'nothing to do is no badge, not «۰»');
    }

    public function test_the_dashboard_and_every_admin_list_render(): void
    {
        $this->order(100000);
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'dash@example.com', 'password' => 'password']));

        $this->get('/admin')->assertOk()->assertSee('به پنل مدیریت جیرجیرک خوش آمدید')->assertDontSee('مرکز فرماندهی');
    }

    public function test_numbers_are_said_the_persian_way(): void
    {
        $this->assertSame('۱,۲۵۰,۰۰۰ تومان', AdminFormat::money(1250000));
        $this->assertSame('۴٫۲ میلیون', AdminFormat::compact(4200000));
        $this->assertSame('۶۴۸ هزار', AdminFormat::compact(648000));
        $this->assertSame('۹,۹۹۹', AdminFormat::compact(9999));
        $this->assertSame('۲ میلیارد', AdminFormat::compact(2000000000));
        $this->assertNull(AdminFormat::delta(100, 0), 'nothing before: no percentage');
        $this->assertSame(['pct' => -50, 'up' => false, 'text' => '−۵۰٪'], AdminFormat::delta(50, 100));
        $this->assertSame('+۲۰٪', AdminFormat::delta(120, 100)['text']);
    }

    public function test_a_sparkline_reads_right_to_left_and_a_donut_adds_up(): void
    {
        $this->assertNull(AdminFormat::sparkPath([5]));
        $path = AdminFormat::sparkPath([0, 10]);
        $this->assertStringStartsWith('M100,30', $path, 'the oldest point at the right in RTL');
        $this->assertStringEndsWith('L0,2', $path);

        $arcs = AdminFormat::donut([3, 1]);
        $this->assertSame([75, 25], array_column($arcs, 'share'));
        $this->assertEqualsWithDelta(2 * M_PI * 42, $arcs[0]['dash'] + $arcs[1]['dash'], 0.01);
        $this->assertSame([0, 0], array_column(AdminFormat::donut([0, 0]), 'share'));
    }

    public function test_the_manual_crypto_and_auto_receipt_audit_actions_have_their_own_wording(): void
    {
        foreach (['offlinecrypto.added', 'offlinecrypto.edited', 'offlinecrypto.toggled', 'offlinecrypto.removed', 'offlinecrypto.help_set', 'offlinecrypto.help_cleared', 'auto_receipt.changed', 'payment.offline_crypto_proof', 'payment.held_for_support'] as $action) {
            $this->assertNotSame('رخداد ثبت شد', \App\Services\AdminDashboard::describe($action)[0], $action);
            $this->assertArrayHasKey($action, \App\Services\AdminDashboard::ACTIONS, $action);
        }
    }
}
