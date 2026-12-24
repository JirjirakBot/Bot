<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelAdminLimits;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A PasarGuard admin whose own traffic quota is spent refuses every write — and the bot found out
 * only after the customer had paid. Seen in production: a panel sat «limited» (a hair over its quota)
 * with many users on it, and paid orders failed that way. The payloads below are the shape
 * that panel, and another (no users.delete, 35-day expiry cap), actually returned.
 */
class PanelAdminLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 930;

    private const CUSTOMER = 931;

    private const GIB = 1073741824;

    /** What GET /api/admin answers; null = 500. */
    private ?array $admin = null;

    private int $adminCalls = 0;

    private ?Nutgram $sender = null;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PanelAdapterFactory::class);
        Http::fake(function ($request) {
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?? '', '/api/admin')) {
                $this->adminCalls++;

                return $this->admin === null ? Http::response(['detail' => 'boom'], 500) : Http::response($this->admin);
            }

            return Http::response([]);
        });
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── reading the panel ────────────────────────────────────────────────

    public function test_a_limited_operator_is_read_as_production_reported_it(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();

        $r = PanelAdminLimits::refresh($panel);

        $this->assertTrue($r['limited']);
        $this->assertSame(1395957308230, $r['used_bytes']);
        $this->assertSame(1395864371200, $r['limit_bytes']);
        $this->assertSame(116, $r['users']);
        $this->assertTrue($r['can_delete']);
        $this->assertTrue($r['disconnects']);
    }

    public function test_an_override_beats_the_role_and_a_zero_scope_means_no_delete(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->operator([
            'permission_overrides' => ['max_users' => 1000, 'expire_max' => 3024000],
            'role' => $this->role(delete: ['scope' => 0], limits: ['max_users' => 50, 'expire_max' => 15552000]),
        ]);

        $r = PanelAdminLimits::refresh($panel);

        $this->assertSame(3024000, $r['expire_max_seconds'], 'the admin\'s override is what the panel applies');
        $this->assertSame(1000, $r['max_users']);
        $this->assertFalse($r['can_delete']);
    }

    public function test_a_pre_5_5_sudo_admin_is_neither_limited_nor_unable_to_delete(): void
    {
        [, $panel] = $this->shop();
        $this->admin = ['username' => 'root', 'is_sudo' => true];

        $r = PanelAdminLimits::refresh($panel);

        $this->assertFalse($r['limited']);
        $this->assertTrue($r['can_delete']);
        $this->assertTrue($panel->fresh()->acceptsWrites());
    }

    public function test_a_panel_that_cannot_be_read_keeps_its_last_state(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);

        $this->admin = null;   // 500
        $this->assertNull(PanelAdminLimits::refresh($panel->fresh()));

        $this->assertFalse($panel->fresh()->acceptsWrites(), 'a failed read must not reopen sales on a guess');
    }

    public function test_other_panel_types_are_not_asked(): void
    {
        [, $panel] = $this->shop(type: '3x-ui');

        $this->assertNull(PanelAdminLimits::refresh($panel));
        $this->assertSame(0, $this->adminCalls);
    }

    // ── what a limited panel stops ───────────────────────────────────────

    public function test_a_limited_panel_stops_selling_and_reopens_once_raised(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);
        $panel = $panel->fresh();

        $this->assertFalse($panel->hasSaleCapacity());
        $this->assertFalse($panel->renewable());
        $this->assertTrue($panel->allowsRenew(), 'the seller\'s own switch is untouched — the settings screen draws it');
        $this->assertFalse(Panel::whereKey($panel->id)->withinSaleQuota()->exists(), 'the buy menu\'s SQL still offers it');

        $this->admin = $this->operator(['used_traffic' => 10 * self::GIB, 'data_limit' => 2000 * self::GIB]);
        PanelAdminLimits::refresh($panel);
        $panel = $panel->fresh();

        $this->assertTrue($panel->hasSaleCapacity());
        $this->assertTrue($panel->renewable());
        $this->assertTrue(Panel::whereKey($panel->id)->withinSaleQuota()->exists());
    }

    public function test_renewal_is_refused_before_payment_on_a_limited_panel(): void
    {
        [$tenant, $panel] = $this->shop();
        $account = $this->service($tenant, $panel);
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);
        $orders = Order::count();

        $out = $this->tap($tenant, "svcrenew:{$account->id}", self::CUSTOMER);

        $this->assertStringContainsString('تمدید روی این سرور در دسترس نیست', $out);
        $this->assertSame($orders, Order::count(), 'an invoice was raised for a renewal the panel will refuse');
    }

    public function test_extra_volume_is_refused_before_payment_on_a_limited_panel(): void
    {
        [$tenant, $panel] = $this->shop();
        $account = $this->service($tenant, $panel);
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);
        $orders = Order::count();

        $out = $this->tap($tenant, "svcaddgb:{$account->id}:10", self::CUSTOMER);

        $this->assertStringContainsString('این سرور فعلاً تغییری قبول نمی‌کند', $out);
        $this->assertSame($orders, Order::count());
    }

    // ── telling the owner ────────────────────────────────────────────────

    public function test_the_owner_hears_once_when_limited_and_once_when_it_recovers(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);
        PanelAdminLimits::refresh($panel->fresh());

        $sent = $this->sent();
        $this->assertSame(1, substr_count($sent, 'سهمیهٔ ادمین پنل تمام شد'), 'repeated on every read');
        $this->assertStringContainsString('همین حالا قطع هستند', $sent, 'the disconnect is the part the owner must not miss');

        $this->admin = $this->operator(['used_traffic' => 10 * self::GIB, 'data_limit' => 2000 * self::GIB]);
        PanelAdminLimits::refresh($panel->fresh());
        PanelAdminLimits::refresh($panel->fresh());

        $this->assertSame(1, substr_count($this->sent(), 'پنل دوباره قبول می‌کند'));
    }

    public function test_the_owner_is_warned_at_80_percent_once_and_again_only_after_it_drops(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->operator(['used_traffic' => 850 * self::GIB, 'data_limit' => 1000 * self::GIB]);
        PanelAdminLimits::refresh($panel);
        $this->admin['used_traffic'] = 900 * self::GIB;
        PanelAdminLimits::refresh($panel->fresh());
        $this->assertSame(1, substr_count($this->sent(), 'رو به اتمام است'));

        $this->admin['used_traffic'] = 100 * self::GIB;   // reset on the panel
        PanelAdminLimits::refresh($panel->fresh());
        $this->admin['used_traffic'] = 820 * self::GIB;
        PanelAdminLimits::refresh($panel->fresh());
        $this->assertSame(2, substr_count($this->sent(), 'رو به اتمام است'));
    }

    public function test_a_missing_delete_permission_is_named_once(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->operator(['role' => $this->role(delete: ['scope' => 0])]);
        PanelAdminLimits::refresh($panel);
        PanelAdminLimits::refresh($panel->fresh());

        $this->assertSame(1, substr_count($this->sent(), 'users.delete'));
    }

    public function test_the_capacity_switch_silences_the_notices_but_not_the_block(): void
    {
        [, $panel] = $this->shop(['notify_capacity' => false]);
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);

        $this->assertStringNotContainsString('سهمیهٔ ادمین', $this->sent());
        $this->assertFalse($panel->fresh()->acceptsWrites());
    }

    public function test_the_panel_card_shows_the_quota_cap_and_delete_right(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->admin = $this->operator([
            'used_traffic' => 834 * self::GIB, 'data_limit' => 1000 * self::GIB,
            'permission_overrides' => ['expire_max' => 3024000],
            'role' => $this->role(delete: ['scope' => 0]),
        ]);
        PanelAdminLimits::refresh($panel);

        $card = $this->tap($tenant, "apanel:{$panel->id}", self::ADMIN);

        $this->assertStringContainsString('۸۳۴ از ۱۰۰۰ گیگ (۸۳٪)', $card);
        $this->assertStringContainsString('۳۵ روز', $card);
        $this->assertStringContainsString('اجازهٔ حذف کاربر ندارد', $card);
    }

    // ── the schedule ─────────────────────────────────────────────────────

    public function test_the_sweep_reads_only_live_pasarguard_panels_of_open_shops_with_monitoring_on(): void
    {
        $this->admin = $this->limitedAdmin();
        [, $read] = $this->shop();
        [, $xui] = $this->shop(type: '3x-ui');
        [, $monitorOff] = $this->shop(['cron_monitor' => false]);
        [$suspended, $closed] = $this->shop();
        $suspended->update(['status' => 'suspended']);
        [, $disabled] = $this->shop();
        $disabled->update(['status' => 'disabled']);

        $this->artisan('bot:panel-admin-limits')->assertSuccessful();   // sync queue: jobs run inline

        $this->assertFalse($read->fresh()->acceptsWrites());
        foreach ([$xui, $monitorOff, $closed, $disabled] as $p) {
            $this->assertFalse(PanelAdminLimits::blocked($p->fresh()), "panel {$p->id} should not have been read");
        }
        $this->assertSame(1, $this->adminCalls);
    }

    public function test_the_connection_test_rereads_the_limits(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);

        $this->admin = $this->operator(['used_traffic' => 1, 'data_limit' => 2000 * self::GIB]);
        $this->tap($tenant, "paneltest:{$panel->id}", self::ADMIN);

        $this->assertTrue($panel->fresh()->acceptsWrites(), 'an owner who had the quota raised could not reopen sales');
    }

    public function test_a_notice_owed_while_the_alert_was_off_is_given_once_it_is_on(): void
    {
        [$tenant, $panel] = $this->shop(['notify_capacity' => false]);
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);

        $tenant->update(['switches' => ['notify_capacity' => true]]);
        PanelAdminLimits::refresh($panel->fresh());

        $this->assertSame(1, substr_count($this->sent(), 'سهمیهٔ ادمین پنل تمام شد'), 'marked as told while the alert was off');
    }

    public function test_a_panel_that_stops_being_read_does_not_stay_blocked(): void
    {
        [, $panel] = $this->shop();
        $this->admin = $this->limitedAdmin();
        PanelAdminLimits::refresh($panel);
        $panel->fresh()->update(['type' => '3x-ui']);

        PanelAdminLimits::refresh($panel->fresh());

        $this->assertTrue($panel->fresh()->acceptsWrites(), 'a block nothing will ever re-read');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0: Tenant, 1: Panel} */
    private function shop(array $switches = [], string $type = 'pasarguard'): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "lim{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:M{$n}", 'bot_username' => "limbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        foreach ([self::ADMIN, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'U']);
        }
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => "پنل {$n}",
            'base_url' => "http://pg{$n}.test", 'token' => 'KEY', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel];
    }

    private function service(Tenant $tenant, Panel $panel): Account
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'svc-'.$order->id, 'status' => 'active', 'expires_at' => now()->addDays(10),
            'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
        ]);
    }

    private function limitedAdmin(): array
    {
        return $this->operator([
            'total_users' => 116, 'used_traffic' => 1395957308230, 'data_limit' => 1395864371200,
            'status' => 'limited', 'is_limited' => true,
        ]);
    }

    private function operator(array $over = []): array
    {
        return array_replace([
            'id' => 28, 'username' => 'bot', 'total_users' => 10, 'used_traffic' => 0, 'data_limit' => null,
            'status' => 'active', 'is_limited' => false, 'is_disabled' => false,
            'permission_overrides' => ['max_users' => null, 'expire_max' => null],
            'role' => $this->role(),
        ], $over);
    }

    private function role(array $delete = ['scope' => 1], array $limits = []): array
    {
        return [
            'id' => 3, 'name' => 'operator', 'is_owner' => false,
            'permissions' => ['users' => ['create' => true, 'read' => ['scope' => 1], 'delete' => $delete]],
            'limits' => array_replace(['max_users' => null, 'expire_max' => null], $limits),
            'disconnect_users_when_limited' => true,
        ];
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]));

        return self::decode($bot);
    }

    private function sent(): string
    {
        return self::decode($this->sender);
    }

    private static function decode(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }
}
