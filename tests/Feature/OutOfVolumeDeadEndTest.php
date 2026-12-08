<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Support\ServiceWayForward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A service out of volume on a server that neither renews it nor sells it more: the customer is shown
 * the one way forward left, and the owner is told how many are standing there.
 *
 * Seen in production: hundreds of customers on one shop's server, out of volume with days still on the clock,
 * each offered two buttons that both answered «not available here».
 */
class OutOfVolumeDeadEndTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 970;

    private const CUSTOMER = 971;

    private ?Nutgram $sender = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── the helper ───────────────────────────────────────────────────────

    public function test_the_ways_forward_are_only_the_ones_the_server_offers(): void
    {
        $tenant = $this->shop();
        $open = $this->service($tenant, $this->panel($tenant));
        $volumeOnly = $this->service($tenant, $this->panel($tenant, ['no_renew' => true]));
        $none = $this->service($tenant, $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]));

        $this->assertSame(['➕ افزایش حجم', '🔄 تمدید سرویس'], array_keys(ServiceWayForward::options($open)));
        $this->assertSame(['➕ افزایش حجم'], array_keys(ServiceWayForward::options($volumeOnly)));
        $this->assertSame(['🛒 خرید سرویس جدید' => 'menu:buy'], ServiceWayForward::options($none));
        $this->assertTrue(ServiceWayForward::stuck($none));
        $this->assertFalse(ServiceWayForward::stuck($volumeOnly));
    }

    public function test_a_panel_refusing_writes_sells_no_volume_either(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['no_renew' => true, 'writes_blocked' => true]);

        $this->assertTrue(ServiceWayForward::stuck($this->service($tenant, $panel)), 'offered volume on a panel that refuses every write');
    }

    public function test_the_shops_renew_switch_closes_renewal_everywhere_it_is_offered(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['renew' => false]]);
        $account = $this->service($tenant->fresh(), $this->panel($tenant, ['sell_extra_gb' => false]));

        $this->assertSame(['🛒 خرید سرویس جدید' => 'menu:buy'], ServiceWayForward::options($account->fresh()), 'renew offered with renewals switched off shop-wide');
        $card = $this->tap($tenant, "svc:{$account->id}");
        $this->assertStringNotContainsString("svcrenew:{$account->id}", $card);
        $this->assertStringContainsString('خرید سرویس جدید', $card);
    }

    public function test_with_selling_closed_too_the_way_forward_is_support(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['sales' => false]]);
        $stuck = $this->service($tenant->fresh(), $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]));

        $this->assertSame(['🆘 پشتیبانی' => 'menu:support'], ServiceWayForward::options($stuck->fresh()));
        $this->assertStringContainsString('پشتیبانی', ServiceWayForward::exhaustedText($stuck->fresh()));
        $this->assertStringContainsString('menu:support', $this->tap($tenant, "svc:{$stuck->id}"));
    }

    public function test_a_pool_config_without_a_panel_is_not_offered_a_renewal_that_refuses(): void
    {
        $tenant = $this->shop();
        $pool = $this->service($tenant, $this->panel($tenant));
        $pool->update(['panel_id' => null]);

        $this->assertTrue(ServiceWayForward::stuck($pool->fresh()));
        $this->assertSame(['🛒 خرید سرویس جدید' => 'menu:buy'], ServiceWayForward::options($pool->fresh()));
    }

    // ── the service card ─────────────────────────────────────────────────

    public function test_a_stuck_service_card_offers_a_new_service(): void
    {
        $tenant = $this->shop();
        $stuck = $this->service($tenant, $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]));

        $card = $this->tap($tenant, "svc:{$stuck->id}");

        $this->assertStringContainsString('menu:buy', $card);
        $this->assertStringContainsString('خرید سرویس جدید', $card);
        $this->assertStringNotContainsString("svcrenew:{$stuck->id}", $card);
    }

    public function test_a_service_with_a_way_forward_is_not_offered_a_new_one(): void
    {
        $tenant = $this->shop();
        $fine = $this->service($tenant, $this->panel($tenant));

        $this->assertStringNotContainsString('خرید سرویس جدید', $this->tap($tenant, "svc:{$fine->id}"));
    }

    public function test_an_active_service_on_a_closed_server_is_not_pushed_to_buy_again(): void
    {
        $tenant = $this->shop();
        $active = $this->service($tenant, $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]), status: 'active');

        $this->assertStringNotContainsString('خرید سرویس جدید', $this->tap($tenant, "svc:{$active->id}"), 'a working service told to buy a new one');
    }

    // ── the owner's report ───────────────────────────────────────────────

    public function test_the_report_names_the_server_where_customers_are_stuck(): void
    {
        $tenant = $this->shop();
        $closed = $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false], 'سرور بسته');
        $open = $this->panel($tenant, [], 'سرور باز');
        foreach (range(1, ServiceWayForward::REPORT_MIN) as $i) {
            $this->service($tenant, $closed);
            $this->service($tenant, $open);
        }

        $text = $this->digest();

        $this->assertStringContainsString(ServiceWayForward::REPORT_MIN.' مشتری روی سرور «سرور بسته', $text);
        $this->assertStringContainsString("notice:apanel:{$closed->id}", $text);
        $this->assertStringNotContainsString('سرور باز', $text, 'a server with ways forward was named');
    }

    public function test_the_stuck_servers_button_does_not_push_out_the_ticket_queue_button(): void
    {
        // Two sections of the report add buttons to one keyboard; neither may replace the other's.
        $tenant = $this->shop();
        $closed = $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]);
        foreach (range(1, ServiceWayForward::REPORT_MIN) as $i) {
            $this->service($tenant, $closed);
        }
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'subject' => 'وصل نمیشه',
            'status' => 'open', 'last_message_at' => now()->subHours(30),
        ]);

        $text = $this->digest();

        $this->assertStringContainsString("notice:apanel:{$closed->id}", $text);
        $this->assertStringContainsString('notice:admin:tickets', $text, 'the ticket queue button was dropped');
    }

    public function test_the_report_counts_only_the_shops_own_customers(): void
    {
        $tenant = $this->shop();
        $closed = $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]);
        foreach (range(1, ServiceWayForward::REPORT_MIN - 1) as $i) {
            $this->service($tenant, $closed);
        }
        // A reseller bot's customer on the same server buys through the reseller's menu.
        $sub = Tenant::create(['slug' => 'sub'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT', 'parent_tenant_id' => $tenant->id]);
        $subUser = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 99001, 'first_name' => 'S']);
        $order = Order::create(['tenant_id' => $sub->id, 'bot_user_id' => $subUser->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);
        Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $subUser->id, 'panel_id' => $closed->id, 'order_id' => $order->id,
            'external_id' => 'sub1', 'status' => 'limited', 'expires_at' => now()->addDays(5), 'used_traffic_bytes' => 1, 'data_limit_gb' => 1,
        ]);

        $this->assertSame([], ServiceWayForward::stuckByPanel($tenant->id)->all(), 'a reseller\'s customer was counted in the shop\'s report');
    }

    public function test_fair_use_services_on_a_server_that_sells_volume_but_does_not_renew_are_stuck(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['no_renew' => true]);   // sells volume, never to fair-use services
        foreach (range(1, ServiceWayForward::REPORT_MIN) as $i) {
            $this->service($tenant, $panel)->update(['meta' => ['fair_use' => true]]);
        }
        $this->service($tenant, $panel);   // a metered one: it can buy volume, not stuck

        $rows = ServiceWayForward::stuckByPanel($tenant->id);
        $this->assertSame(ServiceWayForward::REPORT_MIN, $rows->first()['count'] ?? 0);
    }

    public function test_the_report_names_at_most_a_few_servers_and_words_a_blocked_panel_apart(): void
    {
        $tenant = $this->shop();
        foreach (range(1, ServiceWayForward::REPORT_MAX_PANELS + 2) as $n) {
            $panel = $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]);
            foreach (range(1, ServiceWayForward::REPORT_MIN) as $i) {
                $this->service($tenant, $panel);
            }
        }
        $this->assertCount(ServiceWayForward::REPORT_MAX_PANELS, ServiceWayForward::stuckByPanel($tenant->id));

        $other = $this->shop();
        $blocked = $this->panel($other, ['writes_blocked' => true]);
        foreach (range(1, ServiceWayForward::REPORT_MIN) as $i) {
            $this->service($other, $blocked);
        }
        $this->assertStringContainsString('سهمیهٔ ادمین این پنل', $this->digest());
    }

    public function test_a_handful_is_not_worth_a_line(): void
    {
        $tenant = $this->shop();
        $closed = $this->panel($tenant, ['no_renew' => true, 'sell_extra_gb' => false]);
        foreach (range(1, ServiceWayForward::REPORT_MIN - 1) as $i) {
            $this->service($tenant, $closed);
        }

        $this->assertStringNotContainsString('راهی برای ادامه ندارند', $this->digest());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'de'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DE', 'bot_username' => 'debot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_gb' => 3500],
        ]);
        foreach ([self::ADMIN, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'U']);
        }

        return $tenant;
    }

    private function panel(Tenant $tenant, array $meta = [], string $name = 'P'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => $name.' '.uniqid(),
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function service(Tenant $tenant, Panel $panel, string $status = 'limited'): Account
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'u'.$order->id, 'status' => $status, 'expires_at' => now()->addDays(12),
            'used_traffic_bytes' => 30 * 1073741824, 'data_limit_gb' => 30,
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::CUSTOMER, 'type' => 'private'], 'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C']],
        ]], Update::class));

        return self::decode($bot);
    }

    private function digest(): string
    {
        $this->travelTo(Carbon::parse('2026-10-21 00:05:00', 'Asia/Tehran')->setTimezone(config('app.timezone')));
        $this->artisan('bot:sales-digest')->assertSuccessful();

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
