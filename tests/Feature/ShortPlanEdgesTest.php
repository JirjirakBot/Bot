<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\SendExpiryRemindersJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use App\Support\CustomServiceLimits;
use App\Support\Num;
use App\Support\ProRata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The edges of hour-long and sub-gigabyte plans that the feature tests did not walk: the crons that
 * key off «a day before expiry», the customer-facing surfaces that still said «روز», and the inputs a
 * seller actually types.
 */
class ShortPlanEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', config('app.timezone')));
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);

        $this->tenant = Tenant::create([
            'slug' => 'short', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SHORT', 'bot_username' => 'shortbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['storefront' => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function node(array $panelMeta = []): Location
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => $panelMeta,
        ]);

        return Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function plan(int $days, ?int $hours, ?Location $at = null, array $attrs = []): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Short',
            'duration_days' => $days, 'duration_hours' => $hours, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
        if ($at) {
            $plan->locations()->sync([$at->id => ['price_delta' => 0]]);
        }

        return $plan;
    }

    /** A live service of `$plan`, bought just now and running out at `$expiresAt`. */
    private function service(Plan $plan, Location $at, Carbon $expiresAt, array $meta = []): Account
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => random_int(2000, 999999), 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $at->panel_id, 'external_id' => 'u'.$order->id, 'status' => 'active',
            'data_limit_gb' => 5, 'expires_at' => $expiresAt, 'meta' => $meta,
        ]);
    }

    private function renewals(Account $account): int
    {
        return Order::where('type', 'renew')->where('meta->account_id', $account->id)->count();
    }

    // ── auto-renew ─────────────────────────────────────────────────────

    public function test_auto_renew_does_not_charge_a_twelve_hour_plan_right_after_it_was_bought(): void
    {
        $node = $this->node();
        $plan = $this->plan(0, 12, $node);
        $account = $this->service($plan, $node, now()->addHours(11), ['auto_renew' => true]);
        app(WalletService::class)->credit($account->botUser, 50000, 'topup');

        // Eleven of its twelve hours left: inside the one-day window every plan used, and in a reset
        // mode a charge now would start a new twelve hours from now and throw away the eleven.
        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(0, $this->renewals($account));
        $this->assertSame(50000, (int) $account->botUser->fresh()->wallet_balance);
        $this->assertArrayNotHasKey('auto_renew_notified_for', $account->fresh()->meta ?? []);
    }

    public function test_auto_renew_warns_then_charges_a_short_plan_in_the_last_half_of_its_length(): void
    {
        $node = $this->node();
        $plan = $this->plan(0, 12, $node);
        $account = $this->service($plan, $node, now()->addHours(5), ['auto_renew' => true]);
        app(WalletService::class)->credit($account->botUser, 50000, 'topup');

        // Five hours left of twelve: due, and still time for the heads-up first.
        $this->artisan('bot:auto-renew')->assertSuccessful();
        $this->assertSame(0, $this->renewals($account), 'told first, not charged');
        $this->assertNotNull($account->fresh()->meta['auto_renew_notified_for'] ?? null);

        Carbon::setTestNow(now()->addHours(3));
        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(1, $this->renewals($account));
        $this->assertSame(49000, (int) $account->botUser->fresh()->wallet_balance);
    }

    public function test_a_month_long_plan_is_still_renewed_a_day_ahead(): void
    {
        $node = $this->node();
        $plan = $this->plan(30, null, $node);
        $account = $this->service($plan, $node, now()->addHours(20), ['auto_renew' => true]);
        app(WalletService::class)->credit($account->botUser, 50000, 'topup');

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertNotNull($account->fresh()->meta['auto_renew_notified_for'] ?? null, 'the one-day window is unchanged');
    }

    // ── expiry reminders ───────────────────────────────────────────────

    public function test_a_twelve_hour_plan_is_not_told_it_expires_today_the_hour_it_was_bought(): void
    {
        $node = $this->node();
        $account = $this->service($this->plan(0, 12, $node), $node, now()->addHours(11));

        (new SendExpiryRemindersJob($this->tenant->id))->handle();
        $this->assertSame([], $account->fresh()->meta['reminders_sent'] ?? []);

        // In its last half it is reminded, once.
        Carbon::setTestNow(now()->addHours(6));
        (new SendExpiryRemindersJob($this->tenant->id))->handle();
        $this->assertSame([0], $account->fresh()->meta['reminders_sent'] ?? []);
    }

    public function test_the_reminder_quotes_the_grace_an_hourly_plan_will_really_get(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['grace_days' => 2])]);
        $node = $this->node();
        $this->service($this->plan(0, 12, $node), $node, now()->addHours(5));

        (new SendExpiryRemindersJob($this->tenant->id))->handle();

        $sent = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            $sent .= isset($r['request']) ? (TelegramRequests::decode($r['request'])['text'] ?? '') : '';
        }
        $this->assertStringContainsString('پس از آن ۱۲ ساعت مهلت تمدید دارید', $sent);
    }

    public function test_a_month_long_plan_is_reminded_three_days_out_as_before(): void
    {
        $node = $this->node();
        $account = $this->service($this->plan(30, null, $node), $node, now()->addDays(2)->addHour());

        (new SendExpiryRemindersJob($this->tenant->id))->handle();

        $this->assertNotEmpty($account->fresh()->meta['reminders_sent'] ?? []);
    }

    // ── renewal stacking & timezone ────────────────────────────────────

    public function test_an_additive_renewal_stacks_the_hours_on_the_time_left(): void
    {
        $node = $this->node(['renew_mode' => 'add']);
        $plan = $this->plan(0, 12, $node);
        $account = $this->service($plan, $node, now()->addHours(5));
        $renewal = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        app(ProvisioningService::class)->renew($renewal);

        $this->assertSame(now()->addHours(17)->toDateTimeString(), $account->fresh()->expires_at->toDateTimeString());
    }

    public function test_a_base_that_arrives_in_utc_lands_on_the_right_wall_clock(): void
    {
        $plan = $this->plan(1, 6);
        // What a panel timestamp becomes: the same instant, spelled in UTC.
        $utc = Carbon::createFromTimestamp(now()->getTimestamp(), 'UTC');

        $expiry = $plan->addDurationTo($utc);

        $this->assertSame(config('app.timezone'), $expiry->getTimezone()->getName());
        $this->assertSame(now()->addHours(30)->format('Y-m-d H:i:s'), $expiry->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $utc->getTimezone()->getName(), 'the base itself is never mutated');
    }

    // ── what the customer reads ────────────────────────────────────────

    public function test_the_refund_line_counts_a_short_plan_down_in_hours(): void
    {
        $node = $this->node();
        $account = $this->service($this->plan(0, 12, $node), $node, now()->addHours(5));

        $lines = implode("\n", ProRata::unused($account, $account->order)['lines']);

        $this->assertStringContainsString('۵ ساعت از ۱۲ ساعت مانده', $lines);
        $this->assertStringNotContainsString('روز از ۱۲ ساعت', $lines);
    }

    // ── what the seller types ──────────────────────────────────────────

    public function test_a_comma_grouped_thousand_is_never_read_as_one_gigabyte(): void
    {
        $this->assertNull(Num::decimalOrNull('1,000'), '«1,000» is a thousand or a one — refused, not guessed');
        $this->assertNull(Plan::parseVolume('1,000'));
        $this->assertSame(1000.0, Num::decimalOrNull('۱٬۰۰۰'), 'the Arabic thousands mark is unambiguous');
        $this->assertSame(1500.0, Plan::parseVolume('۱٬۵۰۰'));
        $this->assertSame(0.5, Num::decimalOrNull('0,500'), 'a leading zero is no thousands group');
        $this->assertSame(1.25, Num::decimalOrNull('1,25'));
    }

    public function test_a_volume_typed_with_its_unit_is_read(): void
    {
        $this->assertSame(50.0, Plan::parseVolume('۵۰ گیگ'));
        $this->assertSame(0.5, Plan::parseVolume('0.5GB'));
        $this->assertSame(20.0, Plan::parseVolume('20 گیگابایت'));
        $this->assertNull(Plan::parseVolume('500 مگ'), 'another unit is not silently read as gigabytes');
    }

    public function test_editing_the_volume_to_a_grouped_figure_keeps_the_old_one(): void
    {
        $plan = $this->plan(30, null, null, ['data_limit_gb' => 50]);
        $this->arm("pfield:gb:{$plan->id}");

        $out = $this->type('1,000');

        $this->assertSame(50.0, $plan->fresh()->data_limit_gb);
        $this->assertStringContainsString('❌', $out);
    }

    public function test_a_fraction_of_an_hour_or_a_day_is_refused_rather_than_multiplied_by_ten(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'w', 'is_visible' => true]);
        $this->arm('plandurh', ['plan_wizard' => ['category_id' => $category->id, 'name' => 'x', 'default_dur' => 30]]);
        $this->type('۱٫۵');
        $admin = $this->admin();
        $this->assertSame('plandurh', $admin->meta['awaiting'], '«۱٫۵» hours is not fifteen');
        $this->assertArrayNotHasKey('duration_h', $admin->meta['plan_wizard']);

        $this->arm('plandur');
        $this->type('1.5');
        $admin = $this->admin();
        $this->assertSame('plandur', $admin->meta['awaiting'], '«1.5» days is not fifteen');
        $this->assertArrayNotHasKey('duration', $admin->meta['plan_wizard']);

        $plan = $this->plan(30, null);
        $this->arm("pfield:durh:{$plan->id}");
        $this->type('2.5');
        $this->assertSame(30, $plan->fresh()->duration_days);
        $this->assertNull($plan->fresh()->duration_hours);

        $this->arm("pfield:dur:{$plan->id}");
        $this->type('۲٫۵');
        $this->assertSame(30, $plan->fresh()->duration_days, 'the edit field refuses it too');

        // A whole number still goes through, grouped or not.
        $this->arm("pfield:durh:{$plan->id}");
        $this->type('۳۶');
        $this->assertSame(1, $plan->fresh()->duration_days);
        $this->assertSame(12, $plan->fresh()->duration_hours);
    }

    // ── custom-service range inside a reseller's bot ───────────────────

    public function test_a_resellers_bot_enforces_the_parents_custom_range_not_its_own(): void
    {
        $this->tenant->update(['switches' => ['custom_service' => true]]);
        CustomServiceLimits::save($this->tenant, 'min_gb', 10);
        $sub = Tenant::create([
            'slug' => 'subshop', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->tenant->id, 'currency' => 'IRT', 'bot_token' => '1:SUB',
            'bot_username' => 'subbot', 'branding' => ['name' => 'Sub', 'custom_limits' => ['min_gb' => 0]],
            'switches' => ['custom_service' => true],
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        $customer->update(['meta' => ['awaiting' => 'customgb', 'custom_wizard' => []]]);

        $out = $this->dispatch($sub, 4242, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => 4242, 'type' => 'private'],
            'from' => ['id' => 4242, 'is_bot' => false, 'first_name' => 'C'],
            'text' => '5',
        ]]);

        $this->assertSame('customgb', $customer->fresh()->meta['awaiting'], 'five is under the parent floor of ten');
        $this->assertStringContainsString('۱۰ تا', $out, 'the refusal quotes the parent range');
        $this->assertArrayNotHasKey('gb', $customer->fresh()->meta['custom_wizard'] ?? []);
    }

    // ── rollback ───────────────────────────────────────────────────────

    // ── follow-up: decimals in the custom build, Hiddify, the mini app, garbage days ──

    public function test_a_customer_building_half_a_gigabyte_gets_half_a_gigabyte_at_half_the_price(): void
    {
        $node = $this->node();
        $this->tenant->update([
            'switches' => ['custom_service' => true],
            'branding' => array_merge($this->tenant->branding, ['price_per_gb' => 10000, 'price_per_day' => 1000]),
        ]);
        $customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5151, 'first_name' => 'C']);
        $customer->update(['meta' => ['awaiting' => 'customgb', 'custom_wizard' => []]]);

        // Under ten megabytes is refused as too small — never rounded down to 0, which is «unlimited».
        $out = $this->typeAs(5151, '0.0004');
        $this->assertSame('customgb', $customer->fresh()->meta['awaiting']);
        $this->assertArrayNotHasKey('gb', $customer->fresh()->meta['custom_wizard']);
        $this->assertStringContainsString('محدودهٔ فروشگاه', $out);

        $this->typeAs(5151, '۰٫۵');
        $this->assertSame(0.5, (float) $customer->fresh()->meta['custom_wizard']['gb'], '«۰٫۵» is half, not five');

        $this->typeAs(5151, '30');
        $customer->update(['meta' => array_merge($customer->fresh()->meta, ['custom_wizard' => array_merge($customer->fresh()->meta['custom_wizard'], ['name' => 'n'])])]);
        $this->tapAs(5151, "customloc:{$node->id}");

        $order = Order::where('bot_user_id', $customer->id)->where('meta->custom', true)->firstOrFail();
        $this->assertSame(0.5, (float) $order->meta['custom_gb']);
        $this->assertSame(35000, (int) $order->amount, '0.5 × 10,000 + 30 × 1,000');
    }

    public function test_a_customer_fraction_of_a_day_is_refused_not_multiplied_by_ten(): void
    {
        $this->tenant->update(['switches' => ['custom_service' => true]]);
        $customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5152, 'first_name' => 'C']);
        $customer->update(['meta' => ['awaiting' => 'customdays', 'custom_wizard' => ['gb' => 5]]]);

        $out = $this->typeAs(5152, '۱٫۵');

        $this->assertSame('customdays', $customer->fresh()->meta['awaiting']);
        $this->assertArrayNotHasKey('days', $customer->fresh()->meta['custom_wizard']);
        $this->assertStringContainsString('روز کامل', $out);
    }

    public function test_the_custom_range_takes_fractional_gigabytes_and_whole_days(): void
    {
        $this->arm('cslimit:max_gb');
        $this->type('1.5');
        $this->assertSame(1.5, CustomServiceLimits::forTenant($this->tenant->fresh())['max_gb'], 'not fifteen');

        $this->arm('cslimit:min_gb');
        $this->type('0.5');
        $this->assertSame(0.5, CustomServiceLimits::forTenant($this->tenant->fresh())['min_gb'], 'not five');

        $this->arm('cslimit:max_days');
        $out = $this->type('1.5');
        $this->assertSame(3650, CustomServiceLimits::forTenant($this->tenant->fresh())['max_days'], 'not fifteen');
        $this->assertSame('cslimit:max_days', $this->admin()->meta['awaiting']);
        $this->assertStringContainsString('روز کامل', $out);

        $this->arm('cslimit:min_gb');
        $this->type('0.001');
        $this->assertSame(0.5, CustomServiceLimits::forTenant($this->tenant->fresh())['min_gb'], 'a megabyte floor is not a product');

        $limits = CustomServiceLimits::forTenant($this->tenant->fresh());
        $this->assertFalse(CustomServiceLimits::acceptsGb($limits, 0.4));
        $this->assertTrue(CustomServiceLimits::acceptsGb($limits, 0.5));
        $this->assertTrue(CustomServiceLimits::acceptsGb($limits, 1.5));
        $this->assertFalse(CustomServiceLimits::acceptsGb($limits, 1.6), 'the fractional ceiling holds');
        $this->assertStringContainsString('۰.۵ تا ۱.۵', CustomServiceLimits::gbRange($limits));
    }

    public function test_an_hourly_length_on_a_hiddify_server_is_warned_about_but_not_blocked(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'w', 'is_visible' => true]);
        $hiddify = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'hiddify', 'name' => 'H',
            'base_url' => 'http://h.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $wizard = ['category_id' => $category->id, 'name' => 'x', 'default_dur' => 30, 'panel_id' => $hiddify->id];

        $this->arm('plandurh', ['plan_wizard' => $wizard]);
        $out = $this->type('12');
        $this->assertStringContainsString('هیدیفای', $out);
        $this->assertSame(12, $this->admin()->meta['plan_wizard']['duration_h'], 'the answer is kept');
        $this->assertSame('plangb', $this->admin()->meta['awaiting']);

        $this->arm('plandurh', ['plan_wizard' => $wizard]);
        $this->assertStringNotContainsString('هیدیفای', $this->type('48'), 'whole days need no warning');

        $xui = $this->node();
        $this->arm('plandurh', ['plan_wizard' => array_merge($wizard, ['panel_id' => $xui->panel_id])]);
        $this->assertStringNotContainsString('هیدیفای', $this->type('12'), 'only Hiddify rounds');

        // …and the edit field says the same for a plan already selling on Hiddify.
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $hiddify->id, 'name' => 'H1', 'external_ref' => 'h',
            'sale_enabled' => true,
        ]);
        $plan = $this->plan(30, null, $loc);
        $this->arm("pfield:durh:{$plan->id}");
        $this->assertStringContainsString('هیدیفای', $this->type('6'));
        $this->assertSame(6, $plan->fresh()->duration_hours);
    }

    public function test_the_mini_app_counts_a_service_under_a_day_in_hours(): void
    {
        $node = $this->node();
        $account = $this->service($this->plan(0, 12, $node), $node, now()->addHours(5));
        $long = $this->service($this->plan(30, null, $node), $node, now()->addDays(20)->addHours(3));
        $long->update(['bot_user_id' => $account->bot_user_id]);

        $services = collect($this->postJson('/app/'.$this->tenant->slug.'/api/me', [
            'initData' => $this->initData((int) $account->botUser->telegram_id),
        ])->assertOk()->json('services'))->keyBy('id');

        $this->assertSame('۵ ساعت', $services[$account->id]['left']);
        $this->assertSame('۲۰ روز', $services[$long->id]['left']);
        // The pass counts hours from `left` (flow-home), and the service page, the card and the new-expiry line read the same field.
        $this->assertStringContainsString("'ساعت مانده'", file_get_contents(resource_path('js/miniapp-v2/flow-home.js')), 'the pass counts hours');
        $this->assertStringContainsString('s.left', file_get_contents(resource_path('js/miniapp-v2/flow-home.js')));
        $this->assertStringContainsString('fmt.id(s.left)', file_get_contents(resource_path('js/miniapp-v2/flow-services.js')), 'the card and the page read it');
    }

    public function test_garbage_at_the_days_step_is_asked_again_and_a_dash_takes_the_default(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'w', 'is_visible' => true]);
        $wizard = ['category_id' => $category->id, 'name' => 'x', 'default_dur' => 60];

        $this->arm('plandurunit', ['plan_wizard' => $wizard]);
        $this->type('سی روز');
        $this->assertSame('plandur', $this->admin()->meta['awaiting']);
        $this->assertArrayNotHasKey('duration', $this->admin()->meta['plan_wizard'], 'not silently the default');

        // «۰» is an answer now — «بدون انقضا» — so the garbage is something with no digit at all.
        $this->type('یک ماه');
        $this->assertSame('plandur', $this->admin()->meta['awaiting'], 'words are asked again, not made one day');
        $this->assertArrayNotHasKey('duration', $this->admin()->meta['plan_wizard']);

        $this->type('-');
        $this->assertSame(60, $this->admin()->meta['plan_wizard']['duration']);
        $this->assertSame('plangb', $this->admin()->meta['awaiting']);
    }

    private function initData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', (string) $this->tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function typeAs(int $from, string $text): string
    {
        return $this->dispatch($this->tenant, $from, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    private function tapAs(int $from, string $data): string
    {
        return $this->dispatch($this->tenant, $from, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    // ── plumbing ───────────────────────────────────────────────────────

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    private function arm(string $awaiting, array $meta = []): void
    {
        $admin = $this->admin();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting], $meta)]);
    }

    private function type(string $text): string
    {
        return $this->dispatch($this->tenant, self::ADMIN, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, int $from, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
