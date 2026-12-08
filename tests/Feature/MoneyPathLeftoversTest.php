<?php

namespace Tests\Feature;

use App\Jobs\MassWalletCreditJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Payments\Providers\CryptomusProvider;
use App\Services\DiscountReservation;
use App\Services\PricingService;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Money-path leftovers: reseller wholesale, discount restore, crypto underpay, mass-credit tenant.
 */
class MoneyPathLeftoversTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_late_charge_after_suspend_is_still_wholesale(): void
    {
        $parent = Tenant::create([
            'slug' => 'par', 'name' => 'P', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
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
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 50000]]);

        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'suspended', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 10,
        ]);

        $this->assertSame(250000, app(PricingService::class)->planPrice($plan, $location, $reseller),
            'invoices for a lapsed shop are retail plus the location delta');
        $this->assertSame(170000, app(PricingService::class)->planPrice($plan, $location, $reseller, requireTrading: false),
            'collecting the debt is still wholesale + location delta');
    }

    public function test_a_full_refund_hands_the_discount_slot_back(): void
    {
        $tenant = Tenant::create([
            'slug' => 'd', 'name' => 'D', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1]);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'ONCE', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'max_uses' => 1, 'used_count' => 1,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 180000, 'currency' => 'IRT',
            'discount_code' => 'ONCE', 'meta' => ['discount_id' => $code->id, 'base_amount' => 200000],
        ]);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'wallet', 'amount' => 180000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $code->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(RefundService::class)->refund($order, false);

        $this->assertSame(0, (int) $code->fresh()->used_count);
        $this->assertSame(0, DiscountReservation::release($order->fresh()));
    }

    public function test_cryptomus_does_not_confirm_a_paid_status_with_no_amount(): void
    {
        $tenant = Tenant::create([
            'slug' => 'c', 'name' => 'C', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'payment_config' => ['crypto' => ['cryptomus_merchant_id' => 'm', 'cryptomus_api_key' => 'k']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 2]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 600000, 'currency' => 'IRT',
        ]);
        $payment = Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'crypto',
            'amount' => 600000, 'currency' => 'IRT', 'status' => 'pending',
            'external_ref' => 'uuid-1', 'foreign_amount' => 10.00, 'foreign_currency' => 'USDT', 'fx_rate' => 60000,
        ]);

        Http::fake(['*' => Http::response(['result' => [
            'payment_status' => 'paid',
            'merchant_amount' => 0,
            'payment_amount' => 0,
        ]])]);

        $result = app(CryptomusProvider::class)->verify($payment->fresh());

        $this->assertSame('pending', $result->status);
        $this->assertSame(10.0, (float) $payment->fresh()->foreign_amount, 'verify must not rewrite the invoice FX');
    }

    

    public function test_mass_credit_ignores_users_from_another_tenant(): void
    {
        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $ours = BotUser::create(['tenant_id' => $a->id, 'telegram_id' => 10, 'wallet_balance' => 0]);
        $theirs = BotUser::create(['tenant_id' => $b->id, 'telegram_id' => 11, 'wallet_balance' => 0]);

        (new MassWalletCreditJob($a->id, 'all', 5000, null, 'batch-x', [$ours->id, $theirs->id]))
            ->handle(app(WalletService::class));

        $this->assertSame(5000, (int) $ours->fresh()->wallet_balance);
        $this->assertSame(0, (int) $theirs->fresh()->wallet_balance);
    }
}
