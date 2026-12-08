<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Hiddify\HiddifyAdapter;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The reconciliation read path: getAccounts().
 *
 * Reading one account at a time is what capped usage freshness install-wide. On 3x-ui every
 * account cost TWO requests (`clients/get` + `clients/links`), so a 500-account page was 1 000
 * sequential round-trips and a 10 000-account panel needed ten hours of half-hourly runs to
 * complete a single pass — traffic figures and the 80/95/100% quota warnings ran up to a day
 * behind on exactly the panels carrying the most customers.
 */
class PanelBulkReadTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $type): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** A 3x-ui inbound list carrying usage in clientStats and the subId in settings.clients. */
    private function inboundList(array $emails): array
    {
        $clients = [];
        $stats = [];
        foreach ($emails as $i => $email) {
            $clients[] = ['email' => $email, 'id' => "uuid-{$i}", 'subId' => "sub{$i}"];
            $stats[] = [
                'email' => $email,
                'up' => 1_000_000,
                'down' => 2_000_000,
                'total' => 10 * 1073741824,   // 10 GB cap
                'expiryTime' => now()->addDays(15)->getTimestamp() * 1000,
                'enable' => true,
            ];
        }

        return ['success' => true, 'obj' => [[
            'id' => 1,
            'remark' => 'inbound-1',
            'protocol' => 'vless',
            'enable' => true,
            'settings' => json_encode(['clients' => $clients]),
            'clientStats' => $stats,
        ]]];
    }

    public function test_three_x_ui_reads_a_whole_page_in_one_request(): void
    {
        Http::fake([
            '*/panel/api/inbounds/list' => Http::response($this->inboundList(['a', 'b', 'c'])),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $results = (new ThreeXuiAdapter($this->panel('3x-ui')))->getAccounts(['a', 'b', 'c']);

        $this->assertCount(3, $results);
        // up + down, because 3x-ui splits usage across two counters and caps on their sum.
        $this->assertSame(3_000_000, $results['a']->usedTrafficBytes);
        $this->assertSame(10.0, $results['b']->dataLimitGb);
        $this->assertTrue($results['c']->expiresAt->isFuture());

        // Exactly ONE inbounds/list call, and crucially no per-account clients/get at all.
        $urls = collect(Http::recorded())->map(fn ($c) => $c[0]->url());
        $this->assertSame(
            0,
            $urls->filter(fn ($u) => str_contains($u, '/clients/get/'))->count(),
            'a bulk read must not fall back to per-account requests',
        );
        $this->assertSame(1, $urls->filter(fn ($u) => str_contains($u, '/inbounds/list'))->count());
    }

    /** A disabled client must come back disabled, not silently active. */
    public function test_three_x_ui_bulk_read_carries_the_disabled_state(): void
    {
        $payload = $this->inboundList(['a']);
        $payload['obj'][0]['clientStats'][0]['enable'] = false;

        Http::fake([
            '*/panel/api/inbounds/list' => Http::response($payload),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $results = (new ThreeXuiAdapter($this->panel('3x-ui')))->getAccounts(['a']);

        $this->assertSame('disabled', $results['a']->status);
    }

    /**
     * A fork that omits clientStats must degrade to the per-account path, NOT report zero usage —
     * zero would read as "this customer used nothing" and reset their quota warnings.
     */
    public function test_three_x_ui_falls_back_per_account_when_the_list_omits_a_client(): void
    {
        $payload = $this->inboundList(['a']);   // 'b' is absent from the list entirely

        Http::fake([
            '*/panel/api/inbounds/list' => Http::response($payload),
            '*/panel/api/clients/get/*' => Http::response(['success' => true, 'obj' => [
                'client' => [
                    'email' => 'b', 'enable' => true, 'totalGB' => 5 * 1073741824,
                    'expiryTime' => now()->addDays(3)->getTimestamp() * 1000, 'subId' => 'subB',
                ],
                'usedTraffic' => 4242,
            ]]),
            '*/panel/api/clients/links/*' => Http::response(['success' => true, 'obj' => []]),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $results = (new ThreeXuiAdapter($this->panel('3x-ui')))->getAccounts(['a', 'b']);

        $this->assertCount(2, $results);
        $this->assertSame(3_000_000, $results['a']->usedTrafficBytes, 'from the bulk list');
        $this->assertSame(4242, $results['b']->usedTrafficBytes, 'from the per-account fallback');
    }

    /** An id that exists nowhere is simply absent, so one dead account cannot fail the page. */
    public function test_an_unknown_id_is_absent_rather_than_fatal(): void
    {
        Http::fake([
            '*/panel/api/inbounds/list' => Http::response($this->inboundList(['a'])),
            '*/panel/api/clients/get/*' => Http::response(['success' => false, 'msg' => 'not found'], 404),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $results = (new ThreeXuiAdapter($this->panel('3x-ui')))->getAccounts(['a', 'ghost']);

        $this->assertArrayHasKey('a', $results);
        $this->assertArrayNotHasKey('ghost', $results);
    }

    /**
     * The default loop is still the floor: an adapter with no bulk endpoint keeps working, and one
     * missing account must not take the rest of the page down with it.
     *
     * Marzban answers `/api/users` with nothing here, which is what a fork that does not implement
     * the list looks like — so the adapter degrades to per-account reads rather than reporting the
     * whole page as zero-usage, which would reset every customer's quota warnings.
     */
    public function test_the_default_bulk_read_loops_and_tolerates_a_missing_account(): void
    {
        Http::fake([
            '*/api/users*' => Http::response([]),
            '*/api/user/good' => Http::response([
                'username' => 'good', 'status' => 'active', 'data_limit' => 0,
                'used_traffic' => 777, 'expire' => now()->addDays(10)->getTimestamp(), 'links' => [],
            ]),
            '*/api/user/gone' => Http::response(['detail' => 'Not Found'], 404),
        ]);

        $results = (new MarzbanAdapter($this->panel('marzban')))->getAccounts(['good', 'gone']);

        $this->assertSame(777, $results['good']->usedTrafficBytes);
        $this->assertArrayNotHasKey('gone', $results);
    }

    /**
     * A deleted account is an ANSWER, and an answer is not an error.
     *
     * «gone from the panel» is a stable state, so the half-hourly sweep re-asks about every deleted
     * account for ever and used to log one ERROR per account per pass. Measured on one production
     * server: thousands of lines in a day — nearly everything in the log, which is what grew laravel.log
     * to hundreds of MB and buried the handful of real errors underneath it.
     *
     * The absence is already modelled (missing_strikes) and already reported to the seller once, by
     * SyncPanelAccountsJob::markMissing(). Logging it again every thirty minutes adds nothing.
     */
    public function test_an_account_deleted_on_the_panel_is_not_logged_as_an_error(): void
    {
        Exceptions::fake();

        Http::fake([
            '*/api/users*' => Http::response([]),
            '*/api/user/gone' => Http::response(['detail' => 'Not Found'], 404),
        ]);

        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $results = $adapter->getAccounts(['gone']);

        $this->assertArrayNotHasKey('gone', $results, 'still absent from the result — that is how «missing» is said');
        $this->assertSame([], $adapter->unreadable(), 'and missing is not the same as unreadable');
        Exceptions::assertNothingReported();
    }

    /** A read that genuinely FAILED is still reported, and still counts as unreadable. */
    public function test_a_read_that_actually_failed_is_still_reported(): void
    {
        Exceptions::fake();

        Http::fake([
            '*/api/users*' => Http::response([]),
            '*/api/user/broken' => Http::response(['detail' => 'upstream exploded'], 500),
        ]);

        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $results = $adapter->getAccounts(['broken']);

        $this->assertArrayNotHasKey('broken', $results);
        $this->assertSame(['broken'], $adapter->unreadable(), 'a 500 is no answer at all');
        Exceptions::assertReported(fn (PanelRequestFailed $e) => str_contains($e->getMessage(), 'HTTP 500'));
    }

    /**
     * A host that is down is asked once, not once per account.
     *
     * Seen in production: one panel down, and every sync run fell back from the failed bulk
     * list to a per-account read that hit the same dead host for every account on the page — hundreds
     * of identical «cURL error 7» per run, and with a connect timeout instead of a refusal, 500 × 8 s
     * of waiting inside one job.
     */
    public function test_a_dead_host_is_asked_once_rather_than_once_per_account(): void
    {
        Exceptions::fake();
        Http::fake(['*' => Http::failedConnection()]);

        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $ids = array_map(fn (int $i) => "u{$i}", range(1, 50));
        $results = $adapter->getAccounts($ids);

        $this->assertSame([], $results);
        $this->assertSame($ids, $adapter->unreadable(), 'every account is unreadable — none is counted as vanished');
        // The bulk list, then ONE per-account try that proves the host is gone.
        $this->assertLessThanOrEqual(2, count(Http::recorded()));
        Exceptions::assertReportedCount(2);
    }

    /**
     * The same for the adapters with a bulk read of their own: each falls back to the per-account
     * loop when its list fails, and 10-25's 900-request runs came from PasarGuard's fallback.
     */
    public function test_a_dead_host_behind_a_bulk_read_is_not_asked_per_account_either(): void
    {
        foreach (['pasarguard' => PasarGuardAdapter::class, '3x-ui' => ThreeXuiAdapter::class, 'hiddify' => HiddifyAdapter::class] as $type => $class) {
            Http::clearResolvedInstances();
            Http::fake(['*' => Http::failedConnection()]);
            Exceptions::fake();

            $adapter = new $class($this->panel($type));
            $ids = array_map(fn (int $i) => "{$type}_{$i}", range(1, 40));
            $results = $adapter->getAccounts($ids);

            $this->assertSame([], $results, $type);
            $this->assertSame($ids, $adapter->unreadable(), "{$type}: unreadable, never missing");
            $this->assertLessThanOrEqual(4, count(Http::recorded()), "{$type}: asked once or twice, not 40 times");
        }
    }

    /** An HTTP error is the panel answering about ONE account: the rest of the page is still read. */
    public function test_an_http_error_on_one_account_does_not_stop_the_page(): void
    {
        Exceptions::fake();
        Http::fake([
            '*/api/users*' => Http::response([]),
            '*/api/user/broken' => Http::response(['detail' => 'upstream exploded'], 500),
            '*/api/user/good' => Http::response([
                'username' => 'good', 'status' => 'active', 'data_limit' => 0,
                'used_traffic' => 5, 'expire' => now()->addDays(10)->getTimestamp(), 'links' => [],
            ]),
        ]);

        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $results = $adapter->getAccounts(['broken', 'good']);

        $this->assertSame(['good'], array_keys($results));
        $this->assertSame(['broken'], $adapter->unreadable());
    }

    // ── Marzban and PasarGuard: the two that were still reading one at a time ────────────

    /** A Marzban `/api/users` page, in the envelope the panel and its forks return. */
    private function userList(array $usernames, ?int $total = null): array
    {
        $users = [];
        foreach ($usernames as $i => $name) {
            $users[] = [
                'username' => $name,
                'status' => 'active',
                'used_traffic' => 1_000 * ($i + 1),
                'data_limit' => 10 * 1073741824,
                'expire' => now()->addDays(15)->getTimestamp(),
                'links' => [],
            ];
        }

        return ['users' => $users, 'total' => $total ?? count($users)];
    }

    /**
     * The finding this covers: Marzban inherited the per-account loop, so a 500-account page was
     * 500 sequential requests and a large shop's usage ran hours behind — which is late quota
     * warnings, and a metered service billed for traffic it moved this morning.
     */
    public function test_marzban_reads_a_whole_page_in_one_request(): void
    {
        Http::fake(['*/api/users*' => Http::response($this->userList(['a', 'b', 'c']))]);

        $results = (new MarzbanAdapter($this->panel('marzban')))->getAccounts(['a', 'b', 'c']);

        $this->assertCount(3, $results);
        $this->assertSame(1_000, $results['a']->usedTrafficBytes);
        $this->assertSame(10.0, $results['b']->dataLimitGb);
        $this->assertTrue($results['c']->expiresAt->isFuture());

        $urls = collect(Http::recorded())->map(fn ($c) => $c[0]->url());
        $this->assertSame(
            0,
            $urls->filter(fn ($u) => str_contains($u, '/api/user/'))->count(),
            'a bulk read must not fall back to per-account requests',
        );
    }

    public function test_pasarguard_reads_a_whole_page_in_one_request(): void
    {
        Http::fake(['*/api/users*' => Http::response($this->userList(['a', 'b']))]);

        $results = (new PasarGuardAdapter($this->panel('pasarguard')))->getAccounts(['a', 'b']);

        $this->assertCount(2, $results);
        $this->assertSame(2_000, $results['b']->usedTrafficBytes);
        $this->assertSame(
            0,
            collect(Http::recorded())->map(fn ($c) => $c[0]->url())
                ->filter(fn ($u) => str_contains($u, '/api/user/'))->count(),
        );
    }

    /** A page smaller than the limit ends the walk — a fork that omits `total` must still stop. */
    public function test_the_marzban_page_walk_stops_on_a_short_page(): void
    {
        Http::fake(['*/api/users*' => Http::response(['users' => [
            ['username' => 'a', 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0, 'expire' => 0, 'links' => []],
        ]])]);

        $results = (new MarzbanAdapter($this->panel('marzban')))->getAccounts(['a']);

        $this->assertSame(5, $results['a']->usedTrafficBytes);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($c) => str_contains($c[0]->url(), '/api/users'))->count());
    }

    // ── Who is connected: the other thing the same list already knew ────────────────────

    /**
     * `listOnline()` returned a hardcoded empty array on both of these, with a note saying a bulk
     * endpoint could be added later. The list has carried `online_at` all along.
     *
     * The cost of the stub was not cosmetic: `last_connect_at` never got stamped, so «never
     * connected» was true of every account on the panel — which is why the inactive nudge had to be
     * taught to skip these panels rather than message customers in daily use.
     */
    public function test_marzban_reports_who_is_connected(): void
    {
        // The panel's own wire format: a NAIVE UTC datetime, no zone, sometimes with microseconds.
        // This test used to build the stamp with toIso8601String(), which carries «+03:30» — a shape
        // Marzban never sends — and so passed while every real Marzban panel reported nobody online.
        Http::fake(['*/api/users*' => Http::response(['users' => [
            ['username' => 'live', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => now('UTC')->subSeconds(30)->format('Y-m-d\\TH:i:s.u')],
            ['username' => 'idle', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => now('UTC')->subHours(6)->format('Y-m-d\\TH:i:s')],
            ['username' => 'never', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => null],
        ]])]);

        $online = (new MarzbanAdapter($this->panel('marzban')))->listOnline();

        $this->assertSame(['live'], $online);
    }

    public function test_pasarguard_reports_who_is_connected(): void
    {
        Http::fake(['*/api/users*' => Http::response(['users' => [
            // PasarGuard's own format: UTC with an explicit «Z».
            ['username' => 'live', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => now('UTC')->subSeconds(10)->format('Y-m-d\\TH:i:s\\Z')],
            ['username' => 'idle', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0, 'online_at' => now('UTC')->subDay()->format('Y-m-d\\TH:i:s\\Z')],
        ]])]);

        $this->assertSame(['live'], (new PasarGuardAdapter($this->panel('pasarguard')))->listOnline());
    }

    /** An unreadable timestamp is not a connection, and a panel that errors is not a failed sync. */
    public function test_an_unusable_online_list_is_empty_rather_than_fatal(): void
    {
        Http::fake(['*/api/users*' => Http::response(['users' => [
            ['username' => 'garbled', 'online_at' => 'not-a-date'],
        ]])]);

        $this->assertSame([], (new MarzbanAdapter($this->panel('marzban')))->listOnline());

        Http::fake(['*/api/users*' => Http::response(['detail' => 'boom'], 500)]);

        $this->assertSame([], (new MarzbanAdapter($this->panel('marzban')))->listOnline());
    }

    /**
     * A held service must survive the bulk read, or the sweep that watches for a first connection
     * loses sight of it: the sync writes `starts_on_first_use` on EVERY pass, so a bulk result that
     * forgot the flag would clear it, and the customer would never be told their service had begun.
     */
    public function test_a_held_account_stays_held_through_the_bulk_read(): void
    {
        Http::fake(['*/api/users*' => Http::response(['users' => [
            ['username' => 'held', 'status' => 'on_hold', 'used_traffic' => 0, 'data_limit' => 0,
                'expire' => 0, 'on_hold_expire_duration' => 30 * 86400],
        ]])]);

        $result = (new MarzbanAdapter($this->panel('marzban')))->getAccounts(['held'])['held'];

        $this->assertTrue($result->notStarted);
        $this->assertSame(30, $result->holdDays);
        $this->assertNull($result->expiresAt, 'nothing has started, so there is no end date yet');
    }

    /** An account the list does not describe is fetched individually rather than guessed at. */
    public function test_marzban_falls_back_per_account_for_someone_the_list_missed(): void
    {
        Http::fake([
            '*/api/users*' => Http::response($this->userList(['a'])),
            '*/api/user/b' => Http::response([
                'username' => 'b', 'status' => 'active', 'data_limit' => 0,
                'used_traffic' => 4242, 'expire' => now()->addDays(3)->getTimestamp(), 'links' => [],
            ]),
        ]);

        $results = (new MarzbanAdapter($this->panel('marzban')))->getAccounts(['a', 'b']);

        $this->assertSame(1_000, $results['a']->usedTrafficBytes, 'from the bulk list');
        $this->assertSame(4242, $results['b']->usedTrafficBytes, 'from the per-account fallback');
    }
}
