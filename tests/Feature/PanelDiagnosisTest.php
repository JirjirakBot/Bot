<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * «تست اتصال» must not pass a panel the shop cannot actually use, and a failure must say why.
 *
 * Both halves come from one real incident. A PasarGuard panel reported healthy and then refused
 * every location sync; the seller was told to check the address and the credentials, and both were
 * correct. The panel had authenticated the account and then refused it `groups.read` — a fact the
 * bot had in its hands, in the exception message, and threw away.
 */
class PanelDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    // ── the health check ────────────────────────────────────────────────

    /**
     * Docs being switched off is not ill health, and it used to be the whole test.
     *
     * The old check was an unauthenticated GET /docs that passed on any status below 500. This is
     * the exact shape of the panel that caused the incident: /docs answers 404, the API answers
     * normally, and only an authenticated call can tell the difference.
     */
    public function test_a_panel_with_docs_disabled_but_a_working_api_is_healthy(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            '*/docs' => Http::response('nope', 404),
            '*/api/groups' => Http::response(['groups' => [['id' => 1, 'name' => 'g']]], 200),
            '*/api/groups/simple' => Http::response(['groups' => [['id' => 1, 'name' => 'g']]], 200),
        ]);

        $health = app(PanelAdapterFactory::class)->make($this->panel())->health();

        $this->assertTrue($health->reachable);
    }

    /** The case the old check called healthy: right address, wrong password. */
    public function test_a_panel_that_refuses_the_password_is_not_healthy(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['detail' => 'Incorrect username or password'], 401),
            '*/docs' => Http::response('', 404),
            '*/api/groups' => Http::response(['groups' => []], 200),
            '*/api/groups/simple' => Http::response(['groups' => []], 200),
        ]);

        $health = app(PanelAdapterFactory::class)->make($this->panel())->health();

        $this->assertFalse($health->reachable, 'a panel nobody can log into is not a reachable panel');
        $this->assertNotNull($health->error);
    }

    /**
     * A restricted operator holds groups.read_simple instead of groups.read, and must still work.
     *
     * This is the incident, and the reason the first version of this fix was wrong. PasarGuard
     * grades its permissions: a full operator gets /api/groups, an account given access to somebody
     * else's panel — the normal reseller arrangement — is refused it and granted /api/groups/simple.
     * Only the first was ever called, so those shops could not sync one location while other bots
     * against the same panel and the same account worked.
     */
    public function test_a_restricted_operator_falls_back_to_the_simple_group_list(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            '*/api/groups/simple' => Http::response(['groups' => [['id' => 1, 'name' => 'General']], 'total' => 1], 200),
            '*/api/groups' => Http::response(['detail' => 'Permission denied: groups.read'], 403),
        ]);

        $adapter = app(PanelAdapterFactory::class)->make($this->panel());
        $locations = $adapter->listLocations();

        $this->assertCount(1, $locations);
        $this->assertSame('1', $locations[0]->ref);
        $this->assertSame('General', $locations[0]->name);
        // `is_disabled` is absent from the simple listing, and absent must read as enabled — or a
        // restricted operator's groups all arrive switched off and are taken off sale.
        $this->assertTrue($locations[0]->enabled);
        $this->assertTrue($adapter->health()->reachable, 'the panel works for this account, so it is healthy');
    }

    /** The full listing is still preferred, because only it says whether a group is disabled. */
    public function test_a_full_operator_keeps_the_richer_group_list(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            '*/api/groups/simple' => Http::response(['groups' => [['id' => 9, 'name' => 'wrong']]], 200),
            '*/api/groups' => Http::response(['groups' => [['id' => 1, 'name' => 'General', 'is_disabled' => true]]], 200),
        ]);

        $locations = app(PanelAdapterFactory::class)->make($this->panel())->listLocations();

        $this->assertSame('1', $locations[0]->ref);
        $this->assertFalse($locations[0]->enabled, 'is_disabled only exists on the full listing');
    }

    /** A panel that is broken for every account still fails as itself, not as a permission problem. */
    public function test_a_panel_that_refuses_both_listings_is_not_healthy(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt'], 200),
            '*/api/groups/simple' => Http::response(['detail' => 'Permission denied: groups.read'], 403),
            '*/api/groups' => Http::response(['detail' => 'Permission denied: groups.read'], 403),
        ]);

        $health = app(PanelAdapterFactory::class)->make($this->panel())->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('Permission denied', (string) $health->error);
    }

    // ── the explanation ─────────────────────────────────────────────────

    /**
     * The incident, as one assertion: a permission refusal must not be reported as a wrong address.
     */
    public function test_a_permission_refusal_names_the_scope_and_blames_the_panel_account(): void
    {
        $said = PanelFailure::explain(new RuntimeException(
            'PasarGuard listLocations failed (HTTP 403): {"detail":"Permission denied: groups.read"}',
        ));

        $this->assertStringContainsString('groups.read', $said, 'the operator has to know WHICH permission');
        $this->assertStringContainsString('اجازه', $said);
        // The old advice — «check the address and credentials» — is precisely what must not be said
        // here, because both were already correct.
        $this->assertStringNotContainsString('اطلاعات ورود را در همین صفحه دوباره وارد کنید', $said);
    }

    public function test_each_cause_gets_the_advice_that_fits_it(): void
    {
        $this->assertStringContainsString(
            'اطلاعات ورود پنل پذیرفته نشد',
            PanelFailure::explain(new RuntimeException('Marzban auth failed (HTTP 401): Unauthorized')),
        );
        $this->assertStringContainsString(
            'لینک اشتراک',
            PanelFailure::explain(new RuntimeException('PasarGuard listLocations failed (HTTP 404): Not Found')),
        );
        $this->assertStringContainsString(
            'SSL',
            PanelFailure::explain(new RuntimeException('cURL error 60: SSL certificate problem')),
        );
    }

    /** Something nobody has seen before keeps the panel's own words rather than a comfortable guess. */
    public function test_an_unrecognised_failure_is_passed_through_verbatim(): void
    {
        $said = PanelFailure::explain(new RuntimeException('teapot exploded'));

        $this->assertStringContainsString('teapot exploded', $said);
    }

    private function panel(): Panel
    {
        $tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)),
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id,
            'type' => 'pasarguard',
            'name' => 'VIP',
            'base_url' => 'https://panel.example.com',
            'username' => 'admin',
            'password' => 'secret',
            'status' => 'active',
        ]);
    }
}
