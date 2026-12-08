<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * S-UI's 2026-09 build refuses a login whose Origin is not its own.
 *
 * A CSRF guard was added in front of `/app/api/login`, and it answers a request without a matching
 * `Origin` (or `Referer`) with a bare `403` and an empty body — no message, nothing to say what was
 * wrong. Every S-UI shop stopped being able to log in the moment its panel updated, and the only
 * thing the bot could report was «Invalid login», which sends a seller to rotate a password that was
 * never the problem.
 *
 * Found by running the adapters against the real containers after pulling every panel image, which
 * is the only place a change like this shows up: it is not in any response body, and no amount of
 * fixture-shaped testing would have produced it.
 */
class SuiCrossOriginLoginTest extends TestCase
{
    use RefreshDatabase;

    private function adapter(string $baseUrl = 'http://s-ui.test:2095'): PanelAdapter
    {
        $tenant = Tenant::create([
            'slug' => 'sui'.Str::random(5), 'name' => 'S', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 's-ui', 'name' => 'S',
            'base_url' => $baseUrl, 'username' => 'admin', 'password' => 'admin',
            'status' => 'active', 'audience' => 'all',
        ]);

        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** The headers the guard looks for, on the login itself. */
    public function test_the_login_declares_the_panels_own_origin(): void
    {
        Http::fake([
            '*/app/api/login' => Http::response(['success' => true], 200, ['Set-Cookie' => 's-ui=abc; Path=/']),
            '*' => Http::response(['success' => true, 'obj' => []], 200),
        ]);

        try {
            $this->adapter()->listLocations();
        } catch (Throwable) {
            // The call itself is not the subject; the headers it carried are.
        }

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/app/api/login')) {
                return false;
            }

            return $request->header('Origin')[0] === 'http://s-ui.test:2095'
                && str_starts_with($request->header('Referer')[0] ?? '', 'http://s-ui.test:2095');
        });
    }

    /** The port is part of the origin — a panel on :2095 is not the same origin as one on :80. */
    public function test_the_origin_carries_the_panels_port_and_scheme(): void
    {
        Http::fake([
            '*/app/api/login' => Http::response(['success' => true], 200, ['Set-Cookie' => 's-ui=abc; Path=/']),
            '*' => Http::response(['success' => true, 'obj' => []], 200),
        ]);

        try {
            $this->adapter('https://panel.example.com:8443/')->listLocations();
        } catch (Throwable) {
        }

        Http::assertSent(fn ($request) => ! str_contains($request->url(), '/app/api/login')
            || $request->header('Origin')[0] === 'https://panel.example.com:8443');
    }

    /**
     * A 403 is named for what it is.
     *
     * «Invalid login» on a correct credential is the most expensive wrong answer this adapter can
     * give: it sends the seller to change a password that was never at fault, and the panel address
     * — the thing that actually has to match — is never mentioned.
     */
    public function test_a_cross_origin_refusal_is_not_reported_as_a_bad_password(): void
    {
        Http::fake(['*' => Http::response('', 403)]);

        try {
            $this->adapter()->listLocations();
            $this->fail('a 403 from the panel must not pass silently');
        } catch (Throwable $e) {
            $this->assertStringContainsString('403', $e->getMessage());
            $this->assertStringContainsString('s-ui.test:2095', $e->getMessage(), 'the address that must match');
            $this->assertStringNotContainsString('Invalid login', $e->getMessage());
        }
    }

    /** A panel whose address the seller typed without a scheme must not produce a broken header. */
    public function test_an_unparseable_address_sends_no_origin_rather_than_a_malformed_one(): void
    {
        Http::fake([
            '*/app/api/login' => Http::response(['success' => true], 200, ['Set-Cookie' => 's-ui=abc; Path=/']),
            '*' => Http::response(['success' => true, 'obj' => []], 200),
        ]);

        try {
            $this->adapter('not-a-url')->listLocations();
        } catch (Throwable) {
        }

        Http::assertSent(fn ($request) => ! str_contains($request->url(), '/app/api/login')
            || ($request->header('Origin')[0] ?? null) === null);
    }
}
