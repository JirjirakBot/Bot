<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The catalogue list an operator manages plans from — and the two ways it lied about the catalogue.
 *
 * «اگه میشه اینو درست کن همه پلن ها دیده بشه» — the list stopped at thirty rows and said «⚠️ ۱ پلن
 * دیگر در این فهرست جا نشد», which is honest and completely useless: the plan that did not fit was
 * unreachable from anywhere in the bot. Stating a limit is not the same as having a way past it.
 *
 * «اون یک ماه هم زده ۱ روز» — the category heading took the duration of the FIRST plan in its group,
 * and the group is sorted by duration ascending, so it took the shortest. A shop with a one-day plan
 * filed under «یک ماهه» got «یک ماهه (۱ روز)» printed over a shelf of thirty-day plans.
 */
class PlanCatalogueListTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4141;

    private int $n = 0;

    private function shop(): Tenant
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "pcl{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PCL{$i}", 'bot_username' => "pclbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function category(Tenant $tenant, string $name, int $sort = 0, int $defaultDays = 30): Category
    {
        return Category::create([
            'tenant_id' => $tenant->id, 'name' => $name, 'is_visible' => true,
            'sort_order' => $sort, 'default_duration_days' => $defaultDays,
        ]);
    }

    private function plan(Tenant $tenant, Category $category, int $days, int $gb, int $price): Plan
    {
        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => "{$gb} گیگ",
            'duration_days' => $days, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    // ── every plan is reachable ─────────────────────────────────────────────────────────────

    /** Thirty-one plans, and the thirty-first can be opened. That is the whole report. */
    public function test_a_catalogue_past_one_page_is_paged_rather_than_truncated(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'ماهانه');
        $plans = [];
        for ($i = 1; $i <= 31; $i++) {
            $plans[] = $this->plan($tenant, $category, 30, $i, 10000 * $i);
        }

        $first = $this->tap($tenant, 'admin:plans');
        $this->assertStringNotContainsString('جا نشد', $first, 'nothing is dropped any more');
        $this->assertStringContainsString('aplanpg:1', $first, 'there is a way to the rest');

        $last = $this->tap($tenant, 'aplanpg:1');
        $this->assertStringContainsString("aplan:{$plans[30]->id}", $last, 'the 31st plan must be openable');
        $this->assertStringContainsString('aplanpg:0', $last, 'and a way back');
    }

    /** A catalogue that fits shows no paging chrome at all. */
    public function test_a_small_catalogue_has_no_pager(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'ماهانه');
        $this->plan($tenant, $category, 30, 10, 100000);

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertStringNotContainsString('aplanpg:', $body);
        $this->assertStringNotContainsString('صفحه', $body);
    }

    /** A page number from a stale message — or a hand-typed one — lands on a page that exists. */
    public function test_an_out_of_range_page_is_clamped(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'ماهانه');
        $first = $this->plan($tenant, $category, 30, 10, 100000);

        $this->assertStringContainsString("aplan:{$first->id}", $this->tap($tenant, 'aplanpg:99'));
        $this->assertStringContainsString("aplan:{$first->id}", $this->tap($tenant, 'aplanpg:-3'));
    }

    /**
     * A page that opens mid-category still says which category it is in, or it is a list of prices
     * belonging to nothing.
     */
    public function test_a_page_repeats_the_heading_it_opens_inside(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'ماهانه');
        for ($i = 1; $i <= 25; $i++) {
            $this->plan($tenant, $category, 30, $i, 10000 * $i);
        }

        $this->assertStringContainsString('ماهانه', $this->tap($tenant, 'aplanpg:1'));
    }

    // ── every row states its own duration ───────────────────────────────────────────────────

    /**
     * «داخل یک ماهه روز رو مینویسه، دو ماه و سه ماهه نمینویسه … همش یه جور باشه بهتره».
     *
     * The day count used to be printed on a row only where the category HEADING could not speak for
     * the whole group, and on the heading only when the group agreed AND its name held no number of
     * its own. Three rules, so a seller scrolling one screen saw rows under «یک ماهه» carrying
     * «۳۰ روز», rows under «دو ماهه» carrying nothing, and a "«۳ ماهه»" category stating it in
     * neither place. It is on the row now — every row, always.
     */
    public function test_every_plan_row_carries_its_duration_whatever_its_category_is_called(): void
    {
        $tenant = $this->shop();
        $agreeing = $this->category($tenant, 'دو ماهه', sort: 0);
        $this->plan($tenant, $agreeing, 60, 20, 70000);
        $this->plan($tenant, $agreeing, 60, 35, 110000);
        $numbered = $this->category($tenant, '۳ ماهه', sort: 1);
        $this->plan($tenant, $numbered, 90, 50, 300000);

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertSame(2, substr_count($body, '۶۰ روز'), 'both rows of an agreeing category say it');
        $this->assertStringContainsString('۹۰ روز', $body, 'a category named with a number is no exception');
    }

    /** The heading names the category and nothing else — the durations live on the rows. */
    public function test_a_category_heading_no_longer_carries_a_duration(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'ویژه');
        $this->plan($tenant, $category, 90, 10, 100000);
        $this->plan($tenant, $category, 90, 50, 400000);

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertStringContainsString('ویژه', $body);
        $this->assertStringNotContainsString('ویژه (۹۰ روز)', $body);
        $this->assertStringNotContainsString('روز)', $body, 'no suffix anywhere — it would repeat the rows');
    }

    /**
     * «اون یک ماه هم زده ۱ روز»: one short plan filed under «یک ماهه» used to relabel the whole
     * category, because the heading took the first plan's duration and the sort puts the shortest
     * first. No heading states a duration any more, so it cannot.
     */
    public function test_a_short_plan_cannot_relabel_the_category_it_sits_in(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'یک ماهه');
        $this->plan($tenant, $category, 1, 1, 5000);       // the odd one out
        $this->plan($tenant, $category, 30, 10, 100000);

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertStringNotContainsString('یک ماهه (۱ روز)', $body);
        $this->assertStringContainsString('یک ماهه', $body, 'the heading itself stays');
        // Each row says what is true of that row, and only of that row.
        $this->assertStringContainsString('۱ روز', $body);
        $this->assertStringContainsString('۳۰ روز', $body);
    }

    /** A plan with no duration stored says nothing rather than «۰ روز». */
    public function test_a_plan_without_a_duration_prints_no_day_count(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'همیشگی');
        $this->plan($tenant, $category, 0, 10, 100000);

        $this->assertStringNotContainsString('روز', $this->tap($tenant, 'admin:plans'));
    }
}
