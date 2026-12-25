<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Alireza\AlirezaAdapter;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * x-ui (alireza0/x-ui) — the four ways it is NOT 3x-ui.
 *
 * It shares 3x-ui's data model but not its API, and each difference is a way to break a paid
 * order rather than a stylistic variation:
 *
 *  • no API token — the whole API is behind the dashboard's cookie session, so every call has to
 *    carry a cookie obtained by logging in with the admin credentials;
 *  • an inbound-scoped route tree under /xui/API/inbounds, where a client is updated and deleted
 *    by its PER-PROTOCOL credential (uuid / password / email / auth), not by its email;
 *  • an expired session answers with a redirect to the login page unless the request looks like
 *    AJAX — which Guzzle follows into a 200 of HTML that reads as a successful API answer;
 *  • one email may exist once panel-wide, so an account lives on exactly one inbound.
 */
class AlirezaPanelTest extends TestCase
{
    use RefreshDatabase;

    private function panel(array $attributes = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'alireza', 'name' => 'P',
            'base_url' => 'http://xui.test:54321', 'username' => 'admin', 'password' => 'admin',
            'status' => 'active', 'audience' => 'all',
        ], $attributes));
    }

    /** A login that hands back the session cookie, plus the settings call every read makes. */
    private function baseFakes(array $extra = [], array $settings = ['subEnable' => false]): void
    {
        Http::fake(array_merge([
            '*/login' => Http::response(
                ['success' => true, 'msg' => 'ok'],
                200,
                ['Set-Cookie' => 'x-ui=SESSIONVALUE; Path=/; HttpOnly'],
            ),
            '*/xui/setting/all' => Http::response(['success' => true, 'obj' => $settings]),
        ], $extra));
    }

    /** One inbound holding one client, in the shape the panel actually returns it. */
    private function inbound(array $client = [], string $protocol = 'vless', array $stat = []): array
    {
        return [
            'id' => 7,
            'remark' => 'de-1',
            'protocol' => $protocol,
            'enable' => true,
            'port' => 443,
            'settings' => json_encode(['clients' => [array_merge([
                'id' => 'UUID-OLD',
                'email' => 'cust-1',
                'totalGB' => 10 * 1073741824,
                'expiryTime' => 1893456000000,
                'limitIp' => 2,
                'enable' => true,
                'tgId' => '',
                'subId' => 'SUBOLD',
                'reset' => 0,
            ], $client)]]),
            'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp']),
            'clientStats' => [array_merge([
                'id' => 1,
                'inboundId' => 7,
                'email' => 'cust-1',
                'up' => 1_000_000,
                'down' => 2_000_000,
                'total' => 10 * 1073741824,
                'expiryTime' => 1893456000000,
                'enable' => true,
            ], $stat)],
        ];
    }

    private function adapter(?Panel $panel = null): AlirezaAdapter
    {
        return new AlirezaAdapter($panel ?? $this->panel());
    }

    // ── wiring ───────────────────────────────────────────────────────────

    public function test_the_factory_resolves_the_alireza_type(): void
    {
        $this->assertInstanceOf(AlirezaAdapter::class, app(PanelAdapterFactory::class)->make($this->panel()));
    }

    // ── authentication ───────────────────────────────────────────────────

    /**
     * The credentials are the API key here, so a health probe that skipped the login would call
     * the API anonymously and report a panel with a wrong password as perfectly reachable.
     */
    public function test_health_logs_in_and_replays_the_session_cookie(): void
    {
        $this->baseFakes(['*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => []])]);

        $this->assertTrue($this->adapter()->health()->reachable);

        $calls = collect(Http::recorded());
        $login = $calls->first(fn ($c) => str_contains($c[0]->url(), '/login'));
        $this->assertNotNull($login, 'the adapter must authenticate before calling the API');

        $list = $calls->first(fn ($c) => str_contains($c[0]->url(), '/xui/API/inbounds/'));
        $this->assertSame('x-ui=SESSIONVALUE', $list[0]->header('Cookie')[0] ?? null);
    }

    /**
     * Without the AJAX header the panel answers an expired session with a 307 to the login PAGE,
     * which Guzzle follows into a 200 of HTML — a "successful" response carrying no data at all.
     */
    public function test_every_call_declares_itself_as_ajax(): void
    {
        $this->baseFakes(['*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => []])]);

        $this->adapter()->listLocations();

        foreach (Http::recorded() as [$request]) {
            $this->assertSame(
                'XMLHttpRequest',
                $request->header('X-Requested-With')[0] ?? null,
                "missing AJAX header on {$request->url()}",
            );
        }
    }

    /** Wrong credentials come back as HTTP 200 + success:false, so the status alone proves nothing. */
    public function test_a_rejected_login_is_reported_as_unreachable_not_as_healthy(): void
    {
        Http::fake([
            '*/login' => Http::response(['success' => false, 'msg' => 'wrong username or password']),
            '*' => Http::response(['success' => true, 'obj' => []]),
        ]);

        $health = $this->adapter()->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('wrong username or password', (string) $health->error);
    }

    /**
     * A cookie can die before our own cache entry does (the panel's sessionMaxAge is its own
     * setting, and a restart invalidates it too). Without the retry the first call after that
     * fails — and so does every call for the rest of our TTL, because the dead cookie stays cached.
     */
    public function test_an_expired_session_is_re_authenticated_once_and_the_call_retried(): void
    {
        Http::fake([
            '*/login' => Http::sequence()
                ->push(['success' => true], 200, ['Set-Cookie' => 'x-ui=STALE; Path=/'])
                ->push(['success' => true], 200, ['Set-Cookie' => 'x-ui=FRESH; Path=/']),
            '*/xui/API/inbounds/' => Http::sequence()
                ->push(['success' => false, 'msg' => 'login again'], 401)
                ->push(['success' => true, 'obj' => [$this->inbound()]]),
        ]);

        $locations = $this->adapter()->listLocations();

        $this->assertCount(1, $locations);
        $this->assertSame('de-1', $locations[0]->name);

        $logins = collect(Http::recorded())->filter(fn ($c) => str_contains($c[0]->url(), '/login'));
        $this->assertCount(2, $logins, 'a 401 must trigger exactly one re-authentication');

        // The retry has to use the NEW cookie — replaying the stale one just fails again.
        $retry = collect(Http::recorded())->last();
        $this->assertSame('x-ui=FRESH', $retry[0]->header('Cookie')[0] ?? null);
    }

    /** The cookie is cached, so a second adapter for the same panel does not log in again. */
    public function test_the_session_is_cached_across_adapter_instances(): void
    {
        $this->baseFakes(['*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => []])]);
        $panel = $this->panel();

        (new AlirezaAdapter($panel))->listLocations();
        (new AlirezaAdapter($panel))->listLocations();

        $this->assertCount(
            1,
            collect(Http::recorded())->filter(fn ($c) => str_contains($c[0]->url(), '/login')),
        );

        Cache::forget("panel:{$panel->id}:alireza-session");
    }

    // ── provisioning ─────────────────────────────────────────────────────

    public function test_creating_an_account_posts_one_client_to_the_plans_inbound(): void
    {
        $this->baseFakes([
            // The idempotency probe: no such client yet.
            '*/getClientTraffics/*' => Http::sequence()
                ->push(['success' => true, 'obj' => null])
                ->pushResponse(Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]), 5),
            '*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => [$this->inbound()]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
            '*/addClient' => Http::response(['success' => true, 'msg' => 'Client(s) added']),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1',
            protocols: ['vless'],
            dataLimitGb: 10,
            expiresAt: now()->addDays(30),
            locationRef: '7',
            ipLimit: 2,
        ));

        $add = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/addClient'));
        $this->assertNotNull($add);

        $body = $add[0]->data();
        $this->assertSame(7, $body['id'], 'the client must be added to the plan’s inbound');

        // `settings` is a JSON *string* — the panel binds it into a string field and re-parses it.
        $this->assertIsString($body['settings']);
        $client = json_decode($body['settings'], true)['clients'][0];

        $this->assertSame('cust-1', $client['email']);
        $this->assertSame(10 * 1073741824, $client['totalGB']);
        $this->assertSame(2, $client['limitIp']);
        // VLESS + Reality needs the Vision flow or the delivered config is degraded.
        $this->assertSame('xtls-rprx-vision', $client['flow']);
        // The panel generates no subId, and without one there is no subscription link at all.
        $this->assertNotEmpty($client['subId']);
        $this->assertNotEmpty($client['id']);
    }

    /**
     * «شروع پس از اولین استفاده» is a NEGATIVE expiryTime whose magnitude is the duration —
     * there is no status field for it. Send a positive timestamp and the customer's clock starts
     * immediately; read the sign wrong and a held account looks like it expired in 1970.
     */
    public function test_a_delayed_start_account_is_created_with_a_negative_expiry(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/*' => Http::sequence()
                ->push(['success' => true, 'obj' => null])
                ->pushResponse(Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]), 5),
            '*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => [$this->inbound()]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
            '*/addClient' => Http::response(['success' => true]),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1',
            protocols: ['vless'],
            dataLimitGb: 5,
            expiresAt: now()->addDays(30),
            locationRef: '7',
            holdDays: 30,
        ));

        $add = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/addClient'));
        $client = json_decode($add[0]->data()['settings'], true)['clients'][0];

        $this->assertSame(-30 * 86400 * 1000, $client['expiryTime']);
    }

    public function test_a_held_account_is_read_back_as_not_started_with_no_expiry_date(): void
    {
        $held = -14 * 86400 * 1000;
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => [
                'inboundId' => 7, 'email' => 'cust-1', 'up' => 0, 'down' => 0,
                'total' => 0, 'expiryTime' => $held, 'enable' => true,
            ]]),
            '*/xui/API/inbounds/get/7' => Http::response([
                'success' => true, 'obj' => $this->inbound(['expiryTime' => $held]),
            ]),
        ]);

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertTrue($result->notStarted);
        $this->assertSame(14, $result->holdDays);
        $this->assertNull($result->expiresAt, 'a held account has no expiry date until it starts');
    }

    /** An order must not fail because an admin left the plan's inbound blank. */
    public function test_a_missing_inbound_on_the_plan_falls_back_to_the_first_enabled_one(): void
    {
        $disabled = array_merge($this->inbound(), ['id' => 3, 'remark' => 'off', 'enable' => false]);
        $enabled = $this->inbound();

        $this->baseFakes([
            '*/getClientTraffics/*' => Http::sequence()
                ->push(['success' => true, 'obj' => null])
                ->pushResponse(Http::response(['success' => true, 'obj' => $enabled['clientStats'][0]]), 5),
            '*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => [$disabled, $enabled]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $enabled]),
            '*/addClient' => Http::response(['success' => true]),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: ['vless'], dataLimitGb: 1,
            expiresAt: now()->addDay(), locationRef: null,
        ));

        $add = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/addClient'));
        $this->assertSame(7, $add[0]->data()['id']);
    }

    // ── mutations ────────────────────────────────────────────────────────

    /**
     * The update REPLACES the client, and the panel matches it by the credential in the URL.
     * Dropping `id`/`subId` from the body is how a renewal silently breaks the config and the
     * subscription link a customer already installed.
     */
    public function test_extending_preserves_the_credential_and_the_sub_id(): void
    {
        $newExpiry = now()->addDays(60);
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
            '*/updateClient/*' => Http::response(['success' => true, 'msg' => 'Client updated']),
        ]);

        $this->adapter()->extend('cust-1', $newExpiry);

        $update = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/updateClient/'));
        $this->assertNotNull($update);

        // Addressed by the VLESS uuid, NOT by the email.
        $this->assertStringEndsWith('/updateClient/UUID-OLD', $update[0]->url());

        $client = json_decode($update[0]->data()['settings'], true)['clients'][0];
        $this->assertSame('UUID-OLD', $client['id']);
        $this->assertSame('SUBOLD', $client['subId']);
        $this->assertSame($newExpiry->getTimestamp() * 1000, $client['expiryTime']);
    }

    /** A top-up must never turn an unlimited service into a capped one. */
    public function test_adding_traffic_leaves_an_unlimited_account_unlimited(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => array_merge(
                $this->inbound()['clientStats'][0], ['total' => 0],
            )]),
            '*/xui/API/inbounds/get/7' => Http::response([
                'success' => true, 'obj' => $this->inbound(['totalGB' => 0]),
            ]),
            '*/updateClient/*' => Http::response(['success' => true]),
        ]);

        $result = $this->adapter()->addTraffic('cust-1', 50);

        $this->assertNull($result->dataLimitGb);
        $this->assertCount(
            0,
            collect(Http::recorded())->filter(fn ($c) => str_contains($c[0]->url(), '/updateClient/')),
            'an unlimited account must not be written at all',
        );
    }

    /**
     * Revoking rotates the credential AND the subId, and the OLD credential stays in the URL —
     * the panel matches on it, so putting the new one there would simply not find the client.
     */
    public function test_revoking_rotates_the_credential_but_still_addresses_the_old_one(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
            '*/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->revokeSubscription('cust-1');

        $update = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/updateClient/'));
        $this->assertStringEndsWith('/updateClient/UUID-OLD', $update[0]->url());

        $client = json_decode($update[0]->data()['settings'], true)['clients'][0];
        $this->assertNotSame('UUID-OLD', $client['id'], 'the leaked config must stop working');
        $this->assertNotSame('SUBOLD', $client['subId'], 'the leaked sub link must stop working');
    }

    /**
     * Trojan clients are addressed by their PASSWORD, not by a uuid. Sending the uuid finds no
     * client, so the delete "succeeds" against nothing and the account keeps working after the
     * customer's service was cancelled.
     */
    public function test_a_trojan_client_is_deleted_by_its_password(): void
    {
        $trojan = $this->inbound(['password' => 'TROJANPASS', 'id' => null], 'trojan');

        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $trojan['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $trojan]),
            '*/delClient/*' => Http::response(['success' => true, 'msg' => 'Client deleted']),
        ]);

        $this->adapter()->deleteAccount('cust-1');

        $del = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/delClient/'));
        $this->assertStringEndsWith('/xui/API/inbounds/7/delClient/TROJANPASS', $del[0]->url());
    }

    /** Shadowsocks is the exception: its client id IS the email. */
    public function test_a_shadowsocks_client_is_deleted_by_its_email(): void
    {
        $ss = $this->inbound(['password' => 'KEY', 'id' => null], 'shadowsocks');

        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $ss['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $ss]),
            '*/delClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->deleteAccount('cust-1');

        $del = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/delClient/'));
        $this->assertStringEndsWith('/xui/API/inbounds/7/delClient/cust-1', $del[0]->url());
    }

    /** Resetting traffic is inbound-scoped, so the owning inbound has to be resolved first. */
    public function test_resetting_traffic_targets_the_owning_inbound(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
            '*/resetClientTraffic/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->resetTraffic('cust-1');

        $reset = collect(Http::recorded())->first(fn ($c) => str_contains($c[0]->url(), '/resetClientTraffic/'));
        $this->assertStringEndsWith('/xui/API/inbounds/7/resetClientTraffic/cust-1', $reset[0]->url());
    }

    // ── reads ────────────────────────────────────────────────────────────

    /**
     * The reconciliation path: one request for the whole page. Per-account reads cost TWO requests
     * each here, so a 500-account page would be a thousand sequential round-trips.
     */
    public function test_a_page_of_accounts_is_read_in_one_request(): void
    {
        $clients = [];
        $stats = [];
        foreach (['a', 'b', 'c'] as $i => $email) {
            $clients[] = ['id' => "uuid-{$i}", 'email' => $email, 'subId' => "sub{$i}", 'totalGB' => 10 * 1073741824, 'enable' => true];
            $stats[] = [
                'email' => $email, 'inboundId' => 7, 'up' => 1_000_000, 'down' => 2_000_000,
                'total' => 10 * 1073741824, 'expiryTime' => now()->addDays(15)->getTimestamp() * 1000, 'enable' => true,
            ];
        }

        $this->baseFakes([
            '*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => [[
                'id' => 7, 'remark' => 'de-1', 'protocol' => 'vless', 'enable' => true,
                'settings' => json_encode(['clients' => $clients]),
                'clientStats' => $stats,
            ]]]),
        ]);

        $results = $this->adapter()->getAccounts(['a', 'b', 'c']);

        $this->assertCount(3, $results);
        // Usage is split across two counters and the cap applies to their sum.
        $this->assertSame(3_000_000, $results['a']->usedTrafficBytes);
        $this->assertSame(10.0, $results['b']->dataLimitGb);
        $this->assertTrue($results['c']->expiresAt->isFuture());

        $urls = collect(Http::recorded())->map(fn ($c) => $c[0]->url());
        $this->assertSame(0, $urls->filter(fn ($u) => str_contains($u, '/getClientTraffics/'))->count());
        $this->assertSame(1, $urls->filter(fn ($u) => str_ends_with($u, '/xui/API/inbounds/'))->count());
    }

    /**
     * The subscription link is assembled from the panel's own sub settings plus the client's
     * subId — this fork has no endpoint that returns it, and no per-client links endpoint either.
     */
    public function test_the_subscription_link_is_built_from_the_panels_own_settings(): void
    {
        $this->baseFakes(
            [
                '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]),
                '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
                // The panel's sub service, fetched to recover the per-config URIs.
                'http://xui.test:2096/sub/SUBOLD' => Http::response(base64_encode(
                    "vless://uuid@1.2.3.4:443?security=reality#de-1\nvmess://abc\n"
                )),
            ],
            settings: ['subEnable' => true, 'subPort' => 2096, 'subPath' => '/sub/', 'subDomain' => '', 'subURI' => ''],
        );

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertSame('http://xui.test:2096/sub/SUBOLD', $result->subscriptionUrl);
        // Configs come from the panel's own subscription output (base64 by default) because there
        // is nowhere else the PANEL renders them — its dashboard builds them in the browser.
        $this->assertSame([
            'vless://uuid@1.2.3.4:443?security=reality#de-1',
            'vmess://abc',
        ], $result->configs);
    }

    /** With the sub service off there is no link and no configs — and that must not be an error. */
    public function test_a_panel_with_the_sub_service_off_yields_no_link_rather_than_failing(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/cust-1' => Http::response(['success' => true, 'obj' => $this->inbound()['clientStats'][0]]),
            '*/xui/API/inbounds/get/7' => Http::response(['success' => true, 'obj' => $this->inbound()]),
        ]);

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertNull($result->subscriptionUrl);
        $this->assertSame([], $result->configs);
        $this->assertSame(3_000_000, $result->usedTrafficBytes);
        $this->assertSame(10.0, $result->dataLimitGb);
    }

    /** obj:null is this fork's "no such client" — success:true, so it must be read as absent. */
    public function test_an_unknown_client_is_reported_as_missing_not_as_an_empty_account(): void
    {
        $this->baseFakes([
            '*/getClientTraffics/*' => Http::response(['success' => true, 'obj' => null]),
        ]);

        $this->expectExceptionMessageMatches('/not found/');
        $this->adapter()->getAccount('nobody');
    }

    public function test_online_clients_are_read_from_the_onlines_endpoint(): void
    {
        $this->baseFakes([
            '*/xui/API/inbounds/onlines' => Http::response(['success' => true, 'obj' => ['cust-1', 'cust-2']]),
        ]);

        $this->assertSame(['cust-1', 'cust-2'], $this->adapter()->listOnline());
    }

    /** No clientIps endpoint exists here, so the honest answer is "cannot say", not zero. */
    public function test_the_panel_cannot_report_connected_ip_counts(): void
    {
        $this->assertNull($this->adapter()->getOnlineIpCount('cust-1'));
    }

    public function test_delayed_start_is_supported(): void
    {
        $this->assertTrue($this->adapter()->supportsDelayedStart());
    }

    public function test_an_inbound_whose_clients_cannot_be_written_is_not_offered(): void
    {
        $this->baseFakes(['*/xui/API/inbounds/' => Http::response(['success' => true, 'obj' => [
            $this->inbound(), ['protocol' => 'wireguard', 'id' => 91] + $this->inbound(), ['protocol' => 'masque', 'id' => 92] + $this->inbound(),
        ]])]);

        $this->assertCount(1, $this->adapter()->listLocations());
    }
}
