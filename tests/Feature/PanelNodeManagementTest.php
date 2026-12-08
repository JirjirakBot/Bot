<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\LocationInfo;
use App\Panels\PanelAdapterFactory;
use App\Services\PanelNodeSyncService;
use App\Services\Provisioning\LocationSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

class PanelNodeManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$locations = null;
        parent::tearDown();
    }

    public function test_sync_discovers_nodes_preserves_custom_names_and_safely_marks_missing_nodes(): void
    {
        [$tenant, $panel] = $this->tenantAndPanel();
        FakePanelAdapter::$locations = [
            new LocationInfo(
                ref: '10',
                name: 'Germany Remote',
                protocol: 'vless',
                enabled: true,
                raw: ['port' => 443, 'streamSettings' => '{"network":"ws"}'],
            ),
            new LocationInfo(ref: '20', name: 'Disabled Remote', protocol: 'vmess', enabled: false),
        ];

        $stats = app(PanelNodeSyncService::class)->sync($panel);

        // `refused` is the fourth outcome a sync can have: «the panel answered with nothing while we
        // hold locations», which is refused rather than acted on. Null here — this pass was normal.
        $this->assertSame(['found' => 2, 'added' => 2, 'updated' => 0, 'missing' => 0, 'refused' => null], $stats);
        $germany = Location::where('panel_id', $panel->id)->where('external_ref', '10')->firstOrFail();
        $disabled = Location::where('panel_id', $panel->id)->where('external_ref', '20')->firstOrFail();
        $this->assertSame('inbound', $germany->remote_kind);
        $this->assertSame('vless', $germany->protocol);
        $this->assertSame(443, $germany->port);
        $this->assertSame('ws', $germany->protocol_defaults['transport']);
        $this->assertTrue($germany->sale_enabled);
        $this->assertFalse($disabled->sale_enabled);
        $this->assertSame('disabled', $disabled->sync_status);

        $germany->update(['name' => '🇩🇪 نام سفارشی مدیر']);
        $manual = Location::create([
            'tenant_id' => $tenant->id,
            'panel_id' => $panel->id,
            'name' => 'Manual',
            'external_ref' => '99',
            'is_manual' => true,
            'sync_status' => 'manual',
            'sale_enabled' => true,
        ]);
        FakePanelAdapter::$locations = [
            new LocationInfo(ref: '10', name: 'Germany Renamed Remotely', protocol: 'vless', enabled: true),
        ];

        $stats = app(PanelNodeSyncService::class)->sync($panel->fresh());

        $this->assertSame(1, $stats['missing']);
        $this->assertSame('🇩🇪 نام سفارشی مدیر', $germany->fresh()->name);
        $this->assertSame('Germany Renamed Remotely', $germany->fresh()->remote_name);
        $this->assertSame('missing', $disabled->fresh()->sync_status);
        $this->assertFalse($disabled->fresh()->sale_enabled);
        $this->assertSame('manual', $manual->fresh()->sync_status);
        $this->assertTrue($manual->fresh()->sale_enabled);
        $this->assertSame(1, $panel->fresh()->meta['node_sync']['missing']);
    }

    public function test_capacity_limit_excludes_full_node_and_priority_orders_remaining_nodes(): void
    {
        [$tenant, $panel] = $this->tenantAndPanel();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'General', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id,
            'category_id' => $category->id,
            'name' => '30 days',
            'duration_days' => 30,
            'protocols' => ['vless'],
            'price_retail' => 100000,
            'visibility' => 'public',
            'is_active' => true,
        ]);
        $full = Location::create([
            'tenant_id' => $tenant->id,
            'panel_id' => $panel->id,
            'name' => 'Full',
            'capacity' => 1,
            'sort_order' => 0,
            'sale_enabled' => true,
        ]);
        $available = Location::create([
            'tenant_id' => $tenant->id,
            'panel_id' => $panel->id,
            'name' => 'Available',
            'capacity' => 5,
            'sort_order' => 10,
            'sale_enabled' => true,
        ]);
        $plan->locations()->sync([
            $full->id => ['price_delta' => 0],
            $available->id => ['price_delta' => 0],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 101]);
        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => 'new',
            'status' => 'active',
            'amount' => 100000,
            'currency' => 'IRT',
            'meta' => ['location_id' => $full->id],
        ]);
        Account::create([
            'order_id' => $order->id,
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'panel_id' => $panel->id,
            // The node an account occupies is the account's own column now, not a JSON field on
            // its order — that is what makes the capacity count an indexed group-by.
            'location_id' => $full->id,
            'external_id' => 'full-node-user',
            'status' => 'active',
        ]);

        $candidates = app(LocationSelector::class)->candidates($plan->fresh(), $full);

        $this->assertSame([$available->id], $candidates->pluck('id')->all());
        $this->assertSame($available->id, app(LocationSelector::class)->select($plan->fresh(), $full)->id);
    }

    public function test_panel_type_labels_describe_the_real_remote_resource(): void
    {
        $this->assertSame('اینباند (Inbound) در 3x-ui', PanelNodeSyncService::resourceLabel('3x-ui'));
        $this->assertSame('تگ اینباند (Inbound Tag) در Marzban', PanelNodeSyncService::resourceLabel('marzban'));
        $this->assertSame('گروه (Group) در PasarGuard', PanelNodeSyncService::resourceLabel('pasarguard'));
    }

    /** @return array{Tenant, Panel} */
    private function tenantAndPanel(): array
    {
        $tenant = Tenant::create([
            'slug' => 'node-test-'.uniqid(),
            'name' => 'Node Test',
            'type' => 'seller',
            'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id,
            'type' => '3x-ui',
            'name' => 'Primary',
            'base_url' => 'https://panel.test',
            'token' => 'token',
            'status' => 'active',
        ]);

        return [$tenant, $panel];
    }
}
