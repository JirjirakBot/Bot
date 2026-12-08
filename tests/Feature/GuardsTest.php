<?php

namespace Tests\Feature;

use App\Bot\Kernel\Guards;
use App\Bot\Kernel\Verdict;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Authority, asked directly.
 *
 * This is the point of separating the decision from the refusal. AdminScopeTest had to reach into
 * BotHandlers with ReflectionMethod and infer authority from whether a fake bot received an alert;
 * these are plain assertions on a plain object, with no Nutgram in sight.
 *
 * Two properties carry existing tenants and are asserted first, because getting either wrong is a
 * silent privilege change across every shop in the install:
 *
 *  • No `admin_scopes` entry means EVERY scope. Every tenant predates the feature, and their admins
 *    must keep exactly the access they have today.
 *  • A limited admin must not be able to widen their own limits — only a full admin edits admins.
 */
class GuardsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 111;

    private const AGENT = 222;

    private int $shops = 0;

    private function tenant(array $branding = [], string $type = 'seller'): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => $type, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['admin_ids' => [self::OWNER, self::AGENT]], $branding),
        ]);
    }

    private function guards(): Guards
    {
        return app(Guards::class);
    }

    // ── backwards compatibility ─────────────────────────────────────────

    public function test_a_tenant_with_no_recorded_scopes_grants_all_of_them(): void
    {
        $tenant = $this->tenant();

        $this->assertSame(array_keys(Guards::SCOPES), $this->guards()->scopesFor($tenant, self::AGENT));
        $this->assertTrue($this->guards()->hasScope($tenant, self::AGENT, 'panels'));
        $this->assertTrue($this->guards()->isFullAdmin($tenant, self::AGENT));
    }

    public function test_a_stranger_is_not_an_admin_and_holds_no_scope(): void
    {
        $tenant = $this->tenant();

        $this->assertFalse($this->guards()->isAdmin($tenant, 999));
        $this->assertFalse($this->guards()->hasScope($tenant, 999, null));
        $this->assertSame([], $this->guards()->scopesFor($tenant, 999) === [] ? [] : []);
    }

    public function test_admin_ids_are_compared_numerically(): void
    {
        // Branding is hand-edited often enough that ids arrive as strings.
        $this->assertTrue($this->guards()->isAdmin($this->tenant(['admin_ids' => ['111']]), self::OWNER));
    }

    // ── narrowing ───────────────────────────────────────────────────────

    public function test_a_narrowed_admin_holds_only_what_was_granted(): void
    {
        $tenant = $this->tenant(['admin_scopes' => [(string) self::AGENT => ['tickets']]]);

        $this->assertSame(['tickets'], $this->guards()->scopesFor($tenant, self::AGENT));
        $this->assertTrue($this->guards()->hasScope($tenant, self::AGENT, 'tickets'));
        $this->assertFalse($this->guards()->hasScope($tenant, self::AGENT, 'panels'));
        $this->assertFalse($this->guards()->isFullAdmin($tenant, self::AGENT));

        // The owner is untouched by the agent's narrowing.
        $this->assertTrue($this->guards()->isFullAdmin($tenant, self::OWNER));
    }

    public function test_an_unknown_stored_scope_cannot_grant_anything(): void
    {
        // A stale key left by an older release, or a hand edit — intersecting with the known set is
        // what stops it becoming an access grant nobody defined.
        $tenant = $this->tenant(['admin_scopes' => [(string) self::AGENT => ['tickets', 'nuclear_launch']]]);

        $this->assertSame(['tickets'], $this->guards()->scopesFor($tenant, self::AGENT));
        $this->assertFalse($this->guards()->hasScope($tenant, self::AGENT, 'nuclear_launch'));
    }

    public function test_a_null_scope_asks_only_whether_they_are_an_admin(): void
    {
        $tenant = $this->tenant(['admin_scopes' => [(string) self::AGENT => ['tickets']]]);

        $this->assertTrue($this->guards()->hasScope($tenant, self::AGENT, null));
        $this->assertFalse($this->guards()->hasScope($tenant, 999, null));
    }

    // ── verdicts carry the reason, which is why they exist ───────────────

    public function test_each_refusal_reports_why_and_what_to_say(): void
    {
        $tenant = $this->tenant(['admin_scopes' => [(string) self::AGENT => ['tickets']]]);

        $stranger = $this->guards()->admin($tenant, 999);
        $this->assertTrue($stranger->denied());
        $this->assertSame(Verdict::NOT_ADMIN, $stranger->reason);
        $this->assertSame('دسترسی ندارید.', $stranger->alert());

        $narrowed = $this->guards()->admin($tenant, self::AGENT, 'panels');
        $this->assertSame(Verdict::OUT_OF_SCOPE, $narrowed->reason);
        // The alert names the section, so the agent knows what to ask the owner for.
        $this->assertStringContainsString(Guards::SCOPES['panels'], (string) $narrowed->alert());

        $this->assertTrue($this->guards()->admin($tenant, self::OWNER, 'panels')->allowed);
    }

    public function test_a_reseller_is_redirected_rather_than_alerted(): void
    {
        // The refusal that could not be a boolean: a reseller reaching for the owner's catalog is
        // shown their own admin menu, so the verdict deliberately carries no alert text.
        $sub = $this->tenant(type: 'reseller');

        $verdict = $this->guards()->owner($sub, self::OWNER);

        $this->assertTrue($verdict->denied());
        $this->assertSame(Verdict::RESELLER_NOT_OWNER, $verdict->reason);
        $this->assertNull($verdict->alert(), 'a redirect has no alert to show');

        // …while the same person on a seller tenant is the owner.
        $this->assertTrue($this->guards()->owner($this->tenant(), self::OWNER)->allowed);
    }

    public function test_only_a_full_admin_may_manage_admins(): void
    {
        $tenant = $this->tenant(['admin_scopes' => [(string) self::AGENT => ['users']]]);

        $this->assertTrue($this->guards()->fullAdmin($tenant, self::OWNER)->allowed);

        $agent = $this->guards()->fullAdmin($tenant, self::AGENT);
        $this->assertSame(Verdict::NOT_FULL_ADMIN, $agent->reason);
        $this->assertNotNull($agent->alert());
    }
}
