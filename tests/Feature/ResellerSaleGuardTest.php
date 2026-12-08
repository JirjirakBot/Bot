<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The point-of-sale guard for a reseller's white-label sub-bot: a lapsed reseller, or one whose
 * prepaid credit cannot cover the plan's reseller-cost, must not be able to make a sale.
 *
 * It used to live only on the bot's payment screen. The mini-app's one-tap buy/renew charges the
 * wallet and calls markPaid() directly, so it skipped the guard entirely and billed the reseller's
 * credit straight past its floor — leaving chargeResellerCredit's after-the-fact suspend to catch
 * a debt that had already been run up.
 */
class ResellerSaleGuardTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{sub:Tenant,plan:Plan,location:Location,reseller:Reseller,buyer:BotUser} */
    private function shop(int $credit, string $status = 'active'): array
    {
        $parent = Tenant::create([
            'slug' => 'par', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'price_reseller' => 120000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'subbot',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => $status, 'tier' => 'advanced', 'credit' => $credit,
            'credit_ceiling' => 0, 'discount_percent' => 10,
        ]);

        // A customer of the reseller's shop, with plenty of wallet balance of their own.
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8100]);
        app(WalletService::class)->credit($buyer, 1000000, 'topup', 'seed');

        return ['sub' => $sub, 'plan' => $plan, 'location' => $location, 'reseller' => $reseller, 'buyer' => $buyer->fresh()];
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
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

    private function hit(Tenant $t, BotUser $u, string $path, array $body = [])
    {
        return $this->postJson("/app/{$t->slug}/api/{$path}", array_merge(['initData' => $this->initData($u)], $body));
    }

    public function test_the_mini_app_refuses_a_buy_that_would_push_the_reseller_past_its_floor(): void
    {
        // Credit 50 000 against a 120 000 reseller-cost, floor 0 → the shop cannot afford this sale.
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller, 'buyer' => $buyer] = $this->shop(50000);

        $res = $this->hit($sub, $buyer, 'buy', ['plan' => $plan->id, 'panel' => 0]);

        $res->assertStatus(403);
        $this->assertSame(50000, (int) $reseller->fresh()->credit, 'credit untouched');
        $this->assertSame(1000000, (int) $buyer->fresh()->wallet_balance, 'customer not charged');
        $this->assertSame(0, Order::count(), 'no order created');
    }

    public function test_the_mini_app_refuses_a_renew_for_a_lapsed_reseller(): void
    {
        ['sub' => $sub, 'plan' => $plan, 'location' => $location, 'buyer' => $buyer] = $this->shop(900000, 'suspended');

        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'panel_id' => $location->panel_id,
            'order_id' => $order->id, 'external_id' => 'svc1', 'status' => 'active',
            'expires_at' => now()->addDays(2),
        ]);

        $res = $this->hit($sub, $buyer, 'renew', ['id' => $account->id]);

        $res->assertStatus(403);
        $this->assertSame(1000000, (int) $buyer->fresh()->wallet_balance, 'customer not charged');
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_shop_with_enough_credit_still_sells(): void
    {
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller, 'buyer' => $buyer] = $this->shop(900000);

        $this->hit($sub, $buyer, 'buy', ['plan' => $plan->id, 'panel' => 0])->assertOk();

        $this->assertSame(1, Order::where('type', 'new')->count());
        $this->assertSame(780000, (int) $reseller->fresh()->credit, '900000 - 120000 reseller cost');
        $this->assertSame(800000, (int) $buyer->fresh()->wallet_balance, '1000000 - 200000 retail');
    }

    public function test_the_guard_exempts_what_the_charge_exempts(): void
    {
        // The guard and chargeResellerCredit must agree, or a free node change gets blocked on
        // credit that is never actually taken.
        ['sub' => $sub, 'plan' => $plan] = $this->shop(0);
        $orders = app(OrderService::class);

        $this->assertNotNull($orders->resellerSaleBlock($sub, $plan, 'new'), 'a sale is billable → blocked');
        $this->assertNull($orders->resellerSaleBlock($sub, $plan, 'migrate'), 'node change is free');
        $this->assertNull($orders->resellerSaleBlock($sub, $plan, 'topup'), 'add-volume/time is not a plan sale');
        $this->assertNull($orders->resellerSaleBlock($sub, $plan, 'new', isTrial: true), 'trials are free');
        $this->assertNull($orders->resellerSaleBlock($sub, null, 'new'), 'no plan → nothing to bill');
    }

    /**
     * A lapsed reseller loses the wholesale PRICE, not only the credit rail.
     *
     * `status` is a decision an operator makes and `expires_at` is a date passing on its own, and
     * nothing writes the second back into the first — so an N2 whose subscription ran out keeps
     * `status = 'active'` for ever. Every GATE asked both questions and correctly refused them; the
     * PRICER asked only about `status`, so the same person went on being quoted 120 000 instead of
     * 200 000 on the wallet, the card and every crypto rail, indefinitely, with nothing on the
     * invoice to explain why it was cheap. Both now go through Reseller::isTrading().
     */
    public function test_a_lapsed_reseller_is_quoted_the_retail_price(): void
    {
        ['plan' => $plan, 'reseller' => $reseller] = $this->shop(1000000);
        $owner = $reseller->botUser;

        // Trading: the reseller price on the plan.
        $this->assertSame(120000, app(PricingService::class)->planPrice($plan, null, $owner->activeReseller(), $owner));

        $reseller->forceFill(['expires_at' => now()->subDay()])->save();
        $owner->refresh()->load('reseller');

        $this->assertNull($owner->activeReseller(), 'a lapsed reseller must not read as active');
        $this->assertSame(200000, app(PricingService::class)->planPrice($plan, null, $owner->activeReseller(), $owner));

        // And the same for the amounts that have no plan behind them — top-ups and extras.
        $reseller->forceFill(['discount_percent' => 50])->save();
        $owner->refresh()->load('reseller');
        $this->assertSame(50000, app(PricingService::class)->forBuyer($owner, 50000));
    }

    public function test_a_plain_seller_bot_is_never_blocked(): void
    {
        $tenant = Tenant::create([
            'slug' => 'solo', 'name' => 'Solo', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'name' => 'P', 'duration_days' => 30, 'data_limit_gb' => 10,
            'protocols' => ['vless'], 'price_retail' => 50000, 'visibility' => 'public', 'is_active' => true,
            'category_id' => Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true])->id,
        ]);

        $this->assertNull(app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'new'));
    }
}
