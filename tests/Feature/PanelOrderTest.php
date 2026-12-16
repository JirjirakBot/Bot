<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Filament\Store\Resources\Panels\Pages\EditPanel;
use App\Filament\Store\Resources\Panels\Pages\ListPanels;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelOrder;
use App\Support\ResellerCatalog;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * The order servers appear in, which the owner could not change.
 *
 * `panels.sort_order` has existed since the table did and nothing the owner could reach wrote it:
 * the buy menu, the free test, the mini app and the storefront listed servers by id — creation
 * order — and only a reseller could rearrange their own sub-bot. A seller who added the cheap server
 * after the premium one had the premium one first for every customer, for ever.
 *
 * The owner now sets a POSITION from the panel's card («↕️ ترتیب نمایش»): the server is lifted out of
 * the list and put back at the asked place, the others close the gap, and every customer surface
 * reads the same order. A reseller's own arrangement in their sub-bot still wins over it there.
 */
class PanelOrderTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 900;

    private const CUSTOMER = 7001;

    private const TOKEN = '123456:TEST_TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** A shop with one public plan sold on every server, so every server shows in every list. */
    private function shop(array $names): array
    {
        $tenant = Tenant::create([
            'slug' => 'ord', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'ordbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);

        $panels = [];
        foreach ($names as $name) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => $name,
                'base_url' => 'http://'.strtolower($name).'.test', 'username' => 'u', 'password' => 'p',
                'status' => 'active', 'audience' => 'all',
            ]);
            $location = Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name.'-1',
                'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
            ]);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
            $panels[$name] = $panel;
        }

        return [$tenant, $panels];
    }

    /** @return list<string> the servers' names in the order a list draws them */
    private function namesIn(array $callbacks, array $panels, string $prefix): array
    {
        $byId = [];
        foreach ($panels as $name => $panel) {
            $byId[$panel->id] = $name;
        }
        $out = [];
        foreach ($callbacks as $cb) {
            if (str_starts_with($cb, $prefix) && isset($byId[(int) substr($cb, strlen($prefix))])) {
                $out[] = $byId[(int) substr($cb, strlen($prefix))];
            }
        }

        return $out;
    }

    private function initData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(), 'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    /** @return list<string> */
    private function orderInShop(Tenant $tenant): array
    {
        return PanelOrder::siblings($tenant->id)->pluck('name')->all();
    }

    // ── the customer surfaces ───────────────────────────────────────────

    public function test_until_somebody_moves_one_servers_are_listed_in_creation_order(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma']);

        $this->tap($tenant, 'menu:buy', self::CUSTOMER);

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->namesIn($this->callbacks(), $panels, 'buyp:'));
    }

    public function test_the_buy_menu_the_free_test_and_the_mini_app_follow_the_owners_order(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma']);
        PanelOrder::moveTo($panels['Gamma'], 1);

        $this->tap($tenant, 'menu:buy', self::CUSTOMER);
        $this->assertSame(['Gamma', 'Alpha', 'Beta'], $this->namesIn($this->callbacks(), $panels, 'buyp:'));

        $this->tap($tenant, 'menu:trial', self::CUSTOMER);
        $this->assertSame(['Gamma', 'Alpha', 'Beta'], $this->namesIn($this->callbacks(), $panels, 'trialpanel:'));

        $names = collect($this->postJson("/app/{$tenant->slug}/api/catalog", ['initData' => $this->initData(self::CUSTOMER)])
            ->assertOk()->json('panels'))->pluck('name')->all();
        $this->assertSame(['Gamma', 'Alpha', 'Beta'], $names, 'the mini app draws the same list as the bot');
    }

    // ── the owner's prompt ──────────────────────────────────────────────

    public function test_the_owner_puts_a_server_at_a_position_and_the_others_close_the_gap(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma', 'Delta']);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();

        $this->tap($tenant, "panelsale:{$panels['Delta']->id}", self::ADMIN);
        $this->assertSame('↕️ ترتیب نمایش: ۴ از ۴', $this->buttonLabelFor("peset:sort:{$panels['Delta']->id}"));

        $this->tap($tenant, "peset:sort:{$panels['Delta']->id}", self::ADMIN);
        $this->assertArmed($admin, "pefield:sort:{$panels['Delta']->id}");
        $this->assertStringContainsString('۴ از ۴', $this->screenText());
        $this->assertStringContainsString('1. Alpha', $this->screenText(), 'the list as it stands, so the number means something');

        $this->say($tenant, '2', self::ADMIN);

        $this->assertNoWizard($admin);
        $this->assertSame(['Alpha', 'Delta', 'Beta', 'Gamma'], $this->orderInShop($tenant), 'inserted at 2; Beta and Gamma moved down one');
        $this->assertSame([1, 2, 3, 4], PanelOrder::siblings($tenant->id)->pluck('sort_order')->map(fn ($v) => (int) $v)->all(), 'renumbered, so the next prompt is truthful');
        $this->assertStringContainsString('2. Delta ◀️', $this->everything());
        // The order is set on the server's «💵 فروش و هزینه» page, so that is where the way back goes.
        $this->assertContains("panelsale:{$panels['Delta']->id}", $this->callbacks(), 'a way back to the sale page');
    }

    public function test_moving_up_and_down_are_both_an_insert(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma', 'Delta']);

        $this->assertTrue(PanelOrder::moveTo($panels['Alpha'], 4));
        $this->assertSame(['Beta', 'Gamma', 'Delta', 'Alpha'], $this->orderInShop($tenant));

        $this->assertTrue(PanelOrder::moveTo($panels['Delta']->fresh(), 1));
        $this->assertSame(['Delta', 'Beta', 'Gamma', 'Alpha'], $this->orderInShop($tenant));

        $this->assertTrue(PanelOrder::moveTo($panels['Gamma']->fresh(), 3), 'moving to where it already is is a no-op, not an error');
        $this->assertSame(['Delta', 'Beta', 'Gamma', 'Alpha'], $this->orderInShop($tenant));
        $this->assertSame([3, 4], PanelOrder::position($panels['Gamma']->fresh()));
    }

    public function test_a_position_outside_the_list_or_not_a_number_is_refused_and_asked_again(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma']);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->tap($tenant, "peset:sort:{$panels['Alpha']->id}", self::ADMIN);

        $this->say($tenant, '9', self::ADMIN);
        $this->assertArmed($admin, "pefield:sort:{$panels['Alpha']->id}", 'still asking');
        $this->assertStringContainsString('عددی بین ۱ و ۳', $this->screenText());

        $this->say($tenant, 'سوم', self::ADMIN);
        $this->assertArmed($admin, "pefield:sort:{$panels['Alpha']->id}");

        $this->say($tenant, '۳', self::ADMIN);
        $this->assertNoWizard($admin);
        $this->assertSame(['Beta', 'Gamma', 'Alpha'], $this->orderInShop($tenant), 'Persian digits are a number too');
        $this->assertFalse(PanelOrder::moveTo($panels['Alpha']->fresh(), 0));
        $this->assertFalse(PanelOrder::moveTo($panels['Alpha']->fresh(), 4));
    }

    public function test_the_prompt_can_be_cancelled_back_to_the_card(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta']);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->tap($tenant, "peset:sort:{$panels['Alpha']->id}", self::ADMIN);

        $this->cancelWizard($tenant, self::ADMIN);

        $this->assertNoWizard($admin);
        $this->assertSame(['Alpha', 'Beta'], $this->orderInShop($tenant));
    }

    public function test_a_lone_server_has_no_position_to_move_to(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha']);

        $this->tap($tenant, "apanel:{$panels['Alpha']->id}", self::ADMIN);

        $this->assertNotContains("peset:sort:{$panels['Alpha']->id}", $this->callbacks());
    }

    public function test_the_admin_list_is_drawn_in_the_customers_order(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma']);
        PanelOrder::moveTo($panels['Gamma'], 1);

        $this->tap($tenant, 'admin:panels', self::ADMIN);

        $this->assertSame(['Gamma', 'Alpha', 'Beta'], $this->namesIn($this->callbacks(), $panels, 'apanel:'));
        $this->assertStringContainsString('ترتیب این فهرست همان ترتیب نمایش به مشتری است', $this->screenText());
    }

    public function test_a_customer_cannot_rearrange_the_shop(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta']);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        $this->tap($tenant, "peset:sort:{$panels['Beta']->id}", self::CUSTOMER);
        $this->say($tenant, '1', self::CUSTOMER);

        $this->assertNoWizard($customer);
        $this->assertSame(['Alpha', 'Beta'], $this->orderInShop($tenant));
    }

    public function test_another_shops_server_cannot_be_moved_from_here(): void
    {
        [$tenant] = $this->shop(['Alpha', 'Beta']);
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OTHER', 'bot_username' => 'otherbot', 'branding' => ['admin_ids' => [1]],
        ]);
        $theirs = Panel::create([
            'tenant_id' => $other->id, 'type' => 'marzban', 'name' => 'Theirs', 'base_url' => 'http://t.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();

        $before = (int) $theirs->fresh()->sort_order;

        $this->tap($tenant, "peset:sort:{$theirs->id}", self::ADMIN);

        $this->assertNoWizard($admin);
        $this->assertSame($before, (int) $theirs->fresh()->sort_order);
    }

    // ── new servers, and the reseller's own order ───────────────────────

    /**
     * Panels are created from the bot wizard, both web consoles and the reseller API,
     * and none of them passes a position. Born at 0, a new server would jump in front of every server
     * the owner had placed; the model puts it at the end instead.
     */
    public function test_a_new_server_joins_at_the_end_whoever_creates_it(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta']);
        PanelOrder::moveTo($panels['Beta'], 1);

        $newest = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Newest', 'base_url' => 'http://n.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->assertSame(3, (int) $newest->sort_order);
        $this->assertSame(['Beta', 'Alpha', 'Newest'], $this->orderInShop($tenant));
    }

    /** A position given explicitly (the web console's field) is kept as given. */
    public function test_an_explicit_position_at_creation_is_kept(): void
    {
        [$tenant] = $this->shop(['Alpha', 'Beta']);

        $first = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Lead', 'base_url' => 'http://l.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all', 'sort_order' => 1,
        ]);

        $this->assertSame(1, (int) $first->sort_order);
    }

    public function test_the_store_console_lists_servers_in_the_customers_order_and_edits_the_position(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta', 'Gamma']);
        PanelOrder::moveTo($panels['Gamma'], 1);
        [$admin] = TenantAdmin::issueFor($tenant, self::ADMIN, 'Owner');
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);

        Livewire::test(ListPanels::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$panels['Gamma']->fresh(), $panels['Alpha']->fresh(), $panels['Beta']->fresh()], inOrder: true);

        Livewire::test(EditPanel::class, ['record' => $panels['Alpha']->id])
            ->assertFormFieldExists('sort_order')
            ->set('data.sort_order', 9)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(9, (int) $panels['Alpha']->fresh()->sort_order);
        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $this->orderInShop($tenant), 'and the shop follows the number');
    }

    /**
     * A form opened while the server was on, and saved after it was switched off from the bot,
     * used to write «active» back: the panel came back on by itself. An untouched status now stays.
     */
    public function test_saving_the_edit_form_does_not_bring_back_a_status_changed_meanwhile(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha']);
        [$admin] = TenantAdmin::issueFor($tenant, self::ADMIN, 'Owner');
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);

        $form = Livewire::test(EditPanel::class, ['record' => $panels['Alpha']->id])
            ->assertSet('data.status', 'active');

        $panels['Alpha']->update(['status' => 'disabled']);

        $form->set('data.sort_order', 4)->call('save')->assertHasNoErrors();

        $this->assertSame('disabled', $panels['Alpha']->fresh()->status, 'the switch-off made elsewhere holds');
        $this->assertSame(4, (int) $panels['Alpha']->fresh()->sort_order, 'and the field that was edited is saved');
    }

    public function test_the_browser_cannot_rewrite_the_status_the_form_opened_with(): void
    {
        // The guard above compares against this value, so a request that changes it could slip a
        // stale status past the guard again.
        [$tenant, $panels] = $this->shop(['Alpha']);
        [$admin] = TenantAdmin::issueFor($tenant, self::ADMIN, 'Owner');
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(EditPanel::class, ['record' => $panels['Alpha']->id])->set('statusWhenOpened', 'disabled');
    }

    public function test_a_status_changed_in_the_edit_form_is_saved_and_logged(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha']);
        [$admin] = TenantAdmin::issueFor($tenant, self::ADMIN, 'Owner');
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);

        Livewire::test(EditPanel::class, ['record' => $panels['Alpha']->id])
            ->set('data.status', 'disabled')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('disabled', $panels['Alpha']->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'panel.status')->count());
    }

    public function test_a_resellers_own_arrangement_still_wins_in_their_sub_bot(): void
    {
        [$tenant, $panels] = $this->shop(['Alpha', 'Beta']);
        PanelOrder::moveTo($panels['Beta'], 1);
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SUB', 'bot_username' => 'subbot', 'parent_tenant_id' => $tenant->id,
            'branding' => ['reseller_catalog' => ['panel_order' => [$panels['Alpha']->id, $panels['Beta']->id]]],
        ]);

        $ownerOrder = PanelOrder::siblings($tenant->id);
        $this->assertSame(['Beta', 'Alpha'], $ownerOrder->pluck('name')->all());

        $this->assertSame(['Alpha', 'Beta'], ResellerCatalog::ordered($sub, 'panel', $ownerOrder)->pluck('name')->all());
        $this->assertSame(['Beta', 'Alpha'], ResellerCatalog::ordered($tenant, 'panel', $ownerOrder)->pluck('name')->all(), 'and the owner\'s own bot is untouched by it');
    }
}
