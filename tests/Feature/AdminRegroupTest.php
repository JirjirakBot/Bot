<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The admin panel regrouped by what the shop sells.
 *
 * Sellers, almost all of them, said the bot was too complicated to find anything in. A crawl of the
 * panel counted 539 screens; the root had 13 buttons and seven hubs named by kind of work, with VPN
 * and «خدمات مجازی» spread across all of them; the payments hub had 34 buttons, the plan card and the
 * panel card 28 each. These pin the shape that replaced it, so the walls do not grow back unnoticed.
 */
class AdminRegroupTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 8801;

    private Tenant $tenant;

    private Plan $plan;

    private Panel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'regroup', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:REGROUP', 'bot_username' => 'regroupbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://p.test',
            'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '۵۰ گیگ', 'duration_days' => 30,
            'data_limit_gb' => 50, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public', 'ip_limit' => 2,
        ]);
        $this->plan->locations()->attach($location->id, ['price_delta' => 0]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

        public function test_old_hub_buttons_open_the_hub_their_screens_moved_to(): void
    {
        $this->tap($this->tenant, 'admin:catalog', self::OWNER);
        $this->assertButton('admin:plans');
        $this->assertButton('admin:panels');

        $this->tap($this->tenant, 'admin:finance', self::OWNER);
        $this->assertButton('admin:payments');
        $this->assertButton('admin:refund');
    }

        public function test_payments_is_one_button_per_rail_and_each_rail_has_its_own_page(): void
    {
        $this->tap($this->tenant, 'admin:payments', self::OWNER);
        $callbacks = $this->callbacks();
        // One button per rail: 14, and 15 since «👛 کیف پول تلگرام» became a rail of its own (2.24.0),
        // 17 with Variza and CubePay, and 21 with IranPay, AbanGateway, CubePay crypto and the manual crypto rail.
        $this->assertLessThanOrEqual(21, count($callbacks), 'it was 34: '.implode(' ', $callbacks));
        $this->assertNotContains('admin:toggle:payment_card', $callbacks, 'the switch is on the rail page');
        $this->assertButton('payrail:card');
        $this->assertButton('admin:payrules');

        $this->tap($this->tenant, 'payrail:card', self::OWNER);
        $this->assertButton('admin:toggle:payment_card');
        $this->assertButton('admin:paycard');
        $this->assertButton('admin:payments');

        // Flipping it stays on the rail's page and shows the new state.
        $on = $this->tenant->switch('payment_card', true);
        $this->tap($this->tenant, 'admin:toggle:payment_card', self::OWNER);
        $this->assertSame(! $on, (bool) $this->tenant->fresh()->switch('payment_card', true));
        $this->assertButton('admin:toggle:payment_card');
        $this->assertStringContainsString($on ? 'خاموش' : 'روشن', $this->screenText());

        $this->tap($this->tenant, 'admin:payrules', self::OWNER);
        foreach (['admin:railorder', 'setval:gateway_after_n', 'admin:paytrust', 'admin:paymsg', 'admin:cashback', 'admin:railsurcharge'] as $cb) {
            $this->assertButton($cb);
        }
        $this->tap($this->tenant, 'admin:cashback', self::OWNER);
        $this->assertButton('admin:payrules', 'a rule returns to the rules page');
    }

    public function test_the_plan_card_keeps_the_weekly_edits_and_the_rest_is_one_tap_down(): void
    {
        $id = $this->plan->id;
        $this->tap($this->tenant, "aplan:{$id}", self::OWNER);
        $this->assertLessThanOrEqual(13, count($this->callbacks()), 'it was 28: '.implode(' ', $this->callbacks()));
        // Item 16: the device cap and the customer preview sit on the card (the wholesale price too,
        // on a shop that has resellers); the rest stays under «⚙️ تنظیمات پیشرفته».
        foreach (["pset:price:{$id}", "pset:gb:{$id}", "planloc:{$id}", "planadv:{$id}", "plandelask:{$id}", "pset:iplimit:{$id}", "planpreview:{$id}"] as $cb) {
            $this->assertButton($cb);
        }
        $this->assertNotContains("planfair:{$id}", $this->callbacks());

        $this->tap($this->tenant, "planadv:{$id}", self::OWNER);
        foreach (["planfair:{$id}", "planvis:{$id}", "planhold:{$id}", "pdtext:{$id}", "planusers:{$id}", "aplan:{$id}"] as $cb) {
            $this->assertButton($cb);
        }

        // A switch on the advanced page redraws that page, not the card it is no longer on.
        $this->tap($this->tenant, "planfair:{$id}", self::OWNER);
        $this->assertButton("planfair:{$id}");
        $this->assertStringContainsString('تنظیمات پیشرفتهٔ پلن', $this->screenText());
    }

    public function test_the_panel_card_keeps_the_server_and_its_sales_are_one_tap_down(): void
    {
        $id = $this->panel->id;
        $this->tap($this->tenant, "apanel:{$id}", self::OWNER);
        $this->assertLessThanOrEqual(16, count($this->callbacks()), 'it was 28: '.implode(' ', $this->callbacks()));
        // Item 17: the two add-on prices and the trial quota sit on the card itself.
        foreach (["paneltest:{$id}", "panelloc:{$id}", "panelsale:{$id}", "apaneladv:{$id}", "paneldelask:{$id}", "peset:pergb:{$id}", "peset:perday:{$id}", "attpq:{$id}"] as $cb) {
            $this->assertButton($cb);
        }
        $this->assertNotContains("panelxgb:{$id}", $this->callbacks());

        $this->tap($this->tenant, "panelsale:{$id}", self::OWNER);
        foreach (["panelxgb:{$id}", "panelnorenew:{$id}", "ptrlist:{$id}", "paneldisp:{$id}", "apanel:{$id}"] as $cb) {
            $this->assertButton($cb);
        }

        $this->tap($this->tenant, "panelxgb:{$id}", self::OWNER);
        $this->assertFalse($this->panel->fresh()->sellsExtraGb());
        $this->assertButton("panelxgb:{$id}", 'the switch redraws the page it is on');
        $this->assertStringContainsString('فروش و هزینهٔ سرور', $this->screenText());
    }
}
