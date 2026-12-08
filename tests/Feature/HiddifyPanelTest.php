<?php

namespace Tests\Feature;

use App\Bot\Screens\PanelScreen;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Hiddify\HiddifyAdapter;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Hiddify — days instead of dates, gigabytes instead of bytes, a uuid instead of a name.
 *
 * Every test here pins one of the four ways this panel disagrees with the Marzban-lineage ones, in
 * the terms of what breaks if it is got wrong: an orphaned paid account, a customer billed for days
 * they have not used, a service that reads as expired the moment it is sold, or a subscription link
 * that points at nothing. Response shapes come from the panel's own `UserSchema` and `User` model.
 */
class HiddifyPanelTest extends TestCase
{
    use RefreshDatabase;

    private const PROXY = 'aBcD1234';

    private const KEY = '8e5f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b';

    private function panel(array $attrs = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'hiddify', 'name' => 'Hiddify-DE',
            'base_url' => 'http://panel.test', 'token' => self::KEY,
            'meta' => ['proxy_path' => self::PROXY],
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function adapter(array $attrs = []): HiddifyAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel($attrs));

        $this->assertInstanceOf(HiddifyAdapter::class, $adapter, 'the factory does not build this panel type');

        return $adapter;
    }

    /** The panel's own user payload. `start_date` null is «has never connected». */
    private function user(array $overrides = []): array
    {
        return array_merge([
            'uuid' => 'aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee',
            'name' => 'ali_6788755',
            'usage_limit_GB' => 50.0,
            'current_usage_GB' => 3.5,
            'package_days' => 30,
            'start_date' => now()->subDays(10)->toDateString(),
            'mode' => 'no_reset',
            'enable' => true,
            'is_active' => true,
            'last_online' => null,
            'comment' => '115027650 | ali | buy',
        ], $overrides);
    }

    /** The panel's own config dump — where the client path comes from. */
    private function allConfigs(): array
    {
        return [
            'domains' => [['domain' => 'panel.test', 'mode' => 'direct']],
            'chconfigs' => [[
                'proxy_path' => 'generalPATH',
                'proxy_path_admin' => self::PROXY,
                'proxy_path_client' => 'clientPATH',
            ]],
        ];
    }

    private function url(string $path): string
    {
        return '*/'.self::PROXY.'/api/v2/admin'.$path;
    }

    // ── the panel is the location ───────────────────────────────────────

    public function test_the_panel_itself_is_the_only_sellable_location(): void
    {
        // A user here is not attached to anything — the subscription spans every domain the panel
        // has. Offering its domains as locations would sell a choice that changes nothing.
        Http::fake([$this->url('/all-configs/') => Http::response($this->allConfigs())]);

        $locations = $this->adapter()->listLocations();

        $this->assertCount(1, $locations);
        $this->assertSame('all', $locations[0]->ref);
        $this->assertSame('Hiddify-DE', $locations[0]->name);
    }

    /**
     * The client path is a different secret from the admin one, and discovery is where it is learnt.
     *
     * Verified against a live panel: an admin call on the client path is refused (400), and the
     * seller's pasted admin link names only the admin path — so nothing else could supply it.
     */
    public function test_discovery_learns_and_stores_the_client_proxy_path(): void
    {
        Http::fake([$this->url('/all-configs/') => Http::response($this->allConfigs())]);

        $panel = $this->panel(['meta' => ['proxy_path' => self::PROXY]]);
        app(PanelAdapterFactory::class)->make($panel)->listLocations();

        $this->assertSame('clientPATH', $panel->fresh()->meta['proxy_path_client']);
    }

    public function test_the_customers_link_carries_the_client_path_and_never_the_admin_one(): void
    {
        // Building it from the admin path would mostly work — the panel serves a subscription there
        // too — while handing every customer the secret that administers the panel.
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $adapter = app(PanelAdapterFactory::class)->make($this->panel([
            'meta' => ['proxy_path' => self::PROXY, 'proxy_path_client' => 'clientPATH'],
        ]));

        $url = (string) $adapter->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee')->subscriptionUrl;

        $this->assertStringContainsString('/clientPATH/', $url);
        $this->assertStringNotContainsString(self::PROXY, $url, 'the admin path must not be published');
    }

    public function test_discovery_fails_on_a_wrong_proxy_path_instead_of_installing_a_dead_panel(): void
    {
        // The whole admin blueprint is mounted under the proxy path, so a wrong one 404s everything.
        // A synthetic location returned without asking would have the panel look installed and sell
        // services that can never be built.
        Http::fake(['*' => Http::response(['message' => 'not found'], 404)]);

        $this->expectException(RuntimeException::class);

        $this->adapter()->listLocations();
    }

    public function test_a_panel_saved_without_its_proxy_path_says_so(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        $health = $this->adapter(['meta' => []])->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('proxy path', (string) $health->error);
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_the_account_uuid_is_derived_so_a_retry_cannot_orphan_a_paid_account(): void
    {
        // The panel would invent a uuid and put it only in the response, so a job that died after the
        // POST would have no way to find the account again — and would create a second one. Deriving
        // it is what makes the create idempotent.
        $adapter = $this->adapter();
        $derive = new ReflectionMethod(HiddifyAdapter::class, 'uuidFor');

        $first = $derive->invoke($adapter, 'ali_6788755');
        $second = $derive->invoke($adapter, 'ali_6788755');

        $this->assertSame($first, $second, 'the same label must always derive the same uuid');
        // VERSION 4 specifically. The panel validates with `UUID(v, version=4)` and compares the
        // string back, so a v5-shaped uuid is silently replaced by a random one — the create then
        // succeeds and the read-back 404s. Found on a live panel, pinned here.
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $first,
            'the panel only accepts a version-4 uuid',
        );
        $this->assertNotSame($first, $derive->invoke($adapter, 'reza_9911223'));
    }

    public function test_a_normal_sale_starts_the_clock_today_and_sends_days_not_a_date(): void
    {
        $this->fakeCreate();

        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 50,
            expiresAt: now()->addDays(30),
            locationRef: 'all',
            note: '115027650 | ali | buy',
        ));

        $body = $this->body('POST');

        $this->assertSame(30, $body['package_days'], 'there is no expiry field on this panel at all');
        $this->assertSame(now()->toDateString(), $body['start_date'], 'without a start date the clock never begins');
        $this->assertSame(50.0, $body['usage_limit_GB'], 'traffic is float GIGABYTES here, not bytes');
        $this->assertTrue($body['enable']);
        $this->assertSame('115027650 | ali | buy', $body['comment']);
        $this->assertNotEmpty($body['uuid']);
    }

    public function test_a_held_sale_leaves_the_start_date_null_which_is_this_panels_default(): void
    {
        $this->fakeCreate(['start_date' => null, 'package_days' => 30]);

        $result = $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 50,
            expiresAt: now()->addDays(30),
            locationRef: 'all',
            holdDays: 30,
        ));

        $body = $this->body('POST');

        $this->assertNull($body['start_date']);
        $this->assertSame(30, $body['package_days']);
        $this->assertTrue($result->notStarted, 'no start date means the customer has not connected yet');
        $this->assertNull($result->expiresAt, 'and so there is no expiry to store');
        $this->assertSame(30, $result->holdDays);
    }

    public function test_an_hourly_plan_becomes_a_whole_day_rather_than_nothing(): void
    {
        // package_days is a whole number counted from a DATE, so a 5-hour trial cannot be expressed.
        // Rounding to zero would sell a service that is over before it starts.
        $this->fakeCreate();

        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: 0.5,
            expiresAt: now()->addHours(5),
            locationRef: 'all',
        ));

        $this->assertSame(1, $this->body('POST')['package_days']);
    }

    public function test_an_unlimited_plan_is_not_sold_as_zero_gigabytes(): void
    {
        // 0 here is «cannot pass a byte», not «unlimited» — the trap that every other adapter's
        // `data_limit => 0` convention walks straight into.
        $this->fakeCreate(['usage_limit_GB' => 1000000]);

        $result = $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_6788755',
            protocols: ['vless'],
            dataLimitGb: null,
            expiresAt: now()->addDays(30),
            locationRef: 'all',
        ));

        $this->assertGreaterThan(1000, $this->body('POST')['usage_limit_GB']);
        $this->assertNull($result->dataLimitGb, 'and it reads back as unlimited rather than as a huge cap');
    }

    // ── reading one back ────────────────────────────────────────────────

    public function test_expiry_is_computed_from_the_start_date_plus_the_package(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $result = $this->adapter()->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee');

        $this->assertNotNull($result->expiresAt);
        // Started 10 days ago on a 30-day package: 20 days left, and the last usable day is the 20th.
        $this->assertSame(
            now()->addDays(20)->toDateString(),
            $result->expiresAt->format('Y-m-d'),
        );
        $this->assertFalse($result->notStarted);
        $this->assertSame('active', $result->status);
        $this->assertSame(50.0, $result->dataLimitGb);
        $this->assertSame((int) round(3.5 * 1073741824), $result->usedTrafficBytes, 'GB on the wire, bytes in the app');
    }

    public function test_the_subscription_link_is_the_client_path_and_the_uuid(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $adapter = app(PanelAdapterFactory::class)->make($this->panel([
            'meta' => ['proxy_path' => self::PROXY, 'proxy_path_client' => 'clientPATH'],
        ]));

        $this->assertSame(
            'http://panel.test/clientPATH/aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee/',
            $adapter->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee')->subscriptionUrl,
        );
    }

    /**
     * THE ADMIN PATH IS NEVER PUBLISHED TO A CUSTOMER.
     *
     * `proxy_path` is the secret path the panel is administered through, and the subscription link
     * goes to the buyer and stays in their client for the life of the service. The two used to meet:
     * when the client path was unknown and discovery failed — one unreachable moment on a panel
     * being added, or an expired cache during an outage — the link was built on the admin path
     * instead, «mostly worked» because the panel serves a subscription there too, and handed out the
     * shop's own administration path permanently. Failing the read is the only acceptable outcome.
     */
    public function test_an_undiscoverable_client_path_fails_rather_than_leaking_the_admin_one(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            $this->url('/all-configs/') => Http::response('down', 500),
            '*' => Http::response([]),
        ]);

        $this->expectExceptionMessageMatches('/client proxy path/');

        $this->adapter()->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee');
    }

    /** Learnt once, kept: discovery writes the client path onto the panel so an outage cannot lose it. */
    public function test_a_discovered_client_path_is_stored_on_the_panel(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            $this->url('/all-configs/') => Http::response(['chconfigs' => [['proxy_path_client' => 'clientPATH']]]),
            '*' => Http::response([]),
        ]);

        $panel = $this->panel();
        $adapter = app(PanelAdapterFactory::class)->make($panel);

        $this->assertStringContainsString(
            '/clientPATH/',
            (string) $adapter->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee')->subscriptionUrl,
        );
        $this->assertSame('clientPATH', $panel->fresh()->meta['proxy_path_client']);
    }

    public function test_per_config_links_come_from_the_users_own_side_of_the_api(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*/clientPATH/*/api/v2/user/all-configs/' => Http::response([
                ['name' => 'DE', 'link' => 'vless://one', 'protocol' => 'vless'],
                ['name' => 'FR', 'link' => 'vmess://two', 'protocol' => 'vmess'],
                ['name' => 'broken', 'link' => 'not-a-uri', 'protocol' => 'vless'],
            ]),
        ]);

        $adapter = app(PanelAdapterFactory::class)->make($this->panel([
            'meta' => ['proxy_path' => self::PROXY, 'proxy_path_client' => 'clientPATH'],
        ]));

        $this->assertSame(
            ['vless://one', 'vmess://two'],
            $adapter->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee')->configs,
        );
    }

    public function test_a_config_list_that_fails_costs_the_configs_not_the_provision(): void
    {
        // Enrichment of a read that already succeeded: ConfigDelivery falls back to the subscription
        // link, so a slow or unhappy panel must not fail a paid order.
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*/api/v2/user/all-configs/' => Http::response('nope', 500),
        ]);

        // The client path is KNOWN here, because this test is about the config list failing and not
        // about path discovery. A panel with no stored client path and no way to ask for one now
        // fails the read outright rather than quietly building the link on the admin path — which is
        // its own test, below.
        $result = $this->adapter(['meta' => ['proxy_path' => self::PROXY, 'proxy_path_client' => 'clientPATH']])
            ->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee');

        $this->assertSame([], $result->configs);
        $this->assertNotNull($result->subscriptionUrl);
    }

    public function test_a_read_with_no_uuid_is_a_failure_not_an_empty_account(): void
    {
        // Here the uuid is also the link, so an empty one would hand the customer a URL to the
        // panel's own front page.
        Http::fake(['*' => Http::response(['message' => 'ok but empty'])]);

        $this->expectException(RuntimeException::class);

        $this->adapter()->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee');
    }

    public function test_status_distinguishes_out_of_days_from_out_of_traffic(): void
    {
        $cases = [
            'limited' => ['current_usage_GB' => 50.0, 'usage_limit_GB' => 50.0],
            'expired' => ['start_date' => now()->subDays(40)->toDateString(), 'package_days' => 30],
            'disabled' => ['enable' => false],
            'on_hold' => ['start_date' => null],
        ];

        $payload = [];
        // One stub reading a mutable payload: Http::fake() APPENDS stubs rather than replacing them,
        // so re-faking inside the loop would leave the first case answering every later one.
        // A full closure, not an arrow function: `fn ()` captures by VALUE, so the payload would
        // stay the empty array it was declared as.
        Http::fake(function () use (&$payload) {
            return Http::response($payload);
        });

        foreach ($cases as $expected => $overrides) {
            $payload = $this->user($overrides);

            $this->assertSame(
                $expected,
                $this->adapter()->getAccount('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee')->status,
                "a user that is {$expected}",
            );
        }
    }

    // ── edits ───────────────────────────────────────────────────────────

    public function test_extending_counts_days_from_the_start_date_not_from_today(): void
    {
        // package_days is relative to start_date. Counting from today would silently hand back the
        // days the customer has already used.
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),   // started 10 days ago, 30-day package
            '*' => Http::response([]),
        ]);

        $this->adapter()->extend('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee', now()->addDays(50));

        // 10 days elapsed + 50 more = a 60-day package, not a 50-day one.
        $this->assertSame(60, $this->body('PATCH')['package_days']);
    }

    public function test_extending_an_unstarted_account_leaves_its_clock_unstarted(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user(['start_date' => null])),
            '*' => Http::response([]),
        ]);

        $this->adapter()->extend('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee', now()->addDays(45));

        $body = $this->body('PATCH');
        $this->assertNull($body['start_date'], 'stamping a start here would spend days the customer has not used');
        $this->assertSame(45, $body['package_days']);
    }

    public function test_a_traffic_top_up_adds_gigabytes_to_the_gigabyte_field(): void
    {
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $this->adapter()->addTraffic('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee', 10);

        $this->assertSame(60.0, $this->body('PATCH')['usage_limit_GB']);
    }

    public function test_a_reset_writes_the_usage_back_to_zero_and_stamps_it(): void
    {
        // There is no reset endpoint; the dashboard's own reset writes the same two fields, and
        // writing one without the other leaves the panel claiming a reset that never happened.
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $this->adapter()->resetTraffic('aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee');

        $body = $this->body('PATCH');
        $this->assertSame(0, $body['current_usage_GB']);
        $this->assertNotEmpty($body['last_reset_time']);
    }

    public function test_rotating_the_link_renames_the_account_and_reports_the_new_id(): void
    {
        // The uuid IS the credential, so «تعویض لینک» is a rename. The three callers persist the
        // returned external id — without that, every later call would address a user that is gone.
        $old = 'aaaaaaaa-bbbb-5ccc-8ddd-eeeeeeeeeeee';
        Http::fake([
            $this->url('/user/*') => Http::response($this->user()),
            '*' => Http::response([]),
        ]);

        $result = $this->adapter()->revokeSubscription($old);

        $sent = $this->body('PATCH');
        $this->assertNotEmpty($sent['uuid']);
        $this->assertNotSame($old, $sent['uuid'], 'the old link has to stop working');
        $this->assertNotEmpty($result->externalId);
    }

    public function test_the_bulk_read_is_one_request_and_asks_for_no_config_lists(): void
    {
        // One call for the whole page is this panel's one advantage; a per-account config fetch
        // inside it would turn the cheapest reconciliation into the most expensive.
        Http::fake([$this->url('/user/') => Http::response([
            $this->user(['uuid' => 'u-1']),
            $this->user(['uuid' => 'u-2']),
            $this->user(['uuid' => 'u-3']),
        ])]);

        // Client path already discovered, as it is on any panel that was added through the wizard.
        $adapter = app(PanelAdapterFactory::class)->make($this->panel([
            'meta' => ['proxy_path' => self::PROXY, 'proxy_path_client' => 'clientPATH'],
        ]));

        $results = $adapter->getAccounts(['u-1', 'u-3']);

        $this->assertSame(['u-1', 'u-3'], array_keys($results));
        $this->assertSame([], $results['u-1']->configs);
        Http::assertSentCount(1);
    }

    public function test_only_recent_connections_count_as_online(): void
    {
        Http::fake([$this->url('/user/') => Http::response([
            $this->user(['uuid' => 'fresh', 'last_online' => now()->subSeconds(30)->toDateTimeString()]),
            $this->user(['uuid' => 'stale', 'last_online' => now()->subHours(4)->toDateTimeString()]),
            // What the panel writes for «never»: datetime.min.
            $this->user(['uuid' => 'never', 'last_online' => '0001-01-01 00:00:00']),
        ])]);

        $this->assertSame(['fresh'], $this->adapter()->listOnline());
    }

    public function test_deleting_an_account_the_panel_has_already_lost_is_success(): void
    {
        Http::fake(['*' => Http::response(['message' => 'user not found'], 404)]);

        $this->adapter()->deleteAccount('gone');

        $this->assertTrue(true);
    }

    // ── the admin link the seller pastes ────────────────────────────────

    public function test_the_admin_link_yields_the_three_things_the_api_needs(): void
    {
        $parse = new ReflectionMethod(PanelScreen::class, 'parseHiddifyAdminLink');

        $parsed = $parse->invoke(null, 'https://panel.example.com:8443/aBcD1234/'.self::KEY.'/admin/');

        $this->assertSame('https://panel.example.com:8443', $parsed['base_url']);
        $this->assertSame('aBcD1234', $parsed['proxy_path']);
        $this->assertSame(self::KEY, $parsed['api_key']);
    }

    public function test_the_admin_link_survives_the_shapes_real_installs_produce(): void
    {
        $parse = new ReflectionMethod(PanelScreen::class, 'parseHiddifyAdminLink');

        // The uuid is found by SHAPE, not position — installs differ about what sits around it.
        foreach ([
            'https://p.example.com/pp/'.self::KEY.'/admin/settings/admin/',
            'https://p.example.com/pp/'.self::KEY.'/admin/fa/',
            'https://p.example.com/pp/'.self::KEY,
        ] as $link) {
            $parsed = $parse->invoke(null, $link);
            $this->assertSame('pp', $parsed['proxy_path'], $link);
            $this->assertSame(self::KEY, $parsed['api_key'], $link);
        }

        // A sub-path in front of the proxy path is kept, or every call 404s.
        $nested = $parse->invoke(null, 'https://p.example.com/hiddify/pp/'.self::KEY.'/admin/');
        $this->assertSame('hiddify/pp', $nested['proxy_path']);
    }

    public function test_a_link_without_the_admin_uuid_is_refused_rather_than_guessed_at(): void
    {
        // Saved anyway, it would answer 404 to every call and look like a dead host.
        $parse = new ReflectionMethod(PanelScreen::class, 'parseHiddifyAdminLink');

        foreach ([
            'https://panel.example.com',              // base only — no proxy path, no key
            'https://panel.example.com/aBcD1234/',    // proxy path but no admin uuid
            'https://panel.example.com/'.self::KEY,   // a uuid with no proxy path in front of it
            'not-a-url',
        ] as $link) {
            $this->assertNull($parse->invoke(null, $link), $link);
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * The panel as create() actually meets it: the account is absent, then it exists.
     *
     * One closure rather than `Http::sequence()`, and the reason is a trap worth naming: Laravel
     * invokes EVERY registered stub for every request and only then takes the first non-null answer,
     * so a sequence is drained by requests that another pattern ends up answering. And a wildcard
     * pattern ending in a star also matches the bare `/user/` POST, since a star matches nothing at
     * all — so the two-slot sequence was empty before the read-back ever happened.
     */
    private function fakeCreate(array $overrides = []): void
    {
        $created = $this->user($overrides);
        $exists = false;

        Http::fake(function ($request) use ($created, &$exists) {
            $url = $request->url();

            // The user-side config list, which toResult() enriches with.
            if (str_contains($url, '/api/v2/user/all-configs/')) {
                return Http::response([]);
            }

            if (strtoupper($request->method()) === 'POST') {
                $exists = true;

                return Http::response($created, 201);
            }

            // The admin user collection (bulk read) versus one user (`/user/{uuid}/`).
            if (str_ends_with($url, '/admin/user/')) {
                return Http::response([$created]);
            }

            return $exists
                ? Http::response($created)
                : Http::response(['message' => 'not found'], 404);
        });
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
