<?php

namespace Tests\Feature;

use App\Console\Commands\CleanupTrialsCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * A free test the customer RENEWED is a paid service, and the trial sweep must leave it alone.
 *
 * Nothing stops «🔄 تمدید» on a test: it has no plan, so InvoiceScreen asks which of the shop's plans
 * to renew it on, the customer pays, and renew() gives it the plan's period. The account still carried
 * `meta.trial` (and its order `meta.trial`), so bot:cleanup-trials treated it as a burnt test the
 * moment it was `limited` or past its date — and deleted it from the panel and the bot fifteen minutes
 * after the paid volume ran out, with time still left on it and no chance to buy more volume or renew.
 */
class RenewedTrialSurvivesCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{account:Account,plan:Plan} */
    private function trial(string $flag = 'trial'): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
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
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30d',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        $test = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
            'meta' => [$flag => true, 'location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $test->id, 'external_id' => 'test-1', 'status' => 'active',
            'expires_at' => now()->addHours(3), 'data_limit_gb' => 1,
            'meta' => [$flag => true],
        ]);

        return ['account' => $account, 'plan' => $plan];
    }

    private function renew(Account $account, Plan $plan): void
    {
        $renewal = Order::create([
            'tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        app(ProvisioningService::class)->renew($renewal);
        // Fulfilled, as ProvisionAccountJob leaves it — a `paid` order would still count as money in
        // flight (MoneyInFlight) and hold the account back from every sweep for its own reasons.
        $renewal->update(['status' => 'active']);
    }

    public function test_a_renewed_trial_whose_paid_volume_ran_out_is_not_deleted_as_a_burnt_test(): void
    {
        ['account' => $account, 'plan' => $plan] = $this->trial();
        $this->renew($account, $plan);

        // The paid volume runs out with most of the month still to go.
        $account->fresh()->update(['status' => 'limited']);

        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNotNull(Account::find($account->id), 'a paid renewal must survive the trial sweep');
    }

    public function test_a_renewed_emergency_config_is_not_deleted_either(): void
    {
        ['account' => $account, 'plan' => $plan] = $this->trial('emergency');
        $this->renew($account, $plan);
        $account->fresh()->update(['status' => 'limited']);

        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNotNull(Account::find($account->id));
    }

    public function test_a_burnt_trial_that_was_never_renewed_is_still_cleaned_up(): void
    {
        ['account' => $account] = $this->trial();
        $account->update(['status' => 'limited']);

        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNull(Account::find($account->id));
    }
}
