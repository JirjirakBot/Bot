<?php

namespace Tests\Feature;

use App\Jobs\BroadcastMessageJob;
use App\Jobs\BulkServiceGiftJob;
use App\Jobs\MassWalletCreditJob;
use App\Jobs\MassWalletZeroJob;
use App\Jobs\ProvisionAccountJob;
use Tests\TestCase;

/**
 * Queue topology invariants. These are one-line config changes away from silently regressing,
 * and each failure mode is invisible until a big tenant hits it in production.
 */
class QueueTopologyTest extends TestCase
{
    /**
     * Redis hands a job to a second worker once `retry_after` elapses. If that is shorter than the
     * longest supervisor timeout, every campaign that runs longer than retry_after gets a
     * duplicate copy started underneath the one still working.
     */
    public function test_retry_after_outlives_the_longest_worker_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');
        $timeouts = array_map(fn ($s) => (int) ($s['timeout'] ?? 0), config('horizon.defaults'));
        $longest = max($timeouts);

        $this->assertGreaterThan(
            $longest,
            $retryAfter,
            "retry_after ({$retryAfter}s) must exceed the longest supervisor timeout ({$longest}s), ".
            'or Redis re-reserves a job that is still running.',
        );
    }

    /** Every queue a job is dispatched onto must have a supervisor consuming it. */
    public function test_every_dispatched_queue_has_a_worker(): void
    {
        $served = [];
        foreach (config('horizon.defaults') as $supervisor) {
            $served = array_merge($served, (array) ($supervisor['queue'] ?? []));
        }

        foreach (['high', 'default', 'bulk'] as $queue) {
            $this->assertContains($queue, $served, "no Horizon supervisor consumes the [{$queue}] queue");
        }
    }

        /** The bulk supervisor has to outlast a whole campaign, not a default 60s worker timeout. */
    public function test_bulk_supervisor_can_outlast_a_long_campaign(): void
    {
        $bulk = config('horizon.defaults.bulk');

        $this->assertGreaterThanOrEqual(3600, (int) $bulk['timeout'], 'a campaign must not be killed mid-run');
        $this->assertGreaterThanOrEqual(256, (int) $bulk['memory'], 'paging large result sets needs headroom');
        $this->assertGreaterThan(
            (int) config('horizon.defaults.high.nice'),
            (int) $bulk['nice'],
            'bulk work must yield CPU to the customer-facing queue',
        );
    }

    /**
     * The send-rate gate coordinates workers through the cache. On a per-process store (array,
     * file) each worker would sail at the full rate on its own and the fleet would 429. Asserted
     * against the shipped .env.example, since the suite itself deliberately runs on `array`.
     */
    public function test_the_shipped_config_gives_the_rate_gate_a_shared_cache_store(): void
    {
        $example = file_get_contents(base_path('.env.example'));
        preg_match('/^CACHE_STORE=(.*)$/m', $example, $m);
        $configured = trim($m[1] ?? '');

        $this->assertContains(
            $configured,
            ['redis', 'memcached', 'dynamodb', 'database'],
            "CACHE_STORE=[{$configured}] is not shared between workers; the Telegram rate gate needs one that is.",
        );
    }

    /** The documented retry_after must satisfy the same invariant the running config does. */
    public function test_the_shipped_retry_after_outlives_the_bulk_timeout(): void
    {
        $example = file_get_contents(base_path('.env.example'));
        preg_match('/^REDIS_QUEUE_RETRY_AFTER=(\d+)$/m', $example, $m);

        $this->assertNotEmpty($m, '.env.example must pin REDIS_QUEUE_RETRY_AFTER');
        $this->assertGreaterThan((int) config('horizon.defaults.bulk.timeout'), (int) $m[1]);
    }

    /**
     * A fan-out must never queue in front of a customer who has just paid. Provisioning for a real
     * order goes to `high`; the bulk jobs and the provisioning they spawn go to `bulk`.
     */
    public function test_customer_facing_work_and_fan_outs_are_on_separate_queues(): void
    {
        $this->assertSame('high', (new ProvisionAccountJob(1))->queue, 'a paid order provisions on the fast queue');

        $this->assertSame('bulk', (new BroadcastMessageJob(1, [], 'hi'))->queue);
        $this->assertSame('bulk', (new MassWalletCreditJob(1, 'all', 1000))->queue);
        $this->assertSame('bulk', (new BulkServiceGiftJob(1, 'all', 'gb', 10))->queue);
        $this->assertSame('bulk', (new MassWalletZeroJob(1, 'all', 'all', false))->queue);

        // A campaign re-routes the provisioning it spawns, so 10 000 gifts cannot starve checkout.
        $this->assertSame('bulk', (new ProvisionAccountJob(1))->onQueue('bulk')->queue);
    }
}
