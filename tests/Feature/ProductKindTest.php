<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ProductKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What a catalogue row IS, separated from how it is delivered.
 *
 * A «محصول آماده» was a `plans` row with `is_manual = true` — a VPN plan wearing a flag — and it
 * inherited the whole shape of one. The create wizard asked for volume and protocols and the seller
 * answered «۰» to the ones that meant nothing; the customer's card offered «📊 مصرف», «🔗 دریافت لینک
 * و QR» and «🧩 تغییر لوکیشن» over a pre-made account, every one of which is either meaningless or a
 * button that refuses.
 *
 * `kind` is not `is_manual`. That one says «delivered from a pool rather than built on a panel»,
 * which is a mechanism a VPN plan may legitimately use. `kind` says what is being SOLD, which is
 * what decides which questions to ask and which card to draw — and it is derived from `is_manual`
 * for every existing row, so a shop that has never heard of it keeps the catalogue it had.
 */
class ProductKindTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 5901;

    private const BUYER = 5902;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "kind{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:KIND{$n}", 'bot_username' => "kindbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function category(Tenant $tenant, string $name, string $kind = ProductKind::VPN): Category
    {
        return Category::create([
            'tenant_id' => $tenant->id, 'name' => $name, 'kind' => $kind,
            'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 1,
        ]);
    }

    private function product(Tenant $tenant, Category $category, string $name = 'کانفیگ آماده'): Plan
    {
        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 90000,
            'is_active' => true, 'is_manual' => true, 'kind' => ProductKind::PRODUCT,
            'visibility' => 'public', 'warranty_days' => 7,
        ]);
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->firstOrFail();
    }

    private function sell(Tenant $tenant, Plan $plan): Account
    {
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'user: ali@mail\npass: 1234']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $claim = new \ReflectionMethod(ProvisioningService::class, 'claimManualConfig');
        $claim->setAccessible(true);

        return $claim->invoke(app(ProvisioningService::class), $order, $plan);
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

        /** A product is never asked for a gigabyte figure; a VPN plan always is. */
    public function test_each_kind_is_asked_only_what_applies_to_it(): void
    {
        $tenant = $this->shop();
        $vpn = $this->category($tenant, 'اینترنت');
        $product = $this->category($tenant, 'اکانت', ProductKind::PRODUCT);

        $this->assertTrue(ProductKind::asks($vpn, 'gb'));
        $this->assertTrue(ProductKind::asks($vpn, 'protocols'));

        $this->assertFalse(ProductKind::asks($product, 'gb'));
        $this->assertFalse(ProductKind::asks($product, 'protocols'));
        $this->assertTrue(ProductKind::asks($product, 'warranty'), 'which is the field a product does have');
    }

                            // ── 🛍 the customer's card ─────────────────────────────────────────

    /**
     * The card a VPN plan gets is wrong for a product.
     *
     * Usage over a pre-made account is a number that means nothing; the link, the location change
     * and the doctor are buttons that cannot do anything — and a card full of buttons that refuse is
     * how a customer learns to stop tapping them.
     */
    public function test_a_product_gets_its_own_card_rather_than_the_vpn_one(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'اکانت‌ها', ProductKind::PRODUCT);
        $account = $this->sell($tenant, $this->product($tenant, $category));

        $body = $this->tap($tenant, "svc:{$account->id}", from: self::BUYER);

        $this->assertStringNotContainsString('📊 مصرف', $body);
        $this->assertStringNotContainsString("svclink:{$account->id}", $body);
        $this->assertStringNotContainsString("svcmigrate:{$account->id}", $body);
        $this->assertStringNotContainsString("svcdoc:{$account->id}", $body);
        $this->assertStringNotContainsString("svctraffic:{$account->id}", $body);
    }

    public function test_the_product_card_shows_what_the_buyer_actually_needs(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'اکانت‌ها', ProductKind::PRODUCT);
        $account = $this->sell($tenant, $this->product($tenant, $category, 'اسپاتیفای ۳ ماهه'));

        $body = $this->tap($tenant, "svc:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString('اسپاتیفای ۳ ماهه', $body);
        $this->assertStringContainsString('اعتبار تا', $body);
        $this->assertStringContainsString('گارانتی تعویض', $body);
        $this->assertStringContainsString('copy_text', $body, 'what they were given, copyable');
        $this->assertStringContainsString("repask:{$account->id}", $body);
        $this->assertStringContainsString('menu:support', $body);
    }

    public function test_a_vpn_service_keeps_the_card_it_always_had(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $category = $this->category($tenant, 'یک ماهه');
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۳۰ گیگ',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 100000,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e1', 'sub_token' => 't1',
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ]);

        $body = $this->tap($tenant, "svc:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString('📊 مصرف', $body);
        $this->assertStringContainsString("svclink:{$account->id}", $body);
    }

    // ── 🛍 the buy menu grows a root ───────────────────────────────────

    public function test_products_get_their_own_root_rather_than_a_flat_list_beside_the_servers(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'اکانت‌ها', ProductKind::PRODUCT);
        $plan = $this->product($tenant, $category);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'x']);

        $body = $this->tap($tenant, 'menu:buy', from: self::BUYER);

        $this->assertStringContainsString('buyproducts', $body);
        $this->assertStringContainsString('🛍 سرویس‌های آماده', $body);
    }

    /**
     * The category the seller picked was a setting the customer never saw.
     *
     * Categories only ever appeared UNDER a server, and a product has none — so «فروش دستی» asked for
     * a category, stored it, and listed every product flat regardless.
     */
    public function test_products_are_grouped_by_their_category(): void
    {
        $tenant = $this->shop();
        $ai = $this->category($tenant, 'هوش مصنوعی', ProductKind::PRODUCT);
        $music = $this->category($tenant, 'موزیک', ProductKind::PRODUCT);
        foreach ([[$ai, 'جمنای'], [$music, 'اسپاتیفای']] as [$cat, $name]) {
            $plan = $this->product($tenant, $cat, $name);
            ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'x-'.$name]);
        }

        $roots = $this->tap($tenant, 'buyproducts', from: self::BUYER);
        $this->assertStringContainsString('هوش مصنوعی', $roots);
        $this->assertStringContainsString('موزیک', $roots);

        $inAi = $this->tap($tenant, "buypcat:{$ai->id}", from: self::BUYER);
        $this->assertStringContainsString('جمنای', $inAi);
        $this->assertStringNotContainsString('اسپاتیفای', $inAi);
    }

    /** A menu of one is a tap that asks nothing. */
    public function test_a_shop_with_one_product_category_skips_the_extra_step(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'اکانت‌ها', ProductKind::PRODUCT);
        $plan = $this->product($tenant, $category, 'تک‌محصول');
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'x']);

        $body = $this->tap($tenant, 'buyproducts', from: self::BUYER);

        $this->assertStringContainsString('تک‌محصول', $body, 'straight to the products');
        $this->assertStringNotContainsString('buypcat:', $body);
    }

    public function test_a_sold_out_product_is_marked_here_too(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'اکانت‌ها', ProductKind::PRODUCT);
        $plan = $this->product($tenant, $category, 'ناموجود');
        // A manual product with an empty pool is sold out.

        $body = $this->tap($tenant, 'buyproducts', from: self::BUYER);

        $this->assertStringContainsString("buyprod:{$plan->id}", $body);
        $this->assertStringContainsString('⛔️ =', $body, 'and the legend says what the mark means');
    }

    public function test_a_shop_with_no_products_is_offered_no_product_root(): void
    {
        $tenant = $this->shop();

        $this->assertStringNotContainsString('buyproducts', $this->tap($tenant, 'menu:buy', from: self::BUYER));
    }

        public function test_the_plan_wizard_still_walks_a_vpn_category(): void
    {
        $tenant = $this->shop();
        $vpn = $this->category($tenant, 'یک ماهه');

        $this->assertStringContainsString('نام پلن را بفرستید', $this->tap($tenant, "plancat:{$vpn->id}"));
    }
}
