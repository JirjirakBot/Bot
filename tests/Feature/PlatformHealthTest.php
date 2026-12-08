<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Support\PlatformHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The outage of 4 Sep 2026, and the two probes that could not have seen it.
 *
 * The disk filled, Redis refused every write with `MISCONF`, and for thirty-one minutes every
 * Telegram update 500'd. Meanwhile: the server was up, Docker was up, Octane had not crashed or
 * restarted once, `docker ps` said «healthy» for every container, and the only human signal was a
 * shop owner noticing the bot had gone quiet.
 *
 * Nothing was wrong with any of that. The app container's probe opened port 80 and found it open —
 * which it was. Laravel's `/up` returned 200 for a booted framework — which it was. Both were
 * measuring liveness of things that had never stopped being alive.
 *
 * These tests pin the two questions that would have caught it: «is the disk about to run out?» and
 * «can Redis actually be written to?».
 */
class PlatformHealthTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        // One shared fake for the whole test, so the request history survives across the two
        // `bot:ops-alerts` runs the throttle assertion needs.
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── The health endpoint ─────────────────────────────────────────────

    /** With nothing pointed at Redis, /up must not invent a dependency on it. */
    public function test_the_health_endpoint_passes_when_nothing_here_uses_redis(): void
    {
        // The suite's own configuration: array cache, sync queue. A deployment shaped like this is
        // genuinely not down when Redis is, and a probe that failed anyway would be lying.
        $this->assertFalse(PlatformHealth::usesRedis());

        $this->get('/up')->assertOk();
    }

    /**
     * With Redis load-bearing and unreachable, /up must FAIL.
     *
     * This is the whole point. `MISCONF` is not a connection error — Redis is up, answering, and
     * refusing writes — so anything short of an actual write returns a clean bill of health for a
     * server that cannot take an order.
     */
    public function test_the_health_endpoint_fails_when_redis_cannot_be_written_to(): void
    {
        config()->set('cache.default', 'redis');
        config()->set('database.redis.default', [
            'host' => '127.0.0.1',
            // A port nothing listens on: the write throws, which is what a MISCONF also does.
            'port' => 1,
            'database' => 0,
        ]);

        $this->assertTrue(PlatformHealth::usesRedis());
        $this->assertNotNull(PlatformHealth::redis(), 'an unusable Redis must report a reason');

        $this->get('/up')->assertStatus(500);
    }

    /**
     * The container probe must FAIL when Redis is unusable, and pass when it is not.
     *
     * This is the assertion the previous probe could never have made. `fsockopen` on port 80
     * answered «the port is open», which stayed true for the whole outage; and the obvious
     * replacement — curling `/up` — is worse than it looks here, because FrankenPHP 308s HTTP to an
     * HTTPS port nothing listens on inside the container, and `curl -f` treats a 3xx as success. So
     * the probe is asked in-process, and this pins both directions of its answer.
     */
    public function test_the_container_probe_fails_only_when_the_instance_cannot_serve(): void
    {
        $this->artisan('bot:health')->assertSuccessful();

        config()->set('cache.default', 'redis');
        config()->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 1, 'database' => 0]);

        $this->artisan('bot:health')->assertFailed();
    }

    // ── The disk figure ─────────────────────────────────────────────────

    public function test_the_disk_reading_describes_the_filesystem_the_app_runs_on(): void
    {
        $disk = PlatformHealth::disk();

        $this->assertNotNull($disk);
        $this->assertGreaterThan(0, $disk['total']);
        $this->assertSame($disk['total'] - $disk['free'], $disk['used']);
        $this->assertGreaterThanOrEqual(0, $disk['percent']);
        $this->assertLessThanOrEqual(100, $disk['percent']);
    }

    /**
     * «Unknown» is not «full».
     *
     * `disk_free_space()` returns false on a path it cannot stat, and a caller that read that as
     * zero free would page the operator at 3am about a disk that is fine.
     */
    public function test_an_unreadable_path_reports_nothing_rather_than_a_full_disk(): void
    {
        $this->assertNull(PlatformHealth::disk('/no/such/path/'.uniqid()));
    }

    // ── The alert ───────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the sendMessage payloads the platform bot issued */
    private function platformMessages(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $out[] = TelegramRequests::decode($r['request']) ?: [];
        }

        return $out;
    }

    private function armPlatformTarget(): void
    {
        config()->set('backup.bot_token', '999:PLATFORM');
        config()->set('backup.chat_id', 4242);
    }

    /**
     * The alert fires — and fires ONCE.
     *
     * The threshold is driven to zero rather than the disk being filled, so the test asserts the
     * decision and the throttle rather than the host it happens to run on. The second run matters
     * as much as the first: the condition does not clear on its own, and an hourly message about a
     * disk that is still 91% full is how an operator learns to mute the channel that will later
     * carry the one that matters.
     */
    public function test_a_filling_disk_pages_the_platform_operator_once(): void
    {
        $this->armPlatformTarget();
        config()->set('backup.disk_warn_percent', 0); // any disk is "too full"

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $sent = $this->platformMessages();
        $this->assertCount(1, $sent, 'the six-hour throttle must hold across runs');
        $this->assertSame(4242, (int) $sent[0]['chat_id']);
        $this->assertStringContainsString('فضای دیسک', $sent[0]['text']);
        $this->assertStringContainsString('گیگ آزاد از', $sent[0]['text'], 'the operator needs the figure, not just the verdict');
    }

    /** Below the threshold, nothing is sent at all. */
    public function test_a_healthy_disk_pages_nobody(): void
    {
        $this->armPlatformTarget();
        config()->set('backup.disk_warn_percent', 100.1); // no disk can reach this

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertSame([], $this->platformMessages());
    }

    /** The line an operator reads carries both halves: how much is left, and how full it is. */
    public function test_the_disk_line_states_the_figure_and_the_percentage(): void
    {
        $line = PlatformHealth::diskLine([
            'free' => 1_073_741_824, 'total' => 26_843_545_600, 'used' => 25_769_803_776, 'percent' => 96.0,
        ]);

        $this->assertStringContainsString('۹۶٪ پر', $line);
        $this->assertStringContainsString('گیگ آزاد از', $line);
    }

    /**
     * With no platform chat configured the command must stay silent — never fall back to a tenant.
     *
     * A seller cannot free disk on a server they do not own, and telling them the platform is
     * nearly full is both useless to them and nobody else's business.
     */
    public function test_ops_alerts_says_nothing_when_no_platform_chat_is_configured(): void
    {
        config()->set('backup.bot_token', null);
        config()->set('backup.chat_id', null);
        config()->set('backup.disk_warn_percent', 0); // the condition is met; the target is not

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertSame([], $this->platformMessages());
    }
}
