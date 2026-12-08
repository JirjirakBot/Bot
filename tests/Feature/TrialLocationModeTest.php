<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use App\Support\ServiceTargets;
use App\Support\TenantContext;
use App\Support\TrialPolicy;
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
 * «📍 لوکیشن تست» — WHERE on the chosen server a free test is built.
 *
 * The seller's report: «برای مشتری فقط یدونه لوکیشن میره برای تست رایگان، هرچی هم تنظیم کردم اوکی
 * نشد». The test was always built on the server's first sellable location and nothing said so. Now
 * the default is ONE account on every sellable, pinnable location of the server — delivered as the
 * panel's subscription link when its sub service is on, and as every location's own config when it
 * is off — with «اولین لوکیشن» and «انتخاب مشتری» as the alternatives.
 *
 * What must not move while doing that:
 *  • a location with no inbound id is never part of a test — an empty ref is «every inbound» to the
 *    adapters, the whole catalogue given away — and a fan-out with an explicit list never widens;
 *  • the volume and the time are the TEST's, not each location's: one account, one allowance;
 *  • a panel type that cannot attach one account to a list of locations keeps the first one, and the
 *    admin screen says so;
 *  • every button that names a location is re-checked on the tap.
 */
class TrialLocationModeTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7700551;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$noSubscription = false;
        FakePanelAdapter::$configPerRef = false;
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$noSubscription = false;
        FakePanelAdapter::$configPerRef = false;
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,panel:Panel,a:Location,b:Location,off:Location,blank:Location,gone:Location} */
    private function world(array $trial = [], string $type = '3x-ui'): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "tloc{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:L{$n}", 'bot_username' => "locbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => array_merge(
                ['gb' => 1, 'days' => 1, 'hours' => 0],
                $trial,
            )],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'SRV'.$n,
            'base_url' => "http://srv{$n}.test", 'username' => 'u', 'password' => 'p', 'token' => 't',
            'status' => 'active', 'audience' => 'all',
        ]);
        $a = $this->node($panel, ['name' => 'Germany', 'external_ref' => '11', 'sort_order' => 1]);
        $b = $this->node($panel, ['name' => 'Finland', 'external_ref' => '12', 'sort_order' => 2]);
        $off = $this->node($panel, ['name' => 'ClosedVIP', 'external_ref' => '13', 'sort_order' => 3, 'sale_enabled' => false]);
        $blank = $this->node($panel, ['name' => 'NoRef', 'external_ref' => '', 'sort_order' => 4]);
        $gone = $this->node($panel, ['name' => 'Vanished', 'external_ref' => '15', 'sort_order' => 5, 'sync_status' => ServiceTargets::GONE]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return compact('tenant', 'panel', 'a', 'b', 'off', 'blank', 'gone');
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'N',
            'external_ref' => (string) random_int(100, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ], $attrs));
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class);
        // As production runs it: the webhook resolves the tenant and every query is scoped to it.
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function provisioned(): Account
    {
        $order = Order::withoutGlobalScopes()->firstOrFail();
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        return Account::withoutGlobalScopes()->where('order_id', $order->id)->firstOrFail();
    }

    /** The one spec the panel was asked to create. */
    private function onlySpec(): AccountSpec
    {
        $this->assertCount(1, FakePanelAdapter::$createdSpecs, 'one test is ONE account, however many locations it spans');

        return FakePanelAdapter::$createdSpecs[0];
    }

    // ── the default: every sellable, pinnable location ───────────────────

    public function test_by_default_one_test_account_spans_every_sellable_pinnable_location(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world();

        $this->assertSame(TrialPolicy::LOC_ALL, TrialPolicy::settings($tenant)['locations'], 'the default for every shop');

        $this->tap($tenant, "trialpanel:{$panel->id}");

        $order = Order::withoutGlobalScopes()->firstOrFail();
        $this->assertSame([$a->id, $b->id], $order->meta['trial_location_ids'], 'sale-off, blank-ref and vanished nodes are left out');
        $this->assertSame($a->id, (int) $order->meta['location_id']);

        $account = $this->provisioned();
        $spec = $this->onlySpec();
        $this->assertTrue($spec->meta['all_inbounds']);
        $this->assertTrue($spec->meta['pin_location'], 'still a pinned (never-widened) account');
        $this->assertSame(['11', '12'], $spec->meta['inbound_refs'], 'attached to the explicit list, never «every inbound»');
        $this->assertNotContains('13', $spec->meta['inbound_refs']);
        $this->assertSame(['11', '12'], array_values((array) $account->location_refs));
        $this->assertSame('ok', $order->fresh()->meta['provisioning']['outcome']);
    }

    public function test_the_volume_and_time_are_the_whole_tests_not_each_locations(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['gb' => 0.5, 'days' => 0, 'hours' => 6]);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $account = $this->provisioned();

        $spec = $this->onlySpec();
        $this->assertSame(0.5, (float) $spec->dataLimitGb, 'not 0.5 × 2 locations');
        $this->assertSame(0.5, (float) $account->data_limit_gb);
        $this->assertEqualsWithDelta(now()->addHours(6)->timestamp, $spec->expiresAt->getTimestamp(), 5);
        $this->assertSame(1, Account::withoutGlobalScopes()->count());
    }

    public function test_a_servers_own_trial_volume_still_applies_once_across_its_locations(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['gb' => 1]);
        TrialPolicy::savePanel($panel, 'gb', 0.2);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->provisioned();

        $this->assertSame(0.2, (float) $this->onlySpec()->dataLimitGb);
    }

    public function test_with_the_panels_sub_on_the_customer_gets_one_link_covering_every_location(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        FakePanelAdapter::$configPerRef = true;

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $account = $this->provisioned();

        $this->assertNotNull($account->subscription_url, 'one subscription link for the whole test');
        [$bodies, $photos] = $this->deliver($account);
        $withLink = array_filter($bodies, fn (string $b) => str_contains($b, (string) $account->subscription_url));
        $this->assertCount(1, $withLink, 'the link is sent once');
        $this->assertGreaterThanOrEqual(1, $photos);
    }

    public function test_with_the_panels_sub_off_every_locations_config_is_delivered(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        FakePanelAdapter::$noSubscription = true;
        FakePanelAdapter::$configPerRef = true;

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $account = $this->provisioned();

        $this->assertNull($account->subscription_url);
        $this->assertCount(2, $account->configs, 'one config per location');

        [$bodies] = $this->deliver($account);
        $all = implode("\n", $bodies);
        // The existing per-location path: a picker naming every config, each with its own button.
        $this->assertStringContainsString('in-11', $all);
        $this->assertStringContainsString('in-12', $all);
        $this->assertStringContainsString("svccfg:{$account->id}:0", $all);
        $this->assertStringContainsString("svccfg:{$account->id}:1", $all);
        $this->assertStringNotContainsString('in-13', $all, 'a disabled location is not in the test');
    }

    public function test_a_location_switched_off_after_the_claim_is_dropped_when_the_test_is_built(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world();
        $c = $this->node($panel, ['name' => 'Turkey', 'external_ref' => '16', 'sort_order' => 6]);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame([$a->id, $b->id, $c->id], Order::withoutGlobalScopes()->firstOrFail()->meta['trial_location_ids']);

        // The order waited in the queue; meanwhile the seller closed one location, and emptied another.
        Order::withoutGlobalScopes()->update(['status' => 'paid']);
        Account::withoutGlobalScopes()->delete();
        FakePanelAdapter::$createdSpecs = [];
        $c->update(['sale_enabled' => false]);

        $this->provisioned();
        $this->assertSame(['11', '12'], $this->onlySpec()->meta['inbound_refs']);
        $this->assertContains('Turkey', Order::withoutGlobalScopes()->firstOrFail()->meta['provisioning']['skipped_locations']);
    }

    public function test_a_forged_location_list_on_another_panel_or_type_never_fans_out(): void
    {
        // The list is re-checked on build: another panel's node and an unpinnable node are dropped.
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'blank' => $blank] = $this->world();
        $other = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'OTHER', 'base_url' => 'http://o.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $foreign = $this->node($other, ['external_ref' => '99']);
        $user = BotUser::withoutGlobalScopes()->firstOrFail();

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT',
            'meta' => ['trial' => true, 'trial_panel_id' => $panel->id, 'location_id' => $a->id,
                'trial_location_ids' => [$a->id, $blank->id, $foreign->id], 'trial_gb' => 1, 'trial_days' => 1],
        ]);
        app(ProvisioningService::class)->provision($order);

        $spec = $this->onlySpec();
        $this->assertFalse($spec->meta['all_inbounds'], 'one usable location left → an ordinary single-location test');
        $this->assertSame('11', $spec->locationRef);
    }

    // ── «اولین لوکیشن» ───────────────────────────────────────────────────

    public function test_first_location_mode_keeps_the_old_single_location_test(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a] = $this->world(['locations' => TrialPolicy::LOC_FIRST]);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame([$a->id], Order::withoutGlobalScopes()->firstOrFail()->meta['trial_location_ids']);

        $this->provisioned();
        $spec = $this->onlySpec();
        $this->assertFalse($spec->meta['all_inbounds']);
        $this->assertSame('11', $spec->locationRef);
    }

    // ── «انتخاب مشتری» ──────────────────────────────────────────────────

    public function test_choose_mode_asks_the_customer_which_location_after_the_server(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b, 'off' => $off, 'blank' => $blank] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);

        $body = $this->tap($tenant, "trialpanel:{$panel->id}");

        $this->assertStringContainsString("trialloc:{$panel->id}:{$a->id}", $body);
        $this->assertStringContainsString("trialloc:{$panel->id}:{$b->id}", $body);
        $this->assertStringNotContainsString("trialloc:{$panel->id}:{$off->id}", $body);
        $this->assertStringNotContainsString("trialloc:{$panel->id}:{$blank->id}", $body);
        $this->assertStringContainsString('menu:trial', $body, 'the picker can be backed out of');
        $this->assertSame(0, Order::withoutGlobalScopes()->count(), 'nothing is claimed until a location is tapped');
        $this->assertSame([], TrialPolicy::own(BotUser::withoutGlobalScopes()->firstOrFail()), 'backing out costs no allowance');

        $this->tap($tenant, "trialloc:{$panel->id}:{$b->id}");

        $order = Order::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($b->id, (int) $order->meta['location_id']);
        $this->assertSame([$b->id], $order->meta['trial_location_ids']);
        $this->provisioned();
        $this->assertSame('12', $this->onlySpec()->locationRef);
        $this->assertFalse($this->onlySpec()->meta['all_inbounds']);
    }

    public function test_choose_mode_on_a_server_with_one_location_has_no_extra_step(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);
        $b->update(['sale_enabled' => false]);

        $body = $this->tap($tenant, "trialpanel:{$panel->id}");

        $this->assertStringNotContainsString('trialloc:', $body);
        $this->assertSame([$a->id], Order::withoutGlobalScopes()->firstOrFail()->meta['trial_location_ids']);
    }

    public function test_a_location_from_a_stale_picker_is_re_checked(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'b' => $b, 'off' => $off, 'blank' => $blank] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);

        // A closed location, a blank-ref one, and a picker from before the seller closed Finland.
        $this->tap($tenant, "trialloc:{$panel->id}:{$off->id}");
        $this->tap($tenant, "trialloc:{$panel->id}:{$blank->id}");
        $b->update(['sale_enabled' => false]);
        $body = $this->tap($tenant, "trialloc:{$panel->id}:{$b->id}");

        $this->assertSame(0, Order::withoutGlobalScopes()->count(), 'refused — never swapped for the one location left');
        $this->assertStringContainsString('این لوکیشن دیگر برای تست در دسترس نیست', $body);
    }

    public function test_a_location_on_another_panel_cannot_be_smuggled_through_the_picker(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);
        ['panel' => $foreignPanel, 'a' => $foreign] = $this->world();

        $this->tap($tenant, "trialloc:{$panel->id}:{$foreign->id}");
        $this->tap($tenant, "trialloc:{$foreignPanel->id}:{$foreign->id}");

        $this->assertSame(0, Order::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_the_per_server_rule_still_holds_across_its_locations(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world([
            'locations' => TrialPolicy::LOC_CHOOSE, 'max' => TrialPolicy::UNLIMITED,
        ]);

        $this->tap($tenant, "trialloc:{$panel->id}:{$a->id}");
        $this->tap($tenant, "trialloc:{$panel->id}:{$b->id}");

        $this->assertSame(1, Order::withoutGlobalScopes()->count(), 'one test per SERVER, whichever location');
    }

    public function test_a_switched_off_trial_refuses_the_location_pick_too(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);
        $tenant->update(['switches' => ['trial' => false]]);

        $this->tap($tenant->fresh(), "trialloc:{$panel->id}:{$a->id}");

        $this->assertSame(0, Order::withoutGlobalScopes()->count());
    }

    // ── panels that cannot span ──────────────────────────────────────────

    public function test_a_panel_type_that_cannot_span_locations_keeps_the_first_and_says_so(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a] = $this->world([], 'alireza');

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame([$a->id], Order::withoutGlobalScopes()->firstOrFail()->meta['trial_location_ids']);
        $this->provisioned();
        $this->assertFalse($this->onlySpec()->meta['all_inbounds']);

        $screen = $this->tap($tenant, 'attlocs', self::ADMIN);
        $this->assertStringContainsString('یک اکانت را روی چند لوکیشن نمی‌سازد', $screen);
    }

    public function test_even_a_forged_multi_location_order_on_such_a_panel_builds_one_location(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world([], 's-ui');
        $user = BotUser::withoutGlobalScopes()->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT',
            'meta' => ['trial' => true, 'location_id' => $a->id, 'trial_location_ids' => [$a->id, $b->id], 'trial_gb' => 1, 'trial_days' => 1],
        ]);

        app(ProvisioningService::class)->provision($order);

        $this->assertFalse($this->onlySpec()->meta['all_inbounds']);
    }

    // ── the adapters never widen a pinned fan-out ────────────────────────

    public function test_marzban_attaches_a_trial_fan_out_to_exactly_the_listed_tags(): void
    {
        Http::fake(['*' => Http::response(['vless' => [['tag' => 'DE'], ['tag' => 'FI'], ['tag' => 'VIP']]])]);
        ['panel' => $panel] = $this->world([], 'marzban');

        [, $inbounds] = $this->marzbanAttachment($panel, ['DE', 'FI']);
        $this->assertSame(['DE', 'FI'], $inbounds['vless']);

        // The seller's list and the panel disagree entirely: a paid plan widens to the panel's set
        // (and reports it); a pinned trial must not — it falls back to its own single tag.
        [, $inbounds] = $this->marzbanAttachment($panel, ['GONE-1', 'GONE-2'], 'DE');
        $this->assertSame(['vless' => ['DE']], $inbounds);
    }

    public function test_a_pinned_fan_out_never_falls_back_to_every_inbound(): void
    {
        ['panel' => $panel] = $this->world();
        $adapter = (new PanelAdapterFactory)->make($panel);
        $method = new \ReflectionMethod($adapter, 'sellableRefs');
        $spec = fn (array $refs, bool $pinned) => new AccountSpec(
            label: 'u', protocols: ['vless'], dataLimitGb: 1, expiresAt: null, locationRef: '11',
            meta: ['all_inbounds' => true, 'pin_location' => $pinned, 'inbound_refs' => $refs],
        );

        $this->assertSame([11, 12], $method->invoke($adapter, $spec(['11', '12'], true), [11, 12, 13]));
        $this->assertSame([], $method->invoke($adapter, $spec(['98', '99'], true), [11, 12, 13]), 'nothing matched → nothing, not everything');
        $this->assertSame([], $method->invoke($adapter, $spec([], true), [11, 12, 13]), 'no list → nothing, not everything');
        // A paid sale keeps its safety net.
        $this->assertSame([11, 12, 13], $method->invoke($adapter, $spec([], false), [11, 12, 13]));
    }

    public function test_a_seller_fixed_placement_never_widens_to_the_whole_panel(): void
    {
        ['panel' => $panel] = $this->world();
        $adapter = (new PanelAdapterFactory)->make($panel);
        $method = new \ReflectionMethod($adapter, 'sellableRefs');
        $spec = fn (array $refs, bool $strict) => new AccountSpec(
            label: 'u', protocols: ['vless'], dataLimitGb: 1, expiresAt: null, locationRef: '11',
            meta: ['all_inbounds' => true, 'pin_location' => false, 'strict_refs' => $strict, 'inbound_refs' => $refs],
        );

        // «📌 لوکیشن ثابت» whose picks were deleted on the panel (not yet synced): the order's own
        // location — never every inbound, VIP ones included (review 11-06).
        $this->assertSame([11], $method->invoke($adapter, $spec(['98', '99'], true), [11, 12, 13]));
        $this->assertSame([12], $method->invoke($adapter, $spec(['12', '99'], true), [11, 12, 13]), 'what still matches is used');
        // A plan's ticks keep the old safety net.
        $this->assertSame([11, 12, 13], $method->invoke($adapter, $spec(['98', '99'], false), [11, 12, 13]));
    }

    public function test_marzban_intersects_the_sellers_tags_once_across_protocols(): void
    {
        Http::fake(['*' => Http::response([
            'vless' => [['tag' => 'DE'], ['tag' => 'VIP-vless']],
            'trojan' => [['tag' => 'T1'], ['tag' => 'T2']],
            'vmess' => [['tag' => 'M1']],
        ])]);
        ['panel' => $panel] = $this->world([], 'marzban');
        $adapter = (new PanelAdapterFactory)->make($panel);

        // A paid sale fixed on one vless tag: per protocol, trojan and vmess matched nothing and each
        // fell back to ALL its tags — the buyer got every other protocol's inbound as well.
        [, $inbounds] = (new \ReflectionMethod($adapter, 'attachment'))->invoke($adapter, new AccountSpec(
            label: 'u2', protocols: ['vless'], dataLimitGb: 1, expiresAt: null, locationRef: 'DE',
            meta: ['all_inbounds' => true, 'pin_location' => false, 'inbound_refs' => ['DE']],
        ));
        $this->assertSame(['vless' => ['DE']], $inbounds);
    }

    // ── the admin screen ─────────────────────────────────────────────────

    public function test_the_admin_screen_lists_where_each_server_builds_its_test(): void
    {
        ['tenant' => $tenant] = $this->world();

        $screen = $this->tap($tenant, 'attlocs', self::ADMIN);

        $this->assertStringContainsString('Germany', $screen);
        $this->assertStringContainsString('Finland', $screen);
        $this->assertStringNotContainsString('ClosedVIP', $screen);
        $this->assertStringContainsString('✅ 📡', $screen, 'the current mode is ticked');
        $this->assertStringContainsString('attlocmode:choose', $screen);
        $this->assertStringContainsString('admin:trial', $screen, 'a way back');
        $this->assertStringContainsString('attlocs', $this->tap($tenant, 'admin:trial', self::ADMIN), 'reachable from the trial hub');
    }

    public function test_the_admin_switches_the_mode_and_a_customer_cannot(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->tap($tenant, 'attlocmode:choose');
        $this->assertSame(TrialPolicy::LOC_ALL, TrialPolicy::settings($tenant->fresh())['locations'], 'a customer changes nothing');

        $this->tap($tenant, 'attlocmode:choose', self::ADMIN);
        $this->assertSame(TrialPolicy::LOC_CHOOSE, TrialPolicy::settings($tenant->fresh())['locations']);

        $this->tap($tenant->fresh(), 'attlocmode:everything', self::ADMIN);
        $this->assertSame(TrialPolicy::LOC_CHOOSE, TrialPolicy::settings($tenant->fresh())['locations'], 'an unknown mode from an old button is refused');
    }

    // ── reseller sub-bots inherit the parent's trial settings ───────────

    public function test_a_resellers_bot_builds_its_test_by_the_parents_location_setting(): void
    {
        ['tenant' => $parent, 'panel' => $panel, 'a' => $a, 'b' => $b] = $this->world(['locations' => TrialPolicy::LOC_CHOOSE]);
        $child = Tenant::create([
            'slug' => 'tloc-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:LSUB', 'bot_username' => 'locsubbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);
        TenantContext::for($child, fn () => BotUser::create(['tenant_id' => $child->id, 'telegram_id' => self::CUSTOMER + 1, 'first_name' => 'S']));

        $picker = $this->tap($child, "trialpanel:{$panel->id}", self::CUSTOMER + 1);
        $this->assertStringContainsString("trialloc:{$panel->id}:{$b->id}", $picker, 'the parent chose «انتخاب مشتری»');

        $this->tap($child, "trialloc:{$panel->id}:{$b->id}", self::CUSTOMER + 1);
        $order = Order::withoutGlobalScopes()->where('tenant_id', $child->id)->firstOrFail();
        $this->assertSame([$b->id], $order->meta['trial_location_ids']);

        // …and with the parent back on the default, the same bot spans every location.
        TrialPolicy::save($parent, 'locations', TrialPolicy::LOC_ALL);
        TenantContext::for($child, fn () => BotUser::create(['tenant_id' => $child->id, 'telegram_id' => self::CUSTOMER + 2, 'first_name' => 'S']));
        $this->tap($child->fresh(), "trialpanel:{$panel->id}", self::CUSTOMER + 2);
        $second = Order::withoutGlobalScopes()->where('tenant_id', $child->id)->latest('id')->firstOrFail();
        $this->assertSame([$a->id, $b->id], $second->meta['trial_location_ids']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0:list<string>,1:int} */
    private function deliver(Account $account): array
    {
        $bot = Nutgram::fake();
        ConfigDelivery::send($bot, self::CUSTOMER, $account->fresh());
        $bodies = [];
        $photos = 0;
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $bodies[] = urldecode(TelegramRequests::raw($r['request']));
            $photos += str_contains((string) $r['request']->getUri(), 'sendPhoto') ? 1 : 0;
        }

        return [$bodies, $photos];
    }

    private function marzbanAttachment(Panel $panel, array $refs, ?string $home = 'DE'): array
    {
        $adapter = (new PanelAdapterFactory)->make($panel);
        $method = new \ReflectionMethod($adapter, 'attachment');

        return $method->invoke($adapter, new AccountSpec(
            label: 'u1', protocols: ['vless'], dataLimitGb: 1, expiresAt: null, locationRef: $home,
            meta: ['all_inbounds' => true, 'pin_location' => true, 'inbound_refs' => $refs],
        ));
    }
}
