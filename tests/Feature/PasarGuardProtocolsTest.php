<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelFailure;
use App\Support\ProvisionErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Which protocols a PasarGuard account may actually carry.
 *
 * The adapter builds a ProxyTable — one key per protocol — and it used to name four of them.
 * PasarGuard's own OpenAPI (`components.schemas.ProxyTable`, checked against a live 5.3.0)
 * declares SIX: hysteria, shadowsocks, trojan, vless, vmess, wireguard. The two that were
 * missing were never unsupported, only unlisted, and the cost of that is silent: an
 * unrecognised protocol is dropped and the builder falls through to its `?: ['vless']`
 * default, so a customer who bought WireGuard was handed a VLESS account and nothing
 * reported the substitution.
 */
class PasarGuardProtocolsTest extends TestCase
{
    use RefreshDatabase;

    private function adapter(): object
    {
        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return app(PanelAdapterFactory::class)->make(Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ]));
    }

    /** @return array<string,mixed> the proxy table the adapter posted */
    private function proxyTablePostedFor(array $protocols): array
    {
        Http::fake([
            'pg.test/api/groups*' => Http::response(['groups' => [['id' => 1, 'name' => 'g1']], 'total' => 1]),
            'pg.test/api/user' => Http::response(['username' => 'cust-1', 'status' => 'active']),
            '*' => Http::response(['username' => 'cust-1', 'status' => 'active', 'proxy_settings' => []]),
        ]);

        try {
            $this->adapter()->createAccount(new AccountSpec(
                label: 'cust-1', protocols: $protocols, dataLimitGb: 10,
                expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '1',
            ));
        } catch (\Throwable) {
            // The read-back is not what this test is about; the POST body is.
        }

        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/api/user')) {
                return (array) ($request->data()['proxy_settings'] ?? []);
            }
        }

        return [];
    }

    public function test_wireguard_and_hysteria_are_offered_not_silently_swapped_for_vless(): void
    {
        $table = $this->proxyTablePostedFor(['wireguard']);

        $this->assertArrayHasKey('wireguard', $table,
            'a WireGuard plan on PasarGuard must ask for WireGuard, not fall through to vless');
        $this->assertArrayNotHasKey('vless', $table);

        $this->assertArrayHasKey('hysteria', $this->proxyTablePostedFor(['hysteria']));
    }

    public function test_every_protocol_pasarguards_own_schema_declares_is_accepted(): void
    {
        // The six keys of components.schemas.ProxyTable in PasarGuard 5.3.0. If upstream adds
        // a seventh, this is the test that should notice.
        foreach (['vless', 'vmess', 'trojan', 'shadowsocks', 'wireguard', 'hysteria'] as $protocol) {
            $this->assertArrayHasKey(
                $protocol,
                $this->proxyTablePostedFor([$protocol]),
                "PasarGuard accepts {$protocol}, so a plan asking for it must get it",
            );
        }
    }

    public function test_a_protocol_pasarguard_does_not_have_still_yields_a_usable_account(): void
    {
        // AmneziaWG exists on vpn-ui (`awg`) and 3x-ui 3.7 (`amneziawg`) but NOT on PasarGuard.
        // A plan naming it must still provision something connectable rather than an account
        // with an empty proxy table, which PasarGuard would accept and no client could use.
        $table = $this->proxyTablePostedFor(['amneziawg']);

        $this->assertNotSame([], $table, 'an unknown protocol must not produce an empty proxy table');
        $this->assertArrayHasKey('vless', $table);
    }

    // ── a dead API token must not shadow a working login ─────────────────

    /**
     * A shop stayed dark for days with working credentials in the same database row.
     *
     * PasarGuard is the one panel the wizard configures either way, and a static token used to win
     * unconditionally. When that token was revoked the adapter answered «HTTP 401: Could not
     * validate credentials» on every call — a credentials error from a bot that was holding
     * credentials it never tried.
     */
    public function test_a_rejected_token_falls_back_to_the_admin_login(): void
    {
        Http::fake([
            // The stored key is dead.
            'pg.test/api/groups' => Http::sequence()
                ->push(['detail' => 'Could not validate credentials'], 401)   // the probe
                ->push(['groups' => [['id' => 1, 'name' => 'g1']]], 200),      // and again, on the JWT
            'pg.test/api/admin/token' => Http::response(['access_token' => 'JWT-FROM-LOGIN']),
        ]);

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'DEAD-KEY',
            'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        $locations = app(PanelAdapterFactory::class)->make($panel)->listLocations();

        $this->assertCount(1, $locations, 'the working login should have carried the call');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/admin/token'));
    }

    public function test_a_token_that_still_works_is_not_swapped_for_the_login(): void
    {
        // The probe costs one request per cache window; it must not cost a login as well.
        Http::fake([
            'pg.test/api/groups' => Http::response(['groups' => [['id' => 1, 'name' => 'g1']]]),
            'pg.test/api/admin/token' => Http::response(['access_token' => 'SHOULD-NOT-BE-USED']),
        ]);

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'GOOD-KEY',
            'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        app(PanelAdapterFactory::class)->make($panel)->listLocations();

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/admin/token'));
    }

    public function test_a_permission_denial_is_not_reported_as_a_credentials_problem(): void
    {
        // 403 means the credential is REAL and the admin lacks a permission — «Permission denied:
        // groups.read». Switching credentials cannot fix it, and a seller shown only that sentence
        // goes looking at the password.
        Http::fake([
            'pg.test/api/groups' => Http::response(['detail' => 'Permission denied: groups.read'], 403),
            'pg.test/api/groups/simple' => Http::response(['detail' => 'Permission denied: groups.read'], 403),
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
        ]);

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        try {
            app(PanelAdapterFactory::class)->make($panel)->listLocations();
            $this->fail('a 403 should surface');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('groups.read', $e->getMessage());
            $this->assertStringContainsString('PERMISSION', $e->getMessage(),
                'the message must say what to change, not just quote the panel');
        }
    }

    public function test_an_admin_whose_own_quota_is_spent_is_not_told_it_lacks_a_permission(): void
    {
        // «Admin is limited — write actions blocked»: the admin the bot logs in with has used its
        // own traffic quota, and every write is refused. The permission sentence sent a seller to
        // grant a permission that was already granted.
        Http::fake([
            'pg.test/api/user/*' => Http::response(['detail' => 'Admin is limited — write actions blocked'], 403),
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
        ]);

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        try {
            app(PanelAdapterFactory::class)->make($panel)->extend('u1', now()->addDays(30));
            $this->fail('a 403 should surface');
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('TRAFFIC QUOTA', $message);
            $this->assertStringNotContainsString('PERMISSION', $message);

            // …and both Persian readings say the same thing, not «دسترسی».
            $this->assertStringContainsString('سقف حجم این ادمین', (string) ProvisionErrorText::explain($message));
            $this->assertStringContainsString('حجم حساب ادمین', PanelFailure::explain($e));
        }
    }

    public function test_an_api_key_is_sent_as_x_api_key_not_as_a_bearer_token(): void
    {
        // What the panel itself does: a pg_key_ is read from X-Api-Key, and a Bearer one is a 401.
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'SHOULD-NOT-BE-USED']);
            }
            $key = $request->header('X-Api-Key')[0] ?? null;

            return $key === 'pg_key_0f3a9c'
                ? Http::response(['groups' => [['id' => 1, 'name' => 'g1']], 'total' => 1])
                : Http::response(['detail' => 'Could not validate credentials'], 401);
        });

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'pg_key_0f3a9c',
            'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        $locations = app(PanelAdapterFactory::class)->make($panel)->listLocations();

        $this->assertCount(1, $locations);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/admin/token'));
        Http::assertNotSent(fn ($r) => str_starts_with((string) ($r->header('Authorization')[0] ?? ''), 'Bearer pg_key_'));
    }

    /**
     * PasarGuard 5.5.0 binds every admin JWT to the admin's password hash and refuses tokens minted
     * before the upgrade. The adapter caches its JWT for 50 minutes, so a seller who upgraded had
     * every call — provisioning paid orders included — answered «Could not validate credentials»
     * until the cache ran out. A 401 on the cached token now buys one fresh login and one retry.
     */
    public function test_a_cached_token_the_panel_stopped_accepting_is_replaced_and_the_call_retried(): void
    {
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'NEW-JWT']);
            }

            return ($request->header('Authorization')[0] ?? null) === 'Bearer NEW-JWT'
                ? Http::response(['username' => 'u1', 'status' => 'active', 'expire' => 1900000000, 'proxy_settings' => []])
                : Http::response(['detail' => 'Could not validate credentials'], 401);
        });

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);
        // What the bot was holding when the seller upgraded the panel.
        Cache::put($panel->authCacheKey('jwt'), 'PRE-UPGRADE-JWT', now()->addMinutes(50));

        $result = app(PanelAdapterFactory::class)->make($panel)->extend('u1', now()->addDays(30));

        $this->assertSame('u1', $result->externalId);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && ($r->header('Authorization')[0] ?? null) === 'Bearer NEW-JWT');
        $this->assertSame('NEW-JWT', Cache::get($panel->authCacheKey('jwt')), 'the fresh token is kept for the next call');
    }

    /** The same recovery for a key revoked while it sat in the cache: demoted to the login, call retried. */
    public function test_a_cached_api_key_revoked_mid_window_falls_back_to_the_login_and_retries(): void
    {
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'NEW-JWT']);
            }

            return ($request->header('Authorization')[0] ?? null) === 'Bearer NEW-JWT'
                ? Http::response(['groups' => [['id' => 1, 'name' => 'g1']], 'total' => 1])
                : Http::response(['detail' => 'Could not validate credentials'], 401);
        });

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'pg_key_revoked',
            'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);
        Cache::put($panel->authCacheKey('jwt'), 'pg_key_revoked', now()->addMinutes(50));

        $this->assertCount(1, app(PanelAdapterFactory::class)->make($panel)->listLocations());
        $this->assertSame('NEW-JWT', Cache::get($panel->authCacheKey('jwt')));
    }

    /** A write refused with 401 is sent again whole: the panel did nothing with the first one. */
    public function test_a_create_refused_on_a_stale_token_is_sent_again_with_its_body(): void
    {
        $posts = [];
        Http::fake(function ($request) use (&$posts) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'NEW-JWT']);
            }
            if (($request->header('Authorization')[0] ?? null) !== 'Bearer NEW-JWT') {
                return Http::response(['detail' => 'Could not validate credentials'], 401);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/user')) {
                $posts[] = $request->data();

                return Http::response(['username' => 'cust-1', 'status' => 'active'], 201);
            }
            if (str_contains($request->url(), '/api/groups')) {
                return Http::response(['groups' => [['id' => 1, 'name' => 'g1']], 'total' => 1]);
            }

            return str_contains($request->url(), 'cust-1') && ! empty($posts)
                ? Http::response(['username' => 'cust-1', 'status' => 'active', 'expire' => 1900000000, 'proxy_settings' => []])
                : Http::response(['detail' => 'User not found'], 404);
        });

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);
        Cache::put($panel->authCacheKey('jwt'), 'PRE-UPGRADE-JWT', now()->addMinutes(50));

        $result = app(PanelAdapterFactory::class)->make($panel)->createAccount(new AccountSpec(
            label: 'cust-1', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '1',
        ));

        $this->assertSame('cust-1', $result->externalId);
        $this->assertCount(1, $posts, 'created exactly once');
        $this->assertSame('cust-1', $posts[0]['username']);
        $this->assertSame([1], $posts[0]['group_ids']);
    }

    public function test_a_401_with_nothing_new_to_try_is_not_retried(): void
    {
        // A dead key and no login: re-asking with the same key cannot help, and must not loop.
        Http::fake(['*' => Http::response(['detail' => 'Could not validate credentials'], 401)]);

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'pg_key_dead',
            'status' => 'active', 'audience' => 'all',
        ]);

        try {
            app(PanelAdapterFactory::class)->make($panel)->listLocations();
            $this->fail('the 401 should surface');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('401', $e->getMessage());
        }

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/admin/token'));
        // groups() asks /api/groups and then /api/groups/simple — each once, never again on the 401.
        $this->assertSame(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/api/groups'))->count());
    }

    public function test_a_panel_with_only_an_api_key_connects(): void
    {
        Http::fake(fn ($request) => ($request->header('X-Api-Key')[0] ?? null) === 'pg_key_only'
            ? Http::response(['groups' => [['id' => 7, 'name' => 'DE']], 'total' => 1])
            : Http::response(['detail' => 'Could not validate credentials'], 401));

        $tenant = Tenant::create([
            'slug' => 'pg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'pg_key_only',
            'status' => 'active', 'audience' => 'all',
        ]);

        $adapter = app(PanelAdapterFactory::class)->make($panel);

        $this->assertTrue($adapter->health()->reachable, 'a key alone is a whole credential');
        $this->assertSame('DE', $adapter->listLocations()[0]->name);
    }
}
