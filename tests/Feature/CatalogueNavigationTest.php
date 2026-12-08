<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\ShopExport\ShopExporter;
use App\Support\CategoryOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Three ways the catalogue got easier to walk, asked for by sellers.
 *
 *   · duration tabs above a category's plans — «✅ ۳۰ روز | ۶۰ روز» — so a customer compares plans
 *     of one length instead of reading past every other length between them;
 *   · categories a seller can put in order;
 *   · a short line beside a category's name that says what it is for.
 *
 * Each is held to the same rule: a shop that never touches it sees exactly what it saw before, and
 * a button already sitting in somebody's chat keeps working.
 */
class CatalogueNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7301;

    private const CUSTOMER = 7302;

    private Tenant $tenant;

    private Panel $panel;

    private Location $node;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'cn', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CN', 'bot_username' => 'cnbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['service_name' => false, 'buy_auto_skip' => false],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);

        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $this->node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
    }

    // ── duration tabs ───────────────────────────────────────────────────

    public function test_a_category_with_two_durations_opens_on_the_shortest(): void
    {
        $cat = $this->category('پرو');
        $this->plan($cat, '20 گیگ', 30, 160000);
        $this->plan($cat, '40 گیگ', 30, 320000);
        $this->plan($cat, '60 گیگ', 60, 420000);

        $out = $this->tap("buypc:{$this->panel->id}:{$cat->id}");

        $this->assertStringContainsString('✅ ۳۰ روز', $out, 'the shortest duration is selected');
        $this->assertStringContainsString("buyptab:{$this->panel->id}:{$cat->id}:60", $out, 'and the other is a tab');
        $this->assertStringContainsString('20 گیگ', $out);
        $this->assertStringContainsString('40 گیگ', $out);
        $this->assertStringNotContainsString('60 گیگ', $out, 'a 60-day plan is not on the 30-day tab');
    }

    public function test_tapping_a_tab_shows_only_that_duration(): void
    {
        $cat = $this->category('پرو');
        $this->plan($cat, '20 گیگ', 30, 160000);
        $this->plan($cat, '60 گیگ', 60, 420000);

        $out = $this->tap("buyptab:{$this->panel->id}:{$cat->id}:60");

        $this->assertStringContainsString('✅ ۶۰ روز', $out);
        $this->assertStringContainsString('60 گیگ', $out);
        $this->assertStringNotContainsString('20 گیگ', $out);
    }

    public function test_a_category_with_one_duration_is_exactly_what_it_was(): void
    {
        // Most shops today. Tabs would be a choice between one thing, so there are none.
        $cat = $this->category('اقتصادی');
        $this->plan($cat, '20 گیگ', 30, 160000);
        $this->plan($cat, '40 گیگ', 30, 320000);

        $out = $this->tap("buypc:{$this->panel->id}:{$cat->id}");

        $this->assertStringNotContainsString('buyptab:', $out, 'no tabs for a single duration');
        $this->assertStringNotContainsString('✅', $out);
        $this->assertStringContainsString('20 گیگ', $out);
        $this->assertStringContainsString('40 گیگ', $out);
    }

    public function test_a_stale_tab_falls_back_rather_than_showing_nothing(): void
    {
        // A tab from yesterday's message, for a duration no plan has any more. It has to lead
        // somewhere a customer can buy from, not to an empty list.
        $cat = $this->category('پرو');
        $this->plan($cat, '20 گیگ', 30, 160000);
        $this->plan($cat, '60 گیگ', 60, 420000);

        $out = $this->tap("buyptab:{$this->panel->id}:{$cat->id}:90");

        $this->assertStringContainsString('✅ ۳۰ روز', $out);
        $this->assertStringContainsString('20 گیگ', $out);
    }

    public function test_backing_out_of_an_invoice_returns_to_the_plans_own_tab(): void
    {
        // «🔙» from a 90-day invoice used to reopen the list on its SHORTEST tab — the customer
        // landed among the 30-day plans and had to find their tab again.
        $cat = $this->category('پرو');
        $this->plan($cat, '20 گیگ', 30, 160000);
        $long = $this->plan($cat, '60 گیگ', 60, 420000);

        $out = $this->tap("buypp:{$this->panel->id}:{$long->id}");

        $back = "buyptab:{$this->panel->id}:{$cat->id}:60";
        $this->assertStringContainsString($back, $out, 'the invoice goes back to the 60-day tab');
        $this->assertSame($back, Order::latest('id')->first()->meta['payment_back']);

        $tab = $this->tap($back);
        $this->assertStringContainsString('✅ ۶۰ روز', $tab);
        $this->assertStringNotContainsString('20 گیگ', $tab);
    }

    public function test_a_cancel_can_land_on_a_tab(): void
    {
        // A cancelled discount or name box returns through `orderback:` to `payment_back`, and
        // CancelRouter draws only the targets it knows — an unknown one dropped the customer out
        // of the shop. The tab has to be one of them now that the invoice points at it.
        $this->assertTrue(app(CancelRouter::class)->handles('buyptab:1:2:60'));
    }

    // ── category order ──────────────────────────────────────────────────

    public function test_existing_categories_keep_their_order_until_somebody_moves_one(): void
    {
        // Every category in every shop is at 0 today. They must come out in creation order — the
        // order the admin list already shows — and stay there until a seller changes it.
        $first = $this->category('اقتصادی');
        $second = $this->category('پرو');
        $this->plan($first, 'a', 30, 1000);
        $this->plan($second, 'b', 30, 1000);

        $this->assertSame(['اقتصادی', 'پرو'], $this->customerCategories());
    }

    public function test_moving_a_category_up_is_what_the_customer_then_sees(): void
    {
        $economy = $this->category('اقتصادی');
        $pro = $this->category('پرو');
        $this->plan($economy, 'a', 30, 1000);
        $this->plan($pro, 'b', 30, 1000);

        $this->tap("catord:up:{$pro->id}", self::ADMIN);

        $this->assertSame(['پرو', 'اقتصادی'], $this->customerCategories(), 'the move reached the shop');
    }

    public function test_a_new_category_joins_at_the_end_of_an_arranged_list(): void
    {
        // Created at 0, a newcomer would jump to the TOP of a list the seller just arranged.
        $a = $this->category('الف');
        $b = $this->category('ب');
        $this->tap("catord:up:{$b->id}", self::ADMIN);          // ب, الف

        $this->tap('catnew', self::ADMIN);
        $this->tap('catkind:vpn', self::ADMIN);
        $this->type('ج');
        $this->type('-');                                         // no icon
        $this->type('30');                                        // default duration

        $new = Category::where('tenant_id', $this->tenant->id)->where('name', 'ج')->firstOrFail();
        $this->assertSame([3, 3], CategoryOrder::position($new), 'last, not first');
    }

    public function test_the_card_offers_only_the_moves_that_are_possible(): void
    {
        $top = $this->category('اول');
        $bottom = $this->category('دوم');

        $first = $this->tap("acat:{$top->id}", self::ADMIN);
        $this->assertStringNotContainsString("catord:up:{$top->id}", $first, 'the first cannot go up');
        $this->assertStringContainsString("catord:down:{$top->id}", $first);

        $last = $this->tap("acat:{$bottom->id}", self::ADMIN);
        $this->assertStringContainsString("catord:up:{$bottom->id}", $last);
        $this->assertStringNotContainsString("catord:down:{$bottom->id}", $last, 'the last cannot go down');
    }

    public function test_a_vpn_category_moves_only_among_vpn_categories(): void
    {
        // A product category is never shown beside a VPN one. Swapping with it would be a tap that
        // changed nothing on either screen.
        $vpn = $this->category('وی‌پی‌ان');
        $product = $this->category('محصول', ['kind' => 'product']);

        $this->tap("catord:up:{$vpn->id}", self::ADMIN);

        $this->assertSame([1, 1], CategoryOrder::position($vpn->fresh()), 'alone in its own list');
        $this->assertSame([1, 1], CategoryOrder::position($product->fresh()));
    }

    public function test_another_shops_category_cannot_be_moved(): void
    {
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OT', 'bot_username' => 'otbot',
        ]);
        $theirs = Category::create(['tenant_id' => $other->id, 'name' => 'x', 'is_visible' => true, 'sort_order' => 7]);

        $this->tap("catord:up:{$theirs->id}", self::ADMIN);

        $this->assertSame(7, (int) $theirs->fresh()->sort_order, 'untouched');
    }

    // ── category subtitle ───────────────────────────────────────────────

    public function test_a_category_without_a_subtitle_is_drawn_exactly_as_before(): void
    {
        // Every existing category. Nothing changes until a seller writes one.
        $cat = $this->category('اقتصادی', ['icon' => '🟢']);
        $this->plan($cat, 'a', 30, 1000);

        $this->assertSame(['🟢 اقتصادی'], $this->customerCategories());
    }

    public function test_a_subtitle_rides_beside_the_name_on_the_customers_button(): void
    {
        $cat = $this->category('اقتصادی', ['icon' => '🟢', 'subtitle' => 'حجم محدود برای کاربران عادی']);
        $this->plan($cat, 'a', 30, 1000);

        $this->assertSame(['🟢 اقتصادی | حجم محدود برای کاربران عادی'], $this->customerCategories());
    }

    public function test_the_create_wizard_is_exactly_as_long_as_it_was(): void
    {
        // The subtitle is optional and most categories never want one, so it is NOT a question in
        // the wizard every admin already knows: name, icon, duration — then done.
        $this->tap('catnew', self::ADMIN);
        $this->tap('catkind:vpn', self::ADMIN);
        $this->type('پرو');
        $prompt = $this->type('🔵');
        $this->assertStringContainsString('مدت پیش‌فرض', $prompt, 'straight from the icon to the duration');
        $this->assertStringNotContainsString('توضیح کوتاه', $prompt);

        $done = $this->type('30');

        $cat = Category::where('tenant_id', $this->tenant->id)->where('name', 'پرو')->firstOrFail();
        $this->assertNull($cat->subtitle);
        // …and it is one tap away the moment the category exists, for the sellers who want it.
        $this->assertStringContainsString("catsubask:{$cat->id}", $done);
    }

    public function test_the_card_writes_changes_and_clears_it(): void
    {
        $cat = $this->category('اقتصادی');

        $this->tap("catsubask:{$cat->id}", self::ADMIN);
        $this->type('برای کاربران عادی');
        $this->assertSame('برای کاربران عادی', $cat->fresh()->subtitle, 'written');

        $this->tap("catsubask:{$cat->id}", self::ADMIN);
        $this->type('حجم محدود');
        $this->assertSame('حجم محدود', $cat->fresh()->subtitle, 'changed');

        $this->tap("catsubask:{$cat->id}", self::ADMIN);
        $this->type('-');
        $this->assertNull($cat->fresh()->subtitle, 'cleared');
    }

        public function test_renaming_a_category_is_what_the_customer_then_sees(): void
    {
        $cat = $this->category('پرر');
        $this->plan($cat, '20 گیگ', 30, 160000);

        $this->tap("catnameask:{$cat->id}", self::ADMIN);
        $this->type('پرو');

        $this->assertSame('پرو', $cat->fresh()->name);
        $this->assertSame(['پرو'], $this->customerCategories());
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'the step is done');
    }

    public function test_a_blank_name_is_refused_and_asked_again(): void
    {
        $cat = $this->category('پرو');

        $this->tap("catnameask:{$cat->id}", self::ADMIN);
        $this->type('   ');

        $this->assertSame('پرو', $cat->fresh()->name);
        $this->assertSame("catnameed:{$cat->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_the_icon_is_changed_and_can_be_removed(): void
    {
        $cat = $this->category('پرو', ['icon' => '🔵']);

        $this->tap("caticonask:{$cat->id}", self::ADMIN);
        $this->type('🟢');
        $this->assertSame('🟢', $cat->fresh()->icon);

        $this->tap("caticonask:{$cat->id}", self::ADMIN);
        $this->type('-');
        $this->assertNull($cat->fresh()->icon);
    }

    public function test_the_default_duration_is_changed_and_a_non_number_is_refused(): void
    {
        // Refused, not defaulted to 30: the admin is replacing a value they can see.
        $cat = $this->category('پرو', ['default_duration_days' => 90]);

        $this->tap("catdurask:{$cat->id}", self::ADMIN);
        $this->type('یک ماه');
        $this->assertSame(90, (int) $cat->fresh()->default_duration_days);

        $this->type('۶۰');
        $this->assertSame(60, (int) $cat->fresh()->default_duration_days, 'Persian digits read');
    }

    public function test_another_shops_category_cannot_be_renamed(): void
    {
        $other = Tenant::create([
            'slug' => 'cn2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CN2', 'bot_username' => 'cn2bot',
        ]);
        $theirs = Category::create(['tenant_id' => $other->id, 'name' => 'مال آن‌ها', 'is_visible' => true]);

        $this->tap("catnameask:{$theirs->id}", self::ADMIN);
        $this->type('نفوذ');

        $this->assertSame('مال آن‌ها', $theirs->fresh()->name);
    }

    public function test_a_long_subtitle_is_cut_to_what_fits_on_the_button(): void
    {
        $cat = $this->category('اقتصادی');

        $this->tap("catsubask:{$cat->id}", self::ADMIN);
        $this->type(str_repeat('ب', 200));

        $this->assertSame(60, mb_strlen((string) $cat->fresh()->subtitle));
    }

    public function test_another_shops_category_subtitle_cannot_be_written(): void
    {
        $other = Tenant::create([
            'slug' => 'other2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OT2', 'bot_username' => 'ot2bot',
        ]);
        $theirs = Category::create(['tenant_id' => $other->id, 'name' => 'x', 'is_visible' => true]);

        $this->tap("catsubask:{$theirs->id}", self::ADMIN);
        $this->type('نفوذ');

        $this->assertNull($theirs->fresh()->subtitle);
    }

    // ── «📄 متن بالای محصولات» ───────────────────────────────────────────

    public function test_the_intro_is_written_changed_and_cleared_from_the_card(): void
    {
        $cat = $this->category('ChatGPT', ['kind' => 'product']);

        $card = $this->tap("acat:{$cat->id}", self::ADMIN);
        $this->assertStringContainsString("catintroask:{$cat->id}", $card);
        $this->assertStringNotContainsString('catintrodelask:', $card, 'nothing to delete yet');

        $this->tap("catintroask:{$cat->id}", self::ADMIN);
        $this->type("اشتراک رسمی روی حساب خودتان.\nپرداخت قانونی.");
        $this->assertSame("اشتراک رسمی روی حساب خودتان.\nپرداخت قانونی.", $cat->fresh()->intro, 'written, line breaks kept');

        $card = $this->tap("acat:{$cat->id}", self::ADMIN);
        $this->assertStringContainsString("catintrodelask:{$cat->id}", $card);

        $this->tap("catintroask:{$cat->id}", self::ADMIN);
        $this->type('متن تازه');
        $this->assertSame('متن تازه', $cat->fresh()->intro, 'changed');

        $this->tap("catintroask:{$cat->id}", self::ADMIN);
        $this->type('-');
        $this->assertNull($cat->fresh()->intro, 'cleared with «-»');

        $cat->update(['intro' => 'باز هم']);
        $confirm = $this->tap("catintrodelask:{$cat->id}", self::ADMIN);
        $this->assertStringContainsString("catintrodelok:{$cat->id}", $confirm);
        $this->assertSame('باز هم', $cat->fresh()->intro, 'asking deletes nothing');
        $this->tap("catintrodelok:{$cat->id}", self::ADMIN);
        $this->assertNull($cat->fresh()->intro, 'cleared with the button, once confirmed');
    }

    public function test_a_long_intro_is_cut_and_the_seller_is_told(): void
    {
        $cat = $this->category('ChatGPT', ['kind' => 'product']);

        $this->tap("catintroask:{$cat->id}", self::ADMIN);
        $out = $this->type(str_repeat('ب', 900));

        $this->assertSame(600, mb_strlen((string) $cat->fresh()->intro));
        $this->assertStringContainsString('کوتاه شد', $out);
    }

        public function test_the_customer_reads_the_intro_above_vpn_plans_too(): void
    {
        $cat = $this->category('پرو', ['intro' => 'مناسب گیم و استریم']);
        $this->plan($cat, '20 گیگ', 30, 160000);

        $out = $this->tap("buypc:{$this->panel->id}:{$cat->id}");

        $this->assertStringContainsString('مناسب گیم و استریم', $out);
    }

    public function test_the_servers_plan_list_shows_the_category_intro_on_every_tab(): void
    {
        $cat = $this->category('پرو', ['intro' => 'مناسب گیم و استریم']);
        $this->plan($cat, '20 گیگ', 30, 160000);
        $this->plan($cat, '60 گیگ', 60, 420000);

        $this->assertStringContainsString('مناسب گیم و استریم', $this->tap("buypc:{$this->panel->id}:{$cat->id}"));
        $this->assertStringContainsString('مناسب گیم و استریم', $this->tap("buyptab:{$this->panel->id}:{$cat->id}:60"), 'and on every duration tab');
    }

    public function test_a_group_with_inner_categories_shows_its_intro_above_them(): void
    {
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['virtual_services' => true])]);
        $group = $this->category('هوش مصنوعی', ['kind' => 'product', 'intro' => 'ابزارهای هوش مصنوعی روی حساب خودتان']);
        $inner = $this->category('ChatGPT', ['kind' => 'product', 'parent_id' => $group->id]);
        $this->product($inner, 'ChatGPT Plus');
        $this->product($group, 'Gemini Pro');

        $text = json_decode(trim(explode("\n", $this->tap("buypcat:{$group->id}"))[0]), true)['text'] ?? '';

        $this->assertSame("🛍 هوش مصنوعی\n\nابزارهای هوش مصنوعی روی حساب خودتان\n\n📂 یک مورد را انتخاب کنید:", $text);
    }

    public function test_a_group_without_an_intro_reads_exactly_as_before(): void
    {
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['virtual_services' => true])]);
        $group = $this->category('هوش مصنوعی', ['kind' => 'product']);
        $inner = $this->category('ChatGPT', ['kind' => 'product', 'parent_id' => $group->id]);
        $this->product($inner, 'ChatGPT Plus');
        $this->product($group, 'Gemini Pro');

        $text = json_decode(trim(explode("\n", $this->tap("buypcat:{$group->id}"))[0]), true)['text'] ?? '';

        $this->assertSame("🛍 هوش مصنوعی\n📂 یک مورد را انتخاب کنید:", $text);
    }

    public function test_cancelling_the_intro_edit_returns_to_the_category_card(): void
    {
        $this->assertSame('acat:42', app(CancelRouter::class)->destination('catintroed:42', true));
    }

        public function test_the_intro_travels_in_a_shop_export(): void
    {
        $this->category('ChatGPT', ['kind' => 'product', 'intro' => 'اشتراک رسمی روی حساب خودتان']);
        $dir = sys_get_temp_dir().'/catintro-export-'.uniqid();
        mkdir($dir);

        try {
            $result = app(ShopExporter::class)->build($this->tenant->fresh(), $dir, 5_000_000);
            $written = implode("\n", array_map(fn (string $f) => (string) file_get_contents(str_starts_with($f, '/') ? $f : $dir.'/'.$f), $result['files']));
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }

        $this->assertStringContainsString('اشتراک رسمی روی حساب خودتان', $written);
    }

    public function test_a_category_without_an_intro_reads_exactly_as_before(): void
    {
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['virtual_services' => true])]);
        $cat = $this->category('ChatGPT', ['kind' => 'product']);
        $this->product($cat, 'ChatGPT Plus');

        $text = json_decode(trim(explode("\n", $this->tap("buypcat:{$cat->id}"))[0]), true)['text'] ?? '';

        $this->assertStringStartsWith('🛍 ChatGPT:', $text);
        $this->assertStringNotContainsString("\n\n\n", $text);
    }

    public function test_another_shops_category_intro_cannot_be_written(): void
    {
        $other = Tenant::create([
            'slug' => 'other3', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OT3', 'bot_username' => 'ot3bot',
        ]);
        $theirs = Category::create(['tenant_id' => $other->id, 'name' => 'x', 'is_visible' => true, 'intro' => 'مال آن‌ها']);

        $this->tap("catintroask:{$theirs->id}", self::ADMIN);
        $this->type('نفوذ');
        $this->tap("catintrodelok:{$theirs->id}", self::ADMIN);

        $this->assertSame('مال آن‌ها', $theirs->fresh()->intro);
    }

    public function test_a_customer_cannot_write_an_intro(): void
    {
        $cat = $this->category('ChatGPT', ['kind' => 'product', 'intro' => 'اصلی']);

        $this->tap("catintroask:{$cat->id}");
        $this->type('نفوذ', self::CUSTOMER);
        $this->tap("catintrodelok:{$cat->id}");

        $this->assertSame('اصلی', $cat->fresh()->intro);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function category(string $name, array $attrs = []): Category
    {
        return Category::create(array_merge([
            'tenant_id' => $this->tenant->id, 'name' => $name, 'is_visible' => true,
        ], $attrs));
    }

    private function plan(Category $cat, string $name, int $days, int $price): Plan
    {
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => $days, 'data_limit_gb' => 50, 'price_retail' => $price,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $plan->locations()->attach($this->node->id);

        return $plan;
    }

    /** «خودم تحویل می‌دهم» product — sellable with no stock to count. */
    private function product(Category $cat, string $name): Plan
    {
        return Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
            'is_manual' => true, 'kind' => 'product', 'protocols' => ['manual'],
        ]);
    }

    /** The category names a customer sees on this server, in the order they see them. */
    private function customerCategories(): array
    {
        $out = $this->tap("buyp:{$this->panel->id}");
        $body = json_decode(trim(explode("\n", $out)[0]), true) ?? [];
        $names = [];
        foreach ($body['reply_markup']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                if (str_starts_with((string) ($button['callback_data'] ?? ''), 'buypc:')) {
                    $names[] = trim((string) $button['text']);
                }
            }
        }

        return $names;
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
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

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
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
}
