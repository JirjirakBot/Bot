<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\AbstractPanelAdapter;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;
use Throwable;

/**
 * The panel conformance kit (F5).
 *
 * Four adapters speak four unrelated APIs, and everything above them is written as though they were
 * interchangeable. Whether they actually ARE was, until now, established once per adapter by
 * whichever tests its author happened to write: 3x-ui had a bulk-read test, Marzban had expiry
 * parsing, Alireza had twenty-three of its own. Nothing checked that all four agree about the
 * things callers depend on.
 *
 * This is that check — one suite every adapter must pass, run against each of them. It is the point
 * of the exercise more than any individual adapter is: the competitive gap here is panel COUNT
 * (four against Mirza's ten), and the only way to close it without breaking the four that already
 * work is for "does a new adapter behave like an adapter" to be a question with a mechanical answer.
 *
 * Everything asserted here needs NO per-panel fixtures, on purpose. A contract that costs a day of
 * response-shape stubbing per panel is a contract nobody applies to panel number five. Adapter-
 * specific response MAPPING stays in the per-panel suites (PanelBulkReadTest, AlirezaPanelTest,
 * PanelExpiryParsingTest) where the fixtures belong; what lives here is the behaviour the system
 * relies on being identical.
 */
class PanelConformanceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every panel type the factory can build, with what its adapter needs to authenticate.
     *
     * test_every_supported_panel_type_is_covered_by_this_kit fails if the factory learns a type
     * that is not listed here — so adding a fifth adapter cannot skip the conformance suite by
     * simply not being mentioned in it.
     *
     * @return array<string, array{0:string, 1:array<string,mixed>}>
     */
    public static function adapters(): array
    {
        return [
            // A bearer token, so no login round-trip.
            '3x-ui' => ['3x-ui', ['token' => 'tok']],
            // Marzban/PasarGuard accept a pre-issued token in place of username+password.
            'marzban' => ['marzban', ['token' => 'tok']],
            'pasarguard' => ['pasarguard', ['token' => 'tok']],
            // Marzban fork: /api/admins/token, paginated envelopes, services instead of inbounds.
            'marzneshin' => ['marzneshin', ['token' => 'tok']],
            // sing-box panel: one /app/api/save endpoint, cookie login, ms expiry.
            's-ui' => ['s-ui', ['username' => 'admin', 'password' => 'admin']],
            // x-ui (alireza0) has no token auth at all — it logs in for a session cookie.
            'alireza' => ['alireza', ['username' => 'admin', 'password' => 'pass']],
            // Marzban's Go rewrite: /api/v2/services instead of inbounds, and a personal API key
            // accepted in place of the dashboard JWT.
            'rebecca' => ['rebecca', ['token' => 'tok']],
            // Hiddify authenticates with a header, and every admin route lives under the panel's
            // secret proxy path — so the path is part of what it is configured WITH, not a detail.
            'hiddify' => ['hiddify', ['token' => 'tok', 'meta' => ['proxy_path' => 'pp']]],
            // vpn-ui has no token either: a gin session cookie, and an unauthenticated
            // /panel/api request answers 404 rather than 401.
            'vpn-ui' => ['vpn-ui', ['username' => 'admin', 'password' => 'admin']],
            // WGDashboard: an API key in the `wg-dashboard-apikey` header; peers are public keys
            // inside a configuration, so an id like «some-account» is not one it can hold at all.
            'wgdashboard' => ['wgdashboard', ['token' => 'tok']],
            // WGPanel: an API key's id + secret, HMAC-signing every request.
            'wgpanel' => ['wgpanel', ['username' => 'wgk_1', 'password' => 'secret']],
            // Nexora (NX Panel): a bearer API token, every route under /api/v1.
            'nexora' => ['nexora', ['token' => 'tok']],
            // Remnawave: a bearer API token, every route under /api, answers wrapped in {response}.
            'remnawave' => ['remnawave', ['token' => 'tok']],
            // MikroTik RouterOS v7: REST API under /rest, HTTP Basic auth, User Manager menus.
            'mikrotik' => ['mikrotik', ['username' => 'api', 'password' => 'pw']],
            // IBSng: a cookie session over the admin web pages; the login answers «admin_index».
            'ibsng' => ['ibsng', ['username' => 'system', 'password' => 'pw']],
            // WG-Mate: an API key in X-API-Key, routes under /api, answers wrapped in {data}.
            'wgmate' => ['wgmate', ['token' => 'tok']],
            // Ovira: a bearer API token (ovk_…), routes under <secret path>/api.
            'ovira' => ['ovira', ['token' => 'ovk_tok']],
        ];
    }

    private function adapter(string $type, array $auth): PanelAdapter
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://panel.test', 'status' => 'active', 'audience' => 'all',
        ], $auth));

        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** A login/auth response, so a session-based adapter gets past its handshake. */
    private function authStub(): array
    {
        return [
            'panel.test/login' => Http::response(['success' => true], 200, [
                'Set-Cookie' => 'session=abc; Path=/',
            ]),
            // S-UI logs in under /app/api/login and hands back an `s-ui` cookie.
            'panel.test/app/api/login' => Http::response(['success' => true], 200, [
                'Set-Cookie' => 's-ui=abc; Path=/',
            ]),
            'panel.test/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            // IBSng's login page answers with a redirect into the admin index.
            'panel.test/IBSng/admin/' => Http::response('', 302, ['Location' => '/IBSng/admin/admin_index.php']),
            // Hiddify's admin blueprint is mounted under the panel's proxy path; /me/ is what its
            // health check and its location discovery both ask for.
            'panel.test/pp/api/v2/admin/me/' => Http::response(['uuid' => 'admin-uuid', 'name' => 'owner'], 200),
        ];
    }

    // ── the kit polices its own coverage ────────────────────────────────

    public function test_every_supported_panel_type_is_covered_by_this_kit(): void
    {
        // Read the types straight out of the factory's match arms, so a new adapter that is wired up
        // but never conformance-tested fails HERE rather than in a customer's provisioning.
        $source = file_get_contents(app_path('Panels/PanelAdapterFactory.php'));
        preg_match_all("/'([a-z0-9-]+)' => new /", $source, $m);

        $wired = array_values(array_unique($m[1]));
        $covered = array_keys(self::adapters());

        sort($wired);
        sort($covered);

        $this->assertSame($wired, $covered,
            "The factory builds panel types this kit does not exercise.\n".
            'Add them to PanelConformanceTest::adapters(): '.implode(', ', array_diff($wired, $covered)));
    }

    /**
     * A panel type the factory can build must also be REACHABLE from the bot.
     *
     * This is the gap that actually shipped: `marzneshin` was added to the factory, to the validation
     * list and to the setup hints, and every test passed — because none of those is read to RENDER a
     * chooser. Both pickers were hardcoded rows of buttons, so the new panel was fully implemented,
     * fully tested, and impossible for a seller to select.
     *
     * The original version of this test grepped the bot source for the literals `paneltype:{type}` and
     * `tierpt:{type}`, which caught the drift but only after someone had already shipped it. Both
     * pickers are now DERIVED from PanelType::LABELS, so the only thing left to check is that this one
     * list agrees with the factory — and then a new adapter is selectable everywhere the day it is
     * wired, with no list to remember.
     */
    public function test_the_panel_type_registry_matches_what_the_factory_can_build(): void
    {
        $source = file_get_contents(app_path('Panels/PanelAdapterFactory.php'));
        preg_match_all("/'([a-z0-9-]+)' => new /", $source, $m);

        $wired = array_values(array_unique($m[1]));
        $named = PanelType::all();
        sort($wired);
        sort($named);

        $this->assertSame($wired, $named,
            "PanelType::LABELS and PanelAdapterFactory disagree.\n".
            'Only in factory: '.implode(', ', array_diff($wired, $named))."\n".
            'Only in registry: '.implode(', ', array_diff($named, $wired)));
    }

    public function test_both_pickers_are_derived_from_the_registry_rather_than_listed_by_hand(): void
    {
        // The property that makes the test above sufficient. A picker that goes back to hardcoding its
        // rows would pass every other test in this file while making a panel type unselectable.
        $source = $this->botSource();

        foreach (['paneltype' => 'the add-panel wizard', 'tierpt' => 'the price-tier wizard'] as $prefix => $what) {
            $this->assertStringContainsString(
                "callback_data: \"{$prefix}:{\$value}\"",
                $source,
                "{$what} should build its buttons from PanelType::LABELS, not enumerate them.",
            );

            foreach (PanelType::all() as $type) {
                $this->assertStringNotContainsString(
                    "'{$prefix}:{$type}'",
                    $source,
                    "{$what} has a hand-written button for {$type} again — that is how marzneshin shipped unpickable.",
                );
            }
        }
    }

    public function test_every_panel_type_has_a_label_a_seller_can_recognise(): void
    {
        foreach (PanelType::LABELS as $type => $label) {
            $this->assertNotSame('', trim($label), "{$type} has no label");
            $this->assertLessThanOrEqual(30, mb_strlen($label), "{$type}'s label will not fit a button row");
        }

        // The one that is not a username/password panel, since its wizard is a step shorter.
        $this->assertFalse(PanelType::needsLogin('3x-ui'), '3x-ui authenticates with a token');
        $this->assertTrue(PanelType::needsLogin('marzneshin'));
    }

    public function test_every_adapter_implements_the_whole_interface_concretely(): void
    {
        $required = array_map(
            fn (ReflectionMethod $m) => $m->getName(),
            (new ReflectionClass(PanelAdapter::class))->getMethods(),
        );

        foreach (self::adapters() as [$type, $auth]) {
            $class = new ReflectionClass($this->adapter($type, $auth));

            $this->assertFalse($class->isAbstract(), "[{$type}] adapter is abstract.");

            foreach ($required as $method) {
                $this->assertTrue($class->hasMethod($method), "[{$type}] is missing {$method}().");
                $this->assertFalse(
                    $class->getMethod($method)->isAbstract(),
                    "[{$type}] leaves {$method}() abstract, so the factory hands callers something unusable."
                );
            }
        }
    }

    // ── availability ────────────────────────────────────────────────────

    #[DataProvider('adapters')]
    public function test_health_reports_unreachable_instead_of_throwing(string $type, array $auth): void
    {
        // CheckPanelHealthJob calls this on every panel every five minutes. An adapter that throws
        // here does not report a down panel — it kills the whole monitoring sweep, so every OTHER
        // panel silently stops being checked too.
        Http::fake(fn () => throw new ConnectionException('no route to host'));

        $health = $this->adapter($type, $auth)->health();

        $this->assertFalse($health->reachable, "[{$type}] claims an unreachable panel is reachable.");
        $this->assertNotNull($health->error, "[{$type}] reports no reason for the failure.");
    }

    #[DataProvider('adapters')]
    public function test_health_answers_a_reachable_panel(string $type, array $auth): void
    {
        Http::fake(array_merge($this->authStub(), ['*' => Http::response(['success' => true, 'obj' => []], 200)]));

        $this->assertTrue($this->adapter($type, $auth)->health()->reachable, "[{$type}] cannot see a healthy panel.");
    }

    // ── the reconciliation read ─────────────────────────────────────────

    #[DataProvider('adapters')]
    public function test_a_bulk_read_of_nothing_touches_the_network_not_at_all(string $type, array $auth): void
    {
        // SyncPanelAccountsJob calls this for every panel on every pass, including panels with no
        // accounts yet. A request per empty page is a per-panel cost paid forever for no answer.
        Http::fake(array_merge($this->authStub(), ['*' => Http::response(['success' => true, 'obj' => []], 200)]));

        $this->assertSame([], $this->adapter($type, $auth)->getAccounts([]));

        Http::assertNothingSent();
    }

    #[DataProvider('adapters')]
    public function test_a_bulk_read_omits_unknown_ids_rather_than_failing_the_whole_page(string $type, array $auth): void
    {
        // An account can be deleted on the panel between our read and this call. That is a fact to
        // record about one account, not a reason to abandon the other 499 customers' usage figures —
        // and with tries=1 on the sync job, a throw here costs the whole page until the next run.
        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response(['success' => false, 'msg' => 'not found'], 404),
        ]));

        $result = $this->adapter($type, $auth)->getAccounts(['ghost-1', 'ghost-2']);

        $this->assertSame([], $result, "[{$type}] invented results for accounts the panel does not have.");
    }

    #[DataProvider('adapters')]
    public function test_a_bulk_read_always_returns_an_array_whatever_the_panel_says(string $type, array $auth): void
    {
        // SyncPanelAccountsJob does `$results[$account->external_id] ?? null` on this, so a null or
        // a scalar from a confused panel is a TypeError in the middle of the sync loop rather than a
        // skipped account.
        //
        // Note on scope: that the array is KEYED BY EXTERNAL ID cannot be checked here, because
        // proving it needs a populated result and therefore each panel's own response shape. Asserting
        // it inside a `foreach` over an empty result is a test that passes by doing nothing — which is
        // exactly what the first version of this did. Keying is covered with real fixtures in
        // PanelBulkReadTest; what is generic is the return type.
        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response(['success' => true, 'obj' => 'nonsense-not-a-list'], 200),
        ]));

        $result = $this->adapter($type, $auth)->getAccounts(['a-1']);

        $this->assertIsArray($result, "[{$type}] returns a non-array from getAccounts().");
    }

    #[DataProvider('adapters')]
    public function test_a_malformed_payload_is_an_error_not_a_type_crash(string $type, array $auth): void
    {
        // `success: true` with a non-list body. A panel fork that shapes its payload differently, or a
        // reverse proxy that answers with its OWN json, both produce exactly this — and an adapter that
        // walks straight into `foreach ($body as …)` raises a TypeError rather than an exception the
        // caller can handle.
        //
        // The distinction matters because callers are written to catch Throwable around panel work and
        // degrade (see PurgeCommand, CleanupTrialsCommand, ProvisioningService::migrate). A TypeError is
        // catchable too, but it means the adapter got as far as trusting the shape — and the same
        // trust one line later, inside a loop, is what took a whole 500-account sync page down in
        // ThreeXuiAdapter::getAccounts before this suite existed.
        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response(['success' => true, 'obj' => 'not-a-list', 'detail' => 'not-a-list'], 200),
        ]));

        $adapter = $this->adapter($type, $auth);

        try {
            $locations = $adapter->listLocations();
            // If it answered at all, it must have answered with a list.
            $this->assertIsArray($locations, "[{$type}] listLocations() returned a non-array.");
        } catch (\TypeError $e) {
            $this->fail("[{$type}] listLocations() crashed on a malformed payload instead of failing cleanly: ".$e->getMessage());
        } catch (Throwable) {
            // A RuntimeException here is the correct, handleable outcome.
            $this->assertTrue(true);
        }
    }

    // ── a panel that has been UPDATED ───────────────────────────────────
    //
    // «همه پنل‌ها آپدیت دادن، نکنه تغییراتی داده باشن که سرویس کار نکنه» — a seller, about the nine
    // panels this bot drives. None of them versions its API, several are forks that move at their
    // own pace, and every one of them ships breaking changes inside a patch release now and then.
    //
    // Chasing this week's changelogs answers the question once. These three answer it for every
    // release after this one, because they describe the only three things an upstream change can
    // actually do to a payload: add a field, remove one, or change its type.

    /**
     * A panel that ADDS fields keeps working. (Forward compatibility.)
     *
     * The commonest kind of upstream change by far, and the one most likely to be shipped without a
     * note: a new column on the account object, a new envelope key, a `meta` block. An adapter that
     * reads what it needs and ignores the rest is unaffected; one that validates the shape, counts
     * keys, or destructures positionally breaks on a release that was not about it at all.
     */
    #[DataProvider('adapters')]
    public function test_fields_the_adapter_has_never_seen_are_ignored(string $type, array $auth): void
    {
        $noise = [
            'unexpected_new_field' => 'whatever',
            'meta' => ['added' => true, 'in' => 'a later release'],
            'nested' => ['deep' => ['deeper' => [1, 2, 3]]],
            '_links' => ['self' => 'http://panel.test/x'],
        ];

        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response(array_merge($noise, [
                'success' => true,
                'obj' => [array_merge($noise, ['id' => 1, 'remark' => 'DE', 'protocol' => 'vless', 'tag' => 'in-1'])],
                'detail' => null,
                'items' => [array_merge($noise, ['id' => 1, 'name' => 'DE', 'tag' => 'in-1'])],
                'data' => [array_merge($noise, ['id' => 1, 'name' => 'DE', 'tag' => 'in-1'])],
            ]), 200),
        ]));

        $adapter = $this->adapter($type, $auth);

        try {
            $this->assertIsArray($adapter->listLocations(), "[{$type}] listLocations() stopped returning a list.");
        } catch (\TypeError|\ValueError $e) {
            $this->fail("[{$type}] broke on fields it does not use — a panel adding a column must not "
                .'stop the shop selling on it: '.$e->getMessage());
        } catch (Throwable) {
            // A refusal is allowed (the body is still not this panel's real shape); a crash is not.
            $this->assertTrue(true);
        }
    }

    /**
     * A panel that REMOVES or renames a field fails cleanly. (Backward compatibility.)
     *
     * The adapter cannot keep working — the data is gone — but HOW it stops is the whole question.
     * A `RuntimeException` is caught by every caller and becomes «این سرور جواب نداد», a failover to
     * the next node, and an order the seller can retry. A TypeError from `$row['id']` on a row that
     * no longer has one is the same outage with none of that: no failover, and a stack trace where
     * the reason should be.
     */
    #[DataProvider('adapters')]
    public function test_a_field_that_disappeared_is_an_error_and_never_a_crash(string $type, array $auth): void
    {
        // Every envelope this family of panels uses, each holding one row with NOTHING in it.
        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response([
                'success' => true,
                'obj' => [[]],
                'items' => [[]],
                'data' => [[]],
                'detail' => [[]],
                'users' => [[]],
                'results' => [[]],
            ], 200),
        ]));

        $adapter = $this->adapter($type, $auth);

        foreach (['listLocations', 'listOnline'] as $method) {
            try {
                $out = $adapter->{$method}();
                $this->assertIsArray($out, "[{$type}] {$method}() returned a non-array.");
            } catch (\TypeError|\ValueError $e) {
                $this->fail("[{$type}] {$method}() crashed on a row with a missing field instead of "
                    .'failing cleanly — the caller cannot fail over on a TypeError: '.$e->getMessage());
            } catch (Throwable) {
                $this->assertTrue(true);
            }
        }
    }

    /**
     * A field whose TYPE changed does not crash.
     *
     * The quiet one. Panels have shipped `total` as a string, `expiryTime` in seconds where it used
     * to be milliseconds, `id` as a uuid where it used to be an int, and `enable` as `"true"`. None
     * of those announce themselves, and each turns an arithmetic or an array index into a fatal.
     */
    #[DataProvider('adapters')]
    public function test_a_field_whose_type_changed_does_not_crash(string $type, array $auth): void
    {
        $row = [
            'id' => 'now-a-string',
            'remark' => ['was', 'a', 'string'],
            'name' => 12345,
            'tag' => null,
            'protocol' => ['vless'],
            'port' => '443',
            'total' => '107374182400',
            'expiryTime' => '1767225600000',
            'enable' => 'true',
            'up' => null,
            'down' => [],
            'settings' => 12,
        ];

        Http::fake(array_merge($this->authStub(), [
            '*' => Http::response([
                'success' => true,
                'obj' => [$row], 'items' => [$row], 'data' => [$row], 'detail' => [$row],
                'users' => [$row], 'results' => [$row],
            ], 200),
        ]));

        $adapter = $this->adapter($type, $auth);

        try {
            $this->assertIsArray($adapter->listLocations(), "[{$type}] listLocations() returned a non-array.");
        } catch (\TypeError|\ValueError $e) {
            $this->fail("[{$type}] crashed on a field whose type changed upstream: ".$e->getMessage());
        } catch (Throwable) {
            $this->assertTrue(true);
        }
    }

    // ── failure is reported, not swallowed ──────────────────────────────

    #[DataProvider('adapters')]
    public function test_a_server_error_on_a_single_read_throws(string $type, array $auth): void
    {
        // ProvisionAccountJob depends on this: it marks the order failed and refunds on an
        // exception. An adapter that answered a 500 with an empty AccountResult would have the job
        // report success and deliver a customer nothing.
        Http::fake(array_merge($this->authStub(), ['*' => Http::response('upstream exploded', 500)]));

        $this->expectException(Throwable::class);

        $this->adapter($type, $auth)->getAccount('some-account');
    }

    // ── capabilities degrade, they do not explode ───────────────────────

    #[DataProvider('adapters')]
    public function test_set_ip_limit_is_a_silent_no_op_where_the_panel_cannot_honour_it(string $type, array $auth): void
    {
        // Two different contracts, and the first version of this test ran them together — which the
        // kit caught, correctly, by failing on 3x-ui and alireza.
        //
        // A panel with NO per-account device cap (Marzban, Marzneshin) must no-op rather than throw:
        // addUsers() is reached from a PAID top-up order, so an adapter that threw would fail an
        // order the customer has already been charged for, over a capability the plan never promised.
        //
        // A panel that CAN set one is a different matter entirely: there, being asked to cap an
        // account that does not exist is a real error and must surface. Asserting "never throws"
        // across both would have demanded that the x-ui family swallow a genuine fault.
        Http::fake(array_merge($this->authStub(), ['*' => Http::response(['success' => true, 'obj' => []], 200)]));

        $adapter = $this->adapter($type, $auth);
        $capable = $this->panelFor($adapter)->supportsIpLimit();

        if ($capable && $type === 'pasarguard') {
            // PasarGuard's cap is one PUT of `hwid_limit` — the panel's own 404 is what reports a
            // missing account, and this fake answers 200 to everything. What is checkable is the write.
            $adapter->setIpLimit('some-account', 3);
            // On whichever user path the panel routes — `by-username` first, like every other write.
            $sent = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'PUT'
                && preg_match('#/api/user/(by-username/)?some-account$#', $pair[0]->url()) === 1);
            $this->assertNotNull($sent, 'the cap is written to the user');
            $this->assertSame(3, $sent[0]->data()['hwid_limit'] ?? null);

            return;
        }
        if ($capable) {
            // The panel can do it, so being asked to cap a non-existent account is a fault.
            $this->expectException(Throwable::class);
            $adapter->setIpLimit('some-account', 3);

            return;
        }

        // The claim is «attempts no WRITE», not «never throws».
        //
        // The first version asserted the latter and failed on s-ui, which looked like an s-ui defect
        // and was really a hole in the test: every adapter's getAccount() throws on a genuine 404, and
        // the blanket-200 fake merely hid that for the panels whose read tolerates an empty body. So
        // «did not throw» was measuring the fake, not the adapter.
        //
        // What is both generic and true is that a panel with no device cap must not try to change one:
        // addUsers() runs off a PAID top-up order, and a write here would either fail it or — worse —
        // alter something else on the account to satisfy a capability the plan never promised.
        try {
            $adapter->setIpLimit('some-account', 3);
        } catch (Throwable) {
            // A failed read is acceptable; a write is not. Fall through to the assertion.
        }

        $writes = 0;
        foreach (Http::recorded() as [$request]) {
            if (in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
                // The login/token handshake is a POST by necessity and is not a change to the account.
                && ! str_contains($request->url(), '/login')
                && ! str_contains($request->url(), '/token')
                // IBSng's session login is the same thing: a POST to the admin root.
                && preg_match('~/IBSng/admin/$~', $request->url()) !== 1) {
                $writes++;
            }
        }

        $this->assertSame(0, $writes,
            "[{$type}] cannot cap devices, yet setIpLimit() sent {$writes} write request(s).");
    }

    /** The Panel an adapter was built around — protected on AbstractPanelAdapter. */
    private function panelFor(PanelAdapter $adapter): Panel
    {
        $property = (new ReflectionClass(AbstractPanelAdapter::class))->getProperty('panel');

        return $property->getValue($adapter);
    }

        #[DataProvider('adapters')]
    public function test_list_online_returns_a_plain_array_even_when_the_panel_says_nothing(string $type, array $auth): void
    {
        Http::fake(array_merge($this->authStub(), ['*' => Http::response(['success' => true, 'obj' => null], 200)]));

        $online = $this->adapter($type, $auth)->listOnline();

        $this->assertIsArray($online, "[{$type}] returns a non-array from listOnline().");
    }

    #[DataProvider('adapters')]
    public function test_delayed_start_support_is_answered_without_asking_the_panel(string $type, array $auth): void
    {
        // The catalog consults this BEFORE a plan is put on a panel, and it is called per plan on a
        // storefront render — so it has to be a property of the adapter, not a request.
        Http::fake(fn () => throw new ConnectionException('panel is down'));

        $supported = $this->adapter($type, $auth)->supportsDelayedStart();

        $this->assertIsBool($supported, "[{$type}] does not answer supportsDelayedStart() cleanly.");
        Http::assertNothingSent();
    }

    // ── shared URL handling ─────────────────────────────────────────────

    #[DataProvider('adapters')]
    public function test_a_relative_subscription_path_is_made_absolute(string $type, array $auth): void
    {
        // Marzban and PasarGuard hand back «/sub/<token>» unless the panel has an absolute prefix
        // configured. Delivered as-is that is not a link, and the customer gets a QR of a path.
        $adapter = $this->adapter($type, $auth);
        $method = new ReflectionMethod(AbstractPanelAdapter::class, 'absoluteSubUrl');

        $this->assertSame(
            'http://panel.test/sub/abc',
            $method->invoke($adapter, '/sub/abc'),
            "[{$type}] leaves a relative subscription path relative."
        );
        // An already-absolute URL must survive untouched — including one on a different host, which
        // is what a panel with its own sub-domain returns.
        $this->assertSame(
            'https://sub.example.com/x',
            $method->invoke($adapter, 'https://sub.example.com/x'),
        );
        $this->assertNull($method->invoke($adapter, null));
        $this->assertNull($method->invoke($adapter, ''));
    }

    // ── auth is not retried forever ─────────────────────────────────────

    #[DataProvider('adapters')]
    public function test_an_auth_failure_surfaces_as_an_error(string $type, array $auth): void
    {
        // A panel whose credentials were changed must produce a visible failure. Silently treating
        // an auth rejection as "no data" is how a panel edit turns into every provision on it
        // failing with no explanation.
        Http::fake([
            'panel.test/login' => Http::response(['success' => false, 'msg' => 'wrong password'], 200),
            'panel.test/api/admin/token' => Http::response(['detail' => 'Not authenticated'], 401),
            '*' => Http::response(['detail' => 'Not authenticated'], 401),
        ]);

        // A token-authenticated adapter has no handshake to fail, so the 401 arrives on the call
        // itself; a session adapter fails at login. Either way it must be an exception.
        $this->expectException(Throwable::class);

        $adapter = $this->adapter($type, $auth);
        $adapter->getAccount('some-account');
    }
}
