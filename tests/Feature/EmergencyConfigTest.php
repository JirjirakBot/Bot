<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\EmergencyConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🆘 کانفیگ اضطراری» — the owner's setup and the customer's two doors to it.
 *
 * (The server picker and what issue() does with the pin are EmergencyPanelPickerTest; the hourly sweep
 * and the cooldown are NotificationsTest.) What is pinned here: the settings are a wizard — one
 * prompt per number, each cancelable, a bad answer asked again — the screen is guarded by the
 * «settings» scope and unreachable from a reseller's bot, the button appears on an EXPIRED service of
 * a shop that offers it and nowhere else, the tap builds exactly one config for that customer, the
 * status page offers it, a reseller's customers inherit the seller's policy, the hourly sweep is on
 * the schedule, and the row is where an owner would look for it (and on the feature board).
 */
class EmergencyConfigTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4242;

    private const CUSTOMER = 5252;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function shop(array $emergency = [], array $attrs = []): Tenant
    {
        $i = ++$this->n;
        $tenant = Tenant::create(array_merge([
            'slug' => "emc{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:EMC{$i}", 'bot_username' => "emcbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN], 'emergency' => array_merge(
                ['enabled' => true, 'gb' => 0.5, 'hours' => 12, 'cooldown_days' => 7],
                $emergency,
            )],
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function panel(Tenant $tenant): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P'.$this->n,
            'base_url' => 'http://p'.$this->n.'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true,
        ]);

        return $panel;
    }

    private function customer(Tenant $tenant, int $id = self::CUSTOMER): BotUser
    {
        return BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $id], ['first_name' => 'C']);
    }

    private function account(Tenant $tenant, Panel $panel, BotUser $owner, string $status): Account
    {
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $owner->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $owner->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc'.(++$this->n), 'data_limit_gb' => 10, 'status' => $status,
            'expires_at' => $status === 'expired' ? now()->subHours(3) : now()->addDays(10),
        ]);
    }

    private function feed(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999)] + $update));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= urldecode(TelegramRequests::raw($call['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->feed($tenant, ['callback_query' => [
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
        return $this->feed($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function awaiting(Tenant $tenant, int $telegramId = self::ADMIN): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->first()->meta['awaiting'] ?? null;
    }

    // ── the owner's setup ───────────────────────────────────────────────

    public function test_the_toggles_flip_and_the_first_is_audited(): void
    {
        $shop = $this->shop(['enabled' => false, 'auto_on_expiry' => true]);

        $this->tap($shop, 'emergency:toggle');
        $this->assertTrue(EmergencyConfig::forTenant($shop->fresh())['enabled']);
        $this->assertSame(1, AuditLog::where('action', 'emergency.toggled')->count());

        $this->tap($shop, 'emergency:autotoggle');
        $this->assertFalse(EmergencyConfig::forTenant($shop->fresh())['auto_on_expiry']);
    }

    public function test_each_number_is_its_own_cancelable_prompt(): void
    {
        $shop = $this->shop();

        $body = $this->tap($shop, 'emgset:gb');

        $this->assertSame('emergencyset:gb', $this->awaiting($shop));
        $this->assertStringContainsString('گیگ', $body);
        $this->assertStringContainsString('"callback_data":"cancel"', $body, 'every step has its cancel');
    }

    public function test_a_valid_answer_is_saved_and_a_bad_one_is_asked_again(): void
    {
        $shop = $this->shop();

        $this->tap($shop, 'emgset:gb');
        $this->type($shop, '1.5');
        $this->assertSame(1.5, EmergencyConfig::forTenant($shop->fresh())['gb']);

        $this->tap($shop, 'emgset:hours');
        $body = $this->type($shop, '500');
        $this->assertStringContainsString('خارج از محدوده', $body);
        $this->assertSame('emergencyset:hours', $this->awaiting($shop), 'still armed for the retry');
        $this->assertSame(12, EmergencyConfig::forTenant($shop->fresh())['hours']);

        $this->type($shop, '۲۴');
        $this->assertSame(24, EmergencyConfig::forTenant($shop->fresh())['hours']);

        $this->tap($shop, 'emgset:cooldown');
        $this->type($shop, '0');
        $this->assertSame(0, EmergencyConfig::forTenant($shop->fresh())['cooldown_days'], 'no cooldown is a legal answer');
    }

    public function test_an_unknown_field_is_refused(): void
    {
        $shop = $this->shop();

        $this->tap($shop, 'emgset:bogus');

        $this->assertNull($this->awaiting($shop));
    }

    public function test_only_an_admin_with_the_settings_scope_reaches_it_and_never_a_reseller_bot(): void
    {
        $shop = $this->shop(['enabled' => false]);
        $shop->update(['branding' => array_merge($shop->branding, ['admin_scopes' => [(string) self::ADMIN => ['users']]])]);
        $this->tap($shop, 'emergency:toggle');
        $this->assertFalse(EmergencyConfig::forTenant($shop->fresh())['enabled'], 'a support-only admin');

        $open = $this->shop(['enabled' => false]);
        $this->customer($open);
        $this->tap($open, 'emergency:toggle', self::CUSTOMER);
        $this->assertFalse(EmergencyConfig::forTenant($open->fresh())['enabled'], 'a stranger');

        $parent = $this->shop();
        $sub = $this->shop(['enabled' => false], ['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $this->tap($sub, 'emergency:toggle');
        $this->assertFalse((bool) ($sub->fresh()->branding['emergency']['enabled'] ?? false), 'a reseller bot has no emergency screen');
    }

    // ── the customer's doors ────────────────────────────────────────────

    public function test_the_button_is_on_an_expired_service_of_a_shop_that_offers_it_and_nowhere_else(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $me = $this->customer($shop);
        $expired = $this->account($shop, $panel, $me, 'expired');
        $live = $this->account($shop, $panel, $me, 'active');

        $this->assertStringContainsString("svcemg:{$expired->id}", $this->tap($shop, "svc:{$expired->id}", self::CUSTOMER));
        $this->assertStringNotContainsString('svcemg:', $this->tap($shop, "svc:{$live->id}", self::CUSTOMER), 'a live service has no use for one');

        EmergencyConfig::save($shop, ['enabled' => false]);
        $this->assertStringNotContainsString('svcemg:', $this->tap($shop->fresh(), "svc:{$expired->id}", self::CUSTOMER), 'a shop that left it off');
    }

    public function test_tapping_it_builds_exactly_one_config_for_that_customer_and_the_cooldown_answers_the_second(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $me = $this->customer($shop);
        $expired = $this->account($shop, $panel, $me, 'expired');

        $this->tap($shop, "svcemg:{$expired->id}", self::CUSTOMER);
        $second = $this->tap($shop, "svcemg:{$expired->id}", self::CUSTOMER);

        $order = Order::where('bot_user_id', $me->id)->where('meta->emergency', true)->get();
        $this->assertCount(1, $order);
        $this->assertSame(0, (int) $order[0]->amount, 'free');
        $this->assertSame(0.5, (float) $order[0]->meta['emergency_gb']);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertStringContainsString(EmergencyConfig::message('cooldown'), $second);
    }

    public function test_another_customers_service_cannot_be_used_to_ask(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $owner = $this->customer($shop);
        $expired = $this->account($shop, $panel, $owner, 'expired');
        $this->customer($shop, 6262);

        $body = $this->tap($shop, "svcemg:{$expired->id}", 6262);

        $this->assertStringContainsString('سرویس یافت نشد', $body);
        Queue::assertNothingPushed();
    }

    public function test_the_status_page_offers_it_while_the_shop_does(): void
    {
        $shop = $this->shop();
        $this->customer($shop);

        $this->assertStringContainsString('"callback_data":"emgreq"', $this->tap($shop, 'menu:serverstatus', self::CUSTOMER));

        EmergencyConfig::save($shop, ['enabled' => false]);
        $this->assertStringNotContainsString('emgreq', $this->tap($shop->fresh(), 'menu:serverstatus', self::CUSTOMER));
    }

    public function test_a_resellers_customers_inherit_the_sellers_policy(): void
    {
        $parent = $this->shop(['enabled' => true]);
        $this->panel($parent);
        $sub = $this->shop(['enabled' => false], ['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $customer = $this->customer($sub, 4343);

        $this->assertTrue(EmergencyConfig::policyFor($sub)['enabled'], 'policy comes from the seller');
        Queue::fake();
        $this->assertSame('ok', EmergencyConfig::issue($sub, $customer));
        $order = Order::where('bot_user_id', $customer->id)->latest('id')->firstOrFail();
        $this->assertSame($sub->id, (int) $order->tenant_id, 'the order stays the reseller\'s');
    }

    public function test_an_unavailable_offer_is_handed_back_and_retried_when_a_server_is_up(): void
    {
        $shop = $this->shop(['auto_on_expiry' => true, 'cooldown_days' => 0]);
        $panel = Panel::create([
            'tenant_id' => $shop->id, 'type' => '3x-ui', 'name' => 'Late', 'base_url' => 'http://late.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = $this->customer($shop, 5301);
        $expired = $this->account($shop, $panel, $user, 'expired');

        // No sellable location yet: issue() answers «unavailable».
        $this->artisan('bot:emergency-configs')->assertSuccessful();
        $this->assertFalse((bool) ($expired->fresh()->meta['emergency_offered'] ?? false), 'the claim was handed back');

        Location::create(['tenant_id' => $shop->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $this->artisan('bot:emergency-configs')->assertSuccessful();

        $this->assertTrue((bool) ($expired->fresh()->meta['emergency_offered'] ?? false), 'the next run offered it');
    }

    // ── where it lives ──────────────────────────────────────────────────

    public function test_the_hourly_sweep_is_on_the_schedule(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'bot:emergency-configs'));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);
    }

    public function test_the_owner_finds_it_on_the_servers_hub_and_the_feature_board(): void
    {
        $this->assertContains('admin:emergency', array_column(AdminMap::ITEMS['admin:vpn'], 'cb'));
        $this->assertContains('admin:bulk', array_column(AdminMap::ITEMS['admin:vpn'], 'cb'));

        $shop = $this->shop(['enabled' => false]);
        $entry = FeatureSwitchboard::find('emergency');
        $this->assertNotNull($entry);
        $this->assertFalse(FeatureSwitchboard::state($shop, $entry));
        EmergencyConfig::save($shop, ['enabled' => true]);
        $this->assertTrue(FeatureSwitchboard::state($shop->fresh(), $entry));
    }

    public function test_the_feature_board_flips_it_through_the_same_setting(): void
    {
        $shop = $this->shop(['enabled' => false]);

        $this->tap($shop, 'fhtg:emergency:0');

        $this->assertTrue(EmergencyConfig::forTenant($shop->fresh())['enabled']);
        $this->assertSame(1, AuditLog::where('action', 'feature.toggled')->count());
    }
}
