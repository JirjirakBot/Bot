<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A service the SHOP hands out, on a panel the shop keeps out of its own catalogue.
 *
 * «این هدیه برای معرفی کاربر جدید بود که نساخت… پنل داخل فروشگاه نیست، ولی روش پلن هست… قبلاً یه بار
 * ساخته.» The order failed with `no location to provision on`, twice more on «تلاش مجدد», and then
 * «بازپرداخت هم زدم، پولش نزد به کاربر» — the button said the money had gone back, on an order whose
 * amount was zero.
 *
 * Two separate defects, both about telling the truth:
 *
 *   · «نمایش در فروشگاه» is a rule about what a customer may BUY, and it was being applied to the
 *     node the shop itself had already written on the order;
 *   · a refund that declined to move anything reported success anyway.
 */
class GiftOnHiddenPanelTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 5150;

    private const ADMIN = 1;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function panel(Tenant $tenant, string $name, bool $inShop = true): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
            'meta' => $inShop ? [] : ['shop_hidden' => true],
        ]);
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

    /** @param  list<Location>  $at */
    private function plan(Tenant $tenant, array $at): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'هدیه ۱۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(array_fill_keys(array_map(fn (Location $l) => $l->id, $at), ['price_delta' => 0]));

        return $plan;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER],
            ['first_name' => 'C'],
        );
    }

    /** A free service the shop hands out: no payment, amount 0, the node named by the shop. */
    private function giftOrder(Tenant $tenant, Plan $plan, Location $at): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id, 'gift_claim' => 'ABC123'],
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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

    // ── the node the order already names ────────────────────────────────

    public function test_a_gift_builds_on_a_panel_the_shop_hides_from_its_catalogue(): void
    {
        $tenant = $this->shop();
        $hidden = $this->panel($tenant, 'GIFTBOX', inShop: false);
        $node = $this->node($hidden, 'DE-gift');
        $plan = $this->plan($tenant, [$node]);

        $account = app(ProvisioningService::class)->provision($this->giftOrder($tenant, $plan, $node));

        $this->assertSame($hidden->id, (int) $account->panel_id, 'the shop chose this node itself');
        $this->assertSame($node->id, (int) $account->location_id);
        $this->assertSame('active', $account->status);
    }

    public function test_a_sale_still_refuses_to_fail_over_onto_a_hidden_panel(): void
    {
        // The other half, and the reason the clause exists: «panelDelete tells the seller to disable
        // a panel so new sales stop». A node the shop did NOT name is still judged as a sale.
        $tenant = $this->shop();
        $live = $this->panel($tenant, 'LIVE');
        $hidden = $this->panel($tenant, 'RETIRED', inShop: false);
        $liveNode = $this->node($live, 'DE-live');
        $hiddenNode = $this->node($hidden, 'DE-retired');
        $plan = $this->plan($tenant, [$liveNode, $hiddenNode]);

        FakePanelAdapter::$failPanelIds = [$live->id];

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $liveNode->id],
        ]);

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('the retired panel must not have caught this sale');
        } catch (\Throwable) {
            // expected: the only eligible node failed, and the hidden one was never a candidate
        }

        $this->assertSame(0, Account::where('panel_id', $hidden->id)->count());
    }

    /**
     * Reported a second time as «the same error», and it was not the same error.
     *
     * A referral-reward plan («هدیه») was attached to exactly one server, and that server's panel is
     * `audience = reseller`. The reward goes to an ordinary customer, so the audience gate refuses
     * the only node the plan has and the order dies with `no location to provision on` — the same
     * sentence the shop had already been given for an unrelated cause. Audience is never relaxed,
     * not even for a node the shop named itself, so this configuration can never deliver.
     *
     * The fix is not to relax it. It is to say which gate refused, so the seller can move the plan
     * to a server their customers may actually be served from.
     */
    public function test_a_reseller_only_panel_says_so_when_it_refuses_a_retail_gift(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'ResellerOnly');
        $panel->update(['audience' => 'reseller']);
        $node = $this->node($panel, 'VIP');
        $plan = $this->plan($shop, [$node]);

        $order = $this->giftOrder($shop, $plan, $node);

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('a retail customer must not be served from a reseller-only panel');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('no location to provision on', $e->getMessage());
            $this->assertStringContainsString('VIP', $e->getMessage(), 'the node that refused is named');
            $this->assertStringContainsString('فقط نمایندگان', $e->getMessage(), 'and WHY it refused');
            $this->assertStringContainsString('مشتری عادی', $e->getMessage(), 'and who it was for');
        }

        $this->assertSame(0, Account::where('panel_id', $panel->id)->count());
    }

    /** A plan with no server at all gets its own sentence, not the audience one. */
    public function test_a_plan_with_no_server_attached_says_that_instead(): void
    {
        $shop = $this->shop();
        $plan = $this->plan($shop, []);

        $order = Order::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $this->customer($shop)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['referral_config' => true],
        ]);

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('a plan with no server cannot provision');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('به هیچ سروری وصل نیست', $e->getMessage());
        }
    }

    /** The sale switch being off on the node reads as exactly that. */
    public function test_a_node_with_sales_switched_off_says_so(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'Live');
        $node = $this->node($panel, 'Berlin');
        $plan = $this->plan($shop, [$node]);
        $node->update(['sale_enabled' => false]);

        $order = $this->giftOrder($shop, $plan, $node);

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('a node with sales off cannot provision');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('فروش روی این لوکیشن خاموش است', $e->getMessage());
        }
    }

    /**
     * A giveaway order that names NO node still builds on a panel kept out of the shop.
     *
     * Live sequence: the reward order was created before the relaxation existed, so it carries no
     * `location_id`. The seller tapped «🔄 تلاش مجدد» three times and got the identical failure
     * each time, because the fix lived where the order is CREATED and this order predated it. A
     * retry has to be able to repair an order, so the decision belongs here too.
     */
    public function test_a_shop_issued_order_with_no_node_named_still_builds_on_a_hidden_panel(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'Hidden', inShop: false);
        $node = $this->node($panel, 'VIP');
        $plan = $this->plan($shop, [$node]);

        $order = Order::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $this->customer($shop)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['referral_config' => true],   // no location_id: the shape that kept failing
        ]);

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertSame($panel->id, (int) $account->panel_id, 'the gift must build on the hidden panel');
    }

    /** A PURCHASE with no node named is still refused there — the relaxation is for giveaways only. */
    public function test_a_purchase_is_still_refused_on_a_panel_taken_out_of_the_shop(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'Hidden2', inShop: false);
        $node = $this->node($panel, 'VIP2');
        $plan = $this->plan($shop, [$node]);

        $order = Order::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $this->customer($shop)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => [],
        ]);

        try {
            app(ProvisioningService::class)->provision($order);
            $this->fail('a sale must not slide onto a server the seller took out of the shop');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('نمایش در فروشگاه', $e->getMessage());
        }
    }

    public function test_a_node_on_a_dead_panel_is_refused_even_when_the_order_names_it(): void
    {
        // Only «نمایش در فروشگاه» is relaxed for the named node. A panel that cannot build is still
        // a panel that cannot build.
        $tenant = $this->shop();
        $dead = $this->panel($tenant, 'DEAD', inShop: false);
        $dead->update(['status' => 'disabled']);
        $node = $this->node($dead, 'DE-dead');
        $plan = $this->plan($tenant, [$node]);

        $this->expectExceptionMessageMatches('/no location to provision on/');
        app(ProvisioningService::class)->provision($this->giftOrder($tenant, $plan, $node));
    }

    // ── a refund that did nothing must not say it did ───────────────────

    public function test_refunding_a_free_order_says_there_was_nothing_to_refund(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, 'GIFTBOX', inShop: false), 'DE-gift');
        $order = $this->giftOrder($tenant, $this->plan($tenant, [$node]), $node);
        $user = $this->customer($tenant);

        $body = $this->tap($tenant, "provrefund:{$order->id}", from: self::ADMIN);

        $this->assertStringContainsString('پرداختی نداشته', $body);
        $this->assertStringNotContainsString('بازپرداخت انجام شد', $body);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'and nothing was invented to hand back');
        $this->assertNotSame('refunded', $order->fresh()->status, 'nor is the order filed as refunded');
    }

    public function test_a_real_paid_order_is_still_refunded_and_reported(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, 'LIVE'), 'DE-live');
        $plan = $this->plan($tenant, [$node]);
        $user = $this->customer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'failed', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $node->id],
        ]);
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $body = $this->tap($tenant, "provrefund:{$order->id}", from: self::ADMIN);

        $this->assertStringContainsString('بازپرداخت انجام شد', $body);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
        $this->assertSame('refunded', $order->fresh()->status);
    }

    public function test_refunding_a_free_order_by_tracking_code_does_not_announce_money(): void
    {
        // The manual «♻️ بازپرداخت» path has no amount guard of its own — a zero-amount order is
        // «refundable» there in the sense that the service can be taken back. It used to tell the
        // customer «مبلغ ۰ تومان به کیف پول شما بازگردانده شد», which is a message about a
        // transaction that never happened.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, 'GIFTBOX', inShop: false), 'DE-gift');
        $order = $this->giftOrder($tenant, $this->plan($tenant, [$node]), $node);
        app(ProvisioningService::class)->provision($order);
        $user = $this->customer($tenant);

        $body = $this->tap($tenant, "refund:{$order->id}", from: self::ADMIN);

        $this->assertStringContainsString('پرداختی نداشت', $body);
        $this->assertStringNotContainsString('بازپرداخت انجام شد', $body);
        $this->assertStringNotContainsString('به کیف پول شما بازگردانده شد', $body);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_second_tap_says_it_was_already_refunded(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, 'LIVE'), 'DE-live');
        $user = $this->customer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan($tenant, [$node])->id,
            'type' => 'new', 'status' => 'failed', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $node->id],
        ]);
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        $this->tap($tenant, "provrefund:{$order->id}", from: self::ADMIN);
        $body = $this->tap($tenant, "provrefund:{$order->id}", from: self::ADMIN);

        $this->assertStringContainsString('قبلاً بازپرداخت', $body);
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance, 'credited once, not twice');
    }
}
