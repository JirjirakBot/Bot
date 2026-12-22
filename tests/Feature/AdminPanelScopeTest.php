<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\StatsScreen;
use App\Filament\Pages\ShopSettings;
use App\Filament\Store\Resources\Orders\OrderResource;
use App\Filament\Store\Widgets\AnalyticsKpis;
use App\Filament\Store\Widgets\SalesByPanelTable;
use App\Filament\Store\Widgets\ShopOverview;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Models\User;
use App\Support\AdminNotifier;
use App\Support\AdminPanelScope;
use App\Support\TelegramSender;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🖥 پنل‌های قابل مشاهده»: the owner limits an admin to some panels — that admin's sales stats and
 * sale/renewal notices then cover those panels only, and nothing that adds up the whole shop.
 *
 * The request: «من دلم نمی‌خواد ادمینم بدونه از فلان پنل چقدر فروش دارم، ولی می‌خوام آمار هم بتونه ببینه».
 */
class AdminPanelScopeTest extends TestCase
{
    use RefreshDatabase;

    /** Full admin — the owner. Ten digits on purpose: a numeric-string key array_merge would renumber. */
    private const OWNER = 7292317827;

    /** Holds stats and tickets: not a full admin, so the owner may limit their panels. */
    private const AGENT = 6901355590;

    private const SALES_CHAT = -100777;

    private const TOKEN = '1:PANELSCOPE';

    private Tenant $tenant;

    private Panel $germany;

    private Panel $holland;

    private BotUser $customer;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->fake = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $this->fake);

        $this->tenant = Tenant::create([
            'slug' => 'pscope', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'pscopebot', 'created_at' => now()->subDays(40),
            'branding' => [
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::AGENT],
                'admin_scopes' => [(string) self::AGENT => ['stats', 'tickets']],
            ],
        ]);
        foreach ([self::OWNER, self::AGENT] as $id) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }
        $this->customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        $this->germany = $this->panel('آلمان-ویژه');
        $this->holland = $this->panel('هلند-مخفی');
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function panel(string $name, ?Tenant $tenant = null): Panel
    {
        return Panel::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://p.test', 'token' => 'T', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** A paid order with its service on `$panel` (null = a sale on no panel, like a ready-config pool). */
    private function sale(int $amount, ?Panel $panel, string $when = 'now'): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id,
            'type' => 'new', 'status' => 'active', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $at = $when === 'yesterday' ? now()->subDay()->setTime(12, 0) : now();
        $order->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        if ($panel) {
            Account::create([
                'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'panel_id' => $panel->id,
                'order_id' => $order->id, 'external_id' => 'acc'.$order->id, 'status' => 'active',
            ]);
        }

        return $order;
    }

    private function limitAgentTo(Panel ...$panels): void
    {
        AdminPanelScope::set($this->tenant, self::AGENT, array_map(fn (Panel $p) => $p->id, $panels));
    }

    private function withSalesChannel(): void
    {
        $branding = $this->tenant->branding;
        $branding['notify_channels'] = ['sales' => ['chat_id' => self::SALES_CHAT, 'title' => 'Sales']];
        $this->tenant->update(['branding' => $branding]);
    }

    /** @return list<int> chat ids that got a sendMessage, sorted */
    private function sentTo(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out[] = (int) (TelegramRequests::decode($r['request'])['chat_id'] ?? 0);
            }
        }
        sort($out);

        return $out;
    }

    // ── The rule ────────────────────────────────────────────────────────

    public function test_a_limited_admin_sees_only_their_panels_and_a_full_admin_is_never_limited(): void
    {
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant, self::AGENT), 'nobody is limited until the owner says so');

        $this->limitAgentTo($this->germany);

        $this->assertSame([$this->germany->id], AdminPanelScope::panelsFor($this->tenant, self::AGENT));
        $this->assertArrayHasKey((string) self::AGENT, $this->tenant->fresh()->branding[AdminPanelScope::KEY], 'stored under the id, not renumbered');
        $this->assertTrue(AdminPanelScope::sees($this->tenant, self::AGENT, $this->germany->id));
        $this->assertFalse(AdminPanelScope::sees($this->tenant, self::AGENT, $this->holland->id));
        $this->assertFalse(AdminPanelScope::sees($this->tenant, self::AGENT, null), 'a sale on no panel is not theirs');
        $this->assertFalse(AdminPanelScope::seesAny($this->tenant, self::AGENT, []));

        // A list left behind on an admin who is later given every section does not bind them.
        $branding = $this->tenant->branding;
        $branding[AdminPanelScope::KEY][(string) self::OWNER] = [$this->germany->id];
        $this->tenant->update(['branding' => $branding]);
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::OWNER));

        AdminPanelScope::set($this->tenant, self::AGENT, null);
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant, self::AGENT));
    }

    /**
     * Two quick taps on two panels: each request loaded the shop before the other saved. The toggle
     * reads the list it changes under the lock, so the second tap cannot write back the first one's
     * panel from its stale copy.
     */
    public function test_two_overlapping_panel_toggles_both_stick(): void
    {
        $third = $this->panel('ترکیه');
        $staleA = $this->tenant->fresh();
        $staleB = $this->tenant->fresh();
        $shop = [$this->germany->id, $this->holland->id, $third->id];

        $this->assertFalse(AdminPanelScope::toggle($staleA, self::AGENT, $this->germany->id, $shop));
        $this->assertFalse(AdminPanelScope::toggle($staleB, self::AGENT, $this->holland->id, $shop));

        $this->assertSame([$third->id], AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));
        $this->assertTrue(AdminPanelScope::toggle($this->tenant, self::AGENT, $this->holland->id, $shop), 'a second tap turns it back on');
        $this->assertEqualsCanonicalizing([$third->id, $this->holland->id], AdminPanelScope::panelsFor($this->tenant, self::AGENT));
    }

    // ── Notices ─────────────────────────────────────────────────────────

    public function test_a_sale_on_a_hidden_panel_skips_the_shared_channel_and_reaches_only_admins_who_may_see_it(): void
    {
        $this->withSalesChannel();
        $this->limitAgentTo($this->germany);

        AdminNotifier::send($this->tenant->fresh(), 'sale on holland', stream: 'sales', panels: [$this->holland->id]);

        $this->assertSame([self::OWNER], $this->sentTo(), 'only the owner hears of it; the channel the agent reads is skipped');
    }

    public function test_a_sale_every_admin_may_see_still_goes_to_the_channel(): void
    {
        $this->withSalesChannel();
        $this->limitAgentTo($this->germany);

        AdminNotifier::send($this->tenant->fresh(), 'sale on germany', stream: 'sales', panels: [$this->germany->id]);

        $this->assertSame([self::SALES_CHAT], $this->sentTo());
    }

    public function test_a_shop_that_limited_nobody_routes_as_before(): void
    {
        $this->withSalesChannel();

        AdminNotifier::send($this->tenant->fresh(), 'sale', stream: 'sales', panels: [$this->holland->id]);
        AdminNotifier::send($this->tenant->fresh(), 'digest', stream: 'sales', panels: []);

        $this->assertSame([self::SALES_CHAT, self::SALES_CHAT], $this->sentTo());
    }

    public function test_the_dm_fallback_never_reaches_a_limited_admin(): void
    {
        $this->limitAgentTo($this->germany);

        // No channel: DMs. A whole-shop message (`panels: []`) reaches the owner, never the agent.
        AdminNotifier::send($this->tenant->fresh(), 'whole shop', stream: 'reports', panels: []);
        $this->assertSame([self::OWNER], $this->sentTo());

        // A sale on the agent's own panel reaches both.
        $this->fake->clearCache();
        AdminNotifier::send($this->tenant->fresh(), 'germany', stream: 'sales', panels: [$this->germany->id]);
        $this->assertContains(self::AGENT, $this->sentTo());
    }

    public function test_the_provisioning_sale_notice_carries_the_panel_the_service_is_on(): void
    {
        $this->limitAgentTo($this->germany);
        $notify = new ReflectionMethod(ProvisionAccountJob::class, 'notifyAdmins');

        $hidden = $this->sale(50000, $this->holland);
        $notify->invoke(new ProvisionAccountJob($hidden->id), $hidden->fresh(), Account::where('order_id', $hidden->id)->first());
        $this->assertNotContains(self::AGENT, $this->sentTo(), 'a sale on a hidden panel is not announced to the limited admin');
        $this->assertContains(self::OWNER, $this->sentTo());

        $mine = $this->sale(60000, $this->germany);
        $notify->invoke(new ProvisionAccountJob($mine->id), $mine->fresh(), Account::where('order_id', $mine->id)->first());
        $this->assertContains(self::AGENT, $this->sentTo(), 'a sale on their own panel is');
    }

    public function test_the_nightly_digest_is_kept_from_a_limited_admin(): void
    {
        $this->limitAgentTo($this->germany);
        $this->sale(80000, $this->holland, 'yesterday');

        $this->artisan('bot:sales-digest')->assertSuccessful();

        $this->assertNotContains(self::AGENT, $this->sentTo());
    }

    // ── The bot's stats ─────────────────────────────────────────────────

    public function test_the_limited_headline_adds_up_only_the_allowed_panels(): void
    {
        $this->sale(70000, $this->germany);
        $this->sale(30000, $this->holland);
        $this->sale(5000, null);
        $this->sale(40000, $this->germany, 'yesterday');

        [$today, $w7, , $all, $active, $expired] = StatsScreen::limitedHeadline($this->tenant, [$this->germany->id]);
        [$yesterday] = StatsScreen::limitedHeadline($this->tenant, [$this->germany->id], true);

        $this->assertSame(['n' => 1, 's' => 70000], $today);
        $this->assertSame(['n' => 2, 's' => 110000], $w7);
        $this->assertSame(['n' => 2, 's' => 110000], $all);
        $this->assertSame(['n' => 1, 's' => 40000], $yesterday);
        $this->assertSame(2, $active);
        $this->assertSame(0, $expired);
        $this->assertSame([['n' => 0, 's' => 0], ['n' => 0, 's' => 0], ['n' => 0, 's' => 0], ['n' => 0, 's' => 0], 0, 0], StatsScreen::limitedHeadline($this->tenant, []));
    }

    public function test_the_stats_screen_shows_a_limited_admin_their_panels_only(): void
    {
        $this->sale(70000, $this->germany);
        $this->sale(30000, $this->holland);
        $this->limitAgentTo($this->germany);

        $agent = $this->tap('admin:stats', self::AGENT);
        $this->assertStringContainsString('70,000', $agent);
        $this->assertStringNotContainsString('100,000', $agent, 'the shop total is not shown');
        $this->assertStringNotContainsString('هلند-مخفی', $agent);

        $panels = $this->tap('stats:panels', self::AGENT);
        $this->assertStringContainsString('آلمان-ویژه', $panels);
        $this->assertStringNotContainsString('هلند-مخفی', $panels);

        $owner = $this->tap('stats:panels', self::OWNER);
        $this->assertStringContainsString('آلمان-ویژه', $owner);
        $this->assertStringContainsString('هلند-مخفی', $owner, 'the owner still sees every panel');
        $this->assertStringContainsString('100,000', $this->tap('admin:stats', self::OWNER));
    }

    public function test_whole_shop_breakdowns_refuse_a_limited_admin(): void
    {
        $this->limitAgentTo($this->germany);

        foreach (['stats:plans', 'stats:sources', 'stats:rails', 'stats:top', 'stats:trial', 'stats:expiring', 'stats:feedback', 'stats:groups', 'stats:resellers'] as $screen) {
            $this->assertStringContainsString('کل فروشگاه را نشان می‌دهد', $this->tap($screen, self::AGENT), "{$screen} let a limited admin in");
        }
        $this->assertStringNotContainsString('کل فروشگاه را نشان می‌دهد', $this->tap('stats:plans', self::OWNER));
    }

    // ── The owner's picker ──────────────────────────────────────────────

    public function test_the_owner_turns_panels_off_and_on_and_back_to_all(): void
    {
        $out = $this->tap('admpnl:'.self::AGENT, self::OWNER);
        $this->assertStringContainsString('🟢 آلمان-ویژه', $out);
        $this->assertStringContainsString('🟢 هلند-مخفی', $out);

        // The first «off» from «every panel» keeps every other panel on.
        $out = $this->tap('admpnlt:'.self::AGENT.':'.$this->holland->id, self::OWNER);
        $this->assertSame([$this->germany->id], AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));
        $this->assertStringContainsString('🔴 هلند-مخفی', $out);
        $this->assertSame(1, AuditLog::where('action', 'admins.panels')->count());

        $this->tap('admpnlt:'.self::AGENT.':'.$this->holland->id, self::OWNER);
        $this->assertEqualsCanonicalizing([$this->germany->id, $this->holland->id], AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));

        // A panel added afterwards stays off for a limited admin until the owner turns it on.
        $later = $this->panel('ترکیه');
        $this->assertFalse(AdminPanelScope::sees($this->tenant->fresh(), self::AGENT, $later->id));

        $this->tap('admpnla:'.self::AGENT, self::OWNER);
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));
        $this->assertArrayNotHasKey(AdminPanelScope::KEY, $this->tenant->fresh()->branding);
    }

    public function test_the_picker_refuses_a_limited_admin_a_full_admin_target_and_another_shops_panel(): void
    {
        $other = Tenant::create(['slug' => 'other', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'branding' => []]);
        $foreign = $this->panel('خارجی', $other);

        // The agent is not a full admin: no picker, no toggles.
        $this->tap('admpnlt:'.self::AGENT.':'.$this->holland->id, self::AGENT);
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));

        // A full admin cannot be limited.
        $this->assertStringContainsString('دسترسی کامل', $this->tap('admpnl:'.self::OWNER, self::OWNER));
        $this->tap('admpnlt:'.self::OWNER.':'.$this->holland->id, self::OWNER);
        $this->assertArrayNotHasKey(AdminPanelScope::KEY, $this->tenant->fresh()->branding);

        // A crafted id of another shop's panel changes nothing.
        $this->tap('admpnlt:'.self::AGENT.':'.$foreign->id, self::OWNER);
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT));
    }

    public function test_removing_an_admin_drops_their_panel_list(): void
    {
        $this->limitAgentTo($this->germany);

        $this->tap('admdel:'.self::AGENT, self::OWNER);

        $this->assertArrayNotHasKey((string) self::AGENT, (array) ($this->tenant->fresh()->branding[AdminPanelScope::KEY] ?? []));
    }

    // ── The mini app and the web console ────────────────────────────────

    public function test_the_mini_app_stats_of_a_limited_admin_cover_their_panels_only(): void
    {
        $this->sale(70000, $this->germany);
        $this->sale(30000, $this->holland);
        $this->sale(20000, $this->germany, 'yesterday');
        $this->limitAgentTo($this->germany);

        $json = $this->miniApp('staffStats', self::AGENT)->assertOk()->json();

        $this->assertTrue($json['limited']);
        $this->assertSame(['count' => 1, 'revenue' => 70000, 'free' => 0, 'freeExtensions' => 0, 'walletLoads' => 0], $json['today']);
        $this->assertSame(20000, $json['yesterday']['revenue']);
        $this->assertSame(90000, $json['all']['revenue']);
        $this->assertNull($json['vsAverage']['today']);
        $this->assertSame(0, $json['customers']['total']);
        $this->assertSame([], $json['byPlan']);
        $this->assertSame([], $json['bySource']);
        $this->assertSame(['آلمان-ویژه'], array_column($json['byPanel'], 'label'));
        $this->assertStringNotContainsString('هلند', json_encode($json, JSON_UNESCAPED_UNICODE));

        $owner = $this->miniApp('staffStats', self::OWNER)->assertOk()->json();
        $this->assertArrayNotHasKey('limited', $owner);
        $this->assertSame(100000, $owner['today']['revenue']);
    }

    public function test_the_web_console_keeps_whole_shop_figures_from_a_limited_admin(): void
    {
        [$agent] = TenantAdmin::issueFor($this->tenant, self::AGENT, 'Agent');
        Filament::setCurrentPanel('store');
        auth('store')->login($agent);

        $this->assertTrue(AnalyticsKpis::canView(), 'an unlimited stats admin sees the dashboard');

        $this->limitAgentTo($this->germany);
        auth('store')->user()->tenant->refresh();

        foreach ([AnalyticsKpis::class, SalesByPanelTable::class, ShopOverview::class] as $widget) {
            $this->assertFalse($widget::canView(), "{$widget} showed the whole shop to a limited admin");
        }
    }

    /**
     * The order list carries every panel's sales and a shop-wide «فروش ۳۰ روز» on top: beside the
     * bot's filtered 30-day figure, the hidden panels come out by subtraction. With «stats» alone a
     * limited admin is kept out of it; «finance» still opens it, as the picker says.
     */
    public function test_the_web_order_list_is_closed_to_a_limited_admin_who_only_has_stats(): void
    {
        [$agent] = TenantAdmin::issueFor($this->tenant, self::AGENT, 'Agent');
        Filament::setCurrentPanel('store');
        auth('store')->login($agent);

        $this->assertTrue(OrderResource::canViewAny(), 'an unlimited stats admin reads the orders');

        $this->limitAgentTo($this->germany);
        auth('store')->user()->tenant->refresh();
        $this->assertFalse(OrderResource::canViewAny(), 'the order list showed every panel to a limited admin');

        $branding = $this->tenant->fresh()->branding;
        $branding['admin_scopes'][(string) self::AGENT] = ['stats', 'tickets', 'finance'];
        $this->tenant->update(['branding' => $branding]);
        auth('store')->user()->tenant->refresh();
        $this->assertTrue(OrderResource::canViewAny(), '«finance» opens the orders, panel limit or not');
    }

    /** Removing an admin outside the bot drops their panel limit too, so re-adding them starts from every panel. */
    public function test_removing_an_admin_in_the_shop_settings_drops_their_panel_limit(): void
    {
        $this->limitAgentTo($this->germany);
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'root@b.com', 'password' => 'password']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertSame($this->tenant->id, Tenant::root()?->id, 'the settings page edits this shop');
        $edit = fn () => Livewire::test(ShopSettings::class);

        $edit()->call('save')->assertHasNoFormErrors();
        $this->assertSame([$this->germany->id], AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT), 'a save that keeps the admin keeps their limit');

        $edit()->set('data.branding.admin_ids', [(string) self::OWNER])->call('save')->assertHasNoFormErrors();
        $this->assertArrayNotHasKey((string) self::AGENT, $this->tenant->fresh()->branding[AdminPanelScope::KEY] ?? [], 'the removed admin\'s limit stayed behind');

        $edit()->set('data.branding.admin_ids', [(string) self::OWNER, (string) self::AGENT])->call('save')->assertHasNoFormErrors();
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT), 're-added, the old limit came back');
    }

    public function test_removing_an_admin_in_the_shop_settings_drops_their_scope_and_exemptions_too(): void
    {
        $this->limitAgentTo($this->germany);
        $branding = $this->tenant->fresh()->branding;
        $branding['admin_scopes'][(string) self::AGENT] = ['finance'];
        $branding['admin_exemptions'][(string) self::AGENT] = ['receipts'];
        $this->tenant->forceFill(['branding' => $branding])->save();
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'root@b.com', 'password' => 'password']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ShopSettings::class)
            ->set('data.branding.admin_ids', [(string) self::OWNER])->call('save')->assertHasNoFormErrors();

        // As the bot's «ادمین‌ها» screen does: re-added later, they start from full access.
        $after = $this->tenant->fresh()->branding;
        $this->assertArrayNotHasKey((string) self::AGENT, $after['admin_scopes'] ?? [], 'the removed admin\'s scope stayed behind');
        $this->assertArrayNotHasKey((string) self::AGENT, $after['admin_exemptions'] ?? [], 'the removed admin\'s exemptions stayed behind');
    }

    public function test_removing_an_admin_from_the_console_drops_their_panel_limit(): void
    {
        $this->limitAgentTo($this->germany);

        $this->artisan('bot:tenant-admin', ['tenant' => (string) $this->tenant->id, 'telegram_id' => (string) self::AGENT, '--remove' => true])->assertSuccessful();
        $this->assertArrayNotHasKey((string) self::AGENT, $this->tenant->fresh()->branding[AdminPanelScope::KEY] ?? []);

        $this->artisan('bot:tenant-admin', ['tenant' => (string) $this->tenant->id, 'telegram_id' => (string) self::AGENT])->assertSuccessful();
        $this->assertNull(AdminPanelScope::panelsFor($this->tenant->fresh(), self::AGENT), 're-added, the old limit came back');
    }

    // ── Harness ─────────────────────────────────────────────────────────

    private function miniApp(string $path, int $as)
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAps', 'user' => json_encode(['id' => $as, 'first_name' => 'T'])];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return $this->postJson("/app/pscope/api/{$path}", ['initData' => http_build_query($params)]);
    }

    private function tap(string $data, int $from): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    /** @param array<string, mixed> $payload */
    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
