<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The buy path, from a customer's side.
 *
 * CommerceTest covers what happens after the money arrives — provisioning, renewals, refunds, the
 * pricing arithmetic — with 44 tests and almost no screens. This is the other half: the pickers a
 * customer walks, and what the CONFIRM step accepts.
 *
 * That distinction is the point. Every picker here filters carefully — active plans, visible
 * categories, sellable locations, the right audience — and a filtered list is only a suggestion. The
 * id that reaches `confirm` comes from callback data in a message that may be hours old, or from
 * anyone willing to send a callback the bot never drew.
 */
class PurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    private int $people = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'C',
        ]);
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p'.$this->shops.'-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true,
        ], $attrs));
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0],
        );

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
    }

    private function tap(Tenant $tenant, string $data, BotUser $as): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $as->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $as->telegram_id, 'type' => 'private'],
                    'from' => ['id' => $as->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the pickers filter ──────────────────────────────────────────────

    public function test_an_inactive_plan_is_not_offered(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $live = $this->plan($tenant, ['name' => 'LIVE']);
        $retired = $this->plan($tenant, ['name' => 'RETIRED', 'is_active' => false]);
        $live->locations()->attach($node->id);
        $retired->locations()->attach($node->id);

        $body = $this->tap($tenant, "buypc:{$node->panel_id}:{$live->category_id}", $this->customer($tenant));

        $this->assertStringContainsString('LIVE', $body);
        $this->assertStringNotContainsString('RETIRED', $body);
    }

    public function test_a_reseller_only_plan_is_hidden_from_a_retail_customer(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $public = $this->plan($tenant, ['name' => 'PUBLIC']);
        $trade = $this->plan($tenant, ['name' => 'TRADE', 'visibility' => 'reseller_only']);
        $public->locations()->attach($node->id);
        $trade->locations()->attach($node->id);

        $body = $this->tap($tenant, "buypc:{$node->panel_id}:{$public->category_id}", $this->customer($tenant));

        $this->assertStringContainsString('PUBLIC', $body);
        $this->assertStringNotContainsString('TRADE', $body);
    }

    public function test_an_active_reseller_does_see_the_trade_plan(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $trade = $this->plan($tenant, ['name' => 'TRADE', 'visibility' => 'reseller_only']);
        $trade->locations()->attach($node->id);
        $buyer = $this->customer($tenant);
        Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 20,
        ]);

        $this->assertStringContainsString('TRADE', $this->tap($tenant, "buypc:{$node->panel_id}:{$trade->category_id}", $buyer));
    }

    // ── …and the confirm step must not simply trust an id ───────────────

    public function test_a_retired_plan_cannot_be_bought_from_a_stale_message(): void
    {
        // The list is filtered; the callback in a message from yesterday is not. A customer who
        // still has the old keyboard open — or anyone willing to send the callback — reaches confirm
        // directly, and confirm is where an order gets created at a price.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $retired = $this->plan($tenant, ['name' => 'RETIRED', 'is_active' => false]);
        $retired->locations()->attach($node->id);

        $this->tap($tenant, "buypp:{$node->panel_id}:{$retired->id}", $this->customer($tenant));

        $this->assertSame(0, Order::count(), 'a withdrawn product must not still be purchasable');
    }

    public function test_a_retail_customer_cannot_buy_a_reseller_only_plan_directly(): void
    {
        // Reseller pricing is wholesale. Reaching it from a retail account is buying at trade price.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $trade = $this->plan($tenant, ['name' => 'TRADE', 'visibility' => 'reseller_only']);
        $trade->locations()->attach($node->id);

        $this->tap($tenant, "buypp:{$node->panel_id}:{$trade->id}", $this->customer($tenant));

        $this->assertSame(0, Order::count());
    }

    public function test_a_location_that_is_closed_for_sales_cannot_be_bought(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['sale_enabled' => false]);
        $plan = $this->plan($tenant);
        $plan->locations()->attach($node->id);

        $this->tap($tenant, "buypp:{$node->panel_id}:{$plan->id}", $this->customer($tenant));

        $this->assertSame(0, Order::count());
    }

    public function test_a_location_on_a_disabled_panel_cannot_be_bought(): void
    {
        // The picker learned this; the confirm step has to know it too, or «disable the panel to stop
        // new sales» is still only half true.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, ['status' => 'disabled']));
        $plan = $this->plan($tenant);
        $plan->locations()->attach($node->id);

        $this->tap($tenant, "buypp:{$node->panel_id}:{$plan->id}", $this->customer($tenant));

        $this->assertSame(0, Order::count());
    }

    public function test_a_server_that_does_not_serve_this_plan_cannot_be_paired_with_it(): void
    {
        // Nothing in the UI offers this pairing, and the price comes from the plan — so a cheap plan
        // pointed at a premium server is a premium service at the cheap plan's price. LocationSelector
        // only ever considers `$plan->locations`, so the order would then provision somewhere else
        // entirely or fail after payment.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $sold = $this->node($panel, ['name' => 'SOLD-HERE']);
        $elsewhere = $this->node($this->panel($tenant), ['name' => 'NOT-FOR-THIS-PLAN']);
        $plan = $this->plan($tenant);
        $plan->locations()->attach($sold->id);

        $this->tap($tenant, "buypp:{$elsewhere->panel_id}:{$plan->id}", $this->customer($tenant));

        $this->assertSame(0, Order::count());
    }

    public function test_another_shops_plan_cannot_be_bought(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $node = $this->node($this->panel($theirs));
        $plan = $this->plan($theirs);
        $plan->locations()->attach($node->id);

        $this->tap($mine, "buypp:{$node->panel_id}:{$plan->id}", $this->customer($mine));

        $this->assertSame(0, Order::count());
    }

    // ── what a good purchase does ───────────────────────────────────────

    public function test_a_legitimate_choice_creates_an_invoice_at_the_listed_price(): void
    {
        // The other side of every refusal above: the ordinary path still works, and the figure on the
        // invoice is the one the customer was shown.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $plan = $this->plan($tenant, ['price_retail' => 200000]);
        $plan->locations()->attach($node->id);

        $buyer = $this->customer($tenant);
        // The order is created by the location tap; the invoice follows the «نام اشتراک» step, which
        // is skippable — see ServiceNamingTest for the naming itself.
        $this->tap($tenant, "buypp:{$node->panel_id}:{$plan->id}", $buyer);

        $order = Order::first();
        $this->assertNotNull($order);
        $this->assertSame(200000, (int) $order->amount);
        $this->assertSame($node->id, (int) ($order->meta['location_id'] ?? 0));

        $body = $this->tap($tenant, "svcnm:{$order->id}:skip", $buyer);
        $this->assertStringContainsString('200,000', $body, 'and the invoice states it');
    }

    public function test_a_reseller_is_invoiced_at_their_discount(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $plan = $this->plan($tenant, ['price_retail' => 200000]);
        $plan->locations()->attach($node->id);
        $buyer = $this->customer($tenant);
        Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 25,
        ]);

        $this->tap($tenant, "buypp:{$node->panel_id}:{$plan->id}", $buyer);

        $this->assertSame(150000, (int) Order::first()->amount);
    }

        public function test_the_sales_switch_closes_the_shop_door(): void
    {
        $tenant = $this->shop();
        $this->node($this->panel($tenant));
        $tenant->update(['switches' => ['sales' => false]]);

        $body = $this->tap($tenant->fresh(), 'menu:buy', $this->customer($tenant));

        $this->assertStringContainsString('غیرفعال', $body);
    }

    public function test_a_stale_buy_button_is_covered_by_the_sales_gate_too(): void
    {
        // The door above is only the menu. A customer holding a keyboard from before the shop closed
        // taps `loc:…` directly, and THAT is stopped in middleware rather than here — which is why
        // this asserts membership of the guarded prefix list rather than driving the callback.
        // (This harness calls processUpdate() directly, so no middleware runs in it at all;
        // WebhookControllerTest owns the proof that the middleware is attached and fires.)
        $guarded = new \ReflectionMethod(BotHandlers::class, 'isSalesCallback');

        $this->assertTrue($guarded->invoke(null, 'buypp:1:2'), 'the confirm step is a sales callback');
        $this->assertTrue($guarded->invoke(null, 'buyprod:1'), 'and so is a ready product');
        $this->assertTrue($guarded->invoke(null, 'plan:1'), 'an old button of the removed route is still held by the sales switch');
        $this->assertTrue($guarded->invoke(null, 'menu:buy'));
        $this->assertFalse($guarded->invoke(null, 'menu:support'), 'and support is not gated by sales');
    }
}
