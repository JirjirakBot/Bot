<?php

namespace Tests\Feature;

use App\Jobs\SyncPanelAccountsJob;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Support\ProvisionErrorText;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * What a sync pass does when the panel is not there to be read — from production logs.
 *
 *  · three panels behind one CDN answered 502 for fifteen seconds: a burst of errors, most of
 *    them the same error page for many different accounts, each carrying the page's whole markup.
 *  · a page of accounts asked for one at a time, on a panel answering slowly, ran past
 *    the job's 900-second timeout three runs in a row.
 *  · the user list of a very large PasarGuard server, held twice over, took a sync
 *    worker past its 256 MB and killed it mid-run — several «attempted too many times» in a week,
 *    each exactly `retry_after` after the job was queued.
 */
class PanelOutageReadTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR_PAGE = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title></title></head>'
        .'<body><section class="error-section"><h1>502</h1><p>Bad gateway</p></section></body></html>';

    private function panel(string $type, array $attributes = ['token' => 'tok']): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://panel.test', 'status' => 'active', 'audience' => 'all',
        ], $attributes));
    }

    private function user(string $name, array $extra = []): array
    {
        return array_merge([
            'username' => $name, 'status' => 'active', 'used_traffic' => 4_096,
            'data_limit' => 10 * 1073741824, 'expire' => now()->addDays(15)->getTimestamp(), 'links' => [],
        ], $extra);
    }

    /** @return list<string> what was reported, as text */
    private function reported(): array
    {
        return array_map(fn ($e) => $e->getMessage(), collect(Exceptions::reported())->all());
    }

    // ── a gateway answering for a panel that is down ────────────────────────────────────────

    public function test_a_gateway_error_is_about_the_panel_and_stops_the_page(): void
    {
        foreach (['pasarguard' => PasarGuardAdapter::class, 'marzban' => MarzbanAdapter::class] as $type => $class) {
            Http::clearResolvedInstances();
            Http::fake(['*' => Http::response(self::ERROR_PAGE, 502)]);
            Exceptions::fake();

            $adapter = new $class($this->panel($type));
            $ids = array_map(fn (int $i) => "{$type}_{$i}", range(1, 40));

            $this->assertSame([], $adapter->getAccounts($ids), $type);
            $this->assertSame($ids, $adapter->unreadable(), "{$type}: could not be asked — never «missing»");
            $this->assertLessThanOrEqual(4, count(Http::recorded()), "{$type}: one account was asked, not forty");
        }
    }

    public function test_the_error_pages_markup_stays_out_of_the_log(): void
    {
        Http::fake(['*' => Http::response(self::ERROR_PAGE, 502)]);
        Exceptions::fake();

        (new PasarGuardAdapter($this->panel('pasarguard')))->getAccounts(['a', 'b', 'c']);

        $this->assertNotEmpty($this->reported());
        foreach ($this->reported() as $message) {
            $this->assertStringContainsString('(HTTP 502): HTML error page', $message);
            $this->assertStringNotContainsString('<body', $message);
            $this->assertLessThan(200, strlen($message));
        }
    }

    public function test_a_plain_500_is_still_about_one_account(): void
    {
        // Unchanged: the panel answered, badly, about one user — the next one is still asked.
        Exceptions::fake();
        Http::fake([
            '*/api/users*' => Http::response([]),
            '*/api/user/broken' => Http::response(['detail' => 'upstream exploded'], 500),
            '*/api/user/good' => Http::response($this->user('good')),
        ]);

        $adapter = new MarzbanAdapter($this->panel('marzban'));

        $this->assertSame(['good'], array_keys($adapter->getAccounts(['broken', 'good'])));
        $this->assertSame(['broken'], $adapter->unreadable());
    }

    // ── a login the panel refused ───────────────────────────────────────────────────────────

    public function test_a_refused_login_stops_the_page_and_names_its_status(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(self::ERROR_PAGE, 502),
            '*' => Http::response([]),
        ]);
        Exceptions::fake();
        $panel = $this->panel('pasarguard', ['username' => 'admin', 'password' => 'secret']);
        $ids = array_map(fn (int $i) => "u{$i}", range(1, 30));

        $adapter = new PasarGuardAdapter($panel);

        $this->assertSame([], $adapter->getAccounts($ids));
        $this->assertSame($ids, $adapter->unreadable());
        $this->assertLessThanOrEqual(4, count(Http::recorded()), 'thirty accounts are not thirty logins');
        $this->assertContains("PasarGuard auth failed for panel #{$panel->id} (HTTP 502): HTML error page", $this->reported());
    }

    public function test_a_login_that_404s_is_a_wrong_address_not_thirty_vanished_services(): void
    {
        // A 404 on a USER read is the one failure that means «that account is not on the panel».
        // On the login it means the panel is not at that address, and says nothing about anybody.
        Http::fake(['*/api/admin/token' => Http::response(['detail' => 'Not Found'], 404), '*' => Http::response([])]);
        Exceptions::fake();
        $ids = ['a', 'b', 'c'];

        $adapter = new PasarGuardAdapter($this->panel('pasarguard', ['username' => 'admin', 'password' => 'secret']));

        $this->assertSame([], $adapter->getAccounts($ids));
        $this->assertSame($ids, $adapter->unreadable(), 'unreadable — a missing account is never in this list');
    }

    public function test_what_a_failure_is_about(): void
    {
        $this->assertTrue((new PanelRequestFailed('x', 502))->isHostWide());
        $this->assertTrue((new PanelRequestFailed('x', 504))->isGatewayFailure());
        $this->assertTrue((new PanelRequestFailed('x', 522))->isHostWide(), 'a CDN that could not reach the origin');
        $this->assertTrue((new PanelRequestFailed('x', 401, login: true))->isHostWide());
        $this->assertFalse((new PanelRequestFailed('x', 500))->isHostWide());
        $this->assertFalse((new PanelRequestFailed('x', 404))->isHostWide());
        $this->assertFalse((new PanelRequestFailed('x', 403))->isHostWide());

        $this->assertTrue((new PanelRequestFailed('x', 404))->isNotFound());
        $this->assertFalse((new PanelRequestFailed('x', 404, login: true))->isNotFound());
        $this->assertFalse((new PanelRequestFailed('x', 400, login: true))->isRejection());
    }

    public function test_a_login_answered_by_a_gateway_is_not_called_a_wrong_password(): void
    {
        $raw = 'PasarGuard auth failed for panel #11 (HTTP 502): HTML error page';

        $this->assertStringContainsString('مشکلِ رمز نیست', (string) ProvisionErrorText::explain($raw));
        $this->assertFalse(ProvisionErrorText::isPermanent($raw), 'an order that met it is retried');

        // The password really being wrong is still said, and still permanent.
        $wrong = 'PasarGuard auth failed for panel #12 (HTTP 401): {"detail":"Incorrect username or password"}';
        $this->assertStringContainsString('رمز یا توکن پنل', (string) ProvisionErrorText::explain($wrong));
        $this->assertTrue(ProvisionErrorText::isPermanent($wrong));

        // And a rate limit behind the login is read from the page's title, as before.
        $busy = 'PasarGuard auth failed for panel #7 (HTTP 429): HTML error page <title>429 Too Many Requests</title>';
        $this->assertStringContainsString('چند دقیقه بعد', (string) ProvisionErrorText::explain($busy));
        $this->assertFalse(ProvisionErrorText::isPermanent($busy));
    }

    public function test_a_rate_limit_page_keeps_its_title_in_the_message(): void
    {
        Http::fake(['*/api/admin/token' => Http::response('<html><head><title>429 Too Many Requests</title></head><body>slow down</body></html>', 429)]);
        Exceptions::fake();
        $panel = $this->panel('pasarguard', ['username' => 'admin', 'password' => 'secret']);

        (new PasarGuardAdapter($panel))->getAccounts(['a']);

        $this->assertContains(
            "PasarGuard auth failed for panel #{$panel->id} (HTTP 429): HTML error page <title>429 Too Many Requests</title>",
            $this->reported(),
        );
    }

    // ── asking one account at a time ────────────────────────────────────────────────────────

    public function test_asking_one_at_a_time_stops_when_its_budget_is_spent(): void
    {
        Exceptions::fake();
        Http::fake([
            '*/api/users*' => Http::response(['detail' => 'list is off'], 500),
            // A panel answering in a hundred seconds apiece.
            '*/api/user/*' => function ($request) {
                Carbon::setTestNow(now()->addSeconds(100));

                return Http::response($this->user(basename($request->url())));
            },
        ]);
        $ids = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];

        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $results = $adapter->getAccounts($ids);

        // Ten minutes: the sixth answer lands at 600 seconds, and nobody after it is asked.
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_keys($results));
        $this->assertSame(['g', 'h'], $adapter->unreadable(), 'left for the next run, not counted as gone');
    }

    public function test_a_fast_panel_is_asked_about_everybody(): void
    {
        Exceptions::fake();
        Http::fake([
            '*/api/users*' => Http::response(['detail' => 'list is off'], 500),
            '*/api/user/*' => fn ($request) => Http::response($this->user(basename($request->url()))),
        ]);
        $ids = array_map(fn (int $i) => "u{$i}", range(1, 25));

        $adapter = new MarzbanAdapter($this->panel('marzban'));

        $this->assertSame($ids, array_keys($adapter->getAccounts($ids)));
        $this->assertSame([], $adapter->unreadable());
    }

    // ── the list a sync worker holds in memory ──────────────────────────────────────────────

    public function test_the_pasarguard_list_keeps_only_what_its_readers_use(): void
    {
        // What the panel sends per user: credentials, the admin, notes, a next plan — 22 fields, of
        // which a sync pass reads ten. Held whole for 11,762 users that was 87 MB.
        $bulk = [
            'proxy_settings' => ['vless' => ['id' => Str::uuid()->toString(), 'flow' => ''], 'trojan' => ['password' => Str::random(32)]],
            'admin' => ['id' => 1, 'username' => 'owner'], 'note' => str_repeat('n', 500),
            'next_plan' => null, 'lifetime_used_traffic' => 9_999, 'created_at' => '2026-01-01T00:00:00',
        ];
        Http::fake(['*/api/users*' => Http::response(['total' => 2, 'users' => [
            $this->user('a', $bulk + ['online_at' => now('UTC')->toDateTimeString(), 'group_ids' => [3, 4], 'hwid_limit' => 2, 'subscription_url' => '/sub/aaa']),
            $this->user('b', $bulk + ['status' => 'on_hold', 'on_hold_expire_duration' => 86_400 * 30]),
        ]])]);

        $adapter = new PasarGuardAdapter($this->panel('pasarguard'));
        $results = $adapter->getAccounts(['a', 'b']);

        // Everything a pass writes is still there…
        $this->assertSame(4_096, $results['a']->usedTrafficBytes);
        $this->assertSame(10.0, $results['a']->dataLimitGb);
        $this->assertSame(2, $results['a']->ipLimit);
        $this->assertSame(['3', '4'], $results['a']->locationRefs);
        $this->assertSame('http://panel.test/sub/aaa', $results['a']->subscriptionUrl);
        $this->assertNotNull($results['a']->expiresAt);
        $this->assertTrue($results['b']->notStarted);
        $this->assertSame(30, $results['b']->holdDays);
        $this->assertSame(['a'], $adapter->listOnline());

        // …and what nobody reads is not carried.
        foreach (['proxy_settings', 'admin', 'note', 'next_plan', 'lifetime_used_traffic', 'created_at'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $results['a']->raw, $dropped);
        }
        $this->assertCount(1, Http::recorded(), 'one read of the list served both questions');
    }

    public function test_a_single_account_read_still_carries_the_whole_user(): void
    {
        // Only the LIST is cut down. Whoever asks about one account — a move to another panel reads
        // its note and groups — gets what the panel sent.
        Http::fake(['*/api/user/*' => Http::response($this->user('a', ['note' => 'moved by the bot', 'proxy_settings' => ['vless' => ['id' => 'x']]]))]);

        $result = (new PasarGuardAdapter($this->panel('pasarguard')))->getAccount('a');

        $this->assertSame('moved by the bot', $result->raw['note']);
        $this->assertArrayHasKey('proxy_settings', $result->raw);
    }

    // ── a run that was cut off ──────────────────────────────────────────────────────────────

    public function test_one_interrupted_run_is_a_second_delivery_not_a_failed_job(): void
    {
        $job = new SyncPanelAccountsJob(1);

        // The delivery Redis makes after a worker died under the job is allowed…
        $this->assertSame(2, $job->tries);
        // …while an exception, or running past the timeout, still fails it on the spot.
        $this->assertSame(1, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $job->timeout);
    }

    public function test_the_second_delivery_runs_the_pass_and_says_it_was_interrupted(): void
    {
        Http::fake(['*' => Http::response(['total' => 0, 'users' => []])]);
        Log::spy();
        $panel = $this->panel('pasarguard');

        $delivery = Mockery::mock(Job::class);
        $delivery->shouldReceive('attempts')->andReturn(2);
        $job = (new SyncPanelAccountsJob($panel->id))->setJob($delivery);
        $job->handle(app(PanelAdapterFactory::class));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'interrupted run')
            && $context['panel_id'] === $panel->id && $context['attempt'] === 2);
    }

    public function test_a_first_delivery_says_nothing(): void
    {
        Http::fake(['*' => Http::response(['total' => 0, 'users' => []])]);
        Log::spy();

        (new SyncPanelAccountsJob($this->panel('pasarguard')->id))->handle(app(PanelAdapterFactory::class));

        Log::shouldNotHaveReceived('warning');
    }
}
