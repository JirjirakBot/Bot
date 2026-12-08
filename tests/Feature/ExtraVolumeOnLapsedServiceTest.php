<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Extra volume is not sold on a service whose time is up.
 *
 * The volume screen asked whether the service had a cap, a panel and the add-on switched on — never
 * whether it was still running. On an expired service the panel refuses the connection on the DATE,
 * so the gigabytes bought are unusable, and the renewal the customer needs next restores the plan's
 * cap in every reset mode («حجم و زمان», the default): the volume they just paid for is wiped by the
 * renewal that was the only way to use it.
 */
class ExtraVolumeOnLapsedServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,user:BotUser,account:Account} */
    private function service(array $accountAttrs, array $planAttrs = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['price_per_day' => 1000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30d',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $bought->id, 'external_id' => 'acc-1', 'status' => 'active', 'data_limit_gb' => 50,
        ], $accountAttrs));

        return ['tenant' => $tenant, 'user' => $user, 'account' => $account];
    }

    private function volumeOrder(Tenant $tenant, Account $account, BotUser $user): ?array
    {
        return (new ReflectionMethod(ServiceTopUpScreen::class, 'volumeOrder'))
            ->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 10);
    }

    public function test_extra_volume_is_not_sold_on_an_expired_service(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->service([
            'status' => 'expired', 'expires_at' => now()->subHours(2),
        ]);
        $before = Order::count();

        $this->assertNull($this->volumeOrder($tenant, $account, $user), 'no invoice for volume it cannot use');
        $this->assertSame($before, Order::count());
    }

    public function test_extra_volume_is_still_sold_on_a_running_service(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->service([
            'status' => 'limited', 'expires_at' => now()->addDays(10),
        ]);

        $this->assertIsArray($this->volumeOrder($tenant, $account, $user));
    }
}
