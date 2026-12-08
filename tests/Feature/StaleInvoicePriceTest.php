<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\OrderPricing;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * An invoice drawn before the seller changed the plan's price.
 *
 * An order's `amount` is frozen when the invoice is drawn, and «✅ ادامه پرداخت» days later, and
 * any rail tapped on the old invoice, charged it too. Now the invoice is re-quoted
 * (OrderPricing::followCatalogue) before it is resumed or charged,
 * and the customer always sees the figure they will pay before money moves.
 */
class StaleInvoicePriceTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const BUYER = 9811;

    private Tenant $tenant;

    private Location $location;

    private Plan $plan;

    private BotUser $buyer;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'stale', 'name' => 'Stale', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => '1:STALE', 'bot_username' => 'stalebot',
            'branding' => ['name' => 'Stale', 'admin_ids' => [9800]],
            'switches' => ['bot' => true, 'sales' => true, 'service_name' => false],
            'payment_config' => ['card' => ['number' => '6037991122334455', 'holder' => 'Seller']],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '30GB',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 50000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$this->location->id => ['price_delta' => 0]]);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);
        DB::table('bot_users')->where('id', $this->buyer->id)->update(['wallet_balance' => 500000]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** An invoice drawn at today's price, then left open for `$hours`. */
    private function invoice(int $hours = 3): Order
    {
        $order = app(OrderService::class)->createNew($this->buyer->fresh(), $this->plan, $this->location);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours($hours)]);

        return $order->fresh();
    }

    public function test_a_price_cut_reaches_the_waiting_buyer_too(): void
    {
        $order = $this->invoice();
        $this->plan->update(['price_retail' => 40000]);

        $this->assertTrue(OrderPricing::followCatalogue($order));
        $this->assertSame(40000, (int) $order->fresh()->amount);
    }

    public function test_a_rail_tapped_on_the_old_invoice_redraws_it_instead_of_charging_the_old_price(): void
    {
        $order = $this->invoice();
        $this->plan->update(['price_retail' => 70000]);

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);

        $this->assertSame(500000, (int) $this->buyer->fresh()->wallet_balance, 'money moved at a figure the customer was never shown');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(70000, (int) $order->fresh()->amount);
        $this->assertStringContainsString('تغییر کرده', $this->screenText());

        // Now that they have seen it, the same tap pays the new total.
        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);
        $this->assertSame(430000, (int) $this->buyer->fresh()->wallet_balance);
    }

    public function test_a_reserved_code_is_reapplied_to_the_new_base(): void
    {
        $order = $this->invoice();
        $code = DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true,
        ]);
        $order->update([
            'amount' => 45000, 'discount_code' => 'TEN',
            'meta' => array_merge($order->meta ?? [], ['base_amount' => 50000, 'discount_id' => $code->id]),
        ]);
        $this->plan->update(['price_retail' => 70000]);

        $this->assertTrue(OrderPricing::followCatalogue($order));

        $order->refresh();
        $this->assertSame(63000, (int) $order->amount, '10٪ off the new 70,000');
        $this->assertSame(70000, (int) $order->meta['base_amount']);
        $this->assertSame('TEN', $order->discount_code, 'the code the buyer holds stays on the invoice');
    }

    public function test_extra_users_and_a_bump_ride_on_top_of_the_new_plan_price(): void
    {
        $order = $this->invoice();
        $order->update([
            'amount' => 50000 + 20000 + 15000,
            'meta' => array_merge($order->meta ?? [], [
                'base_amount' => 85000, 'users_charge' => 20000, 'users_list' => 20000, 'users_extra' => 1,
                'bump' => ['kind' => 'gb', 'price' => 15000],
            ]),
        ]);
        $this->plan->update(['price_retail' => 70000]);

        $this->assertTrue(OrderPricing::followCatalogue($order));
        $this->assertSame(105000, (int) $order->fresh()->amount);
    }

    public function test_a_receipt_under_review_freezes_the_total(): void
    {
        $order = $this->invoice();
        Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'file-id',
        ]);
        $this->plan->update(['price_retail' => 70000]);

        $this->assertFalse(OrderPricing::followCatalogue($order));
        $this->assertSame(50000, (int) $order->fresh()->amount, 'that customer already paid the old total');
    }

    public function test_a_payment_opened_minutes_ago_is_not_pulled_from_under_the_customer(): void
    {
        $order = $this->invoice();
        $payment = Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'gateway', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending',
        ]);
        $this->plan->update(['price_retail' => 70000]);

        $this->assertFalse(OrderPricing::followCatalogue($order));
        $this->assertSame('pending', $payment->fresh()->status);

        // An hour later the customer has plainly walked away from it: re-quoted, and the old
        // invoice retired so its figure cannot be paid.
        DB::table('payments')->where('id', $payment->id)->update(['created_at' => now()->subHour()]);
        $this->assertTrue(OrderPricing::followCatalogue($order));
        $this->assertSame('failed', $payment->fresh()->status);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function offCatalogue(): array
    {
        return [
            'custom build' => [['custom' => true]],
            'auto-renew' => [['auto' => true]],
            'hybrid top-up sized to it' => [['hybrid_topup_order' => 1]],
            'trial' => [['trial' => true]],
        ];
    }

    /** @param  array<string, mixed>  $meta */
    #[DataProvider('offCatalogue')]
    public function test_an_order_a_quote_cannot_rebuild_is_left_alone(array $meta): void
    {
        $order = $this->invoice();
        $order->update(['meta' => array_merge($order->meta ?? [], $meta)]);
        $this->plan->update(['price_retail' => 70000]);

        $this->assertFalse(OrderPricing::followCatalogue($order));
        $this->assertSame(50000, (int) $order->fresh()->amount);
    }

    public function test_an_add_on_or_a_server_move_on_the_plan_is_not_repriced_as_the_plan(): void
    {
        $this->plan->update(['price_retail' => 70000]);
        foreach (['topup', 'migrate'] as $type) {
            $order = Order::create([
                'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
                'type' => $type, 'status' => 'pending', 'amount' => 12000, 'currency' => 'IRT',
                'meta' => ['location_id' => $this->location->id],
            ]);

            $this->assertFalse(OrderPricing::followCatalogue($order), $type);
            $this->assertSame(12000, (int) $order->fresh()->amount, $type);
        }
    }

    public function test_a_ready_product_is_left_to_its_own_pricing(): void
    {
        $order = $this->invoice();
        $this->plan->update(['price_retail' => 70000, 'is_manual' => true]);

        $this->assertFalse(OrderPricing::followCatalogue($order));
        $this->assertSame(50000, (int) $order->fresh()->amount);
    }
}
