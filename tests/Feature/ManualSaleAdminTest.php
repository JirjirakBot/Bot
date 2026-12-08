<?php

namespace Tests\Feature;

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
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Manual sales — selling hand-entered configs from a finite pool. 179 statements at 0% coverage.
 *
 * What makes this domain unlike the rest of the catalog is that its inventory is not a number a seller
 * can raise: each config was pasted in by hand, and one sold twice is two customers on one credential
 * watching each other's traffic die. There is no panel to re-read, so nothing downstream can notice a
 * mistake here and correct it.
 *
 * So the test that matters is not «the wizard stored a plan» — it is the end-to-end one: configs added
 * through the admin wizard, two customers buying, and each receiving a DIFFERENT config that is then
 * gone from the pool.
 */
class ManualSaleAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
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

    /** Walk the admin wizard: category → name → price → duration → volume. */
    private function createProduct(
        Tenant $tenant,
        string $name = 'Ready VLESS',
        string $price = '95000',
        string $days = '30',
    ): ?Plan {
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);

        $this->tap($tenant, 'admin:manual');
        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $this->type($tenant, $name);
        // How it reaches the customer — from the pool, the shape every test here stocks.
        // Which unit the price is written in, asked as two buttons before the figure. Toman is what
        // every product here means; the dollar branch has its own tests.
        $this->type($tenant, $price);
        // The last step: how long a config out of the pool lasts. It used to be assumed (30 days)
        // and unsettable. A volume step came after it and no longer does — see
        // test_the_wizard_no_longer_asks_a_gift_card_how_many_gigabytes_it_has.
        $this->type($tenant, $days);

        return Plan::where('tenant_id', $tenant->id)->where('name', $name)->first();
    }

    private function customer(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C'.$telegramId,
        ]);
    }

    // ── the pool is finite, so this is the test that matters ─────────────

    public function test_two_customers_buying_the_same_product_receive_different_configs(): void
    {
        // The whole domain in one test. A pool config sold twice puts two paying customers on one
        // credential; there is no panel behind a manual sale, so nothing downstream would ever notice.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://aaa#one\nvless://bbb#two");

        $provisioner = app(ProvisioningService::class);
        $accounts = [];
        foreach ([7001, 7002] as $telegramId) {
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant, $telegramId)->id,
                'plan_id' => $plan->id, 'type' => 'new', 'status' => 'pending',
                'amount' => 95000, 'currency' => 'IRT', 'meta' => ['manual' => true],
            ]);
            $accounts[] = $provisioner->provision($order);
        }

        $this->assertNotSame(
            $accounts[0]->configs[0],
            $accounts[1]->configs[0],
            'the second buyer must not be handed the first buyer\'s config',
        );
        $this->assertSame(0, ManualConfig::whereNull('sold_at')->count(), 'both configs left the pool');
        $this->assertSame(2, ManualConfig::whereNotNull('order_id')->count(), 'each is stamped with its order');
    }

    public function test_provisioning_the_same_order_twice_does_not_consume_a_second_config(): void
    {
        // Queue retries are ordinary — a job that ran, timed out on its way back and ran again must
        // not burn a config each time, or one paid order silently eats the pool.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://aaa\nvless://bbb\nvless://ccc");

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant, 7003)->id,
            'plan_id' => $plan->id, 'type' => 'new', 'status' => 'pending',
            'amount' => 95000, 'currency' => 'IRT', 'meta' => ['manual' => true],
        ]);

        $first = app(ProvisioningService::class)->provision($order);
        $second = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertSame($first->id, $second->id, 'the same account is returned, not a new one');
        $this->assertSame(2, ManualConfig::whereNull('sold_at')->count(), 'only one config was spent');
        $this->assertSame(1, Account::where('order_id', $order->id)->count());
    }

    public function test_an_empty_pool_refuses_the_sale_before_taking_any_money(): void
    {
        // The refusal has to happen at the storefront. Once a payment exists, the recovery is a manual
        // refund by the seller, which is exactly the situation this saves them from.
        //
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $customer = $this->customer($tenant, 7004);

        $body = $this->tap($tenant, "buyprod:{$plan->id}", from: (int) $customer->telegram_id);

        $this->assertStringContainsString('ناموجود', $body, 'told the product is out of stock');
        $this->assertSame(0, Order::count(), 'and no order was opened');
    }

    public function test_a_stocked_product_opens_an_order_at_the_price_the_admin_set(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant, price: '95000');
        $this->tap($tenant, "manualadd:{$plan->id}");
        $this->type($tenant, 'vless://only-one');
        $customer = $this->customer($tenant, 7005);

        $this->tap($tenant, "buyprod:{$plan->id}", from: (int) $customer->telegram_id);

        $order = Order::first();
        $this->assertNotNull($order, 'a manual buy goes straight to payment — there is no location step');
        $this->assertSame(95000, (int) $order->amount);
        $this->assertTrue((bool) ($order->meta['manual'] ?? false));
    }

    // ── the creation wizard ─────────────────────────────────────────────

    public function test_the_wizard_creates_a_manual_plan_that_needs_no_server(): void
    {
        $plan = $this->createProduct($this->shop(), 'Ready', '120000', days: '90');

        $this->assertNotNull($plan);
        $this->assertTrue((bool) $plan->is_manual);
        $this->assertSame(120000, (int) $plan->price_retail);
        $this->assertSame(['manual'], $plan->protocols, 'the protocol marks it as pool-sold, not a panel product');
        // `duration_days` is what `accounts.expires_at` is written from, so a hard-coded 30 told
        // every customer of a 90-day config the wrong date and fired the expiry reminders two months
        // early. The wizard could not ask for it either, once.
        $this->assertSame(90, (int) $plan->duration_days);
        $this->assertNull($plan->data_limit_gb, 'unlimited until the seller says otherwise');
    }

    /**
     * «حجم هر کانفیگ چند گیگ است؟» was asked of everybody, including sellers of gift cards.
     *
     * ProductKind::fields() says a product is asked for `price`, `dur` and `warranty` and NOT `gb` —
     * «حجم خاصیتِ یک اتصال است؛ اکانت از پیش ساخته ندارد، و ۰ جوابی است که فروشنده مجبور می‌شود از
     * خودش دربیاورد» — and its docblock says the create wizard reads that list. It did not.
     *
     * The field itself stays reachable from «📊 حجم» on the product's own card, for the few shops
     * that really do cap a config pool. What went is the step every other seller had to answer.
     */
    public function test_the_wizard_no_longer_asks_a_gift_card_how_many_gigabytes_it_has(): void
    {
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);

        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $this->type($tenant, 'استیم ۲۰ دلاری');
        // The duration prompt itself is the last, and says so.
        $prompt = $this->type($tenant, '400000');
        $this->assertStringContainsString('۳ از ۳', $prompt);
        $this->assertStringNotContainsString('گیگ', $prompt, 'and it is not about gigabytes');
        $this->assertStringNotContainsString('کانفیگ', $prompt, 'nor about configs — this is a gift card');

        $done = $this->type($tenant, '0');
        $this->assertNotNull(Plan::where('name', 'استیم ۲۰ دلاری')->first(), 'the duration is the last step');
        $this->assertStringContainsString('ساخته شد', $done);
    }

    public function test_a_pooled_config_can_be_sold_with_no_expiry_and_no_volume_cap(): void
    {
        // Zero means «no ceiling» on both steps, and they are stored differently on purpose:
        // `data_limit_gb` is nullable and null IS unlimited everywhere in the bot, while
        // `duration_days` is not nullable, so «no expiry» is a real 0 — which provisionManual reads
        // as «write no expires_at».
        $plan = $this->createProduct($this->shop(), 'Forever', '50000', days: '0');

        $this->assertNotNull($plan);
        $this->assertSame(0, (int) $plan->duration_days);
        $this->assertNull($plan->data_limit_gb);
    }

    public function test_a_duration_that_is_not_a_number_is_refused_instead_of_becoming_no_expiry(): void
    {
        // The same trap the price step was fixed for, one step later: `(int) 'سه ماه'` is 0, and 0 on
        // this step means «never expires» — a product sold forever because of a typo.
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);

        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $this->type($tenant, 'Ready');
        $this->type($tenant, '100000');
        $body = $this->type($tenant, 'سه ماه');

        $this->assertSame(0, Plan::count(), 'nothing was published');
        $this->assertStringContainsString('عدد', $body, 'and the admin is asked again');

        $this->type($tenant, '90');
        $this->assertSame(90, (int) Plan::first()->duration_days);
    }

    public function test_the_last_step_with_no_price_behind_it_publishes_nothing(): void
    {
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => ['awaiting' => 'manualdays']]);

        $body = $this->type($tenant, '30');

        $this->assertSame(0, Plan::count());
        $this->assertStringContainsString('منقضی', $body);
    }

    public function test_the_last_step_refuses_to_publish_when_an_earlier_answer_is_missing(): void
    {
        // A bag carrying a name and a price but no duration — an `awaiting` that outlived its
        // conversation, or a stale one re-armed. `(int) $wizard['days']` on a missing key is 0, which
        // on this field means «never expires»: a product sold forever because of a torn session.
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => [
            'awaiting' => 'manualdays',
            // No name — the bag is torn in the one way the last step cannot recover from, because
            // `store()` reads it and a plan with no name is a button nobody can identify.
            'manual_wizard' => ['cat' => $cat->id, 'price' => 1000],
        ]]);

        $body = $this->type($tenant, '30');

        $this->assertSame(0, Plan::count());
        $this->assertStringContainsString('منقضی', $body);
    }

    public function test_a_free_pooled_product_survives_the_torn_bag_guard(): void
    {
        // The other side of it: zero IS a legal answer on the price and the duration, so the guard
        // has to ask whether the step was ANSWERED, not whether the answer was truthy.
        $plan = $this->createProduct($this->shop(), 'Free sample', '0', days: '0');

        $this->assertNotNull($plan, 'a giveaway with no expiry is a real product');
        $this->assertSame(0, (int) $plan->price_retail);
    }

    public function test_the_duration_and_volume_of_a_pooled_product_can_be_changed_after_it_exists(): void
    {
        // «تو بخش فروش دستی تنظیمات زمان نداره برای فروش کانفیگ‌ها. میزنه نامحدود.» — the detail
        // screen had a price button and nothing for the two figures the customer is actually shown.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant, 'Ready', '95000', days: '30');
        $this->assertNotNull($plan);

        // One tap down since a seller of AI accounts asked for them off the product screen — still
        // reachable, because a config pool needs them.
        $this->assertStringContainsString("manualshape:{$plan->id}", $this->tap($tenant, "manualmore:{$plan->id}"));
        $body = $this->tap($tenant, "manualshape:{$plan->id}");
        $this->assertStringContainsString("pset:dur:{$plan->id}", $body);
        $this->assertStringContainsString("pset:gb:{$plan->id}", $body);

        $this->tap($tenant, "pset:dur:{$plan->id}");
        $this->type($tenant, '365');
        $this->tap($tenant, "pset:gb:{$plan->id}");
        $this->type($tenant, '200');

        $fresh = $plan->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(365, (int) $fresh->duration_days);
        $this->assertSame(200, (int) $fresh->data_limit_gb);
    }

    public function test_a_ready_product_with_no_volume_does_not_say_unlimited(): void
    {
        // A Gemini account's buy button read «اشتراک جمنای · نامحدود | 450,000 تومان».
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant, 'اشتراک جمنای', '450000', days: '30');

        $this->assertStringNotContainsString('نامحدود', PlanLabel::button($plan->fresh()));
        $this->assertStringNotContainsString('نامحدود', $this->tap($tenant, "manualp:{$plan->id}"), 'nor on its own screen');

        $plan->update(['data_limit_gb' => 50]);
        $this->assertStringContainsString('50GB', PlanLabel::button($plan->fresh()), 'a capped pool still shows its cap');
    }

    public function test_any_plan_can_be_set_to_no_expiry_with_zero(): void
    {
        // «پلنی که بوده رو زمانش رو بذاریم رو نامحدود» — a panel plan was floored at one day, so a
        // shop could not sell an unlimited-time plan at all. Zero is «بدون انقضا» on every plan now:
        // provisioning builds it with no date, and renewal leaves the date alone.
        $tenant = $this->shop();
        $manual = $this->createProduct($tenant, 'Ready', '95000', days: '30');
        $this->assertNotNull($manual);

        $panelPlan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $manual->category_id, 'name' => 'Panel plan',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        $this->tap($tenant, "pset:dur:{$manual->id}");
        $this->type($tenant, '0');
        $this->tap($tenant, "pset:dur:{$panelPlan->id}");
        $this->type($tenant, '0');

        $this->assertSame(0, (int) $manual->fresh()->duration_days);
        $this->assertSame(0, (int) $panelPlan->fresh()->duration_days, 'a panel plan can be unlimited too');
        $this->assertFalse($panelPlan->fresh()->hasExpiry());
    }

    public function test_a_price_that_is_not_a_number_is_refused_instead_of_becoming_free(): void
    {
        // Regression. `(int) preg_replace('/\D+/', …)` turned «صد هزار» into 0, so a typo published a
        // product that gave the whole hand-entered pool away — and a drained pool cannot be re-read
        // from a panel the way a mispriced normal plan can just be repriced.
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);

        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $this->type($tenant, 'Ready');
        $body = $this->type($tenant, 'صد هزار تومان');

        $this->assertSame(0, Plan::count(), 'nothing was published');
        $this->assertStringContainsString('عدد', $body, 'and the admin is asked again');

        // The step is still live, so the correction lands without restarting.
        $this->type($tenant, '100000');
        $this->type($tenant, '30');
        $this->type($tenant, '0');
        $this->assertSame(100000, (int) Plan::first()->price_retail);
    }

    public function test_a_price_step_with_no_name_behind_it_publishes_nothing(): void
    {
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => ['awaiting' => 'manualprice']]);

        $body = $this->type($tenant, '50000');

        $this->assertSame(0, Plan::count());
        $this->assertStringContainsString('منقضی', $body);
    }

    public function test_the_wizard_cannot_start_without_a_category_to_file_the_product_under(): void
    {
        $body = $this->tap($this->shop(), 'manualnew');

        $this->assertStringContainsString('دسته‌بندی', $body);
    }

    public function test_a_category_from_another_shop_is_refused(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $cat = Category::create(['tenant_id' => $theirs->id, 'name' => 'X', 'is_visible' => true]);

        $this->tap($mine, "mnewcat:{$cat->id}");
        $this->type($mine, 'Sneaky');

        $this->assertSame(0, Plan::count(), 'the category id came from a callback payload, so this clause is the only check');
    }

    // ── stocking the pool ───────────────────────────────────────────────

    public function test_bulk_add_takes_one_config_per_line_and_ignores_blank_ones(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);

        $this->tap($tenant, "manualbulk:{$plan->id}");
        $body = $this->type($tenant, "vless://a\n\n  \nvless://b\nvless://c\n");

        $this->assertSame(3, ManualConfig::where('plan_id', $plan->id)->count());
        $this->assertStringContainsString('3', $body, 'the count is reported so a mispaste is visible');
    }

    public function test_a_blank_single_config_is_refused_and_the_step_stays_open(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);

        $this->tap($tenant, "manualadd:{$plan->id}");
        $this->type($tenant, '   ');

        $this->assertSame(0, ManualConfig::count());
        $this->assertSame("manualcfg:{$plan->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    public function test_configs_cannot_be_added_to_another_shops_product(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $plan = $this->createProduct($theirs);

        $this->tap($mine, "manualadd:{$plan->id}");
        $body = $this->type($mine, 'vless://injected');

        $this->assertSame(0, ManualConfig::count(), 'a foreign plan id must not accept stock');
        $this->assertStringContainsString('یافت نشد', $body);
    }

    // ── emptying and deleting ───────────────────────────────────────────

    public function test_clearing_the_pool_removes_only_what_is_unsold(): void
    {
        // A sold config's row is the customer's service: it is what `configs` on their account was
        // built from and the only record of which credential they hold. Clearing stock must not touch it.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://sold\nvless://spare");

        $sold = ManualConfig::where('config', 'vless://sold')->first();
        $sold->update(['sold_at' => now()]);

        $this->tap($tenant, "manualclear:{$plan->id}");

        $this->assertSame(1, ManualConfig::count());
        $this->assertNotNull(ManualConfig::find($sold->id), 'the sold config survived');
    }

    public function test_clearing_another_shops_pool_does_nothing(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $plan = $this->createProduct($theirs);
        ManualConfig::create(['tenant_id' => $theirs->id, 'plan_id' => $plan->id, 'config' => 'vless://theirs']);

        $this->tap($mine, "manualclear:{$plan->id}");

        $this->assertSame(1, ManualConfig::count());
    }

    public function test_deleting_a_product_asks_first_and_then_takes_its_configs_with_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://a']);

        // The ask alone must not delete — the confirm step is the only thing between a mis-tap and
        // losing a hand-entered pool.
        $this->tap($tenant, "manualdelask:{$plan->id}");
        $this->assertNotNull(Plan::find($plan->id));

        $this->tap($tenant, "manualdel:{$plan->id}");

        $this->assertNull(Plan::find($plan->id));
        $this->assertSame(0, ManualConfig::count(), 'unsold stock goes with the product');
    }

    public function test_deleting_a_product_keeps_what_was_sold_and_writes_down_both_counts(): void
    {
        // Seen in production: a shop deleted its Gemini product and every item ever sold from it went too —
        // the buyers' links, and with them any way to say which links had gone out and which had not.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $buyer = $this->customer($tenant, 7001);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id, 'type' => 'new', 'status' => 'active', 'amount' => 390000]);
        $sold = ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'https://gemini/sold', 'order_id' => $order->id, 'sold_at' => now()]);
        foreach (['a', 'b', 'c'] as $x) {
            ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => "https://gemini/{$x}"]);
        }

        $this->assertStringContainsString('فروخته شده‌اند پاک نمی‌شوند', $this->tap($tenant, "manualdelask:{$plan->id}"));
        $this->tap($tenant, "manualdel:{$plan->id}");

        $this->assertNull(Plan::find($plan->id));
        $kept = ManualConfig::find($sold->id);
        $this->assertNotNull($kept, "the buyer's purchase survives the product");
        $this->assertSame([$order->id, null], [(int) $kept->order_id, $kept->plan_id]);
        $this->assertSame(1, ManualConfig::count(), 'only the unsold stock went');

        $log = AuditLog::where('action', 'plan.deleted')->sole();
        $this->assertSame([self::ADMIN, 3, 1], [(int) $log->actor_id, $log->changes['unsold_removed'], $log->changes['sold_kept']]);
    }

    public function test_another_shops_product_cannot_be_deleted(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $plan = $this->createProduct($theirs);

        $this->tap($mine, "manualdel:{$plan->id}");

        $this->assertNotNull(Plan::find($plan->id));
    }

    // ── what the admin sees ─────────────────────────────────────────────

    public function test_the_list_counts_unsold_stock_not_every_config_ever_entered(): void
    {
        // An admin restocks by reading this number. Counting sold configs too would show a full pool
        // while customers are being refused.
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://a\nvless://b\nvless://c");
        ManualConfig::where('plan_id', $plan->id)->limit(2)->update(['sold_at' => now()]);

        $this->assertStringContainsString('1 عدد', $this->tap($tenant, 'admin:manual'));
    }

    public function test_the_detail_screen_separates_available_from_sold(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $this->tap($tenant, "manualbulk:{$plan->id}");
        $this->type($tenant, "vless://a\nvless://b");
        ManualConfig::where('plan_id', $plan->id)->limit(1)->update(['sold_at' => now()]);

        $body = $this->tap($tenant, "manualp:{$plan->id}");

        $this->assertStringContainsString('آماده: 1', $body);
        $this->assertStringContainsString('فروخته‌شده: 1', $body);
    }

    public function test_the_empty_pool_hides_the_clear_button_and_a_stocked_one_shows_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);

        $this->assertStringNotContainsString("manualclear:{$plan->id}", $this->tap($tenant, "manualmore:{$plan->id}"));

        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://a']);
        $this->assertStringContainsString("manualclear:{$plan->id}", $this->tap($tenant, "manualmore:{$plan->id}"));
    }

    public function test_a_deleted_product_says_so_instead_of_drawing_an_empty_screen(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        $id = $plan->id;
        $plan->delete();

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "manualp:{$id}"));
    }

    public function test_a_stranger_reaches_none_of_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->createProduct($tenant);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://a']);

        foreach (["manualdel:{$plan->id}", "manualclear:{$plan->id}", 'manualnew'] as $data) {
            $this->tap($tenant, $data, from: 4242);
        }

        $this->assertNotNull(Plan::find($plan->id));
        $this->assertSame(1, ManualConfig::count());
    }

    /**
     * What the row IS, not only how it is delivered. `kind` is what the buyer's card branches on, and
     * a pool product that reached them wearing the VPN card showed «مصرف ۰ گیگ» over a credential
     * nobody can measure.
     */
    public function test_a_new_pool_product_is_a_product_and_not_a_vpn_plan_wearing_a_flag(): void
    {
        $plan = $this->createProduct($this->shop(), 'اسپاتیفای');

        $this->assertNotNull($plan);
        $this->assertSame('product', $plan->kind);
        $this->assertTrue((bool) $plan->is_manual);
    }
}
