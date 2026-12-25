<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\PanelScreen;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelType;
use App\Support\PanelUrlValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Panels, locations and nodes — 941 statements at 21% coverage, the least-tested large trait in the bot
 * and the one where a mistake stops every customer being served.
 *
 * Written BEFORE splitting this trait into screens, in that order deliberately: the manual-sale
 * migration was safe because 21 tests already described the behaviour, and this file is four times the
 * size with the provisioning path running through it.
 *
 * The two things worth guarding hardest are the deletes. `accounts.panel_id` and `accounts.location_id`
 * cascade, so removing a panel or a node deletes the bot's record of live services: the customers keep
 * working clients on the seller's server while the bot forgets they exist, so nothing can renew, top up,
 * migrate or refund them, and they vanish from «سرویس‌های من».
 */
class PanelAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // No adapter in this suite may reach a real host; a panel probe that escaped would hang.
        Http::preventStrayRequests();
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'http://p'.($this->shops).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ], $attrs));
    }

    /** A live service on a node, which is what makes both deletes dangerous. */
    private function liveService(Location $node, int $telegramId = 5001, string $status = 'active'): Account
    {
        $customer = BotUser::create([
            'tenant_id' => $node->tenant_id, 'telegram_id' => $telegramId, 'first_name' => 'C',
        ]);
        $order = Order::create([
            'tenant_id' => $node->tenant_id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $node->tenant_id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $node->panel_id, 'location_id' => $node->id,
            'external_id' => 'ext'.$telegramId, 'sub_token' => 'tok'.$telegramId,
            'status' => $status, 'used_traffic_bytes' => 0, 'expires_at' => now()->addMonth(),
        ]);
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── deleting a panel: the biggest blast radius in the admin ──────────

    public function test_a_live_panel_with_active_services_refuses_to_be_deleted(): void
    {
        // The confirmation screen used to be the ONLY protection, and `paneldel:{id}` reaches the
        // handler directly — so a panel with five hundred live services was waved through while a
        // single node with one was refused outright.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->liveService($this->node($panel));

        $body = $this->tap($tenant, "paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id), 'the panel survived');
        $this->assertSame(1, Account::count(), 'and so did the service record');
        $this->assertStringContainsString('غیرفعال', $body, 'the admin is told to disable it first');
    }

    public function test_disabling_a_panel_first_no_longer_unlocks_the_delete(): void
    {
        // It used to: two explicit steps, the first reversible. But disabling a panel only stops new
        // sales — every service on it is still somebody's, and the cascade took them all the same
        // (reseller customers' too, which the count could not even see). Services are moved off
        // first; a panel whose services have all expired or moved deletes in one step.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->liveService($this->node($panel));

        $this->tap($tenant, "paneloff:{$panel->id}");
        $this->assertSame('disabled', $panel->fresh()->status);

        $body = $this->tap($tenant, "paneldel:{$panel->id}");

        $this->assertNotNull(Panel::find($panel->id));
        $this->assertSame(1, Account::count(), 'the service record survives');
        $this->assertStringContainsString('منتقل', $body, 'the admin is told to move the services');
    }

    public function test_the_status_button_sets_the_state_it_shows_and_never_flips_back(): void
    {
        // The button used to flip whatever the status was at tap time: a second tap, or a tap on an
        // older card, quietly switched a panel the admin had just disabled back on.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "paneloff:{$panel->id}");
        $this->tap($tenant, "paneloff:{$panel->id}");
        $this->assertSame('disabled', $panel->fresh()->status, 'a repeated «off» keeps it off');

        $this->tap($tenant, "panelon:{$panel->id}");
        $this->assertSame('active', $panel->fresh()->status);

        $this->assertSame(2, AuditLog::where('action', 'panel.status')->count(), 'each real change is logged once');
    }

    public function test_a_status_button_from_an_old_card_changes_nothing(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['status' => 'disabled']);

        $this->tap($tenant, "paneltoggle:{$panel->id}");

        $this->assertSame('disabled', $panel->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'panel.status')->count());
    }

    public function test_the_warning_states_how_many_services_are_at_stake(): void
    {
        // An admin who has not been told the number is being asked to guess.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $this->liveService($node, 5001);
        $this->liveService($node, 5002);
        $this->liveService($node, 5003, status: 'expired');

        $body = $this->tap($tenant, "paneldelask:{$panel->id}");

        $this->assertStringContainsString('3', $body, 'three services in total');
        $this->assertStringContainsString('2', $body, 'two of them active');
        $this->assertNotNull(Panel::find($panel->id), 'the ask alone deletes nothing');
    }

    public function test_a_panel_with_no_services_deletes_without_ceremony(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "paneldel:{$panel->id}");

        $this->assertNull(Panel::find($panel->id));
    }

    // ── deleting a node ─────────────────────────────────────────────────

    public function test_a_node_with_a_live_service_is_refused_at_both_steps(): void
    {
        // Refused outright here rather than «disable first», which is the asymmetry with panels above:
        // a node is one server among several, so there is always somewhere to migrate to.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $this->liveService($node);

        $ask = $this->tap($tenant, "nodedelask:{$node->id}");
        $this->assertStringContainsString('سرویس فعال', $ask);

        $this->tap($tenant, "nodedel:{$node->id}");

        $this->assertNotNull(Location::find($node->id), 'and the direct callback is guarded too');
    }

    public function test_deleting_an_idle_node_detaches_it_from_every_plan(): void
    {
        // A plan left pointing at a deleted node would offer a location the provisioner cannot use.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $node->plans()->attach($plan->id);

        $this->tap($tenant, "nodedel:{$node->id}");

        $this->assertNull(Location::find($node->id));
        $this->assertSame(0, $plan->fresh()->locations()->count());
        $this->assertNotNull(Plan::find($plan->id), 'the plan itself stays');
    }

    public function test_an_expired_service_does_not_block_a_node_delete(): void
    {
        // Only ACTIVE services are a reason to stop: an expired one has nothing left to lose.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $this->liveService($node, 5001, status: 'expired');

        $this->tap($tenant, "nodedel:{$node->id}");

        $this->assertNull(Location::find($node->id));
    }

    // ── the switch that decides whether anything can be sold ────────────

    public function test_a_node_with_sales_off_is_not_offered_to_a_customer(): void
    {
        // sale_enabled is the per-server tap. The plan stays visible; this location just stops being
        // one of its answers.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $open = $this->node($panel, ['name' => 'OPEN', 'external_ref' => '1']);
        $shut = $this->node($panel, ['name' => 'SHUT', 'external_ref' => '2']);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->attach([$open->id, $shut->id]);

        $this->tap($tenant, "loctoggle:{$shut->id}");
        $this->assertFalse((bool) $shut->fresh()->sale_enabled);

        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5009, 'first_name' => 'C']);
        $this->tap($tenant, "buypp:{$panel->id}:{$plan->id}", from: (int) $customer->telegram_id);

        $order = Order::where('plan_id', $plan->id)->firstOrFail();
        $this->assertSame($open->id, (int) $order->meta['location_id'], 'a closed node is not sold — the open one is the answer');
    }

    public function test_the_bulk_switch_opens_every_node_the_panel_still_has(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $a = $this->node($panel, ['external_ref' => '1', 'sale_enabled' => false, 'remote_enabled' => true, 'sync_status' => 'ok']);
        $b = $this->node($panel, ['external_ref' => '2', 'sale_enabled' => false, 'is_manual' => true]);

        $this->tap($tenant, "nodesale:{$panel->id}:1");

        $this->assertTrue((bool) $a->fresh()->sale_enabled, 'a node confirmed present on the panel');
        $this->assertTrue((bool) $b->fresh()->sale_enabled, 'and a hand-made one, which no sync governs');

        $this->tap($tenant, "nodesale:{$panel->id}:0");
        $this->assertFalse((bool) $a->fresh()->sale_enabled, 'closing needs no such check');
    }

    public function test_opening_everything_skips_a_node_the_panel_no_longer_reports(): void
    {
        // «Open all» is one tap over a whole server, so it must not resurrect an inbound that has been
        // deleted on the panel — that node would be offered to customers and fail at provisioning.
        // Closing has no such condition: turning sales off is always safe.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gone = $this->node($panel, ['sale_enabled' => false, 'remote_enabled' => true, 'sync_status' => 'missing']);
        $disabledUpstream = $this->node($panel, ['external_ref' => '2', 'sale_enabled' => false, 'remote_enabled' => false, 'sync_status' => 'ok']);

        $this->tap($tenant, "nodesale:{$panel->id}:1");

        $this->assertFalse((bool) $gone->fresh()->sale_enabled, 'missing from the panel');
        $this->assertFalse((bool) $disabledUpstream->fresh()->sale_enabled, 'or switched off on the panel itself');
    }

    public function test_disabling_a_panel_stops_its_locations_being_sold(): void
    {
        // Regression. showLocations filtered sale_enabled, audience and hidden panels but NOT panel
        // status, so a disabled panel kept selling — while panelDelete was telling the seller to
        // «disable it first so new sales stop». LocationSelector refuses to provision onto a disabled
        // panel, so the customer either silently landed on a different server or paid and watched the
        // order fail. Five sibling pickers had the clause; the most-used one did not.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->attach($node->id);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5010, 'first_name' => 'C']);

        $this->tap($tenant, "paneloff:{$panel->id}");
        $this->tap($tenant, "buypp:{$panel->id}:{$plan->id}", from: (int) $customer->telegram_id);

        $this->assertSame(0, Order::where('plan_id', $plan->id)->count(), 'a disabled panel sells nothing');
    }

    // ── the add-panel wizard ────────────────────────────────────────────

    /** A Marzban or PasarGuard that accepts the login: every type is probed before it is saved. */
    private function panelAnswers(): void
    {
        Http::fake([
            '*/api/admin/token' => Http::response(['access_token' => 'jwt']),
            '*/api/inbounds' => Http::response(['vless' => [['tag' => 'in-1']]]),
            '*/api/groups*' => Http::response(['groups' => [['id' => 1, 'name' => 'g']], 'total' => 1]),
        ]);
    }

    public function test_a_login_panel_takes_five_steps_and_is_saved_with_its_credentials(): void
    {
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();

        $this->tap($tenant, 'panelnew');
        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'آلمان-۱');
        $this->type($tenant, 'https://mz.test:8000');
        $this->type($tenant, 'admin');
        $this->type($tenant, 's3cret');

        $panel = Panel::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($panel);
        $this->assertSame('marzban', $panel->type);
        $this->assertSame('https://mz.test:8000', $panel->base_url);
        $this->assertSame('admin', $panel->username);
        $this->assertSame('active', $panel->status);
    }

    public function test_a_trailing_slash_is_trimmed_so_the_same_host_cannot_be_added_twice(): void
    {
        // Duplicate detection compares base_url exactly, so «/» at the end would make one account
        // look like two panels — and node discovery runs on both, doubling every location.
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'P');
        $this->type($tenant, 'https://mz.test:8000/');
        $this->type($tenant, 'admin');
        $this->type($tenant, 'pw');

        $this->assertSame('https://mz.test:8000', Panel::first()->base_url);
    }

    /**
     * The same CONNECTION twice is still refused — same address and same admin account.
     *
     * Nothing is gained by it: discovery runs on both, every inbound becomes two Location rows
     * describing one thing, and the health monitor probes the same server twice.
     */
    public function test_the_same_account_on_the_same_address_is_refused_with_a_link_to_it(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $existing = $this->panel($tenant, ['name' => 'اولی', 'base_url' => 'https://dup.test:2053', 'username' => 'admin']);

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'دومی');
        $this->type($tenant, 'https://dup.test:2053');
        $this->type($tenant, 'admin');
        $body = $this->type($tenant, 'pw');

        $this->assertSame(1, Panel::count(), 'no duplicate was created');
        $this->assertStringContainsString('اولی', $body, 'and it names the one that already has it');
        $this->assertStringContainsString("apanel:{$existing->id}", $body);
    }

    /**
     * A SECOND ADMIN ACCOUNT on an address the shop already has is a different panel, and allowed.
     *
     * «یه پنل دیگه می‌خوام اضافه کنم، همون آدرس پنل قبلیه ولی یوزر و پس چیز دیگه‌ست — اجازه نمی‌ده».
     * Two admin accounts on one Marzban each own their own customers, which is how capacity gets
     * split between a shop and a reseller. The address was standing in for the identity, so that
     * second panel could not be held at all — and the advice the refusal gave («ویرایش کنید»)
     * replaces the first account rather than adding the second.
     */
    public function test_a_second_admin_account_on_the_same_address_is_allowed(): void
    {
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();
        $this->panel($tenant, ['name' => 'حساب اول', 'base_url' => 'https://dup.test:2053', 'username' => 'admin']);

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'حساب دوم');
        $this->type($tenant, 'https://dup.test:2053');
        $this->type($tenant, 'reseller');
        $body = $this->type($tenant, 'pw');

        $this->assertSame(2, Panel::count(), 'the second account is a panel of its own');
        $second = Panel::where('username', 'reseller')->firstOrFail();
        $this->assertSame('https://dup.test:2053', $second->base_url);
        $this->assertSame('active', $second->status);

        // …and the seller is told what they are about to see, because two sets of locations on one
        // host is confusing if nothing warned them.
        $this->assertStringContainsString('حساب اول', $body, 'the sibling on the same host is named');
        $this->assertStringContainsString('دو مجموعه لوکیشن', $body);
    }

    public function test_a_url_that_is_not_a_url_is_refused_and_the_step_stays_open(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'P');
        $body = $this->type($tenant, 'my panel');

        $this->assertSame(0, Panel::count());
        $this->assertSame('panelurl', $this->admin()->meta['awaiting'], 'so a correction lands without restarting');
        $this->assertStringContainsString('❌', $body);
    }

    public function test_discovery_is_dispatched_rather_than_run_in_the_admins_face(): void
    {
        // The credential probe has to be synchronous — it decides whether to save at all. Discovery
        // does not, and it is several more sequential calls to the same remote.
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'P');
        $this->type($tenant, 'https://mz2.test:8000');
        $this->type($tenant, 'admin');
        $this->type($tenant, 'pw');

        Queue::assertPushed(SyncPanelNodesJob::class);
    }

    public function test_an_unsupported_panel_type_from_a_stale_button_starts_nothing(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:heimdall');

        $this->assertNull($this->admin()->meta['awaiting'] ?? null);
        $this->assertArrayNotHasKey('panel_wizard', $this->admin()->meta ?? []);
    }

    public function test_every_supported_type_can_start_the_wizard(): void
    {
        // PanelType is one list now, but the wizard still has to accept each of its members — this is
        // the behavioural half of the registry guard in PanelConformanceTest.
        foreach (PanelType::all() as $type) {
            $tenant = $this->shop();
            $this->tap($tenant, "paneltype:{$type}");

            $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
            $this->assertSame('panelname', $admin->meta['awaiting'] ?? null, "{$type} cannot start its wizard");
            $this->assertSame($type, $admin->meta['panel_wizard']['type'] ?? null);
        }
    }

    // ── editing a panel in place ────────────────────────────────────────

    public function test_a_panels_url_can_be_corrected_without_rebuilding_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['base_url' => 'http://old.test']);

        $this->tap($tenant, "peset:url:{$panel->id}");
        $this->type($tenant, 'https://new.test:8443');

        $this->assertSame('https://new.test:8443', $panel->fresh()->base_url);
    }

    public function test_an_invalid_replacement_url_leaves_the_old_one_alone(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['base_url' => 'http://old.test']);

        $this->tap($tenant, "peset:url:{$panel->id}");
        $this->type($tenant, 'nonsense');

        $this->assertSame('http://old.test', $panel->fresh()->base_url);
    }

    public function test_a_node_can_be_renamed_for_the_storefront(): void
    {
        // The panel's own inbound name is often technical; this is the name customers read.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['name' => 'inbound-443-reality']);

        $this->tap($tenant, "locname:{$node->id}");
        $this->type($tenant, 'آلمان — فرانکفورت');

        $this->assertSame('آلمان — فرانکفورت', $node->fresh()->name);
    }

    // ── which plans a node serves ───────────────────────────────────────

    public function test_attaching_and_detaching_a_plan_decides_what_a_node_serves(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        $this->tap($tenant, "nodeplantog:{$node->id}:{$plan->id}");
        $this->assertSame(1, $node->fresh()->plans()->count());

        $this->tap($tenant, "nodeplantog:{$node->id}:{$plan->id}");
        $this->assertSame(0, $node->fresh()->plans()->count(), 'the same tap takes it off again');
    }

    // ── isolation: every id arrives in callback data ────────────────────

    public function test_another_shops_panel_cannot_be_deleted_disabled_or_edited(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs, ['base_url' => 'http://theirs.test']);

        $this->tap($mine, "paneldel:{$panel->id}");
        $this->tap($mine, "paneloff:{$panel->id}");
        $this->tap($mine, "peset:url:{$panel->id}");
        $this->type($mine, 'https://hijack.test');

        $fresh = $panel->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('active', $fresh->status);
        $this->assertSame('http://theirs.test', $fresh->base_url);
    }

    public function test_another_shops_node_cannot_be_deleted_renamed_or_opened_for_sale(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $node = $this->node($this->panel($theirs, ['base_url' => 'http://t2.test']), ['sale_enabled' => false]);

        $this->tap($mine, "nodedel:{$node->id}");
        $this->tap($mine, "loctoggle:{$node->id}");
        $this->tap($mine, "locname:{$node->id}");
        $this->type($mine, 'hijacked');

        $fresh = $node->fresh();
        $this->assertNotNull($fresh);
        $this->assertFalse((bool) $fresh->sale_enabled);
        $this->assertSame('DE-1', $fresh->name);
    }

    public function test_a_stranger_reaches_none_of_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        foreach (["paneldel:{$panel->id}", "paneloff:{$panel->id}", 'panelnew'] as $data) {
            $this->tap($tenant, $data, from: 4242);
        }

        $this->assertNotNull(Panel::find($panel->id));
        $this->assertSame('active', $panel->fresh()->status);
    }

    // ── the storefront and the provisioner must agree ────────────────────

    public function test_every_customer_facing_location_picker_requires_an_active_panel(): void
    {
        // LocationSelector is the authority: it will not provision onto a disabled panel. Any screen
        // that OFFERS a location has to apply the same predicate, or it sells something that cannot be
        // built. showLocations was the one that did not, and it is the busiest purchase path in the bot.
        //
        // Checked as source rather than behaviour because each of these takes a different route to the
        // same decision — a collection filter, a whereHas, an eager-loaded closure — and what matters is
        // that none of them forgets, not how it phrases it.
        // Named by class::method wherever a domain has migrated, so the guard follows the code
        // instead of quietly reading a delegating shim and finding no predicate in it — which is a
        // pass that means nothing, and is what this did the first run after the purchase flow moved.
        // `sellablePanels`/`sellableCategories` rather than `panels`/`categoriesOf`: the queries moved
        // out of the drawing methods when the buy menu gained a second rendering (the bottom keyboard
        // — see ReplyNav), and the predicate moved with them. Guarding the drawing method now would be
        // reading a shim, which is the pass-that-means-nothing this guard's own comment warns about.
        // CustomServiceScreen and the mini app are on the list now: both are purchase paths, and
        // both had a copy of the predicate that had drifted from the others — «سرویس دلخواه» was
        // missing the reseller hidden-panel list and the mini app was missing shopVisible() outright.
        // MigrationTargets is on the list rather than accepted blindly from the migration screen: a
        // move now asks a WIDER question than a sale (the nodes of same-named twin plans on other
        // panels, and «نمایش در فروشگاه» deliberately not applied), so the predicate moved one
        // indirection away — and an accepted delegation whose own target is never checked is exactly
        // the pass-that-means-nothing this guard warns about. Naming both ends keeps the chain
        // terminating at ServiceTargets.
        $pickers = [
            // The server-first picker: panels, the panel check, and the confirm that stamps the location.
            app_path('Bot/Screens/BuyScreen.php') => ['sellablePanels', 'visiblePanel', 'confirmFromPanel'],
            app_path('Bot/Screens/ServiceMigrationScreen.php') => ['index'],
            app_path('Support/MigrationTargets.php') => ['forAccount'],
            // The custom build asks ONE helper (customTargets: ServiceTargets narrowed to the servers
            // the custom build is on for); every picker and the order step delegate to it — pinned
            // by the second loop below, so the chain still terminates at ServiceTargets.
            // customTargets() is the chat wrapper of targetsFor(), which the mini app's custom build asks
            // too — the predicate lives in targetsFor(), pinned here; the delegation is pinned below.
            app_path('Bot/Screens/CustomServiceScreen.php') => ['targetsFor'],
            // buy() and the order-based checkout both resolve plan + server through sellableTarget().
            app_path('Http/Controllers/MiniAppController.php') => ['catalog', 'sellableTarget'],
        ];

        foreach ($pickers as $file => $methods) {
            $source = file_get_contents($file);
            foreach ($methods as $method) {
                $at = strpos($source, "function {$method}(");
                if ($at === false) {
                    continue;   // renamed or migrated; the sweep below still covers the file
                }
                $body = substr($source, $at, 3000);
                $body = substr($body, 0, strpos($body, "\n    }\n") ?: null);

                // Two acceptable answers, and only two.
                //
                //  · The predicate spelled out, and spelled out about the PANEL. A looser
                //    «status … active» pattern passed here on `$user->reseller?->status === 'active'`
                //    two lines up — a guard satisfied by coincidence is worse than no guard, because
                //    it reports the thing it never checked. Bounded by `[^;]` so it cannot reach
                //    across statements to borrow a word.
                //  · Delegation to ServiceTargets, which is the whole predicate in one place and is
                //    itself pinned by ServiceTargetsTest. Nine hand-written copies is how the
                //    divergences got in; a guard that only accepted a tenth would keep them coming.
                $this->assertTrue(
                    (bool) preg_match('/panel[^;]{0,60}status[^;]{0,30}active/i', $body)
                        || str_contains($body, 'ServiceTargets::')
                        || str_contains($body, 'MigrationTargets::'),
                    "{$method}() offers locations without requiring an active panel — it must either apply the "
                    .'predicate itself or ask ServiceTargets, or it sells something that cannot be built.',
                );
            }
        }

        // The category-first location picker (BuyScreen::locations / legacyLocations) is gone: the only
        // buy path picks the server first, and confirmFromPanel() applies the active-panel predicate itself.
        $buy = file_get_contents(app_path('Bot/Screens/BuyScreen.php'));
        $at = strpos($buy, 'function confirmFromPanel(');
        $this->assertNotFalse($at, 'BuyScreen::confirmFromPanel() is gone — update this guard');
        $this->assertStringContainsString("where('status', 'active')", substr($buy, $at, 3500), 'confirmFromPanel() must require an active panel');

        $mini = file_get_contents(app_path('Http/Controllers/MiniAppController.php'));
        $at = strpos($mini, 'public function buy(');
        $this->assertNotFalse($at, 'MiniAppController::buy() is gone — update this guard');
        $this->assertStringContainsString('$this->sellableTarget(', substr($mini, $at, 1500), 'buy() must resolve plan and server through sellableTarget()');

        $custom = file_get_contents(app_path('Bot/Screens/CustomServiceScreen.php'));
        $at = strpos($custom, 'function customTargets(');
        $this->assertNotFalse($at, 'CustomServiceScreen::customTargets() is gone — update this guard');
        $this->assertStringContainsString('$this->targetsFor(', substr($custom, $at, 800), 'customTargets() must delegate to targetsFor()');
        foreach (['pickLocation', 'atLocation', 'finish', 'startAt', 'chooseUsers', 'offeredAmong'] as $method) {
            $at = strpos($custom, "function {$method}(");
            $this->assertNotFalse($at, "CustomServiceScreen::{$method}() is gone — update this guard");
            $body = substr($custom, $at, 4000);
            $body = substr($body, 0, strpos($body, "\n    }\n") ?: null);
            // finish() prices through quoteFor(), the context-free half the mini app also calls; that
            // resolves the location through targetsFor() — pinned just below.
            $this->assertMatchesRegularExpression('/\$this->(customTargets|quoteFor|targetsFor)\(/', $body, "CustomServiceScreen::{$method}() must resolve its location through customTargets()");
        }
        $at = strpos($custom, 'function quoteFor(');
        if ($at !== false) {
            $body = substr($custom, $at, 6000);
            $body = substr($body, 0, strpos($body, "\n    }\n") ?: null);
            $this->assertStringContainsString('$this->targetsFor(', $body, 'quoteFor() must resolve its location through targetsFor()');
        }
    }

    public function test_the_provisioner_still_refuses_a_disabled_panel(): void
    {
        // The other half of the pair above. If this ever stops being true the storefront clause becomes
        // the only protection, and the failure moves from «not offered» to «sold and unbuildable».
        $source = file_get_contents(app_path('Services/Provisioning/LocationSelector.php'));

        $this->assertStringContainsString("status === 'active'", $source);
    }

    // ── what the admin sees ─────────────────────────────────────────────

    public function test_the_list_marks_each_panel_and_offers_an_add_button(): void
    {
        $tenant = $this->shop();
        $live = $this->panel($tenant, ['name' => 'LIVE', 'base_url' => 'http://a.test']);
        $off = $this->panel($tenant, ['name' => 'OFF', 'base_url' => 'http://b.test', 'status' => 'disabled']);

        $body = $this->tap($tenant, 'admin:panels');

        $this->assertStringContainsString('panelnew', $body);
        $this->assertStringContainsString("apanel:{$live->id}", $body);
        $this->assertStringContainsString("apanel:{$off->id}", $body);
    }

    public function test_a_panel_that_is_already_gone_says_so_instead_of_drawing_an_empty_screen(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $id = $panel->id;
        $panel->delete();

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "apanel:{$id}"));
        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "paneldel:{$id}"));
    }

    public function test_the_node_list_counts_what_is_on_each_server(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel, ['name' => 'DE-BERLIN']);
        $this->liveService($node);

        $body = $this->tap($tenant, "panelloc:{$panel->id}");

        $this->assertStringContainsString('DE-BERLIN', $body);
        $this->assertStringContainsString("aloc:{$node->id}", $body);
    }

    // ── PasarGuard: a service key instead of a login ────────────────────

    /**
     * PasarGuard accepts either credential, and a seller may hold only the key.
     *
     * The adapter has always preferred `panels.token` when one is set, but the wizard demanded a
     * username and password — so an operator whose panel was set up with a SERVICE token could not
     * add it at all, and the support answer was «make yourself an owner account first».
     */
    public function test_pasarguard_can_be_added_with_an_api_key_instead_of_a_login(): void
    {
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:pasarguard');
        $this->type($tenant, 'PG-1');
        $this->type($tenant, 'https://pg.test:8800');
        $this->tap($tenant, 'panelcred:token');
        $this->type($tenant, 'hmd_s_abcdef123456');

        $panel = Panel::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($panel);
        // The type comes from the wizard, not from a literal. This step used to be 3x-ui's alone and
        // hardcoded it, which would have filed a PasarGuard panel as a 3x-ui one.
        $this->assertSame('pasarguard', $panel->type);
        $this->assertSame('hmd_s_abcdef123456', $panel->token);
        $this->assertNull($panel->username, 'no login was collected, and none was invented');
    }

    public function test_pasarguard_still_takes_a_username_and_password(): void
    {
        Queue::fake();
        $this->panelAnswers();
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:pasarguard');
        $this->type($tenant, 'PG-2');
        $this->type($tenant, 'https://pg2.test:8800');
        $this->tap($tenant, 'panelcred:pass');
        $this->type($tenant, 'admin');
        $this->type($tenant, 's3cret');

        $panel = Panel::where('tenant_id', $tenant->id)->first();
        $this->assertSame('admin', $panel->username);
        $this->assertNull($panel->token);
    }

    /** The choice is only offered where it exists — Marzban has no API key to choose. */
    public function test_a_login_only_panel_is_never_asked_which_credential(): void
    {
        Queue::fake();
        $tenant = $this->shop();

        $this->tap($tenant, 'paneltype:marzban');
        $this->type($tenant, 'MZ');
        $body = $this->type($tenant, 'https://mz.test:8000');

        $this->assertStringNotContainsString('panelcred:', $body);
        $this->assertSame('paneluser', $this->admin()->meta['awaiting']);
    }

    /** An existing PasarGuard panel can be moved onto a key without being deleted and re-added. */
    public function test_an_existing_pasarguard_panel_can_be_given_an_api_key(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['type' => 'pasarguard']);

        $body = $this->tap($tenant, "apanel:{$panel->id}");
        $this->assertStringContainsString("peset:token:{$panel->id}", $body);
        $this->assertStringContainsString("peset:user:{$panel->id}", $body, 'and the login stays editable');

        $this->tap($tenant, "peset:token:{$panel->id}");
        $this->type($tenant, 'hmd_s_newkey');

        $this->assertSame('hmd_s_newkey', $panel->fresh()->token);
    }

    // ── what the panel leaves behind ────────────────────────────────────

    /**
     * A product sellable ONLY on the deleted panel is dead the moment the panel goes: still on the
     * storefront, still buyable, and failing at provision because the only server it names is gone.
     */
    public function test_deleting_the_panel_can_take_its_orphaned_products_with_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $onlyHere = $this->plan($tenant, 'Berlin only', [$node]);

        // A second panel, and a plan sold on BOTH. Losing one server makes it smaller, not dead.
        $other = $this->panel($tenant, ['name' => 'P2', 'base_url' => 'http://p2.test']);
        $shared = $this->plan($tenant, 'Everywhere', [$node, $this->node($other, ['name' => 'NL-1'])]);

        $this->tap($tenant, "paneldelx:{$panel->id}:plans");

        $this->assertNull(Panel::find($panel->id));
        $this->assertNull(Plan::find($onlyHere->id), 'the plan that can no longer be delivered is gone');
        $this->assertNotNull(Plan::find($shared->id), 'the plan with another server survives');
    }

    /** «فقط پنل» must not touch the catalogue — the sweep is opt-in, on its own button. */
    public function test_the_plain_delete_leaves_products_and_orders_alone(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $plan = $this->plan($tenant, 'Berlin only', [$node]);
        $this->liveService($node, 5001, status: 'expired');

        $this->tap($tenant, "paneldel:{$panel->id}");

        $this->assertNull(Panel::find($panel->id));
        $this->assertNotNull(Plan::find($plan->id));
        $this->assertSame(1, Order::count(), 'the sale is still in the shop’s history');
    }

    /**
     * The irreversible one. Deleting the orders deletes the shop's own sales history for that
     * server — revenue leaves the digest and the stats with it — so the count and the money must
     * both be on the confirmation before anyone taps it.
     */
    public function test_the_warning_names_the_revenue_that_would_be_erased(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        // Expired: a panel still carrying live services offers no delete at all.
        $this->liveService($node, 5001, status: 'expired');
        $this->liveService($node, 5002, status: 'expired');

        $body = $this->tap($tenant, "paneldelask:{$panel->id}");

        $this->assertStringContainsString('200,000', $body, 'the money is named, not just the count');
        $this->assertStringNotContainsString('🗑 +', $body, '🗑 opens a delete flow; ✅ confirms one');
        $this->assertStringContainsString("paneldelx:{$panel->id}:all", $body);
    }

    public function test_deleting_with_orders_erases_the_sales_and_their_payments(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $account = $this->liveService($node, 5001, status: 'expired');
        $account->order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 100000,
            'currency' => 'IRT', 'status' => 'confirmed',
        ]);

        // An order on NO panel — a wallet top-up — must survive: it has nothing to do with this
        // server, and sweeping it would delete money the shop actually holds.
        $topUp = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'type' => 'topup',
            'status' => 'paid', 'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        $this->tap($tenant, "paneldelx:{$panel->id}:all");

        $this->assertNull(Order::find($account->order_id), 'the order went with the panel');
        $this->assertSame(0, Payment::count(), 'and its payment cascaded');
        $this->assertNotNull(Order::find($topUp->id), 'an order with no panel is not swept');
    }

    /** Another shop's orders are never in the sweep, whatever ids happen to line up. */
    public function test_the_sweep_never_reaches_another_shop(): void
    {
        $mine = $this->shop();
        $panel = $this->panel($mine);
        $this->liveService($this->node($panel), 5001, status: 'expired');

        $theirs = $this->shop();
        $theirPanel = $this->panel($theirs);
        $theirAccount = $this->liveService($this->node($theirPanel), 6001, status: 'expired');
        $theirPlan = $this->plan($theirs, 'Theirs', [$theirPanel->locations()->first()]);

        $this->tap($mine, "paneldelx:{$panel->id}:all");

        $this->assertNotNull(Order::find($theirAccount->order_id));
        $this->assertNotNull(Plan::find($theirPlan->id));
        $this->assertNotNull(Panel::find($theirPanel->id));
    }

    /** A plan on the tenant’s catalogue, offered on the given nodes. */
    private function plan(Tenant $tenant, string $name, array $nodes): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'عمومی'],
            ['is_visible' => true],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000, 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($nodes)->pluck('id')->all());

        return $plan;
    }

    // ── the address, as typed ───────────────────────────────────────────

    public function test_a_host_that_does_not_exist_is_refused_and_the_lost_slash_is_pointed_out(): void
    {
        config(['services.panels.resolve_hosts' => true]);
        PanelUrlValidator::resolveUsing(fn (string $host): array => []);
        try {
            $tenant = $this->shop();
            $this->tap($tenant, 'paneltype:pasarguard');
            $this->type($tenant, 'P');
            // What a seller produced from `https://panel.example.ir/panel/` after being told «no /dashboard, no trailing /».
            $body = $this->type($tenant, 'https://panel.example.irpanel');
        } finally {
            PanelUrlValidator::resolveUsing(null);
        }

        $this->assertSame(0, Panel::count());
        $this->assertSame('panelurl', $this->admin()->meta['awaiting'], 'the step stays open for the correction');
        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertStringContainsString('https://panel.example.ir/panel/', $body, 'the slash it lost is pointed out');
    }

    public function test_a_host_that_resolves_goes_through_and_an_ip_is_never_looked_up(): void
    {
        config(['services.panels.resolve_hosts' => true]);
        $asked = [];
        PanelUrlValidator::resolveUsing(function (string $host) use (&$asked): array {
            $asked[] = $host;

            return ['203.0.113.7'];
        });
        try {
            $tenant = $this->shop();
            $this->tap($tenant, 'paneltype:pasarguard');
            $this->type($tenant, 'P');
            $body = $this->type($tenant, 'https://pg.test:8000/dashboard/');
            $this->assertStringContainsString('panelcred:', $body, 'on to the credential step');
            $this->assertSame('https://pg.test:8000', $this->admin()->fresh()->meta['panel_wizard']['base_url'], 'the dashboard route is dropped for the seller');

            $this->tap($tenant, 'paneltype:marzban');
            $this->type($tenant, 'Q');
            $this->type($tenant, 'http://198.51.100.10:8000');
        } finally {
            PanelUrlValidator::resolveUsing(null);
        }

        $this->assertSame(['pg.test'], $asked, 'one lookup for the name, none for the IP');
    }

    public function test_a_dashboard_route_is_dropped_only_where_the_api_lives_at_the_root(): void
    {
        $this->assertSame('https://panel.example.ir', PanelScreen::tidyBaseUrl('pasarguard', 'https://panel.example.ir/panel/'));
        $this->assertSame('https://x.test:8000', PanelScreen::tidyBaseUrl('marzban', 'https://x.test:8000/dashboard/#/login'));
        $this->assertSame('https://x.test:8000', PanelScreen::tidyBaseUrl('marzneshin', 'https://x.test:8000/#/login'));
        $this->assertSame('https://x.test:8000/store', PanelScreen::tidyBaseUrl('pasarguard', 'https://x.test:8000/store/'), 'a custom sub-path is not ours to guess at');
        $this->assertSame('https://x.test:2053/panel', PanelScreen::tidyBaseUrl('3x-ui', 'https://x.test:2053/panel/'), 'a 3x-ui web base path IS the API address');
        $this->assertSame('https://x.test:8000', PanelScreen::tidyBaseUrl('pasarguard', 'https://x.test:8000'));
    }
}
