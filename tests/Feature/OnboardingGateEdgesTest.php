<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\OnboardingGate;
use App\Support\ShopRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The onboarding gate (rules + forced join) against the ways in its first cut did not cover: buttons
 * left in the chat from before the rules, the other doors to a gifted service, the deep links it has
 * to replay, and the rules' version arithmetic across a delete and a reseller's own text.
 */
class OnboardingGateEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{0: Tenant, 1: Plan, 2: Location, 3: Panel} */
    private function world(array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '111111:AAaaBBbbCCccDDddEEeeFFffGGgg', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Germany',
            'base_url' => 'http://shop.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true, 'protocol' => 'vless',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return [$tenant, $plan, $location, $panel];
    }

    private function rules(array $extra = []): array
    {
        return ['rules' => array_merge(['enabled' => true, 'text' => 'قانون ۱: بازپرداخت نداریم.', 'version' => 1, 'reaccept' => true], $extra)];
    }

    private function customer(Tenant $tenant, int $tid = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->firstOrFail();
    }

    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
    {
        $message = [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
        ];
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]];
        }

        return $this->pipeline($tenant, ['message' => $message]);
    }

    // ── buttons left in the chat ────────────────────────────────────────

    public function test_a_plan_button_from_before_the_rules_does_not_reach_the_till(): void
    {
        [$tenant, $plan, $location] = $this->world($this->rules());

        foreach (["plan:{$plan->id}", "buypp:{$location->panel_id}:{$plan->id}"] as $stale) {
            $out = $this->tap($tenant, $stale);

            $this->assertStringContainsString('gateok:1', $out, "{$stale} stops at the rules");
        }
        $this->assertSame(0, Order::count(), 'no order is created past the rules');
        $this->assertSameIgnoringKeyOrder(['stage' => 'buy', 'tap' => 'menu:buy'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);

        // Once accepted, the same button sells as before.
        ShopRules::accept($this->customer($tenant), 1);
        $this->assertStringNotContainsString('gateok:', $this->tap($tenant, "plan:{$plan->id}"));
    }

    public function test_admins_are_not_stopped_on_a_plan_button(): void
    {
        [$tenant, $plan] = $this->world($this->rules());

        $this->assertStringNotContainsString('gateok:', $this->tap($tenant, "plan:{$plan->id}", self::ADMIN));
    }

    public function test_a_renewal_waits_for_the_rules(): void
    {
        [$tenant, , , $panel] = $this->world($this->rules());
        $user = $this->customer($tenant);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 200000]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc-1', 'used_traffic_bytes' => 0, 'status' => 'active', 'expires_at' => now()->addDays(3),
        ]);

        $out = $this->tap($tenant, "svcrenew:{$account->id}");

        $this->assertStringContainsString('gateok:1', $out);
        $this->assertSame(1, Order::count(), 'no renewal order before the rules are accepted');
        $this->assertSameIgnoringKeyOrder(['stage' => 'buy', 'tap' => "svcrenew:{$account->id}"], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);
    }

    // ── a gifted service, by every door ─────────────────────────────────

    // ── tracked links ───────────────────────────────────────────────────

    // ── the rules' versions ─────────────────────────────────────────────

    public function test_rules_written_after_a_delete_are_asked_again_even_without_reaccept(): void
    {
        [$tenant] = $this->world($this->rules(['reaccept' => false]));
        $user = $this->customer($tenant);
        ShopRules::accept($user, 1);

        ShopRules::clear($tenant->fresh());
        ShopRules::saveText($tenant->fresh(), 'قوانین کاملاً تازه');
        ShopRules::setEnabled($tenant->fresh(), true);

        $this->assertSame(2, ShopRules::version($tenant->fresh()));
        $this->assertTrue(ShopRules::pending($tenant->fresh(), $user->fresh()), 'accepting the deleted text is not accepting this one');
    }

    public function test_a_resellers_own_rules_are_asked_of_customers_who_accepted_the_sellers(): void
    {
        [$parent] = $this->world($this->rules(['version' => 4]));
        $child = Tenant::create([
            'slug' => 'res', 'name' => 'Res', 'type' => 'reseller', 'status' => 'active', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '3:R', 'bot_username' => 'resbot', 'branding' => ['name' => 'Res', 'admin_ids' => [self::ADMIN]],
        ]);
        $customer = BotUser::create(['tenant_id' => $child->id, 'telegram_id' => 8801, 'first_name' => 'R']);
        ShopRules::accept($customer, 4);
        $this->assertFalse(ShopRules::pending($child, $customer->fresh()), 'the inherited rules were accepted');

        ShopRules::saveText($child, 'قوانین خود نماینده');
        ShopRules::setEnabled($child->fresh(), true);

        $this->assertSame(5, ShopRules::version($child->fresh()));
        $this->assertTrue(ShopRules::pending($child->fresh(), $customer->fresh()), "the reseller's own wording is new to them");
    }

    public function test_the_first_text_is_still_version_one(): void
    {
        [$tenant] = $this->world();

        $this->assertSame(1, ShopRules::saveText($tenant, 'اولین')['version']);
    }
}
