<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\AdminTeamScreen;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Scoped admin access.
 *
 * `branding['admin_ids']` was a flat list and `isAdmin()` an `in_array`, so every admin held every
 * power: adding somebody to answer support tickets also handed them panel credentials, retail
 * pricing, mass wallet credit, broadcast-to-everyone, and the ability to remove the other admins.
 * There was no way to hire help.
 *
 * Two properties matter more than the feature itself. It has to be additive — every tenant already
 * in the database has no `admin_scopes`, and their admins must keep exactly the access they have
 * today. And it has to be un-escapable: a limited admin must not be able to widen their own limits.
 */
class AdminScopeTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 111;

    private const AGENT = 222;

    private function tenant(array $scopes = []): Tenant
    {
        $branding = ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::AGENT]];
        if ($scopes !== []) {
            $branding['admin_scopes'] = $scopes;
        }

        return Tenant::create([
            'slug' => 'scoped', 'name' => 'Scoped', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => $branding,
        ]);
    }

    /**
     * Call a rule wherever it now lives — the handler layer, or the screen it migrated to.
     *
     * The orphan check is private on AdminTeamScreen, and reaching past visibility is right here:
     * it is a pure predicate over the tenant with no way to observe it except by locking a real admin
     * out of the screen that could put them back.
     */
    private function handler(string $method, mixed ...$args): mixed
    {
        $onScreen = ['wouldOrphanAdminManagement' => AdminTeamScreen::class];

        if (isset($onScreen[$method])) {
            $reflected = new ReflectionMethod($onScreen[$method], $method);
            $reflected->setAccessible(true);

            return $reflected->invoke(app($onScreen[$method]), ...$args);
        }

        return (new ReflectionMethod(BotHandlers::class, $method))->invoke(null, ...$args);
    }

    // ── backwards compatibility ─────────────────────────────────────────

    /**
     * The whole migration story: an admin with no scope entry keeps everything.
     *
     * If this ever regresses, every existing tenant's admins lose access on deploy.
     */
    public function test_an_admin_with_no_scope_entry_holds_every_scope(): void
    {
        $tenant = $this->tenant();

        $this->assertSame(
            array_keys(BotHandlers::ADMIN_SCOPES),
            $this->handler('adminScopes', $tenant, self::AGENT),
        );
        $this->assertTrue($this->handler('isFullAdmin', $tenant, self::AGENT));

        foreach (array_keys(BotHandlers::ADMIN_SCOPES) as $scope) {
            $this->assertTrue($this->handler('hasScope', $tenant, self::AGENT, $scope), $scope);
        }
    }

    /** A guard with no scope named still only asks "are you an admin at all?". */
    public function test_an_unscoped_guard_admits_any_admin(): void
    {
        $tenant = $this->tenant(['222' => ['tickets']]);

        $this->assertTrue($this->handler('hasScope', $tenant, self::AGENT, null));
        $this->assertFalse($this->handler('hasScope', $tenant, 999, null), 'a non-admin is still refused');
    }

    // ── narrowing actually narrows ──────────────────────────────────────

    public function test_a_ticket_agent_reaches_tickets_and_nothing_else(): void
    {
        $tenant = $this->tenant(['222' => ['tickets']]);

        $this->assertTrue($this->handler('hasScope', $tenant, self::AGENT, 'tickets'));

        foreach (['finance', 'panels', 'catalog', 'marketing', 'users', 'settings', 'stats'] as $denied) {
            $this->assertFalse($this->handler('hasScope', $tenant, self::AGENT, $denied), $denied);
        }
    }

    public function test_scopes_are_per_admin(): void
    {
        $tenant = $this->tenant(['222' => ['tickets']]);

        $this->assertTrue($this->handler('hasScope', $tenant, self::OWNER, 'finance'));
        $this->assertFalse($this->handler('hasScope', $tenant, self::AGENT, 'finance'));
    }

    /** Junk in the stored list cannot invent a scope that does not exist. */
    public function test_unknown_stored_scopes_are_ignored(): void
    {
        $tenant = $this->tenant(['222' => ['tickets', 'root', 'everything']]);

        $this->assertSame(['tickets'], $this->handler('adminScopes', $tenant, self::AGENT));
        $this->assertFalse($this->handler('isFullAdmin', $tenant, self::AGENT));
    }

    /** Holding every scope explicitly is the same thing as being unrestricted. */
    public function test_listing_every_scope_counts_as_full_access(): void
    {
        $tenant = $this->tenant(['222' => array_keys(BotHandlers::ADMIN_SCOPES)]);

        $this->assertTrue($this->handler('isFullAdmin', $tenant, self::AGENT));
    }

    public function test_a_non_admin_holds_nothing_however_the_scopes_read(): void
    {
        $tenant = $this->tenant(['999' => array_keys(BotHandlers::ADMIN_SCOPES)]);

        $this->assertFalse($this->handler('isFullAdmin', $tenant, 999));
        $this->assertFalse($this->handler('hasScope', $tenant, 999, 'tickets'));
    }

    // ── no self-escalation, no lock-out ─────────────────────────────────

    /** Only unrestricted admins manage admins — otherwise the scopes are decorative. */
    public function test_a_limited_admin_is_not_a_full_admin(): void
    {
        $tenant = $this->tenant(['222' => ['tickets', 'users']]);

        $this->assertTrue($this->handler('isAdmin', $tenant, self::AGENT));
        $this->assertFalse(
            $this->handler('isFullAdmin', $tenant, self::AGENT),
            'a limited admin reaching the admins screen could grant themselves the rest',
        );
    }

    /**
     * Somebody must always be able to hand access back.
     *
     * Narrowing the last unrestricted admin would lock the «ادمین‌ها» screen against everyone,
     * including itself — leaving a database edit as the only way to undo it.
     */
    public function test_the_last_full_admin_cannot_narrow_themselves(): void
    {
        $tenant = $this->tenant(['111' => array_keys(BotHandlers::ADMIN_SCOPES), '222' => ['tickets']]);

        $this->assertTrue(
            $this->handler('wouldOrphanAdminManagement', $tenant, self::OWNER, ['tickets']),
            'the only unrestricted admin must not be allowed to limit themselves',
        );
    }

    /** With a second unrestricted admin present, narrowing the first is fine. */
    public function test_narrowing_is_allowed_while_another_full_admin_remains(): void
    {
        $tenant = $this->tenant(['111' => array_keys(BotHandlers::ADMIN_SCOPES)]);

        // 222 has no entry, so they are unrestricted and can still manage admins.
        $this->assertFalse($this->handler('wouldOrphanAdminManagement', $tenant, self::OWNER, ['tickets']));
    }

    /** Widening to full access is never blocked by the orphan check. */
    public function test_granting_full_access_is_always_allowed(): void
    {
        $tenant = $this->tenant(['111' => ['tickets'], '222' => ['tickets']]);

        $this->assertFalse($this->handler(
            'wouldOrphanAdminManagement',
            $tenant,
            self::OWNER,
            array_keys(BotHandlers::ADMIN_SCOPES),
        ));
    }

    // ── every guarded section names a real scope ─────────────────────────

    /**
     * A typo in a scope name would fail open or closed silently — `hasScope()` compares strings, so
     * `guardAdmin($bot, $tenant, 'setings')` is a section nobody can ever reach.
     */
    public function test_every_guard_names_a_declared_scope(): void
    {
        $files = $this->botSourceFiles();
        $known = array_keys(BotHandlers::ADMIN_SCOPES);
        $bad = [];

        foreach ($files as $file) {
            preg_match_all(
                "/self::guard(?:Admin|Owner)\(\\\$bot, \\\$tenant, '([a-z_]+)'\)/",
                file_get_contents($file),
                $m,
            );
            foreach ($m[1] as $scope) {
                if (! in_array($scope, $known, true)) {
                    $bad[] = basename($file).": {$scope}";
                }
            }
        }

        $this->assertSame([], array_unique($bad), 'guards naming a scope that does not exist: '.implode(', ', $bad));
    }

    /**
     * The sections that move money or expose credentials must be scoped, not left open to any admin.
     * These are the ones a support agent should never reach.
     */
    public function test_the_dangerous_sections_are_scoped(): void
    {
        // Methods migrate to Screens, and the scope moves with them — `guardAdmin($bot, $tenant,
        // 'panels')` becomes `requireAdmin($context, 'panels')`. So this searches by name across the
        // whole bot layer and accepts either form. Keyed to a bare name it would have quietly stopped
        // checking the moment a domain moved, which is how the panel entries got here reading a
        // delegating shim with no scope in it at all.
        $unscoped = [];

        foreach ([
            'UserAdminScreen::askWallet' => 'users',
            'GatewayScreen::askCredentials' => 'finance',
            'PayCardScreen::index' => 'finance',
            'PanelScreen::create' => 'panels',
            'PanelScreen::detail' => 'panels',
            'PanelScreen::delete' => 'panels',
            'NodeScreen::delete' => 'panels',
            'BroadcastScreen::index' => 'marketing',
            'MassCreditScreen::index' => 'finance',
            'MassCreditScreen::confirm' => 'finance',
            'MassZeroScreen::run' => 'finance',
            'BulkPriceScreen::apply' => 'catalog',
            'GbPriceScreen::apply' => 'catalog',
            'BulkCreateScreen::index' => 'catalog',
            'EmergencyScreen::index' => 'settings',
            'RefundScreen::refund' => 'finance',
        ] as $fn => $scope) {
            [$class, $method] = str_contains($fn, '::') ? explode('::', $fn) : [null, $fn];

            $found = false;
            foreach ($this->botSourceFiles() as $file) {
                if ($class !== null && ! str_ends_with($file, "/{$class}.php")) {
                    continue;
                }
                $source = file_get_contents($file);
                $at = strpos($source, "function {$method}(");
                if ($at === false) {
                    continue;
                }
                $found = true;
                if (! str_contains(substr($source, $at, 400), "'{$scope}'")) {
                    $unscoped[] = "{$fn} should be scoped to {$scope}";
                }
            }

            if (! $found) {
                $unscoped[] = "{$fn} has vanished — renamed, or its scope guard lost?";
            }
        }

        $this->assertSame([], $unscoped, implode("\n", $unscoped));
    }

    /** Managing admins is guarded by the stricter check, everywhere. */
    public function test_admin_management_requires_full_access(): void
    {
        // Named by class::method, and matching EITHER spelling: `guardFullAdmin($bot, $tenant)` on
        // the handler layer or `requireFullAdmin($context)` on a screen. Keyed to the bare names it
        // read a delegating shim after the migration and asserted that a three-line forwarder
        // contained the word — which no shim ever will, and which proves nothing about the code that
        // actually decides.
        foreach ([
            'AdminTeamScreen::index', 'AdminTeamScreen::create', 'AdminTeamScreen::remove',
            'AdminTeamScreen::confirmRemove', 'AdminTeamScreen::scopes', 'AdminTeamScreen::toggleScope',
            'AdminTeamScreen::grantAll',
        ] as $fn) {
            $body = (string) $this->botMethodBody($fn);
            $this->assertMatchesRegularExpression(
                '/guardFullAdmin|requireFullAdmin/',
                $body,
                "{$fn}() must require full access, or a limited admin can widen their own scopes",
            );
        }
    }
}
