<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\CycleCap;
use App\Support\RenewMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What a renewal DOES, chosen per panel.
 *
 * The bot had one hard-coded answer — zero the usage, restore the plan's cap, push the expiry out —
 * and it is the wrong answer on real panels in both directions. A fixed-quota product on a panel
 * whose accounts never expire wants the volume back and the date left alone. A monthly
 * unlimited-traffic product wants the date moved and nothing said about traffic, because zeroing a
 * meter nobody bills on just makes the panel and the bot disagree. And a shop whose customers renew
 * mid-period wants the two ADDED — the volume they bought on top of the volume they still have.
 *
 * So the mode is a per-panel setting, and these tests are written around what each mode must NOT
 * touch as much as what it must: that is where the old behaviour was wrong, and an assertion that
 * only checks the field a mode changes would pass for all four modes at once.
 *
 * ── Reset starts from now(); only ADD carries the remainder ──────────────────────────────────
 *
 * The four modes were briefly reset-on-the-quota but additive-on-the-date, which made «حجم و زمان»
 * and «افزودن به اشتراک» the same thing for the clock and left the seller asking the question these
 * tests now answer: «اشتراکی که ۱۰ روز مونده باشه تمدید بشه یک ماه، ۴۰ روز میشه یا ۳۰ روز؟» Thirty
 * on a reset mode, forty on ADD, and the labels say which is which. The unused days a reset throws
 * away are the price of the word «ریست»; the seller who does not want to charge for them has a mode
 * that says so on the button.
 */
class PanelRenewModeTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$resetTrafficCalls = [];
        FakePanelAdapter::$dataLimits = [];
    }

    /** @return array{tenant:Tenant,panel:Panel,plan:Plan,user:BotUser} */
    private function world(?string $mode = null, array $planAttrs = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "renewmode{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:RM{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => "http://panel{$n}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => $mode === null ? null : ['renew_mode' => $mode],
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);

        return compact('tenant', 'panel', 'plan', 'user');
    }

    /** A live service and the paid renewal order for it. @return array{0:Account,1:Order} */
    private function renewal(array $world, array $accountAttrs = []): array
    {
        ['tenant' => $t, 'panel' => $p, 'plan' => $plan, 'user' => $u] = $world;

        $sold = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 90000,
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'panel_id' => $p->id, 'order_id' => $sold->id,
            'external_id' => 'acc-'.uniqid(), 'data_limit_gb' => 100.0,
            'used_traffic_bytes' => 90 * 1073741824, 'status' => 'active', 'expires_at' => now()->addDays(4),
        ], $accountAttrs));
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'plan_id' => $plan->id, 'type' => 'renew',
            'status' => 'paid', 'amount' => 90000, 'meta' => ['account_id' => $account->id],
        ]);

        return [$account, $order];
    }

    private function renew(Order $order): Account
    {
        return app(ProvisioningService::class)->renew($order)->fresh();
    }

    public function test_a_panel_with_no_setting_resets_both_halves(): void
    {
        // Every shop already in the database predates this feature and reads back as «حجم و زمان»,
        // which resets both: the meter to zero, the cap to the plan's, and the clock to now().
        $world = $this->world();
        [$account, $order] = $this->renewal($world);
        $this->assertSame(RenewMode::BOTH, RenewMode::of($world['panel']));

        $fresh = $this->renew($order);

        $this->assertSame(0, (int) $fresh->used_traffic_bytes, 'the meter is zeroed');
        $this->assertSame(100.0, (float) $fresh->data_limit_gb, 'the plan cap comes back');
        $this->assertSame(now()->addDays(30)->toDateString(), $fresh->expires_at->toDateString(),
            'a reset starts the period now — the 4 unused days are not carried');
        $this->assertContains($account->external_id, FakePanelAdapter::$resetTrafficCalls);
        $this->assertSame('active', $fresh->status);
    }

    /**
     * The seller's own question, as an assertion, mode by mode.
     *
     * «اشتراکی که ۱۰ روز مونده باشه تمدید بشه یک ماه ۴۰ روز میشه یا ۳۰ روز؟» — ten days left, a
     * thirty-day plan. The answer has to be one number per mode and it has to match what the button
     * says, because this is the number the customer counts.
     */
    public function test_ten_days_left_renewed_on_a_thirty_day_plan(): void
    {
        $expected = [
            RenewMode::BOTH => 30,   // ریست
            RenewMode::TIME => 30,   // ریست
            RenewMode::ADD => 40,    // اضافه
        ];

        foreach ($expected as $mode => $days) {
            $world = $this->world($mode);
            [, $order] = $this->renewal($world, ['expires_at' => now()->addDays(10)]);

            $fresh = $this->renew($order);

            $this->assertSame(now()->addDays($days)->toDateString(), $fresh->expires_at->toDateString(),
                "[{$mode}] must give exactly {$days} days");
        }

        // And «فقط حجم» does not answer the question at all: the date is not its business.
        $world = $this->world(RenewMode::VOLUME);
        [$account, $order] = $this->renewal($world, ['expires_at' => now()->addDays(10)]);
        $before = $account->expires_at->toDateTimeString();

        $this->assertSame($before, $this->renew($order)->expires_at->toDateTimeString());
    }

    public function test_an_unlimited_time_plan_renews_its_volume_and_never_sets_a_date(): void
    {
        // Adding «zero days» to the old end would write that end back — or, on a service with none,
        // set one at this very moment and expire it.
        $world = $this->world(null, ['duration_days' => 0]);
        [$account, $order] = $this->renewal($world, ['expires_at' => null]);

        $fresh = $this->renew($order);

        $this->assertNull($fresh->expires_at, 'still no expiry');
        $this->assertSame('active', $fresh->status);
        $this->assertSame(0, (int) $fresh->used_traffic_bytes, 'the volume is renewed');
        $this->assertContains($account->external_id, FakePanelAdapter::$resetTrafficCalls);
    }

    public function test_volume_only_gives_the_quota_back_and_leaves_the_date_alone(): void
    {
        $world = $this->world(RenewMode::VOLUME);
        [$account, $order] = $this->renewal($world);
        $before = $account->expires_at->toDateTimeString();

        $fresh = $this->renew($order);

        $this->assertSame(0, (int) $fresh->used_traffic_bytes);
        $this->assertSame(100.0, (float) $fresh->data_limit_gb);
        $this->assertSame($before, $fresh->expires_at->toDateTimeString(), 'the expiry is not ours to move');
        $this->assertContains($account->external_id, FakePanelAdapter::$resetTrafficCalls);
    }

    public function test_volume_only_on_an_expired_service_does_not_claim_it_is_active(): void
    {
        // The one mode that can leave a service in the past. Reporting «active» there would be the
        // bot telling a customer their expired service is fine.
        $world = $this->world(RenewMode::VOLUME);
        [, $order] = $this->renewal($world, ['status' => 'expired', 'expires_at' => now()->subDay()]);

        $fresh = $this->renew($order);

        $this->assertSame('expired', $fresh->status);
        $this->assertSame(0, (int) $fresh->used_traffic_bytes, 'the volume they paid for still arrives');
    }

    public function test_time_only_moves_the_date_and_never_touches_the_meter_or_the_cap(): void
    {
        // The mode for an unlimited-traffic product: a reset here is a write that means nothing, and
        // restoring the plan cap would take back the add-volume top-ups bought mid-period.
        $world = $this->world(RenewMode::TIME);
        [$account, $order] = $this->renewal($world, ['data_limit_gb' => 150.0]);

        $fresh = $this->renew($order);

        $this->assertSame(now()->addDays(30)->toDateString(), $fresh->expires_at->toDateString(),
            'a reset of the clock starts at now(), remainder and all');
        $this->assertSame(90 * 1073741824, (int) $fresh->used_traffic_bytes, 'the meter is left where it was');
        $this->assertSame(150.0, (float) $fresh->data_limit_gb, 'the top-up they bought is not taken back');
        $this->assertSame([], FakePanelAdapter::$resetTrafficCalls);
        $this->assertArrayNotHasKey($account->external_id, FakePanelAdapter::$dataLimits);
    }

    public function test_add_raises_the_ceiling_above_the_usage_instead_of_zeroing_it(): void
    {
        $world = $this->world(RenewMode::ADD);
        [$account, $order] = $this->renewal($world);

        $fresh = $this->renew($order);

        $this->assertSame(200.0, (float) $fresh->data_limit_gb, '100 held + 100 bought');
        $this->assertSame(200.0, FakePanelAdapter::$dataLimits[$account->external_id] ?? null,
            'the panel is told the absolute new ceiling');
        $this->assertSame(90 * 1073741824, (int) $fresh->used_traffic_bytes, '90 of 200, not 0 of 100');
        $this->assertSame([], FakePanelAdapter::$resetTrafficCalls);
        $this->assertSame(now()->addDays(34)->toDateString(), $fresh->expires_at->toDateString(),
            'ADD is the mode that keeps the remainder: 4 days left + 30 bought');
    }

    public function test_add_re_arms_the_usage_warnings_because_the_ceiling_moved(): void
    {
        // 90 of 100 has already fired the 80% alarm. Without clearing it, 90 of 200 would never
        // warn again — and nothing else in an additive renewal clears it.
        $world = $this->world(RenewMode::ADD);
        [, $order] = $this->renewal($world, ['meta' => ['traffic_alerts' => [80]]]);

        $this->assertSame([], $this->renew($order)->meta['traffic_alerts'] ?? null);
    }

    public function test_add_keeps_a_warning_the_usage_is_still_past_on_the_new_ceiling(): void
    {
        // «مشتری بعد از اینکه اشتراکش رو شارژ می‌کنه، مجدد همین پیام رو دریافت می‌کنه»: 170 of 100,
        // renewed to 200, is still 85% — clearing the ledger re-sent «۸۰٪ مصرف شد» right after the
        // payment. The 80% stays recorded; 95% and 100% are still ahead and still fire.
        $world = $this->world(RenewMode::ADD);
        [, $order] = $this->renewal($world, ['used_traffic_bytes' => 170 * 1073741824, 'meta' => ['traffic_alerts' => [80, 95, 100]]]);

        $fresh = $this->renew($order);

        $this->assertSame(200.0, (float) $fresh->data_limit_gb);
        $this->assertSame([80], $fresh->meta['traffic_alerts'] ?? null);
    }

    public function test_an_add_renewal_too_small_for_the_usage_still_says_the_volume_is_out(): void
    {
        // 250 of 100, renewed to 200: still exhausted. The approaching warnings are behind it; the
        // «حجم تمام شد» is not, and must reach the customer.
        $world = $this->world(RenewMode::ADD);
        [, $order] = $this->renewal($world, ['used_traffic_bytes' => 250 * 1073741824, 'meta' => ['traffic_alerts' => [80, 95, 100]]]);

        $this->assertSame([80, 95], $this->renew($order)->meta['traffic_alerts'] ?? null);
    }

    public function test_no_mode_turns_an_unlimited_service_into_a_capped_one(): void
    {
        foreach ([RenewMode::BOTH, RenewMode::VOLUME, RenewMode::TIME, RenewMode::ADD] as $mode) {
            $world = $this->world($mode);
            [$account, $order] = $this->renewal($world, ['data_limit_gb' => null]);

            $fresh = $this->renew($order);

            $this->assertNull($fresh->data_limit_gb, "[{$mode}] gave an unlimited service a cap");
            $this->assertArrayNotHasKey($account->external_id, FakePanelAdapter::$dataLimits, "[{$mode}]");
            $this->assertSame([], FakePanelAdapter::$resetTrafficCalls, "[{$mode}] reset a meter nobody caps");
        }
    }

    /**
     * «➕ پیشنهاد افزایشی» bought on the renewal invoice, mode by mode. The add-on sits on top of
     * whatever ceiling the mode writes — and on «فقط زمان», which writes none, on top of the current
     * one: the customer paid for twenty gigabytes whatever the panel's renewal setting says.
     */
    public function test_an_add_on_bought_on_the_renewal_invoice_lands_in_every_mode(): void
    {
        $expected = [
            RenewMode::BOTH => [120.0, 20 + 100],   // the plan's 100 again + 20; the meter sees both
            RenewMode::VOLUME => [120.0, 20 + 100],
            RenewMode::ADD => [220.0, 20 + 100],    // 100 held + 100 bought + 20
            RenewMode::TIME => [120.0, 20],         // 100 held + 20; only the add-on is new volume
        ];

        foreach ($expected as $mode => [$cap, $sold]) {
            FakePanelAdapter::$dataLimits = [];
            $world = $this->world($mode);
            [$account, $order] = $this->renewal($world, ['meta' => ['traffic_alerts' => [80]]]);
            $order->update(['meta' => array_merge($order->meta, ['bonus_gb' => 20])]);

            $fresh = $this->renew($order->fresh());

            $this->assertSame($cap, (float) $fresh->data_limit_gb, "[{$mode}] the account");
            $this->assertSame($cap, FakePanelAdapter::$dataLimits[$account->external_id] ?? null, "[{$mode}] the panel");
            $this->assertSame([], $fresh->meta['traffic_alerts'] ?? null, "[{$mode}] the ceiling moved, so the warnings re-arm");
            $this->assertEqualsWithDelta($sold, (float) $world['panel']->fresh()->sold_gb, 0.001, "[{$mode}] the quota meter");
        }
    }

    public function test_extra_days_bought_on_the_renewal_invoice_land_wherever_the_date_moves(): void
    {
        // Four days left, a thirty-day plan, five days bought on the invoice.
        $expected = [RenewMode::BOTH => 35, RenewMode::TIME => 35, RenewMode::ADD => 39];

        foreach ($expected as $mode => $days) {
            $world = $this->world($mode);
            [, $order] = $this->renewal($world);
            $order->update(['meta' => array_merge($order->meta, ['bonus_days' => 5])]);

            $this->assertSame(now()->addDays($days)->toDateString(), $this->renew($order->fresh())->expires_at->toDateString(), "[{$mode}]");
        }
    }

    public function test_the_add_on_is_written_as_an_absolute_ceiling_so_a_retry_cannot_double_it(): void
    {
        $world = $this->world();
        [$account, $order] = $this->renewal($world);
        $order->update(['meta' => array_merge($order->meta, ['bonus_gb' => 20])]);

        $this->renew($order->fresh());
        $again = $this->renew($order->fresh());

        $this->assertSame(120.0, (float) $again->data_limit_gb);
        $this->assertSame(120.0, FakePanelAdapter::$dataLimits[$account->external_id] ?? null);
    }

    public function test_an_add_on_on_time_only_survives_the_moved_services_cycle_restore(): void
    {
        // A service moved with 30 GB left of its 100 GB cycle, waiting for bot:restore-cycle-caps.
        // The renewal on «فقط زمان» does not drop that stamp, so the restore must keep the add-on.
        $world = $this->world(RenewMode::TIME);
        [, $order] = $this->renewal($world, ['data_limit_gb' => 30.0, 'meta' => [
            CycleCap::CAP => 100.0, CycleCap::AT => now()->addDays(10)->toIso8601String(), CycleCap::BASE => 30.0,
        ]]);
        $order->update(['meta' => array_merge($order->meta, ['bonus_gb' => 20])]);

        $fresh = $this->renew($order->fresh());

        $this->assertSame(50.0, (float) $fresh->data_limit_gb);
        $this->assertSame(120.0, CycleCap::target($fresh), "the cycle's 100 GB + the 20 bought on the renewal");

        // …and the sweep that actually runs at the turn of the cycle writes exactly that, rather
        // than the bare 100 GB the stamp names.
        $this->travel(11)->days();
        $this->artisan('bot:restore-cycle-caps')->assertSuccessful();

        $this->assertSame(120.0, (float) $fresh->fresh()->data_limit_gb);
        $this->assertSame(120.0, FakePanelAdapter::$dataLimits[$fresh->external_id] ?? null);
    }

    /**
     * A day-based add-on goes where the plan's own days go, and nowhere a renewal does not move the
     * date. A plan with no expiry has none to push — «0 days + 5» would put a date on a service sold
     * as never expiring, and expire it — and «📦 فقط حجم» is the seller's word that renewals leave the
     * date alone. An extra-days add-on is offered on neither; these are the strays an invoice drawn before the
     * seller changed the plan or the panel's mode can still carry.
     */
    public function test_extra_days_never_move_a_date_the_renewal_itself_does_not_move(): void
    {
        $world = $this->world(null, ['duration_days' => 0]);
        [, $order] = $this->renewal($world, ['expires_at' => null]);
        $order->update(['meta' => array_merge($order->meta, ['bonus_days' => 5, 'bonus_gb' => 20])]);

        $fresh = $this->renew($order->fresh());

        $this->assertNull($fresh->expires_at, 'a timeless service is not given a date');
        $this->assertSame('active', $fresh->status);
        $this->assertSame(120.0, (float) $fresh->data_limit_gb, 'the volume half of the invoice still lands');

        $world = $this->world(RenewMode::VOLUME);
        [$account, $order] = $this->renewal($world);
        $before = $account->expires_at->toDateTimeString();
        $order->update(['meta' => array_merge($order->meta, ['bonus_days' => 5])]);

        $this->assertSame($before, $this->renew($order->fresh())->expires_at->toDateTimeString(), '«فقط حجم» keeps its date');
    }

    /**
     * The add-on's days sit on top of the period's start, and the period starts today on an expired
     * service in every mode, and today for ADD inside a grace window — never on the courtesy days.
     */
    public function test_extra_days_on_an_expired_or_grace_service_count_from_today(): void
    {
        foreach ([RenewMode::BOTH, RenewMode::TIME, RenewMode::ADD] as $mode) {
            $world = $this->world($mode);
            [, $order] = $this->renewal($world, ['status' => 'expired', 'expires_at' => now()->subDays(3)]);
            $order->update(['meta' => array_merge($order->meta, ['bonus_days' => 5])]);

            $fresh = $this->renew($order->fresh());

            $this->assertSame(now()->addDays(35)->toDateString(), $fresh->expires_at->toDateString(), "[{$mode}] today + 30 + 5");
            $this->assertSame('active', $fresh->status, "[{$mode}]");
        }

        $world = $this->world(RenewMode::ADD);
        [, $order] = $this->renewal($world, [
            'expires_at' => now()->addDays(3),
            'meta' => ['grace_granted' => true, 'grace_until' => now()->addDays(3)->toDateTimeString()],
        ]);
        $order->update(['meta' => array_merge($order->meta, ['bonus_days' => 5])]);

        $this->assertSame(now()->addDays(35)->toDateString(), $this->renew($order->fresh())->expires_at->toDateString(),
            'the three courtesy days are not sold back under the add-on either');
    }

    /** setDataLimit() calls made through the adapter below, in order. @var list<?float> */
    public static array $capWrites = [];

    /**
     * The job's own retry: the panel took the new ceiling, the write that switches the client back
     * on failed, and the account row still holds the old figures — exactly the half-done state
     * ProvisionAccountJob retries from. On «فقط زمان» and «افزودن» the ceiling is built on the
     * CURRENT one, so it is the row, not the panel, that has to be read, or the retry hands out a
     * second twenty gigabytes (and on ADD a second month).
     */
    public function test_a_retry_after_the_panel_took_the_add_on_writes_the_same_ceiling(): void
    {
        // An exhausted x-ui client reports itself switched off, so every renewal here goes on to
        // ReEnable — and that is the call the first attempt loses.
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new class($panel) extends FakePanelAdapter
                {
                    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
                    {
                        parent::setDataLimit($externalId, $dataLimitGb);
                        PanelRenewModeTest::$capWrites[] = $dataLimitGb;

                        return new AccountResult($externalId, null, [], 0, $dataLimitGb, Carbon::now()->addDays(30), 'disabled');
                    }
                };
            }
        });

        $expected = [
            RenewMode::TIME => [120.0, 20, 30],    // 100 held + 20; only the add-on is new volume
            RenewMode::ADD => [220.0, 120, 34],    // 100 held + 100 + 20; 4 days left + 30
        ];

        foreach ($expected as $mode => [$cap, $sold, $days]) {
            self::$capWrites = [];
            $world = $this->world($mode);
            [$account, $order] = $this->renewal($world);
            $order->update(['meta' => array_merge($order->meta, ['bonus_gb' => 20])]);

            FakePanelAdapter::$failSetEnabled = true;
            try {
                $this->renew($order->fresh());
                $this->fail("[{$mode}] the first attempt was meant to fail at ReEnable");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('cannot toggle', $e->getMessage());
            }
            $this->assertSame(100.0, (float) $account->fresh()->data_limit_gb, "[{$mode}] precondition: the row was not written");

            FakePanelAdapter::$failSetEnabled = false;
            $fresh = $this->renew($order->fresh());

            $this->assertSame([$cap, $cap], self::$capWrites, "[{$mode}] both attempts write the one ceiling");
            $this->assertSame($cap, (float) $fresh->data_limit_gb, "[{$mode}]");
            $this->assertSame(now()->addDays($days)->toDateString(), $fresh->expires_at->toDateString(), "[{$mode}]");
            $this->assertEqualsWithDelta($sold, (float) $world['panel']->fresh()->sold_gb, 0.001, "[{$mode}] metered once");
        }
    }

    public function test_an_add_on_never_caps_an_unlimited_service(): void
    {
        foreach ([RenewMode::BOTH, RenewMode::TIME, RenewMode::ADD] as $mode) {
            $world = $this->world($mode);
            [$account, $order] = $this->renewal($world, ['data_limit_gb' => null]);
            $order->update(['meta' => array_merge($order->meta, ['bonus_gb' => 20])]);

            $this->assertNull($this->renew($order->fresh())->data_limit_gb, "[{$mode}]");
            $this->assertArrayNotHasKey($account->external_id, FakePanelAdapter::$dataLimits, "[{$mode}]");
        }
    }

    public function test_a_renewal_from_inside_grace_still_starts_from_today(): void
    {
        // A courtesy extension is not paid time. It only changes the answer for ADD now — the reset
        // modes start from now() regardless — and ADD is exactly the mode that would otherwise sell
        // the shop's own courtesy days back to the customer.
        foreach ([RenewMode::BOTH, RenewMode::TIME, RenewMode::ADD] as $mode) {
            $world = $this->world($mode);
            [, $order] = $this->renewal($world, [
                'expires_at' => now()->addDays(3),
                'meta' => ['grace_granted' => true, 'grace_until' => now()->addDays(3)->toDateTimeString()],
            ]);

            $fresh = $this->renew($order);

            $this->assertSame(now()->addDays(30)->toDateString(), $fresh->expires_at->toDateString(), "[{$mode}]");
            $this->assertFalse((bool) ($fresh->meta['grace_granted'] ?? false), "[{$mode}]");
        }
    }

    public function test_an_unknown_stored_mode_falls_back_rather_than_breaking_renewals(): void
    {
        // A hand-edited meta blob, or a mode removed in a later release. Renewals must keep working.
        $world = $this->world('whatever-this-is');
        [, $order] = $this->renewal($world);

        $this->assertSame(RenewMode::BOTH, RenewMode::of($world['panel']));
        $this->assertSame(0, (int) $this->renew($order)->used_traffic_bytes);
    }

    // ── The admin side ──────────────────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 999], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => 999, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => 999, 'type' => 'private'],
                    'from' => ['id' => 999, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_advanced_panel_screen_states_the_mode_and_offers_to_change_it(): void
    {
        $world = $this->world(RenewMode::ADD);

        $body = $this->tap($world['tenant'], 'apaneladv:'.$world['panel']->id);

        $this->assertStringContainsString('panelrenew:'.$world['panel']->id, $body);
        $this->assertStringContainsString('نوع تمدید', $body);
        $this->assertStringContainsString('افزودن به اشتراک', $body);
    }

    public function test_the_mode_list_ticks_the_current_one_and_explains_all_four(): void
    {
        $world = $this->world(RenewMode::TIME);

        $body = $this->tap($world['tenant'], 'panelrenew:'.$world['panel']->id);

        foreach (array_keys(RenewMode::MODES) as $mode) {
            $this->assertStringContainsString("panelrenewset:{$world['panel']->id}:{$mode}", $body);
        }
        // The tick is on the stored mode, and on that one only.
        $this->assertStringContainsString('✅ 📅 فقط زمان', $body);
        $this->assertStringNotContainsString('✅ ♻️', $body);
    }

    /**
     * The screen answers «۴۰ روز میشه یا ۳۰ روز؟» without anybody having to ask.
     *
     * The labels are four nouns and the help lines are one sentence each; neither carries the
     * arithmetic, and the arithmetic is what the seller was actually choosing between.
     */
    public function test_the_mode_list_works_the_example_through_in_days(): void
    {
        $world = $this->world();

        $body = $this->tap($world['tenant'], 'panelrenew:'.$world['panel']->id);

        $this->assertStringContainsString('۱۰ روز', $body, 'the example has to be on the screen');
        $this->assertStringContainsString('۳۰ روز (۱۰ روز باقی‌مانده حساب نمی‌شود)', $body);
        $this->assertStringContainsString('۴۰ روز', $body);
    }

    public function test_picking_a_mode_stores_it_on_that_panel_alone(): void
    {
        $world = $this->world();
        $other = Panel::create([
            'tenant_id' => $world['tenant']->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://other.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->tap($world['tenant'], "panelrenewset:{$world['panel']->id}:".RenewMode::ADD);

        $this->assertSame(RenewMode::ADD, RenewMode::of($world['panel']->fresh()));
        $this->assertSame(RenewMode::BOTH, RenewMode::of($other->fresh()), 'panels are set independently');
    }

    public function test_a_stale_button_naming_an_unknown_mode_is_refused_not_stored(): void
    {
        $world = $this->world(RenewMode::VOLUME);

        $body = $this->tap($world['tenant'], "panelrenewset:{$world['panel']->id}:nonsense");

        $this->assertStringContainsString('شناخته نشد', $body);
        $this->assertSame(RenewMode::VOLUME, RenewMode::of($world['panel']->fresh()));
    }

    public function test_a_stranger_cannot_read_or_set_another_shops_panel(): void
    {
        $mine = $this->world(RenewMode::VOLUME);
        $theirs = $this->world(RenewMode::ADD);

        $body = $this->tap($mine['tenant'], "panelrenewset:{$theirs['panel']->id}:".RenewMode::TIME);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(RenewMode::ADD, RenewMode::of($theirs['panel']->fresh()));
    }

    /** Thirty held days were thrown away: «افزودن» counted from now() because the row has no date yet. */
    public function test_adding_to_a_service_not_yet_connected_keeps_its_held_days(): void
    {
        $world = $this->world(RenewMode::ADD);
        [, $order] = $this->renewal($world, ['expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30, 'used_traffic_bytes' => 0]);

        $fresh = $this->renew($order);

        $this->assertSame(now()->addDays(60)->toDateString(), $fresh->expires_at->toDateString());
        $this->assertFalse((bool) $fresh->starts_on_first_use, 'its clock runs: the next sync must not announce a first connection');
    }

    public function test_a_volume_only_renewal_leaves_a_waiting_service_waiting(): void
    {
        $world = $this->world(RenewMode::VOLUME);
        [, $order] = $this->renewal($world, ['expires_at' => null, 'starts_on_first_use' => true, 'hold_days' => 30]);

        $fresh = $this->renew($order);

        $this->assertNull($fresh->expires_at);
        $this->assertTrue((bool) $fresh->starts_on_first_use);
        $this->assertSame(30, (int) $fresh->hold_days);
    }
}
