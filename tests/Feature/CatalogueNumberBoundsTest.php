<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Numbers typed into catalogue fields, against the columns that hold them.
 *
 * SQLite stores whatever it is given; production MySQL in strict mode answers an out-of-range value
 * with an exception the webhook has nowhere to put — the admin's message simply gets no reply. The
 * day and warranty fields were already capped for exactly this reason («a fat-fingered ۳۶۵۰۰۰»);
 * these were not:
 *
 *   · `plans.ip_limit` is an unsigned TINYINT (0–255). The create wizard took any number at its
 *     device step and only wrote it at the LAST step, so «۳۰۰» threw away all eight answers.
 *   · `plans.sort_order` is an unsigned SMALLINT.
 *   · `panels.price_per_gb` / `price_per_day` are unsigned INTs, and «20 nines» was stored as
 *     PHP_INT_MAX — the custom build's twin of this was fixed with Panel::CUSTOM_PRICE_MAX.
 */
class CatalogueNumberBoundsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    private Panel $panel;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'nb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:NB', 'bot_username' => 'nbbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'], 'ip_limit' => 2,
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 3,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    private function type(string $awaiting, string $text, array $meta = []): string
    {
        $admin = $this->admin();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting], $meta)]);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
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

    public function test_the_create_wizard_refuses_a_device_limit_its_column_cannot_hold(): void
    {
        $this->type('planiplimit', '۳۰۰', ['plan_wizard' => [
            'panel_id' => $this->panel->id, 'category_id' => $this->plan->category_id, 'name' => 'X', 'duration' => 30, 'gb' => 10,
        ]]);

        $admin = $this->admin();
        $this->assertSame('planiplimit', $admin->meta['awaiting'] ?? null, 'asked again');
        $this->assertArrayNotHasKey('ip_limit', $admin->meta['plan_wizard'] ?? []);

        // A real number still goes through.
        $this->type('planiplimit', '۳');
        $this->assertSame(3, $this->admin()->meta['plan_wizard']['ip_limit'] ?? null);
    }

    public function test_editing_a_plan_refuses_a_device_limit_its_column_cannot_hold(): void
    {
        $this->type("pfield:iplimit:{$this->plan->id}", '300');

        $this->assertSame(2, (int) $this->plan->fresh()->ip_limit);
        $this->assertSame("pfield:iplimit:{$this->plan->id}", $this->admin()->meta['awaiting'] ?? null);
    }

    public function test_a_sort_number_is_capped_at_the_column(): void
    {
        $this->type("pfield:sort:{$this->plan->id}", '99999999');

        $this->assertSame(65535, (int) $this->plan->fresh()->sort_order);
    }

    public function test_a_panel_top_up_price_past_the_ceiling_is_asked_again(): void
    {
        $this->type("pefield:pergb:{$this->panel->id}", str_repeat('9', 20));

        $this->assertNull($this->panel->fresh()->price_per_gb);
        $this->assertSame("pefield:pergb:{$this->panel->id}", $this->admin()->meta['awaiting'] ?? null);

        $this->type("pefield:pergb:{$this->panel->id}", '۵۰۰۰');
        $this->assertSame(5000, (int) $this->panel->fresh()->price_per_gb);
    }

    /**
     * The category picked at step 3 of the plan wizard was deleted before step 8. The price step wrote
     * the plan with that category_id anyway, and `plans.category_id` is a foreign key: the insert
     * threw, the admin's eight answers were lost with no reply at all.
     */
    public function test_a_plan_wizard_whose_category_was_deleted_meanwhile_says_so(): void
    {
        $gone = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'gone', 'is_visible' => true]);
        $goneId = $gone->id;
        $gone->delete();

        $out = $this->type('planprice', '۱۰۰۰۰۰', ['plan_wizard' => [
            'panel_id' => $this->panel->id, 'category_id' => $goneId, 'name' => 'Orphan', 'duration' => 30, 'gb' => 10, 'ip_limit' => 0,
        ]]);

        $this->assertSame(0, Plan::where('name', 'Orphan')->count());
        $this->assertStringContainsString('دسته', urldecode($out));
    }

    /**
     * «➕ افزودن» one stock item. The bulk loader and the item editor both refuse a line the pool
     * already holds — «one credential, one row», or the same account is sold to two customers. The
     * single add, the third way in, stocked it again.
     */
    public function test_adding_one_stock_item_refuses_a_line_the_pool_already_holds(): void
    {
        $this->plan->update(['is_manual' => true]);
        ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $this->plan->id, 'config' => 'user:pass@acct']);

        $this->type("manualcfg:{$this->plan->id}", 'user:pass@acct');

        $this->assertSame(1, ManualConfig::where('plan_id', $this->plan->id)->where('config', 'user:pass@acct')->count());
        $this->assertSame("manualcfg:{$this->plan->id}", $this->admin()->meta['awaiting'] ?? null, 'asked for another');

        $this->type("manualcfg:{$this->plan->id}", 'other:pass@acct');
        $this->assertSame(2, ManualConfig::where('plan_id', $this->plan->id)->count());
    }
}
