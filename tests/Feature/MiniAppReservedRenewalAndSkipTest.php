<?php

namespace Tests\Feature;

use App\Bot\Screens\BuyScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\NextPlanRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/** The mini app shows a reserved renewal and mirrors the bot's single-server skip switch. */
class MiniAppReservedRenewalAndSkipTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:RESERVED_UI';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'ru', 'name' => 'RG', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'rubot', 'branding' => ['admin_ids' => [999]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($this->user, 100000, 'topup', 'seed');

        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(20),
        ]);
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => 4242, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $name): TestResponse
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$name}", ['initData' => $this->initData(), 'id' => $this->account->id]);
    }

    public function test_the_service_payload_carries_the_reservation(): void
    {
        $this->account->forceFill(['meta' => ['next_plan' => [
            'plan_name' => 'Gold', 'seconds' => 30 * 86400, 'gb' => 50, 'order_id' => 1,
        ]]])->save();

        $svc = $this->api('me')->assertOk()->json('services.0');
        $this->assertSame('Gold', $svc['nextPlan']['name']);
        $this->assertStringContainsString('روز', $svc['nextPlan']['text']);
        $this->assertSame(NextPlanRenewal::REFUSAL, $svc['nextPlan']['note']);

        $this->api('renew')->assertStatus(422)->assertJson(['error' => NextPlanRenewal::REFUSAL]);
    }

    public function test_no_reservation_means_a_null_field(): void
    {
        $this->assertNull($this->api('me')->assertOk()->json('services.0.nextPlan'));
    }

    public function test_the_page_renders_the_reservation_and_explains_the_refusal(): void
    {
        // The pass on Home and the service page both draw the reservation (rebuilt app).
        $app = file_get_contents(resource_path('js/miniapp-v2/flow-home.js')).file_get_contents(resource_path('js/miniapp-v2/flow-services.js'));
        $this->assertStringContainsString('nextPlan', $app);
        $this->assertStringContainsString('تمدید رزرو شده', $app);
        $this->get("/app/{$this->tenant->slug}")->assertOk();
    }

    public function test_the_skip_switch_is_exposed_on_the_page_and_the_catalog(): void
    {
        $this->assertStringContainsString('"autoSkip":true', $this->get("/app/{$this->tenant->slug}")->getContent());
        $this->api('catalog')->assertOk()->assertJson(['autoSkip' => true]);

        $this->tenant->update(['switches' => [BuyScreen::AUTO_SKIP_SWITCH => false]]);
        $this->assertStringContainsString('"autoSkip":false', $this->get("/app/{$this->tenant->slug}")->getContent());
        $this->api('catalog')->assertOk()->assertJson(['autoSkip' => false]);
    }

    public function test_the_page_has_the_skip_hook_and_back_never_lands_on_the_skipped_step(): void
    {
        // The rebuilt buy page is ONE page (location · duration · plan): a choice with a single option
        // is simply not drawn when the switch is on, so there is no skipped step for «بازگشت» to land on.
        $buy = file_get_contents(resource_path('js/miniapp-v2/flow-buy.js'));
        $this->assertStringContainsString('const auto = cat.autoSkip != null ? !!cat.autoSkip : JK.cfg.autoSkip !== false;', $buy);
        $this->assertStringContainsString('showLoc = !(auto && panels.length === 1)', $buy);
        $this->assertStringContainsString('showDur = !(auto && durs.length === 1)', $buy);
        $this->assertStringNotContainsString('serverBack', $buy);
        $this->get("/app/{$this->tenant->slug}")->assertOk();
    }
}
