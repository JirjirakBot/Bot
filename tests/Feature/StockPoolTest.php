<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use App\Support\PlanStock;
use App\Support\When;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «محصولات آماده» — the pool, as stock a seller can actually manage.
 *
 * A stock item was one column of text and nothing else, which is where every weakness in this
 * feature came from. The seller could read two numbers («۴۰ آماده، ۱۲ فروخته») and could not see a
 * single row: not to check what they had stocked, not to find the one a customer is asking about,
 * not to remove one bad line without emptying the whole pool. What they kept instead was a
 * spreadsheet.
 *
 * ── The expiry is the half that was costing money ───────────────────────────────────────────
 *
 * Expiry was computed at the moment of sale as «now + the plan's duration». Right for a service
 * built on a panel, wrong for stock: a config created a month ago and dying on a fixed date was
 * sold as «۳۰ روز» and lasted three, and the seller heard about it from the customer. An item may
 * now carry its own date — and once it has, that date governs the sale, the stock count, and
 * whether the item is handed out at all.
 */
class StockPoolTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7701;

    private const BUYER = 7702;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pool{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:POOL{$n}", 'bot_username' => "poolbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function product(Tenant $tenant, int $days = 30): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'کانفیگ آماده',
            'data_limit_gb' => 30, 'duration_days' => $days, 'price_retail' => 90000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'kind' => 'product',
        ]);
    }

    private function stock(Tenant $tenant, Plan $plan, string $config, array $attrs = []): ManualConfig
    {
        return ManualConfig::create(array_merge([
            'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => $config,
        ], $attrs));
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->firstOrFail();
    }

    /** Sell one item from the pool the way a paid order does. */
    private function sell(Tenant $tenant, Plan $plan): Account
    {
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
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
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

    // ── 📋 the pool has rows now ────────────────────────────────────────

    public function test_the_stock_list_shows_every_item_and_pages(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        for ($i = 1; $i <= 10; $i++) {
            $this->stock($tenant, $plan, 'vless://uuid@host:443#cfg-'.sprintf('%02d', $i));
        }

        $first = $this->tap($tenant, "mstock:{$plan->id}:0");
        $second = $this->tap($tenant, "mstock:{$plan->id}:1");

        $this->assertStringContainsString('cfg-01', $first);
        $this->assertStringContainsString('cfg-10', $second, 'the tenth item has to be reachable');
        $this->assertStringContainsString('صفحه ۲ از ۲', $second);
    }

    /**
     * Forty rows that all start «vless://» are forty rows nobody can tell apart.
     *
     * The config's own «#» fragment is the name it already carries, so it is what the list shows
     * until the seller gives the item a title of their own.
     */
    public function test_an_item_is_named_by_its_own_fragment_until_the_seller_titles_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#آلمان-شمارهٔ-۳');

        $this->assertStringContainsString('آلمان-شمارهٔ-۳', $this->tap($tenant, "mstock:{$plan->id}:0"));

        $this->tap($tenant, "mset:title:{$item->id}");
        $this->type($tenant, 'اکانت یدکی');

        $this->assertSame('اکانت یدکی', $item->fresh()->title);
        $this->assertStringContainsString('اکانت یدکی', $this->tap($tenant, "mstock:{$plan->id}:0"));
    }

    public function test_a_payload_with_no_fragment_still_gets_a_recognisable_row(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://uuid@host:443?type=tcp');

        $this->assertStringContainsString('…', $this->tap($tenant, "mstock:{$plan->id}:0"));
    }

    public function test_the_item_card_shows_the_payload_and_a_way_to_copy_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://secret@host:443#one');

        $body = $this->tap($tenant, "mitem:{$item->id}");

        $this->assertStringContainsString('vless://secret@host:443', $body);
        $this->assertStringContainsString('copy_text', $body, 'a seller checking stock is checking this');
    }

    public function test_an_empty_pool_says_what_to_do_rather_than_nothing(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $body = $this->tap($tenant, "mstock:{$plan->id}:0");

        $this->assertStringContainsString('انبار این محصول خالی است', $body);
        $this->assertStringContainsString("manualadd:{$plan->id}", $body);
    }

    // ── ✏️ the three fields a seller keeps beside a config ─────────────

    public function test_a_private_note_is_stored_and_never_shown_to_the_customer(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#one');

        $this->tap($tenant, "mset:note:{$item->id}");
        $this->type($tenant, 'این را به مشتری شاکی نده');

        $this->assertSame('این را به مشتری شاکی نده', $item->fresh()->note);
        $this->assertStringContainsString('یادداشت شما', $this->tap($tenant, "mitem:{$item->id}"));

        // The customer's own service card is built from the config, never from the seller's notes.
        $this->sell($tenant, $plan->fresh());
        $account = Account::where('tenant_id', $tenant->id)->first();
        $card = $this->tap($tenant, "svc:{$account->id}", from: self::BUYER);
        $this->assertStringNotContainsString('مشتری شاکی', $card);
    }

    public function test_each_field_is_asked_for_on_its_own_and_cleared_with_a_dash(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#one', ['title' => 'قدیمی']);

        $this->tap($tenant, "mset:title:{$item->id}");
        $this->type($tenant, '-');

        $this->assertNull($item->fresh()->title);
    }

    public function test_an_impossible_date_is_refused_rather_than_rolled_into_next_month(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#one');

        $this->tap($tenant, "mset:exp:{$item->id}");
        $body = $this->type($tenant, '۱۴۰۵/۱۲/۳۲');

        $this->assertNull($item->fresh()->expires_on);
        $this->assertStringContainsString('تاریخ نامعتبر', $body);
    }

    /**
     * The prompt's own example — «۱۴۰۵/۰۹/۲۰ یا 2026-12-11» — was being refused: the shared reader
     * wanted a time of day as well, and nobody knows the hour a pre-made account dies.
     */
    public function test_a_bare_date_in_either_calendar_is_accepted_for_the_items_expiry(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#one');

        $this->tap($tenant, "mset:exp:{$item->id}");
        $this->type($tenant, '2027-01-15');
        $this->assertSame('2027-01-15', $item->fresh()->expires_on->toDateString());

        $this->tap($tenant, "mset:exp:{$item->id}");
        $this->type($tenant, '۱۴۰۶/۰۱/۰۱');
        $this->assertSame('2027-03-21', $item->fresh()->expires_on->toDateString(), 'Nowruz 1406');

        $this->assertNull(When::parseDate('2027-02-30'), 'round-tripped, so a day that does not exist is refused');
        $this->assertNull(When::parseDate('2027-01-15 10:00'), 'a time is a different question');
    }

    public function test_an_unknown_field_writes_nothing(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#one');

        $this->tap($tenant, "mset:sideways:{$item->id}");

        $this->assertNull($item->fresh()->title);
    }

    // ── 🗑 one row, not the whole pool ─────────────────────────────────

    public function test_a_single_item_is_deleted_after_a_confirmation(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $keep = $this->stock($tenant, $plan, 'vless://keep@host:443#keep');
        $drop = $this->stock($tenant, $plan, 'vless://drop@host:443#drop');

        $confirm = $this->tap($tenant, "mitemdelask:{$drop->id}");
        $this->assertStringContainsString('drop', $confirm);
        $this->assertSame(2, ManualConfig::where('plan_id', $plan->id)->count(), 'nothing gone yet');

        $this->tap($tenant, "mitemdel:{$drop->id}");

        $this->assertNull($drop->fresh());
        $this->assertNotNull($keep->fresh(), 'the rest of the pool is untouched');
    }

    /**
     * A sold row IS a customer's service — the record of which credential they hold.
     *
     * Editing or deleting one would rewrite somebody's purchase, so the stock screens cannot reach
     * them at all: `stockItem()` scopes to unsold.
     */
    public function test_a_sold_item_cannot_be_edited_or_deleted_from_the_stock_screens(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://sold@host:443#sold');
        $this->sell($tenant, $plan);

        $item = ManualConfig::where('plan_id', $plan->id)->whereNotNull('sold_at')->firstOrFail();

        $this->tap($tenant, "mitemdel:{$item->id}");
        $this->assertNotNull($item->fresh(), 'a sold config is a customer\'s service');

        $this->tap($tenant, "mset:title:{$item->id}");
        $this->type($tenant, 'دستکاری');
        $this->assertNull($item->fresh()->title);
    }

    // ── 📅 the item's own expiry ────────────────────────────────────────

    public function test_an_items_own_date_is_what_the_customer_gets(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $dies = now()->addDays(45)->toDateString();
        $this->stock($tenant, $plan, 'vless://uuid@host:443#soon', ['expires_on' => $dies]);

        $account = $this->sell($tenant, $plan);

        $this->assertSame($dies, $account->expires_at->toDateString(),
            'a config dying on a fixed day must not be sold as «thirty days from now»');
    }

    /**
     * The other half of the same rule. An item that dies BEFORE the plan's duration is up is not
     * «sold with its own date» — that would be a customer paying for thirty days and getting five,
     * which is the seller's problem discovered by the customer. It is not sold at all.
     */
    public function test_an_item_that_dies_before_the_plan_is_up_is_not_sold(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $this->stock($tenant, $plan, 'vless://short@host:443#short', ['expires_on' => now()->addDays(5)->toDateString()]);

        $this->assertSame(0, PlanStock::remaining($plan->fresh()), 'stock that cannot keep the promise is not stock');
        $this->assertTrue(PlanStock::soldOut($plan->fresh()));

        $this->expectException(\RuntimeException::class);
        $this->sell($tenant, $plan);
    }

    public function test_an_item_that_dies_exactly_when_the_plan_does_still_counts(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $this->stock($tenant, $plan, 'vless://edge@host:443#edge', ['expires_on' => now()->addDays(30)->toDateString()]);

        $this->assertSame(1, PlanStock::remaining($plan->fresh()));
        $this->assertSame(['vless://edge@host:443#edge'], $this->sell($tenant, $plan)->configs);
    }

    public function test_the_stock_list_marks_a_short_item_apart_from_a_dead_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $this->stock($tenant, $plan, 'vless://a@host:443#fine');
        $this->stock($tenant, $plan, 'vless://b@host:443#short', ['expires_on' => now()->addDays(5)->toDateString()]);
        $this->stock($tenant, $plan, 'vless://c@host:443#dead', ['expires_on' => now()->subDay()->toDateString()]);

        $body = $this->tap($tenant, "mstock:{$plan->id}:0");

        $this->assertStringContainsString('🟢 fine', $body);
        $this->assertStringContainsString('⏳ short', $body);
        $this->assertStringContainsString('⌛️ dead', $body);
    }

    public function test_the_item_card_says_why_it_is_not_selling(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $item = $this->stock($tenant, $plan, 'vless://b@host:443#short', ['expires_on' => now()->addDays(5)->toDateString()]);

        $this->assertStringContainsString('کوتاه‌تر از مدت محصول', $this->tap($tenant, "mitem:{$item->id}"));
    }

    /** Told while the seller is looking at the date, not discovered later as «ناموجود» with stock in it. */
    public function test_setting_a_date_shorter_than_the_plan_warns_at_once(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $item = $this->stock($tenant, $plan, 'vless://b@host:443#b');

        $this->tap($tenant, "mset:exp:{$item->id}");
        $body = $this->type($tenant, now()->addDays(3)->format('Y-m-d'));

        $this->assertStringContainsString('ثبت شد', $body, 'the date is saved — it is the truth about the item');
        $this->assertStringContainsString('فروخته نمی‌شود', $body);
    }

    public function test_an_item_with_no_date_still_uses_the_products_duration(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $this->stock($tenant, $plan, 'vless://uuid@host:443#plain');

        $account = $this->sell($tenant, $plan);

        $this->assertSame(now()->addDays(30)->toDateString(), $account->expires_at->toDateString());
    }

    /** The one thing this pool must never do: hand a paying customer a dead credential. */
    public function test_a_lapsed_item_is_never_sold(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead', ['expires_on' => now()->subDay()->toDateString()]);
        $this->stock($tenant, $plan, 'vless://alive@host:443#alive');

        $account = $this->sell($tenant, $plan);

        $this->assertSame(['vless://alive@host:443#alive'], $account->configs);
    }

    public function test_a_pool_of_only_lapsed_items_counts_as_sold_out(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead', ['expires_on' => now()->subDay()->toDateString()]);

        $this->assertSame(0, PlanStock::remaining($plan->fresh()));
        $this->assertTrue(PlanStock::soldOut($plan->fresh()), 'a plan whose stock is all dead is not for sale');
    }

    /** Stock with a date goes before stock without, which is the order a seller stocks it in. */
    public function test_the_soonest_expiring_item_is_sold_first(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, days: 30);
        $this->stock($tenant, $plan, 'vless://no-date@host:443#nodate');
        $this->stock($tenant, $plan, 'vless://late@host:443#late', ['expires_on' => now()->addDays(90)->toDateString()]);
        $this->stock($tenant, $plan, 'vless://soon@host:443#soon', ['expires_on' => now()->addDays(40)->toDateString()]);

        $account = $this->sell($tenant, $plan);

        $this->assertSame(['vless://soon@host:443#soon'], $account->configs);
    }

    public function test_the_product_screen_separates_dead_stock_from_live_stock(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://a@host:443#a');
        $this->stock($tenant, $plan, 'vless://b@host:443#b', ['expires_on' => now()->subDay()->toDateString()]);

        $body = $this->tap($tenant, "manualp:{$plan->id}");

        $this->assertStringContainsString('موجودی آماده: 1', $body);
        $this->assertStringContainsString('فروختنی نیست (تاریخ‌گذشته یا کوتاه‌تر از مدت): 1', $body);
    }

    /**
     * The alert the whole feature turns on, with somewhere to tap.
     *
     * The plan-stock alert got restock buttons; the pool alert — the one that actually fires for a
     * ready product — said «خرید بعدی ناموفق خواهد بود» and left the operator to find the product
     * by hand.
     */
    public function test_the_empty_pool_alert_carries_the_restock_buttons(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://last@host:443#last');
        $this->sell($tenant, $plan);

        $alert = new \ReflectionMethod(ProvisioningService::class, 'alertManualPool');
        $alert->setAccessible(true);
        $alert->invoke(app(ProvisioningService::class), $plan->fresh());

        $sent = $this->sent();
        $this->assertStringContainsString('اتمام موجودی', $sent);
        $this->assertStringContainsString("manualbulk:{$plan->id}", $sent, 'straight to restocking');
        $this->assertStringContainsString("manualp:{$plan->id}", $sent, 'and to the product');
    }

    // ── 📦 what has already gone out ───────────────────────────────────

    public function test_the_sold_list_names_the_buyer_and_the_day(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://uuid@host:443#gone');
        $this->sell($tenant, $plan);

        $body = $this->tap($tenant, "msold:{$plan->id}:0");

        $this->assertStringContainsString('gone', $body);
        $this->assertStringContainsString('Ali', $body);
    }

    public function test_a_sold_config_can_be_sent_to_its_buyer_again(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://uuid@host:443#gone');
        $this->sell($tenant, $plan);
        $item = ManualConfig::where('plan_id', $plan->id)->whereNotNull('sold_at')->firstOrFail();

        $body = $this->tap($tenant, "msoldsend:{$item->id}");

        $this->assertStringContainsString('دوباره فرستاده شد', $body);
        $this->assertStringContainsString('"chat_id":'.self::BUYER, $body, 'to the buyer, never to whoever tapped it');
        $this->assertStringContainsString('vless://uuid@host:443', $body);
        $this->assertNotNull(AuditLog::where('tenant_id', $tenant->id)->where('action', 'manual_config.resent')->first());
    }

    public function test_an_unsold_item_cannot_be_resent_to_anybody(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://uuid@host:443#stock');

        $body = $this->tap($tenant, "msoldsend:{$item->id}");

        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_product_with_no_sales_says_so(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->assertStringContainsString('هنوز از این محصول چیزی فروخته نشده', $this->tap($tenant, "msold:{$plan->id}:0"));
    }

    // ── 📥 stocking many at once ───────────────────────────────────────

    public function test_a_pasted_list_stocks_one_item_per_line(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $body = $this->type($tenant, "vless://a@host:443#a\nvless://b@host:443#b\n\nvless://c@host:443#c");

        $this->assertSame(3, ManualConfig::where('plan_id', $plan->id)->count(), 'blank lines are not stock');
        $this->assertStringContainsString('3 مورد اضافه شد', $body);
    }

    /**
     * A seller loading a hundred configs does it in several goes — the message cap forces it.
     *
     * Without this, the overlap between two pastes is stocked twice and the same credential is sold
     * to two customers; the second one finds out when their service stops working.
     */
    public function test_a_line_the_pool_already_holds_is_not_stocked_twice(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://already@host:443#already');

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $body = $this->type($tenant, "vless://already@host:443#already\nvless://new@host:443#new");

        $this->assertSame(2, ManualConfig::where('plan_id', $plan->id)->count());
        $this->assertStringContainsString('1 مورد اضافه شد', $body);
        $this->assertStringContainsString('تکراری بود', $body);
    }

    public function test_a_repeated_line_inside_one_paste_is_stocked_once(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://same@host:443#same\nvless://same@host:443#same");

        $this->assertSame(1, ManualConfig::where('plan_id', $plan->id)->count());
    }

    public function test_the_bulk_step_offers_a_file_as_well_as_a_message(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $body = $this->tap($tenant, "manualbulk:{$plan->id}");

        $this->assertStringContainsString('.txt', $body, 'a message is capped at 4096 characters and a file is not');
    }

    /**
     * An item a replacement retired is history, not a service.
     *
     * Its buyer holds a different credential now. Listing it beside the live one with the same
     * «📤» button meant «ارسال دوباره» could hand the customer the dead config back — the exact thing
     * the replacement existed to take away from them.
     */
    public function test_a_replaced_item_is_marked_in_the_sold_list_and_cannot_be_resent(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead');
        $account = $this->sell($tenant, $plan);
        $dead = ManualConfig::where('plan_id', $plan->id)->whereNotNull('sold_at')->firstOrFail();
        $dead->update(['replaced_at' => now()]);
        $this->stock($tenant, $plan, 'vless://fresh@host:443#fresh', ['sold_at' => now(), 'order_id' => $account->order_id]);

        $list = $this->tap($tenant, "msold:{$plan->id}:0");
        $this->assertStringContainsString('⛔️ dead', $list);
        $this->assertStringNotContainsString("msoldsend:{$dead->id}", $list, 'no button onto the dead one');
        $this->assertStringContainsString('fresh', $list);

        $body = $this->tap($tenant, "msoldsend:{$dead->id}");
        $this->assertStringContainsString('کنار گذاشته شده', $body);
        $this->assertStringNotContainsString('"chat_id":'.self::BUYER, $body, 'nothing reached the customer');
    }

    // ── 📎 a file beside the payload ───────────────────────────────────

    /** A document message from the admin, as Telegram delivers one. */
    private function upload(Tenant $tenant, string $fileId, string $name, string $mime, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'document' => ['file_id' => $fileId, 'file_unique_id' => 'u'.$fileId, 'file_name' => $name, 'file_size' => 2048, 'mime_type' => $mime],
        ]]);
    }

    /**
     * The whole life of an attached file: stocked by the seller, handed over at the sale, re-sent
     * from the card when the customer has lost it, and re-sent by the seller from the sold list.
     *
     * By file_id throughout — nothing is downloaded and nothing sits on disk.
     */
    public function test_a_file_attached_to_an_item_rides_with_the_sale_and_can_be_fetched_again(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'ovpn-account-1');

        $this->tap($tenant, "mset:file:{$item->id}");
        $body = $this->upload($tenant, 'FILE-1', 'client.ovpn', 'application/octet-stream');

        $this->assertStringContainsString('پیوست شد', $body);
        $this->assertSame('FILE-1', $item->fresh()->file_id);
        $this->assertSame('client.ovpn', $item->fresh()->file_name);
        $this->assertStringContainsString('📎', $this->tap($tenant, "mstock:{$plan->id}:0"), 'marked on the list');

        $account = $this->sell($tenant, $plan);
        $this->assertSame('FILE-1', $account->meta['file_id'] ?? null, 'the service remembers which file it was sold with');

        // The delivery sends the file beside the payload…
        ConfigDelivery::send($this->fakeBot, self::BUYER, $account->fresh());
        $this->assertStringContainsString('FILE-1', $this->sent());
        $this->assertStringContainsString('client.ovpn', $this->sent());

        // …the buyer's card offers it again…
        $card = $this->tap($tenant, "svc:{$account->id}", from: self::BUYER);
        $this->assertStringContainsString("svcfile:{$account->id}", $card);
        $this->assertStringContainsString('client.ovpn', $card);
        $again = $this->tap($tenant, "svcfile:{$account->id}", from: self::BUYER);
        $this->assertStringContainsString('FILE-1', $again);

        // …and so does the seller's «ارسال دوباره».
        $resent = $this->tap($tenant, "msoldsend:{$item->id}");
        $this->assertStringContainsString('FILE-1', $resent);
    }

    public function test_a_dash_takes_the_file_off_and_text_on_the_file_step_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'acct-2', ['file_id' => 'OLD', 'file_name' => 'old.conf']);

        $this->tap($tenant, "mset:file:{$item->id}");
        $body = $this->type($tenant, 'here is my file');
        $this->assertStringContainsString('فایل را آپلود کنید', $body);
        $this->assertSame('OLD', $item->fresh()->file_id, 'a sentence is not a file');

        $this->type($tenant, '-');
        $this->assertNull($item->fresh()->file_id);
        $this->assertNull($item->fresh()->file_name);
    }

    public function test_a_service_without_a_file_has_no_file_button(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://plain@host:443#plain');
        $account = $this->sell($tenant, $plan);

        $this->assertStringNotContainsString("svcfile:{$account->id}", $this->tap($tenant, "svc:{$account->id}", from: self::BUYER));
        $this->assertStringContainsString('فایلی برای این سرویس ثبت نشده', $this->tap($tenant, "svcfile:{$account->id}", from: self::BUYER));
    }

    /** A document that lands while nobody is on the file step belongs to somebody else. */
    public function test_a_stray_document_attaches_to_nothing(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'acct-3');

        $this->upload($tenant, 'STRAY', 'x.ovpn', 'application/octet-stream');

        $this->assertNull($item->fresh()->file_id);
    }

    // ── ✏️ the payload itself ──────────────────────────────────────────

    public function test_the_payload_can_be_corrected_in_place_but_not_into_a_duplicate(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://typo@host:443#a', ['title' => 'A', 'note' => 'keep me']);
        $this->stock($tenant, $plan, 'vless://other@host:443#b');

        $this->tap($tenant, "mset:cfg:{$item->id}");
        $body = $this->type($tenant, 'vless://other@host:443#b');
        $this->assertStringContainsString('همین حالا در انبار', $body);
        $this->assertSame('vless://typo@host:443#a', $item->fresh()->config, 'two rows, one credential — refused');

        $this->type($tenant, 'vless://fixed@host:443#a');
        $fresh = $item->fresh();
        $this->assertSame('vless://fixed@host:443#a', $fresh->config);
        $this->assertSame('A', $fresh->title, 'the notes beside it are untouched');
        $this->assertSame('keep me', $fresh->note);
    }

    /** The loader splits BYTES into lines; a screenshot dropped here would have become a pool of garbage. */
    public function test_a_bulk_upload_that_is_not_text_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $body = $this->upload($tenant, 'PNG-1', 'shot.png', 'image/png');

        $this->assertStringContainsString('متنی نیست', $body);
        $this->assertSame(0, ManualConfig::where('plan_id', $plan->id)->count());
    }

    /** Every request the fake bot was asked to send, as one string. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── ➕ what must never be sold on a pool item ──────────────────────

    // ── nobody else gets near any of it ────────────────────────────────

    public function test_a_customer_can_reach_none_of_the_stock_screens(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $item = $this->stock($tenant, $plan, 'vless://secret@host:443#secret');

        foreach (["mstock:{$plan->id}:0", "msold:{$plan->id}:0", "mitem:{$item->id}"] as $data) {
            $this->assertStringNotContainsString('vless://secret', $this->tap($tenant, $data, from: self::BUYER));
        }

        $this->tap($tenant, "mitemdel:{$item->id}", from: self::BUYER);
        $this->assertNotNull($item->fresh());
    }

    public function test_another_shops_stock_is_not_reachable(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $plan = $this->product($other);
        $item = $this->stock($other, $plan, 'vless://theirs@host:443#theirs');

        $this->assertStringNotContainsString('vless://theirs', $this->tap($mine, "mitem:{$item->id}"));

        $this->tap($mine, "mitemdel:{$item->id}");
        $this->assertNotNull($item->fresh());
    }
}
