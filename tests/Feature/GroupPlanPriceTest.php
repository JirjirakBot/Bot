<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Bot\Screens\DiscountEntryScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Support\PriceBreakdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «💰 قیمت اختصاصی پلن‌ها» — a customer group's own typed price for one plan.
 *
 * The precedence is the thing that decides money: a group price REPLACES the group's percent on
 * that plan (never both), a reseller's own track still wins over both, and anything applied at the
 * till — a discount code — still comes off the group price exactly as it came off the percent.
 */
class GroupPlanPriceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "gp{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:GP{$n}", 'bot_username' => "gpbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /** @return array{0:Plan,1:Location,2:Category} */
    private function catalogue(Tenant $tenant, int $price = 200000, string $name = 'P1'): array
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'Srv', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = $this->plan($tenant, $category, $price, $name);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        return [$plan, $location, $category];
    }

    private function plan(Tenant $tenant, Category $category, int $price, string $name): Plan
    {
        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function member(Tenant $tenant, UserGroup $group, int $tid = 5001): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $tid, 'first_name' => 'C', 'group_id' => $group->id,
        ]);
    }

    private function special(UserGroup $group, Plan $plan, int $price): PlanGroupPrice
    {
        return PlanGroupPrice::create([
            'tenant_id' => $group->tenant_id, 'user_group_id' => $group->id, 'plan_id' => $plan->id, 'price' => $price,
        ]);
    }

    // ── precedence ───────────────────────────────────────────────────────

    public function test_a_group_price_replaces_the_group_percent_on_that_plan_only(): void
    {
        $tenant = $this->shop();
        [$planA, $location, $category] = $this->catalogue($tenant);
        $planB = $this->plan($tenant, $category, 200000, 'P2');
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 25]);
        $this->special($group, $planA, 170000);

        $member = $this->member($tenant, $group);
        $outsider = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'O']);
        $pricing = app(PricingService::class);

        // Not 170 000 × 0.75 = 127 500: the two never stack.
        $this->assertSame(170000, $pricing->planPrice($planA, $location, null, $member));
        // The plan with no special price keeps the percent.
        $this->assertSame(150000, $pricing->planPrice($planB, null, null, $member));
        $this->assertSame(200000, $pricing->planPrice($planA, $location, null, $outsider));

        $quote = $pricing->quote($planA, $location, null, $member);
        $this->assertSame('group_price', $quote['source']);
        $this->assertSame('VIP', $quote['name']);
        $this->assertSame(200000, $quote['list']);
    }

    public function test_a_node_surcharge_is_added_on_top_of_the_group_price(): void
    {
        $tenant = $this->shop();
        [$plan, $location] = $this->catalogue($tenant);
        $plan->locations()->updateExistingPivot($location->id, ['price_delta' => 15000]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        $this->special($group, $plan, 170000);

        $this->assertSame(185000, app(PricingService::class)->planPrice($plan, $location, null, $this->member($tenant, $group)));
    }

    public function test_a_trading_reseller_keeps_their_own_track_over_a_group_price(): void
    {
        $tenant = $this->shop();
        [$plan, $location] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        $this->special($group, $plan, 50000);
        $buyer = $this->member($tenant, $group);
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'status' => 'active', 'tier' => 'normal', 'discount_percent' => 10,
        ]);

        $this->assertSame(180000, app(PricingService::class)->planPrice($plan, $location, $reseller, $buyer));
        $this->assertSame([], app(PricingService::class)->shelfPrices($buyer->fresh()));
    }

    public function test_the_order_carries_the_group_price_and_a_discount_code_still_comes_off_it(): void
    {
        $tenant = $this->shop();
        [$plan, $location] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 25]);
        $this->special($group, $plan, 160000);
        $member = $this->member($tenant, $group);

        $order = app(OrderService::class)->createNew($member, $plan, $location);
        $this->assertSame(160000, (int) $order->amount);
        $this->assertSame('group_price', $order->meta['quote']['source']);

        DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $this->assertTrue(app(DiscountEntryScreen::class)->autoApply($tenant, $member, $order, 'TEN'));

        $order->refresh();
        $this->assertSame(144000, (int) $order->amount, '10% off the group price, not off the catalogue');
        $this->assertSame(160000, (int) $order->meta['base_amount']);

        $lines = implode("\n", PriceBreakdown::lines($order, html: false));
        $this->assertStringContainsString('قیمت ویژه گروه «VIP»', $lines);
        $this->assertStringContainsString('کد تخفیف «TEN»', $lines);
    }

    public function test_another_shops_group_price_never_reaches_this_shops_buyer(): void
    {
        $shop = $this->shop();
        $other = $this->shop();
        [$plan, $location] = $this->catalogue($shop);
        $group = UserGroup::create(['tenant_id' => $shop->id, 'name' => 'VIP', 'discount_percent' => 0]);
        // A row that claims the right group and plan but belongs to another tenant — a torn write.
        PlanGroupPrice::create(['tenant_id' => $other->id, 'user_group_id' => $group->id, 'plan_id' => $plan->id, 'price' => 1000]);

        $member = $this->member($shop, $group);
        $this->assertSame(200000, app(PricingService::class)->planPrice($plan, $location, null, $member));
        $this->assertSame([], app(PricingService::class)->shelfPrices($member));
    }

    public function test_the_buy_list_shows_a_member_their_group_price(): void
    {
        $tenant = $this->shop();
        [$plan, $location, $category] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        $this->special($group, $plan, 170000);
        $this->member($tenant, $group, 5001);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'O']);

        $panelId = $location->panel_id;
        $asMember = $this->tap($tenant, "buypc:{$panelId}:{$category->id}", 5001);
        $asOutsider = $this->tap($tenant, "buypc:{$panelId}:{$category->id}", 5002);

        $this->assertStringContainsString('170,000', $asMember);
        $this->assertStringNotContainsString('200,000', $asMember);
        $this->assertStringContainsString('200,000', $asOutsider);
    }

    // ── admin CRUD ───────────────────────────────────────────────────────

    public function test_the_admin_adds_edits_and_deletes_a_group_price(): void
    {
        $tenant = $this->shop();
        [$plan] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 10]);

        $this->assertStringContainsString("ugpr:{$group->id}", $this->tap($tenant, 'admin:groups'));
        $this->assertStringContainsString("ugpradd:{$group->id}", $this->tap($tenant, "ugpr:{$group->id}"));
        $this->assertStringContainsString("ugprset:{$group->id}:{$plan->id}", $this->tap($tenant, "ugpradd:{$group->id}"));

        $this->tap($tenant, "ugprset:{$group->id}:{$plan->id}");
        $this->type($tenant, 'abc');   // refused, stays armed
        $this->assertSame(0, PlanGroupPrice::count());
        $this->type($tenant, '۱۸۰۰۰۰');

        $row = PlanGroupPrice::sole();
        $this->assertSame(180000, $row->price);
        $this->assertSame($tenant->id, (int) $row->tenant_id);

        // ✏️ edit replaces the same row.
        $list = $this->tap($tenant, "ugpr:{$group->id}");
        $this->assertStringContainsString('180,000', $list);
        $this->tap($tenant, "ugprset:{$group->id}:{$plan->id}");
        $this->type($tenant, '175000');
        $this->assertSame(1, PlanGroupPrice::count());
        $this->assertSame(175000, PlanGroupPrice::sole()->price);

        // 🗑 is two taps.
        $this->tap($tenant, "ugprdelask:{$group->id}:{$plan->id}");
        $this->assertSame(1, PlanGroupPrice::count());
        $this->tap($tenant, "ugprdel:{$group->id}:{$plan->id}");
        $this->assertSame(0, PlanGroupPrice::count());
    }

    public function test_a_long_catalogue_is_picked_by_category_first(): void
    {
        $tenant = $this->shop();
        [, , $category] = $this->catalogue($tenant);
        $second = Category::create(['tenant_id' => $tenant->id, 'name' => '3m', 'is_visible' => true]);
        for ($i = 0; $i < 9; $i++) {
            $this->plan($tenant, $i % 2 ? $category : $second, 100000 + $i, "X{$i}");
        }
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);

        $out = $this->tap($tenant, "ugpradd:{$group->id}");
        $this->assertStringContainsString("ugprpick:{$group->id}:{$second->id}:0", $out);
        $this->assertStringNotContainsString('ugprset:', $out);

        $inCat = $this->tap($tenant, "ugprpick:{$group->id}:{$second->id}:0");
        $this->assertStringContainsString('ugprset:', $inCat);
    }

    public function test_an_admin_cannot_price_another_shops_group(): void
    {
        $shop = $this->shop();
        $other = $this->shop();
        [$plan] = $this->catalogue($shop);
        $foreign = UserGroup::create(['tenant_id' => $other->id, 'name' => 'Theirs']);

        $out = $this->tap($shop, "ugprset:{$foreign->id}:{$plan->id}");
        $this->assertStringContainsString('پیدا نشد', $out);

        // Even with the step armed by hand, the save is re-scoped to this shop.
        $admin = BotUser::where('tenant_id', $shop->id)->where('telegram_id', self::ADMIN)->first();
        $admin->update(['meta' => ['awaiting' => "ugprice:{$foreign->id}:{$plan->id}"]]);
        $this->type($shop, '1000');
        $this->assertSame(0, PlanGroupPrice::count());
    }

    public function test_cancelling_the_price_step_returns_to_that_groups_price_list(): void
    {
        $this->assertSame('ugpr:12', app(CancelRouter::class)->destination('ugprice:12:7', true));
    }

    public function test_a_per_unit_or_metered_plan_keeps_its_own_label_on_a_list(): void
    {
        $plan = new Plan(['price_retail' => 1000]);
        $plan->id = 3;
        $this->assertSame(900, PricingService::shelfPrice([3 => 900], $plan));

        $unit = new Plan(['price_retail' => 1000, 'pricing_mode' => Plan::PRICING_UNIT]);
        $unit->id = 3;
        $this->assertNull(PricingService::shelfPrice([3 => 900], $unit));

        $metered = new Plan(['price_retail' => 1000, 'billing' => 'metered']);
        $metered->id = 3;
        $this->assertNull(PricingService::shelfPrice([3 => 900], $metered));
    }

    // ── review: edges the first pass left open ──────────────────────────

    /**
     * A manually priced per-unit product keeps its price in `unit_price`; `price_retail` is whatever
     * it was before (an import's single-item price, or 0). The admin is told the group price is «the
     * smallest order's price», so that is what it must be read against — the product's fromPrice().
     * Read against a stale `price_retail` it sold a hundred Stars for 2٬000; read against a zero one
     * it silently dropped the group price altogether.
     */
    public function test_a_per_unit_products_group_price_is_read_against_its_smallest_order(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'stars', 'is_visible' => true]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        $member = $this->member($tenant, $group);
        $pricing = app(PricingService::class);

        foreach ([2_000_000, 0] as $stale) {
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => "Stars {$stale}",
                'duration_days' => 0, 'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true,
                'visibility' => 'public', 'price_retail' => $stale,
                'pricing_mode' => Plan::PRICING_UNIT, 'pricing_rule' => 'manual', 'unit_price' => 1000, 'unit_min' => 50,
            ]);
            $this->assertSame(50000, $plan->fromPrice());
            // «VIPs pay 40٬000 for the smallest order» — 80٪ of list.
            $this->special($group, $plan, 40000);

            $this->assertSame(40000, $pricing->quoteAmount($plan, 50000, null, $member)['amount'], "min order, price_retail={$stale}");
            $this->assertSame(80000, $pricing->quoteAmount($plan, 100000, null, $member)['amount'], "100 units, price_retail={$stale}");
        }
    }

    public function test_the_admin_sees_a_per_unit_products_smallest_order_price_not_a_stale_column(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'stars', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Stars',
            'duration_days' => 0, 'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true,
            'visibility' => 'public', 'price_retail' => 2_000_000,
            'pricing_mode' => Plan::PRICING_UNIT, 'pricing_rule' => 'manual', 'unit_price' => 1000, 'unit_min' => 50,
        ]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);

        $ask = $this->tap($tenant, "ugprset:{$group->id}:{$plan->id}");
        $this->assertStringContainsString('50,000', $ask);
        $this->assertStringNotContainsString('2,000,000', $ask);

        // 60٬000 is above the 50٬000 smallest order — warned, even though it is far below the stale column.
        $this->assertStringContainsString('بیشتر است', $this->type($tenant, '60000'));
    }

    /**
     * A group price above the catalogue is a surcharge the seller typed on purpose — it is charged,
     * the admin was warned when saving it, and the invoice carries no «discount» line for it.
     */
    public function test_a_group_price_above_the_catalogue_is_charged_as_typed(): void
    {
        $tenant = $this->shop();
        [$plan, $location] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'Risky', 'discount_percent' => 10]);

        $this->tap($tenant, "ugprset:{$group->id}:{$plan->id}");
        $this->assertStringContainsString('گران‌تر می‌خرند', $this->type($tenant, '250000'));

        $quote = app(PricingService::class)->quote($plan, $location, null, $this->member($tenant, $group));
        $this->assertSame(250000, $quote['amount'], 'the typed price, and the group percent does not come off it');
        $this->assertNull($quote['source'], 'nothing to explain as a discount');
    }

    public function test_deleting_the_group_or_the_plan_takes_its_prices_with_it(): void
    {
        $tenant = $this->shop();
        [$planA, , $category] = $this->catalogue($tenant);
        $planB = $this->plan($tenant, $category, 300000, 'P2');
        $vip = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);
        $gold = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'Gold']);
        $this->special($vip, $planA, 1000);
        $this->special($vip, $planB, 2000);
        $this->special($gold, $planB, 3000);

        $this->tap($tenant, "ugdel:{$vip->id}:{$gold->id}");
        $this->assertSame([3000], PlanGroupPrice::pluck('price')->all());

        $planB->delete();
        $this->assertSame(0, PlanGroupPrice::count());
    }

    /**
     * The invoice is the price. A customer moved out of the group — or a group price removed — after
     * the order was made pays what the order says, not a re-quote at payment time.
     */
    public function test_the_order_amount_is_locked_when_the_group_changes_before_payment(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $tenant = $this->shop();
        [$plan, $location] = $this->catalogue($tenant);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);
        $row = $this->special($group, $plan, 150000);
        $member = $this->member($tenant, $group);
        $member->forceFill(['wallet_balance' => 500000])->save();

        $order = app(OrderService::class)->createNew($member, $plan, $location);
        $member->update(['group_id' => null]);
        $row->delete();

        $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
        $this->assertSame(150000, (int) $order->fresh()->amount);
        $this->assertSame(350000, (int) $member->fresh()->wallet_balance);
    }

    /**
     * A reseller's white-label bot sells its PARENT's plans to its OWN customers. The group — and so
     * its prices — belong to the bot the customer is in; the parent's groups never reach them.
     */
    public function test_a_sub_bot_customer_pays_their_own_bots_group_price_on_the_parents_plan(): void
    {
        $parent = $this->shop();
        $sub = Tenant::create([
            'slug' => 'gpsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => '1:GPSUB', 'bot_username' => 'gpsubbot',
        ]);
        [$plan, $location] = $this->catalogue($parent);

        $parentGroup = UserGroup::create(['tenant_id' => $parent->id, 'name' => 'ParentVIP']);
        $this->special($parentGroup, $plan, 10000);
        $subGroup = UserGroup::create(['tenant_id' => $sub->id, 'name' => 'SubVIP']);
        $this->special($subGroup, $plan, 180000);

        $subCustomer = $this->member($sub, $subGroup, 7001);
        $pricing = app(PricingService::class);
        $this->assertSame(180000, $pricing->planPrice($plan, $location, null, $subCustomer));
        $this->assertSame([$plan->id => 180000], $pricing->shelfPrices($subCustomer));

        // A parent customer in the parent's group gets the parent's number, not the sub-bot's.
        $this->assertSame(10000, $pricing->planPrice($plan, $location, null, $this->member($parent, $parentGroup, 7002)));
    }

    /**
     * The same denominator bug on the reseller track: a typed `price_reseller` on a hand-priced
     * per-unit product is «the smallest order's wholesale price», and has to be read against the
     * smallest order's retail price (fromPrice) — not a leftover `price_retail`.
     */
    public function test_a_per_unit_products_typed_wholesale_price_is_read_against_its_smallest_order(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'stars', 'is_visible' => true]);
        $agent = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5900, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $agent->id, 'status' => 'active', 'tier' => 'normal', 'discount_percent' => 10,
        ]);
        $pricing = app(PricingService::class);

        foreach ([2_000_000, 0] as $stale) {
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => "Stars {$stale}",
                'duration_days' => 0, 'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true,
                'visibility' => 'public', 'price_retail' => $stale, 'price_reseller' => 40000,
                'pricing_mode' => Plan::PRICING_UNIT, 'pricing_rule' => 'manual', 'unit_price' => 1000, 'unit_min' => 50,
            ]);

            $this->assertSame(40000, $pricing->quoteAmount($plan, 50000, $reseller)['amount'], "min order, price_retail={$stale}");
            $this->assertSame(80000, $pricing->quoteAmount($plan, 100000, $reseller)['amount'], "100 units, price_retail={$stale}");
        }

        // A plain plan is untouched: the typed wholesale price is the price.
        [$vpn] = $this->catalogue($tenant);
        $vpn->update(['price_reseller' => 150000]);
        $this->assertSame(150000, $pricing->planPrice($vpn->fresh(), null, $reseller));
    }

    // ── harness ──────────────────────────────────────────────────────────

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
}
