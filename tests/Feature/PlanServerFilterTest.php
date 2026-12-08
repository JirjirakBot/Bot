<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «سمت مدیریت پلن‌ها فیلتر سرور هم اضافه کنیم، که مثلاً بگه همهٔ پلن‌های مولتی لوکیشن رو نشون بده.»
 *
 * The admin plan list is every plan on every server, grouped by category. A shop with three servers
 * could not ask «what does THIS one sell» without opening every plan to read its locations.
 */
class PlanServerFilterTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7401;

    private Tenant $tenant;

    private Panel $multi;

    private Panel $tunnel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'psf', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PSF', 'bot_username' => 'psfbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $this->multi = $this->panel('مولتی لوکیشن');
        $this->tunnel = $this->panel('تانل');

        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => '۱ ماهه', 'is_visible' => true]);
        $this->plan($cat, 'مولتی ۵۰', [$this->multi]);
        $this->plan($cat, 'تانل ۳۰', [$this->tunnel]);
        $this->plan($cat, 'هر دو ۱۰۰', [$this->multi, $this->tunnel]);
    }

    public function test_the_list_offers_a_server_filter_and_starts_on_every_server(): void
    {
        $out = $this->tap('admin:plans');

        $this->assertStringContainsString('aplansrvs', $out);
        $this->assertStringContainsString('🖥 سرور: همه', $out);
        foreach (['مولتی ۵۰', 'تانل ۳۰', 'هر دو ۱۰۰'] as $name) {
            $this->assertStringContainsString($name, $out);
        }
    }

    public function test_the_picker_names_each_server_with_its_plan_count(): void
    {
        $out = $this->tap('aplansrvs');

        $this->assertStringContainsString("aplansrv:{$this->multi->id}", $out);
        $this->assertStringContainsString("aplansrv:{$this->tunnel->id}", $out);
        $this->assertStringContainsString('aplansrv:0', $out);
        $this->assertStringContainsString('مولتی لوکیشن · ۲ پلن', $out);
    }

    public function test_filtering_shows_only_what_that_server_sells(): void
    {
        $out = $this->tap("aplansrv:{$this->multi->id}");

        $this->assertStringContainsString('مولتی ۵۰', $out);
        $this->assertStringContainsString('هر دو ۱۰۰', $out, 'a plan on two servers is on both lists');
        $this->assertStringNotContainsString('تانل ۳۰', $out);
        $this->assertStringContainsString('🖥 سرور: مولتی لوکیشن', $out);
    }

    public function test_the_filter_survives_a_trip_into_a_plan_and_back(): void
    {
        // The plan card's «🔙» is `admin:plans`; coming back must not drop the admin on the whole
        // catalogue again.
        $this->tap("aplansrv:{$this->tunnel->id}");

        $back = $this->tap('admin:plans');

        $this->assertStringContainsString('تانل ۳۰', $back);
        $this->assertStringNotContainsString('مولتی ۵۰', $back);
    }

    public function test_every_server_clears_it(): void
    {
        $this->tap("aplansrv:{$this->tunnel->id}");

        $out = $this->tap('aplansrv:0');

        $this->assertStringContainsString('مولتی ۵۰', $out);
        $this->assertStringContainsString('🖥 سرور: همه', $out);
    }

    public function test_another_shops_server_is_not_a_filter(): void
    {
        $other = Tenant::create([
            'slug' => 'psf2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PSF2', 'bot_username' => 'psf2bot',
        ]);
        $theirs = Panel::create([
            'tenant_id' => $other->id, 'type' => '3x-ui', 'name' => 'مال آن‌ها',
            'base_url' => 'http://o.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $out = $this->tap("aplansrv:{$theirs->id}");

        $this->assertStringNotContainsString('مال آن‌ها', $out);
        $this->assertStringContainsString('🖥 سرور: همه', $out, 'an id that is not ours clears the filter');
    }

    public function test_a_shop_with_one_server_is_not_offered_a_choice_of_one(): void
    {
        $this->tunnel->delete();

        $this->assertStringNotContainsString('aplansrvs', $this->tap('admin:plans'));
    }

    public function test_the_server_card_counts_its_plans_and_opens_them(): void
    {
        // «توی پنل‌ها جایی نگفته این سرور چندتا پلن داره و هیچ لینکی هم به مدیریت پلن‌هاش نیست»
        Plan::where('name', 'مولتی ۵۰')->update(['is_active' => false]);

        $card = $this->tap("apanel:{$this->multi->id}");

        $this->assertStringContainsString('📦 پلن‌ها: 2 (1 فعال)', $card);
        $this->assertStringContainsString("aplansrv:{$this->multi->id}", $card);

        $list = $this->tap("aplansrv:{$this->multi->id}");
        $this->assertStringContainsString('هر دو ۱۰۰', $list);
        $this->assertStringNotContainsString('تانل ۳۰', $list);
    }

    public function test_an_admin_without_the_catalogue_is_not_offered_the_plans_of_a_server(): void
    {
        // The server card is `panels`, the plan list is `catalog`. Hidden rather than refused: a
        // button that answers «دسترسی ندارید» teaches an operator to distrust the ones beside it.
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, [
            'admin_scopes' => [(string) self::ADMIN => ['panels']],
        ])]);

        $card = $this->tap("apanel:{$this->multi->id}");
        $this->assertStringContainsString('📦 پلن‌ها: 2', $card, 'the count is still information about the server');
        $this->assertStringNotContainsString('aplansrv:', $card);

        // …and the callback itself refuses, without storing a filter.
        $out = $this->tap("aplansrv:{$this->multi->id}");
        $this->assertStringNotContainsString('مولتی ۵۰', $out);
        $this->assertArrayNotHasKey('plan_list_panel', BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    public function test_paging_a_filtered_list_stays_filtered(): void
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'انبوه', 'is_visible' => true]);
        foreach (range(1, 22) as $i) {
            $this->plan($cat, "انبوه {$i}", [$this->multi]);
        }
        $this->tap("aplansrv:{$this->multi->id}");

        $page2 = $this->tap('aplanpg:1');

        $this->assertStringContainsString('🖥 سرور: مولتی لوکیشن', $page2);
        $this->assertStringNotContainsString('تانل ۳۰', $page2);
    }

    public function test_a_filter_on_a_server_since_deleted_falls_back_to_every_server(): void
    {
        $this->tap("aplansrv:{$this->tunnel->id}");
        $this->tunnel->delete();

        $out = $this->tap('admin:plans');

        $this->assertStringContainsString('مولتی ۵۰', $out, 'not an empty list for a server that is gone');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function panel(string $name): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.md5($name).'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => $name.'-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);

        return $panel;
    }

    /** @param  list<Panel>  $panels */
    private function plan(Category $cat, string $name, array $panels): Plan
    {
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        foreach ($panels as $panel) {
            $plan->locations()->attach($panel->locations()->value('id'));
        }

        return $plan;
    }

    private function tap(string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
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
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
