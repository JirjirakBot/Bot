<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\AdminServiceScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A customer's service as the operator sees it, and the two things they can change by hand.
 *
 * «فقط میشه سرویس ها رو به صورت متنی دید. نوع سرویس مشخص نیست که از چه پلنی خریده. اگه میشه یه آپشن
 * اضافه کن که بشه سرویس کاربر رو دید چی خریده و حتی بشه به حجمش اضافه کرد و کم کرد.»
 *
 * Two halves, and the second is the one with teeth. Support handing out volume is ordinary; support
 * TAKING it back is a write that must not be able to do something worse than it says — every adapter
 * reads a zero data limit as «unlimited», so subtracting a service's whole quota would hand out an
 * uncapped account instead of an exhausted one. That inversion is asserted directly.
 */
class AdminServiceAdjustTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8181;

    private const BUYER = 8282;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$dataLimits = [];
    }

    /** @return array{tenant:Tenant,account:Account,plan:Plan,buyer:BotUser,panel:Panel} */
    private function world(array $accountAttrs = [], array $planAttrs = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "asa{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:ASA{$i}", 'bot_username' => "asabot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => "http://p{$i}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه ۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000,
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "svc{$i}", 'data_limit_gb' => 50.0,
            'used_traffic_bytes' => 10 * 1073741824, 'status' => 'active', 'expires_at' => now()->addDays(20),
        ], $accountAttrs));

        return compact('tenant', 'account', 'plan', 'buyer', 'panel');
    }

    private function tap(Tenant $tenant, string $data): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    // ── Seeing what the customer bought ─────────────────────────────────────────────────────

    public function test_the_user_service_list_names_the_plan_and_links_to_each_service(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "aussvc:{$w['buyer']->id}");

        $this->assertStringContainsString('ماهانه', $body, 'the plan the customer bought must be on the list');
        $this->assertStringContainsString("asvc:{$w['account']->id}", $body, 'each service must be tappable');
    }

    public function test_the_service_screen_shows_the_plan_the_panel_and_the_usage(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvc:{$w['account']->id}");

        $this->assertStringContainsString('ماهانه', $body);
        $this->assertStringContainsString('P1', $body, 'which panel it is on');
        $this->assertStringContainsString($w['account']->external_id, $body);
        $this->assertStringContainsString('Ali', $body, 'whose service this is');
        $this->assertStringContainsString("asvcvol:{$w['account']->id}", $body);
        $this->assertStringContainsString("asvctime:{$w['account']->id}", $body);
    }

    /** A trial, a gift and an emergency config have no plan row — «نامشخص» would be no answer. */
    public function test_a_service_with_no_plan_is_described_by_what_it_is(): void
    {
        $w = $this->world();
        $w['account']->order->update(['plan_id' => null, 'meta' => ['trial' => true]]);

        $this->assertSame('تست رایگان', AdminServiceScreen::planLabel($w['account']->fresh()->load('order.plan')));
    }

    // ── Volume ──────────────────────────────────────────────────────────────────────────────

    public function test_adding_volume_raises_the_cap_on_the_panel_and_in_the_bot(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:10");

        $this->assertSame(60.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertSame(60.0, FakePanelAdapter::$dataLimits[$w['account']->external_id] ?? null,
            'the panel is told the new absolute ceiling');
    }

    public function test_subtracting_volume_lowers_the_cap(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:sub:10");

        $this->assertSame(40.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertSame(40.0, FakePanelAdapter::$dataLimits[$w['account']->external_id] ?? null);
    }

    /**
     * The inversion this feature could most easily have shipped with.
     *
     * A data limit of zero is UNLIMITED to every adapter, so «take 50 GB off a 50 GB service» must
     * not be allowed to resolve to zero: the operator would be handing out an uncapped account while
     * believing they had just cut one off.
     */
    public function test_subtracting_everything_leaves_a_floor_rather_than_an_unlimited_service(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:sub:50");

        $cap = (float) $w['account']->fresh()->data_limit_gb;
        $this->assertGreaterThan(0, $cap, 'zero would mean UNLIMITED on the panel');
        $this->assertSame(ProvisioningService::MIN_CAP_GB, $cap);
        $this->assertSame($cap, FakePanelAdapter::$dataLimits[$w['account']->external_id] ?? null);
    }

    public function test_an_unlimited_service_is_never_given_a_cap_here(): void
    {
        $w = $this->world(['data_limit_gb' => null]);

        $body = $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:10");

        $this->assertNull($w['account']->fresh()->data_limit_gb);
        $this->assertSame([], FakePanelAdapter::$dataLimits);
        $this->assertStringContainsString('نامحدود', $body);
    }

    public function test_a_pool_sold_config_says_so_instead_of_failing(): void
    {
        $w = $this->world(['panel_id' => null]);

        $body = $this->tap($w['tenant'], "asvcvol:{$w['account']->id}");

        $this->assertStringContainsString('انبار محصولات آماده', $body);
    }

    public function test_a_volume_change_re_arms_the_usage_warnings(): void
    {
        // 10 of 50 has fired nothing yet, but a service at 45 of 50 has warned at 80% — and after a
        // top-up to 100 it would never warn again unless the alerts are cleared.
        $w = $this->world(['meta' => ['traffic_alerts' => [80]]]);

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:50");

        $this->assertSame([], $w['account']->fresh()->meta['traffic_alerts'] ?? null);
    }

    public function test_lowering_the_volume_re_arms_every_warning(): void
    {
        // 30 of 50 is 60%; cut to 35 it is 85% — the customer has to hear it, so nothing is
        // recorded as told the way a recharge records it.
        $w = $this->world(['used_traffic_bytes' => 30 * 1073741824, 'meta' => ['traffic_alerts' => [80]]]);

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:sub:15");

        $this->assertSame(35.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertSame([], $w['account']->fresh()->meta['traffic_alerts'] ?? null);
    }

    public function test_a_top_up_that_leaves_the_service_exhausted_still_says_so(): void
    {
        // 60 of 50, topped up to 55: still over. 80 and 95 are behind it, but «حجم تمام شد» is not
        // a warning the recharge answered — the service is still out of volume.
        $w = $this->world(['used_traffic_bytes' => 60 * 1073741824, 'meta' => ['traffic_alerts' => [80, 95, 100]]]);

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:5");

        $this->assertSame([80, 95], $w['account']->fresh()->meta['traffic_alerts'] ?? null);
    }

    public function test_a_fair_use_service_topped_up_stays_silent_until_the_next_threshold(): void
    {
        // Fair use shows nothing before 95%. At 96% of the new cap that one is behind it; at 85%
        // nothing is, so the ledger is empty and the 95% fires when it comes.
        $high = $this->world(['used_traffic_bytes' => 53 * 1073741824, 'meta' => ['fair_use' => true, 'traffic_alerts' => [80, 95]]]);
        $this->tap($high['tenant'], "asvcvolset:{$high['account']->id}:add:5");
        $this->assertSame([80, 95], $high['account']->fresh()->meta['traffic_alerts'] ?? null);

        $low = $this->world(['used_traffic_bytes' => 47 * 1073741824, 'meta' => ['fair_use' => true, 'traffic_alerts' => [80, 95]]]);
        $this->tap($low['tenant'], "asvcvolset:{$low['account']->id}:add:5");
        $this->assertSame([], $low['account']->fresh()->meta['traffic_alerts'] ?? null);
    }

    public function test_a_volume_top_up_does_not_re_send_a_warning_the_usage_is_still_past(): void
    {
        // 48 of 50 has warned at 80% and 95%; topped up to 55 it is at 87% — past 80, short of 95.
        $w = $this->world(['used_traffic_bytes' => 48 * 1073741824, 'meta' => ['traffic_alerts' => [80, 95]]]);

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:5");

        $this->assertSame(55.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertSame([80], $w['account']->fresh()->meta['traffic_alerts'] ?? null);
    }

    public function test_a_volume_change_is_audited_with_the_admin_who_made_it(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:sub:5");

        $log = AuditLog::where('tenant_id', $w['tenant']->id)->where('action', 'service.volume_adjusted')->latest('id')->first();
        $this->assertNotNull($log, 'moving somebody else\'s quota by hand has to leave a record');
        $this->assertSame(self::ADMIN, (int) $log->actor_id);
        $this->assertSame(-5.0, (float) $log->changes['delta_gb']);
        $this->assertSame(45.0, (float) $log->changes['after_gb']);
    }

    public function test_the_customer_is_told_their_volume_changed(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcvolset:{$w['account']->id}:add:10");

        // The notice goes to the CUSTOMER's chat, not the admin's.
        $this->assertStringContainsString((string) self::BUYER, $body);
        $this->assertStringContainsString('حجم سرویس', $body);
    }

    /** A typed amount, including a fractional one — presets cannot cover every support decision. */
    public function test_a_typed_fractional_amount_is_applied(): void
    {
        $w = $this->world();
        $admin = BotUser::firstOrCreate(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);
        app(AdminServiceScreen::class)->saveVolume(
            new BotContext($bot, $w['tenant']),
            $admin,
            "add:{$w['account']->id}",
            '0.5',
        );

        $this->assertSame(50.5, (float) $w['account']->fresh()->data_limit_gb);
    }

    /**
     * «۰٫۵» — the decimal separator a Persian keyboard actually types — was stripped as a non-digit
     * and the half-gigabyte arrived as «05», five gigabytes: ten times what support meant to give.
     */
    public function test_a_persian_decimal_separator_is_read_as_the_point(): void
    {
        foreach (['۰٫۵', '0,5'] as $typed) {
            $w = $this->world();
            $admin = BotUser::firstOrCreate(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

            $bot = Nutgram::fake();
            BotHandlers::register($bot, $w['tenant']);
            app(AdminServiceScreen::class)->saveVolume(new BotContext($bot, $w['tenant']), $admin, "add:{$w['account']->id}", $typed);

            $this->assertSame(50.5, (float) $w['account']->fresh()->data_limit_gb, "«{$typed}» is half a gigabyte");
        }
    }

    /** Days are whole: «۱٫۵» used to be read as fifteen days, not refused. */
    public function test_a_fractional_number_of_days_is_refused_not_multiplied(): void
    {
        $w = $this->world(['expires_at' => now()->addDays(20)]);
        $admin = BotUser::firstOrCreate(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);
        $before = $w['account']->expires_at->toDateTimeString();

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);
        app(AdminServiceScreen::class)->saveTime(new BotContext($bot, $w['tenant']), $admin, "add:{$w['account']->id}", '۱٫۵');

        $this->assertSame($before, $w['account']->fresh()->expires_at->toDateTimeString(), 'nothing moved');
        $this->assertSame("asvctime:add:{$w['account']->id}", $admin->fresh()->meta['awaiting'] ?? null, 'asked again');
    }

    public function test_a_typed_non_number_re_asks_instead_of_writing_zero(): void
    {
        $w = $this->world();
        $admin = BotUser::firstOrCreate(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);
        app(AdminServiceScreen::class)->saveVolume(
            new BotContext($bot, $w['tenant']),
            $admin,
            "add:{$w['account']->id}",
            'شصت',
        );

        $this->assertSame(50.0, (float) $w['account']->fresh()->data_limit_gb, 'nothing may be written');
        $this->assertSame("asvcvol:add:{$w['account']->id}", $admin->fresh()->meta['awaiting'] ?? null,
            'the step stays armed so the admin can answer again');
    }

    // ── Time ────────────────────────────────────────────────────────────────────────────────

    public function test_adding_days_moves_the_expiry_out(): void
    {
        $w = $this->world(['expires_at' => now()->addDays(20)]);

        $this->tap($w['tenant'], "asvctimeset:{$w['account']->id}:add:7");

        $this->assertSame(now()->addDays(27)->toDateString(), $w['account']->fresh()->expires_at->toDateString());
    }

    public function test_subtracting_days_pulls_the_expiry_in(): void
    {
        $w = $this->world(['expires_at' => now()->addDays(20)]);

        $this->tap($w['tenant'], "asvctimeset:{$w['account']->id}:sub:7");

        $this->assertSame(now()->addDays(13)->toDateString(), $w['account']->fresh()->expires_at->toDateString());
    }

    public function test_subtracting_past_today_expires_the_service_and_says_so(): void
    {
        $w = $this->world(['expires_at' => now()->addDays(5)]);

        $this->tap($w['tenant'], "asvctimeset:{$w['account']->id}:sub:30");

        $fresh = $w['account']->fresh();
        $this->assertSame('expired', $fresh->status);
        $this->assertTrue($fresh->expires_at->lessThanOrEqualTo(now()->addMinute()),
            'the expiry is pulled to now(), never to a date in the far past');
    }

    public function test_a_service_with_no_expiry_is_left_alone(): void
    {
        $w = $this->world(['expires_at' => null]);

        $body = $this->tap($w['tenant'], "asvctime:{$w['account']->id}");

        $this->assertNull($w['account']->fresh()->expires_at);
        $this->assertStringContainsString('قابل تغییر نیست', $body);
    }

    public function test_a_service_waiting_for_its_first_use_says_why_it_cannot_be_moved(): void
    {
        $w = $this->world(['expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30]);

        $body = $this->tap($w['tenant'], "asvctime:{$w['account']->id}");

        $this->assertStringContainsString('هنوز با اولین اتصال شروع نشده', $body);
    }

    public function test_a_time_change_is_audited_and_the_customer_is_told(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvctimeset:{$w['account']->id}:add:30");

        $log = AuditLog::where('tenant_id', $w['tenant']->id)->where('action', 'service.time_adjusted')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(30, (int) $log->changes['delta_days']);
        $this->assertStringContainsString('انقضای سرویس', $body);
    }

    // ── Whose service it is ─────────────────────────────────────────────────────────────────

    public function test_another_shops_service_cannot_be_opened_or_changed(): void
    {
        $mine = $this->world();
        $theirs = $this->world();

        $body = $this->tap($mine['tenant'], "asvcvolset:{$theirs['account']->id}:add:10");

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(50.0, (float) $theirs['account']->fresh()->data_limit_gb);
    }

    public function test_a_customer_cannot_reach_the_operator_screen(): void
    {
        $w = $this->world();

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 55, 'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => "asvcvolset:{$w['account']->id}:add:50",
                'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::BUYER, 'type' => 'private'],
                    'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ], Update::class));

        $this->assertSame(50.0, (float) $w['account']->fresh()->data_limit_gb,
            'a customer must not be able to grant themselves volume');
    }
}
