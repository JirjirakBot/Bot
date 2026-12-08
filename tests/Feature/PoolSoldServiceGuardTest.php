<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * A pool-sold (manual) config is handed out from a pre-loaded pool and belongs to NO panel —
 * `accounts.panel_id` is null by construction. Every panel-side change (renew, add time, add
 * volume, add users) is therefore impossible on it.
 *
 * The bug these tests pin down: nothing stopped the customer from BUYING one of those changes.
 * The order was created, the wallet debited, and only then did provisioning reach
 * `PanelAdapterFactory::make(null)` and die with a TypeError — leaving a paid, failed order and
 * an ops alert whose text named nothing useful. On auto-renew it repeated every cycle.
 */
class PoolSoldServiceGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,user:BotUser,account:Account,plan:Plan} */
    private function pooledService(): array
    {
        $tenant = Tenant::create([
            'slug' => 'pool', 'name' => 'Pool', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['price_per_gb' => 5000, 'price_per_day' => 1000, 'price_per_user' => 3000],
        ]);
        // A real panel exists on the tenant; the pooled account simply isn't on it.
        Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'manual', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Pooled',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['manual'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://pooled']);

        // wallet_balance is guarded against mass assignment; fund it the way the app does.
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($user, 500000, 'topup', 'seed');
        $user->refresh();

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = app(ProvisioningService::class)->provision($order);

        $this->assertNull($account->panel_id, 'a pooled config must have no panel');

        return compact('tenant', 'user', 'account', 'plan');
    }

    public function test_renewing_a_pool_sold_service_fails_with_a_named_cause_not_a_type_error(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account, 'plan' => $plan] = $this->pooledService();

        $renew = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pool-sold config with no panel');
        app(ProvisioningService::class)->renew($renew);
    }

    public function test_extending_a_pool_sold_service_fails_with_a_named_cause(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->pooledService();

        $addTime = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'paid', 'amount' => 30000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_days' => 30],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pool-sold config with no panel');
        app(ProvisioningService::class)->addTime($addTime);
    }

    public function test_no_add_time_or_add_volume_order_is_created_for_a_pool_sold_service(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->pooledService();
        $before = Order::count();

        $addTime = new ReflectionMethod(ServiceTopUpScreen::class, 'daysOrder');
        $addGb = new ReflectionMethod(ServiceTopUpScreen::class, 'volumeOrder');

        $this->assertNull($addTime->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 30));
        $this->assertNull($addGb->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 10));

        // The real harm was taking money for something undeliverable — no order, no invoice, no debit.
        $this->assertSame($before, Order::count(), 'a pooled config must never produce a top-up order');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance);
    }

    public function test_auto_renew_skips_a_pool_sold_service_instead_of_debiting_every_cycle(): void
    {
        ['user' => $user, 'account' => $account] = $this->pooledService();
        $account->update([
            'expires_at' => now()->addHours(6),
            'status' => 'active',
            'meta' => array_merge($account->meta ?? [], ['auto_renew' => true]),
        ]);
        $renewOrders = Order::where('type', 'renew')->count();

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame($renewOrders, Order::where('type', 'renew')->count(), 'no renewal order');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance, 'wallet must not be debited');
    }

    public function test_panel_backed_service_is_still_renewable(): void
    {
        // Guard against the fix over-reaching: a normal panel-backed service must be unaffected.
        $tenant = Tenant::create(['slug' => 'ok', 'name' => 'Ok', 'type' => 'seller', 'currency' => 'IRT']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 99, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = app(ProvisioningService::class)->provision($order);
        $this->assertNotNull($account->panel_id);

        $r = (new ReflectionMethod(ServiceTopUpScreen::class, 'daysOrder'))
            ->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 30);
        $this->assertIsArray($r, 'a panel-backed service must still be extendable');

        $renew = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        $this->assertNotNull(app(ProvisioningService::class)->renew($renew));
    }
}
