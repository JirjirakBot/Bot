<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\XuiLikeAdapter;
use Tests\TestCase;

/**
 * «کانفیگ منقضی شده بود و توی پنل هم غیرفعال شده بود … تمدید کرد، زمان و حجم اضافه شد اما استاتوس
 * کلاینت فعال نشده بود.»
 *
 * x-ui switches a client OFF when it expires or runs out of volume, and every write the bot makes
 * echoes the client's `enable` through untouched. So a renewal, a volume or time top-up, a grace
 * window or an operator's adjustment all gave the service a new period and left it switched off —
 * while the bot said «active». The adapter below behaves exactly that way; the stock fake reports
 * every account as active and could never have shown it.
 */
class NewPeriodReEnablesPanelClientTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Panel $panel;

    private Plan $plan;

    private BotUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        XuiLikeAdapter::$enabled = [];
        XuiLikeAdapter::$calls = [];
        XuiLikeAdapter::$failEnable = false;
        XuiLikeAdapter::$floor = null;
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new XuiLikeAdapter($panel);
            }
        });

        $this->tenant = Tenant::create([
            'slug' => 'reen', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:REEN', 'bot_username' => 'reenbot',
            'branding' => ['admin_ids' => [999], 'grace_days' => 2],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
    }

    // ── renewal ─────────────────────────────────────────────────────────

    public function test_renewing_a_service_the_panel_switched_off_switches_it_back_on(): void
    {
        $account = $this->expiredAndSwitchedOff();

        $renewed = $this->provisioning()->renew($this->order('renew', $account));

        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id], 'the client is on at the panel');
        $this->assertSame('active', $renewed->fresh()->status);
    }

    public function test_it_is_switched_on_after_the_new_period_is_written_not_before(): void
    {
        // On first, the panel's own depletion pass switches it straight back off: it is still past
        // its old expiry and over its old ceiling.
        $account = $this->expiredAndSwitchedOff();

        $this->provisioning()->renew($this->order('renew', $account));

        $this->assertSame('setEnabled', end(XuiLikeAdapter::$calls), 'the switch is the last write');
        $this->assertContains('extend', XuiLikeAdapter::$calls);
        $this->assertContains('resetTraffic', XuiLikeAdapter::$calls);
    }

    public function test_a_service_the_panel_still_has_on_is_not_written_again(): void
    {
        $account = $this->account(['expires_at' => now()->addDays(3)]);
        XuiLikeAdapter::$enabled[$account->external_id] = true;

        $this->provisioning()->renew($this->order('renew', $account));

        $this->assertNotContains('setEnabled', XuiLikeAdapter::$calls);
    }

    public function test_a_metered_service_suspended_for_its_wallet_is_left_to_the_wallet(): void
    {
        $account = $this->expiredAndSwitchedOff();
        $account->forceFill(['metered_suspended' => true])->save();

        $this->provisioning()->renew($this->order('renew', $account));

        $this->assertNotContains('setEnabled', XuiLikeAdapter::$calls);
    }

    public function test_a_panel_that_refuses_the_switch_fails_the_renewal_instead_of_claiming_it(): void
    {
        // The job retries a failed renewal and every write before the switch is idempotent; what
        // must not happen is «active» stamped on a service the panel is still refusing.
        $account = $this->expiredAndSwitchedOff();
        XuiLikeAdapter::$failEnable = true;

        try {
            $this->provisioning()->renew($this->order('renew', $account));
            $this->fail('the renewal should have failed');
        } catch (RuntimeException) {
        }

        $this->assertSame('expired', $account->fresh()->status);
    }

    // ── the other ways a service gets a new period ───────────────────────

    public function test_buying_extra_volume_switches_an_exhausted_service_back_on(): void
    {
        $account = $this->account(['expires_at' => now()->addDays(10), 'status' => 'limited']);
        XuiLikeAdapter::$enabled[$account->external_id] = false;

        $this->provisioning()->addTraffic($this->order('new', $account, ['add_gb' => 20]));

        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id]);
    }

    public function test_buying_extra_days_switches_an_expired_service_back_on(): void
    {
        $account = $this->expiredAndSwitchedOff();

        $this->provisioning()->addTime($this->order('new', $account, ['add_days' => 10]));

        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id]);
    }

    public function test_a_grace_window_really_keeps_the_connection_open(): void
    {
        // Its notice says «ارتباط‌تان قطع نشود» — on x-ui the connection had already been cut.
        $account = $this->expiredAndSwitchedOff(['expires_at' => now()->subHours(3)]);

        $this->artisan('bot:apply-grace')->assertExitCode(0);

        $this->assertTrue((bool) ($account->fresh()->meta['grace_granted'] ?? false));
        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id]);
    }

    public function test_an_operator_adding_days_to_an_expired_service_switches_it_on(): void
    {
        $account = $this->expiredAndSwitchedOff();

        $this->provisioning()->adjustDays($account, 30);

        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id]);
    }

    public function test_an_operator_pulling_days_back_does_not_wake_anything(): void
    {
        $account = $this->expiredAndSwitchedOff(['expires_at' => now()->addDay()]);

        $this->provisioning()->adjustDays($account, -5);

        $this->assertNotContains('setEnabled', XuiLikeAdapter::$calls);
    }

    /** Remnawave refuses a past date and is given the next minute, which is not a new period either. */
    public function test_a_panel_that_rounds_an_ended_date_forward_does_not_wake_the_service(): void
    {
        $account = $this->expiredAndSwitchedOff(['expires_at' => now()->addDay()]);
        XuiLikeAdapter::$floor = 60;

        $this->provisioning()->adjustDays($account, -5);

        $this->assertNotContains('setEnabled', XuiLikeAdapter::$calls);
        $this->assertSame('expired', $account->fresh()->status);
    }

    public function test_an_operator_giving_volume_wakes_it_only_if_it_leaves_something_to_use(): void
    {
        // 90 GB used of 100. Raising to 150 leaves room; lowering to 50 is still over the line, and
        // the panel would switch it off again on its next pass.
        $account = $this->account(['expires_at' => now()->addDays(10), 'used_traffic_bytes' => 90 * 1073741824]);
        XuiLikeAdapter::$enabled[$account->external_id] = false;

        $this->provisioning()->adjustVolume($account, -50);
        $this->assertNotContains('setEnabled', XuiLikeAdapter::$calls);

        $this->provisioning()->adjustVolume($account->fresh(), 100);
        $this->assertTrue(XuiLikeAdapter::$enabled[$account->external_id]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function provisioning(): ProvisioningService
    {
        return app(ProvisioningService::class);
    }

    private function account(array $attrs = []): Account
    {
        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 90000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => $this->panel->id,
            'order_id' => $sold->id, 'external_id' => 'acc-'.uniqid(), 'data_limit_gb' => 100.0,
            'used_traffic_bytes' => 100 * 1073741824, 'status' => 'active', 'expires_at' => now()->addDays(4),
        ], $attrs));
    }

    /** What x-ui leaves behind: past its date, and `enable = false` on the panel. */
    private function expiredAndSwitchedOff(array $attrs = []): Account
    {
        $account = $this->account(array_merge(['status' => 'expired', 'expires_at' => now()->subDays(3)], $attrs));
        XuiLikeAdapter::$enabled[$account->external_id] = false;

        return $account;
    }

    private function order(string $type, Account $account, array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => $type, 'status' => 'paid', 'amount' => 90000,
            'meta' => array_merge(['account_id' => $account->id], $meta),
        ]);
    }
}
