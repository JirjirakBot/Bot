<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\ProductShelf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «خدمات مجازی ← هوش مصنوعی ← جمنای ← فمیلی ۱۸ ماهه».
 *
 * One grouping level could not say that. A seller with four brands and five variants each had to
 * choose between twenty categories at the top of the shop, or one category holding twenty products —
 * a list the customer reads to the bottom to find the one they wanted.
 *
 * Two levels, and no more: «what kind of thing» and «whose thing». A third would be the variant,
 * which is what the product itself already is.
 */
class NestedProductGroupsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6101;

    private const BUYER = 6102;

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

    private int $n = 0;

    private function shop(): Tenant
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "tree{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TREE{$i}", 'bot_username' => "treebot{$i}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function group(Tenant $tenant, string $name, ?Category $parent = null): Category
    {
        return Category::create([
            'tenant_id' => $tenant->id, 'name' => $name, 'is_visible' => true,
            'kind' => 'product', 'parent_id' => $parent?->id,
        ]);
    }

    private function product(Tenant $tenant, Category $category, string $name): Plan
    {
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'price_retail' => 100000, 'visibility' => 'public',
            'is_active' => true, 'is_manual' => true, 'kind' => 'product',
        ]);
        ManualConfig::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => "cfg-{$name}"]);

        return $plan;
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

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request']);
            }
        }

        return $out;
    }

    // ── what the customer walks ─────────────────────────────────────────────────────────────

    public function test_the_customer_walks_group_then_brand_then_product(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $gemini = $this->group($tenant, 'جمنای', $ai);
        $this->product($tenant, $gemini, 'فمیلی ۱۸ ماهه');
        $gift = $this->group($tenant, 'گیفت کارت');
        $this->product($tenant, $gift, 'استیم');

        // Level 1: the groups, and nothing from inside them.
        $root = $this->tap($tenant, 'buyproducts', self::BUYER);
        $this->assertStringContainsString('هوش مصنوعی', $root);
        $this->assertStringContainsString('گیفت کارت', $root);
        $this->assertStringNotContainsString('جمنای', $root);

        // Level 2: the brands inside one group.
        $inside = $this->tap($tenant, "buypcat:{$ai->id}", self::BUYER);
        $this->assertStringContainsString('جمنای', $inside);
        $this->assertStringNotContainsString('فمیلی', $inside, 'the variants are one tap further in');
        $this->assertStringNotContainsString('گیفت کارت', $inside);

        // Level 3: the products.
        $leaf = $this->tap($tenant, "buypcat:{$gemini->id}", self::BUYER);
        $this->assertStringContainsString('فمیلی ۱۸ ماهه', $leaf);
    }

    /**
     * A group is listed for what is UNDER it, not for what it holds directly.
     *
     * «هوش مصنوعی» owns no plan of its own — it exists entirely to hold «جمنای» — and a rule that
     * listed only categories with plans would hide every shelf a seller actually builds.
     */
    public function test_a_group_that_owns_nothing_directly_is_still_offered(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $this->assertSame(0, $ai->plans()->count());
        $gemini = $this->group($tenant, 'جمنای', $ai);
        $this->product($tenant, $gemini, 'فمیلی');

        $this->assertStringContainsString('هوش مصنوعی', $this->tap($tenant, 'buyproducts', self::BUYER));
    }

    public function test_an_empty_group_is_not_offered(): void
    {
        $tenant = $this->shop();
        $this->group($tenant, 'خالی');
        $stocked = $this->group($tenant, 'پر');
        $this->product($tenant, $stocked, 'چیزی');

        // One group left with anything in it, so the menu is skipped into it.
        $root = $this->tap($tenant, 'buyproducts', self::BUYER);
        $this->assertStringNotContainsString('خالی', $root);
        $this->assertStringContainsString('چیزی', $root, 'a menu of one is a tap that asks nothing');
    }

    /** Back climbs the tree it came down, not the one next to it. */
    public function test_back_from_a_brand_returns_to_its_group(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $gemini = $this->group($tenant, 'جمنای', $ai);
        $this->product($tenant, $gemini, 'فمیلی');
        $other = $this->group($tenant, 'گیفت کارت');
        $this->product($tenant, $other, 'استیم');

        $this->assertStringContainsString("buypcat:{$ai->id}", $this->tap($tenant, "buypcat:{$gemini->id}", self::BUYER));
        $this->assertStringContainsString('buyproducts', $this->tap($tenant, "buypcat:{$ai->id}", self::BUYER));
    }

    /** A shelf that carries both loose products and brands shows both, rather than losing half. */
    public function test_a_group_holding_both_shows_both(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $this->product($tenant, $ai, 'چت‌جی‌پی‌تی تکی');
        $gemini = $this->group($tenant, 'جمنای', $ai);
        $this->product($tenant, $gemini, 'فمیلی');

        $body = $this->tap($tenant, "buypcat:{$ai->id}", self::BUYER);
        $this->assertStringContainsString('جمنای', $body);
        $this->assertStringContainsString('چت‌جی‌پی‌تی تکی', $body);
    }

    /** A VPN category is never asked, because the server above it is already the grouping. */
    public function test_a_vpn_category_is_not_asked_where_it_sits(): void
    {
        $tenant = $this->shop();
        $this->group($tenant, 'هوش مصنوعی');

        $this->assertStringNotContainsString('کجا بنشیند', $this->tap($tenant, 'catkind:vpn'));
    }

    /**
     * The picker that attaches a product to a shelf shows which shelf is which.
     *
     * A flat list of «هوش مصنوعی» and «جمنای» side by side reads identically, and picking the group
     * instead of the brand puts the product one level higher than the seller meant — which they find
     * out from the storefront, not from this screen.
     */
    public function test_the_product_wizard_shows_the_category_tree(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $this->group($tenant, 'جمنای', $ai);

        $body = $this->tap($tenant, 'manualnew');

        $this->assertStringContainsString('هوش مصنوعی', $body);
        $this->assertStringContainsString('↳ 🛍 جمنای', $body, 'the brand is shown as sitting inside its group');
    }

    /**
     * A product's category is editable, which it never was.
     *
     * Every other answer the create wizard asks for could be changed afterwards; this one was chosen
     * on the first screen and then fixed for ever. Survivable by accident while there was one level
     * of categories — and with «هوش مصنوعی ← جمنای» it is the first edit a seller reaches for.
     */
    public function test_a_products_category_can_be_changed(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $gemini = $this->group($tenant, 'جمنای', $ai);
        $plan = $this->product($tenant, $ai, 'فمیلی ۱۸ ماهه');

        $picker = $this->tap($tenant, "mcat:{$plan->id}");
        $this->assertStringContainsString('↳ 🛍 جمنای', $picker);
        // Where it already is, is not offered as a DESTINATION. Its name still appears, because the
        // card says «📂 الان: هوش مصنوعی» above the choices.
        $this->assertStringNotContainsString("mcatset:{$plan->id}:{$ai->id}", $picker);

        $this->tap($tenant, "mcatset:{$plan->id}:{$gemini->id}");
        $this->assertSame($gemini->id, (int) $plan->fresh()->category_id);

        // And the customer finds it where it was moved to.
        $this->assertStringContainsString('فمیلی ۱۸ ماهه', $this->tap($tenant, "buypcat:{$gemini->id}", self::BUYER));
    }

    public function test_a_product_cannot_be_filed_under_another_shops_category(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $here = $this->group($mine, 'مال من');
        $there = $this->group($theirs, 'مال آن‌ها');
        $plan = $this->product($mine, $here, 'چیزی');

        $this->tap($mine, "mcatset:{$plan->id}:{$there->id}");

        $this->assertSame($here->id, (int) $plan->fresh()->category_id);
    }

    /** The delete confirmation says what happens to the shelves inside, not only to the plans. */
    public function test_deleting_a_group_warns_that_its_children_rise_rather_than_vanish(): void
    {
        $tenant = $this->shop();
        $ai = $this->group($tenant, 'هوش مصنوعی');
        $this->group($tenant, 'جمنای', $ai);
        $this->group($tenant, 'چت‌جی‌پی‌تی', $ai);

        $ask = $this->tap($tenant, "catdelask:{$ai->id}");
        $this->assertStringContainsString('۲ دستهٔ داخلی', $ask);
        $this->assertStringContainsString('به سطح اول می‌آید', $ask);

        // And a shelf with nothing inside says nothing about children.
        $lonely = $this->group($tenant, 'تنها');
        $this->assertStringNotContainsString('دستهٔ داخلی', $this->tap($tenant, "catdelask:{$lonely->id}"));
    }

    /** «خیلی کوتاهه ولی بازم نصفه نشون داده میشه»: the names of a real shelf, whose buttons ran to 50 characters. */
    public function test_a_short_name_is_never_cut_by_the_price_beside_it(): void
    {
        $tenant = $this->shop();
        $shelf = $this->group($tenant, 'ساخت تصویر');
        foreach (['Midjourney Basic یک‌ماهه' => 3912000, 'Midjourney Standard یک‌ماهه' => 10815000] as $name => $price) {
            $this->product($tenant, $shelf, $name)->update(['price_retail' => $price]);
        }

        $list = $this->tap($tenant, "buypcat:{$shelf->id}", self::BUYER);

        $this->assertMatchesRegularExpression('/"text":"[^"]*Midjourney Standard یک‌ماهه"/u', $list, 'the button ends with the whole name');
        $this->assertStringNotContainsString('۱. ', $list, 'names this short need no number');
        $this->assertMatchesRegularExpression('/Midjourney Standard یک‌ماهه[^"]*10,815,000 تومان/u', $list, 'and the price is in the message');

        $admin = $this->tap($tenant, 'admin:manual');
        $this->assertMatchesRegularExpression('/"text":"[^"|]*Midjourney Standard یک‌ماهه"/u', $admin);
        $this->assertStringContainsString('10,815,000 ت', $admin);
    }

    /** Two products of one name were told apart by the price on the button; now by a number. */
    public function test_two_products_of_one_name_are_numbered_when_the_price_leaves_the_button(): void
    {
        $plans = collect([1, 2])->map(fn (int $i) => (new Plan(['name' => 'ChatGPT Plus یک‌ماهه', 'price_retail' => 7000000 * $i, 'is_manual' => true]))->forceFill(['id' => $i]));
        $drawn = ProductShelf::of($plans, [], $this->shop());

        $this->assertCount(2, array_unique($drawn->bare));
        $this->assertSame(['۱. ', '۲. '], array_values($drawn->numbers));
        foreach ($drawn->labels as $label) {
            $this->assertLessThanOrEqual(ProductShelf::FITS, ProductShelf::width($label));
        }
    }
}
