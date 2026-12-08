<?php

namespace Tests\Feature;

use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * An invoice drawn for a server that has since stopped selling.
 *
 * Every picker refuses a location that is closed, on a disabled panel or out of sellable volume, and
 * so does provisioning — LocationSelector builds only on a node that passes the same gates. pay() was
 * the one step between them that did not ask: the invoice from an hour ago still took the wallet (or
 * drew the card number), and the order then failed «no location to provision on», leaving the
 * customer paid, serviceless and waiting on a human to refund them.
 *
 * Failover is untouched: a plan with ANOTHER sellable server still sells, exactly as provisioning
 * would have built it there. Only an order nothing can be built for is stopped, before money moves.
 */
class BuyPayTimeServerGoneTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const BUYER = 9801;

    private Tenant $tenant;

    private Panel $panel;

    private Location $location;

    private Plan $plan;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->tenant = Tenant::create([
            'slug' => 'gone', 'name' => 'Gone', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => '1:GONE', 'bot_username' => 'gonebot',
            'branding' => ['name' => 'Gone', 'admin_ids' => [9800]],
            'switches' => ['service_name' => false],
            'payment_config' => ['card' => ['number' => '6037991122334455', 'holder' => 'Seller']],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1',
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
        DB::table('bot_users')->where('id', $this->buyer->id)->update(['wallet_balance' => 200000]);
    }

    private function invoice(): Order
    {
        return app(OrderService::class)->createNew($this->buyer->fresh(), $this->plan, $this->location);
    }

    public function test_a_server_closed_after_the_invoice_takes_no_money(): void
    {
        $order = $this->invoice();
        $this->location->update(['sale_enabled' => false]);

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);

        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'paid for a service nothing can build');
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertStringContainsString('دیگر در دسترس نیست', $this->screenText());
        $this->assertButton('menu:buy', 'a way to pick again');
    }

    /**
     * The plan was deleted after the invoice was drawn (`orders.plan_id` goes null). Paid anyway, the
     * wallet took the money and provisioning failed «has no plan». Nothing moves now, on any rail.
     */
    public function test_an_invoice_whose_plan_was_deleted_takes_no_money(): void
    {
        $order = $this->invoice();
        $this->plan->delete();
        $this->assertNull($order->fresh()->plan_id, 'precondition: the delete nulls the order\'s plan');

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);
        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertStringContainsString('این پلن دیگر فروخته نمی‌شود', $this->screenText());
        $this->assertButton('menu:buy', 'a way to pick another plan');

        $this->tap($this->tenant, "pay:{$order->id}:card", self::BUYER);
        $this->assertSame(0, $order->payments()->count(), 'no card invoice handed out either');
    }

    public function test_a_disabled_panel_draws_no_card_invoice(): void
    {
        $order = $this->invoice();
        $this->panel->update(['status' => 'disabled']);

        $this->tap($this->tenant, "pay:{$order->id}:card", self::BUYER);

        $this->assertSame(0, $order->payments()->count(), 'a card number was handed out for it');
    }

    /** The control for the test above: with the panel up, the same tap does draw the invoice. */
    public function test_an_open_panel_draws_the_card_invoice(): void
    {
        $order = $this->invoice();

        $this->tap($this->tenant, "pay:{$order->id}:card", self::BUYER);

        $this->assertSame(1, $order->payments()->where('rail', 'card')->count());
    }

    public function test_another_sellable_server_on_the_plan_still_sells(): void
    {
        $order = $this->invoice();
        $other = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'NL', 'external_ref' => '2',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->plan->locations()->syncWithoutDetaching([$other->id => ['price_delta' => 0]]);
        $this->location->update(['sale_enabled' => false]);

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);

        $this->assertSame(150000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertSame('paid', $order->fresh()->status);
    }

    /**
     * The same gap one order type over: a renewal (or add-on) invoice for a service deleted since —
     * by an admin, or by the purge that removes long-expired services, which are exactly the ones
     * being renewed. The reviewer of a card receipt is warned about this (MoneyInFlight), but by then
     * the customer has already paid; the wallet rail took it with no warning at all.
     */
    public function test_a_renewal_for_a_service_deleted_since_takes_no_money(): void
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['account_id' => 987654, 'payment_back' => 'menu:services'],
        ]);

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);

        $this->assertSame(200000, (int) $this->buyer->fresh()->wallet_balance, 'paid to renew a service that no longer exists');
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertStringContainsString('دیگر وجود ندارد', $this->screenText());
        $this->assertButton('menu:services');
    }

    public function test_an_open_server_sells_as_before(): void
    {
        $order = $this->invoice();

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::BUYER);

        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }
}
