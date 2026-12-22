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
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The redesigned service card (owner-approved 2026-12-08): four rows — «🔗 لینک و QR | 🧭 راهنمای اتصال»,
 * «🔄 تمدید», «➕ حجم اضافه | 📅 زمان اضافه», «⚙️ مدیریت سرویس» — and a submenu holding everything else,
 * each row still gated by the panel's capabilities and the shop's switches.
 */
class ServiceCardMenuTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 6101;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failSetEnabled = false;
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        FakePanelAdapter::$failSetEnabled = false;
        parent::tearDown();
    }

    private function shop(array $switches = [], array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "card{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => "1:CARD{$n}", 'bot_username' => "cardbot{$n}", 'switches' => $switches,
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function service(Tenant $tenant, array $attrs = [], array $panelMeta = []): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE', 'meta' => $panelMeta,
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active',
            'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id, 'panel_id' => $panel->id,
            'external_id' => 'ali_1', 'sub_token' => 'tok'.$order->id, 'subscription_url' => 'https://sub.test/old',
            'configs' => ['vless://old@host:443'], 'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ], $attrs));
    }

    /** @return list<list<string>> the `text => callback` of every row of the keyboard the tap drew */
    private function rows(Tenant $tenant, string $data): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ]));

        $rows = [];
        foreach ($bot->getRequestHistory() as $r) {
            $json = isset($r['request']) ? TelegramRequests::decode($r['request']) : [];
            if (is_array($json['reply_markup']['inline_keyboard'] ?? null)) {
                $rows = array_map(
                    fn (array $row): array => array_map(fn (array $b): string => $b['text'].' => '.($b['callback_data'] ?? $b['url'] ?? ($b['copy_text']['text'] ?? '')), $row),
                    $json['reply_markup']['inline_keyboard'],
                );
            }
        }

        return $rows;
    }

    private function flat(array $rows): string
    {
        return implode("\n", array_merge(...$rows ?: [[]]));
    }

    public function test_the_card_is_four_rows_and_a_way_back(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        $this->assertSame([
            ["🔗 لینک و QR => svclink:{$a->id}", "🧭 راهنمای اتصال => cguide:{$a->id}"],
            ["🔄 تمدید => svcrenew:{$a->id}"],
            ["➕ حجم اضافه => svctraffic:{$a->id}", "📅 زمان اضافه => svcaddtime:{$a->id}"],
            ["⚙️ مدیریت سرویس => svcmore:{$a->id}"],
            ['🔙 بازگشت => menu:services'],
        ], $this->rows($tenant, "svc:{$a->id}"));
    }

    public function test_the_card_no_longer_carries_what_moved_into_the_submenu(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        $card = $this->flat($this->rows($tenant, "svc:{$a->id}"));
        foreach (['svcauto', 'svcrevoke', 'svcrename', 'svcnote', 'svcdelask', 'svcmigrate', 'svcstatus', 'svcpause', 'svcusers'] as $moved) {
            $this->assertStringNotContainsString($moved, $card, "$moved belongs in «⚙️ مدیریت سرویس»");
        }
    }

    public function test_the_submenu_holds_the_manage_actions(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        $rows = $this->rows($tenant, "svcmore:{$a->id}");

        $this->assertContains("🔁 تمدید خودکار ❌ => svcauto:{$a->id}", array_merge(...$rows));
        $flat = $this->flat($rows);
        foreach (["svcrevoke:{$a->id}", "svcrename:{$a->id}", "svcnote:{$a->id}", "svcpause:{$a->id}", "svcmigrate:{$a->id}"] as $cb) {
            $this->assertStringContainsString($cb, $flat);
        }
        $this->assertSame(["🗑 حذف سرویس => svcdelask:{$a->id}"], $rows[count($rows) - 2], 'delete is alone, above the way back');
        $this->assertSame(["🔙 بازگشت => svc:{$a->id}"], $rows[count($rows) - 1]);
        // A pause asks first (svcpause → confirmation → svcstatus).
        $this->assertStringContainsString("⏸ غیرفعال => svcpause:{$a->id}", $flat);
    }

    public function test_a_server_that_sells_no_addon_draws_only_the_renewal(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, [], ['sell_extra_gb' => false, 'sell_extra_days' => false]);

        $this->assertSame([
            ["🔗 لینک و QR => svclink:{$a->id}", "🧭 راهنمای اتصال => cguide:{$a->id}"],
            ["🔄 تمدید => svcrenew:{$a->id}"],
            ["⚙️ مدیریت سرویس => svcmore:{$a->id}"],
            ['🔙 بازگشت => menu:services'],
        ], $this->rows($tenant, "svc:{$a->id}"));
    }

    public function test_only_one_addon_sold_leaves_a_single_button_in_the_row(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, [], ['sell_extra_gb' => false]);

        $rows = $this->rows($tenant, "svc:{$a->id}");

        $this->assertSame(["📅 زمان اضافه => svcaddtime:{$a->id}"], $rows[2]);
    }

    public function test_an_unlimited_service_has_no_volume_button(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, ['data_limit_gb' => 0]);

        $rows = $this->rows($tenant, "svc:{$a->id}");

        $this->assertSame(["📅 زمان اضافه => svcaddtime:{$a->id}"], $rows[2]);
        $this->assertStringNotContainsString('svctraffic', $this->flat($rows));
    }

    public function test_the_shops_renew_switch_removes_renewal_and_an_expired_service_falls_back(): void
    {
        $tenant = $this->shop(['renew' => false]);
        $a = $this->service($tenant, ['status' => 'expired', 'expires_at' => now()->subDay()], ['sell_extra_gb' => false, 'sell_extra_days' => false]);

        $card = $this->flat($this->rows($tenant, "svc:{$a->id}"));

        $this->assertStringNotContainsString('svcrenew', $card);
        $this->assertTrue(str_contains($card, 'menu:buy') || str_contains($card, 'menu:support'), 'an expired service with no way forward says where to go');
    }

    public function test_a_link_less_service_has_no_connection_guide(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, ['subscription_url' => null]);

        $rows = $this->rows($tenant, "svc:{$a->id}");

        $this->assertSame(["🔗 لینک و QR => svclink:{$a->id}"], $rows[0]);
    }

    public function test_the_pause_switch_hides_pausing_but_never_strands_a_paused_service(): void
    {
        $tenant = $this->shop(['service_pause' => false]);
        $a = $this->service($tenant);
        $this->assertDoesNotMatchRegularExpression('/svc(status|pause)/', $this->flat($this->rows($tenant, "svcmore:{$a->id}")), 'switch off: no «⏸»');

        $a->update(['status' => 'disabled', 'meta' => ['paused_at' => now()->toDateTimeString()]]);
        $this->assertStringContainsString("▶️ فعال‌سازی => svcstatus:{$a->id}", $this->flat($this->rows($tenant, "svcmore:{$a->id}")), 'a paused service can always resume');
    }

    public function test_a_pool_sold_service_has_no_pause(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);
        $a->update(['panel_id' => null]);

        $this->assertDoesNotMatchRegularExpression('/svc(status|pause)/', $this->flat($this->rows($tenant, "svcmore:{$a->id}")));
    }

    public function test_pausing_and_resuming_flips_the_status_and_redraws_the_submenu(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        $rows = $this->rows($tenant, "svcstatus:{$a->id}");
        $this->assertSame('disabled', $a->fresh()->status);
        $this->assertStringContainsString("▶️ فعال‌سازی => svcstatus:{$a->id}", $this->flat($rows), 'the submenu is redrawn in the new state');

        $this->rows($tenant, "svcstatus:{$a->id}");
        $this->assertSame('active', $a->fresh()->status);
    }

    public function test_pausing_is_refused_with_the_switch_off_and_someone_elses_service_is_not_reachable(): void
    {
        $tenant = $this->shop(['service_pause' => false]);
        $a = $this->service($tenant);

        $this->rows($tenant, "svcstatus:{$a->id}");
        $this->assertSame('active', $a->fresh()->status);

        $other = $this->shop();
        $b = $this->service($other);
        $this->assertSame([], $this->rows($tenant, "svcmore:{$b->id}"), 'another shop\'s service draws nothing');
    }

    public function test_a_service_the_shop_stopped_cannot_be_resumed_by_the_customer(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, ['status' => 'disabled', 'metered_suspended' => true]);

        $this->assertStringNotContainsString('svcstatus', $this->flat($this->rows($tenant, "svcmore:{$a->id}")));
        $this->rows($tenant, "svcstatus:{$a->id}");
        $this->assertSame('disabled', $a->fresh()->status);
    }

    public function test_auto_renew_toggle_returns_to_the_submenu(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        $rows = $this->rows($tenant, "svcauto:{$a->id}");

        $this->assertStringContainsString("svcdelask:{$a->id}", $this->flat($rows), 'the submenu, not the card, is redrawn');
    }

    /** A confirmation asked from «⚙️ مدیریت سرویس» says «انصراف» back to it, not to the card. */
    public function test_a_confirmation_from_the_menu_cancels_back_to_the_menu(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant);

        foreach (["svcrevoke:{$a->id}", "svcdelask:{$a->id}"] as $confirm) {
            $flat = $this->flat($this->rows($tenant, $confirm));
            $this->assertStringContainsString("=> svcmore:{$a->id}", $flat, $confirm);
            $this->assertStringNotContainsString("=> svc:{$a->id}\n", $flat."\n", $confirm);
        }
    }
}
