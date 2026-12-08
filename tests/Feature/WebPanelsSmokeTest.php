<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Every page and resource of all three web panels, opened with real rows behind it.
 *
 * The free edition was cut out of a bigger product, so a page can still point at a column, widget or
 * relation that went with a removed feature. A list that throws is invisible to unit tests and fatal to
 * the owner, so each registered resource's pages (list/create, and edit for the first row) are
 * discovered from Filament itself and requested — a new resource is covered the day it is added.
 */
class WebPanelsSmokeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private Tenant $sub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Tenant::create([
            'slug' => 'smoke', 'name' => 'Smoke', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SM', 'bot_username' => 'smokebot',
            'branding' => ['name' => 'Smoke', 'admin_ids' => [777]],
        ]);
        $this->sub = Tenant::create([
            'slug' => 'smoke-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '2:SM', 'bot_username' => 'smokesub', 'parent_tenant_id' => $this->shop->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [888]],
        ]);

        $panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $this->shop->id, 'name' => 'C', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => 'Plan', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $customer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 5001, 'first_name' => 'مشتری', 'username' => 'cust']);
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        Payment::create([
            'tenant_id' => $this->shop->id, 'order_id' => $order->id,
            'rail' => 'card', 'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed',
        ]);
        AuditLog::create(['tenant_id' => $this->shop->id, 'action' => 'plan.update', 'actor_type' => 'admin', 'actor_id' => 1]);
    }

    /** @return list<string> */
    private function urls(string $panelId, ?string $skipPrefix = null): array
    {
        Filament::setCurrentPanel($panelId);
        $panel = Filament::getPanel($panelId);
        $urls = [];

        foreach ($panel->getPages() as $page) {
            $urls[] = $page::getUrl(panel: $panelId);
        }

        foreach ($panel->getResources() as $resource) {
            foreach ($resource::getPages() as $name => $reg) {
                if (in_array($name, ['index', 'create'], true)) {
                    $urls[] = $resource::getUrl($name, panel: $panelId);
                }
            }

            $model = $resource::getModel();
            if (isset($resource::getPages()['edit']) && ($record = $model::withoutGlobalScopes()->first())) {
                $urls[] = $resource::getUrl('edit', ['record' => $record], panel: $panelId);
            }
        }

        return array_values(array_unique($urls));
    }

    public function test_every_admin_panel_page_and_resource_renders(): void
    {
        $this->actingAs(User::create(['name' => 'A', 'email' => 'a@x.com', 'password' => 'password']));

        $urls = $this->urls('admin');
        $this->assertNotEmpty($urls);
        foreach ($urls as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_every_store_panel_page_and_resource_renders(): void
    {
        $admin = TenantAdmin::create([
            'tenant_id' => $this->shop->id, 'telegram_id' => 777, 'username' => 'owner1', 'password' => Hash::make('secret-pass-1'),
        ]);
        $this->actingAs($admin, 'store');

        $urls = $this->urls('store');
        $this->assertNotEmpty($urls);
        foreach ($urls as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_every_reseller_panel_page_and_resource_renders(): void
    {
        $user = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 888, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->shop->id, 'tenant_id' => $this->sub->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
            'email' => 'r@x.com', 'password' => 'password',
        ]);
        ResellerTransaction::create([
            'reseller_id' => $reseller->id, 'type' => 'topup', 'amount' => 1000, 'balance_after' => 1000,
        ]);
        $this->actingAs($reseller, 'reseller');

        $urls = $this->urls('reseller');
        $this->assertNotEmpty($urls);
        foreach ($urls as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    /** A fresh install: the owner can log in before `bot:create-shop` has run, and nothing 500s. */
    public function test_the_admin_panel_renders_on_an_install_with_no_shop_yet(): void
    {
        Tenant::withoutGlobalScopes()->delete();
        $this->actingAs(User::create(['name' => 'A', 'email' => 'fresh@x.com', 'password' => 'password']));

        foreach ($this->urls('admin') as $url) {
            // An edit page needs a record; the rest must open on empty tables.
            $this->get($url)->assertSuccessful();
        }
    }

    /** Every tab of every list page runs its own query; one of them throwing hides behind a working «همه». */
    public function test_every_list_tab_and_search_runs_on_real_rows(): void
    {
        $this->actingAs(User::create(['name' => 'A', 'email' => 'tabs@x.com', 'password' => 'password']));
        Filament::setCurrentPanel('admin');

        $checked = 0;
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $index = $resource::getPages()['index'] ?? null;
            if ($index === null) {
                continue;
            }
            $pageClass = $index->getPage();
            $probe = new $pageClass;
            $tabs = method_exists($probe, 'getTabs') ? array_keys($probe->getTabs()) : [];
            foreach ($tabs ?: [null] as $tab) {
                $component = Livewire::test($pageClass);
                if ($tab !== null) {
                    $component->set('activeTab', (string) $tab);
                }
                $component->set('tableSearch', 'a')->assertSuccessful();
                $checked++;
            }
        }
        $this->assertGreaterThan(5, $checked);
    }
}
