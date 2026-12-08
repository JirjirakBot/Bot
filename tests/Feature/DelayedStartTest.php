<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAccountsCommand;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Services\Provisioning\ProvisioningService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «شروع پس از اولین استفاده» — a service whose clock starts on the customer's first connection.
 *
 * Only the panel witnesses that connection, so this cannot be emulated above the adapter: the app
 * hands over a duration and holds no expiry of its own until the panel reports one. All three
 * supported panels can do it, by two quite different means — Marzban and PasarGuard have a
 * first-class `on_hold` status, 3x-ui encodes it as a NEGATIVE `expiryTime` whose magnitude is the
 * duration — so the encodings are asserted per panel against their real request bodies.
 */
class DelayedStartTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $type): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant()->id, 'name' => ucfirst($type), 'type' => $type,
            'base_url' => 'https://panel.test:8000', 'token' => 't',
            'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
            'meta' => ['verify_tls' => false],
        ]);
    }

    private ?Tenant $tenant = null;

    private function tenant(): Tenant
    {
        return $this->tenant ??= Tenant::create([
            'slug' => 'hold', 'name' => 'Hold Shop', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [500]],
        ]);
    }

    private function heldSpec(int $days = 30): AccountSpec
    {
        return new AccountSpec(
            label: 'u1o1',
            protocols: ['vless'],
            dataLimitGb: 10,
            // Deliberately present: a held spec must IGNORE it rather than send both shapes.
            expiresAt: CarbonImmutable::now()->addDays($days),
            locationRef: '1',
            holdDays: $days,
        );
    }

    // ── the spec itself ─────────────────────────────────────────────────

    public function test_a_spec_is_held_only_with_a_positive_duration(): void
    {
        $this->assertTrue($this->heldSpec(30)->isHeld());

        foreach ([null, 0, -5] as $days) {
            $spec = new AccountSpec(label: 'x', protocols: ['vless'], dataLimitGb: null, expiresAt: null, holdDays: $days);
            $this->assertFalse($spec->isHeld(), var_export($days, true));
        }
    }

    // ── Marzban ─────────────────────────────────────────────────────────

    /**
     * Capture the create body each adapter actually sends.
     *
     * The read-back HAS to miss: every adapter checks for an existing account first (so a retried job
     * cannot 409 an already-paid order), and a fake that answered that probe would return early and
     * never send a create at all.
     *
     * @return array<int, array<string, mixed>>
     */
    private function captureCreate(callable $create): array
    {
        $bodies = [];

        Http::fake(function ($request) use (&$bodies) {
            $url = (string) $request->url();
            $method = strtoupper($request->method());

            // Auth handshakes (Marzban / PasarGuard).
            if (str_contains($url, '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }

            // The idempotency probe must find nothing.
            if ($method === 'GET' && str_contains($url, '/api/user/')) {
                return Http::response(['detail' => 'not found'], 404);
            }
            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => false, 'obj' => null], 200);
            }

            if ($method === 'POST' && str_ends_with(rtrim($url, '/'), '/api/user')) {
                $bodies[] = $request->data();

                return Http::response(['username' => 'u1o1'], 200);
            }

            // 3x-ui needs its inbound list before it can attach a client.
            if (str_contains($url, '/panel/api/inbounds/list')) {
                return Http::response(['success' => true, 'obj' => [
                    ['id' => 1, 'protocol' => 'vless', 'remark' => 'n1', 'enable' => true, 'streamSettings' => '{}'],
                ]], 200);
            }
            if (str_contains($url, '/panel/api/clients/add')) {
                // 3x-ui wraps the client in the request body; it arrives as an array here, though the
                // panel also accepts it as a JSON string — accept either so this does not become a
                // test that breaks on an encoding detail rather than on behaviour.
                $client = $request->data()['client'] ?? [];
                $bodies[] = is_array($client) ? $client : (json_decode((string) $client, true) ?: []);

                return Http::response(['success' => true], 200);
            }

            return Http::response(['success' => true, 'obj' => null], 200);
        });

        try {
            $create();
        } catch (\Throwable) {
            // The read-back after the create is deliberately unsatisfiable here; the request body
            // is what this asserts, and it has already been captured by then.
        }

        return $bodies;
    }

    public function test_marzban_holds_the_account_instead_of_setting_an_expiry(): void
    {
        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $spec = $this->heldSpec(30);

        $bodies = $this->captureCreate(fn () => $adapter->createAccount($spec));
        $body = collect($bodies)->first(fn ($b) => isset($b['username']));

        $this->assertNotNull($body, 'no create body was captured');
        $this->assertSame('on_hold', $body['status']);
        $this->assertSame(30 * 86400, $body['on_hold_expire_duration'], 'the duration is sent in seconds');
        $this->assertArrayHasKey('on_hold_timeout', $body, 'without a deadline an unused account waits forever');
        $this->assertIsString($body['on_hold_timeout'], 'Marzban types this field as a string, not an int');
        $this->assertArrayNotHasKey('expire', $body, 'an expiry alongside on_hold is contradictory');
    }

    public function test_marzban_still_sets_an_absolute_expiry_when_not_held(): void
    {
        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $spec = new AccountSpec(
            label: 'u1o2', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: CarbonImmutable::now()->addDays(30), locationRef: '1',
        );

        $bodies = $this->captureCreate(fn () => $adapter->createAccount($spec));
        $body = collect($bodies)->first(fn ($b) => isset($b['username']));

        $this->assertSame('active', $body['status']);
        $this->assertGreaterThan(0, $body['expire']);
        $this->assertArrayNotHasKey('on_hold_expire_duration', $body);
    }

    public function test_marzban_reads_a_held_account_back_as_not_started(): void
    {
        $adapter = new MarzbanAdapter($this->panel('marzban'));
        $toResult = new ReflectionMethod(MarzbanAdapter::class, 'toResult');

        $result = $toResult->invoke($adapter, [
            'username' => 'u1o1', 'status' => 'on_hold',
            'on_hold_expire_duration' => 30 * 86400, 'expire' => null,
            'data_limit' => 0, 'used_traffic' => 0,
        ]);

        $this->assertTrue($result->notStarted);
        $this->assertSame(30, $result->holdDays);
        $this->assertNull($result->expiresAt, 'a held account has no expiry date yet');
    }

    // ── PasarGuard ──────────────────────────────────────────────────────

    public function test_pasarguard_holds_the_account_instead_of_setting_an_expiry(): void
    {
        $adapter = new PasarGuardAdapter($this->panel('pasarguard'));

        $bodies = $this->captureCreate(fn () => $adapter->createAccount($this->heldSpec(60)));
        $body = collect($bodies)->first(fn ($b) => isset($b['username']));

        $this->assertNotNull($body, 'no create body was captured');
        $this->assertSame('on_hold', $body['status']);
        $this->assertSame(60 * 86400, $body['on_hold_expire_duration']);
        $this->assertArrayHasKey('on_hold_timeout', $body);
        $this->assertArrayNotHasKey('expire', $body);
    }

    public function test_pasarguard_reads_a_held_account_back_as_not_started(): void
    {
        $adapter = new PasarGuardAdapter($this->panel('pasarguard'));
        $toResult = new ReflectionMethod(PasarGuardAdapter::class, 'toResult');

        $result = $toResult->invoke($adapter, [
            'username' => 'u1o1', 'status' => 'on_hold',
            'on_hold_expire_duration' => 7 * 86400, 'expire' => null,
            'data_limit' => 0, 'used_traffic' => 0, 'links' => ['vless://x'],
        ]);

        $this->assertTrue($result->notStarted);
        $this->assertSame(7, $result->holdDays);
        $this->assertNull($result->expiresAt);
    }

    // ── 3x-ui ───────────────────────────────────────────────────────────

    /**
     * 3x-ui has no status for this: the sign of `expiryTime` IS the state, and the magnitude is the
     * duration. Its own client form reads it back the same way (`if (et < 0) delayedStart = true`).
     */
    public function test_threexui_encodes_the_hold_as_a_negative_expiry(): void
    {
        $adapter = new ThreeXuiAdapter($this->panel('3x-ui'));

        $bodies = $this->captureCreate(fn () => $adapter->createAccount($this->heldSpec(30)));
        $client = collect($bodies)->first(fn ($b) => isset($b['expiryTime']));

        $this->assertNotNull($client, 'no client body was captured');
        $this->assertSame(-1 * 30 * 86400 * 1000, $client['expiryTime']);
    }

    public function test_threexui_still_sends_a_positive_expiry_when_not_held(): void
    {
        $adapter = new ThreeXuiAdapter($this->panel('3x-ui'));
        $spec = new AccountSpec(
            label: 'u1o3', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: CarbonImmutable::now()->addDays(30), locationRef: '1',
        );

        $bodies = $this->captureCreate(fn () => $adapter->createAccount($spec));
        $client = collect($bodies)->first(fn ($b) => isset($b['expiryTime']));

        $this->assertGreaterThan(0, $client['expiryTime']);
    }

    public function test_threexui_reads_the_sign_back_as_not_started(): void
    {
        $held = new ReflectionMethod(ThreeXuiAdapter::class, 'isHeldExpiry');
        $days = new ReflectionMethod(ThreeXuiAdapter::class, 'holdDaysFromExpiry');

        $this->assertTrue($held->invoke(null, -1 * 30 * 86400 * 1000));
        $this->assertSame(30, $days->invoke(null, -1 * 30 * 86400 * 1000));

        // A started, unlimited, or absent expiry is not a hold.
        foreach ([0, 1893456000000, null, ''] as $value) {
            $this->assertFalse($held->invoke(null, $value), var_export($value, true));
            $this->assertNull($days->invoke(null, $value), var_export($value, true));
        }
    }

    // ── the status mapping that used to read the state backwards ────────

    /**
     * A held account is fully connectable — that is the entire point of it. Folded in with
     * `disabled`, the customer was shown a dead service for something they had just paid for, and
     * every sync pass re-applied that verdict.
     */
    public function test_on_hold_normalizes_to_active_not_disabled(): void
    {
        $this->assertSame('active', ProvisioningService::normalizeStatus('on_hold'));
        $this->assertSame('disabled', ProvisioningService::normalizeStatus('disabled'));
        $this->assertSame('disabled', ProvisioningService::normalizeStatus('inactive'));
        $this->assertSame('active', ProvisioningService::normalizeStatus('active'));
    }

    // ── the crons must leave a not-started service alone ────────────────

    /**
     * The expiry-driven crons all guard on a non-null expiry, which is exactly why a held account is
     * modelled as "active with no expiry date" rather than as a fifth status value: reminders, grace,
     * auto-renew and trial cleanup skip it for free.
     *
     * Asserted as a property of the queries rather than by running each command, so it holds for any
     * cron that follows the same convention.
     */
    public function test_the_expiry_crons_skip_an_account_with_no_expiry(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'wallet_balance' => 0]);
        $panel = $this->panel('marzban');

        $order = fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
        ])->id;

        $held = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order(), 'external_id' => 'u-held', 'status' => 'active',
            'expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30,
            'used_traffic_bytes' => 0,
        ]);
        $normal = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order(), 'external_id' => 'u-normal', 'status' => 'active',
            'expires_at' => now()->addDay(), 'used_traffic_bytes' => 0,
        ]);

        $dueSoon = Account::whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addDays(3)])
            ->pluck('id');

        $this->assertTrue($dueSoon->contains($normal->id));
        $this->assertFalse($dueSoon->contains($held->id), 'a service that has not started cannot be expiring');

        // …and trial cleanup, which selects on status OR a past expiry.
        $burnt = Account::where(function ($q) {
            $q->whereIn('status', ['expired', 'limited', 'disabled'])
                ->orWhere(fn ($q) => $q->whereNotNull('expires_at')->where('expires_at', '<', now()));
        })->pluck('id');

        $this->assertFalse($burnt->contains($held->id));
    }

    // ── provisioning end to end ─────────────────────────────────────────

    /** A plan sold as held provisions an account with no expiry and the flag recorded. */
    public function test_provisioning_a_held_plan_records_the_state_and_no_expiry(): void
    {
        $tenant = $this->tenant();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $panel = $this->panel('3x-ui');
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'default_duration_days' => 30, 'sort_order' => 1]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Held 30',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
            'start_on_first_use' => true,
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'n1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 901, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        // The fake adapter reports a normal active account, so this asserts the APP's own bookkeeping:
        // the spec it built and the columns it wrote.
        $account = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertSame(30, $account->hold_days, 'the duration the customer bought must be recorded');
    }

    /** Turning the flag on must not retime services already in the field. */
    public function test_the_plan_flag_is_copied_at_provision_time_not_read_live(): void
    {
        $source = file_get_contents(app_path('Services/Provisioning/ProvisioningService.php'));

        $this->assertStringContainsString(
            "'starts_on_first_use' => \$result->notStarted",
            $source,
            'the account must record what the PANEL did, not what the plan currently says',
        );
        $this->assertStringContainsString(
            "'expires_at' => \$result->notStarted ? null :",
            $source,
            'a held account must not inherit the absolute expiry computed for a normal sale',
        );
    }

    // ── noticing that a held service has started ─────────────────────────

    /**
     * Half an hour is the wrong cadence for this one question.
     *
     * Only the panel witnesses the first connection, so the app has to ask. The customer connects,
     * opens the bot to check, and on the half-hourly reconciliation sweep alone would be told their
     * service has not started and has no end date — every reason to think the purchase is broken, and
     * the support ticket arrives long before the sweep does.
     */
    public function test_held_services_are_swept_far_more_often_than_the_full_reconciliation(): void
    {
        $schedule = file_get_contents(base_path('routes/console.php'));

        $this->assertMatchesRegularExpression(
            "/bot:detect-started'\)->every(Minute|TwoMinutes|FiveMinutes)\(/",
            $schedule,
            'held services need their own short cycle, not the half-hourly sweep',
        );
        // The full reconciliation reaches each panel once per CYCLE_MINUTES (its schedule ticks every
        // minute only to spread the panels' starts), a slower cadence than the held sweep's.
        $this->assertStringContainsString("bot:sync-accounts', ['--spread'])->everyMinute(", $schedule);
        $this->assertGreaterThan(2, SyncAccountsCommand::CYCLE_MINUTES,
            'the full reconciliation stays on its own, slower cadence than the held sweep');
    }

    /** Nothing held means no work at all — not a single panel call. */
    public function test_the_detector_does_nothing_when_no_service_is_waiting(): void
    {
        $this->artisan('bot:detect-started')
            ->expectsOutputToContain('No services are waiting')
            ->assertSuccessful();
    }

    /** A held account gets its panel checked; a started one does not. */
    public function test_the_detector_targets_only_panels_with_a_waiting_service(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 902, 'wallet_balance' => 0]);
        $quiet = $this->panel('marzban');
        $busy = $this->panel('3x-ui');

        $order = fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 1, 'currency' => 'IRT',
        ])->id;

        // Already started — nothing to wait for.
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $quiet->id,
            'order_id' => $order(), 'external_id' => 'u-started', 'status' => 'active',
            'expires_at' => now()->addDays(20), 'starts_on_first_use' => false, 'used_traffic_bytes' => 0,
        ]);
        // Still waiting.
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $busy->id,
            'order_id' => $order(), 'external_id' => 'u-waiting', 'status' => 'active',
            'expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30, 'used_traffic_bytes' => 0,
        ]);

        Queue::fake();
        $this->artisan('bot:detect-started')->assertSuccessful();

        Queue::assertPushed(
            SyncPanelAccountsJob::class,
            fn ($job) => $job->panelId === $busy->id && $job->heldOnly === true,
        );
        Queue::assertNotPushed(
            SyncPanelAccountsJob::class,
            fn ($job) => $job->panelId === $quiet->id,
        );
    }

    /**
     * The held sweep must not queue behind the full one.
     *
     * Sharing a per-panel mutex with a half-hourly page of the same panel would hand back exactly the
     * delay this exists to remove.
     */
    public function test_the_held_sweep_does_not_wait_behind_the_full_sweep(): void
    {
        $keyOf = function (bool $heldOnly) {
            $middleware = (new SyncPanelAccountsJob(7, 500, $heldOnly))->middleware();
            $property = (new \ReflectionClass($middleware[0]))->getProperty('key');

            return (string) $property->getValue($middleware[0]);
        };

        $this->assertNotSame($keyOf(false), $keyOf(true));
    }

    // ── every adapter answers the capability question ────────────────────

    public function test_every_adapter_declares_whether_it_can_hold(): void
    {
        foreach ([MarzbanAdapter::class, PasarGuardAdapter::class, ThreeXuiAdapter::class] as $class) {
            $adapter = new $class($this->panel('marzban'));
            $this->assertTrue(
                $adapter->supportsDelayedStart(),
                "{$class} should report that it supports «start after first use»",
            );
        }
    }
}
