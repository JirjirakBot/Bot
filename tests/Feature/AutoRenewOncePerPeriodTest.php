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
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * One automatic charge per billing period, however long the renewal takes to land.
 *
 * The only thing stopping a second charge was `auto_renew_at` being under six hours old. The charge
 * happens up to a day before expiry (an hour after the pre-charge notice), so a renewal that had not
 * MOVED the expiry six hours later — the panel down and the job failed, a queue backed up, a
 * «فقط حجم» panel that never moves the date — left the service in the window, and the next run took
 * the price again. Up to four times before the expiry passed, each a paid order for the same period,
 * and each one an admin's «🔄 تلاش مجدد» away from renewing the service four times over.
 *
 * The period is the expiry the charge was for. A renewal that lands moves it and frees the next
 * period; a charge that was refunded frees this one again.
 */
class AutoRenewOncePerPeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        // The renewal is charged and dispatched, and never lands — the panel is down.
        Queue::fake();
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

    public function test_a_renewal_still_in_flight_six_hours_later_is_not_charged_again(): void
    {
        ['user' => $user, 'account' => $account] = $this->world(accountAttrs: ['expires_at' => now()->addHours(20)]);
        // The pre-charge notice for this expiry has gone out, so this run charges.
        $account->stampMeta(['auto_renew_notified_for' => $account->expires_at->toIso8601String()]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance, 'the first run charges');

        $this->travel(7)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count(), 'one renewal per period');
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance, 'the wallet is charged once');
    }

    public function test_a_renewal_that_failed_is_not_charged_again_for_the_same_period(): void
    {
        ['user' => $user, 'account' => $account] = $this->world(accountAttrs: ['expires_at' => now()->addHours(20)]);
        $account->stampMeta(['auto_renew_notified_for' => $account->expires_at->toIso8601String()]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        Order::where('type', 'renew')->update(['status' => 'failed']);   // money held, awaiting retry/refund

        $this->travel(7)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_refunded_charge_lets_the_period_be_renewed_again(): void
    {
        ['user' => $user, 'account' => $account] = $this->world(accountAttrs: ['expires_at' => now()->addHours(20)]);
        $account->stampMeta(['auto_renew_notified_for' => $account->expires_at->toIso8601String()]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $first = Order::where('type', 'renew')->firstOrFail();
        $first->update(['status' => 'refunded']);
        app(WalletService::class)->credit($user->fresh(), 100000, 'refund', 'refund');

        $this->travel(7)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(2, Order::where('type', 'renew')->count(), 'the refunded period is renewable again');
    }

    public function test_the_next_period_is_charged_once_the_renewal_moved_the_expiry(): void
    {
        ['user' => $user, 'account' => $account] = $this->world(accountAttrs: ['expires_at' => now()->addHours(5)]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        Order::where('type', 'renew')->update(['status' => 'active']);

        // The renewal landed: thirty more days. A month later it is due again.
        $account->fresh()->update(['expires_at' => now()->addDays(30)->addHours(5)]);
        $this->travel(30)->days();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(2, Order::where('type', 'renew')->count());
        $this->assertSame(300000, (int) $user->fresh()->wallet_balance);
    }
}
