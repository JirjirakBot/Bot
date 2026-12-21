<?php

namespace Tests\Feature;

use App\Console\Commands\AutoRenewCommand;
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
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Auto-renew asks the question the bot's «🔄 تمدید» asks about the SERVER.
 *
 * InvoiceScreen::renewable() refuses a service on a server the seller closed to renewals
 * («🔄 امکان تمدید» off — Panel::allowsRenew(): a per-user licence the upstream locked, where an
 * extend fails on the panel). The hourly auto-renew did not ask, so the customer the bot refused was
 * debited from their wallet anyway, told «🔁 سرویس شما خودکار تمدید شد», and left holding a renewal
 * that failed in the queue — a failed renewal is not refunded by itself.
 */
class AutoRenewLockedServerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,user:BotUser,panel:Panel,account:Account} */
    private function world(array $panelMeta = [], array $accountAttrs = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST_TOKEN', 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => $panelMeta,
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($user, 500000, 'topup', 'seed');

        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $bought->id, 'external_id' => 'acc-1', 'status' => 'active',
            // Inside the charge window and past the pre-charge notice: the next run charges.
            'expires_at' => now()->addHours(5), 'data_limit_gb' => 50,
            'meta' => ['auto_renew' => true],
        ], $accountAttrs));

        return ['tenant' => $tenant, 'user' => $user->fresh(), 'panel' => $panel, 'account' => $account];
    }

    public function test_auto_renew_does_not_charge_a_service_on_a_server_closed_to_renewals(): void
    {
        ['user' => $user, 'account' => $account] = $this->world(['no_renew' => true]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'no renewal order on a locked server');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance, 'the wallet must not be debited');
        // Told once, through the same «تمدید خودکار انجام نشد» a closed shop gets — not left to lapse silently.
        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew_blocked'] ?? false));
    }

    public function test_auto_renew_does_not_charge_a_service_on_a_switched_off_server(): void
    {
        ['user' => $user, 'panel' => $panel, 'account' => $account] = $this->world();
        $panel->update(['status' => 'disabled']);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'no renewal order on a switched-off server');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance, 'the wallet must not be debited');
        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew_blocked'] ?? false));
    }

    public function test_auto_renew_still_charges_on_a_server_that_renews(): void
    {
        // The guard must not over-reach: the same service on an open server renews as before.
        ['user' => $user] = $this->world();

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }
}
