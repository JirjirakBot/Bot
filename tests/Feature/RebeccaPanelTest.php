<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Panels\Rebecca\RebeccaAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Rebecca — the Marzban rewrite whose URLs survived and whose model did not.
 *
 * Everything asserted here is a place where treating this panel as a Marzban clone produces a
 * plausible, wrong result, so each test names the specific mistake it rules out. The response shapes
 * are the panel's own, taken from its OpenAPI document and its Go DTOs rather than invented.
 */
class RebeccaPanelTest extends TestCase
{
    use RefreshDatabase;

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'rebecca', 'name' => 'P',
            'base_url' => 'http://panel.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(array $attrs = []): RebeccaAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel($attrs));

        $this->assertInstanceOf(RebeccaAdapter::class, $adapter, 'the factory does not build this panel type');

        return $adapter;
    }

    /** The panel's own user payload, with the fields this adapter reads. */
    private function user(array $overrides = []): array
    {
        return array_merge([
            'username' => 'ali_6788755',
            'status' => 'active',
            'used_traffic' => 3 * 1073741824,
            'data_limit' => 50 * 1073741824,
            'expire' => now()->addDays(20)->getTimestamp(),
            'service_id' => 4,
            'ip_limit' => 2,
            'links' => ['vless://one', 'vmess://two'],
            'subscription_url' => '/sub/abcdef',
            'online_at' => null,
        ], $overrides);
    }

    // ── locations are services, under an envelope ───────────────────────

    public function test_services_are_the_sellable_locations(): void
    {
        Http::fake(['*/api/v2/services*' => Http::response([
            'services' => [
                ['id' => 4, 'name' => 'Germany', 'has_hosts' => true, 'broken' => false],
                ['id' => 7, 'name' => 'France', 'has_hosts' => true, 'broken' => false],
            ],
            'total' => 2,
        ])]);

        $locations = $this->adapter()->listLocations();

        $this->assertCount(2, $locations);
        $this->assertSame('4', $locations[0]->ref, 'the ref must be the service id — it is what create() sends');
        $this->assertSame('Germany', $locations[0]->name);
        $this->assertSame('mixed', $locations[0]->protocol);
    }

    public function test_a_service_that_cannot_serve_a_config_is_not_offered_for_sale(): void
    {
        // A seller who put a plan on either of these would take money for a subscription that
        // resolves to nothing — the same rule Marzneshin's «service with no inbounds» follows.
        Http::fake(['*/api/v2/services*' => Http::response([
            'services' => [
                ['id' => 1, 'name' => 'no-hosts', 'has_hosts' => false, 'broken' => false],
                ['id' => 2, 'name' => 'broken', 'has_hosts' => true, 'broken' => true],
                ['id' => 3, 'name' => 'good', 'has_hosts' => true, 'broken' => false],
            ],
        ])]);

        $locations = $this->adapter()->listLocations();

        $this->assertCount(1, $locations);
        $this->assertSame('3', $locations[0]->ref);
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_create_sends_a_service_id_and_never_inbounds_or_proxies(): void
    {
        // The panel REJECTS a proxies/inbounds payload outright («Manual `inbounds` and `proxies`
        // payloads are rejected»), so a Marzban-shaped body fails a paid order at the last step.
        Http::fake([
            // Absent on the first read, present on the read-back — the real sequence a create sees.
            '*/api/user/ali_6788755' => Http::sequence()
                ->push(['detail' => 'not found'], 404)
                ->push($this->user()),
            '*/api/user' => Http::response($this->user(), 201),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 50,
            expiresAt: now()->addDays(30),
            locationRef: '4',
            ipLimit: 3,
            note: '115027650 | ali | buy',
        ));

        $body = $this->createBody();

        $this->assertSame(4, $body['service_id']);
        $this->assertArrayNotHasKey('proxies', $body);
        $this->assertArrayNotHasKey('inbounds', $body);
        $this->assertSame(50 * 1073741824, $body['data_limit'], 'the cap goes over the wire in BYTES');
        $this->assertSame('active', $body['status']);
        $this->assertSame(3, $body['ip_limit'], 'this panel enforces a device cap, so the plan sets one');
        $this->assertSame('115027650 | ali | buy', $body['note']);
    }

    public function test_a_held_account_is_created_on_hold_with_no_expiry(): void
    {
        $held = $this->user(['status' => 'on_hold', 'expire' => null, 'on_hold_expire_duration' => 30 * 86400]);
        Http::fake([
            '*/api/user/ali_6788755' => Http::sequence()
                ->push(['detail' => 'not found'], 404)
                ->push($held),
            '*/api/user' => Http::response($held, 201),
        ]);

        $result = $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 50,
            expiresAt: now()->addDays(30),
            locationRef: '4',
            holdDays: 30,
        ));

        $body = $this->createBody();

        $this->assertSame('on_hold', $body['status']);
        $this->assertSame(30 * 86400, $body['on_hold_expire_duration']);
        $this->assertArrayNotHasKey('expire', $body, 'an expiry alongside on_hold is the one combination the panel refuses');
        $this->assertNotEmpty($body['on_hold_timeout'], 'without a deadline a customer who never connects holds the slot forever');

        $this->assertTrue($result->notStarted);
        $this->assertNull($result->expiresAt, 'a held account has no expiry until the panel computes one');
        $this->assertSame(30, $result->holdDays);
    }

    public function test_a_create_with_no_service_fails_instead_of_making_a_dangling_account(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'not found'], 404)]);

        $this->expectException(RuntimeException::class);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 10,
            expiresAt: now()->addDays(30),
            locationRef: null,
        ));
    }

    public function test_create_is_idempotent_so_a_retry_does_not_duplicate_a_paid_account(): void
    {
        Http::fake(['*' => Http::response($this->user())]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 50,
            expiresAt: now()->addDays(30),
            locationRef: '4',
            // What a retry looks like: the caller recognises the account already on the panel as its
            // own. Reuse is conditional on that now — an account nobody can claim belongs to
            // somebody, and handing it over sold a buyer their own previous service. See
            // RegeneratedNameTest and AbstractPanelAdapter::adoptable().
            claim: fn () => true,
        ));

        foreach (Http::recorded() as [$request]) {
            $this->assertNotSame(
                'POST',
                strtoupper($request->method()),
                'an existing user must be reused, not POSTed again',
            );
        }
    }

    // ── reading one back ────────────────────────────────────────────────

    public function test_a_user_maps_onto_the_normalised_account(): void
    {
        Http::fake(['*/api/user/*' => Http::response($this->user())]);

        $result = $this->adapter()->getAccount('ali_6788755');

        $this->assertSame('ali_6788755', $result->externalId);
        $this->assertSame(3 * 1073741824, $result->usedTrafficBytes);
        $this->assertSame(50.0, $result->dataLimitGb);
        $this->assertSame(['vless://one', 'vmess://two'], $result->configs);
        $this->assertSame('http://panel.test/sub/abcdef', $result->subscriptionUrl, 'a relative sub path is made absolute');
        $this->assertFalse($result->notStarted);
        $this->assertNotNull($result->expiresAt);
    }

    public function test_an_unlimited_account_reads_back_as_unlimited(): void
    {
        Http::fake(['*/api/user/*' => Http::response($this->user(['data_limit' => 0]))]);

        $this->assertNull($this->adapter()->getAccount('ali_6788755')->dataLimitGb);
    }

    public function test_a_read_with_no_user_in_it_is_a_failure_not_an_empty_account(): void
    {
        // Storing «» as the panel's name for a customer's service would point every later call at a
        // user that does not exist — and the failure would look like the panel losing the account.
        Http::fake(['*/api/user/*' => Http::response(['detail' => 'ok but empty'])]);

        $this->expectException(RuntimeException::class);

        $this->adapter()->getAccount('ali_6788755');
    }

    // ── the reconciliation read ─────────────────────────────────────────

    public function test_a_page_of_accounts_is_read_with_one_request(): void
    {
        Http::fake(['*/api/users*' => Http::response([
            'users' => [
                $this->user(['username' => 'a']),
                $this->user(['username' => 'b']),
                $this->user(['username' => 'c']),
            ],
            'total' => 3,
        ])]);

        $results = $this->adapter()->getAccounts(['a', 'c']);

        $this->assertSame(['a', 'c'], array_keys($results), 'keyed by external id, and only what was asked for');
        $this->assertSame(3 * 1073741824, $results['a']->usedTrafficBytes);
        Http::assertSentCount(1);
    }

    public function test_the_bulk_read_does_not_ask_the_panel_to_build_every_config(): void
    {
        // Generating each user's config URIs is the expensive half of the response, and this read
        // exists for usage/status/expiry. SyncPanelAccountsJob keeps the stored configs when a result
        // carries none, so asking would be paying for something thrown away.
        Http::fake(['*/api/users*' => Http::response(['users' => [$this->user(['username' => 'a'])], 'total' => 1])]);

        $this->adapter()->getAccounts(['a']);

        Http::assertSent(function ($request) {
            $this->assertStringNotContainsString('links=true', $request->url());

            return true;
        });
    }

    // ── edits are partial, not read-modify-write ────────────────────────

    public function test_extend_writes_the_date_and_leaves_the_status_to_the_panel(): void
    {
        Http::fake(['*' => Http::response($this->user())]);
        $expiry = now()->addDays(60);

        $this->adapter()->extend('ali_6788755', $expiry);

        $body = $this->body('PUT');
        $this->assertSame($expiry->getTimestamp(), $body['expire']);
        // The panel wakes an expired user from the date; «active» here also switched a paused one on.
        // A held user is FirstUseHoldTest's.
        $this->assertArrayNotHasKey('status', $body);
    }

    public function test_a_device_cap_is_really_pushed_to_the_panel(): void
    {
        // The whole reason Panel::supportsIpLimit() names this panel: «خرید کاربر اضافه» charges for
        // raising a number, and here the number is real.
        Http::fake(['*' => Http::response($this->user())]);

        $this->adapter()->setIpLimit('ali_6788755', 5);

        $this->assertSame(5, $this->body('PUT')['ip_limit']);
        $this->assertTrue($this->panel()->supportsIpLimit(), 'the capability map must agree with the adapter');
    }

    public function test_an_unlimited_account_is_not_given_a_cap_by_a_traffic_top_up(): void
    {
        // Setting one would REDUCE what the customer has.
        Http::fake(['*' => Http::response($this->user(['data_limit' => 0]))]);

        $this->adapter()->addTraffic('ali_6788755', 10);

        foreach (Http::recorded() as [$request]) {
            $this->assertNotSame('PUT', strtoupper($request->method()));
        }
    }

    public function test_deleting_an_account_the_panel_has_already_lost_is_success(): void
    {
        // Otherwise the purge cron keeps our row while the panel serves nothing.
        Http::fake(['*' => Http::response(['detail' => 'not found'], 404)]);

        $this->adapter()->deleteAccount('gone');

        $this->assertTrue(true);
    }

    public function test_only_recent_connections_count_as_online(): void
    {
        Http::fake(['*/api/users*' => Http::response([
            'users' => [
                // Rebecca's wire format: a naive UTC datetime with no zone. The old fixture used
                // toIso8601String() («+03:30»), which the panel never sends, and hid that a
                // zone-less stamp was read as Tehran time — 3.5h in the past, so nobody was online.
                $this->user(['username' => 'fresh', 'online_at' => now('UTC')->subSeconds(30)->format('Y-m-d\\TH:i:s')]),
                $this->user(['username' => 'stale', 'online_at' => now('UTC')->subHours(3)->format('Y-m-d\\TH:i:s')]),
                $this->user(['username' => 'never', 'online_at' => null]),
            ],
            'total' => 3,
        ])]);

        $this->assertSame(['fresh'], $this->adapter()->listOnline());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The body of the create POST. */
    private function createBody(): array
    {
        return $this->body('POST');
    }

    /** The body of the first request with this method. */
    private function body(string $method): array
    {
        foreach (Http::recorded() as [$request]) {
            if (strtoupper($request->method()) === strtoupper($method)) {
                return $request->data();
            }
        }

        $this->fail("no {$method} request was sent");
    }
}
