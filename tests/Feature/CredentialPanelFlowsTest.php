<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\AdminServiceScreen;
use App\Bot\Screens\CustomServiceScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PanelNodeSyncService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\ResellerPurchaseService;
use App\Support\FixedTerms;
use App\Support\LoginCredential;
use App\Support\ServiceTargets;
use App\Support\TransferRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The places that USE a username + password service (MikroTik, IBSng) as opposed to the adapters that build one:
 * the customer's card and its buttons, the admin's hand edits, the grace sweep, the reseller API and
 * the mini app. IBSng cannot change a running account — nothing here may offer, charge for or fail noisily on it.
 */
class CredentialPanelFlowsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 6101;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "cpf{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => "1:CPF{$n}", 'bot_username' => "cpfbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function service(Tenant $tenant, string $type, array $attrs = [], array $panelMeta = []): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P'.$this->n, 'base_url' => 'http://p'.random_int(1, 99999).'.test',
            'username' => 'api', 'password' => 'pw', 'status' => 'active', 'audience' => 'all', 'meta' => $panelMeta,
        ]);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'panel_id' => $panel->id,
            'external_id' => 'ali_1', 'subscription_url' => null, 'configs' => [LoginCredential::make('ali_1', 'se:cr/et')],
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50, 'expires_at' => now()->addDays(10),
        ], $attrs));
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return urldecode($out);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    // ── the customer's card ─────────────────────────────────────────────

    public function test_a_service_that_cannot_be_changed_is_not_offered_a_password_change_or_a_pause(): void
    {
        $tenant = $this->shop();
        $fixed = $this->service($tenant, 'ibsng');
        $this->assertStringContainsString("svclink:{$fixed->id}", $this->tap($tenant, "svc:{$fixed->id}"), 'the credentials can still be resent');
        // the rotate / pause buttons live in «⚙️ مدیریت سرویس»
        $manage = $this->tap($tenant, "svcmore:{$fixed->id}");
        $this->assertStringNotContainsString("svcrevoke:{$fixed->id}", $manage);
        $this->assertStringNotContainsString("svcstatus:{$fixed->id}", $manage);

        $open = $this->service($tenant, 'mikrotik');
        $this->assertStringContainsString("svcrevoke:{$open->id}", $this->tap($tenant, "svcmore:{$open->id}"), 'a MikroTik password CAN be rotated');
    }

    public function test_a_stale_revoke_button_on_a_fixed_service_is_refused_before_any_panel_call(): void
    {
        Http::preventStrayRequests();
        Exceptions::fake();
        $tenant = $this->shop();
        $fixed = $this->service($tenant, 'ibsng');

        $this->assertStringContainsString('تعویض رمز', $this->tap($tenant, "svcrevoke:{$fixed->id}"));
        $this->tap($tenant, "svcrevokeok:{$fixed->id}");

        $this->assertSame([LoginCredential::make('ali_1', 'se:cr/et')], $fixed->fresh()->configs);
        $this->assertArrayNotHasKey('revokes', $fixed->fresh()->meta ?? []);
        Exceptions::assertNothingReported();
    }

    public function test_the_pause_toggle_refuses_what_a_fixed_panel_cannot_do(): void
    {
        $tenant = $this->shop();
        $fixed = $this->service($tenant, 'ibsng', ['status' => 'disabled']);

        $result = app(\App\Bot\Screens\ServiceScreen::class)->flipStatus($tenant, $fixed);
        $this->assertFalse($result['ok']);
        $this->assertSame('unsupported', $result['code']);
        $this->assertSame('disabled', $fixed->fresh()->status);
    }

    // ── the admin's hand edits ──────────────────────────────────────────

    public function test_an_admin_edit_on_a_fixed_panel_says_why_and_is_not_reported_as_a_fault(): void
    {
        Exceptions::fake();
        $this->app->instance(PanelAdapterFactory::class, new PanelAdapterFactory); // the real IBSng adapter, which refuses
        Http::preventStrayRequests();
        $tenant = $this->shop();
        $fixed = $this->service($tenant, 'ibsng');

        $days = AdminServiceScreen::adjustDaysFor($tenant, null, self::ADMIN, $fixed, 3);
        $gb = AdminServiceScreen::adjustVolumeFor($tenant, null, self::ADMIN, $fixed, 5.0);
        $set = AdminServiceScreen::setVolumeFor($tenant, null, self::ADMIN, $fixed, 80.0);

        foreach ([$days, $gb, $set] as $failure) {
            $this->assertStringContainsString('IBSng', (string) $failure);
        }
        $this->assertEquals(50, $fixed->fresh()->data_limit_gb);
        Exceptions::assertNothingReported();
    }

    // ── the grace sweep ─────────────────────────────────────────────────

    public function test_the_grace_sweep_leaves_a_fixed_panel_alone(): void
    {
        Http::preventStrayRequests();
        $tenant = $this->shop(['grace_days' => 2]);
        $fixed = $this->service($tenant, 'ibsng', ['status' => 'expired', 'expires_at' => now()->subHours(3)]);

        $this->artisan('bot:apply-grace')->assertSuccessful();

        $fixed = $fixed->fresh();
        $this->assertSame('expired', $fixed->status);
        $this->assertNotTrue($fixed->meta['grace_granted'] ?? false);
        $this->assertArrayNotHasKey('grace_failed', $fixed->meta ?? []);
        Http::assertNothingSent();
    }

    // ── the mini app ────────────────────────────────────────────────────

    private function initData(Tenant $tenant, BotUser $user): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE)];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', $tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    public function test_the_mini_app_refuses_a_password_change_on_a_fixed_panel_and_shows_the_pair_as_text(): void
    {
        Exceptions::fake();
        $tenant = $this->shop();
        $fixed = $this->service($tenant, 'ibsng', [], ['connect_host' => 'ibs.example.com']);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        $this->postJson("/app/{$tenant->slug}/api/service", [
            'initData' => $this->initData($tenant, $customer), 'id' => $fixed->id, 'op' => 'revoke',
        ])->assertStatus(422);
        Exceptions::assertNothingReported();
        $this->assertSame([LoginCredential::make('ali_1', 'se:cr/et')], $fixed->fresh()->configs);

        // a rename returns the service as the mini app shows it: the pair as text, never `login://`
        $response = $this->postJson("/app/{$tenant->slug}/api/service", [
            'initData' => $this->initData($tenant, $customer), 'id' => $fixed->id, 'op' => 'rename', 'value' => 'office',
        ])->assertOk();
        $shown = $response->json('service.configs.0');
        $this->assertStringContainsString("آدرس سرور: ibs.example.com\nنام کاربری: ali_1\nرمز عبور: se:cr/et", $shown);
        $this->assertStringNotContainsString('login://', $response->getContent());
    }

    // ── the reseller API ────────────────────────────────────────────────

    /** @return array{0:Reseller,1:Account} */
    private function resellerService(string $type, array $panelMeta = []): array
    {
        Queue::fake();
        $owner = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sub'.$this->n, 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '2:T'.$this->n, 'bot_username' => 'subbot'.$this->n, 'parent_tenant_id' => $owner->id, 'branding' => ['name' => 'Sub'],
        ]);
        $parentUser = BotUser::create(['tenant_id' => $owner->id, 'telegram_id' => 901, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $owner->id, 'tenant_id' => $sub->id, 'bot_user_id' => $parentUser->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20, 'panel_token' => 'reseller-token-000000000000000000000000', 'api_enabled' => true,
        ]);
        $panel = Panel::create([
            'tenant_id' => $owner->id, 'type' => $type, 'name' => 'P', 'base_url' => 'http://p.test', 'username' => 'api', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all', 'meta' => $panelMeta,
        ]);
        $category = Category::create(['tenant_id' => $owner->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $owner->id, 'category_id' => $category->id, 'name' => 'P1', 'duration_days' => 30, 'data_limit_gb' => 50,
            'protocols' => ['vless'], 'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $location = Location::create(['tenant_id' => $owner->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $plan->locations()->attach($location->id);

        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 901, 'first_name' => 'R']);
        $order = app(ResellerPurchaseService::class)->buy($reseller, $sub, $buyer, $plan, $location);
        $account = Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id, 'panel_id' => $panel->id, 'external_id' => 'ali_1',
            'configs' => [LoginCredential::make('ali_1', 'se:cr/et'), 'vless://x@h:1#a'], 'status' => 'active', 'data_limit_gb' => 50, 'expires_at' => now()->addDays(10),
        ]);

        return [$reseller, $account];
    }

    private function api(string $method, string $uri)
    {
        return $this->withHeaders(['Authorization' => 'Bearer reseller-token-000000000000000000000000'])->json($method, $uri);
    }

    public function test_the_reseller_api_returns_the_credentials_as_structured_data_never_the_internal_string(): void
    {
        [, $account] = $this->resellerService('mikrotik', ['connect_host' => 'vpn.example.com:1194']);

        $show = $this->api('GET', "/api/reseller/services/{$account->id}")->assertOk();

        $show->assertJson(['credentials' => ['username' => 'ali_1', 'password' => 'se:cr/et', 'address' => 'vpn.example.com:1194']]);
        $this->assertSame(['vless://x@h:1#a'], $show->json('configs'));
        $this->assertStringNotContainsString('login://', $show->getContent());
    }

    public function test_a_service_with_no_credentials_has_a_null_credentials_field(): void
    {
        [, $account] = $this->resellerService('3x-ui');
        $account->update(['configs' => ['vless://x@h:1#a']]);

        $this->api('GET', "/api/reseller/services/{$account->id}")->assertOk()->assertJson(['credentials' => null]);
    }

    public function test_the_reseller_api_does_not_charge_for_a_renewal_a_fixed_panel_cannot_do(): void
    {
        [$reseller, $account] = $this->resellerService('ibsng');
        $before = (int) $reseller->fresh()->credit;

        $this->api('POST', "/api/reseller/services/{$account->id}/renew")->assertStatus(422)->assertJson(['error' => 'not_renewable']);
        $this->api('POST', "/api/reseller/services/{$account->id}/revoke")->assertStatus(422)->assertJson(['error' => 'not_supported']);

        $this->assertSame($before, (int) $reseller->fresh()->credit);
    }

    public function test_a_mikrotik_service_can_be_renewed_through_the_reseller_api(): void
    {
        [$reseller, $account] = $this->resellerService('mikrotik');
        $before = (int) $reseller->fresh()->credit;

        $this->api('POST', "/api/reseller/services/{$account->id}/renew")->assertStatus(202);

        $this->assertLessThan($before, (int) $reseller->fresh()->credit);
    }

    // ── moves between servers ───────────────────────────────────────────

    public function test_a_service_can_move_off_a_fixed_panel_but_never_onto_one(): void
    {
        $tenant = $this->shop();
        $locations = [];
        foreach (['3x-ui' => 'xui', 'ibsng' => 'ibs', 'mikrotik' => 'mt'] as $type => $name) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => $type, 'name' => $name, 'base_url' => "http://{$name}.test",
                'username' => 'u', 'password' => 'p', 'token' => 't', 'status' => 'active', 'audience' => 'all',
            ]);
            $locations[$name] = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name, 'external_ref' => 'g', 'sale_enabled' => true]);
        }

        $sale = ServiceTargets::query($tenant)->pluck('locations.name')->all();
        $this->assertContains('ibs', $sale, 'selling on an IBSng group is the whole point of it');

        $from = $locations['xui']->panel_id;
        $move = ServiceTargets::query($tenant, null, ServiceTargets::MOVE, $from)->pluck('locations.name')->all();
        $this->assertSame(['mt', 'xui'], collect($move)->sort()->values()->all());
        $this->assertNotContains('ibs', ServiceTargets::query($tenant, null, ServiceTargets::MOVE)->pluck('locations.name')->all());

        $ibs = $locations['ibs']->load('panel');
        $this->assertFalse(ServiceTargets::allows($ibs, ['all'], [], ServiceTargets::MOVE));
        $this->assertStringContainsString('گروه', (string) ServiceTargets::refusalReason($ibs, ['all'], [], ServiceTargets::MOVE));

        // an explicit «allowed» route outranks the panel's own switches, but not what the panel CAN do
        $rule = new PanelTransferRule(['tenant_id' => $tenant->id, 'from_panel_id' => $from, 'to_panel_id' => $ibs->panel_id, 'allowed' => true]);
        $this->assertFalse(TransferRules::allows($locations['xui']->panel, $ibs->panel, $rule));
        $this->assertTrue(TransferRules::allows($ibs->panel, $locations['xui']->panel, null), 'leaving IBSng is fine');
    }

    // ── location sync ───────────────────────────────────────────────────

    public function test_mikrotik_profiles_sync_as_locations_and_a_deleted_profile_stops_selling(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new PanelAdapterFactory);
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'mikrotik', 'name' => 'RB', 'base_url' => 'https://rb.test',
            'username' => 'api', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
        ]);
        $profiles = [['name' => 'plan-30d', 'validity' => '30d'], ['name' => 'plan-7d'], ['name' => 'jjk-ali_1']];
        Http::fake(function () use (&$profiles) {
            return Http::response($profiles);
        });

        $stats = app(PanelNodeSyncService::class)->sync($panel);

        $this->assertSame(3, $stats['found'], 'two of the seller\'s profiles and the per-account mode; the bot\'s own jjk- profile is not offered');
        $this->assertEqualsCanonicalizing(['plan-30d', 'plan-7d', 'usermanager'], Location::where('panel_id', $panel->id)->pluck('external_ref')->all());
        $this->assertSame('profile', Location::where('panel_id', $panel->id)->first()->remote_kind);
        $this->assertSame(2592000, Location::where('panel_id', $panel->id)->where('external_ref', 'plan-30d')->first()->protocol_defaults['validity_seconds']);

        $profiles = [['name' => 'plan-7d']];
        $stats = app(PanelNodeSyncService::class)->sync($panel->fresh());

        $this->assertSame(1, $stats['missing']);
        $gone = Location::where('panel_id', $panel->id)->where('external_ref', 'plan-30d')->first();
        $this->assertFalse((bool) $gone->sale_enabled);
        $this->assertSame('missing', $gone->sync_status);
    }

    public function test_ibsng_groups_are_added_by_hand_and_a_sync_never_touches_them(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new PanelAdapterFactory);
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'ibsng', 'name' => 'IBS', 'base_url' => 'http://ibs.test',
            'username' => 'system', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
        ]);
        $group = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => '10GB', 'external_ref' => 'plan-10g',
            'sale_enabled' => true, 'is_manual' => true,
        ]);
        Http::fake(fn () => Http::response('', 302, ['Location' => '/IBSng/admin/admin_index.php']));

        $stats = app(PanelNodeSyncService::class)->sync($panel);

        $this->assertSame(0, $stats['missing']);
        $this->assertTrue((bool) $group->fresh()->sale_enabled);
        $this->assertSame('گروه', PanelNodeSyncService::resourceTerm($panel));
    }

    // ── seller profiles on MikroTik: whole-period renewals only ─────────

    private function profileService(Tenant $tenant, string $ref = 'plan-30d', ?int $validity = 30 * 86400, array $attrs = []): Account
    {
        $account = $this->service($tenant, 'mikrotik', $attrs);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $account->panel_id, 'name' => $ref, 'external_ref' => $ref, 'sale_enabled' => true,
            'protocol_defaults' => array_filter(['validity_seconds' => $validity]),
        ]);
        $account->update(['location_id' => $location->id]);

        return $account->fresh(['panel', 'location', 'order']);
    }

    public function test_only_a_seller_profile_is_a_fixed_term_on_mikrotik(): void
    {
        $tenant = $this->shop();

        $this->assertTrue(FixedTerms::sellerProfile($this->profileService($tenant)));
        $this->assertFalse(FixedTerms::sellerProfile($this->profileService($tenant, 'usermanager')));
        $this->assertTrue(FixedTerms::partialTimeBlocked($this->service($tenant, 'ibsng')));
        $this->assertFalse(FixedTerms::partialTimeBlocked($this->service($tenant, '3x-ui')));
    }

    public function test_extra_days_and_the_grace_sweep_are_closed_on_a_seller_profile_and_open_per_account(): void
    {
        Http::preventStrayRequests();
        $tenant = $this->shop(['grace_days' => 2]);
        $profile = $this->profileService($tenant);
        $own = $this->profileService($tenant, 'usermanager');

        $this->assertSame(FixedTerms::NO_PARTIAL_TIME, app(\App\Bot\Screens\ServiceTopUpScreen::class)->daysRefusal($profile));
        $this->assertNull(app(\App\Bot\Screens\ServiceTopUpScreen::class)->daysRefusal($own));

        $profile->update(['status' => 'expired', 'expires_at' => now()->subHours(3)]);
        $this->artisan('bot:apply-grace')->assertSuccessful();
        $this->assertNotTrue($profile->fresh()->meta['grace_granted'] ?? false);
        $this->assertArrayNotHasKey('grace_failed', $profile->fresh()->meta ?? []);
    }

    public function test_a_renewal_is_refused_at_the_sale_when_the_plan_is_not_as_long_as_the_profile(): void
    {
        $tenant = $this->shop();
        $account = $this->profileService($tenant);
        $plan = fn (int $days) => new Plan(['duration_days' => $days]);

        $this->assertNull(FixedTerms::renewalRefusal($account, $plan(30)));
        $this->assertNull(FixedTerms::renewalRefusal($account, $plan(30)), 'a day either way is the same plan');
        $this->assertNotNull(FixedTerms::renewalRefusal($account, $plan(15)));
        $this->assertNotNull(FixedTerms::renewalRefusal($account, $plan(60)));
        $this->assertNull(FixedTerms::renewalRefusal($this->profileService($tenant, 'p2', null), $plan(15)), 'validity not known yet: the adapter decides');
        $this->assertNull(FixedTerms::renewalRefusal($this->profileService($tenant, 'usermanager'), $plan(15)), 'per-account mode renews at any length');
    }

    public function test_the_reseller_api_refuses_a_renewal_of_another_length_before_charging(): void
    {
        [$reseller, $account] = $this->resellerService('mikrotik');
        $location = Location::create(['tenant_id' => $account->panel->tenant_id, 'panel_id' => $account->panel_id, 'name' => 'p', 'external_ref' => 'plan-7d',
            'sale_enabled' => true, 'protocol_defaults' => ['validity_seconds' => 7 * 86400]]);
        $account->update(['location_id' => $location->id]);
        $before = (int) $reseller->fresh()->credit;

        $this->api('POST', "/api/reseller/services/{$account->id}/renew")->assertStatus(422)->assertJson(['error' => 'not_renewable']);

        $this->assertSame($before, (int) $reseller->fresh()->credit);
    }

    // ── a job that can never succeed fails once ─────────────────────────

    public function test_an_operation_the_panel_type_cannot_do_fails_the_order_once_without_a_retry(): void
    {
        Exceptions::fake();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new class extends FakePanelAdapterFactory
        {
            public function make(\App\Models\Panel $panel): PanelAdapter
            {
                return new class($panel) extends FakePanelAdapter
                {
                    public function extend(string $externalId, \DateTimeInterface $newExpiry): AccountResult
                    {
                        throw UnsupportedPanelOperation::for('IBSng', 'extend an account');
                    }
                };
            }
        });
        $tenant = $this->shop();
        $account = $this->service($tenant, 'ibsng');
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P', 'duration_days' => 30, 'data_limit_gb' => 50,
            'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id, 'type' => 'renew', 'status' => 'paid',
            'amount' => 1000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id]]);

        // no exception out of handle(): nothing for the queue to retry
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertStringContainsString('IBSng', (string) ($order->fresh()->meta['error'] ?? ''));
        Exceptions::assertNothingReported();
    }

    // ── the admin picking trial servers ─────────────────────────────────

    public function test_the_trial_screens_warn_that_a_group_or_profile_gives_its_whole_plan(): void
    {
        $tenant = $this->shop();
        $ibs = $this->service($tenant, 'ibsng')->panel;
        $mt = $this->profileService($tenant)->panel;
        $own = $this->profileService($tenant, 'usermanager')->panel;
        $xui = $this->service($tenant, '3x-ui')->panel;

        $this->assertStringContainsString('گروه', (string) FixedTerms::trialHint($ibs));
        $this->assertStringContainsString('پروفایل', (string) FixedTerms::trialHint($mt));
        $this->assertNull(FixedTerms::trialHint($own->fresh()));
        $this->assertNull(FixedTerms::trialHint($xui));

        $screen = $this->tap($tenant, 'attrialsrv', self::ADMIN);
        $this->assertStringContainsString('حجم و مدت کامل همان پلن', $screen);
        $this->assertStringContainsString('حجم و مدت کامل همان پلن', $this->tap($tenant, "attpq:{$ibs->id}", self::ADMIN));
        $this->assertStringNotContainsString('حجم و مدت کامل همان پلن', $this->tap($tenant, "attpq:{$xui->id}", self::ADMIN));
    }

    // ── free days and custom builds ─────────────────────────────────────

    /** @return array{0:Tenant,1:Plan,2:array<string,Location>,3:BotUser} */
    private function shopWithLocations(): array
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P', 'duration_days' => 30, 'data_limit_gb' => 10,
            'protocols' => ['vless'], 'ip_limit' => 1, 'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true]);
        $locations = [];
        foreach (['profile' => ['mikrotik', 'plan-30d'], 'own' => ['mikrotik', 'usermanager'], 'ibsng' => ['ibsng', 'g1'], 'xui' => ['3x-ui', '1']] as $key => [$type, $ref]) {
            $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => $type, 'name' => $key, 'base_url' => "http://{$key}.test", 'username' => 'u', 'password' => 'p',
                'token' => 't', 'status' => 'active', 'audience' => 'all']);
            $locations[$key] = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $key, 'external_ref' => $ref,
                'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
            $plan->locations()->syncWithoutDetaching([$locations[$key]->id => ['price_delta' => 0]]);
        }
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        return [$tenant, $plan, $locations, $user];
    }

    public function test_a_paid_order_that_somehow_carries_free_days_still_builds_the_plans_own_length_and_spends_no_welcome(): void
    {
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        [$tenant, $plan, $locations, $user] = $this->shopWithLocations();
        $tenant->update(['branding' => array_merge($tenant->branding, ['referral_reward_mode' => 'days', 'referral_reward_days' => 5])]);
        $friend = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $user->update(['referrer_id' => $friend->id]);

        $order = app(OrderService::class)->createNew($user, $plan, $locations['profile']);
        $order->stampMeta(['bonus_days' => 4]); // a stale stamp from before the rule
        app(OrderService::class)->markPaid($order->fresh());
        $account = app(ProvisioningService::class)->provision($order->fresh());

        $this->assertSame(now()->addDays(30)->toDateString(), $account->expires_at->toDateString());
        $this->assertNotTrue($user->fresh()->meta['referral_buyer_bonus'] ?? false, 'the once-only welcome is kept for a service that can take it');
        $this->assertArrayNotHasKey('referral_bonus_days', $order->fresh()->meta);
    }

    public function test_a_renewal_with_stale_free_days_stays_one_whole_period(): void
    {
        $tenant = $this->shop();
        $account = $this->profileService($tenant, 'plan-30d', 30 * 86400, ['expires_at' => now()->addDays(10)]);
        $adapterCalls = [];
        $this->app->instance(PanelAdapterFactory::class, new class($adapterCalls) extends FakePanelAdapterFactory
        {
            public function __construct(public array &$calls) {}

            public function make(\App\Models\Panel $panel): PanelAdapter
            {
                $calls = &$this->calls;

                return new class($panel, $calls) extends FakePanelAdapter
                {
                    public function __construct(?\App\Models\Panel $panel, private array &$calls)
                    {
                        parent::__construct($panel);
                    }

                    public function extend(string $externalId, \DateTimeInterface $newExpiry): AccountResult
                    {
                        $this->calls[] = $newExpiry->getTimestamp();

                        return parent::extend($externalId, $newExpiry);
                    }
                };
            }
        });
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P', 'duration_days' => 30, 'data_limit_gb' => 50,
            'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true]);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id, 'type' => 'renew', 'status' => 'paid',
            'amount' => 1000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'bonus_days' => 6]]);

        app(ProvisioningService::class)->renew($order);

        $this->assertCount(1, $adapterCalls);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $adapterCalls[0], 60, 'the plan\'s 30 days, not 36');
    }

    public function test_the_custom_builder_never_lands_on_a_group_or_a_seller_profile(): void
    {
        [$tenant, , $locations, $user] = $this->shopWithLocations();
        $screen = app(CustomServiceScreen::class);

        $names = $screen->targetsFor($tenant, $user)->pluck('locations.name')->sort()->values()->all();
        $this->assertSame(['own', 'xui'], $names);

        // a stale selection of a closed location is refused, the open ones are accepted
        $ids = $screen->targetsFor($tenant, $user)->pluck('locations.id')->all();
        $this->assertNotContains($locations['profile']->id, $ids);
        $this->assertNotContains($locations['ibsng']->id, $ids);
        $this->assertTrue($screen->targetsFor($tenant, $user)->whereKey($locations['own']->id)->exists());
        $this->assertFalse($screen->targetsFor($tenant, $user)->whereKey($locations['profile']->id)->exists());
    }
}
