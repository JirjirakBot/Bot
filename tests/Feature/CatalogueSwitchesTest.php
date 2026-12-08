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
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The per-plan and per-server switches that write, and had no test.
 *
 * Four of them, and each one decides something a customer then sees or pays for:
 *
 *   🔌 پروتکل‌ها          which protocols a plan is built on — and the guard that a plan cannot be
 *                        left with none, which would sell a service nothing can connect to
 *   ➕ فروش حجم اضافه     whether THIS server sells add-ons, which is the documented fix for the
 *                        «unlimited product, cheap extra days» leak
 *   🔄 تمدید              a server that no longer extends an account, so the renew button has to go
 *   💵 قیمت هر گیگ سرور   the per-server rate that overrides the shop's, which FeatureBook advertises
 *                        as the way to price one node above the rest
 *
 * All four are one tap with no confirmation — correctly, they are reversible — which is exactly why
 * nothing noticed they were untested: a wrong one looks like nothing happening.
 */
class CatalogueSwitchesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9001;

    private const CUSTOMER = 9002;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "sw{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SW{$n}", 'bot_username' => "swbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۳۰ گیگ',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 100000,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
            'protocols' => ['vless'],
        ], $attrs));
    }

    /** A live service on $panel, so the customer card can be read back. */
    private function service(Tenant $tenant, Panel $panel): Account
    {
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── 🔌 protocols ────────────────────────────────────────────────────

    public function test_the_picker_ticks_what_the_plan_is_built_on(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['protocols' => ['vless', 'trojan']]);

        $body = $this->tap($tenant, "planproto:{$plan->id}");

        $this->assertStringContainsString('✅ vless', $body);
        $this->assertStringContainsString('✅ trojan', $body);
        $this->assertStringContainsString('⬜️ vmess', $body);
    }

    public function test_a_protocol_toggles_on_and_off(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['protocols' => ['vless']]);

        $this->tap($tenant, "planprotot:{$plan->id}:vmess");
        $this->assertSame(['vless', 'vmess'], $plan->fresh()->protocols);

        $this->tap($tenant, "planprotot:{$plan->id}:vmess");
        $this->assertSame(['vless'], $plan->fresh()->protocols);
    }

    /**
     * A plan with no protocol is a plan nothing can connect to.
     *
     * The last tick is refused rather than silently kept, so the operator finds out on the screen
     * instead of from a customer whose config was built on nothing.
     */
    public function test_the_last_protocol_cannot_be_turned_off(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['protocols' => ['vless']]);

        $body = $this->tap($tenant, "planprotot:{$plan->id}:vless");

        $this->assertSame(['vless'], $plan->fresh()->protocols);
        $this->assertStringContainsString('حداقل یک پروتکل', $body);
    }

    public function test_an_unknown_protocol_is_ignored_rather_than_stored(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['protocols' => ['vless']]);

        $this->tap($tenant, "planprotot:{$plan->id}:nonsense");

        $this->assertSame(['vless'], $plan->fresh()->protocols);
    }

    public function test_a_customer_cannot_change_a_plans_protocols(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['protocols' => ['vless']]);

        $this->tap($tenant, "planprotot:{$plan->id}:vmess", from: self::CUSTOMER);

        $this->assertSame(['vless'], $plan->fresh()->protocols);
    }

    // ── ➕ / 📅 whether THIS server sells add-ons ───────────────────────

    public function test_both_add_ons_are_sold_until_the_server_says_otherwise(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->assertTrue($panel->sellsExtraGb());
        $this->assertTrue($panel->sellsExtraDays());
    }

    public function test_closing_extra_volume_on_a_server_takes_the_button_off_its_services(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->service($tenant, $panel);

        $this->assertStringContainsString("svctraffic:{$account->id}", $this->tap($tenant, "svc:{$account->id}", from: self::CUSTOMER));

        $this->tap($tenant, "panelxgb:{$panel->id}");

        $this->assertFalse($panel->fresh()->sellsExtraGb());
        $card = $this->tap($tenant, "svc:{$account->id}", from: self::CUSTOMER);
        $this->assertStringNotContainsString("svctraffic:{$account->id}", $card);
        $this->assertStringContainsString("svcrenew:{$account->id}", $card, 'renewal is the whole offer, which is what closing add-ons asks for');
    }

    public function test_each_switch_closes_only_its_own_add_on(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->service($tenant, $panel);

        $this->tap($tenant, "panelxday:{$panel->id}");

        $this->assertTrue($panel->fresh()->sellsExtraGb());
        $this->assertFalse($panel->fresh()->sellsExtraDays());
        $card = $this->tap($tenant, "svc:{$account->id}", from: self::CUSTOMER);
        $this->assertStringContainsString("svctraffic:{$account->id}", $card);
        $this->assertStringNotContainsString("svcaddtime:{$account->id}", $card);
    }

    public function test_the_switches_flip_back(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelxgb:{$panel->id}");
        $this->assertFalse($panel->fresh()->sellsExtraGb());

        $this->tap($tenant, "panelxgb:{$panel->id}");
        $this->assertTrue($panel->fresh()->sellsExtraGb());
    }

    public function test_a_customer_cannot_flip_a_servers_add_on_switches(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelxgb:{$panel->id}", from: self::CUSTOMER);

        $this->assertTrue($panel->fresh()->sellsExtraGb());
    }

    // ── 🔄 a server that no longer extends an account ──────────────────

    public function test_closing_renewal_on_a_server_removes_the_renew_button(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->service($tenant, $panel);

        $this->assertStringContainsString("svcrenew:{$account->id}", $this->tap($tenant, "svc:{$account->id}", from: self::CUSTOMER));

        $this->tap($tenant, "panelnorenew:{$panel->id}");

        $this->assertFalse($panel->fresh()->allowsRenew());
        $this->assertStringNotContainsString("svcrenew:{$account->id}", $this->tap($tenant, "svc:{$account->id}", from: self::CUSTOMER));
    }

    public function test_a_customer_cannot_close_renewal_on_a_server(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelnorenew:{$panel->id}", from: self::CUSTOMER);

        $this->assertTrue($panel->fresh()->allowsRenew());
    }

    // ── 💵 the per-server rate that beats the shop's ───────────────────

    public function test_a_servers_own_gigabyte_price_overrides_the_shops(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $panel = $this->panel($tenant);
        $account = $this->service($tenant, $panel);

        // The screen quotes the RATE, and the customer picks a size under it.
        $this->assertStringContainsString('قیمت هر گیگ: 5,000 تومان', $this->tap($tenant, "svctraffic:{$account->id}", from: self::CUSTOMER));

        $this->tap($tenant, "peset:pergb:{$panel->id}");
        $this->type($tenant, '9000');

        $this->assertSame(9000, (int) $panel->fresh()->price_per_gb);
        // The server's own number wins over the shop's — which is what FeatureBook says this is for.
        $this->assertStringContainsString('قیمت هر گیگ: 9,000 تومان', $this->tap($tenant, "svctraffic:{$account->id}", from: self::CUSTOMER));
    }

    public function test_clearing_a_servers_rate_puts_it_back_on_the_shops(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $panel = $this->panel($tenant, ['price_per_gb' => 9000]);
        $account = $this->service($tenant, $panel);

        $this->tap($tenant, "peset:pergb:{$panel->id}");
        $this->type($tenant, '-');

        $this->assertNull($panel->fresh()->price_per_gb, 'empty means «follow the shop», not «free»');
        $this->assertStringContainsString('قیمت هر گیگ: 5,000 تومان', $this->tap($tenant, "svctraffic:{$account->id}", from: self::CUSTOMER));
    }

    public function test_a_servers_own_day_price_overrides_the_shops(): void
    {
        $tenant = $this->shop(['price_per_day' => 1000]);
        $panel = $this->panel($tenant);
        $account = $this->service($tenant, $panel);

        $this->tap($tenant, "peset:perday:{$panel->id}");
        $this->type($tenant, '2500');

        $this->assertSame(2500, (int) $panel->fresh()->price_per_day);
        // The server's rate, where the shop's would have quoted 1,000.
        $this->assertStringContainsString('قیمت هر روز: 2,500 تومان', $this->tap($tenant, "svcaddtime:{$account->id}", from: self::CUSTOMER));
    }

    public function test_a_customer_cannot_set_a_servers_rate(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "peset:pergb:{$panel->id}", from: self::CUSTOMER);
        $this->type($tenant, '1', from: self::CUSTOMER);

        $this->assertNull($panel->fresh()->price_per_gb);
    }

    // ── none of it crosses a shop ──────────────────────────────────────

    public function test_none_of_these_switches_reach_another_shops_server_or_plan(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $panel = $this->panel($other);
        $plan = $this->plan($other, ['protocols' => ['vless']]);

        foreach (["panelxgb:{$panel->id}", "panelnorenew:{$panel->id}", "planprotot:{$plan->id}:vmess"] as $data) {
            $this->tap($mine, $data);
        }

        $this->assertTrue($panel->fresh()->sellsExtraGb());
        $this->assertTrue($panel->fresh()->allowsRenew());
        $this->assertSame(['vless'], $plan->fresh()->protocols);
    }

    /** A location the shop does not sell is not part of any of this — the plan link is. */
    public function test_a_plan_keeps_its_locations_through_a_protocol_change(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, ['protocols' => ['vless']]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $this->tap($tenant, "planprotot:{$plan->id}:vmess");

        $this->assertSame(1, $plan->fresh()->locations()->count());
    }
}
