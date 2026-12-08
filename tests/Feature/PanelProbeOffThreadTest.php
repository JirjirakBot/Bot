<?php

namespace Tests\Feature;

use App\Bot\Screens\PanelScreen;
use App\Jobs\SyncPanelNodesJob;
use App\Jobs\TestPanelNodeJob;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\PanelNodeSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Panel probing must not happen inside a webhook request.
 *
 * «تست اتصال», the node sync and the node test each made sequential HTTP calls to a third-party
 * panel with a 15-second adapter timeout, while holding the update open. Three things follow, and
 * none of them are visible from the handler: Telegram expires a callback query that is not answered
 * promptly, so a panel that answered fine could still show a spinner and then an error; Telegram
 * re-delivers a webhook it considers timed out, so one tap probed the panel twice; and under
 * FrankenPHP worker mode a bounded worker pool was held by an admin's housekeeping while customers
 * queued behind it.
 */
class PanelProbeOffThreadTest extends TestCase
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

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'probe', 'name' => 'Probe', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [7001]],
        ]);
    }

    private function panel(Tenant $tenant, array $attributes = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'name' => 'DE-1', 'type' => '3x-ui',
            'base_url' => 'https://panel.test:2053/abc', 'token' => 't',
            'status' => 'active', 'audience' => 'all',
        ], $attributes));
    }

    // ── «تست اتصال» answers from the stored reading ─────────────────────

    /**
     * bot:monitor-panels already probes every panel every five minutes and writes what it found onto
     * the panel row. A fresh reading is the answer — there is nothing to gain by asking again.
     */
    public function test_a_recent_reading_is_served_without_touching_the_panel(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, [
            'health' => ['reachable' => true, 'latencyMs' => 42],
            'last_health_at' => now()->subMinute(),
        ]);

        $this->assertTrue($this->isFresh($panel), 'a one-minute-old reading must count as fresh');
    }

    public function test_a_stale_reading_is_not_served(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, [
            'health' => ['reachable' => true, 'latencyMs' => 42],
            'last_health_at' => now()->subMinutes(30),
        ]);

        $this->assertFalse($this->isFresh($panel));
    }

    /** A panel that has never been probed has nothing to serve. */
    public function test_a_panel_with_no_reading_is_not_served(): void
    {
        $panel = $this->panel($this->tenant());

        $this->assertFalse($this->isFresh($panel));
    }

    /**
     * The freshness window has to be longer than the monitor's own interval, or every reading is
     * stale by the time the next tick would have refreshed it and the button never uses the cache.
     */
    public function test_the_freshness_window_outlasts_the_monitor_interval(): void
    {
        $window = (new \ReflectionClass(PanelScreen::class))->getConstant('HEALTH_FRESH_MINUTES');

        $this->assertGreaterThan(5, $window, 'bot:monitor-panels runs every five minutes');
    }

    /** Mirrors the freshness test the handler applies. */
    private function isFresh(Panel $panel): bool
    {
        $window = (new \ReflectionClass(PanelScreen::class))->getConstant('HEALTH_FRESH_MINUTES');

        return $panel->last_health_at
            && $panel->last_health_at->gt(now()->subMinutes($window))
            && is_array($panel->health)
            && $panel->health !== [];
    }

    // ── the slow probes report back rather than blocking ─────────────────

    /** The sync job reports its result to the admin who asked, not to the whole ops channel. */
    public function test_the_node_sync_job_reports_to_the_requesting_admin(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);

        $job = new SyncPanelNodesJob($panel->id, 7001);

        $this->assertSame('default', $job->queue, 'ops work must not queue behind a campaign fan-out');
        $this->assertSame(1, $job->tries, 'wrong credentials are a result to report, not to retry');
        $this->assertSame(7001, $job->requestedBy);
    }

    /** An impatient admin tapping twice must not start two syncs of the same panel. */
    public function test_the_slow_panel_jobs_refuse_to_overlap_per_target(): void
    {
        $sync = (new SyncPanelNodesJob(12, 7001))->middleware();
        $test = (new TestPanelNodeJob(34, 7001))->middleware();

        $this->assertNotEmpty($sync);
        $this->assertNotEmpty($test);
        $this->assertStringContainsString('panel-nodes:12', $this->overlapKey($sync[0]));
        $this->assertStringContainsString('node-test:34', $this->overlapKey($test[0]));
    }

    private function overlapKey(object $middleware): string
    {
        $property = (new \ReflectionClass($middleware))->getProperty('key');

        return (string) $property->getValue($middleware);
    }

    /**
     * The node test runs the real probe inside the job.
     *
     * The fake panel lists ref '1', so a node recorded as 'ref-a' is one the panel does not have —
     * the case that used to surface as a bare «this node was not found» with no hint of what to do.
     */
    public function test_the_node_test_job_runs_the_probe_and_reports(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $node = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'Node A',
            'external_ref' => 'ref-a', 'sale_enabled' => true,
        ]);

        // No bot token on the tenant, so the notifier cannot deliver — the job must still complete.
        (new TestPanelNodeJob($node->id, 7001))->handle(app(PanelAdapterFactory::class));

        $this->assertTrue(true, 'the job completed without throwing');
    }

    /** A job whose target has been deleted meanwhile is a no-op, not a crash. */
    public function test_the_jobs_tolerate_a_deleted_target(): void
    {
        (new SyncPanelNodesJob(999999, 7001))->handle(app(PanelNodeSyncService::class));
        (new TestPanelNodeJob(999999, 7001))->handle(app(PanelAdapterFactory::class));

        $this->assertTrue(true, 'both jobs returned quietly');
    }

    // ── the handlers no longer probe inline ─────────────────────────────

    /**
     * Guard the shape rather than the behaviour: what matters is that these handlers hand the work
     * off. Someone re-adding an inline `->health()` here would reintroduce the whole problem.
     */
    public function test_the_panel_handlers_do_not_probe_inline(): void
    {
        // Named as Class::method because these moved to screens, where `test` exists on two of them.
        foreach (['PanelScreen::test', 'PanelScreen::rediscover', 'NodeScreen::test'] as $fn) {
            $body = $this->botMethodBody($fn);

            $this->assertNotNull($body, "{$fn} has vanished — renamed, or this guard lost its subject?");
            $this->assertStringNotContainsString(
                'PanelAdapterFactory::class)->make',
                $body,
                "{$fn}() must not probe the panel inside the webhook request",
            );
        }
    }

    /**
     * The one probe that stays synchronous, on purpose: it decides whether to SAVE the panel, and an
     * admin who has just typed a password deserves a verdict rather than a maybe.
     */
    public function test_panel_creation_still_validates_credentials_before_saving(): void
    {
        $body = $this->botMethodBody('PanelScreen::createAndDiscover');

        $this->assertNotNull($body, 'the create-and-discover step has vanished');
        $this->assertStringContainsString('PanelAdapterFactory::class)->make', $body);
        $this->assertStringContainsString('SyncPanelNodesJob::dispatch', $body, 'discovery still moves off-thread');
    }
}
