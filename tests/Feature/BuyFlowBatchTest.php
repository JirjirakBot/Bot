<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\BuyScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\CustomServiceName;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Four buy-flow features: single-option screens skipped, a per-panel allow-list, a per-panel colour
 * for «سرویس دلخواه», and the wallet-shortfall («پرداخت ترکیبی») setting.
 */
class BuyFlowBatchTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 7001;

    private const OTHER = 7002;

    private Tenant $tenant;

    private Panel $panel;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create([
            'slug' => 'bfb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BFB', 'bot_username' => 'bfbbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        foreach ([self::ADMIN => 'A', self::CUSTOMER => 'C', self::OTHER => 'O'] as $id => $name) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => $name, 'username' => $id === self::CUSTOMER ? 'cust' : null]);
        }
        $this->panel = $this->panel('Germany');
        $this->cat = $this->category('c');
        $this->plan($this->cat, $this->panel);
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => $name,
            'base_url' => 'http://'.$name.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function category(string $name): Category
    {
        return Category::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
    }

    private function plan(Category $cat, Panel $panel, int $price = 200000): Plan
    {
        $loc = Location::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'L'.$panel->id],
            ['external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless'],
        );
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'P'.random_int(1, 9999),
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function pipeline(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        return $this->pipeline(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => ['message_id' => 1, 'date' => 1000, 'text' => 's', 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X']],
        ]]);
    }

    private function say(string $text, int $from = self::ADMIN): string
    {
        return $this->pipeline(['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function setSwitch(string $key, bool $on): void
    {
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], [$key => $on])]);
    }

    // ── 1. single-option screens ───────────────────────────────────────────────────────

    public function test_one_server_one_category_goes_straight_to_the_plans_and_back_goes_home(): void
    {
        $out = $this->tap('menu:buy');

        $this->assertStringContainsString("buypp:{$this->panel->id}:", $out, 'the plan list is drawn');
        $this->assertStringNotContainsString("buyp:{$this->panel->id}", $out, 'the one-server menu was skipped');
        $this->assertStringNotContainsString('buypc:', $out, 'and so was the one-category menu');
        // «بازگشت» must skip them too — back to the server would draw the category menu, which skips forward again.
        $this->assertStringContainsString('"callback_data":"menu:main"', $out);
        $this->assertStringNotContainsString('"callback_data":"menu:buy"', $out);
    }

    public function test_the_switch_off_draws_every_menu_as_before(): void
    {
        $this->setSwitch(BuyScreen::AUTO_SKIP_SWITCH, false);

        $this->assertStringContainsString("buyp:{$this->panel->id}", $this->tap('menu:buy'));
        $cats = $this->tap("buyp:{$this->panel->id}");
        $this->assertStringContainsString("buypc:{$this->panel->id}:{$this->cat->id}", $cats);
        $this->assertStringContainsString('"callback_data":"menu:buy"', $cats);
    }

    public function test_one_server_with_two_categories_skips_only_the_server_menu(): void
    {
        $second = $this->category('d');
        $this->plan($second, $this->panel);

        $out = $this->tap('menu:buy');
        $this->assertStringContainsString("buypc:{$this->panel->id}:{$this->cat->id}", $out, 'the category menu is drawn');
        $this->assertStringContainsString('"callback_data":"menu:main"', $out, 'its back skips the skipped server menu');

        // The plan list of a drawn category menu goes back to it, as ever.
        $plans = $this->tap("buypc:{$this->panel->id}:{$this->cat->id}");
        $this->assertStringContainsString('"callback_data":"buyp:'.$this->panel->id.'"', $plans);
    }

    public function test_two_servers_are_asked_and_a_server_with_one_category_skips_to_its_plans(): void
    {
        $de = $this->panel('Netherlands');
        $this->plan($this->cat, $de);

        $root = $this->tap('menu:buy');
        $this->assertStringContainsString("buyp:{$this->panel->id}", $root);
        $this->assertStringContainsString("buyp:{$de->id}", $root);

        $plans = $this->tap("buyp:{$de->id}");
        $this->assertStringContainsString("buypp:{$de->id}:", $plans);
        $this->assertStringContainsString('"callback_data":"menu:buy"', $plans, 'back to the root, which IS drawn');
    }

    public function test_a_custom_service_button_keeps_the_menu_of_one(): void
    {
        $this->setSwitch('custom_service', true);

        $out = $this->tap('menu:buy');

        $this->assertStringContainsString('custom:start', $out);
        $this->assertStringContainsString("buyp:{$this->panel->id}", $out, 'the extra button means the menu is not a menu of one');
    }

    public function test_a_customer_cannot_use_the_allow_list_screens(): void
    {
        $this->tap("pallow:{$this->panel->id}", self::CUSTOMER);
        $this->tap("pallowadd:{$this->panel->id}", self::CUSTOMER);
        $this->assertNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? null);
    }

    // ── 3. per-panel «سرویس دلخواه» colour ─────────────────────────────────────────────

    public function test_a_panels_own_colour_overrides_the_shops_and_reset_follows_the_shop_again(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, [CustomServiceName::STYLE_KEY => 'primary'])]);
        $tenant = $this->tenant->fresh();

        $this->assertSame('primary', CustomServiceName::style($tenant, $this->panel));

        $this->tap("pcscs:danger:{$this->panel->id}", self::ADMIN);
        $this->assertSame('danger', CustomServiceName::style($tenant, $this->panel->fresh()));
        $this->assertSame('primary', CustomServiceName::style($tenant), 'the shop-wide colour is untouched');

        $this->tap("pcscs:none:{$this->panel->id}", self::ADMIN);
        $this->assertNull(CustomServiceName::style($tenant, $this->panel->fresh()), 'an explicit «بدون رنگ» beats the shop colour');

        $this->tap("pcscs:shop:{$this->panel->id}", self::ADMIN);
        $this->assertSame('primary', CustomServiceName::style($tenant, $this->panel->fresh()));
        $this->assertArrayNotHasKey(CustomServiceName::PANEL_STYLE_KEY, $this->panel->fresh()->meta ?? []);

        $this->assertStringContainsString("pcsc:{$this->panel->id}", $this->tap("panelsale:{$this->panel->id}", self::ADMIN));
        $this->assertStringContainsString('پیش‌فرض فروشگاه', $this->tap("pcsc:{$this->panel->id}", self::ADMIN));
    }

    public function test_the_custom_button_on_a_servers_plan_list_wears_that_servers_colour(): void
    {
        $this->setSwitch('custom_service', true);
        $this->tap("pcscs:success:{$this->panel->id}", self::ADMIN);
        $plan = $this->panel->locations()->first()->plans()->first();

        $out = $this->tap("buypc:{$this->panel->id}:{$plan->category_id}");

        $this->assertMatchesRegularExpression('/"callback_data":"custom:loc:\d+"[^}]*"style":"success"|"style":"success"[^}]*"callback_data":"custom:loc:\d+"/', $out);
    }

    public function test_the_colour_screen_refuses_a_forged_colour(): void
    {
        $this->tap("pcscs:neon:{$this->panel->id}", self::ADMIN);
        $this->assertArrayNotHasKey(CustomServiceName::PANEL_STYLE_KEY, $this->panel->fresh()->meta ?? []);
    }

    // ── 4. wallet-shortfall setting ────────────────────────────────────────────────────

    private function shortOrder(): Order
    {
        $user = BotUser::where('telegram_id', self::CUSTOMER)->first();
        app(WalletService::class)->credit($user, 40000, 'adjustment', 'test');

        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan($this->cat, $this->panel, 100000)->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
    }

    public function test_hybrid_off_removes_the_offer_and_refuses_an_old_button(): void
    {
        $order = $this->shortOrder();
        $this->assertStringContainsString("hybrid:{$order->id}", $this->tap("wconfirm:{$order->id}"));

        $this->tap('admin:toggle:'.PaymentKeyboard::HYBRID_SWITCH, self::ADMIN);

        $this->assertStringNotContainsString('hybrid:', $this->tap("wconfirm:{$order->id}"));
        $this->tap("hybrid:{$order->id}");
        $this->assertNull(Order::where('meta->hybrid', true)->first(), 'the stale button raised nothing');
    }

    public function test_hybrid_shows_only_the_rails_the_shop_allowed_and_refuses_the_others_on_the_tap(): void
    {
        $this->tenant->update(['payment_config' => ['gateway' => ['merchant_id' => 'm'], 'nowpay' => ['api_key' => 'k']], 'branding' => array_merge($this->tenant->branding, [PaymentKeyboard::HYBRID_RAILS_KEY => ['gateway']])]);
        $order = $this->shortOrder();

        $out = $this->tap("hybrid:{$order->id}");
        $topup = Order::where('meta->hybrid', true)->firstOrFail();

        $this->assertStringContainsString("pay:{$topup->id}:gateway", $out);
        $this->assertStringNotContainsString("pay:{$topup->id}:nowpay", $out);

        // An old button for the hidden rail is refused server-side — no payment row is created.
        $refused = $this->tap("pay:{$topup->id}:nowpay");
        $this->assertStringContainsString('برای پرداخت ترکیبی فعال نیست', $refused);
        $this->assertSame(0, $topup->payments()->count());

        // The same rail on an ORDINARY order is untouched by the setting.
        $this->assertTrue(PaymentKeyboard::hybridAllows($this->tenant->fresh(), $order, 'nowpay'));
        $this->assertFalse(PaymentKeyboard::hybridAllows($this->tenant->fresh(), $topup, 'nowpay'));
        $this->assertTrue(PaymentKeyboard::hybridAllows($this->tenant->fresh(), $topup, 'gateway'));
    }

    public function test_the_hybrid_settings_screen_toggles_rails_and_resets(): void
    {
        $this->tenant->update(['payment_config' => ['gateway' => ['merchant_id' => 'm'], 'card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'x']]]]]);
        $this->assertStringContainsString('admin:hybrid', $this->tap('admin:payrules', self::ADMIN));
        $this->assertStringContainsString('hybridrail:card', $this->tap('admin:hybrid', self::ADMIN));

        $this->tap('hybridrail:card', self::ADMIN);
        $saved = $this->tenant->fresh()->branding[PaymentKeyboard::HYBRID_RAILS_KEY] ?? null;
        $this->assertIsArray($saved);
        $this->assertNotContains('card', $saved);
        $this->assertContains('gateway', $saved);

        $this->tap('hybridall', self::ADMIN);
        $this->assertArrayNotHasKey(PaymentKeyboard::HYBRID_RAILS_KEY, $this->tenant->fresh()->branding);

        // Un-ticking the last rail the shop has switched on is refused — never an allow-list that hides every rail.
        $this->tenant->update(['switches' => array_fill_keys(['payment_card', 'payment_customgw', 'payment_crypto', 'payment_nowpay', 'payment_plisio', 'payment_hooshpay', 'payment_tonpays', 'payment_cryptowallet', 'payment_coinpay', 'payment_stars'], false)]);
        $this->tap('hybridrail:gateway', self::ADMIN);
        $this->assertSame([], PaymentKeyboard::hybridRails($this->tenant->fresh()), 'still unrestricted: the only rail cannot be removed');
    }
}
