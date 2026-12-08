<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ApplyVisionFlowJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\PanelAdapterFactory;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Services\PanelNodeSyncService;
use App\Support\TelegramSender;
use App\Support\VisionFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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
 * «🔐 Vision» per inbound.
 *
 * Reported by a shop owner: 3x-ui 3.x has no Vision switch on the inbound — the flow lives
 * on the client — and the bot never gave one. The panel's «8080» (VLESS · TCP · REALITY) was sold
 * next to WS inbounds, and the automatic rule («Vision only when EVERY VLESS inbound of the service
 * can carry it») therefore never fired: 384 of its 385 clients ran without Vision.
 *
 * The fake panel below is that panel's shape: 14 = TCP+REALITY (eligible), 4 = WS+TLS (not).
 */
class VisionFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7272;

    private static int $updateId = 9600;

    private Tenant $tenant;

    private Panel $panel;

    private Location $reality;

    private Location $ws;

    private Nutgram $bot;

    /** What `server/status` says; null answers 404 (a panel that will not say). */
    private ?string $version = '3.11.0';

    /** The network inbound 14 reports — flipped to show the job asks the panel, not the last sync. */
    private string $realityNetwork = 'tcp';

    /** @var array<string, string> email => flow on inbound 14 */
    private array $onReality = [];

    /** @var list<array<string,mixed>> */
    private array $added = [];

    /** @var list<array<string,mixed>> */
    private array $adjusted = [];

    private int $statusCalls = 0;

    /** Bulk batches after this many succeed time out (null: none do). */
    private ?int $bulkOkBatches = null;

    /** @var array<string, Nutgram> */
    private array $bots = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'vision'.random_int(1000, 9999), 'name' => 'Road', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:VISION',
            'branding' => ['name' => 'Road', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'VIP',
            'base_url' => 'https://panel.test:2053/x', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);
        $this->reality = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => '8080',
            'external_ref' => '14', 'protocol' => 'vless', 'sale_enabled' => true,
            'protocol_defaults' => ['protocol' => 'vless', 'network' => 'tcp', 'security' => 'reality', 'flow' => VisionFlow::FLOW],
        ]);
        $this->ws = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'Iran',
            'external_ref' => '4', 'protocol' => 'vless', 'sale_enabled' => true,
            'protocol_defaults' => ['protocol' => 'vless', 'network' => 'ws', 'security' => 'tls'],
        ]);

        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (str_contains($url, '/panel/api/server/status')) {
                $this->statusCalls++;

                return match (true) {
                    $this->version === null => Http::response('404 page not found', 404),
                    // A fork that answers the route without naming its version.
                    $this->version === '' => Http::response(['success' => true, 'obj' => ['cpu' => 3.5]], 200),
                    default => Http::response(['success' => true, 'obj' => ['panelVersion' => $this->version]], 200),
                };
            }
            if (str_contains($url, '/panel/api/inbounds/list')) {
                return Http::response(['success' => true, 'obj' => [
                    ['id' => 14, 'protocol' => 'vless', 'remark' => '8080', 'enable' => true,
                        'settings' => json_encode(['clients' => [], 'decryption' => 'none']),
                        'streamSettings' => json_encode(['network' => $this->realityNetwork, 'security' => 'reality'])],
                    ['id' => 4, 'protocol' => 'vless', 'remark' => 'Iran', 'enable' => true,
                        'settings' => json_encode(['clients' => [], 'decryption' => 'none']),
                        'streamSettings' => json_encode(['network' => 'ws', 'security' => 'tls'])],
                ]], 200);
            }
            if (str_contains($url, '/panel/api/inbounds/get/14')) {
                $clients = [];
                foreach ($this->onReality as $email => $flow) {
                    $clients[] = ['email' => $email, 'id' => 'uuid-'.$email, 'flow' => $flow];
                }

                return Http::response(['success' => true, 'obj' => ['id' => 14, 'settings' => json_encode(['clients' => $clients])]], 200);
            }
            if (str_contains($url, '/panel/api/clients/bulkAdjust')) {
                if ($this->bulkOkBatches !== null && count($this->adjusted) >= $this->bulkOkBatches) {
                    throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
                }
                $this->adjusted[] = $request->data();

                return Http::response(['success' => true, 'obj' => ['adjusted' => count($request->data()['emails'] ?? []), 'skipped' => []]], 200);
            }
            if (str_contains($url, '/panel/api/clients/add')) {
                $this->added[] = $request->data();

                return Http::response(['success' => true, 'msg' => 'added'], 200);
            }
            if (str_contains($url, '/panel/api/clients/links/')) {
                return Http::response(['success' => true, 'obj' => ['vless://fresh?flow=xtls-rprx-vision']], 200);
            }
            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => true, 'obj' => ['client' => ['email' => 'x', 'enable' => true, 'totalGB' => 0, 'expiryTime' => 0]]], 200);
            }

            return Http::response(['success' => true, 'obj' => null], 200);
        });

        BotFactory::fakeUsing(fn (string $token) => $this->bots[$token] = Nutgram::fake());
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function adapter(): ThreeXuiAdapter
    {
        return app(PanelAdapterFactory::class)->make($this->panel->fresh());
    }

    /** @param  list<int>  $refs */
    private function create(array $refs): array
    {
        $this->added = [];
        $this->adapter()->createAccount(new AccountSpec(
            label: 'ali_5423', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: now()->addDays(30), locationRef: (string) $refs[0],
            meta: ['all_inbounds' => true, 'inbound_refs' => array_map('strval', $refs)],
        ));

        $this->assertCount(1, $this->added);

        return $this->added[0]['client'];
    }

    // ── what a new client gets ───────────────────────────────────────────

    public function test_left_on_auto_a_service_that_also_sits_on_ws_gets_no_vision_as_before(): void
    {
        $this->assertArrayNotHasKey('flow', $this->create([14, 4]));
        $this->assertSame(VisionFlow::FLOW, $this->create([14])['flow']);
    }

    public function test_switched_on_it_asks_for_vision_next_to_ws_on_a_panel_that_strips_it_there(): void
    {
        $this->reality->update(['vision' => VisionFlow::ON]);

        $this->assertSame(VisionFlow::FLOW, $this->create([14, 4])['flow'] ?? null);
    }

    public function test_switched_on_it_falls_back_on_a_panel_that_writes_one_flow_into_every_inbound(): void
    {
        $this->reality->update(['vision' => VisionFlow::ON]);

        $this->version = '3.2.0';
        $this->assertArrayNotHasKey('flow', $this->create([14, 4]));

        // A panel that will not say its version is treated the same: the WS configs are not bet on it.
        $this->version = null;
        $this->assertArrayNotHasKey('flow', $this->create([14, 4]));
    }

    public function test_on_for_an_inbound_that_cannot_carry_vision_asks_for_nothing(): void
    {
        // Not reachable from the screen (it refuses), but a row left `on` after the inbound moved to
        // WS must not start writing Vision into a WS client.
        $this->ws->update(['vision' => VisionFlow::ON]);

        $this->assertArrayNotHasKey('flow', $this->create([14, 4]));
    }

    public function test_switched_off_it_refuses_vision_even_where_every_inbound_could_carry_it(): void
    {
        $this->reality->update(['vision' => VisionFlow::OFF]);

        $this->assertArrayNotHasKey('flow', $this->create([14]));
    }

    public function test_off_wins_over_another_inbounds_on(): void
    {
        $other = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'Direct',
            'external_ref' => '15', 'protocol' => 'vless', 'sale_enabled' => true, 'vision' => VisionFlow::OFF,
        ]);
        $this->reality->update(['vision' => VisionFlow::ON]);

        $flow = (new \ReflectionMethod(ThreeXuiAdapter::class, 'visionFlow'))->invoke($this->adapter(), [14, 15], [
            '14' => new LocationInfo(ref: '14', name: '8080', protocol: 'vless', security: 'reality', network: 'tcp', flow: VisionFlow::FLOW),
            '15' => new LocationInfo(ref: '15', name: 'Direct', protocol: 'vless', security: 'reality', network: 'tcp', flow: VisionFlow::FLOW),
        ]);

        $this->assertSame('', $flow);
        $this->assertSame(VisionFlow::OFF, $other->fresh()->vision);
    }

    public function test_a_set_with_nothing_mixed_in_never_asks_the_panel_its_version(): void
    {
        $this->reality->update(['vision' => VisionFlow::ON]);

        $this->assertSame(VisionFlow::FLOW, $this->create([14])['flow']);
        $this->assertSame(0, $this->statusCalls);
    }

    public function test_the_eligibility_rule_is_3x_uis_own(): void
    {
        $this->assertSame(VisionFlow::FLOW, LocationInfo::visionFlow('vless', 'reality', 'tcp'));
        $this->assertSame(VisionFlow::FLOW, LocationInfo::visionFlow('vless', 'tls', 'raw'));
        $this->assertNull(LocationInfo::visionFlow('vless', 'tls', 'ws'));
        $this->assertNull(LocationInfo::visionFlow('vless', 'reality', 'xhttp'));
        $this->assertNull(LocationInfo::visionFlow('vless', 'none', 'tcp'));
        // VLESS encryption carries Vision on any transport — except xdrive, which 3x-ui refuses first.
        $this->assertSame(VisionFlow::FLOW, LocationInfo::visionFlow('vless', 'tls', 'ws', true));
        $this->assertNull(LocationInfo::visionFlow('vless', 'none', 'xdrive', true));
        $this->assertNull(LocationInfo::visionFlow('vmess', 'tls', 'tcp'));
    }

    public function test_the_reason_an_inbound_takes_no_vision_is_named(): void
    {
        $this->assertNull(VisionFlow::blocker($this->reality));
        $this->assertStringContainsString('WS', VisionFlow::blocker($this->ws));

        $this->ws->protocol_defaults = ['protocol' => 'vless', 'network' => 'tcp', 'security' => 'none'];
        $this->assertStringContainsString('NONE', VisionFlow::blocker($this->ws));

        $this->ws->protocol_defaults = ['protocol' => 'vless', 'network' => 'tcp', 'security' => 'reality', 'flow_disabled' => true];
        $this->assertStringContainsString('Disable Flow', VisionFlow::blocker($this->ws));

        $this->ws->protocol_defaults = ['protocol' => 'vmess', 'network' => 'ws'];
        $this->assertStringContainsString('VMESS', VisionFlow::blocker($this->ws));
    }

    // ── the clients already on the inbound ───────────────────────────────

    private function account(string $email): Account
    {
        $buyer = BotUser::firstOrCreate(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242], ['first_name' => 'Ali']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => $email, 'status' => 'active',
            'location_refs' => ['14', '4'], 'meta' => [], 'configs' => ['vless://old'],
        ]);
    }

    public function test_the_existing_clients_without_vision_get_it_and_their_stored_configs_are_refreshed(): void
    {
        $this->onReality = ['a' => '', 'b' => VisionFlow::FLOW, 'c' => ''];
        $this->reality->update(['vision' => VisionFlow::ON]);
        $mine = $this->account('a');
        $stranger = $this->account('zz'); // not on this inbound

        (new ApplyVisionFlowJob($this->reality->id, true, self::ADMIN))->handle(app(PanelAdapterFactory::class));

        $this->assertCount(1, $this->adjusted);
        $this->assertSame(['a', 'c'], $this->adjusted[0]['emails']);
        $this->assertSame(VisionFlow::FLOW, $this->adjusted[0]['flow']);
        $this->assertSame(['vless://fresh?flow=xtls-rprx-vision'], $mine->fresh()->configs);
        $this->assertSame(['vless://old'], $stranger->fresh()->configs);

        $told = $this->toldAdmin();
        $this->assertStringContainsString('کلاینت‌های این اینباند: ۳', $told);
        $this->assertStringContainsString('Vision گرفتند: ۲', $told);
    }

    public function test_taking_vision_away_clears_only_the_clients_that_have_it(): void
    {
        $this->onReality = ['a' => '', 'b' => VisionFlow::FLOW];
        $this->reality->update(['vision' => VisionFlow::OFF]);

        (new ApplyVisionFlowJob($this->reality->id, false, self::ADMIN))->handle(app(PanelAdapterFactory::class));

        $this->assertSame(['b'], $this->adjusted[0]['emails']);
        $this->assertSame('none', $this->adjusted[0]['flow']);
    }

    public function test_the_job_asks_the_panel_not_the_last_sync_whether_the_inbound_still_carries_vision(): void
    {
        $this->onReality = ['a' => ''];
        $this->reality->update(['vision' => VisionFlow::ON]);
        $this->realityNetwork = 'ws'; // changed in the panel since the last sync

        (new ApplyVisionFlowJob($this->reality->id, true, self::ADMIN))->handle(app(PanelAdapterFactory::class));

        $this->assertSame([], $this->adjusted);
        $this->assertStringContainsString('مناسب نمی‌داند', $this->toldAdmin());
    }

    public function test_the_udp443_choice_is_offered_stored_and_pushed_to_existing_clients_as_that_flow(): void
    {
        $this->tap("locvision:{$this->reality->id}");
        $this->assertContains("locvisset:{$this->reality->id}:udp443", $this->screen()['data']);

        $this->tap("locvisset:{$this->reality->id}:udp443");
        $this->assertSame(VisionFlow::UDP443, $this->reality->fresh()->vision);
        $this->assertContains("locvisold:{$this->reality->id}:1", $this->screen()['data'], 'the existing-clients pass is offered for udp443 too');

        // 'a' has plain Vision, 'b' already has the variant, 'c' none: only a and c change.
        $this->onReality = ['a' => VisionFlow::FLOW, 'b' => VisionFlow::FLOW_UDP443, 'c' => ''];
        $this->tap("locvisoldok:{$this->reality->id}:1");
        (new ApplyVisionFlowJob($this->reality->id, true, self::ADMIN))->handle(app(PanelAdapterFactory::class));

        $this->assertSame(['a', 'c'], $this->adjusted[0]['emails']);
        $this->assertSame(VisionFlow::FLOW_UDP443, $this->adjusted[0]['flow']);
    }

    public function test_the_device_mode_screen_sets_hwid_on_a_panel_that_has_it_and_refuses_an_older_one(): void
    {
        $this->tap("apaneladv:{$this->panel->id}");
        $this->assertContains("paneldev:{$this->panel->id}", $this->screen()['data']);

        $this->tap("paneldevset:{$this->panel->id}:hwid");
        $this->assertSame('hwid', $this->panel->fresh()->meta['device_mode']);
        $this->assertStringContainsString('📱', $this->screen()['text']);

        $this->version = '3.6.0';
        $this->tap("paneldevset:{$this->panel->id}:ip");
        $this->tap("paneldevset:{$this->panel->id}:both");
        $this->assertSame('ip', $this->panel->fresh()->meta['device_mode'], 'ip is always allowed; both is refused on 3.6');
        $this->assertStringContainsString('3.7.0', $this->answered());
    }

    public function test_a_panel_older_than_the_bulk_flow_write_says_so_and_writes_nothing(): void
    {
        $this->version = '3.3.0';

        $result = $this->adapter()->setVisionFlow(['a'], true);

        $this->assertSame([], $this->adjusted);
        $this->assertSame([], $result['done']);
        $this->assertStringContainsString('3.4.0', $result['errors'][0]);
    }

    // ── the screen ───────────────────────────────────────────────────────

    public function test_the_location_screen_offers_vision_and_the_list_marks_the_inbounds_that_take_it(): void
    {
        $this->tap("aloc:{$this->reality->id}");
        $this->assertContains("locvision:{$this->reality->id}", $this->screen()['data']);

        $this->tap("panelloc:{$this->panel->id}");
        $labels = $this->screen()['labels'];
        $this->assertMatchesRegularExpression('/8080.*🔐/u', $labels);
        $this->assertDoesNotMatchRegularExpression('/Iran.*🔐/u', $labels);
    }

    public function test_the_admin_switches_vision_on_and_back_to_auto(): void
    {
        $this->tap("locvisset:{$this->reality->id}:on");
        $this->assertSame(VisionFlow::ON, $this->reality->fresh()->vision);
        $screen = $this->screen();
        $this->assertStringContainsString('✅ Vision می‌گیرد', $screen['text']);
        $this->assertContains("locvisold:{$this->reality->id}:1", $screen['data']);

        $this->tap("locvisset:{$this->reality->id}:auto");
        $this->assertNull($this->reality->fresh()->vision);
    }

    public function test_an_inbound_that_cannot_carry_vision_is_refused_with_the_reason(): void
    {
        $this->tap("locvisset:{$this->ws->id}:on");

        $this->assertNull($this->ws->fresh()->vision);
        $this->assertStringContainsString('WS', $this->answered());

        $this->tap("locvision:{$this->ws->id}");
        $screen = $this->screen();
        $this->assertStringContainsString('Vision نمی‌گیرد', $screen['text']);
        $this->assertNotContains("locvisset:{$this->ws->id}:on", $screen['data']);
    }

    public function test_the_existing_clients_change_only_after_the_confirm_tap(): void
    {
        Queue::fake();
        $this->reality->update(['vision' => VisionFlow::ON]);

        $this->tap("locvisold:{$this->reality->id}:1");
        Queue::assertNothingPushed();
        $this->assertContains("locvisoldok:{$this->reality->id}:1", $this->screen()['data']);

        $this->tap("locvisoldok:{$this->reality->id}:1");
        Queue::assertPushed(ApplyVisionFlowJob::class, fn (ApplyVisionFlowJob $job) => $job->locationId === $this->reality->id && $job->on && $job->requestedBy === self::ADMIN);
    }

    public function test_a_customer_cannot_reach_any_of_it(): void
    {
        Queue::fake();

        $this->tap("locvisset:{$this->reality->id}:on", 999);
        $this->tap("locvisoldok:{$this->reality->id}:1", 999);

        $this->assertNull($this->reality->fresh()->vision);
        Queue::assertNothingPushed();
    }

    public function test_another_shops_admin_cannot_switch_this_shops_inbound(): void
    {
        $other = Tenant::create([
            'slug' => 'other'.random_int(1000, 9999), 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:OTHER',
            'branding' => ['name' => 'Other', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);

        $this->tap("locvisset:{$this->reality->id}:on", self::ADMIN, $other);

        $this->assertNull($this->reality->fresh()->vision);
    }

    // ── what the review found ───────────────────────────────────────────

    /** 3.3 is where 3x-ui starts dropping the flow per inbound on add (clientWithInboundFlow, network must be tcp). */
    public function test_the_version_boundary_and_a_panel_that_will_not_say(): void
    {
        $this->reality->update(['vision' => VisionFlow::ON]);

        foreach (['3.2.9' => false, '3.3.0' => true, '3.9.9' => true, 'v3.11.0' => true, '' => false] as $version => $strips) {
            $this->version = (string) $version;
            $client = $this->create([14, 4]);
            $this->assertSame($strips, isset($client['flow']), "panelVersion «{$version}»");
        }
    }

    /** A second batch timing out must not throw away the first batch, which the panel applied. */
    public function test_a_batch_that_times_out_keeps_what_the_earlier_batches_did(): void
    {
        $this->reality->update(['vision' => VisionFlow::ON]);
        $this->onReality = [];
        foreach (range(1, 250) as $i) {
            $this->onReality["c{$i}"] = '';
        }
        $first = $this->account('c1');
        $this->bulkOkBatches = 1;

        (new ApplyVisionFlowJob($this->reality->id, true, self::ADMIN))->handle(app(PanelAdapterFactory::class));

        $this->assertCount(1, $this->adjusted);
        $this->assertSame(['vless://fresh?flow=xtls-rprx-vision'], $first->fresh()->configs, 'the applied batch is refreshed');
        $told = $this->toldAdmin();
        $this->assertStringContainsString('Vision گرفتند: ۲۰۰', $told);
        $this->assertStringContainsString('بی‌پاسخ ماند', $told);
        $this->assertStringNotContainsString('انجام نشد', $told);
    }

    /** A confirm from before the setting changed, or a job queued then, applies nothing. */
    public function test_a_pass_runs_only_while_the_setting_still_says_so(): void
    {
        Queue::fake();
        $this->reality->update(['vision' => VisionFlow::OFF]);

        $this->tap("locvisold:{$this->reality->id}:1");
        $this->assertStringContainsString('عوض شده', $this->answered());
        $this->tap("locvisoldok:{$this->reality->id}:1");
        Queue::assertNothingPushed();

        $this->onReality = ['a' => ''];
        (new ApplyVisionFlowJob($this->reality->id, true, self::ADMIN))->handle(app(PanelAdapterFactory::class));
        $this->assertSame([], $this->adjusted);
        $this->assertStringContainsString('عوض شده', $this->toldAdmin());
    }

    public function test_switching_off_and_clearing_the_existing_clients_end_to_end(): void
    {
        Queue::fake();
        $this->tap("locvisset:{$this->reality->id}:off");
        $this->assertSame(VisionFlow::OFF, $this->reality->fresh()->vision);
        $this->assertContains("locvisold:{$this->reality->id}:0", $this->screen()['data']);

        $this->tap("locvisold:{$this->reality->id}:0");
        $this->assertContains("locvisoldok:{$this->reality->id}:0", $this->screen()['data']);
        $this->tap("locvisoldok:{$this->reality->id}:0");
        Queue::assertPushed(ApplyVisionFlowJob::class, fn (ApplyVisionFlowJob $job) => ! $job->on);
    }

    /** Two bot servers on one 3x-ui: the inbound is one inbound, and its Vision one setting. */
    public function test_the_setting_reaches_the_same_inbound_on_a_sibling_server(): void
    {
        $twin = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'نامحدود',
            'base_url' => $this->panel->base_url, 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $other = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $twin->id, 'name' => '8080',
            'external_ref' => '14', 'protocol' => 'vless', 'sale_enabled' => true,
            'protocol_defaults' => $this->reality->protocol_defaults,
        ]);
        $elsewhere = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => 'https://another.test:2053/x', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $unrelated = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $elsewhere->id, 'name' => 'R',
            'external_ref' => '14', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);

        $this->tap("locvisset:{$this->reality->id}:on");

        $this->assertSame(VisionFlow::ON, $other->fresh()->vision);
        $this->assertNull($unrelated->fresh()->vision, 'another 3x-ui is another inbound');
        $this->assertStringContainsString('نامحدود', $this->screen()['text']);
    }

    public function test_a_double_tap_queues_one_pass(): void
    {
        Queue::fake();
        $this->reality->update(['vision' => VisionFlow::ON]);

        $this->tap("locvisoldok:{$this->reality->id}:1");
        $this->tap("locvisoldok:{$this->reality->id}:1");

        Queue::assertPushed(ApplyVisionFlowJob::class, 1);
    }

    /** The sync keeps «Disable Flow», so the screen can name it as the reason (VisionFlow::blocker). */
    public function test_the_sync_records_disable_flow_and_the_screen_names_it(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$locations = [new LocationInfo(
            ref: '14', name: '8080', protocol: 'vless', security: 'reality', network: 'tcp', flow: null,
            raw: ['id' => 14, 'disableFlow' => true],
        )];

        app(PanelNodeSyncService::class)->sync($this->panel->fresh());

        $this->assertTrue($this->reality->fresh()->protocol_defaults['flow_disabled'] ?? false);
        $this->assertStringContainsString('Disable Flow', VisionFlow::blocker($this->reality->fresh()));
        FakePanelAdapter::resetState();
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function tap(string $data, int $from = self::ADMIN, ?Tenant $tenant = null): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $tenant ?? $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'callback_query' => [
                'id' => (string) self::$updateId,
                'chat_instance' => '1',
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ], Update::class));
    }

    /** @return array{text:string, labels:string, data:list<string>} the last screen the tap drew */
    private function screen(): array
    {
        $text = '';
        $labels = [];
        $data = [];
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'editMessageText')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $markup = is_string($body['reply_markup'] ?? null) ? json_decode($body['reply_markup'], true) : ($body['reply_markup'] ?? null);
            $text = (string) ($body['text'] ?? '');
            $labels = [];
            $data = [];
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $labels[] = (string) ($button['text'] ?? '');
                    $data[] = (string) ($button['callback_data'] ?? '');
                }
            }
        }

        return ['text' => $text, 'labels' => implode("\n", $labels), 'data' => $data];
    }

    /** The alert text of the last tap. */
    private function answered(): string
    {
        $out = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (str_contains((string) ($r['request']?->getUri() ?? ''), 'answerCallbackQuery')) {
                $out .= (string) (TelegramRequests::decode($r['request'])['text'] ?? '')."\n";
            }
        }

        return $out;
    }

    /** What the shop's bot sent its admin from a job. */
    private function toldAdmin(): string
    {
        $out = '';
        foreach (($this->bots[$this->tenant->bot_token] ?? null)?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out .= (string) (TelegramRequests::decode($r['request'])['text'] ?? '')."\n";
            }
        }

        return $out;
    }
}
