<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PanelNodeSyncService;
use App\Services\PanelServiceSync;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ClientGroup;
use App\Support\InboundMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * PanelServiceSync against a REAL 3x-ui: services bought through ProvisioningService, a location
 * ticked afterwards, the sync adding it, a tick removed and the sync taking it off, client groups.
 *
 * Skipped unless asked for — it creates and deletes clients on the panel it is given. Run it against
 * a throwaway container with four inbounds whose remarks are A, B, Data and Reality (a VLESS one with
 * Reality security, to see the panel set Vision on the attach):
 *   XUI_LIVE_URL=http://127.0.0.1:22311 XUI_LIVE_TOKEN=… php artisan test tests/Feature/ThreeXuiServiceSyncLiveTest.php
 * The database is still sqlite :memory:; only the panel is real.
 */
class ThreeXuiServiceSyncLiveTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> clients this run created, deleted in tearDown */
    private array $created = [];

    private ?Panel $panel = null;

    private Tenant $tenant;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('XUI_LIVE_URL') || ! getenv('XUI_LIVE_TOKEN')) {
            $this->markTestSkipped('Live 3x-ui check: set XUI_LIVE_URL and XUI_LIVE_TOKEN.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $email) {
            try {
                $this->raw()->post('/panel/api/clients/del/'.rawurlencode($email));
            } catch (Throwable) {
                // reported by the assertion that failed first
            }
        }

        parent::tearDown();
    }

    private function raw(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) getenv('XUI_LIVE_URL'), '/'))->withToken((string) getenv('XUI_LIVE_TOKEN'))->acceptJson();
    }

    /** @return array{client: array<string,mixed>, inboundIds: list<int>} */
    private function client(string $email): array
    {
        $obj = $this->raw()->get('/panel/api/clients/get/'.rawurlencode($email))->json('obj');

        return ['client' => $obj['client'] ?? [], 'inboundIds' => array_map('intval', $obj['inboundIds'] ?? [])];
    }

    private function ref(string $name): int
    {
        return (int) Location::where('panel_id', $this->panel->id)->where('name', $name)->value('external_ref');
    }

    private function buy(Plan $plan): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $plan->locations()->orderBy('locations.sort_order')->value('locations.id')],
        ]);
        $account = app(ProvisioningService::class)->provision($order);
        $this->created[] = $account->external_id;

        return $account;
    }

    /** A client made outside the bot's create path — the shape of everything sold before groups. */
    private function legacy(Plan $plan, array $inbounds, string $group = ''): Account
    {
        $email = 'e2e_'.Str::lower(Str::random(6));
        $client = ['email' => $email, 'enable' => true, 'totalGB' => 0, 'expiryTime' => 0, 'limitIp' => 0, 'tgId' => 0];
        if ($group !== '') {
            $client['group'] = $group;
        }
        $res = $this->raw()->post('/panel/api/clients/add', ['client' => $client, 'inboundIds' => $inbounds]);
        $this->assertTrue((bool) $res->json('success'), (string) $res->body());
        $this->created[] = $email;

        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => $email, 'status' => 'active', 'location_refs' => [],
        ]);
    }

    public function test_existing_services_follow_their_plans_ticks_and_get_the_servers_group(): void
    {
        $this->tenant = Tenant::create([
            'slug' => 'xuilive', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:XUILIVE', 'bot_username' => 'xuilivebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'حجمی e2e',
            'base_url' => rtrim((string) getenv('XUI_LIVE_URL'), '/'), 'token' => (string) getenv('XUI_LIVE_TOKEN'),
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);
        $stats = app(PanelNodeSyncService::class)->sync($this->panel);
        $this->assertGreaterThanOrEqual(4, $stats['found']);
        InboundMode::save($this->panel, InboundMode::PLAN);
        $this->panel->refresh();
        [$a, $b, $data, $reality] = [$this->ref('A'), $this->ref('B'), $this->ref('Data'), $this->ref('Reality')];
        $this->assertNotContains(0, [$a, $b, $data, $reality], 'the panel needs inbounds named A, B, Data and Reality');

        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = fn (string $name, ?int $gb) => Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $volume = $plan('حجمی', 10);
        $unlimited = $plan('نامحدود', null);
        $loc = fn (int $ref) => Location::where('panel_id', $this->panel->id)->where('external_ref', (string) $ref)->value('id');
        $volume->locations()->sync([$loc($a) => ['price_delta' => 0], $loc($b) => ['price_delta' => 0]]);
        $unlimited->locations()->sync([$loc($a) => ['price_delta' => 0]]);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 990_000_000_000 + random_int(1, 999_999), 'first_name' => 'Live']);

        // ── sold through the real create path: on the plan's ticks, in the server's group ──
        $vol = $this->buy($volume);
        $unl = $this->buy($unlimited);
        $this->assertEqualsCanonicalizing([$a, $b], $this->client($vol->external_id)['inboundIds']);
        $this->assertSame([$a], $this->client($unl->external_id)['inboundIds']);
        $this->assertSame('حجمی e2e', $this->client($vol->external_id)['client']['group'] ?? null);

        // ── sold before: no group, and one the seller grouped by hand ──
        $old = $this->legacy($volume, [$a]);
        $mine = $this->legacy($volume, [$a, $b], group: 'family');
        $before = $this->client($vol->external_id)['client'];

        // ── the seller adds Data and Reality to the volume plan ──
        $volume->locations()->syncWithoutDetaching([$loc($data) => ['price_delta' => 0], $loc($reality) => ['price_delta' => 0]]);

        $preview = app(PanelServiceSync::class)->preview($this->panel);
        $this->assertEqualsCanonicalizing([$vol->external_id, $old->external_id, $mine->external_id], $preview['add'][(string) $data]);
        $this->assertArrayNotHasKey((string) $a, $preview['add'], 'every service is already on A');
        $this->assertSame([$old->external_id], $preview['add'][(string) $b]);
        $this->assertSame([$old->external_id], $preview['group']['assign']);
        $this->assertSame(1, $preview['group']['foreign']);

        $result = app(PanelServiceSync::class)->apply($this->panel);
        $this->assertSame([], $result['errors'], implode("\n", $result['errors']));

        foreach ([$vol, $old, $mine] as $account) {
            $this->assertEqualsCanonicalizing([$a, $b, $data, $reality], $this->client($account->external_id)['inboundIds'], $account->external_id);
        }
        $this->assertSame([$a], $this->client($unl->external_id)['inboundIds'], 'the unlimited service must not get the volume plan\'s locations');

        // The credential and the subscription survive: same UUID, same subId.
        $after = $this->client($vol->external_id)['client'];
        $this->assertSame($before['uuid'] ?? $before['id'] ?? null, $after['uuid'] ?? $after['id'] ?? null);
        $this->assertSame($before['subId'] ?? null, $after['subId'] ?? null);

        // Groups: the unlabelled one joins, the hand-made one stays.
        $this->assertSame('حجمی e2e', $this->client($old->external_id)['client']['group'] ?? null);
        $this->assertSame('family', $this->client($mine->external_id)['client']['group'] ?? null);

        // Recorded here too: refs as the panel reports them, and configs that include the new inbound.
        $vol->refresh();
        $this->assertEqualsCanonicalizing(array_map('strval', [$a, $b, $data, $reality]), $vol->location_refs);
        $links = implode("\n", (array) $vol->configs);
        $this->assertStringContainsString('trojan://', $links, 'the Data (trojan) link must be among the refreshed configs');
        $this->assertMatchesRegularExpression('/security=reality/', $links);

        // A second pass has nothing to do.
        $again = app(PanelServiceSync::class)->preview($this->panel);
        $this->assertSame([], $again['add']);
        $this->assertSame([], $again['group']['assign']);

        // ── the seller unticks B: only a confirmed full pass takes it off, and only from volume ──
        $volume->locations()->detach($loc($b));
        app(PanelServiceSync::class)->apply($this->panel);
        $this->assertContains($b, $this->client($vol->external_id)['inboundIds'], 'add-only must not detach');

        $full = app(PanelServiceSync::class)->apply($this->panel, detach: true);
        $this->assertSame([], $full['errors'], implode("\n", $full['errors']));
        foreach ([$vol, $old, $mine] as $account) {
            $this->assertEqualsCanonicalizing([$a, $data, $reality], $this->client($account->external_id)['inboundIds']);
        }
        $this->assertSame([$a], $this->client($unl->external_id)['inboundIds']);

        // ── the seller renames the group: the bot's clients move, the hand-made one does not ──
        $this->panel->update(['meta' => ClientGroup::metaAfter($this->panel, 'VIP-e2e')]);
        $this->panel->refresh();
        $renamed = app(PanelServiceSync::class)->apply($this->panel);
        $this->assertSame(3, $renamed['grouped']);
        $this->assertSame('VIP-e2e', $this->client($vol->external_id)['client']['group'] ?? null);
        $this->assertSame('VIP-e2e', $this->client($unl->external_id)['client']['group'] ?? null);
        $this->assertSame('family', $this->client($mine->external_id)['client']['group'] ?? null);

        // ── a tick on the plan reaches services through the queued pass (sync queue in tests) ──
        $volume->locations()->syncWithoutDetaching([$loc($b) => ['price_delta' => 0]]);
        $this->assertTrue(PanelServiceSync::schedule($this->panel->fresh(), 900));
        $this->assertContains($b, $this->client($vol->external_id)['inboundIds'], 'the queued pass must have attached B again');
    }
}
