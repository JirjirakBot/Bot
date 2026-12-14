<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\AdminServiceScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\AutoRenewInvite;
use App\Support\InboundMode;
use App\Support\LocationChange;
use App\Support\MigrationTargets;
use App\Support\MoveReport;
use App\Support\StarSubscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «تغییر لوکیشن» must not be a way to buy the expensive thing at the cheap thing's price.
 *
 * «چون یه نفر ۱۰ گیگ ویژه میتونه بخره به قیمت ۳۰ تومن، بعد تغییر لوکیشن بده به ۱۰ گیگ vip به قیمت
 * ۶۰ تومن. یا اینو کاری کن نشه، یا اینکه به نسبت قیمت حجمش نصف بشه، یا اینکه بشه گزینهٔ تغییر
 * لوکیشن رو برداشت و مواقع خاص روشن کرد. ۳ راه داری.»
 *
 * All three, and the shop picks: LocationChange::CHARGE bills the difference, HIDE never offers the
 * dearer node, SHRINK moves for free and takes the difference out of the volume — plus the master
 * switch that turns the whole feature off.
 *
 * Both ways a node can be worth more are exercised, because they arrive by completely different
 * routes and only one of them was ever visible from the order: a `price_delta` on the plan/location
 * pivot, and a same-named twin plan sold dearer on another panel.
 */
class LocationChangeUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 9911;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $branding = [], array $switches = []): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
            'switches' => $switches,
        ]);
    }

    private function panel(Tenant $tenant, string $name, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    /** A panel whose services are built on every one of its nodes at once. */
    private function fanOutPanel(Tenant $tenant, string $name): Panel
    {
        return $this->panel($tenant, $name, ['meta' => ['inbound_mode' => InboundMode::ALL, 'all_inbounds' => true]]);
    }

    private function node(Panel $panel, string $name): Location
    {
        static $ref = 0;

        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id,
            'name' => $name, 'external_ref' => (string) (++$ref),
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    /** @param  array<int,int>  $at  location id => price_delta */
    private function plan(Tenant $tenant, string $name, array $at, int $price, string $visibility = 'public'): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => $visibility, 'is_active' => true,
        ]);
        $plan->locations()->sync(array_map(fn (int $delta) => ['price_delta' => $delta], $at));

        return $plan;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at): Account
    {
        $user = BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER],
            ['first_name' => 'C'],
        );
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => $plan->price_retail, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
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

    /**
     * The seller's own shape: ONE plan, two nodes, and a surcharge on the good one — «۱۰ گیگ ویژه»
     * at 30 000 and the same 10 GB on the VIP node at 60 000.
     *
     * @return array{0:Tenant, 1:Account, 2:Location}
     */
    private function shopWithADearNode(array $branding = [], array $switches = []): array
    {
        $tenant = $this->shop($branding, $switches);
        $panel = $this->panel($tenant, 'MAIN');
        $normal = $this->node($panel, 'DE-normal');
        $vip = $this->node($panel, 'NL-vip');

        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$normal->id => 0, $vip->id => 30000], price: 30000);

        return [$tenant, $this->buy($tenant, $plan, $normal), $vip];
    }

    /**
     * The other shape: two panels, two same-named plans, the twin priced higher.
     *
     * @return array{0:Tenant, 1:Account, 2:Location}
     */
    private function shopWithADearTwin(array $branding = []): array
    {
        $tenant = $this->shop($branding);
        $cheapNode = $this->node($this->panel($tenant, 'MAIN'), 'DE-normal');
        $vipNode = $this->node($this->panel($tenant, 'VIP'), 'NL-vip');

        $sold = $this->plan($tenant, '۱۰ گیگ ویژه', [$cheapNode->id => 0], price: 30000);
        $this->plan($tenant, '۱۰ گیگ ویژه', [$vipNode->id => 0], price: 60000);

        return [$tenant, $this->buy($tenant, $sold, $cheapNode), $vipNode];
    }

    private function migrateOrder(): ?Order
    {
        return Order::where('type', 'migrate')->latest('id')->first();
    }

    // ── charge: the difference lands on the invoice ─────────────────────

    public function test_moving_onto_a_dearer_node_is_billed_the_difference(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_price' => 5000]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order, 'the move is still offered — CHARGE does not take the feature away');
        $this->assertSame(35000, (int) $order->amount, 'the 5 000 change fee plus the 30 000 the node is dearer by');
        $this->assertSame(30000, (int) $order->meta['location_gap']);
        $this->assertSame('pending', $order->status, 'and it is not provisioned until that is paid');
    }

    public function test_the_dearer_twin_on_another_panel_is_billed_the_same_way(): void
    {
        // The route the order could never see: the plan on the order says 30 000 and the customer
        // ends up on a panel whose own catalogue sells the same name for 60 000.
        [$tenant, $account, $vip] = $this->shopWithADearTwin(['location_change_price' => 0]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(30000, (int) $order->amount, 'free move, but not a free upgrade');
        $this->assertSame('pending', $order->status);
    }

    public function test_the_picker_says_what_the_dearer_node_costs_before_it_is_tapped(): void
    {
        [$tenant, $account] = $this->shopWithADearNode(['location_change_price' => 5000]);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('30,000', $body, 'the surcharge is on the button');
        $this->assertStringContainsString('اختلاف قیمت', $body, 'and the reason is in the text');
    }

    public function test_a_node_of_equal_worth_is_still_a_plain_free_move(): void
    {
        // The regression this whole change must not cause: the ordinary «my server is blocked» move
        // between two equally-priced nodes stays free and immediate.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $a = $this->node($panel, 'DE-a');
        $b = $this->node($panel, 'DE-b');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$a->id => 0, $b->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $a);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$b->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->amount);
        $this->assertArrayNotHasKey('location_gap', $order->meta ?? []);
        $this->assertSame($b->id, (int) $account->fresh()->location_id, 'and it happens straight away');
    }

    public function test_moving_onto_a_cheaper_node_is_not_charged_and_does_not_shrink(): void
    {
        // Downhill is the customer's own choice, not something the shop sells them — and it must not
        // hand back volume either, or «change location» becomes a top-up.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $normal = $this->node($panel, 'DE-normal');
        $vip = $this->node($panel, 'NL-vip');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$normal->id => 0, $vip->id => 30000], price: 30000);
        $account = $this->buy($tenant, $plan, $vip);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$normal->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->amount);
        $moved = $account->fresh();
        $this->assertSame($normal->id, (int) $moved->location_id, 'and it is immediate, like any free move');
        $this->assertSame(10.0, (float) $moved->data_limit_gb, 'the volume comes down unchanged');
    }

    // ── hide: the dearer node is never on the list ──────────────────────

    public function test_hide_mode_does_not_offer_the_dearer_node_at_all(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::HIDE]);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$vip->id}", $body);
        $this->assertStringContainsString('موجود نیست', $body, 'and with nothing else on offer, it says so');
    }

    public function test_hide_mode_refuses_the_dearer_node_from_a_stale_button_too(): void
    {
        // The list is a suggestion; resolve() is the decision. A customer who kept the message from
        // before the seller switched modes must not be able to tap their way past it.
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::HIDE]);

        $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $this->assertStringContainsString('لوکیشن نامعتبر', $body);
        $this->assertNull($this->migrateOrder());
        $this->assertNotSame($vip->id, (int) $account->fresh()->location_id);
    }

    // ── shrink: the volume pays the difference ──────────────────────────

    public function test_shrink_mode_halves_the_volume_instead_of_charging(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::SHRINK]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->amount, 'the move itself stays free');
        $this->assertSame(0.5, (float) $order->meta['volume_ratio']);

        $moved = $account->fresh();
        $this->assertSame($vip->id, (int) $moved->location_id, 'and it lands');
        $this->assertSame(5.0, (float) $moved->data_limit_gb, '۱۰ گیگِ ۳۰ تومنی روی لوکیشن ۶۰ تومنی می‌شود ۵ گیگ');
    }

    public function test_shrink_mode_shrinks_the_remaining_volume_not_the_original_cap(): void
    {
        // Half the volume was already spent on the cheap node; only the remaining half moves, and it
        // is that half the ratio applies to. Charging the shrink against the original cap would hand
        // back gigabytes the customer had already used.
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::SHRINK]);
        $account->update(['used_traffic_bytes' => 6 * 1073741824]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $this->assertSame(2.0, (float) $account->fresh()->data_limit_gb, '4 GB left, halved');
    }

    public function test_shrink_mode_tells_the_customer_the_new_volume_on_the_button(): void
    {
        [$tenant, $account] = $this->shopWithADearNode(['location_change_mode' => LocationChange::SHRINK]);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('حجم باقی‌مانده به‌نسبت قیمت کم می‌شود', $body);
    }

    // ── the master switch ───────────────────────────────────────────────

    public function test_the_shop_can_switch_location_change_off_entirely(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(switches: [LocationChange::SWITCH => false]);

        $service = $this->tap($tenant, "svc:{$account->id}");
        $this->assertStringNotContainsString("svcmigrate:{$account->id}", $service, 'no button on the service card');

        $picker = $this->tap($tenant, "svcmigrate:{$account->id}");
        $this->assertStringContainsString('فعال نیست', $picker, 'and the old button refuses');

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");
        $this->assertNull($this->migrateOrder(), 'including the one that skips the picker');
    }

    public function test_the_switch_is_on_by_default(): void
    {
        [$tenant, $account] = $this->shopWithADearNode();

        $this->assertTrue(LocationChange::policyFor($tenant)['enabled']);
        $this->assertStringContainsString("svcmigrate:{$account->id}", $this->tap($tenant, "svcmore:{$account->id}"));
    }

    // ── what the buttons are CALLED ─────────────────────────────────────

    public function test_the_button_names_the_server_not_the_panels_inbound_remark(): void
    {
        // «نام اینباند رو سمت پنل داریم نمایش میدیم، اصلاً خوب نیست.» A location's name is synced
        // from the panel's own inbound remark, so it reads like plumbing; the panel's name is the one
        // the seller wrote for people to read.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->node($this->panel($tenant, 'سرور آلمان'), 'inbound-2-vless-tcp-443');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $there->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('سرور آلمان', $body);
        $this->assertStringNotContainsString('inbound-2-vless-tcp-443', $body, 'the inbound remark stays inside the shop');
    }

    public function test_the_inbound_is_named_only_where_one_server_offers_several(): void
    {
        // Two nodes on ONE server would otherwise draw two identical buttons, and a customer cannot
        // choose between two buttons that say the same word.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $here = $this->node($panel, 'DE-here');
        $a = $this->node($panel, 'DE-a');
        $b = $this->node($panel, 'DE-b');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $a->id => 0, $b->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('DE-a', $body);
        $this->assertStringContainsString('DE-b', $body);
    }

    // ── every server the shop sells, not just same-named plans ──────────

    public function test_a_node_sold_under_a_differently_named_plan_is_offered(): void
    {
        // The report: «روی تغییر لوکیشن میزنم، پنل‌های دیگه رو نمایش نمیده و فقط اینباندهای همون پنل
        // رو نشون میده.» Two panels, two plan names, one shop.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->node($this->panel($tenant, 'BACKUP'), 'NL-there');
        $sold = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0], price: 30000);
        $this->plan($tenant, 'هلند ۱۰ گیگ', [$there->id => 0], price: 30000);
        $account = $this->buy($tenant, $sold, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$there->id}", $body);
        $this->assertStringContainsString('BACKUP', $body);
    }

    public function test_a_node_is_priced_by_the_cheapest_plan_that_sells_it(): void
    {
        // The same node is often ticked by several plans. The shop is already willing to sell it at
        // the cheapest of them, so a MOVE onto it must not cost more than buying it would.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->node($this->panel($tenant, 'VIP'), 'NL-there');
        $sold = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0], price: 30000);
        $this->plan($tenant, 'هلند گران', [$there->id => 0], price: 200000);
        $this->plan($tenant, 'هلند ارزان', [$there->id => 0], price: 45000);
        $account = $this->buy($tenant, $sold, $here);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$there->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(15000, (int) $order->amount, '45 000 − 30 000, not 200 000 − 30 000');
    }

    public function test_a_node_no_active_plan_sells_is_not_offered(): void
    {
        // Nothing to build it under: the move would take the money and fail at the panel.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $here = $this->node($panel, 'DE-here');
        $orphan = $this->node($panel, 'DE-orphan');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$orphan->id}", $body);
    }

    // ── one button per server, where the inbounds are not a choice ──────

    public function test_a_relocation_off_a_dead_server_does_not_spend_the_customers_moves(): void
    {
        $tenant = $this->shop(['max_location_changes' => 1]);
        $a = $this->node($this->panel($tenant, 'A'), 'a');
        $b = $this->node($this->panel($tenant, 'B'), 'b');
        $c = $this->node($this->panel($tenant, 'C'), 'c');
        $plan = $this->plan($tenant, '۱۰ گیگ', [$a->id => 0, $b->id => 0, $c->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $a);

        $relocation = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $b->id, 'migrate' => true, 'auto_relocate' => true],
        ]);
        app(OrderService::class)->markPaid($relocation);
        $this->assertSame($b->id, (int) $account->fresh()->location_id);
        $this->assertSame(0, (int) ($account->fresh()->meta['migrations'] ?? 0));

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$c->id}");
        $this->assertSame($c->id, (int) $account->fresh()->location_id, 'the customer still has their one move');
    }

    public function test_every_one_inbound_per_location_server_is_offered_not_only_the_last(): void
    {
        // collapse() kept each server's nodes under the group's own keys, which start at zero for
        // every server: two such servers overwrote each other and only the last one was offered.
        $tenant = $this->shop();
        $home = $this->node($this->panel($tenant, 'HOME'), 'home');
        $de = $this->node($this->panel($tenant, 'DE'), 'de');
        $nl = $this->node($this->panel($tenant, 'NL'), 'nl');
        $plan = $this->plan($tenant, '۱۰ گیگ', [$home->id => 0, $de->id => 0, $nl->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $home);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$de->id}", $body);
        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$nl->id}", $body);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$de->id}");
        $this->assertSame($de->id, (int) $account->fresh()->location_id, 'and the first one can be moved to');
    }

    public function test_a_fan_out_panel_is_offered_once_not_once_per_inbound(): void
    {
        // «if the panel has 3 inbound no need to show all inbounds — just one, and service select
        // based on panel config.» With the panel building on all of them anyway, three buttons were
        // three names for one outcome.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->fanOutPanel($tenant, 'سرور آلمان');
        $a = $this->node($there, 'in-1');
        $b = $this->node($there, 'in-2');
        $c = $this->node($there, 'in-3');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $a->id => 0, $b->id => 0, $c->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertSame(1, substr_count($body, 'سرور آلمان'), 'one button for the server');
        $this->assertStringNotContainsString('in-2', $body);
        $this->assertStringNotContainsString('in-3', $body);
    }

    public function test_a_one_inbound_per_location_panel_still_lists_every_node(): void
    {
        // The other half, and the one that would quietly destroy a shop: a single «مولتی لوکیشن»
        // panel whose inbounds ARE the countries. Collapsing those would leave the customer nothing
        // to choose between.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MULTI');
        $here = $this->node($panel, 'DE-here');
        $nl = $this->node($panel, 'NL');
        $fr = $this->node($panel, 'FR');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $nl->id => 0, $fr->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('NL', $body);
        $this->assertStringContainsString('FR', $body);
    }

    public function test_the_customers_own_fan_out_panel_is_not_offered_back(): void
    {
        // Rebuilding the same configs on the same box is not a location change.
        $tenant = $this->shop();
        $panel = $this->fanOutPanel($tenant, 'سرور آلمان');
        $here = $this->node($panel, 'in-1');
        $sibling = $this->node($panel, 'in-2');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $sibling->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$sibling->id}", $body);
        $this->assertStringContainsString('موجود نیست', $body);
    }

    public function test_a_collapsed_server_is_offered_at_its_cheapest_inbound(): void
    {
        // A price_delta on one inbound must not become the price of the whole server.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->fanOutPanel($tenant, 'سرور آلمان');
        $dear = $this->node($there, 'in-dear');
        $cheap = $this->node($there, 'in-cheap');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $dear->id => 50000, $cheap->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$cheap->id}", $body);
        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$dear->id}", $body);
        $this->assertStringNotContainsString('+', $body, 'and at the cheap node it is not an upgrade at all');
    }

    public function test_an_older_button_for_another_inbound_of_that_server_still_lands(): void
    {
        // The collapsing decides what a SCREEN shows, not what is eligible. A button drawn before
        // another inbound became the representative names a node that is still buildable.
        $tenant = $this->shop();
        $here = $this->node($this->panel($tenant, 'MAIN'), 'DE-here');
        $there = $this->fanOutPanel($tenant, 'سرور آلمان');
        $shown = $this->node($there, 'in-1');
        $hidden = $this->node($there, 'in-2');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $shown->id => 0, $hidden->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$hidden->id}");

        $moved = $account->fresh();
        $this->assertSame($there->id, (int) $moved->panel_id, 'it lands on the server that button named');
    }

    // ── telling the customer what actually changed ──────────────────────

    public function test_the_move_reports_what_changed_to_the_customer(): void
    {
        // «باید یک پیام هم بدیم که چه تغییراتی خورد — مثلاً ۱۰ گیگت شد ۵ گیگ.» Half the 10 GB was
        // already spent, so 5 GB is what travels — and the meter starts again at zero.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $here = $this->node($panel, 'DE-here');
        $there = $this->node($this->panel($tenant, 'سرور هلند'), 'NL');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$here->id => 0, $there->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $here);
        $account->update(['used_traffic_bytes' => 5 * 1073741824]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$there->id}");

        $report = MoveReport::summary($this->migrateOrder()->fresh(), $account->fresh());

        $this->assertStringContainsString('سرور: از «MAIN» به «سرور هلند»', $report);
        $this->assertStringContainsString('10 گیگ', $report);
        $this->assertStringContainsString('5 گیگ', $report);
        $this->assertStringContainsString('مصرف شده بود', $report, 'and it says WHY, or the customer reads it as theft');
        $this->assertStringContainsString('انقضا', $report);
    }

    public function test_a_shrunk_move_says_the_price_rule_took_the_rest(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::SHRINK]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $report = MoveReport::summary($this->migrateOrder()->fresh(), $account->fresh());

        $this->assertStringContainsString('حجم به‌نسبت قیمت کم شد', $report);
        $this->assertStringContainsString('5 گیگ', $report);
    }

    // ── the seller's own controls ───────────────────────────────────────

    public function test_the_admin_can_cycle_the_rule_and_switch_the_feature_off(): void
    {
        // The class of bug this repo keeps finding: a live-looking button that writes nothing. Both
        // controls sit on «قیمت‌های پایه» and both have to actually move the shop's settings.
        [$tenant] = $this->shopWithADearNode();
        $admin = 1;   // branding.admin_ids

        $screen = $this->tap($tenant, 'admin:values', from: $admin);
        $this->assertStringContainsString('admin:locmode', $screen, 'the rule is on the screen');
        $this->assertStringContainsString('admin:toggle:'.LocationChange::SWITCH, $screen);

        $this->tap($tenant, 'admin:locmode', from: $admin);
        $this->assertSame(LocationChange::HIDE, LocationChange::policyFor($tenant->fresh())['mode']);

        $this->tap($tenant, 'admin:locmode', from: $admin);
        $this->assertSame(LocationChange::SHRINK, LocationChange::policyFor($tenant->fresh())['mode']);

        $this->tap($tenant, 'admin:locmode', from: $admin);
        $this->assertSame(LocationChange::CHARGE, LocationChange::policyFor($tenant->fresh())['mode'], 'and round');

        $this->tap($tenant, 'admin:toggle:'.LocationChange::SWITCH, from: $admin);
        $this->assertFalse(LocationChange::policyFor($tenant->fresh())['enabled']);
    }

    public function test_a_customer_cannot_change_the_shops_rule(): void
    {
        [$tenant] = $this->shopWithADearNode();

        $this->tap($tenant, 'admin:locmode');

        $this->assertSame(LocationChange::CHARGE, LocationChange::policyFor($tenant->fresh())['mode']);
    }

    // ── a fee multiplier per destination server ─────────────────────────

    private function type(Tenant $tenant, string $text, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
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

    public function test_a_server_without_a_multiplier_charges_the_shops_fee_unchanged(): void
    {
        [$tenant, , $vip] = $this->shopWithADearNode(['location_change_price' => 5000]);

        $this->assertSame(1.0, $vip->panel->locationChangeMultiplier());
        $this->assertSame(5000, LocationChange::feeTo(LocationChange::policyFor($tenant), $vip));
    }

    public function test_the_destination_servers_multiplier_scales_the_fee_on_the_invoice(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_price' => 5000]);
        $vip->panel->update(['meta' => ['location_change_multiplier' => 2]]);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");
        $this->assertStringContainsString('10,000', $body, 'the button says what the move onto this server costs');

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $this->assertSame(40000, (int) $this->migrateOrder()->amount, '5 000 x 2, plus the 30 000 the node is dearer by');
    }

    public function test_a_multiplier_of_zero_makes_the_move_onto_that_server_free_of_the_fee(): void
    {
        [$tenant, , $vip] = $this->shopWithADearNode(['location_change_price' => 5000]);
        $vip->panel->update(['meta' => ['location_change_multiplier' => 0]]);

        $this->assertSame(0, LocationChange::feeTo(LocationChange::policyFor($tenant), $vip->fresh('panel')));
    }

    public function test_an_unreadable_multiplier_falls_back_to_one(): void
    {
        [, , $vip] = $this->shopWithADearNode();
        $vip->panel->update(['meta' => ['location_change_multiplier' => 'abc']]);

        $this->assertSame(1.0, $vip->panel->fresh()->locationChangeMultiplier());
    }

    public function test_the_admin_sets_and_clears_the_multiplier_from_the_server_page(): void
    {
        [$tenant, , $vip] = $this->shopWithADearNode();
        $panel = $vip->panel;
        $admin = 1;

        $this->assertStringContainsString("peset:lcmul:{$panel->id}", $this->tap($tenant, "panelsale:{$panel->id}", from: $admin));

        $this->tap($tenant, "peset:lcmul:{$panel->id}", from: $admin);
        $this->type($tenant, '1٫5', $admin);
        $this->assertSame(1.5, $panel->fresh()->locationChangeMultiplier());

        $this->tap($tenant, "peset:lcmul:{$panel->id}", from: $admin);
        $this->type($tenant, 'خیلی زیاد', $admin);
        $this->assertSame(1.5, $panel->fresh()->locationChangeMultiplier(), 'a rejected value changes nothing');

        $this->type($tenant, '-', $admin);
        $this->assertSame(1.0, $panel->fresh()->locationChangeMultiplier());
    }

    public function test_a_customer_cannot_set_a_servers_multiplier(): void
    {
        [$tenant, , $vip] = $this->shopWithADearNode();

        $this->tap($tenant, "peset:lcmul:{$vip->panel->id}");
        $this->type($tenant, '5', self::CUSTOMER);

        $this->assertSame(1.0, $vip->panel->fresh()->locationChangeMultiplier());
    }

    // ── the cap, from either direction ──────────────────────────────────

    public function test_a_stale_button_cannot_move_past_the_shops_change_limit(): void
    {
        $tenant = $this->shop(['max_location_changes' => 1]);
        $panel = $this->panel($tenant, 'MAIN');
        $a = $this->node($panel, 'DE-a');
        $b = $this->node($panel, 'DE-b');
        $c = $this->node($panel, 'DE-c');
        $plan = $this->plan($tenant, '۱۰ گیگ ویژه', [$a->id => 0, $b->id => 0, $c->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $a);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$b->id}");
        $this->assertSame($b->id, (int) $account->fresh()->location_id);

        $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$c->id}");

        $this->assertStringContainsString('سقف', $body);
        $this->assertSame($b->id, (int) $account->fresh()->location_id, 'the second move did not happen');
    }

    // ── a plan the customer cannot buy must not price their move ─────────

    /**
     * The premium node is also attached to a plan the customer can never buy — a retired public
     * price left `hidden`, or the wholesale `reseller_only` one. planFor() takes the CHEAPEST plan
     * that sells a node, so that invisible plan set the destination's price, the gap against the
     * customer's own cheap service came out as ZERO, and the upgrade was free.
     *
     * Reported as «از سرویس ارزونتر به گرونتر تغییر لوکیشن داده» — 0 تومان paid, 0 balance, on a
     * shop that had already switched HIDE on and still saw it happen.
     */
    public function test_a_hidden_plan_cannot_price_a_move_onto_the_node_it_sells(): void
    {
        $shop = $this->shop();
        $cheapNode = $this->node($this->panel($shop, 'Cheap'), 'cheap');
        $vipNode = $this->node($this->panel($shop, 'Vip'), 'vip');

        $cheap = $this->plan($shop, '۱۰ گیگ', [$cheapNode->id => 0], 30000);
        $this->plan($shop, '۱۰ گیگ VIP', [$vipNode->id => 0], 60000);
        // The trap: the same VIP node, at the cheap price, on a plan no customer is ever shown.
        $this->plan($shop, '۱۰ گیگ VIP (قدیمی)', [$vipNode->id => 0], 30000, 'hidden');

        $account = $this->buy($shop, $cheap, $cheapNode);

        $out = $this->tap($shop, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('Vip', $out, 'the VIP node should still be offered');
        $this->assertStringContainsString('30,000', $out,
            'the move onto the dearer node must be quoted at the difference the customer has not paid');
    }

    public function test_a_hidden_plan_cannot_make_a_dearer_node_look_like_a_free_sideways_move(): void
    {
        // The same hole seen through HIDE: the mode drops a candidate whose gap is positive, so a
        // gap wrongly computed as zero does not merely under-charge — it makes the node pass the
        // «equal value» test and stay on the list the seller believed was filtered.
        $shop = $this->shop(['location_change_mode' => LocationChange::HIDE]);
        $cheapNode = $this->node($this->panel($shop, 'Cheap'), 'cheap');
        $vipNode = $this->node($this->panel($shop, 'Vip'), 'vip');

        $cheap = $this->plan($shop, '۱۰ گیگ', [$cheapNode->id => 0], 30000);
        $this->plan($shop, '۱۰ گیگ VIP', [$vipNode->id => 0], 60000);
        $this->plan($shop, '۱۰ گیگ VIP (قدیمی)', [$vipNode->id => 0], 30000, 'hidden');

        $account = $this->buy($shop, $cheap, $cheapNode);

        $this->assertStringNotContainsString('Vip', $this->tap($shop, "svcmigrate:{$account->id}"),
            'HIDE must not offer the dearer node');
    }

    public function test_a_stale_button_cannot_reach_the_node_a_hidden_plan_made_look_cheap(): void
    {
        // resolve() re-asks the same list, so the fix has to hold on the APPLY path too — that is
        // the one that actually moves the service, and a button outlives the screen that drew it.
        $shop = $this->shop(['location_change_mode' => LocationChange::HIDE]);
        $cheapNode = $this->node($this->panel($shop, 'Cheap'), 'cheap');
        $vipNode = $this->node($this->panel($shop, 'Vip'), 'vip');

        $cheap = $this->plan($shop, '۱۰ گیگ', [$cheapNode->id => 0], 30000);
        $this->plan($shop, '۱۰ گیگ VIP', [$vipNode->id => 0], 60000);
        $this->plan($shop, '۱۰ گیگ VIP (قدیمی)', [$vipNode->id => 0], 30000, 'hidden');

        $account = $this->buy($shop, $cheap, $cheapNode);
        $before = $account->location_id;

        $this->tap($shop, "svcmigrateto:{$account->id}:{$vipNode->id}");

        $this->assertSame($before, $account->fresh()->location_id,
            'the service must not have moved onto the hidden-priced node');
        $this->assertSame(0, Order::where('type', 'migrate')->where('status', 'paid')->count(),
            'no free migrate order should have been created');
    }

    // ── an unlimited service onto a capped server ───────────────────────

    /**
     * The shop's shape behind «یک کاربر سرویس نامحدود خودش رو تغییر لوکیشن داد به تانل ۱۰ گیگ؛
     * حجمش هنوز نامحدوده»: an unlimited plan on one server, and a tunnel server sold only as a
     * CHEAPER 10 GB plan. The move is wanted — «سرور نامحدود باید بتونه به حجمی تانل هم منتقل بشه» —
     * but the service must arrive as the 10 GB plan, not as an unlimited one.
     *
     * @return array{0:Tenant, 1:Account, 2:Location, 3:Plan}
     */
    private function unlimitedServiceAndACappedTunnel(array $branding = []): array
    {
        $tenant = $this->shop($branding);
        $mainNode = $this->node($this->panel($tenant, 'MAIN'), 'unlimited-node');
        $tunnelNode = $this->node($this->panel($tenant, 'TUNNEL'), 'tunnel-node');

        $unlimited = $this->plan($tenant, 'نامحدود', [$mainNode->id => 0], price: 144000);
        $unlimited->update(['data_limit_gb' => null]);
        $tunnel = $this->plan($tenant, 'تانل ۱۰ گیگ', [$tunnelNode->id => 0], price: 90000);

        $account = $this->buy($tenant, $unlimited->fresh(), $mainNode);
        $this->assertNull(ProvisioningService::remainingGb($account), 'fixture: the service is unlimited');

        return [$tenant, $account, $tunnelNode, $tunnel];
    }

    public function test_an_unlimited_service_is_offered_the_capped_tunnel_with_its_volume_on_the_button(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel();

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$tunnel->id}", $body);
        $this->assertStringContainsString('TUNNEL · 10 گیگ', $body, 'the button says what volume it arrives with');
        $this->assertStringContainsString('سرورهای حجمی', $body);
        $target = MigrationTargets::forAccount($account->fresh(), $tenant, $account->botUser)->first();
        $this->assertSame(10.0, $target['cap_gb'], 'the mini app reads the same list');
    }

    public function test_the_move_onto_the_capped_tunnel_is_confirmed_before_anything_happens(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_price' => 0]);

        $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");

        $this->assertStringContainsString('نامحدود ← ۱۰ گیگ', $body);
        $this->assertStringContainsString("svcmigrateok:{$account->id}:{$tunnel->id}", $body);
        $this->assertNull($this->migrateOrder(), 'nothing moves before the customer confirms');
        $this->assertNull(ProvisioningService::remainingGb($account->fresh()));
    }

    public function test_a_free_move_onto_the_capped_tunnel_lands_with_the_tunnel_plans_volume(): void
    {
        [$tenant, $account, $tunnel, $tunnelPlan] = $this->unlimitedServiceAndACappedTunnel(['location_change_price' => 0]);
        $account->update(['used_traffic_bytes' => 80 * 1073741824]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->amount, 'the tunnel plan is cheaper: no gap');
        $this->assertSame(10.0, (float) $order->meta['cap_gb']);
        $moved = $account->fresh();
        $this->assertSame($tunnel->id, (int) $moved->location_id);
        $this->assertSame(10.0, (float) $moved->data_limit_gb, 'not unlimited on the tunnel');
        $this->assertSame(0, (int) $moved->used_traffic_bytes);
        $this->assertSame(10.0, (float) end(FakePanelAdapter::$createdSpecs)->dataLimitGb, 'and the panel was built with 10 GB');
        $this->assertSame($tunnelPlan->id, $moved->currentPlan()?->id, 'the service is now the tunnel plan');
        $this->assertSame($tunnelPlan->id, (int) $moved->plan_id, 'recorded on the service when the move was applied');
    }

    public function test_a_paid_move_onto_the_capped_tunnel_is_invoiced_then_lands_capped(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_price' => 5000]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $order = $this->migrateOrder();
        $this->assertSame(5000, (int) $order->amount, 'the change fee only');
        $this->assertSame('pending', $order->status);
        $this->assertNull(ProvisioningService::remainingGb($account->fresh()), 'unpaid: still unlimited where it was');

        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame(10.0, (float) $account->fresh()->data_limit_gb);
    }

    public function test_shrink_mode_moves_an_unlimited_service_onto_the_capped_tunnel_with_its_volume(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_mode' => LocationChange::SHRINK]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $this->assertSame(10.0, (float) $account->fresh()->data_limit_gb);
    }

    public function test_shrink_mode_shrinks_the_capped_volume_on_a_dearer_capped_tunnel(): void
    {
        // A capped plan dearer than the unlimited one: SHRINK takes the difference out of the
        // volume the service arrives with — 144 000 / 200 000 of 10 GB.
        $tenant = $this->shop(['location_change_mode' => LocationChange::SHRINK]);
        $mainNode = $this->node($this->panel($tenant, 'MAIN'), 'unlimited-node');
        $tunnelNode = $this->node($this->panel($tenant, 'TUNNEL'), 'tunnel-node');
        $unlimited = $this->plan($tenant, 'نامحدود', [$mainNode->id => 0], price: 144000);
        $unlimited->update(['data_limit_gb' => null]);
        $this->plan($tenant, 'تانل ۱۰ گیگ ویژه', [$tunnelNode->id => 0], price: 200000);
        $account = $this->buy($tenant, $unlimited->fresh(), $mainNode);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnelNode->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnelNode->id}");

        $this->assertSame(7.2, (float) $account->fresh()->data_limit_gb);
    }

    public function test_a_stale_confirm_whose_plan_volume_changed_does_not_move(): void
    {
        [$tenant, $account, $tunnel, $tunnelPlan] = $this->unlimitedServiceAndACappedTunnel();

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $tunnelPlan->update(['data_limit_gb' => 5]);
        $body = $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $this->assertStringContainsString('نامحدود ← ۵ گیگ', $body, 'shown the new terms again');
        $this->assertNull($this->migrateOrder());
    }

    public function test_a_node_sold_both_ways_is_priced_for_an_unlimited_service_by_its_unlimited_plan(): void
    {
        // The tunnel server also sells an unlimited tunnel plan, dearer than the customer's. The
        // service stays unlimited there, under that plan, and the move is billed what it is worth.
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_price' => 0]);
        $tunnelUnlimited = $this->plan($tenant, 'تانل نامحدود', [$tunnel->id => 0], price: 200000);
        $tunnelUnlimited->update(['data_limit_gb' => null]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame($tunnelUnlimited->id, (int) $order->plan_id, 'offered under the unlimited tunnel plan, not the 10 GB one');
        $this->assertSame(56000, (int) $order->amount, '200 000 − 144 000');
        $this->assertArrayNotHasKey('cap_gb', $order->meta);
        $this->assertSame('pending', $order->status);
    }

    public function test_a_capped_service_still_moves_onto_the_tunnel_with_its_own_volume(): void
    {
        $tenant = $this->shop();
        $mainNode = $this->node($this->panel($tenant, 'MAIN'), 'main-node');
        $tunnelNode = $this->node($this->panel($tenant, 'TUNNEL'), 'tunnel-node');
        $capped = $this->plan($tenant, '۱۰ گیگ', [$mainNode->id => 0], price: 90000);
        $this->plan($tenant, 'تانل ۱۰ گیگ', [$tunnelNode->id => 0], price: 90000);
        $account = $this->buy($tenant, $capped, $mainNode);
        $account->update(['used_traffic_bytes' => 4 * 1073741824]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnelNode->id}");

        $moved = $account->fresh();
        $this->assertSame($tunnelNode->id, (int) $moved->location_id);
        $this->assertSame(6.0, (float) $moved->data_limit_gb, 'its remaining volume, not the tunnel plan\'s');
    }

    public function test_a_fair_use_service_lands_on_the_capped_tunnel_with_the_tunnel_volume(): void
    {
        // «♾ نامحدود منصفانه»: the panel holds 10 000 GB, which would arrive on the 10 GB tunnel whole.
        $tenant = $this->shop(['location_change_price' => 0]);
        $mainNode = $this->node($this->panel($tenant, 'MAIN'), 'fair-node');
        $tunnelNode = $this->node($this->panel($tenant, 'TUNNEL'), 'tunnel-node');
        $fair = $this->plan($tenant, 'نامحدود', [$mainNode->id => 0], price: 144000);
        $fair->update(['data_limit_gb' => 10000, 'fair_use' => true]);
        $this->plan($tenant, 'تانل ۱۰ گیگ', [$tunnelNode->id => 0], price: 90000);
        $account = $this->buy($tenant, $fair->fresh(), $mainNode);
        $this->assertTrue($account->fresh()->isFairUse(), 'fixture: a fair-use service');

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnelNode->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnelNode->id}");

        $moved = $account->fresh();
        $this->assertSame(10.0, (float) $moved->data_limit_gb);
        $this->assertFalse($moved->isFairUse(), 'and it is no longer presented as unlimited');
    }

    public function test_a_fair_use_service_may_still_move_between_unlimited_nodes(): void
    {
        $tenant = $this->shop(['location_change_price' => 0]);
        $a = $this->node($this->panel($tenant, 'MAIN'), 'fair-a');
        $b = $this->node($this->panel($tenant, 'BACKUP'), 'fair-b');
        $fair = $this->plan($tenant, 'نامحدود', [$a->id => 0], price: 144000);
        $fair->update(['data_limit_gb' => 10000, 'fair_use' => true]);
        $twin = $this->plan($tenant, 'نامحدود (بکاپ)', [$b->id => 0], price: 144000);
        $twin->update(['data_limit_gb' => null]);
        $account = $this->buy($tenant, $fair->fresh(), $a);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$b->id}");

        $this->assertSame($b->id, (int) $account->fresh()->location_id);
        $this->assertSame(10000.0, (float) $account->fresh()->data_limit_gb);
    }

    public function test_shrink_mode_does_not_offer_an_unlimited_service_a_dearer_unlimited_node(): void
    {
        // SHRINK pays for a dearer node with volume. A service that stays unlimited has none to
        // give, so the «free move» onto the dearer unlimited tunnel was a free upgrade.
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_mode' => LocationChange::SHRINK]);
        $dear = $this->plan($tenant, 'تانل نامحدود', [$tunnel->id => 0], price: 200000);
        $dear->update(['data_limit_gb' => null]);

        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$tunnel->id}", $this->tap($tenant, "svcmigrate:{$account->id}"));
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");

        $this->assertNull($this->migrateOrder());
        $this->assertNotSame($tunnel->id, (int) $account->fresh()->location_id);
    }

    public function test_shrink_mode_still_moves_an_unlimited_service_onto_an_equal_unlimited_node(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_mode' => LocationChange::SHRINK]);
        $same = $this->plan($tenant, 'تانل نامحدود', [$tunnel->id => 0], price: 144000);
        $same->update(['data_limit_gb' => null]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");

        $moved = $account->fresh();
        $this->assertSame($tunnel->id, (int) $moved->location_id);
        $this->assertNull(ProvisioningService::remainingGb($moved), 'still unlimited, on a node sold as unlimited');
    }

    public function test_the_move_report_tells_the_customer_the_unlimited_volume_became_the_tunnels(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel();

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $text = MoveReport::summary($this->migrateOrder()->fresh(), $account->fresh());
        $this->assertStringContainsString('نامحدود ← 10 گیگ', $text);
        $this->assertStringContainsString('تانل ۱۰ گیگ', $text);
    }

    // ── a renewal after a move is the plan the service is on now ───────

    public function test_a_renewal_after_the_move_is_priced_and_built_on_the_tunnel_plan(): void
    {
        [$tenant, $account, $tunnel, $tunnelPlan] = $this->unlimitedServiceAndACappedTunnel();
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");

        $this->tap($tenant, "svcrenew:{$account->id}");

        $renewal = Order::where('type', 'renew')->latest('id')->first();
        $this->assertNotNull($renewal);
        $this->assertSame($tunnelPlan->id, (int) $renewal->plan_id, 'renewed on the plan the service is on now');
        $this->assertSame(90000, (int) $renewal->amount, 'at the 10 GB tunnel price, not the unlimited one');
    }

    public function test_a_renewal_after_a_move_onto_a_dearer_twin_is_priced_at_the_twin(): void
    {
        // The gap was paid once for the rest of the period; every renewal after it used to be the
        // cheap plan's price on the dear server.
        [$tenant, $account, $vip] = $this->shopWithADearTwin(['location_change_price' => 0]);
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");
        app(OrderService::class)->markPaid($this->migrateOrder()->fresh());
        $this->assertSame($vip->id, (int) $account->fresh()->location_id);

        $this->tap($tenant, "svcrenew:{$account->id}");

        $this->assertSame(60000, (int) Order::where('type', 'renew')->latest('id')->value('amount'));
    }

    public function test_every_other_renewal_quote_reads_the_plan_the_service_is_on_now(): void
    {
        [$tenant, $account, $tunnel, $tunnelPlan] = $this->unlimitedServiceAndACappedTunnel();
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");
        $moved = $account->fresh();

        $this->assertSame(90000, AutoRenewInvite::price($moved, $moved->botUser), 'the auto-renew card and the cron');
        $this->assertSame($tunnelPlan->id, StarSubscriptions::plan($moved)?->id, 'the Stars subscription');
        $this->assertSame('تانل ۱۰ گیگ', AdminServiceScreen::planLabel($moved), 'the admin card names it');
    }

    public function test_a_service_never_moved_still_renews_on_the_plan_it_was_bought_on(): void
    {
        [$tenant, $account] = $this->shopWithADearNode();

        $this->tap($tenant, "svcrenew:{$account->id}");

        $renewal = Order::where('type', 'renew')->latest('id')->first();
        $this->assertSame((int) $account->order->plan_id, (int) $renewal->plan_id);
        $this->assertSame(30000, (int) $renewal->amount);
    }

    public function test_a_failed_or_unpaid_move_does_not_change_the_plan_a_renewal_uses(): void
    {
        [$tenant, $account, $tunnel] = $this->unlimitedServiceAndACappedTunnel(['location_change_price' => 5000]);
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$tunnel->id}");
        $this->tap($tenant, "svcmigrateok:{$account->id}:{$tunnel->id}");
        $this->assertSame('pending', $this->migrateOrder()->status);

        $this->assertSame((int) $account->order->plan_id, $account->fresh()->currentPlan()?->id);
    }

    // ── one move at a time ──────────────────────────────────────────────

    public function test_a_second_tap_while_a_move_is_being_built_mints_nothing(): void
    {
        // A double tap on a free move: the first order is paid and being built, the cap only counts
        // a move once it lands, so the second tap used to mint a second free move.
        [$tenant, $account, $vip] = $this->shopWithADearNode(['location_change_mode' => LocationChange::SHRINK, 'max_location_changes' => 1]);
        $inFlight = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $account->order->plan_id,
            'type' => 'migrate', 'status' => 'provisioning', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $vip->id, 'migrate' => true],
        ]);

        $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $this->assertStringContainsString('لوکیشن سرویس عوض نمی‌شود', $body);
        $this->assertSame($inFlight->id, (int) $this->migrateOrder()->id, 'no second order');
    }

    public function test_a_move_waits_for_a_renewal_that_is_paid_and_not_yet_applied(): void
    {
        [$tenant, $account, $vip] = $this->shopWithADearNode();
        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $account->order->plan_id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 30000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$vip->id}");

        $this->assertNull($this->migrateOrder());
    }

    public function test_a_tap_while_another_tap_holds_the_service_mints_nothing(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'MAIN');
        $a = $this->node($panel, 'DE-a');
        $b = $this->node($panel, 'DE-b');
        $plan = $this->plan($tenant, '۱۰ گیگ', [$a->id => 0, $b->id => 0], price: 30000);
        $account = $this->buy($tenant, $plan, $a);

        $held = Cache::lock('move:'.$account->id, 15);
        $this->assertTrue($held->get());
        try {
            $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$b->id}");
        } finally {
            $held->release();
        }

        $this->assertStringContainsString('درخواست قبلی شما در حال انجام است', $body);
        $this->assertNull($this->migrateOrder());

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$b->id}");
        $this->assertSame($b->id, (int) $account->fresh()->location_id, 'and once it is free the move goes through');
    }
}
