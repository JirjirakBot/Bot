<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\InboundMode;
use App\Support\ServiceTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📌 لوکیشن ثابت» and «👤 مثل کاربر الگو» — where a panel's services are built, decided once by the
 * seller instead of on every plan.
 *
 * A shop with five PasarGuard groups, twenty plans, and the only way to move «where services
 * go» was to re-tick every plan — through a picker whose «بعدی» did nothing. The seller asked for
 * either a location chosen for the whole panel, or a user on the panel that new services copy.
 */
class PanelPlacementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4601;

    private const CUSTOMER = 4602;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'pp'.random_int(1000, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PP'.random_int(1000, 99999),
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function panel(Tenant $tenant, array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'Super VIP',
            'base_url' => 'https://p'.random_int(1, 999999).'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function node(Tenant $tenant, Panel $panel, string $name, string $ref, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name, 'external_ref' => $ref,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced', 'sort_order' => (int) $ref,
        ], $attrs));
    }

    private function plan(Tenant $tenant, array $locations, string $name = 'p'): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($locations)->mapWithKeys(fn (Location $l) => [$l->id => ['price_delta' => 0]])->all());

        return $plan;
    }

    private function order(Tenant $tenant, Plan $plan, Location $at): Order
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 999999)]);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);
    }

    /** What the one build asked the panel for. */
    private function built(Order $order): array
    {
        app(ProvisioningService::class)->provision($order->fresh());
        $spec = end(FakePanelAdapter::$createdSpecs);

        return [
            'all' => (bool) ($spec->meta['all_inbounds'] ?? false),
            'refs' => $spec->meta['inbound_refs'] ?? null,
            'log' => $order->fresh()->meta['provisioning'],
        ];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── 📌 لوکیشن ثابت: what a build asks for ───────────────────────────

    public function test_a_pinned_panel_builds_every_plan_on_the_sellers_picks_not_the_plans_ticks(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $tunnel = $this->node($tenant, $panel, 'Tunnel', '5');
        // A pick whose sale is off is still built on: the seller chose it here, by name.
        $ss = $this->node($tenant, $panel, 'shadowsocks', '6', ['sale_enabled' => false]);
        $plan = $this->plan($tenant, [$gaming]);   // ticked on Gaming only

        InboundMode::setFixed($panel, [$tunnel->id, $ss->id]);
        $this->assertTrue(InboundMode::save($panel, InboundMode::FIXED));

        $build = $this->built($this->order($tenant, $plan, $gaming));

        $this->assertTrue($build['all']);
        $this->assertSame(['5', '6'], $build['refs'], 'the picks, in sort order — never Gaming, the plan’s own tick');
        $this->assertSame('ok', $build['log']['outcome']);
    }

    public function test_a_pinned_panel_whose_picks_are_all_gone_builds_on_the_orders_own_location(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $gone = $this->node($tenant, $panel, 'Old', '9');
        $plan = $this->plan($tenant, [$gaming]);
        InboundMode::setFixed($panel, [$gone->id]);
        $this->assertTrue(InboundMode::save($panel, InboundMode::FIXED));
        $gone->update(['sync_status' => ServiceTargets::GONE]);

        $build = $this->built($this->order($tenant, $plan, $gaming));

        // Not [] — to an adapter an empty list is «every group», the whole catalogue.
        $this->assertSame(['4'], $build['refs']);
        $this->assertSame('partial', $build['log']['outcome']);
        $this->assertTrue($build['log']['mode_fell_back']);
        $this->assertSame(['Old'], $build['log']['skipped_locations']);
    }

    public function test_the_sellers_own_modes_cannot_be_switched_on_empty(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->assertFalse(InboundMode::save($panel, InboundMode::FIXED), 'no pick yet');
        $this->assertFalse(InboundMode::save($panel, InboundMode::TEMPLATE), 'no template yet');
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
    }

    // ── 👤 مثل کاربر الگو: what a build asks for ─────────────────────────

    public function test_a_template_panel_builds_on_whatever_the_template_user_is_on_right_now(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $this->node($tenant, $panel, 'Tunnel', '5');
        $plan = $this->plan($tenant, [$gaming]);
        InboundMode::setTemplate($panel, 'template_user');
        $this->assertTrue(InboundMode::save($panel, InboundMode::TEMPLATE));

        FakePanelAdapter::$refsOf = ['template_user' => ['5', '7']];
        $first = $this->built($this->order($tenant, $plan, $gaming));
        // The seller moves the template in the panel; the next build follows without touching the bot.
        FakePanelAdapter::$refsOf = ['template_user' => ['7']];
        $second = $this->built($this->order($tenant, $plan, $gaming));

        $this->assertSame(['5', '7'], $first['refs']);
        $this->assertSame(['7'], $second['refs']);
        $this->assertContains('template_user', FakePanelAdapter::$getAccountCalls);
    }

    public function test_a_template_the_panel_cannot_read_right_now_does_not_build_a_paid_service_on_one_location(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $this->node($tenant, $panel, 'Tunnel', '5');
        $plan = $this->plan($tenant, [$gaming]);
        InboundMode::setTemplate($panel, 'template_user');
        InboundMode::save($panel, InboundMode::TEMPLATE);
        FakePanelAdapter::$unreachableIds = ['template_user'];
        $order = $this->order($tenant, $plan, $gaming);

        try {
            app(ProvisioningService::class)->provision($order->fresh());
        } catch (\Throwable) {
            // the attempt fails and is retried — what matters is what was (not) built
        }

        // A timeout is the panel being slow, not the template being gone: nothing is built on one
        // location in its place (it used to be, silently, with the customer's money taken).
        $this->assertSame([], FakePanelAdapter::$createdSpecs);
        $this->assertNotTrue($order->fresh()->meta['provisioning']['mode_fell_back'] ?? null);
    }

    public function test_an_emergency_config_does_not_read_the_template_or_claim_a_fallback(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $plan = $this->plan($tenant, [$gaming]);
        InboundMode::setTemplate($panel, 'template_user');
        InboundMode::save($panel, InboundMode::TEMPLATE);
        $order = $this->order($tenant, $plan, $gaming);
        $order->update(['meta' => array_merge($order->meta ?? [], ['emergency' => true])]);

        app(ProvisioningService::class)->provision($order->fresh());

        $this->assertNotContains('template_user', FakePanelAdapter::$getAccountCalls, 'pinned: the template is not asked');
        $this->assertNotTrue($order->fresh()->meta['provisioning']['mode_fell_back'] ?? null);
    }

    public function test_a_template_the_panel_no_longer_has_builds_on_the_orders_own_location(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $plan = $this->plan($tenant, [$gaming]);
        InboundMode::setTemplate($panel, 'deleted_user');
        InboundMode::save($panel, InboundMode::TEMPLATE);
        FakePanelAdapter::$notOnPanel = ['deleted_user'];

        $build = $this->built($this->order($tenant, $plan, $gaming));

        $this->assertSame(['4'], $build['refs']);
        $this->assertTrue($build['log']['mode_fell_back']);
    }

    public function test_removing_the_template_ends_the_template_mode(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        InboundMode::setTemplate($panel, 'tpl');
        InboundMode::save($panel, InboundMode::TEMPLATE);

        InboundMode::setTemplate($panel, null);

        $this->assertNull(InboundMode::template($panel->fresh()));
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
        $this->assertFalse((bool) $panel->fresh()->meta['all_inbounds']);
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_the_mode_list_opens_the_two_new_screens_instead_of_switching_on_empty(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $body = $this->tap($tenant, "panelallib:{$panel->id}");

        $this->assertStringContainsString("panelpin:{$panel->id}", $body);
        $this->assertStringContainsString("paneltpl:{$panel->id}", $body);
        $this->assertStringNotContainsString("panelallibset:{$panel->id}:fixed", $body);

        // The old route, sent by hand, lands on the picker and switches nothing.
        $this->tap($tenant, "panelallibset:{$panel->id}:fixed");
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
    }

    public function test_a_seller_picks_locations_and_switches_the_panel_to_them(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $tunnel = $this->node($tenant, $panel, 'Tunnel', '5');
        $this->node($tenant, $panel, 'Gaming', '4');

        $screen = $this->tap($tenant, "panelpin:{$panel->id}");
        $this->assertStringContainsString('Tunnel', $screen);
        $this->assertStringNotContainsString("panelpinon:{$panel->id}", $screen, 'nothing picked, nothing to switch on');

        $this->tap($tenant, "panelpinon:{$panel->id}");
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()), 'refused with no pick');

        $picked = $this->tap($tenant, "panelpint:{$panel->id}:{$tunnel->id}:1");
        $this->assertSame([$tunnel->id], InboundMode::fixedIds($panel->fresh()));
        $this->assertStringContainsString("panelpinon:{$panel->id}", $picked);

        $this->tap($tenant, "panelpinon:{$panel->id}");
        $this->assertSame(InboundMode::FIXED, InboundMode::of($panel->fresh()));
        $this->assertTrue((bool) $panel->fresh()->meta['all_inbounds']);

        // The last pick of a live mode stays: unticking it would leave every sale on the fallback.
        $this->tap($tenant, "panelpint:{$panel->id}:{$tunnel->id}:1");
        $this->assertSame([$tunnel->id], InboundMode::fixedIds($panel->fresh()));
    }

    public function test_a_seller_sets_a_template_user_checked_against_the_panel(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($tenant, $panel, 'Tunnel', '5');
        FakePanelAdapter::$refsOf = ['tpl_user' => ['5'], 'bare_user' => []];
        FakePanelAdapter::$notOnPanel = ['typo_user'];

        $this->tap($tenant, "paneltplset:{$panel->id}");
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
        $this->assertSame("paneltplname:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null);

        // A name the panel does not know: nothing stored, the step stays armed.
        $this->type($tenant, 'typo_user');
        $this->assertNull(InboundMode::template($panel->fresh()));
        $this->assertSame("paneltplname:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null);

        // A user on no location would build everything on the fallback.
        $this->type($tenant, 'bare_user');
        $this->assertNull(InboundMode::template($panel->fresh()));

        $saved = $this->type($tenant, '@tpl_user');
        $this->assertSame('tpl_user', InboundMode::template($panel->fresh()), 'a leading @ is dropped');
        $this->assertStringContainsString('Tunnel', $saved, 'its locations, by the shop’s own names');
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()), 'naming it is not switching to it');

        $this->tap($tenant, "paneltplon:{$panel->id}");
        $this->assertSame(InboundMode::TEMPLATE, InboundMode::of($panel->fresh()));

        $ask = $this->tap($tenant, "paneltplclearask:{$panel->id}");
        $this->assertStringContainsString("paneltplclear:{$panel->id}", $ask);
        $this->assertSame('tpl_user', InboundMode::template($panel->fresh()), 'asking deletes nothing');

        $this->tap($tenant, "paneltplclear:{$panel->id}");
        $this->assertNull(InboundMode::template($panel->fresh()));
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
    }

    public function test_a_customer_reaches_neither_screen(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $tunnel = $this->node($tenant, $panel, 'Tunnel', '5');

        $this->tap($tenant, "panelpint:{$panel->id}:{$tunnel->id}:1", from: self::CUSTOMER);
        $this->tap($tenant, "paneltplset:{$panel->id}", from: self::CUSTOMER);

        $this->assertSame([], InboundMode::fixedIds($panel->fresh()));
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $this->assertNull($customer->fresh()->meta['awaiting'] ?? null);
    }

    // ── «✅ همهٔ پلن‌ها» / «⬜️ هیچ‌کدام» on a location ───────────────────────

    public function test_every_plan_is_ticked_and_untied_on_a_location_each_after_a_confirm(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $ss = $this->node($tenant, $panel, 'shadowsocks', '6');
        $gaming = $this->node($tenant, $panel, 'Gaming', '4');
        $this->plan($tenant, [$gaming], 'on-gaming');
        $this->plan($tenant, [], 'nowhere');
        $this->plan($tenant, [$gaming], 'also-gaming');

        // Asked first, like «هیچ‌کدام»: under PLAN mode every customer of these plans gets one more config.
        $ask = $this->tap($tenant, "nodeplanall:{$ss->id}:1");
        $this->assertSame(0, $ss->plans()->count(), 'asking attaches nothing');
        $this->assertStringContainsString("nodeplanallok:{$ss->id}:1", $ask);
        $this->tap($tenant, "nodeplanallok:{$ss->id}:1");
        $this->assertSame(3, $ss->plans()->count());

        $ask = $this->tap($tenant, "nodeplannoneask:{$ss->id}:1");
        $this->assertSame(3, $ss->plans()->count(), 'asking detaches nothing');
        $this->assertStringContainsString("nodeplannone:{$ss->id}:1", $ask);
        // «nowhere» has no other location, so it is the one plan that stops being sellable.
        $this->assertStringContainsString('۱ پلن جز همین لوکیشن جایی ندارند', $ask);

        $this->tap($tenant, "nodeplannone:{$ss->id}:1");
        $this->assertSame(0, $ss->plans()->count());
        $this->assertSame(2, $gaming->plans()->count(), 'another location keeps its own ticks');
    }
}
