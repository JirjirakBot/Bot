<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * The order-form callbacks (`sfskip:`, `sfme:`, `sfpick:`, `sfback:`) carry a plan id and end by
 * minting an order. Callback data is attacker-controlled, so they must refuse exactly what the shelf
 * entry (`buyprod:`) refuses: a closed shop, a plan that is not a ready product, one reserved for
 * resellers, one the shop hid from its catalogue.
 */
class ServiceFormEntryGatesTest extends TestCase
{
    use RefreshDatabase;

    private static int $updateId = 5000;

    private const BUYER = 8802;

    private function shop(array $switches = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'sfg'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SFG'.uniqid(), 'bot_username' => 'sfgbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [8801]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true, 'kind' => 'product']);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'price_retail' => 500_000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'kind' => 'product',
        ], $attrs));
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'CODE']);

        return $plan;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $from = ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Ali'];
        $bot->processUpdate($hydrator->hydrate(['update_id' => ++self::$updateId, 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $from,
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::BUYER, 'type' => 'private'], 'from' => $from],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= (string) $call['request']->getBody();
            }
        }

        return $out;
    }

    public function test_the_control_a_public_product_still_sells_through_the_form_callbacks(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant);

        $this->tap($tenant, "sfskip:{$plan->id}");

        $this->assertSame(1, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_forged_form_callback_cannot_mint_an_order_while_sales_are_closed(): void
    {
        $tenant = $this->shop(['sales' => false]);
        $plan = $this->plan($tenant);

        foreach (["sfskip:{$plan->id}", "sfme:{$plan->id}", "sfpick:{$plan->id}:0", "sfback:{$plan->id}"] as $data) {
            $this->tap($tenant, $data);
        }

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_forged_form_callback_cannot_sell_a_server_plan_or_a_reseller_only_one(): void
    {
        $tenant = $this->shop();
        $vpn = $this->plan($tenant, ['is_manual' => false, 'kind' => 'vpn']);
        $reserved = $this->plan($tenant, ['visibility' => 'reseller_only']);
        $off = $this->plan($tenant, ['is_active' => false]);

        foreach ([$vpn, $reserved, $off] as $plan) {
            $this->tap($tenant, "sfskip:{$plan->id}");
        }

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }
}
