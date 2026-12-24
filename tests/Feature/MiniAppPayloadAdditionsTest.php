<?php

namespace Tests\Feature;

use App\Http\Controllers\MiniAppController;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\MainMenuLayout;
use App\Support\PlanStock;
use App\Support\ServicePersonalNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Fields the rebuilt mini app reads that the original payloads did not carry: the customer's own
 * Telegram id and the import switch on `me`, where a service runs and its note on each service, a
 * sold-out plan kept on the catalogue as «ناموجود», and the default menu for «بازگشت به پیش‌فرض».
 */
class MiniAppPayloadAdditionsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:PAYLOAD_ADD';

    private Tenant $tenant;

    private BotUser $user;

    private Plan $plan;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create(['slug' => 'pa', 'name' => 'PA', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'pabot', 'branding' => ['admin_ids' => [999],
                'apps' => [['name' => 'V2rayNG', 'platform' => 'android', 'url' => 'https://example.test/app']]]]);
        $panel = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $this->location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'آلمان', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '50GB', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true]);
        $this->plan->locations()->sync([$this->location->id => ['price_delta' => 0]]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
    }

    private function initData(int $id = 4242): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AA', 'user' => json_encode(['id' => $id, 'first_name' => 'T'])];
        ksort($params);
        $check = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));
        $params['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = 4242)
    {
        return $this->postJson("/app/pa/api/{$path}", ['initData' => $this->initData($as)] + $body);
    }

    public function test_me_carries_the_customers_own_id_the_import_switch_and_each_apps_platform(): void
    {
        $me = $this->api('me')->assertOk()->json();
        $this->assertSame('4242', $me['uid']);
        $this->assertTrue($me['importOn']);
        $this->assertSame('android', $me['apps'][0]['platform']);
        $this->assertNotSame('', $me['apps'][0]['platformLabel']);

        $this->tenant->update(['switches' => ['import_config' => false]]);
        $this->assertFalse($this->api('me')->json('importOn'));

        // The account page's optional rows: nothing on in a bare shop, so none is drawn.
        $features = $this->api('me')->json('features');
        $this->assertSame(['lottery', 'raffle', 'reseller', 'transfer'], array_keys($features));
        // Wallet transfers start OFF like the rest: the owner turns them on where they are wanted.
        $this->assertFalse($features['transfer']);
        $this->assertFalse($features['lottery']);
    }

    public function test_a_service_says_where_it_runs_and_carries_its_note(): void
    {
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => ['location_id' => $this->location->id]]);
        $account = Account::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'panel_id' => $this->location->panel_id, 'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(10), 'last_sync_at' => now()]);
        ServicePersonalNote::write($account, 'گوشی مادر');

        $service = $this->api('me')->json('services.0');
        $this->assertSame('آلمان', $service['server']);
        $this->assertSame('گوشی مادر', $service['note']);
        $this->assertNotNull($service['syncedAt']);
    }

    public function test_a_sold_out_plan_is_listed_flagged_only_where_the_shop_lists_them_and_is_never_sold(): void
    {
        $this->plan->update(['is_manual' => false, 'stock' => 0]);
        $this->assertTrue(PlanStock::soldOut($this->plan->fresh()), 'the fixture must reach the sold-out state');

        // «نمایش ناموجودها» off: dropped, as the bot drops it.
        $this->tenant->update(['switches' => [PlanStock::SOLDOUT_SWITCH => false]]);
        $this->assertSame([], $this->api('catalog')->assertOk()->json('panels'));

        // On: listed as «ناموجود», for «خبرم کن».
        $this->tenant->update(['switches' => [PlanStock::SOLDOUT_SWITCH => true]]);
        $plans = collect($this->api('catalog')->assertOk()->json('panels.0.categories.0.plans'));
        $this->assertTrue($plans->firstWhere('id', $this->plan->id)['soldOut']);

        $this->api('checkoutOpen', ['plan' => $this->plan->id, 'panel' => $this->location->panel_id])->assertStatus(422);
    }

    public function test_the_menu_editor_gets_the_default_layout_and_the_row_width(): void
    {
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 999]);
        $menu = $this->api('menu', [], as: 999)->assertOk()->json();
        $this->assertSame(MainMenuLayout::PER_ROW, $menu['perRow']);
        $this->assertSame(MainMenuLayout::normalize(MainMenuLayout::defaults())['rows'], $menu['defaults']['rows']);
        foreach ($menu['defaults']['rows'] as $row) {
            $this->assertLessThanOrEqual(2, count($row));
        }
    }

    public function test_a_reaction_outside_the_pickers_five_is_refused(): void
    {
        $this->assertSame(['👍', '🙏', '💚', '🎉', '😕'], (new \ReflectionClassConstant(MiniAppController::class, 'REACTIONS'))->getValue());
    }

    public function test_me_shows_the_support_id_only_while_the_shop_offers_it(): void
    {
        $this->tenant->update(['branding' => ['support' => '@shop_support'] + $this->tenant->branding]);
        $this->assertNull($this->api('me')->json('support'), 'the direct-support switch ships off');

        $this->tenant->update(['switches' => ['support_direct' => true]]);
        $this->assertSame('@shop_support', $this->api('me')->json('support'));
    }

    public function test_me_reports_the_customers_own_receipt_under_review(): void
    {
        $this->assertNull($this->api('me')->json('pendingReceipt'));
        $stranger = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5555]);
        $receipt = function (BotUser $who, int $amount): void {
            $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $who->id, 'type' => 'topup', 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT']);
            Payment::create(['tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => $amount, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'receipts/x.jpg']);
        };
        $receipt($stranger, 90000);
        $this->assertNull($this->api('me')->json('pendingReceipt'), "another customer's receipt is not shown");

        $receipt($this->user, 70000);
        $this->assertSame(['amount' => 70000], $this->api('me')->json('pendingReceipt'));
    }

    public function test_me_counts_active_services_beyond_the_first_page(): void
    {
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);
        $make = fn (int $i, array $with = []) => Account::create($with + ['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'panel_id' => $this->location->panel_id, 'external_id' => "svc{$i}", 'status' => 'active', 'expires_at' => now()->addDays(9)]);
        foreach (range(1, 23) as $i) {
            $make($i);
        }
        $make(24, ['status' => 'expired']);
        $make(25, ['expires_at' => now()->subDay()]);

        $me = $this->api('me')->assertOk()->json();
        $this->assertSame(25, $me['servicesTotal']);
        $this->assertSame(23, $me['servicesActive']);
    }
}
