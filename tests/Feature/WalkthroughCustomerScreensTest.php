<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — the customer's new screens («📝 یادداشت» on a service, «🧾 گزارش بازهٔ زمانی» in
 * «سوابق خرید») and the admin's copy of the report on a customer's page: every step, cancel, stale
 * buttons, double taps, and the worst text a customer can put on their own screen.
 */
class WalkthroughCustomerScreensTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7301;

    private const CUSTOMER = 7302;

    private const STRANGER = 7303;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', config('app.timezone')));
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create([
            'slug' => 'walkcust', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkcustbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali <b>&', 'username' => 'ali_x']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::STRANGER, 'first_name' => 'Sara']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(int $tid): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', $tid)->first();
    }

    private function service(): Account
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'DE <b>',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = $this->user(self::CUSTOMER);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'ali_<b>&_1', 'sub_token' => 'tok'.$order->id,
            'subscription_url' => 'https://sub.test/'.str_repeat('x', 200), 'configs' => [str_repeat('vless://id@host:443?security=reality&sni=a.b#', 4)],
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 0.5,
            'expires_at' => now()->addHours(10), 'ip_limit' => 2, 'meta' => ['name' => 'سرویس <i>من</i> &'],
        ]);
    }

    public function test_service_note_walkthrough(): void
    {
        $svc = $this->service();
        $customer = $this->user(self::CUSTOMER);

        $this->tap($this->tenant, "svcmore:{$svc->id}", self::CUSTOMER);
        $this->assertButton("svcnote:{$svc->id}");
        $this->assertNotContains("svcnotedelask:{$svc->id}", $this->callbacks(), 'nothing to delete yet');

        $this->tap($this->tenant, "svcnote:{$svc->id}", self::CUSTOMER);
        $this->assertArmed($customer, "svcnote:{$svc->id}");
        $this->tap($this->tenant, 'cancel', self::CUSTOMER);
        $this->assertNoWizard($customer);
        $this->assertButton("svcmore:{$svc->id}", 'cancel lands back on the service');

        // Empty / whitespace is asked again.
        $this->tap($this->tenant, "svcnote:{$svc->id}", self::CUSTOMER);
        foreach (['', "   \n\n  "] as $bad) {
            $this->say($this->tenant, $bad, self::CUSTOMER);
            $this->assertArmed($customer, "svcnote:{$svc->id}");
        }

        // The worst a customer can type: markup characters and long ZWJ emoji — the card must still
        // render (it is HTML) and stay under Telegram's limit.
        $worst = str_repeat('👨‍👩‍👧‍👦', 300).'<b>&</b> <a href="x">'.str_repeat('ی', 150);
        $this->say($this->tenant, $worst, self::CUSTOMER);
        $this->assertNoWizard($customer);
        $this->assertButton("svc:{$svc->id}");
        $this->tap($this->tenant, "svcmore:{$svc->id}", self::CUSTOMER);
        $this->assertButton("svcnotedelask:{$svc->id}");
        $this->tap($this->tenant, "svcnote:{$svc->id}", self::CUSTOMER); // edit shows the current one
        $this->tap($this->tenant, 'cancel', self::CUSTOMER);

        // A stranger's taps and a stranger typing into the step find nothing.
        $this->tap($this->tenant, "svcnote:{$svc->id}", self::STRANGER);
        $this->tap($this->tenant, "svcnotedelok:{$svc->id}", self::STRANGER);
        $this->assertNotNull($svc->fresh()->meta['note'] ?? null);

        // 🗑 asks, confirm deletes, a double tap and the stale 🗑 are harmless.
        $this->tap($this->tenant, "svcnotedelask:{$svc->id}", self::CUSTOMER);
        $this->assertButton("svcnotedelok:{$svc->id}");
        $this->assertButton("svcmore:{$svc->id}", 'a cancel goes back to «⚙️ مدیریت سرویس», where the note lives');
        $this->tap($this->tenant, "svcnotedelok:{$svc->id}", self::CUSTOMER);
        $this->assertArrayNotHasKey('note', $svc->fresh()->meta ?? []);
        $this->tap($this->tenant, "svcnotedelok:{$svc->id}", self::CUSTOMER);
        $this->tap($this->tenant, "svcnotedelask:{$svc->id}", self::CUSTOMER);
        $this->assertStringContainsString('یادداشتی ندارد', $this->alerts());

        // The services list with the note back on still renders.
        $this->tap($this->tenant, "svcnote:{$svc->id}", self::CUSTOMER);
        $this->say($this->tenant, str_repeat('یادداشت ', 60), self::CUSTOMER);
        $this->tap($this->tenant, 'menu:services', self::CUSTOMER);
    }

    private function orders(int $n): void
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => str_repeat('پلن <b>& طولانی ', 5),
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $customer = $this->user(self::CUSTOMER);
        for ($i = 0; $i < $n; $i++) {
            $o = Order::create([
                'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'type' => 'new',
                'status' => $i % 4 ? 'active' : 'pending', 'amount' => 999_999_999, 'currency' => 'IRT', 'meta' => [],
            ]);
            $o->forceFill(['created_at' => now()->subDays($i % 25)])->save();
        }
    }

    public function test_customer_purchase_report_walkthrough(): void
    {
        $this->orders(35);
        $customer = $this->user(self::CUSTOMER);

        $this->tap($this->tenant, 'menu:orders', self::CUSTOMER);
        $this->assertButton('ordrep');
        $this->tap($this->tenant, 'ordrep', self::CUSTOMER);
        foreach (['ordrepp:7d', 'ordrepp:30d', 'ordrepp:month', 'ordrepp:prev', 'ordrepc', 'menu:orders'] as $cb) {
            $this->assertButton($cb);
        }
        foreach (['7d', '30d', 'month', 'prev'] as $p) {
            $this->tap($this->tenant, "ordrepp:{$p}", self::CUSTOMER);
        }
        $this->tap($this->tenant, 'ordrepp:30d', self::CUSTOMER);
        $next = $this->assertButtonLike('/^ordrepv:\d{8}:\d{8}:1$/', 'a long range pages');
        $this->tap($this->tenant, $next, self::CUSTOMER);
        $this->tap($this->tenant, preg_replace('/:1$/', ':999', $next), self::CUSTOMER);
        $file = $this->assertButtonLike('/^ordrepd:/');
        $this->tap($this->tenant, $file, self::CUSTOMER);
        $this->assertSame('sendDocument', collect($this->calls)->firstWhere('method', 'sendDocument')['method'] ?? null);
        $this->tap($this->tenant, 'ordrepp:bogus', self::CUSTOMER);
        $this->tap($this->tenant, 'ordrepv:20261399:20260101:0', self::CUSTOMER);
        $this->assertStringContainsString('نامعتبر', $this->alerts());

        // The custom range: cancel from each step lands on the report menu.
        foreach ([1, 2] as $step) {
            $this->tap($this->tenant, 'ordrepc', self::CUSTOMER);
            if ($step === 2) {
                $this->say($this->tenant, '۱۴۰۵/۰۶/۰۱', self::CUSTOMER);
                $this->assertArmed($customer, 'ordrepto');
            }
            $this->tap($this->tenant, 'cancel', self::CUSTOMER);
            $this->assertNoWizard($customer);
            $this->assertButton('ordrepc', "cancel at step {$step} returns to the report menu");
        }

        $this->tap($this->tenant, 'ordrepc', self::CUSTOMER);
        foreach (['', '🙂', '<b>&', 'دیروز', '1405/13/01', '1405/12/31/1', '2026/02/30', '99999/01/01'] as $bad) {
            $this->say($this->tenant, $bad, self::CUSTOMER);
            $this->assertArmed($customer, 'ordrepfrom', "«{$bad}» accepted as a start day");
        }
        $this->say($this->tenant, '۱۴۰۵/۰۶/۰۱', self::CUSTOMER);
        $this->say($this->tenant, '1405/05/01', self::CUSTOMER); // before the start
        $this->assertArmed($customer, 'ordrepto', $this->everything());
        $this->say($this->tenant, '١٤٠٥/٠٧/٠٤', self::CUSTOMER); // Arabic digits
        $this->assertNoWizard($customer);
        $this->assertButtonLike('/^ordrepd:/');

        // «📅 تا امروز» from the finished wizard is stale: says so, no crash.
        $this->tap($this->tenant, 'ordrept', self::CUSTOMER);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());

        // …and pressed at the right time it ends the range today.
        $this->tap($this->tenant, 'ordrepc', self::CUSTOMER);
        $this->say($this->tenant, '1405/06/01', self::CUSTOMER);
        $this->tap($this->tenant, 'ordrept', self::CUSTOMER);
        $this->assertNoWizard($customer);
        $this->tap($this->tenant, 'ordrept', self::CUSTOMER); // double tap
    }

    public function test_admin_purchase_report_walkthrough_and_no_cross_customer_leak(): void
    {
        $this->orders(12);
        $customer = $this->user(self::CUSTOMER);
        $owner = $this->user(self::OWNER);

        $this->tap($this->tenant, "auser:{$customer->id}", self::OWNER);
        $this->assertButton("ausrep:{$customer->id}");
        $this->tap($this->tenant, "ausrep:{$customer->id}", self::OWNER);
        $this->assertButton("ausrepp:{$customer->id}:7d");
        $this->assertButton("auser:{$customer->id}");
        $this->tap($this->tenant, "ausrepp:{$customer->id}:30d", self::OWNER);
        $this->assertStringContainsString('Ali <b>&', $this->screenText());

        $this->tap($this->tenant, "ausrepc:{$customer->id}", self::OWNER);
        $this->assertArmed($owner, "ausrepfrom:{$customer->id}");
        $this->tap($this->tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton("ausrepc:{$customer->id}", 'cancel returns to this customer\'s report menu');

        $this->tap($this->tenant, "ausrepc:{$customer->id}", self::OWNER);
        $this->say($this->tenant, '1405/06/01', self::OWNER);
        $this->assertArmed($owner, "ausrepto:{$customer->id}");
        $this->tap($this->tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton("ausrepc:{$customer->id}");

        $this->tap($this->tenant, "ausrepc:{$customer->id}", self::OWNER);
        $this->say($this->tenant, '1405/06/01', self::OWNER);
        $this->tap($this->tenant, "ausrept:{$customer->id}", self::OWNER);
        $this->assertNoWizard($owner);
        $this->tap($this->tenant, $this->assertButtonLike('/^ausrepd:/'), self::OWNER);

        // A customer pressing the admin's buttons, and an unknown id.
        $this->tap($this->tenant, "ausrep:{$customer->id}", self::CUSTOMER);
        $this->tap($this->tenant, "ausrepd:{$customer->id}:20260901:20260930", self::CUSTOMER);
        $this->assertNull(collect($this->calls)->firstWhere('method', 'sendDocument'));
        $this->tap($this->tenant, 'ausrep:999999', self::OWNER);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());
    }
}
