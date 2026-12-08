<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Selling from a panel and giving free tests on it are two decisions, and now two switches.
 *
 * A seller has three different reasons to take a panel out of something, and the bot had names for
 * only two of them:
 *
 *  • `disabled` — «do not touch this server», which stops the syncs as well;
 *  • «نمایش در فروشگاه» — «no NEW sales from here», while every account already on it keeps working;
 *  • «تست از این پنل» — «no FREE accounts here», which is what a per-user licence forces.
 *
 * The third is the one that produced the report: hiding a panel from the catalogue hid its test too,
 * so a shop that wanted tests on a cheap panel it does not sell from could not say so. They are
 * independent here, and each is asserted in both directions.
 */
class PanelShopVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,location:Location,plan:Plan} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'vis', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:VIS', 'bot_username' => 'visbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $panel = $this->panel($tenant, 'MAIN');
        $location = $panel->locations()->first();
        $plan = $this->plan($tenant, $location);

        return compact('tenant', 'panel', 'location', 'plan');
    }

    private function panel(Tenant $tenant, string $name): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name.'-DE',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ]);

        return $panel->fresh();
    }

    private function plan(Tenant $tenant, Location $location, string $name = 'P1'): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return $plan;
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
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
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

    private function hide(Panel $panel): void
    {
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['shop_hidden' => true])]);
    }

    // ── selling ──────────────────────────────────────────────────────────

    public function test_a_hidden_panel_is_not_offered_in_the_shop(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $other = $this->panel($tenant, 'OTHER');
        $this->plan($tenant, $other->locations()->first(), 'P2');

        $this->hide($panel);
        $body = $this->tap($tenant, 'menu:buy');

        $this->assertStringNotContainsString('MAIN', $body);
        $this->assertStringContainsString('OTHER', $body, 'the rest of the shop is untouched');
    }

    public function test_a_hidden_panel_cannot_be_bought_from_a_stale_message(): void
    {
        // Callback data lives on a phone forever, so the refusal has to be on the action.
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location] = $this->world();
        $this->hide($panel);

        $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");

        $this->assertSame(0, Order::count());
    }

    public function test_hiding_a_panel_leaves_the_services_on_it_alone(): void
    {
        // «Hidden» is not «disabled»: the point is that a shop can stop selling a server without
        // touching what is already running on it.
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $this->hide($panel);

        $this->assertSame('active', $panel->fresh()->status);
        $this->assertTrue($panel->fresh()->locations()->where('sale_enabled', true)->exists());
    }

    // ── testing ──────────────────────────────────────────────────────────

    public function test_a_panel_hidden_from_the_shop_can_still_give_tests(): void
    {
        // The report: «چون الان وقتی پنل مخفی کنم تستش هم مخفی میشه».
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $this->hide($panel);

        $body = $this->tap($tenant->fresh(), 'menu:trial');

        $this->assertStringContainsString("trialpanel:{$panel->id}", $body);
        $this->assertStringContainsString('MAIN', $body);
    }

    public function test_a_panel_with_tests_switched_off_is_still_sold(): void
    {
        // And the other way round: the per-user-licence panel sells normally and gives no free accounts.
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $other = $this->panel($tenant, 'OTHER');
        TrialPolicy::save($tenant, 'panels', [$other->id]);

        $trial = $this->tap($tenant->fresh(), 'menu:trial');
        $shop = $this->tap($tenant->fresh(), 'menu:buy');

        $this->assertStringNotContainsString("trialpanel:{$panel->id}", $trial);
        $this->assertStringContainsString('MAIN', $shop);
    }

    // ── the switches themselves ──────────────────────────────────────────

    public function test_the_admin_can_flip_shop_visibility_both_ways(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        $body = $this->tap($tenant, "panelshop:{$panel->id}", self::ADMIN);
        $this->assertFalse($panel->fresh()->sellsInShop());
        $this->assertStringContainsString('نمایش در فروشگاه', $body, 'and the screen says which state it is in');

        $this->tap($tenant, "panelshop:{$panel->id}", self::ADMIN);
        $this->assertTrue($panel->fresh()->sellsInShop());
    }

    public function test_the_trial_switch_on_the_panel_page_edits_the_same_set_as_the_trial_screen(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $other = $this->panel($tenant, 'OTHER');

        // Everything is included by default, so the first tap removes this one.
        $this->tap($tenant, "paneltrial:{$panel->id}", self::ADMIN);
        $this->assertSame([$other->id], TrialPolicy::settings($tenant->fresh())['panels']);
        $this->assertFalse(TrialPolicy::allowsPanel($tenant->fresh(), $panel->id));

        // …and putting it back collapses to «all», so a panel added later is included too.
        $this->tap($tenant->fresh(), "paneltrial:{$panel->id}", self::ADMIN);
        $this->assertSame([], TrialPolicy::settings($tenant->fresh())['panels']);
    }

    public function test_a_customer_cannot_flip_either_switch(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        $this->tap($tenant, "panelshop:{$panel->id}");
        $this->tap($tenant, "paneltrial:{$panel->id}");

        $this->assertTrue($panel->fresh()->sellsInShop());
        $this->assertSame([], TrialPolicy::settings($tenant->fresh())['panels']);
    }
}
