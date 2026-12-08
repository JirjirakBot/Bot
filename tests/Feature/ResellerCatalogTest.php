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
use App\Support\ResellerCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «مخفی کردن محصول توسط نماینده» and «ترتیب نمایش» in a reseller's own sub-bot. */
class ResellerCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const RESELLER = 7600;

    private const CUSTOMER = 7601;

    private Tenant $shop;

    private Tenant $sub;

    private Panel $panel;

    private Category $category;

    private Plan $a;

    private Plan $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Tenant::create([
            'slug' => 'rcs', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RCS', 'bot_username' => 'rcsbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [7500]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $person = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'rcs-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'bot_token' => '2:RCSS', 'bot_username' => 'rcssubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]], 'switches' => ['bot' => true, 'sales' => true],
        ]);
        Reseller::create(['bot_user_id' => $person->id, 'parent_tenant_id' => $this->shop->id, 'tenant_id' => $this->sub->id, 'tier' => 'normal', 'credit' => 0, 'status' => 'active']);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $this->panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://de.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $node = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $this->panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true]);
        $this->category = Category::create(['tenant_id' => $this->shop->id, 'name' => 'ماهانه', 'is_visible' => true]);
        foreach (['a' => 'Alpha', 'b' => 'Beta'] as $k => $name) {
            $this->{$k} = Plan::create([
                'tenant_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => $name,
                'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $this->{$k}->locations()->sync([$node->id => ['price_delta' => 0]]);
        }
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function planList(Tenant $tenant): string
    {
        return $this->tap($tenant, "buypc:{$this->panel->id}:{$this->category->id}", self::CUSTOMER);
    }

    public function test_a_product_the_reseller_hides_is_not_sold_in_their_bot_and_still_is_in_the_shop(): void
    {
        $this->tap($this->sub, 'rcat:p:0', self::RESELLER);
        $this->tap($this->sub, "rcath:{$this->a->id}:0", self::RESELLER);

        $this->assertTrue(ResellerCatalog::isHidden($this->sub->fresh(), (int) $this->a->id));
        $this->assertStringNotContainsString('Alpha', $this->planList($this->sub->fresh()));
        $this->assertStringContainsString('Beta', $this->planList($this->sub->fresh()));
        $this->assertStringContainsString('Alpha', $this->planList($this->shop), 'the shop and other resellers are untouched');
        $this->assertStringContainsString('پلن نامعتبر است', $this->tap($this->sub->fresh(), "buypp:{$this->panel->id}:{$this->a->id}", self::CUSTOMER), 'an old button cannot reach it');
    }

    public function test_the_reseller_orders_their_products(): void
    {
        $this->assertLessThan(strpos($this->planList($this->sub), 'Beta'), strpos($this->planList($this->sub), 'Alpha'), "the shop's order by default");

        $this->tap($this->sub, "rcatm:p:{$this->b->id}:-1:0", self::RESELLER);

        $list = $this->planList($this->sub->fresh());
        $this->assertLessThan(strpos($list, 'Alpha'), strpos($list, 'Beta'));
    }

    public function test_a_customer_cannot_change_the_catalogue(): void
    {
        $this->tap($this->sub, "rcath:{$this->a->id}:0", self::CUSTOMER);

        $this->assertFalse(ResellerCatalog::isHidden($this->sub->fresh(), (int) $this->a->id));
    }

    private function locationId(): int
    {
        return (int) Location::where('panel_id', $this->panel->id)->value('id');
    }

    public function test_a_customer_cannot_move_hide_or_open_the_catalogue(): void
    {
        $before = $this->sub->fresh()->branding;

        foreach (["rcatm:p:{$this->b->id}:-1:0", "rcatm:s:{$this->panel->id}:1:0", "rcath:{$this->a->id}:0", 'rcat', 'rcat:p:0', 'rcat:s:0'] as $data) {
            $out = $this->tap($this->sub, $data, self::CUSTOMER);
            $this->assertStringNotContainsString('محصولات و ترتیب', $out, $data);
            $this->assertStringNotContainsString('rcath:', $out, $data);
        }

        $this->assertSame($before, $this->sub->fresh()->branding, 'nothing was written');
    }

    public function test_the_catalogue_screen_is_not_open_in_the_parent_bot(): void
    {
        foreach (['rcat', 'rcat:p:0', 'rcat:s:0', "rcath:{$this->a->id}:0", "rcatm:p:{$this->b->id}:-1:0"] as $data) {
            $out = $this->tap($this->shop, $data, 7500);
            $this->assertStringContainsString('این بخش مخصوص ربات نماینده است', $out, $data);
        }
        $this->assertSame([], ResellerCatalog::hiddenPlans($this->shop->fresh()));
        $this->assertArrayNotHasKey('reseller_catalog', (array) $this->shop->fresh()->branding);
    }

    public function test_a_hidden_plan_is_refused_by_a_stale_location_or_panel_button(): void
    {
        $this->tap($this->sub, "rcath:{$this->a->id}:0", self::RESELLER);
        $sub = $this->sub->fresh();
        $loc = $this->locationId();

        // The visible plan reaches the confirmation, so the refusal below is about the hidden one.
        $this->assertStringNotContainsString('نامعتبر', $this->tap($sub, "buypp:{$this->panel->id}:{$this->b->id}", self::CUSTOMER));

        $out = $this->tap($sub, "buypp:{$this->panel->id}:{$this->a->id}", self::CUSTOMER);
        $this->assertStringContainsString('نامعتبر', $out);
        $this->assertStringNotContainsString('pay:', $out);
        $this->assertSame(0, Order::where('tenant_id', $sub->id)->where('plan_id', $this->a->id)->count(), 'no order for the hidden plan');
    }

    public function test_moving_past_either_end_is_a_no_op(): void
    {
        $this->tap($this->sub, "rcatm:p:{$this->a->id}:-1:0", self::RESELLER);   // first, up
        $this->tap($this->sub, "rcatm:p:{$this->b->id}:1:0", self::RESELLER);    // last, down
        $this->assertArrayNotHasKey('plan_order', (array) ($this->sub->fresh()->branding['reseller_catalog'] ?? []));

        // …and the same through the support class, with ids it does not know.
        ResellerCatalog::move($this->sub, 'plan', [1, 2, 3], 1, -1);
        ResellerCatalog::move($this->sub, 'plan', [1, 2, 3], 3, 1);
        ResellerCatalog::move($this->sub, 'plan', [1, 2, 3], 99, 1);
        $this->assertArrayNotHasKey('plan_order', (array) ($this->sub->fresh()->branding['reseller_catalog'] ?? []));

        ResellerCatalog::move($this->sub, 'plan', [1, 2, 3], 2, 1);
        $this->assertSame([1, 3, 2], $this->sub->fresh()->branding['reseller_catalog']['plan_order']);
    }

    public function test_ordered_keeps_the_parents_order_for_ids_it_never_placed_and_ignores_stale_ids(): void
    {
        $sub = $this->sub;
        $catalog = ['reseller_catalog' => ['plan_order' => [999_999, $this->b->id]]];
        $sub->update(['branding' => array_merge($sub->branding, $catalog)]);

        $rows = Plan::where('tenant_id', $this->shop->id)->orderBy('id')->get();   // Alpha, Beta
        $ordered = ResellerCatalog::ordered($sub->fresh(), 'plan', $rows);

        $this->assertSame([$this->b->id, $this->a->id], $ordered->pluck('id')->all(), 'Beta placed, Alpha after; the stale id is ignored');
        $this->assertSame($rows->pluck('id')->all(), ResellerCatalog::ordered($this->shop, 'plan', $rows)->pluck('id')->all(), 'a shop has no reseller order');
    }

    public function test_the_server_list_hides_what_the_owner_hid_from_this_reseller_and_other_audiences(): void
    {
        $hiddenPanel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'HiddenFromReseller', 'base_url' => 'http://h.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $resellerOnly = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'ResellersOnlyBox', 'base_url' => 'http://r.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'reseller']);
        $row = Reseller::where('tenant_id', $this->sub->id)->first();
        $row->update(['limits' => ['hidden_panels' => [$hiddenPanel->id]]]);

        $out = $this->tap($this->sub, 'rcat:s:0', self::RESELLER);

        $this->assertStringContainsString('DE', $out);
        $this->assertStringNotContainsString('HiddenFromReseller', $out);
        $this->assertStringNotContainsString('ResellersOnlyBox', $out, 'a server the sub-bot cannot sell is not in its list');
        $this->assertStringNotContainsString("rcatm:s:{$hiddenPanel->id}", $out);
    }
}
