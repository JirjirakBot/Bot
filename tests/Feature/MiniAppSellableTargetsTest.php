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
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app has to sell from the same set of servers the bot does.
 *
 * It did not. Two gaps, on one shop, at the same moment:
 *
 *   · Its catalogue never asked `shopVisible()`, so a panel whose «🏪 نمایش در فروشگاه» the seller
 *     had switched off was hidden in the bot and still selling in the mini app. The seller has no
 *     way to discover that from either screen.
 *   · Its `buy` validated the PLAN against audience, the hidden-panel list and the shop switch, and
 *     then chose the LOCATION with a looser query — `sale_enabled` plus an active panel of the
 *     source tenant. A plan that qualified through one allowed location could therefore be built on
 *     a different, disallowed one, because the location was picked by `sort_order` across all of the
 *     plan's locations and a reseller-only or shop-hidden server sitting earlier in that order won.
 */
class MiniAppSellableTargetsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [999]],
        ]);
    }

    private function panel(Tenant $t, string $name, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Tenant $t, Panel $p, string $ref, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $t->id, 'panel_id' => $p->id, 'name' => $p->name.'-'.$ref,
            'external_ref' => $ref, 'protocol' => 'vless', 'sale_enabled' => true,
            'sync_status' => 'synced',
        ], $attrs));
    }

    private function plan(Tenant $t, array $locations): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $t->id, 'name' => 'c'],
            ['is_visible' => true, 'sort_order' => 0],
        );
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($locations)->mapWithKeys(
            fn (Location $l) => [$l->id => ['price_delta' => 0]],
        )->all());

        return $plan;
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

    #[DataProvider('closedPanels')]
    public function test_a_server_the_shop_closed_is_absent_from_the_mini_app_catalogue(array $attrs): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        $open = $this->panel($tenant, 'OPEN');
        $closed = $this->panel($tenant, 'CLOSED', $attrs);
        $this->plan($tenant, [
            $this->node($tenant, $open, '1'),
            $this->node($tenant, $closed, '2'),
        ]);

        $names = collect($this->hit($tenant, $user, 'catalog')->assertOk()->json('panels'))
            ->pluck('name')->all();

        $this->assertContains('OPEN', $names);
        $this->assertNotContains('CLOSED', $names);
    }

    /** @return array<string, array{0: array<string,mixed>}> */
    public static function closedPanels(): array
    {
        return [
            'hidden from the shop' => [['meta' => ['shop_hidden' => true]]],
            'disabled' => [['status' => 'disabled']],
            'reseller-only' => [['audience' => 'reseller']],
        ];
    }

    public function test_the_buy_endpoint_never_lands_on_a_server_the_catalogue_hides(): void
    {
        // The hidden panel sorts FIRST, which is what made this reachable: the plan qualified
        // through the allowed location and the location was then chosen across all of them.
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4243]);
        app(WalletService::class)->credit($user, 500000, 'topup');

        $hidden = $this->panel($tenant, 'HIDDEN', ['meta' => ['shop_hidden' => true]]);
        $open = $this->panel($tenant, 'OPEN');
        $plan = $this->plan($tenant, [
            $this->node($tenant, $hidden, '1', ['sort_order' => 0]),
            $this->node($tenant, $open, '2', ['sort_order' => 10]),
        ]);

        $this->hit($tenant, $user->fresh(), 'buy', ['plan' => $plan->id])->assertOk();

        $order = Order::firstOrFail();
        $chosen = Location::findOrFail($order->meta['location_id']);
        $this->assertSame($open->id, (int) $chosen->panel_id);
    }

    public function test_a_plan_whose_only_server_is_closed_cannot_be_bought_at_all(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4244]);
        app(WalletService::class)->credit($user, 500000, 'topup');

        $hidden = $this->panel($tenant, 'HIDDEN', ['meta' => ['shop_hidden' => true]]);
        $plan = $this->plan($tenant, [$this->node($tenant, $hidden, '1')]);

        $this->hit($tenant, $user->fresh(), 'buy', ['plan' => $plan->id])->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_a_second_renew_tap_is_rejected_while_the_lock_is_held(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4245]);
        app(WalletService::class)->credit($user, 500000, 'topup');

        $panel = $this->panel($tenant, 'OPEN');
        $loc = $this->node($tenant, $panel, '1');
        $plan = $this->plan($tenant, [$loc]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $loc->id],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'acc-renew', 'status' => 'active',
            'expires_at' => now()->addDays(10),
        ]);

        $this->hit($tenant, $user->fresh(), 'renew', ['id' => $account->id])->assertOk();
        $this->hit($tenant, $user->fresh(), 'renew', ['id' => $account->id])->assertStatus(429);
    }

    /**
     * A mini-app renewal reaches the panel on the server the service is already on.
     *
     * The location was read before the lock and then used INSIDE the transaction closure, which did
     * not import it — so every renewal through the web app died on «Undefined variable $location»
     * and answered 500 with the wallet untouched. The double-tap test above caught it only by
     * accident, from its first tap; a renewal deserves its own guard, and asserting the meta rather
     * than the status code is what keeps a future «fix» from silently dropping the location and
     * reprovisioning the customer onto whatever node the selector happens to pick.
     */
    public function test_a_renewal_keeps_the_server_the_service_is_already_on(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4246]);
        app(WalletService::class)->credit($user, 500000, 'topup');

        $panel = $this->panel($tenant, 'OPEN');
        // Two nodes on the plan, and the service lives on the SECOND: picking by sort_order would
        // land on the first, so the assertion below can only pass by carrying the account's own.
        $first = $this->node($tenant, $panel, '1');
        $mine = $this->node($tenant, $panel, '2');
        $plan = $this->plan($tenant, [$first, $mine]);
        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $mine->id],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $bought->id, 'external_id' => 'acc-loc', 'status' => 'active',
            'expires_at' => now()->addDays(3),
        ]);

        $this->hit($tenant, $user->fresh(), 'renew', ['id' => $account->id])->assertOk();

        $renewal = Order::where('type', 'renew')->firstOrFail();
        $this->assertSame($mine->id, (int) $renewal->meta['location_id']);
        $this->assertSame('miniapp', $renewal->meta['via']);
    }
}
