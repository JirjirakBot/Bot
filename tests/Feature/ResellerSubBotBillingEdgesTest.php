<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\WalletService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Wholesale billing of sales made inside a reseller's white-label sub-bot, in the shapes a plain
 * «one plan, one config» sale does not exercise. Every sale runs inside the sub-bot's TenantContext,
 * as the webhook runs it.
 */
class ResellerSubBotBillingEdgesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $parent;

    private Tenant $sub;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        Queue::fake();

        $this->parent = Tenant::create([
            'slug' => 'parent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PARENT', 'branding' => ['admin_ids' => [900]],
        ]);
        $agent = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => 7777, 'role' => 'reseller']);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->parent->id, 'bot_user_id' => $agent->id, 'status' => 'active',
            'tier' => 'normal', 'discount_percent' => 25, 'credit' => 1_000_000,
        ]);
        $this->sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->parent->id, 'reseller_id' => $this->reseller->id,
            'currency' => 'IRT', 'bot_token' => '1:SUB',
        ]);
        $this->reseller->forceFill(['tenant_id' => $this->sub->id])->save();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{0:Plan,1:Location} */
    private function catalogue(int $price = 200000): array
    {
        $panel = Panel::create([
            'tenant_id' => $this->parent->id, 'type' => '3x-ui', 'name' => 'Srv', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->parent->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $this->parent->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->parent->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        return [$plan, $location];
    }

    private function inSub(callable $fn): mixed
    {
        return TenantContext::for($this->sub, $fn);
    }

    /** A plan whose level price would pass its retail price bills the reseller at most retail. */
    public function test_a_plan_sale_never_bills_the_reseller_more_than_its_retail_price(): void
    {
        [$plan, $location] = $this->catalogue(200000);
        $level = ResellerLevel::create(['tenant_id' => $this->parent->id, 'name' => 'گران', 'price_per_gb' => 5000]);
        $this->reseller->update(['price_level_id' => $level->id]);

        $order = $this->inSub(function () use ($plan, $location) {
            $buyer = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 6004]);
            app(WalletService::class)->credit($buyer, 2_000_000, 'adjustment', 'opening balance');
            $order = app(OrderService::class)->createNew($buyer, $plan, $location);
            $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
            app(OrderService::class)->markPaid($order->fresh());

            return $order->fresh();
        });

        $this->assertSame(200000, (int) $order->amount);
        $this->assertSame(200000, (int) $order->meta['reseller_cost'], 'not 50 × 5 000 = 250 000');
    }
}
