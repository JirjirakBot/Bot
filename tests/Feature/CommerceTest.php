<?php

namespace Tests\Feature;

use App\Jobs\BroadcastMessageJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PriceTier;
use App\Models\Reseller;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\Provisioning\LocationSelector;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use App\Support\TransferLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\FailingPanelAdapterFactory;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

class CommerceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Never hit a real panel during tests.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,user:BotUser} */
    private function world(array $planAttrs = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'bot_token' => null, 'branding' => ['referral_reward' => 20000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0,
        ]);

        return compact('tenant', 'plan', 'location', 'user');
    }

    public function test_reseller_discount_and_location_price_delta(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $plan->locations()->updateExistingPivot($location->id, ['price_delta' => 15000]);

        $pricing = app(PricingService::class);

        // Retail with location delta.
        $this->assertSame(215000, $pricing->planPrice($plan->fresh(), $location));

        // Reseller with 25% discount (200000 * 0.75 = 150000) + delta.
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 25,
        ]);
        $this->assertSame(165000, $pricing->planPrice($plan->fresh(), $location, $reseller));
    }

    public function test_botuser_sensitive_fields_are_mass_assignment_guarded(): void
    {
        ['user' => $user] = $this->world();

        // A customer-forged array must not escalate money/privilege.
        $user->update(['wallet_balance' => 999999, 'role' => 'admin', 'is_banned' => true, 'first_name' => 'X']);
        $fresh = $user->fresh();

        $this->assertSame(0, $fresh->wallet_balance, 'wallet_balance is not mass-assignable');
        $this->assertNotSame('admin', $fresh->role, 'role is not mass-assignable');
        $this->assertFalse((bool) $fresh->is_banned, 'is_banned is not mass-assignable');
        $this->assertSame('X', $fresh->first_name, 'ordinary fields remain fillable');

        // Internal credit (forceFill path) still works.
        app(WalletService::class)->credit($user, 5000, 'topup');
        $this->assertSame(5000, $user->fresh()->wallet_balance);
    }

    public function test_wallet_transfer_between_users(): void
    {
        ['user' => $sender, 'tenant' => $tenant] = $this->world();
        TransferLimits::save($tenant, ['enabled' => true]);
        app(WalletService::class)->credit($sender, 50000, 'topup');
        $recipient = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'wallet_balance' => 0]);

        app(WalletService::class)->transfer($sender, $recipient, 30000);

        $this->assertSame(20000, $sender->fresh()->wallet_balance);
        $this->assertSame(30000, $recipient->fresh()->wallet_balance);

        // Overdraft is rejected and rolls back (recipient not credited).
        try {
            app(WalletService::class)->transfer($sender, $recipient, 999999);
            $this->fail('expected overdraft to throw');
        } catch (RuntimeException) {
            $this->assertSame(20000, $sender->fresh()->wallet_balance);
            $this->assertSame(30000, $recipient->fresh()->wallet_balance);
        }
    }

    public function test_wallet_credit_debit_and_overdraft_guard(): void
    {
        ['user' => $user] = $this->world();
        $wallet = app(WalletService::class);

        $wallet->credit($user, 50000, 'topup');
        $this->assertSame(50000, $user->fresh()->wallet_balance);

        $tx = $wallet->debit($user, 20000, 'purchase');
        $this->assertSame(30000, $user->fresh()->wallet_balance);
        $this->assertSame(30000, $tx->balance_after);

        $this->expectException(RuntimeException::class);
        $wallet->debit($user, 999999, 'purchase');
    }

    public function test_paid_order_provisions_a_live_account(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $this->assertSame(200000, $order->amount);
        $this->assertNotEmpty($order->tracking_number);

        app(OrderService::class)->markPaid($order); // sync queue -> ProvisionAccountJob runs

        $order->refresh();
        $this->assertSame('active', $order->status);

        $account = Account::where('order_id', $order->id)->first();
        $this->assertNotNull($account);
        $this->assertSame(100.0, $account->data_limit_gb); // float: fractional GB (e.g. 0.1) supported
        // Subscriptions are served by the PANEL (fake returns https://sub.test/…). `sub_token`
        // is still minted as a stable per-account identifier, but nothing routes on it.
        $this->assertNotEmpty($account->sub_token);
        $this->assertStringStartsWith('https://sub.test/', $account->subscription_url);
        $this->assertSame('active', $account->status);
    }

    /**
     * A renewal on the default mode («حجم و زمان») RESETS the clock — it does not extend it.
     *
     * This asserted 10 + 30 = 40 while the panel setting that carries a remainder («افزودن به
     * اشتراک») already existed, which made the default and the additive mode indistinguishable for
     * the date. See PanelRenewModeTest for the four modes side by side.
     */
    public function test_renew_on_the_default_mode_restarts_the_period_from_today(): void
    {
        ['plan' => $plan, 'user' => $user, 'tenant' => $tenant, 'location' => $location] = $this->world();
        $panelId = $location->panel_id;
        $expires = now()->addDays(10)->startOfSecond();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panelId,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => $expires, 'status' => 'active',
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        // 30 days from now, not 10 remaining + 30: the unused days are what «ریست» costs.
        $this->assertSame(
            now()->addDays(30)->toDateString(),
            $account->fresh()->expires_at->toDateString(),
        );
        $this->assertSame('active', $order->fresh()->status);
    }

    public function test_custom_gateway_builds_payurl_and_verifies_by_hmac_token(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/?a={amount}&o={order}&cb={callback}', 'secret' => 'sekret',
        ]]]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 5000, 'currency' => 'IRT',
        ]);
        $payment = $order->payments()->create(['tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 5000, 'currency' => 'IRT', 'status' => 'pending']);
        $provider = app(PaymentManager::class)->forRail('customgw');

        $invoice = $provider->createInvoice($payment);
        $this->assertStringContainsString('a=5000', (string) $invoice->payUrl);
        $this->assertStringContainsString('cb=', (string) $invoice->payUrl);
        // SECURITY: the raw secret must never leak into the client-facing pay URL.
        $this->assertStringNotContainsString('sekret', (string) $invoice->payUrl);

        // A guessed/echoed static secret must NOT confirm (that was the old free-service hole).
        request()->merge(['token' => 'sekret']);
        $this->assertFalse($provider->verify($payment)->isConfirmed());
        $this->assertSame('pending', $payment->fresh()->status);

        // Only the payment-bound HMAC the seller computes server-side confirms it.
        $goodToken = hash_hmac('sha256', $payment->id.':'.(int) $payment->amount, 'sekret');
        request()->merge(['token' => $goodToken]);
        $this->assertTrue($provider->verify($payment)->isConfirmed());
        // verify() is a QUERY — it reports what the seller's side says and writes nothing. Recording
        // the confirmation is PaymentReviewService::approve()'s job, reached from the callback
        // controller, so an online payment gets the same audit entry + buyer notification a manually
        // approved card receipt does. End-to-end coverage lives in PaymentCallbackTest.
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_card_provider_uses_a_card_from_the_rotation_list(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $tenant->update(['payment_config' => ['card' => ['cards' => [['number' => '6037-1111-2222-3333', 'holder' => 'Ali']]]]]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 5000, 'currency' => 'IRT',
        ]);
        $payment = $order->payments()->create(['tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 5000, 'currency' => 'IRT', 'status' => 'pending']);

        $invoice = app(PaymentManager::class)->forRail('card')->createInvoice($payment);
        $this->assertStringContainsString('6037-1111-2222-3333', (string) $invoice->instructions);
        $this->assertStringContainsString('Ali', (string) $invoice->instructions);
    }

    public function test_manual_sale_delivers_a_pooled_config(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $category = Category::where('tenant_id', $tenant->id)->first();
        $manual = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Manual-DE',
            'duration_days' => 30, 'data_limit_gb' => null, 'protocols' => ['manual'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $manual->id, 'config' => 'vless://cfg-a']);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $manual->id, 'config' => 'vless://cfg-b']);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $manual->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 10000, 'currency' => 'IRT',
            'meta' => ['manual' => true],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $account = Account::where('order_id', $order->id)->first();
        $this->assertNotNull($account);
        $this->assertNull($account->panel_id);                       // no panel for manual sale
        $this->assertContains('vless://cfg-a', $account->configs);   // popped the first config
        $this->assertSame(1, ManualConfig::where('plan_id', $manual->id)->whereNotNull('sold_at')->count());
        $this->assertSame('active', $order->fresh()->status);
    }

    public function test_location_change_migrates_account_to_new_panel(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'user' => $user, 'location' => $loc1] = $this->world();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://panel2.test', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'FR',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 0]]);

        $origin = app(OrderService::class)->createNew($user, $plan, $loc1);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $loc1->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        $migrate = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $loc2->id, 'migrate' => true],
        ]);

        (new ProvisionAccountJob($migrate->id))->handle(app(ProvisioningService::class));

        $account->refresh();
        $this->assertSame($panel2->id, $account->panel_id);          // moved to the new panel
        $this->assertSame(1, (int) ($account->meta['migrations'] ?? 0));
        $this->assertSame('active', $migrate->fresh()->status);
    }

    public function test_node_change_carries_over_remaining_volume_instead_of_resetting_the_quota(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'user' => $user, 'location' => $loc1] = $this->world();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://panel2.test', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'FR',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 0]]);

        $origin = app(OrderService::class)->createNew($user, $plan, $loc1);
        // 100 GB cap with 80 GB already burnt.
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $loc1->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'used_traffic_bytes' => 80 * 1073741824, 'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        $migrate = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $loc2->id, 'migrate' => true],
        ]);
        (new ProvisionAccountJob($migrate->id))->handle(app(ProvisioningService::class));

        // The new panel account starts at zero used, so the cap must shrink to what was LEFT —
        // otherwise a (free, unlimited) node change hands out a brand-new 100 GB quota.
        $account->refresh();
        $this->assertSame(20.0, (float) $account->data_limit_gb);
        $this->assertSame(0, (int) $account->used_traffic_bytes);
    }

    public function test_node_change_keeps_an_unlimited_service_unlimited(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'user' => $user, 'location' => $loc1] = $this->world();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://panel2.test', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'FR',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 0]]);

        $origin = app(OrderService::class)->createNew($user, $plan, $loc1);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $loc1->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o2', 'data_limit_gb' => 0,
            'used_traffic_bytes' => 500 * 1073741824, 'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        $migrate = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $loc2->id, 'migrate' => true],
        ]);
        (new ProvisionAccountJob($migrate->id))->handle(app(ProvisioningService::class));

        $this->assertNull($account->fresh()->data_limit_gb);
    }

    public function test_node_change_of_an_exhausted_service_does_not_become_unlimited(): void
    {
        // Every panel reads a 0 cap as "unlimited", so a fully-consumed account must keep a
        // token cap rather than being re-issued with none.
        $account = new Account(['data_limit_gb' => 50, 'used_traffic_bytes' => 60 * 1073741824]);

        $this->assertSame(0.001, ProvisioningService::remainingGb($account));
    }

    /**
     * A node change carries the REMAINING volume across, so it must also re-point the ORIGINATING
     * order at the new node — that meta is the only record of where a service currently lives, and
     * every renew path prices off it while the node picker uses it as "the node you are on".
     * Stamping it on the migrate order alone was a no-op (that order was born with this location).
     */
    public function test_node_change_repoints_the_originating_order_at_the_new_node(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'user' => $user, 'location' => $loc1] = $this->world();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://panel2.test', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'FR',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 40000]]);

        $origin = app(OrderService::class)->createNew($user, $plan, $loc1);
        $this->assertSame($loc1->id, (int) $origin->meta['location_id']);

        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $loc1->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        $migrate = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $loc2->id, 'migrate' => true],
        ]);
        (new ProvisionAccountJob($migrate->id))->handle(app(ProvisioningService::class));

        $this->assertSame($loc2->id, (int) $origin->fresh()->meta['location_id'], 'origin order follows the service');
        // And the renewal price now reflects the node the service actually sits on.
        $this->assertSame(
            240000,
            app(PricingService::class)->planPrice($plan->fresh(), $loc2, null),
        );
    }

    /**
     * A renewal buys a fresh billing period, so the plan's full quota must come back — on the panel
     * and locally. migrate() shrinks the cap to the leftover volume (0.001 GB once exhausted), so
     * resetting usage alone left the customer paying full price for their scraps.
     */
    public function test_renew_restores_the_plan_cap_after_a_node_change_shrank_it(): void
    {
        FakePanelAdapter::$dataLimits = [];
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        // Post-migration state of an exhausted 100 GB service: the token cap migrate() carries over.
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 0.001,
            'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(2), 'status' => 'active',
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(100.0, (float) $account->fresh()->data_limit_gb, 'renewal restored the plan cap');
        $this->assertSame(100.0, FakePanelAdapter::$dataLimits['u1o1'] ?? null, 'the panel was told the new cap');
    }

    /** Restoring the cap must never turn a deliberately unlimited service into a capped one. */
    public function test_renew_leaves_an_unlimited_service_unlimited(): void
    {
        FakePanelAdapter::$dataLimits = [];
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world(['data_limit_gb' => 0]);
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o9', 'data_limit_gb' => null,
            'used_traffic_bytes' => 900 * 1073741824, 'expires_at' => now()->addDays(2), 'status' => 'active',
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertNull($account->fresh()->data_limit_gb);
        $this->assertArrayNotHasKey('u1o9', FakePanelAdapter::$dataLimits, 'no cap pushed to an unlimited service');
    }

    public function test_custom_price_prefers_the_most_specific_tier(): void
    {
        ['tenant' => $tenant] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        // Specific: VIP + 3x-ui, from 10GB up.
        PriceTier::create(['tenant_id' => $tenant->id, 'group_id' => $group->id, 'panel_type' => '3x-ui', 'min_gb' => 10, 'price_per_gb' => 2000, 'price_per_day' => 500]);
        // Wildcard: any group / any panel.
        PriceTier::create(['tenant_id' => $tenant->id, 'group_id' => null, 'panel_type' => null, 'min_gb' => 0, 'price_per_gb' => 3000, 'price_per_day' => 700]);

        $pricing = app(PricingService::class);
        // VIP on 3x-ui, 20GB×30d → specific tier: 20*2000 + 30*500 = 55000.
        $this->assertSame(55000, $pricing->customPrice($tenant, 20, 30, $group->id, '3x-ui'));
        // No group → wildcard: 20*3000 + 30*700 = 81000.
        $this->assertSame(81000, $pricing->customPrice($tenant, 20, 30, null, '3x-ui'));
    }

    public function test_add_time_extends_expiry_by_days(): void
    {
        ['plan' => $plan, 'user' => $user, 'tenant' => $tenant, 'location' => $location] = $this->world();
        $expires = now()->addDays(5)->startOfSecond();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => $expires, 'status' => 'active',
        ]);

        // A topup order carrying add_days must route to addTime() and extend from the future date.
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => 15000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_days' => 15],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(
            $expires->copy()->addDays(15)->toDateString(),
            $account->fresh()->expires_at->toDateString(),
        );
        $this->assertSame('active', $order->fresh()->status);
    }

    public function test_add_users_raises_ip_limit_and_pushes_to_panel(): void
    {
        ['plan' => $plan, 'user' => $user, 'tenant' => $tenant, 'location' => $location] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'ip_limit' => 2, 'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        // A topup order carrying add_users must route to addUsers() and raise the limit.
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => 30000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_users' => 3],
        ]);

        FakePanelAdapter::$ipLimits = [];
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(5, (int) $account->fresh()->ip_limit, '2 existing + 3 bought = 5');
        $this->assertSame(5, FakePanelAdapter::$ipLimits['u1o1'] ?? null, 'new limit pushed to the panel');
        $this->assertSame('active', $order->fresh()->status);
    }

    public function test_topup_adds_traffic_to_existing_account(): void
    {
        ['plan' => $plan, 'user' => $user, 'tenant' => $tenant, 'location' => $location] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'topup', 'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 20],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(120.0, $account->fresh()->data_limit_gb); // 100 GB cap + 20 GB bought
        $this->assertSame('active', $order->fresh()->status);
    }

    public function test_orders_receive_unique_tracking_numbers(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $svc = app(OrderService::class);

        $a = $svc->createNew($user, $plan, $location);
        $b = $svc->createNew($user, $plan, $location);

        $this->assertNotEmpty($a->tracking_number);
        $this->assertNotEmpty($b->tracking_number);
        $this->assertNotSame($a->tracking_number, $b->tracking_number);
    }

    public function test_sync_auto_expires_and_refreshes_usage(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $panelId = $location->panel_id;
        $o1 = app(OrderService::class)->createNew($user, $plan, $location);
        $o2 = app(OrderService::class)->createNew($user, $plan, $location);

        $past = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panelId,
            'order_id' => $o1->id, 'external_id' => 'past', 'data_limit_gb' => 100,
            'expires_at' => now()->subDay(), 'status' => 'active',
        ]);
        $live = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panelId,
            'order_id' => $o2->id, 'external_id' => 'live', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(5), 'status' => 'active',
        ]);

        // The panel agrees it is past its date — the same date the bot set when it sold it.
        FakePanelAdapter::$expiries = ['past' => now()->subDay()];

        try {
            $this->artisan('bot:sync-accounts')->assertSuccessful();
        } finally {
            FakePanelAdapter::$expiries = [];
        }

        $this->assertSame('expired', $past->fresh()->status, 'past-expiry account auto-expired');
        $this->assertSame(10.0, $live->fresh()->data_limit_gb, 'active account usage synced from panel');
    }

    public function test_auto_renew_charges_wallet_and_renews_service(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto1', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(12), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        // 12h out is inside the notice window: the customer is TOLD first and not yet charged,
        // so they have a chance to top up or turn auto-renew off before the money moves.
        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame(500000, $user->fresh()->wallet_balance, 'not charged while still warning');
        $this->assertNotNull($account->fresh()->meta['auto_renew_notified_for'] ?? null);
        $this->assertFalse(Order::where('bot_user_id', $user->id)->where('type', 'renew')->exists());

        // Inside the final window the charge goes through.
        $account->update(['expires_at' => now()->addHours(2)]);
        $this->artisan('bot:auto-renew')->assertSuccessful();

        // Plan price (200000) debited from the wallet (500000 → 300000).
        $this->assertSame(300000, $user->fresh()->wallet_balance);
        // A paid renew order was created.
        $this->assertTrue(
            Order::where('bot_user_id', $user->id)->where('type', 'renew')->whereIn('status', ['paid', 'active'])->exists(),
        );
    }

    public function test_customers_who_cannot_be_charged_do_not_crowd_out_one_who_can(): void
    {
        // Opted in, due, low ids — and an empty wallet. As «the first N opted-in», they filled every
        // hourly run and the customer with money was never reached: their service lapsed.
        ['plan' => $plan, 'location' => $location, 'user' => $broke, 'tenant' => $tenant] = $this->world();
        foreach (range(1, 3) as $i) {
            $o = app(OrderService::class)->createNew($broke, $plan, $location);
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $broke->id, 'panel_id' => $location->panel_id,
                'order_id' => $o->id, 'external_id' => "broke{$i}", 'data_limit_gb' => 100,
                'expires_at' => now()->addHours(2), 'status' => 'active', 'meta' => ['auto_renew' => true],
            ]);
        }
        $rich = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 77001]);
        app(WalletService::class)->credit($rich, 500000, 'topup');
        $origin = app(OrderService::class)->createNew($rich, $plan, $location);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $rich->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'rich', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(2), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew', ['--limit' => 3])->assertSuccessful();

        $this->assertSame(300000, $rich->fresh()->wallet_balance, 'reached and charged');
    }

    public function test_a_service_whose_volume_ran_out_is_auto_renewed_too(): void
    {
        // `limited` is exactly the service waiting on its renewal.
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'lim', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(2), 'status' => 'limited', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(300000, $user->fresh()->wallet_balance);
    }

    /** A renewal must never be delayed into a lapse: close to expiry, charge without warning. */
    public function test_auto_renew_skips_the_notice_when_expiry_is_imminent(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto2', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(3), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(300000, $user->fresh()->wallet_balance, 'charged on the first run');
    }

    /** The notice is per billing period: a renewed service warns again next cycle. */
    public function test_the_auto_renew_notice_re_arms_after_a_renewal(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto3', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(12), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew')->assertSuccessful();
        $first = $account->fresh()->meta['auto_renew_notified_for'] ?? null;
        $this->assertNotNull($first);

        // A second run in the same period must not re-notify (the stamp still matches).
        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame($first, $account->fresh()->meta['auto_renew_notified_for'] ?? null);

        // Once the period moves on, the stamp no longer matches and the next cycle warns again.
        $account->update(['expires_at' => now()->addDays(30)]);
        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame($first, $account->fresh()->meta['auto_renew_notified_for'] ?? null,
            'out of the 24h window entirely, so nothing happens yet');
    }

    public function test_a_second_auto_renew_run_does_not_charge_again(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto4', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(3), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame(300000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, Order::where('bot_user_id', $user->id)->where('type', 'renew')->count());

        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame(300000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, Order::where('bot_user_id', $user->id)->where('type', 'renew')->count());
    }

    public function test_auto_renew_retries_a_pending_order_instead_of_charging_again(): void
    {
        // Stamp set, wallet taken, markPaid never ran: the next hourly pass must finish that
        // order, not open a second one.
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto-retry', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(3), 'status' => 'active',
            'meta' => ['auto_renew' => true, 'auto_renew_at' => now()->toIso8601String()],
        ]);
        $stuck = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'auto' => true, 'location_id' => $location->id],
        ]);
        Payment::create([
            'order_id' => $stuck->id, 'tenant_id' => $tenant->id, 'rail' => 'wallet',
            'amount' => 200000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        // The debit already happened; spend what was left so a wallet re-check would refuse.
        $user->forceFill(['wallet_balance' => 0])->save();

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'not charged a second time');
        $this->assertSame(1, Order::where('bot_user_id', $user->id)->where('type', 'renew')->count());
        $this->assertContains($stuck->fresh()->status, ['paid', 'active']);
    }

    public function test_auto_renew_does_not_charge_when_renewals_are_switched_off(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $tenant->update(['switches' => ['renew' => false]]);
        app(WalletService::class)->credit($user, 500000, 'topup');

        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'auto5', 'data_limit_gb' => 100,
            'expires_at' => now()->addHours(3), 'status' => 'active', 'meta' => ['auto_renew' => true],
        ]);

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(500000, (int) $user->fresh()->wallet_balance);
        $this->assertFalse(Order::where('bot_user_id', $user->id)->where('type', 'renew')->exists());
    }

    public function test_failed_provisioning_keeps_order_recoverable_then_refunds_on_demand(): void
    {
        // Panel is down for this test.
        $this->app->instance(PanelAdapterFactory::class, new FailingPanelAdapterFactory);
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();

        $order = app(OrderService::class)->createNew($user, $plan, $location); // amount 200000
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'wallet',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $job = new ProvisionAccountJob($order->id);
        try {
            $job->handle(app(ProvisioningService::class)); // throws (panel down)
        } catch (\Throwable) {
            // expected — the queue would now call failed()
        }
        $job->failed(new RuntimeException('panel unreachable'));

        // NEW: a paid order is NOT auto-refunded — it stays recoverable so a retry can complete it
        // once the panel is back (the customer + admins get a retry button). Money is preserved.
        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'not auto-refunded; order is retryable');

        // Explicit (admin) refund restores the wallet and marks the order refunded.
        ProvisionAccountJob::refundOrder($order->fresh());
        $this->assertSame(200000, (int) $user->fresh()->wallet_balance, 'refunded on demand');
        $this->assertSame('refunded', $order->fresh()->status);

        // Idempotent: a second refund must not double-credit.
        ProvisionAccountJob::refundOrder($order->fresh());
        $this->assertSame(200000, (int) $user->fresh()->wallet_balance);
    }

    public function test_renew_resets_data_quota_on_capped_plan(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'used_traffic_bytes' => 99 * 1073741824, 'expires_at' => now()->addDays(2), 'status' => 'active',
            'meta' => ['traffic_alerts' => ['80', '95']],
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $account->refresh();
        $this->assertSame(0, (int) $account->used_traffic_bytes, 'renewal restored the data quota');
        $this->assertSame([], $account->meta['traffic_alerts'] ?? null, 'usage alerts re-armed');
        $this->assertSame('active', $account->status);
    }

    /**
     * A sub-1 GB cap is not "unlimited". migrate() carries the REMAINING volume across, so a
     * fully-consumed account lands on the 0.001 GB token cap — and an (int) test of the cap read
     * that as uncapped, skipped the reset, and left the customer paying to renew into a service
     * the panel instantly re-limits.
     */
    public function test_renew_resets_quota_on_a_fractional_cap(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 0.001,
            'used_traffic_bytes' => 50 * 1073741824, 'expires_at' => now()->addDays(2), 'status' => 'active',
            'meta' => ['traffic_alerts' => [80, 95, 100]],
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $account->refresh();
        $this->assertSame(0, (int) $account->used_traffic_bytes, 'a fractional cap is still a cap');
        $this->assertSame([], $account->meta['traffic_alerts'] ?? null, 'usage alerts re-armed');
    }

    /**
     * Every adapter deliberately leaves an unlimited account unlimited and reports back a null
     * cap. Writing `0 + $gb` locally invented a cap the panel does not have — and sync never
     * clears it, so the service began raising false "your volume ran out" alarms.
     */
    public function test_add_traffic_leaves_an_unlimited_service_unlimited(): void
    {
        ['plan' => $plan, 'user' => $user, 'tenant' => $tenant, 'location' => $location] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => null,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 20],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertNull($account->fresh()->data_limit_gb, 'unlimited must not become a 20 GB cap');
    }

    public function test_failed_reseller_credit_purchase_restores_credit_not_wallet(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FailingPanelAdapterFactory);
        ['plan' => $plan, 'location' => $location, 'tenant' => $tenant] = $this->world();

        $owner = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8001, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $owner->id, 'status' => 'active',
            'tier' => 'advanced', 'credit' => 300000, 'credit_ceiling' => 0, 'discount_percent' => 0,
        ]);
        $order = app(OrderService::class)->createNew($owner, $plan, $location); // 200000
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'rcredit', 'amount' => $order->amount,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
        app(PaymentManager::class)->forRail('rcredit')->createInvoice($payment); // debits credit → 100000

        $this->assertSame(100000, (int) $reseller->fresh()->credit);

        $job = new ProvisionAccountJob($order->id);
        $job->failed(new RuntimeException('panel unreachable'));

        // Not auto-refunded — order stays recoverable for a retry.
        $this->assertSame(100000, (int) $reseller->fresh()->credit, 'credit not auto-restored');
        $this->assertSame('failed', $order->fresh()->status);

        // Explicit refund goes back to reseller CREDIT (the rail that paid), not the buyer's wallet.
        ProvisionAccountJob::refundOrder($order->fresh());
        $this->assertSame(300000, (int) $reseller->fresh()->credit, 'reseller credit restored on demand');
        $this->assertSame(0, (int) $owner->fresh()->wallet_balance, 'wallet was NOT credited');
        $this->assertSame('refunded', $order->fresh()->status);
    }

    public function test_custom_price_clamps_absurd_input_instead_of_overflowing(): void
    {
        ['tenant' => $tenant] = $this->world();
        // A ~20-digit GB used to overflow the int price math (crash / zero-price free service).
        $price = app(PricingService::class)->customPrice($tenant, (int) '99999999999999999999', 3650);
        $this->assertIsInt($price);
        $this->assertGreaterThan(0, $price);
    }

    public function test_payment_callback_rejects_rail_mismatch(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
        ]);
        // A wallet payment that must never be confirmable through another rail's verifier.
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'wallet', 'amount' => 50000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        // Attacker tries to push the wallet payment through the customgw callback.
        $this->post("/payments/callback/customgw/{$payment->id}")->assertNotFound();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_admin_sale_notification_is_complete_per_order_type(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'wallet', 'amount' => $order->amount,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $order->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'subscription_url' => 'https://panel.test/sub/abc123',
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $msg = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);
        $this->assertStringContainsString('🛒 خرید جدید', $msg);            // header
        $this->assertStringContainsString($order->tracking_number, $msg);   // tracking number
        $this->assertStringContainsString('کیف پول', $msg);                 // payment rail label
        $this->assertStringContainsString('100 گیگ', $msg);                 // total volume
        $this->assertStringContainsString('200,000', $msg);                 // amount
        $this->assertStringContainsString((string) $user->telegram_id, $msg);
        // The link, because «سرویس ساخته شد» without it is a report nobody can act on: paste it into
        // a client and you know whether the customer's config works. It used to mean a trip to the
        // panel to copy something the bot already had in hand.
        $this->assertStringContainsString('https://panel.test/sub/abc123', $msg);

        $renew = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'active', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        $this->assertStringContainsString('🔁 تمدید سرویس', ProvisionAccountJob::adminSaleMessage($renew, $account));

        $addUsers = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'active', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_users' => 2],
        ]);
        $addUsersMessage = ProvisionAccountJob::adminSaleMessage($addUsers, $account);
        $this->assertStringContainsString('➕ افزایش ظرفیت اتصال هم‌زمان', $addUsersMessage);
        $this->assertStringContainsString('ظرفیت افزوده‌شده: 2 کاربر', $addUsersMessage);
    }

    /**
     * A wallet (or gateway/crypto) purchase produces NO receipt to review, so this sale alert is
     * the only message the shop gets about it — it has to carry the same detail, in the same three
     * labelled sections, as the card-to-card review caption.
     */
    /**
     * Reported by a seller staring at «۱۰ گیگ» and unable to tell which of their servers sold it.
     *
     * «وقتی کسی میخره من نمیدونم کدوم سرویس رو خریده. اسم پنل توش نیس» — and they were right: the
     * alert named the plan, the volume, the expiry and the subscription link, and never once said
     * which panel the config was built on. With several panels carrying same-named plans, the only
     * way to tell two sales apart was the price.
     */
    public function test_the_sale_alert_says_which_server_the_service_landed_on(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'location_id' => $location->id, 'order_id' => $order->id, 'external_id' => 'u1o1',
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $msg = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);

        $this->assertStringContainsString('🌍 سرور: P1 — DE', $msg);
    }

    public function test_the_sale_alert_names_where_the_service_really_is_not_where_it_was_meant_to_go(): void
    {
        // The two differ exactly when it matters: the first-choice panel was full or unreachable and
        // provisioning fell back, or the service has been relocated since. An alert that reported the
        // ORDER's intended location would be confidently wrong in precisely those cases — and those
        // are the ones a seller is trying to understand.
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();

        $elsewhere = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2-Backup',
            'base_url' => 'http://backup.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $elsewhereNode = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $elsewhere->id, 'name' => 'NL',
            'external_ref' => '9', 'sale_enabled' => true,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $elsewhere->id,
            'location_id' => $elsewhereNode->id, 'order_id' => $order->id, 'external_id' => 'u1o2',
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $msg = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);

        $this->assertStringContainsString('P2-Backup — NL', $msg);
        $this->assertStringNotContainsString('P1', $msg);
    }

    public function test_a_service_with_no_panel_behind_it_simply_omits_the_server_line(): void
    {
        // Manual-sale stock («مخزن آماده») has no panel at all. A «🌍 سرور: —» line would be noise
        // pretending to be information.
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'external_id' => 'u1o3', 'data_limit_gb' => 10, 'status' => 'active',
        ]);

        $this->assertStringNotContainsString('🌍 سرور', ProvisionAccountJob::adminSaleMessage($order->fresh(), $account));
    }

    public function test_a_wallet_purchase_sale_alert_uses_the_same_sectioned_layout(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $user->update(['first_name' => 'zohreh', 'username' => 'zoh', 'phone' => '09121234567']);
        $user->forceFill(['wallet_balance' => 7000])->save();   // guarded: only moves via WalletService

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'wallet', 'amount' => $order->amount,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $order->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $msg = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);

        $this->assertSame(3, substr_count($msg, '<blockquote>'), 'user / service / payment');
        $this->assertStringContainsString('مشخصات کاربر', $msg);
        $this->assertStringContainsString('اطلاعات پرداخت', $msg);
        // The fields the sale alert was missing, matching the review caption.
        $this->assertStringContainsString('09121234567', $msg);
        $this->assertStringContainsString('7,000 تومان', $msg);
        $this->assertStringContainsString(Payment::railLabel('wallet'), $msg);
    }

    /**
     * The sale alert is sent with HTML parse mode, so an unescaped display name would produce
     * malformed markup — which Telegram REJECTS. The shop would then never hear about a sale it
     * had already provisioned, and only for customers with an angle bracket in their name.
     */
    public function test_a_hostile_display_name_cannot_break_the_sale_alert(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user, 'tenant' => $tenant] = $this->world();
        $user->update(['first_name' => '<b>evil</b> & co', 'username' => 'a<b']);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $order->id, 'external_id' => 'u<1', 'data_limit_gb' => 10,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        $msg = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);

        $this->assertStringContainsString('&lt;b&gt;evil&lt;/b&gt; &amp; co', $msg);
        $this->assertStringContainsString('a&lt;b', $msg);
        $this->assertStringContainsString('u&lt;1', $msg);

        // Only our own markup survives: every tag left is one we emitted.
        preg_match_all('/<[^>]+>/', $msg, $tags);
        $allowed = ['<b>', '</b>', '<code>', '</code>', '<blockquote>', '</blockquote>'];
        $this->assertSame([], array_diff(array_unique($tags[0]), $allowed));
    }

    public function test_due_scheduled_broadcast_fires_once(): void
    {
        Queue::fake();
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['bot_token' => 'x:y']); // non-null so the cron delivers

        $future = ScheduledBroadcast::create([
            'tenant_id' => $tenant->id, 'segment' => 'all', 'message' => 'later', 'send_at' => now()->addHours(5),
        ]);
        $due = ScheduledBroadcast::create([
            'tenant_id' => $tenant->id, 'segment' => 'all', 'message' => 'now', 'send_at' => now()->subMinute(),
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertOk();

        Queue::assertPushed(BroadcastMessageJob::class, 1);
        $this->assertNotNull($due->fresh()->sent_at, 'due broadcast marked sent');
        $this->assertNull($future->fresh()->sent_at, 'future broadcast left alone');

        // Re-running must not fire it again.
        $this->artisan('bot:scheduled-broadcasts')->assertOk();
        Queue::assertPushed(BroadcastMessageJob::class, 1);
    }

    public function test_nowpayments_confirms_only_on_valid_ipn_signature(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $tenant->update(['payment_config' => ['nowpay' => ['api_key' => 'k', 'ipn_secret' => 'ipnsecret']]]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'pending', 'amount' => 60000, 'currency' => 'IRT',
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'nowpay', 'amount' => 60000, 'currency' => 'IRT',
            'status' => 'pending', 'external_ref' => 'inv1',
        ]);

        $body = ['payment_status' => 'finished', 'pay_amount' => 1.0, 'actually_paid' => 1.0, 'order_id' => (string) $payment->id];
        ksort($body);
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $goodSig = hash_hmac('sha512', $json, 'ipnsecret');
        $provider = app(PaymentManager::class)->forRail('nowpay');

        $bind = function (string $sig) use ($json) {
            $req = Request::create('/payments/callback/nowpay/1', 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_NOWPAYMENTS_SIG' => $sig], $json);
            $this->app->instance('request', $req);
        };

        // Forged signature → not confirmed.
        $bind('bogus');
        $this->assertFalse($provider->verify($payment->fresh())->isConfirmed());
        $this->assertSame('pending', $payment->fresh()->status);

        // Valid signature → confirmed.
        $bind($goodSig);
        $this->assertTrue($provider->verify($payment->fresh())->isConfirmed());
        // verify() only reads the IPN; the confirmation itself is written by
        // PaymentReviewService::approve() from the callback controller, so every rail lands the same
        // audit entry and buyer notification. See PaymentCallbackTest for the end-to-end path.
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_auto_relocate_migrate_moves_account_to_target_panel(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $p2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://panel2.test', 'token' => 'tok2', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $p2->id, 'name' => 'NL', 'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $location->panel_id,
            'order_id' => $origin->id, 'external_id' => 'u1o1', 'data_limit_gb' => 100,
            'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        // A synthesized auto-relocation order (what MonitorPanels creates for a down panel).
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $loc2->id, 'migrate' => true, 'auto_relocate' => true],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame($p2->id, (int) $account->fresh()->panel_id, 'account moved to the healthy panel');
        $this->assertSame('active', $account->fresh()->status);
    }

    public function test_panel_backup_writes_a_snapshot(): void
    {
        Storage::fake('local');
        $this->world(); // one active panel

        $this->artisan('bot:backup-panels')->assertOk();

        $files = Storage::disk('local')->files('backups');
        $this->assertNotEmpty($files, 'a panel snapshot file was written');
        $this->assertStringContainsString('panels-', $files[0]);
    }

    public function test_marzban_adapter_authenticates_parses_and_maps_inbounds(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            '*/api/inbounds' => Http::response(['vless' => [['tag' => 'VLESS-IN']], 'vmess' => [['tag' => 'VMESS-IN']]], 200),
            '*/api/user/testuser' => Http::response([
                'username' => 'testuser', 'status' => 'active', 'data_limit' => 100 * 1073741824,
                'expire' => now()->addDays(30)->getTimestamp(), 'used_traffic' => 0,
                'subscription_url' => '/sub/abc', 'links' => ['vless://x@h:443'], // Marzban returns a RELATIVE path
            ], 200),
        ]);

        $panel = Panel::create([
            'tenant_id' => $this->world()['tenant']->id, 'type' => 'marzban', 'name' => 'MZ',
            'base_url' => 'https://marzban.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);
        $adapter = new MarzbanAdapter($panel);

        $locs = $adapter->listLocations();
        $this->assertCount(2, $locs);
        $this->assertSame('VLESS-IN', $locs[0]->ref);
        $this->assertSame('vless', $locs[0]->protocol);

        $acc = $adapter->getAccount('testuser');
        $this->assertSame('testuser', $acc->externalId);
        // Relative Marzban sub path must be absolutized against the panel URL (delivered as-is).
        $this->assertSame('https://marzban.test/sub/abc', $acc->subscriptionUrl);
        $this->assertSame(100.0, $acc->dataLimitGb);
        $this->assertSame('active', $acc->status);
    }

    public function test_plan_can_be_bound_to_a_specific_panel_location(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $loc1] = $this->world();
        $p2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $p2->id, 'name' => 'NL', 'external_ref' => '9', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 0]]); // on both panels now

        $selector = app(LocationSelector::class);
        $this->assertCount(2, $selector->candidates($plan), 'general: both locations');

        // Bind the plan to ONLY the second panel's location (per-panel).
        $plan->locations()->detach($loc1->id);

        $cands = $selector->candidates($plan);
        $this->assertCount(1, $cands, 'restricted to one panel');
        $this->assertSame($loc2->id, $cands->first()->id);
    }

    public function test_buy_flow_lists_plans_per_panel(): void
    {
        ['tenant' => $tenant, 'plan' => $plan1, 'location' => $loc1] = $this->world();
        $p2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc2 = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $p2->id, 'name' => 'NL', 'external_ref' => '9', 'sale_enabled' => true,
        ]);
        $plan2 = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $plan1->category_id, 'name' => 'P2 plan',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 100000,
            'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);
        $plan2->locations()->syncWithoutDetaching([$loc2->id => ['price_delta' => 0]]); // bound to P2 only

        // The buy flow's per-panel plan query.
        $onP2 = $tenant->plans()->whereHas('locations', fn ($l) => $l->where('panel_id', $p2->id))->pluck('id')->all();
        $onP1 = $tenant->plans()->whereHas('locations', fn ($l) => $l->where('panel_id', $loc1->panel_id))->pluck('id')->all();

        $this->assertContains($plan2->id, $onP2);
        $this->assertNotContains($plan2->id, $onP1, 'P2 plan is not offered on P1');
        $this->assertContains($plan1->id, $onP1);
    }
}
