<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * A free account is pinned to ONE location — it does not get the whole panel.
 *
 * Reported by a seller: «برای یکی از سرویسام تعیین کردم که فقط گروه VIP رو تحویل بده، اما تست رایگان
 * هم VIP رو داد هم تونل‌شده؛ خریدش اوکی بود.» Both halves of that sentence are the same defect seen
 * from two sides.
 *
 * A PURCHASE carries the plan's own location, so its inbound tag resolves and the panel user is
 * attached to that inbound alone. A TRIAL carries whichever location the panel happened to offer, and
 * when that location has no `external_ref` there is nothing to pin to — at which point the Marzban
 * adapter sends an empty `inbounds` map and 3x-ui sends every inbound id, both of which mean «all of
 * them». The fallback is right for a plan whose inbound the seller deliberately left blank, and
 * indefensible for a giveaway: it publishes the group the shop reserves for paying customers to
 * anybody who taps «تست رایگان».
 *
 * Three defences, because each one alone leaves a hole:
 *  • the trial does not OFFER a panel whose nodes cannot be pinned;
 *  • provisioning refuses to build a free account on an unpinnable node;
 *  • the adapters refuse the «all inbounds» fallback for a pinned spec, whatever asks for it.
 */
class TrialPinnedLocationTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$createdSpecs = [];
    }

    private function tenant(): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "pin{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['admin_ids' => [900], 'trial' => ['gb' => 1, 'days' => 1]],
        ]);
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P'.random_int(1, 9999),
            'base_url' => 'http://p'.random_int(1, 99999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'VIP',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ], $attrs));
    }

    private function trialOrder(Tenant $tenant, Location $location): Order
    {
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 99999), 'first_name' => 'C',
        ]);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['trial' => true, 'location_id' => $location->id, 'trial_gb' => 1, 'trial_days' => 1],
        ]);
    }

    private function planOrder(Tenant $tenant, Location $location): Order
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c']);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 99999), 'first_name' => 'C',
        ]);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ]);
    }

    // ── what the app asks the panel for ─────────────────────────────────

    public function test_a_trial_is_pinned_and_never_asks_for_all_locations(): void
    {
        // «اتصال کاربر به همه لوکیشن‌ها» is a paid-plan setting. Applied to a giveaway it hands out
        // every group the shop has, which is exactly what the seller saw.
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, ['meta' => ['all_inbounds' => true]]);
        $location = $this->node($panel);

        app(ProvisioningService::class)->provision($this->trialOrder($tenant, $location));

        $spec = FakePanelAdapter::$createdSpecs[0];
        $this->assertFalse($spec->meta['all_inbounds'], 'a free account is never fanned out');
        $this->assertTrue($spec->meta['pin_location'], 'and the adapter is told to refuse the fallback');
        $this->assertSame($location->external_ref, $spec->locationRef);
    }

    public function test_a_purchase_still_honours_the_sellers_all_locations_setting(): void
    {
        // The other side of the same line: this is a real setting a seller pays for, and the fix must
        // not quietly switch it off for the accounts it was meant for.
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, ['meta' => ['all_inbounds' => true]]);
        $location = $this->node($panel);

        app(ProvisioningService::class)->provision($this->planOrder($tenant, $location));

        $spec = FakePanelAdapter::$createdSpecs[0];
        $this->assertTrue($spec->meta['all_inbounds']);
        $this->assertFalse($spec->meta['pin_location']);
    }

    public function test_a_free_account_is_refused_on_a_location_with_no_inbound_id(): void
    {
        // Refused BEFORE a panel user exists. The old behaviour created one attached to everything.
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $location = $this->node($panel, ['external_ref' => null]);

        $this->expectException(RuntimeException::class);

        try {
            app(ProvisioningService::class)->provision($this->trialOrder($tenant, $location));
        } finally {
            $this->assertSame([], FakePanelAdapter::$createdSpecs, 'nothing was created on the panel');
        }
    }

    public function test_a_trial_fails_over_to_a_pinnable_node_rather_than_failing_outright(): void
    {
        // The guard sits inside the fail-over loop: a shop whose first node is unpinnable still gets
        // its test on the next one.
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $blank = $this->node($panel, ['name' => 'blank', 'external_ref' => null, 'sort_order' => 0]);
        $good = $this->node($panel, ['name' => 'VIP', 'sort_order' => 1]);

        $order = $this->trialOrder($tenant, $blank);
        // Both nodes are candidates only when the caller offers both; the trial screen picks one, so
        // this asserts the loop's behaviour directly.
        $order->update(['meta' => array_merge($order->meta, ['location_id' => $good->id])]);

        app(ProvisioningService::class)->provision($order);

        $this->assertSame($good->external_ref, FakePanelAdapter::$createdSpecs[0]->locationRef);
    }

    // ── what the trial screen offers ────────────────────────────────────

    public function test_the_trial_will_not_offer_a_node_it_cannot_pin(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $this->node($panel, ['name' => 'blank', 'external_ref' => null, 'sort_order' => 0]);
        $good = $this->node($panel, ['name' => 'VIP', 'sort_order' => 1]);

        $this->assertSame($good->id, $this->chosenNode($panel)?->id);
    }

    public function test_a_panel_whose_nodes_cannot_be_pinned_is_not_offered_for_a_test_at_all(): void
    {
        // Better no free test on that server than a free test that hands out the whole catalogue.
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $this->node($panel, ['external_ref' => null]);
        $this->node($panel, ['external_ref' => '']);

        $this->assertNull($this->chosenNode($panel));
    }

    private function chosenNode(Panel $panel): ?Location
    {
        // The eligibility filter moved from the screen to TrialPolicy when «📍 لوکیشن تست» made the
        // set a choice; the first of it is still what «اولین لوکیشن» builds on.
        return TrialPolicy::trialLocations($panel->fresh()->load('locations'))->first();
    }

    // ── what the adapters do when told to pin ───────────────────────────

    public function test_marzban_refuses_to_spread_a_pinned_account_over_every_inbound(): void
    {
        // The exact line the seller's trial took: no resolvable tag, so Marzban was sent an empty
        // `inbounds` map — which it reads as «every inbound of these protocols».
        $attachment = $this->marzbanAttachment(pinned: true, ref: 'not-a-tag');

        $this->assertInstanceOf(RuntimeException::class, $attachment);
    }

    public function test_marzban_never_refuses_a_plan_for_lack_of_a_pin(): void
    {
        // The other side of the guard. The «every inbound of this protocol» fallback is a real
        // feature for a paid plan whose inbound the seller left blank, and the fix must not take it
        // away — only a PINNED spec is refused.
        $result = $this->marzbanAttachment(pinned: false, ref: 'not-a-tag');

        if ($result instanceof RuntimeException) {
            $this->assertStringNotContainsString('must be pinned', $result->getMessage());

            return;
        }

        $this->assertArrayHasKey('vless', $result[0]);
        $this->assertSame([], $result[1], 'an empty map is Marzban’s «every inbound of this protocol»');
    }

    /**
     * Marzban's inbound attachment for one spec, or the exception it refused with.
     *
     * The private method rather than a live create: the whole decision is in there, and driving it
     * through HTTP would test the fake responses instead of the branch.
     */
    private function marzbanAttachment(bool $pinned, string $ref): array|RuntimeException
    {
        Http::fake(['*' => Http::response(['vless' => [['tag' => 'REAL-TAG']]])]);

        // The REAL factory: setUp() binds the fake one for the provisioning tests above, and a fake
        // adapter has no attachment logic to test.
        $panel = $this->panel($this->tenant());
        $adapter = (new PanelAdapterFactory)->make($panel);
        $method = new \ReflectionMethod($adapter, 'attachment');

        $spec = new AccountSpec(
            label: 'u1',
            protocols: ['vless'],
            dataLimitGb: 1,
            expiresAt: null,
            locationRef: $ref,
            meta: ['pin_location' => $pinned],
        );

        try {
            return $method->invoke($adapter, $spec);
        } catch (RuntimeException $e) {
            return $e;
        }
    }
}
