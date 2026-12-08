<?php

namespace Tests\Feature;

use App\Filament\Widgets\FinancialStatsWidget;
use App\Filament\Widgets\OrdersChartWidget;
use App\Filament\Widgets\ProtocolSplitWidget;
use App\Filament\Widgets\RevenueChartWidget;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\AdminDashboard;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Dashboard widgets may cache DATA, never Eloquent objects.
 *
 * Three of them cached the Collection straight off `->get()` / `->pluck()`. The cache store is Redis,
 * which serializes what it holds, and the Collection came back out as __PHP_Incomplete_Class — so
 * every refresh of /admin threw "Cannot use object of type __PHP_Incomplete_Class as array" until the
 * five-minute entry expired, then worked once, then threw again.
 *
 * This is the second time this has bitten: TenantResolver::byWebhookSecret() hit exactly the same wall
 * and carries the comment "caching Eloquent models breaks under serialization" — it caches only an id
 * for that reason. The widgets never got the memo, so the rule is pinned here instead of restated in
 * a comment nobody reads before writing the next widget.
 *
 * Asserting on what is WRITTEN rather than on a deserialization failure is deliberate: whether an
 * unserialize actually breaks depends on the driver and the autoloader state at read time, so a test
 * that tried to reproduce the crash would pass on a store that happens to cope. "No objects in the
 * cache" is the invariant that makes the crash impossible in the first place.
 */
class DashboardWidgetCacheTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{class-string, string}> */
    public static function widgets(): array
    {
        return [
            'orders chart' => [OrdersChartWidget::class, 'getData'],
            'revenue chart' => [RevenueChartWidget::class, 'getData'],
            'protocol split' => [ProtocolSplitWidget::class, 'getData'],
            'financial stats' => [FinancialStatsWidget::class, 'getStats'],
            // The dashboard's own figures (AdminDashboard), each method a widget's data.
            'kpis' => [AdminDashboard::class, 'kpis'],
            'revenue sources' => [AdminDashboard::class, 'revenueSources'],
            'servers' => [AdminDashboard::class, 'servers'],
            'recent orders' => [AdminDashboard::class, 'recentOrders'],
            'activity' => [AdminDashboard::class, 'activity'],
            'attention' => [AdminDashboard::class, 'attention'],
        ];
    }

    #[DataProvider('widgets')]
    public function test_a_widget_caches_plain_data_and_no_eloquent_objects(string $widget, string $method): void
    {
        $this->world();
        Cache::flush();

        (new ReflectionMethod($widget, $method))->invoke(new $widget);

        $cached = $this->cachedWidgetValues();
        $this->assertNotEmpty($cached, "[{$widget}] cached nothing — has the key prefix changed?");

        foreach ($cached as $key => $value) {
            $this->assertNotInstanceOf(Collection::class, $value, "[{$key}] cached a Collection");
            $this->assertNotInstanceOf(EloquentCollection::class, $value, "[{$key}] cached an Eloquent collection");
            $this->assertTrue(
                $this->isPlainData($value),
                "[{$key}] cached an object; widgets may only cache arrays and scalars",
            );
        }
    }

    /**
     * The whole point is that reading a cached widget back works. Rendering twice exercises the
     * second, cache-reading path — which is the one that used to throw.
     */
    #[DataProvider('widgets')]
    public function test_a_widget_renders_the_same_from_a_warm_cache(string $widget, string $method): void
    {
        $this->world();
        Cache::flush();

        $reflection = new ReflectionMethod($widget, $method);
        $cold = $reflection->invoke(new $widget);
        $warm = $reflection->invoke(new $widget);

        // Stat widgets return view objects that are not comparable; charts return plain arrays.
        if (is_array($cold) && ($cold['datasets'] ?? null) !== null) {
            $this->assertEquals($cold, $warm, 'a warm cache must render what a cold one did');
        } else {
            $this->assertSameSize($cold, $warm);
        }
    }

    /** Recursively true when the value holds nothing but arrays and scalars. */
    private function isPlainData(mixed $value): bool
    {
        if (is_object($value)) {
            return false;
        }
        if (! is_array($value)) {
            return true;
        }

        foreach ($value as $item) {
            if (! $this->isPlainData($item)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> everything the widgets put in the cache, by key. */
    private function cachedWidgetValues(): array
    {
        $keys = [
            'widget:orders-chart:30', 'widget:orders-chart:7', 'widget:orders-chart:90',
            'widget:revenue-chart:30', 'widget:revenue-chart:7', 'widget:revenue-chart:90',
            'widget:protocol-split', 'widget:financial-stats',
            'admin-dash:kpis', 'admin-dash:sources:30', 'admin-dash:servers:6',
            'admin-dash:recent-orders:6', 'admin-dash:activity:6', 'admin-dash:attention',
        ];

        $found = [];
        foreach ($keys as $key) {
            if (Cache::has($key)) {
                $found[$key] = Cache::get($key);
            }
        }

        return $found;
    }

    /** Enough data that the aggregates return rows rather than nothing. */
    private function world(): void
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 501]);

        foreach (['paid', 'active'] as $i => $status) {
            Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => $status, 'amount' => 100000 * ($i + 1), 'currency' => 'IRT',
            ]);
        }
    }
}
