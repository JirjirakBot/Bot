<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Alireza\AlirezaAdapter;
use App\Panels\Data\AccountSpec;
use App\Panels\Hiddify\HiddifyAdapter;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\Marzneshin\MarzneshinAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\Rebecca\RebeccaAdapter;
use App\Panels\Sui\SuiAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Panels\VpnUi\VpnUiAdapter;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ResetStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «نوع ریست حجم» — a plan's cap refills on a cycle, run by the panel.
 *
 * Adapter halves assert the body each panel is actually sent (HTTP fakes, not the adapter agreeing with
 * itself); the bot halves assert the picker only offers what the plan's servers can run.
 */
class PlanResetStrategyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7171;

    private ?Tenant $tenant = null;

    private function tenant(): Tenant
    {
        return $this->tenant ??= Tenant::create([
            'slug' => 'prs'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PRS', 'bot_username' => 'prsbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function panel(string $type, ?Tenant $tenant = null): Panel
    {
        return Panel::create([
            'tenant_id' => ($tenant ?? $this->tenant())->id, 'name' => ucfirst($type).random_int(1, 999), 'type' => $type,
            'base_url' => 'https://panel.test:8000', 'token' => '8e5f1a2b-3c4d-5e6f-7a8b-9c0d1e2f3a4b',
            'username' => 'admin', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
            'meta' => ['verify_tls' => false, 'proxy_path' => 'aBcD1234'],
        ]);
    }

    private function spec(?string $reset): AccountSpec
    {
        return new AccountSpec(
            label: 'u1o9', protocols: ['vless'], dataLimitGb: 50,
            expiresAt: CarbonImmutable::now()->addDays(90), locationRef: '1', resetStrategy: $reset,
        );
    }

    /**
     * Every write body the adapter sent while creating. Every read misses, so no adapter can adopt an
     * existing user and skip the create.
     *
     * @return list<array<string,mixed>>
     */
    private function captureCreate(callable $create): array
    {
        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            $url = (string) $request->url();
            $method = strtoupper($request->method());
            if (str_contains($url, '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }
            if (str_contains($url, '/panel/api/inbounds/list')) {
                return Http::response(['success' => true, 'obj' => [
                    ['id' => 1, 'protocol' => 'vless', 'remark' => 'n1', 'enable' => true, 'streamSettings' => '{}'],
                ]], 200);
            }
            if (str_contains($url, '/panel/api/clients/add')) {
                $client = $request->data()['client'] ?? [];
                $bodies[] = is_array($client) ? $client : (json_decode((string) $client, true) ?: []);

                return Http::response(['success' => true], 200);
            }
            // Marzban resolves the location's inbound tag to its protocol before attaching the user.
            if ($method === 'GET' && str_ends_with($url, '/api/inbounds')) {
                return Http::response(['vless' => [['tag' => '1', 'protocol' => 'vless', 'network' => 'tcp', 'tls' => 'none']]], 200);
            }
            if ($method === 'GET') {
                return str_contains($url, '/panel/api/clients/get/')
                    ? Http::response(['success' => false, 'obj' => null], 200)
                    : Http::response(['detail' => 'not found'], 404);
            }
            $bodies[] = $request->data();

            return Http::response(['success' => true], 200);
        });

        try {
            $create();
        } catch (\Throwable) {
            // The read-back after the create cannot be satisfied here; the body is what is asserted.
        }

        return $bodies;
    }

    /** @return array<string,mixed>|null the first body carrying this key */
    private function bodyWith(array $bodies, string $key): ?array
    {
        return collect($bodies)->first(fn ($b) => is_array($b) && array_key_exists($key, $b));
    }

    // ── adapters ─────────────────────────────────────────────────────────────────────────────

    public function test_the_marzban_lineage_sends_the_cycle_as_data_limit_reset_strategy(): void
    {
        foreach (['marzban' => MarzbanAdapter::class, 'pasarguard' => PasarGuardAdapter::class, 'rebecca' => RebeccaAdapter::class, 'marzneshin' => MarzneshinAdapter::class] as $type => $class) {
            $adapter = new $class($this->panel($type));
            $body = $this->bodyWith($this->captureCreate(fn () => $adapter->createAccount($this->spec('month'))), 'data_limit_reset_strategy');

            $this->assertNotNull($body, "{$type}: no create body carried the strategy");
            $this->assertSame('month', $body['data_limit_reset_strategy'], $type);
        }
    }

    public function test_a_yearly_cycle_passes_through_on_marzban(): void
    {
        $body = $this->bodyWith($this->captureCreate(fn () => (new MarzbanAdapter($this->panel('marzban')))->createAccount($this->spec('year'))), 'data_limit_reset_strategy');

        $this->assertSame('year', $body['data_limit_reset_strategy'] ?? null);
    }

    public function test_a_plan_without_a_cycle_leaves_marzbans_payload_as_it_was(): void
    {
        $bodies = $this->captureCreate(fn () => (new MarzbanAdapter($this->panel('marzban')))->createAccount($this->spec(null)));

        $this->assertNotNull($this->bodyWith($bodies, 'username'), 'precondition: the create was sent');
        $this->assertNull($this->bodyWith($bodies, 'data_limit_reset_strategy'));
    }

    public function test_marzneshin_and_rebecca_still_say_no_reset_for_a_plain_plan(): void
    {
        foreach (['rebecca' => RebeccaAdapter::class, 'marzneshin' => MarzneshinAdapter::class] as $type => $class) {
            $body = $this->bodyWith($this->captureCreate(fn () => (new $class($this->panel($type)))->createAccount($this->spec(null))), 'data_limit_reset_strategy');
            $this->assertSame('no_reset', $body['data_limit_reset_strategy'] ?? null, $type);
        }
    }

    public function test_hiddify_maps_the_cycle_onto_its_mode(): void
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('hiddify'));
        $this->assertInstanceOf(HiddifyAdapter::class, $adapter);

        $body = $this->bodyWith($this->captureCreate(fn () => $adapter->createAccount($this->spec('week'))), 'mode');
        $this->assertSame('weekly', $body['mode'] ?? null);

        // Hiddify has no yearly cycle: it is not sent as something the panel would reject.
        $body = $this->bodyWith($this->captureCreate(fn () => $adapter->createAccount($this->spec('year'))), 'mode');
        $this->assertSame('no_reset', $body['mode'] ?? null);
    }

    public function test_threexui_sets_the_per_client_traffic_reset_not_the_auto_renew_field(): void
    {
        $adapter = new ThreeXuiAdapter($this->panel('3x-ui'));

        $client = $this->bodyWith($this->captureCreate(fn () => $adapter->createAccount($this->spec('day'))), 'expiryTime');

        $this->assertSame('daily', $client['trafficReset'] ?? null);
        $this->assertArrayNotHasKey('reset', $client, '`reset` is auto-RENEW — it would hand out free time');

        $plain = $this->bodyWith($this->captureCreate(fn () => $adapter->createAccount($this->spec(null))), 'expiryTime');
        $this->assertArrayNotHasKey('trafficReset', $plain);
    }

    public function test_the_panels_without_a_cycle_say_so(): void
    {
        foreach (['alireza' => AlirezaAdapter::class, 's-ui' => SuiAdapter::class, 'vpn-ui' => VpnUiAdapter::class] as $type => $class) {
            $this->assertSame([], (new $class($this->panel($type)))->supportedResetStrategies(), $type);
        }
        $this->assertSame(['day', 'week', 'month'], (new ThreeXuiAdapter($this->panel('3x-ui')))->supportedResetStrategies());
    }

    /** Renewal: Marzneshin's read-modify-write carries the panel's cycle forward on an extend. */
    public function test_a_marzneshin_renewal_keeps_the_cycle(): void
    {
        $puts = [];
        Http::fake(function ($request) use (&$puts) {
            $url = (string) $request->url();
            if (str_contains($url, '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }
            if (strtoupper($request->method()) === 'PUT') {
                $puts[] = $request->data();
            }

            return Http::response([
                'username' => 'u1o9', 'service_ids' => [1], 'data_limit' => 50 * 1073741824,
                'data_limit_reset_strategy' => 'month', 'expire_strategy' => 'fixed_date',
                'expire_date' => now()->addDays(10)->toIso8601String(), 'used_traffic' => 0,
                'enabled' => true, 'is_active' => true,
            ], 200);
        });

        try {
            (new MarzneshinAdapter($this->panel('marzneshin')))->extend('u1o9', now()->addDays(40));
        } catch (\Throwable) {
            // read-back shape is not the point
        }

        $this->assertNotEmpty($puts);
        $this->assertSame('month', $puts[0]['data_limit_reset_strategy'] ?? null);
    }

    /** Renewal on Marzban is a partial PUT — it never names the strategy, so the panel keeps its own. */
    public function test_a_marzban_renewal_does_not_touch_the_cycle(): void
    {
        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            if (str_contains((string) $request->url(), '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }
            if (strtoupper($request->method()) === 'PUT') {
                $bodies[] = $request->data();
            }

            return Http::response(['username' => 'u1o9', 'status' => 'active', 'data_limit' => 0, 'used_traffic' => 0, 'expire' => now()->addDays(40)->timestamp, 'data_limit_reset_strategy' => 'month'], 200);
        });

        (new MarzbanAdapter($this->panel('marzban')))->extend('u1o9', now()->addDays(40));

        $this->assertNotEmpty($bodies);
        $this->assertArrayNotHasKey('data_limit_reset_strategy', $bodies[0]);
    }

    // ── provisioning ─────────────────────────────────────────────────────────────────────────

    public function test_provisioning_hands_the_plans_cycle_to_the_adapter(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$createdSpecs = [];
        [$plan, $location] = $this->plan($this->panel('marzban'), ['data_reset' => 'month']);
        $buyer = BotUser::create(['tenant_id' => $this->tenant()->id, 'telegram_id' => 8001, 'first_name' => 'B']);
        $order = Order::create([
            'tenant_id' => $this->tenant()->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        app(ProvisioningService::class)->provision($order);

        $this->assertNotEmpty(FakePanelAdapter::$createdSpecs);
        $this->assertSame('month', end(FakePanelAdapter::$createdSpecs)->resetStrategy);
    }

    /**
     * A renewal sold on ANOTHER plan re-tells the panel the cycle. Extend carries the panel's own
     * value forward, so without this a «ماهانه» customer renewing onto a plain plan kept a free
     * monthly refill, and the reverse never got the refills the new plan sells.
     */
    public function test_a_renewal_onto_a_plan_without_a_cycle_switches_the_panels_off(): void
    {
        [$account] = $this->provisionedOn(['data_reset' => 'month']);
        $this->assertSame('month', $account->meta['data_reset'] ?? null, 'the build stamps the cycle it asked for');

        [$plain] = $this->plan($account->panel, ['name' => 'ساده']);
        $this->renewOn($account, $plain);

        $this->assertSame([[$account->external_id, null]], FakePanelAdapter::$resetStrategyWrites);
        $this->assertArrayNotHasKey('data_reset', $account->fresh()->meta ?? []);
    }

    public function test_a_renewal_onto_a_plan_with_a_cycle_switches_it_on(): void
    {
        [$account] = $this->provisionedOn([]);
        [$weekly] = $this->plan($account->panel, ['name' => 'هفتگی', 'data_reset' => 'week']);

        $this->renewOn($account, $weekly);

        $this->assertSame([[$account->external_id, 'week']], FakePanelAdapter::$resetStrategyWrites);
        $this->assertSame('week', $account->fresh()->meta['data_reset'] ?? null);
    }

    public function test_a_renewal_on_the_same_cycle_does_not_write_it(): void
    {
        [$account, $plan] = $this->provisionedOn(['data_reset' => 'month']);

        $this->renewOn($account, $plan);

        $this->assertSame([], FakePanelAdapter::$resetStrategyWrites);
        $this->assertSame('month', $account->fresh()->meta['data_reset'] ?? null);
    }

    public function test_a_move_carries_the_accounts_cycle_not_the_original_plans(): void
    {
        [$account, $plan] = $this->provisionedOn(['data_reset' => 'month']);
        [$plain] = $this->plan($account->panel, ['name' => 'ساده']);
        $this->renewOn($account, $plain);   // the service now runs without a cycle
        FakePanelAdapter::$createdSpecs = [];

        [, $target] = $this->plan($this->panel('marzban'), ['name' => 'مقصد']);
        $move = Order::create([
            'tenant_id' => $this->tenant()->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $target->id],
        ]);
        app(ProvisioningService::class)->migrate($move);

        $this->assertNull(end(FakePanelAdapter::$createdSpecs)->resetStrategy);
    }

    /** Marzban lineage: one partial PUT naming only the strategy. */
    public function test_marzban_sets_a_live_users_cycle_with_a_partial_put(): void
    {
        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            if (str_contains((string) $request->url(), '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }
            if (strtoupper($request->method()) === 'PUT') {
                $bodies[] = $request->data();
            }

            return Http::response(['username' => 'u1o9'], 200);
        });

        (new MarzbanAdapter($this->panel('marzban')))->setResetStrategy('u1o9', null);
        (new MarzbanAdapter($this->panel('marzban')))->setResetStrategy('u1o9', 'week');

        $this->assertSame([['data_limit_reset_strategy' => 'no_reset'], ['data_limit_reset_strategy' => 'week']], $bodies);
    }

    /** Hiddify has no yearly cycle: asked for one, it writes nothing rather than a value it rejects. */
    public function test_hiddify_sets_mode_and_refuses_a_cycle_it_cannot_run(): void
    {
        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            if (strtoupper($request->method()) === 'PATCH') {
                $bodies[] = $request->data();
            }

            return Http::response(['uuid' => 'u1o9'], 200);
        });

        $adapter = new HiddifyAdapter($this->panel('hiddify'));
        $adapter->setResetStrategy('u1o9', 'month');
        $adapter->setResetStrategy('u1o9', 'year');

        $this->assertSame([['mode' => 'monthly']], $bodies);
    }

    // ── the picker ───────────────────────────────────────────────────────────────────────────

    public function test_the_picker_offers_only_what_every_server_of_the_plan_runs(): void
    {
        [$plan] = $this->plan($this->panel('hiddify'));

        $body = $this->tap('pdreset:'.$plan->id);

        $this->assertStringContainsString("pdresetset:{$plan->id}:month", $body);
        $this->assertStringNotContainsString("pdresetset:{$plan->id}:year", $body, 'Hiddify has no yearly cycle');
        $this->assertStringContainsString("pdresetset:{$plan->id}:no_reset", $body);
    }

    public function test_a_plan_on_a_panel_with_no_cycle_is_told_so(): void
    {
        [$plan] = $this->plan($this->panel('alireza'));

        $body = $this->tap('pdreset:'.$plan->id);

        $this->assertStringContainsString('پشتیبانی نمی‌کنند', $body);
        $this->assertStringNotContainsString("pdresetset:{$plan->id}:month", $body);
    }

    public function test_setting_a_cycle_saves_it_and_the_card_shows_it(): void
    {
        [$plan] = $this->plan($this->panel('marzban'));

        $this->tap("pdresetset:{$plan->id}:month");

        $this->assertSame('month', $plan->fresh()->data_reset);
        $this->assertStringContainsString('ریست حجم: '.ResetStrategy::LABELS['month'], $this->tap('aplan:'.$plan->id));

        $this->tap("pdresetset:{$plan->id}:no_reset");
        $this->assertNull($plan->fresh()->data_reset);
    }

    public function test_a_stale_or_forged_cycle_the_servers_cannot_run_is_refused(): void
    {
        [$plan] = $this->plan($this->panel('hiddify'));

        $body = $this->tap("pdresetset:{$plan->id}:year");
        $this->tap("pdresetset:{$plan->id}:bogus");

        $this->assertNull($plan->fresh()->data_reset);
        $this->assertStringContainsString('چیزی تغییر نکرد', $body);
    }

    public function test_another_shops_plan_cannot_be_changed(): void
    {
        $other = Tenant::create(['slug' => 'o'.uniqid(), 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        [$foreign] = $this->plan($this->panel('marzban', $other), [], $other);

        $this->tap("pdresetset:{$foreign->id}:month");

        $this->assertNull($foreign->fresh()->data_reset);
    }

    public function test_the_card_names_a_server_that_will_not_honour_the_cycle(): void
    {
        [$plan] = $this->plan($this->panel('marzban'), ['data_reset' => 'month']);
        $alireza = $this->panel('alireza');
        $loc = Location::create(['tenant_id' => $this->tenant()->id, 'panel_id' => $alireza->id, 'name' => 'X', 'external_ref' => '2', 'sale_enabled' => true]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);

        $this->assertStringContainsString('روی '.$alireza->name.' اعمال نمی‌شود', $this->tap('aplan:'.$plan->id));
    }

    // ── the create wizard ────────────────────────────────────────────────────────────────────

    public function test_the_wizard_asks_for_the_cycle_after_the_device_limit_and_saves_it(): void
    {
        $panel = $this->panel('marzban');
        $category = Category::create(['tenant_id' => $this->tenant()->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->admin()->update(['meta' => [
            'awaiting' => 'planiplimit',
            'plan_wizard' => ['panel_id' => $panel->id, 'category_id' => $category->id, 'name' => 'سه‌ماهه ریست‌دار', 'duration' => 90, 'gb' => 50],
        ]]);

        $step = $this->say('1');
        $this->assertStringContainsString('pwreset:month', $step);
        $this->assertStringContainsString('pwreset:year', $step);

        $this->tap('pwreset:month');
        $this->assertSame('planprice', $this->admin()->fresh()->meta['awaiting'] ?? null, 'on to the price');
        $this->say('150000');

        $plan = Plan::where('name', 'سه‌ماهه ریست‌دار')->first();
        $this->assertNotNull($plan);
        $this->assertSame('month', $plan->data_reset);
    }

    public function test_typing_at_the_cycle_step_shows_the_buttons_again(): void
    {
        $panel = $this->panel('marzban');
        $category = Category::create(['tenant_id' => $this->tenant()->id, 'name' => 'م', 'is_visible' => true]);
        $this->admin()->update(['meta' => [
            'awaiting' => 'planiplimit',
            'plan_wizard' => ['panel_id' => $panel->id, 'category_id' => $category->id, 'name' => 'x', 'duration' => 30, 'gb' => 10],
        ]]);
        $this->say('1');
        $this->assertSame('planreset', $this->admin()->fresh()->meta['awaiting'] ?? null);

        $again = $this->say('ماهانه');

        $this->assertStringContainsString('pwreset:month', $again);
        $this->assertSame('planreset', $this->admin()->fresh()->meta['awaiting'] ?? null);
        $this->assertSame(0, Plan::where('name', 'x')->count());
    }

    public function test_an_unlimited_plan_skips_the_cycle_step(): void
    {
        $panel = $this->panel('marzban');
        $category = Category::create(['tenant_id' => $this->tenant()->id, 'name' => 'ن', 'is_visible' => true]);
        $this->admin()->update(['meta' => [
            'awaiting' => 'planiplimit',
            'plan_wizard' => ['panel_id' => $panel->id, 'category_id' => $category->id, 'name' => 'نامحدود', 'duration' => 30, 'gb' => 0],
        ]]);

        $this->assertStringNotContainsString('pwreset:', $this->say('0'));
        $this->assertSame('planprice', $this->admin()->fresh()->meta['awaiting'] ?? null);
    }

    public function test_a_reset_button_from_a_finished_wizard_is_refused(): void
    {
        $this->admin()->update(['meta' => []]);

        $this->assertStringContainsString('دیگر معتبر نیست', $this->tap('pwreset:month'));
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    /** @return array{0:Plan,1:Location} */
    private function plan(Panel $panel, array $attrs = [], ?Tenant $tenant = null): array
    {
        $tenant ??= $this->tenant();
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => '1m'], ['is_visible' => true]);
        $location = Location::firstOrCreate(['panel_id' => $panel->id, 'external_ref' => '1'], ['tenant_id' => $tenant->id, 'name' => 'L', 'sale_enabled' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۵۰ گیگ',
            'duration_days' => 90, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return [$plan, $location];
    }

    /** @return array{0:Account,1:Plan} a service built on a fresh plan with these attributes */
    private function provisionedOn(array $planAttrs): array
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$resetStrategyWrites = [];
        [$plan, $location] = $this->plan($this->panel('marzban'), $planAttrs);
        $buyer = BotUser::firstOrCreate(['tenant_id' => $this->tenant()->id, 'telegram_id' => 8002], ['first_name' => 'B']);
        $order = Order::create([
            'tenant_id' => $this->tenant()->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        return [app(ProvisioningService::class)->provision($order), $plan];
    }

    private function renewOn(Account $account, Plan $plan): void
    {
        $renew = Order::create([
            'tenant_id' => $this->tenant()->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        app(ProvisioningService::class)->renew($renew);
    }

    private function admin(): BotUser
    {
        return BotUser::firstOrCreate(['tenant_id' => $this->tenant()->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);
    }

    private function dispatch(array $payload): string
    {
        $this->admin();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant()->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(string $text): string
    {
        return $this->dispatch(['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }
}
