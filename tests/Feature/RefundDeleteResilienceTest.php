<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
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
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «💸 بازپرداخت + حذف کامل سرویس» when the panel refuses the delete.
 *
 * The refund is recorded unconditionally, so the local teardown has to be unconditional too. It was
 * not: `$account->delete()` sat inside the same try as the panel call, after it, so a panel that
 * threw skipped it — and four of the six adapters DO throw when asked to remove an account the panel
 * no longer holds (3x-ui, Marzban, PasarGuard and the alireza fork all raise on a missing client;
 * verified against live panels). That is the ordinary case after an admin has tidied up by hand.
 *
 * The customer was then refunded AND left holding the service in «سرویس‌های من», while the seller was
 * told it had been deleted. Money out, service still on.
 */
class RefundDeleteResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        FakePanelAdapter::$failDelete = false;
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$failDelete = false;
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{0:Tenant,1:Order,2:Account} */
    private function paidService(): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'C']);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30GB',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1o1', 'status' => 'active',
            'data_limit_gb' => 30, 'expires_at' => now()->addDays(25),
        ]);

        return [$tenant, $order, $account];
    }

    private function tap(Tenant $tenant, string $data): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'Admin'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => 900, 'type' => 'private'],
                    'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'Admin'],
                ],
            ],
        ], Update::class));
    }

    public function test_the_service_row_is_removed_even_when_the_panel_delete_fails(): void
    {
        [$tenant, $order, $account] = $this->paidService();
        FakePanelAdapter::$failDelete = true;

        $this->tap($tenant, "refunddel:{$order->id}");

        $this->assertSame('refunded', $order->fresh()->status, 'The refund is recorded…');
        $this->assertNull(
            Account::find($account->id),
            '…so the service must be gone too. A refunded customer keeping a working service is money out with the service still on.'
        );
    }

    public function test_the_happy_path_still_removes_both(): void
    {
        [$tenant, $order, $account] = $this->paidService();

        $this->tap($tenant, "refunddel:{$order->id}");

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertNull(Account::find($account->id));
    }

    public function test_refund_without_delete_disables_the_service_even_if_the_panel_call_fails(): void
    {
        // The other half of the same shape: `$account->update(['status' => 'disabled'])` also sat
        // behind the panel call, so a panel error left the refunded service reading as active.
        [$tenant, $order, $account] = $this->paidService();
        FakePanelAdapter::$failSetEnabled = true;

        $this->tap($tenant, "refund:{$order->id}");

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame('disabled', $account->fresh()->status);

        FakePanelAdapter::$failSetEnabled = false;
    }
}
