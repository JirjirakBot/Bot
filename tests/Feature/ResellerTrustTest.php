<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerLevel;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Support\ResellerAutoApproval;
use App\Support\ResellerProgram;
use App\Support\ResellerTrust;
use App\Support\ServiceTargets;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎖 امتیاز اعتماد» + automatic levels + level-gated panels, and «⚡️ تأیید خودکار» for applications.
 */
class ResellerTrustTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 999;

    private const CUSTOMER = 4242;

    private Nutgram $outbox;

    /** What the applicant's own chat received on the final tap. */
    private string $applicantSaw = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $this->outbox);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $program = []): Tenant
    {
        $tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [self::OWNER], 'reseller_program' => $program],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);

        return $tenant;
    }

    private function reseller(Tenant $shop, array $user = [], array $attrs = []): Reseller
    {
        $u = BotUser::create(array_merge(['tenant_id' => $shop->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'R', 'created_at' => now()->subDays(400)], $user));

        return Reseller::create(array_merge([
            'bot_user_id' => $u->id, 'parent_tenant_id' => $shop->id, 'tier' => 'advanced',
            'status' => 'active', 'credit' => 0, 'credit_ceiling' => 10_000_000, 'discount_percent' => 10,
        ], $attrs));
    }

    private function tx(Reseller $r, string $type, int $amount, int $daysAgo = 1, ?int $balanceAfter = null): void
    {
        ResellerTransaction::create([
            'reseller_id' => $r->id, 'amount' => $amount, 'type' => $type,
            'balance_after' => $balanceAfter ?? 0, 'created_at' => now()->subDays($daysAgo),
        ]);
    }

    private int $nextCustomer = 70000;

    /**
     * A real sale: an order bought by an end customer, its services' traffic, and the credit-ledger
     * `purchase` row that references the order — what both bots write.
     */
    private function sale(Reseller $r, int $value, ?int $customerTg = null, int $daysAgo = 2, bool $used = true, array $order = []): Order
    {
        $customerTg ??= $this->nextCustomer++;
        $buyer = BotUser::firstOrCreate(
            ['tenant_id' => $r->parent_tenant_id, 'telegram_id' => $customerTg],
            ['first_name' => 'C'],
        );
        $o = Order::create(array_merge([
            'tenant_id' => $r->parent_tenant_id, 'bot_user_id' => $buyer->id, 'reseller_id' => $r->id,
            'type' => 'new', 'status' => 'active', 'amount' => $value,
        ], $order));
        $panel = Panel::firstOrCreate(['tenant_id' => $r->parent_tenant_id, 'name' => 'P'], ['type' => '3x-ui', 'base_url' => 'https://p.test', 'token' => 't', 'status' => 'active']);
        Account::create([
            'order_id' => $o->id, 'tenant_id' => $r->parent_tenant_id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'external_id' => 'acc'.$o->id, 'used_traffic_bytes' => $used ? 1_000_000 : 0, 'status' => 'active',
        ]);
        ResellerTransaction::create([
            'reseller_id' => $r->id, 'amount' => -$value, 'type' => 'purchase', 'balance_after' => 0,
            'reference_type' => $o->getMorphClass(), 'reference_id' => $o->id, 'created_at' => now()->subDays($daysAgo),
        ]);
        $o->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $o;
    }

    /** A reseller whose record earns every component in full: 100 points (20 real sales over 10 customers). */
    private function perfect(Reseller $r): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->sale($r, 500_000, 80000 + intdiv($i, 2));
        }
        $this->tx($r, 'topup', 5_000_000, 3);
        $this->tx($r, 'topup', 5_000_000, 4);
    }

    // ── the score ───────────────────────────────────────────────────────

    public function test_a_reseller_with_a_full_record_scores_100_and_a_refund_costs_exactly_its_part(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->perfect($r);

        $this->assertSame(100, ResellerTrust::compute($r, $shop)['score']);

        // 40٪ of the sold value handed back, against a 20٪ tolerance: the refunds part (15) is gone.
        $this->tx($r, 'refund', 4_000_000, 1);
        $this->assertSame(85, ResellerTrust::compute($r->fresh(), $shop)['score']);
    }

    // ── anti-gaming rules ───────────────────────────────────────────────

    public function test_a_hundred_tiny_purchases_score_nothing_for_sales_and_volume_and_two_small_topups_little(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        for ($i = 0; $i < 100; $i++) {
            $this->sale($r, 1_000, null);
        }
        $this->tx($r, 'topup', 1_000, 3);
        $this->tx($r, 'topup', 1_000, 4);

        $p = ResellerTrust::compute($r, $shop)['parts'];
        $this->assertEqualsWithDelta(0.0, $p['sales']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['volume']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['customers']['points'], 0.01);
        $this->assertLessThan(0.1, $p['topups']['points']);
        $this->assertLessThan(40, ResellerTrust::compute($r, $shop)['score']);
    }

    public function test_the_minimum_sale_defaults_to_half_the_cheapest_active_plan_and_is_owner_editable(): void
    {
        $shop = $this->shop();
        $this->assertSame(ResellerTrust::FALLBACK_MIN_SALE, ResellerTrust::automaticMinSale($shop));

        Plan::create(['tenant_id' => $shop->id, 'category_id' => Category::create(['tenant_id' => $shop->id, 'name' => 'c', 'is_visible' => true])->id, 'name' => 'Cheap', 'duration_days' => 30, 'price_retail' => 200_000, 'is_active' => true]);
        $this->assertSame(100_000, ResellerTrust::automaticMinSale($shop));

        $r = $this->reseller($shop);
        $this->sale($r, 60_000);
        $this->assertEqualsWithDelta(0.0, ResellerTrust::compute($r, $shop->fresh())['parts']['sales']['points'], 0.01);
        ResellerTrust::save($shop->fresh(), 'targets', 50_000, 'min_sale');
        $this->assertGreaterThan(0, ResellerTrust::compute($r->fresh(), $shop->fresh())['parts']['sales']['points']);
    }

    public function test_a_refunded_sale_drops_out_of_count_volume_and_customers_even_when_rebought(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->perfect($r);
        $this->assertSame(100, ResellerTrust::compute($r, $shop)['score']);

        // Every sale refunded (status or a refund ledger row) and re-bought by the same customer.
        $ids = Order::where('reseller_id', $r->id)->pluck('id');
        foreach ($ids as $n => $id) {
            if ($n % 2 === 0) {
                Order::whereKey($id)->update(['status' => 'refunded']);
            } else {
                ResellerTransaction::create(['reseller_id' => $r->id, 'amount' => 500_000, 'type' => 'refund', 'balance_after' => 0,
                    'reference_type' => (new Order)->getMorphClass(), 'reference_id' => $id, 'created_at' => now()->subDay()]);
            }
        }
        $p = ResellerTrust::compute($r->fresh(), $shop)['parts'];
        $this->assertEqualsWithDelta(0.0, $p['sales']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['volume']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['customers']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['refunds']['points'], 0.01);
    }

    public function test_self_purchases_count_as_one_capped_customer_and_never_as_a_distinct_one(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        for ($i = 0; $i < 20; $i++) {
            $this->sale($r, 500_000, self::CUSTOMER);
        }
        $p = ResellerTrust::compute($r, $shop)['parts'];
        // A seller who buys from credit and hands services out by hand gets some credit, but no more than
        // one customer's 25% share: 5 of 20 sales (15 × ¼) and 2.5M of 10M volume (20 × ¼).
        $this->assertEqualsWithDelta(3.75, $p['sales']['points'], 0.01);
        $this->assertEqualsWithDelta(5.0, $p['volume']['points'], 0.01);
        $this->assertEqualsWithDelta(0.0, $p['customers']['points'], 0.01);
    }

    public function test_an_abandoned_service_does_not_count_but_a_fresh_one_does(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->sale($r, 500_000, null, 20, false);
        $this->assertEqualsWithDelta(0.0, ResellerTrust::compute($r, $shop)['parts']['customers']['points'], 0.01, 'old and never used');
        $this->sale($r, 500_000, null, 2, false);
        $this->sale($r, 500_000, null, 20, true);
        $this->assertEqualsWithDelta(6.0, ResellerTrust::compute($r->fresh(), $shop)['parts']['customers']['points'], 0.01, 'fresh + used = 2 of 5 customers');
    }

    public function test_one_customer_cannot_max_the_score(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        for ($i = 0; $i < 60; $i++) {
            $this->sale($r, 500_000, 91000);
        }
        $this->tx($r, 'topup', 5_000_000, 3);
        $p = ResellerTrust::compute($r, $shop)['parts'];
        // 25٪ of the targets: 5 of 20 sales, 2.5M of 10M, 1 of 5 customers.
        $this->assertEqualsWithDelta(15 * 5 / 20, $p['sales']['points'], 0.01);
        $this->assertEqualsWithDelta(20 * 0.25, $p['volume']['points'], 0.01);
        $this->assertEqualsWithDelta(15 / 5, $p['customers']['points'], 0.01);
        $this->assertLessThan(75, ResellerTrust::compute($r, $shop)['score']);
    }

    public function test_real_spread_volume_scores_high_and_old_stored_settings_get_defaults_for_new_keys(): void
    {
        $shop = $this->shop(['trust' => ['weights' => ['age' => 10, 'sales' => 20], 'targets' => ['topups_90' => 2]]]);
        $s = ResellerTrust::settings($shop);
        $this->assertSame(20, $s['weights']['sales']);
        $this->assertSame(15, $s['weights']['customers']);
        $this->assertSame(5, $s['targets']['customers_90']);
        $this->assertSame(0, $s['targets']['min_sale']);
        $this->assertSame(25, $s['targets']['customer_cap_pct']);

        $r = $this->reseller($shop);
        $this->perfect($r);
        $this->assertGreaterThanOrEqual(95, ResellerTrust::compute($r, $shop)['score']);
    }

    public function test_topups_are_scored_by_value(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->tx($r, 'topup', 2_500_000, 3);
        $this->assertEqualsWithDelta(5.0, ResellerTrust::compute($r, $shop)['parts']['topups']['points'], 0.01);
        $this->tx($r, 'topup', 2_500_000, 4);
        $this->assertEqualsWithDelta(10.0, ResellerTrust::compute($r->fresh(), $shop)['parts']['topups']['points'], 0.01);
    }

    public function test_weights_are_relative_and_a_zero_weight_drops_a_part(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->perfect($r);
        $this->tx($r, 'refund', 4_000_000, 1);

        ResellerTrust::save($shop, 'weights', 0, 'refunds');
        // Without the refunds part the other six (85 of 100) are all full → 100.
        $this->assertSame(100, ResellerTrust::compute($r->fresh(), $shop->fresh())['score']);
    }

    public function test_debt_scores_by_headroom_and_by_how_long_it_has_been_open_and_a_ban_zeroes_everything(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop, [], ['credit' => -5_000_000]);
        $this->perfect($r);
        // The balance went negative 7 days ago: half the ceiling used, half the 14 days gone → debt part 0.5 × 15.
        $this->tx($r, 'purchase', -1, 7, -5_000_000);
        $this->assertSame(7, ResellerTrust::overdueDays($r));
        $score = ResellerTrust::compute($r->fresh(), $shop);
        $this->assertEqualsWithDelta(7.5, $score['parts']['debt']['points'], 0.01);

        $r->botUser->forceFill(['is_banned' => true])->save();
        $this->assertSame(0, ResellerTrust::compute($r->fresh(), $shop)['score']);
    }

    // ── levels ──────────────────────────────────────────────────────────

    private function levels(Tenant $shop): array
    {
        return [
            ResellerLevel::create(['tenant_id' => $shop->id, 'name' => 'Silver', 'price_per_gb' => 3000, 'min_score' => 30]),
            ResellerLevel::create(['tenant_id' => $shop->id, 'name' => 'Gold', 'price_per_gb' => 2000, 'min_score' => 70]),
        ];
    }

    public function test_promotion_is_immediate_and_demotion_waits_for_the_grace_and_a_lock_pins_the_level(): void
    {
        $shop = $this->shop();
        [$silver, $gold] = $this->levels($shop);
        $r = $this->reseller($shop);

        $r->forceFill(['trust_score' => 80])->save();
        $move = ResellerTrust::applyLevel($r->fresh(), $shop);
        $this->assertSame('up', $move['direction']);
        $this->assertSame((int) $gold->id, (int) $r->fresh()->price_level_id);
        $this->assertTrue(AuditLog::where('action', 'reseller.level_auto')->exists());

        // A bad day: under Gold (70) but over Silver. Not demoted yet — the clock starts.
        $r = $r->fresh();
        $r->forceFill(['trust_score' => 50])->save();
        $this->assertNull(ResellerTrust::applyLevel($r->fresh(), $shop));
        $this->assertNotNull($r->fresh()->level_below_since);
        $this->assertSame((int) $gold->id, (int) $r->fresh()->price_level_id);

        // A recovery clears the clock.
        $r->forceFill(['trust_score' => 75])->save();
        $this->assertNull(ResellerTrust::applyLevel($r->fresh(), $shop));
        $this->assertNull($r->fresh()->level_below_since);

        // Below for the whole grace (7 days): demoted to the highest level still met.
        $r->forceFill(['trust_score' => 50, 'level_below_since' => now()->subDays(8)])->save();
        $move = ResellerTrust::applyLevel($r->fresh(), $shop);
        $this->assertSame('down', $move['direction']);
        $this->assertSame((int) $silver->id, (int) $r->fresh()->price_level_id);

        // Locked: never moved, either way.
        $r->forceFill(['level_locked' => true, 'trust_score' => 99])->save();
        $this->assertNull(ResellerTrust::applyLevel($r->fresh(), $shop));
        $this->assertSame((int) $silver->id, (int) $r->fresh()->price_level_id);
    }

    public function test_an_owner_assigned_level_without_a_threshold_is_never_taken_away(): void
    {
        $shop = $this->shop();
        [$silver] = $this->levels($shop);
        $vip = ResellerLevel::create(['tenant_id' => $shop->id, 'name' => 'VIP', 'price_per_gb' => 1000]);
        $r = $this->reseller($shop, [], ['price_level_id' => $vip->id, 'trust_score' => 5, 'level_below_since' => now()->subDays(30)]);

        $this->assertNull(ResellerTrust::applyLevel($r->fresh(), $shop));
        $this->assertSame((int) $vip->id, (int) $r->fresh()->price_level_id);
    }

    public function test_promotion_never_replaces_an_owner_assigned_level_that_has_no_threshold(): void
    {
        $shop = $this->shop();
        $this->levels($shop);
        // The owner's hand-picked VIP: cheapest per-GB, no threshold. A high score must not swap it for a dearer ladder level.
        $vip = ResellerLevel::create(['tenant_id' => $shop->id, 'name' => 'VIP', 'price_per_gb' => 1000]);
        $r = $this->reseller($shop, [], ['price_level_id' => $vip->id, 'trust_score' => 95]);

        $this->assertNull(ResellerTrust::applyLevel($r->fresh(), $shop));
        $this->assertSame((int) $vip->id, (int) $r->fresh()->price_level_id);
        $this->assertFalse(AuditLog::where('action', 'reseller.level_auto')->exists());
    }

    public function test_a_demotion_gate_does_not_strand_the_paid_node_of_an_order_already_placed(): void
    {
        $shop = $this->shop();
        [$silver, $gold] = $this->levels($shop);
        $panel = Panel::create(['tenant_id' => $shop->id, 'name' => 'Gold server', 'type' => '3x-ui', 'base_url' => 'https://p.test', 'token' => 't', 'status' => 'active', 'meta' => [ResellerTrust::PANEL_KEY => $gold->id]]);
        $r = $this->reseller($shop, [], ['price_level_id' => $silver->id]);
        $sub = Tenant::create([
            'type' => 'reseller', 'name' => 'Sub', 'slug' => 'sub-'.Str::lower(Str::random(6)), 'bot_token' => '9:sub',
            'status' => 'active', 'currency' => 'IRT', 'parent_tenant_id' => $shop->id, 'reseller_id' => $r->id,
        ]);

        // New sales are gated, but the node a customer already chose (and paid for) is not.
        $this->assertContains((int) $panel->id, ServiceTargets::hiddenPanels($sub->fresh()));
        $this->assertNotContains((int) $panel->id, ServiceTargets::hiddenByReseller($sub->fresh()));
    }

    public function test_the_daily_command_scores_everybody_but_moves_levels_only_when_the_shop_switched_it_on_and_tells_the_reseller(): void
    {
        $shop = $this->shop();
        $this->levels($shop);
        $r = $this->reseller($shop);
        $this->perfect($r);

        Artisan::call('bot:reseller-trust');
        $this->assertSame(100, (int) $r->fresh()->trust_score);
        $this->assertNotNull($r->fresh()->trust_computed_at);
        $this->assertNull($r->fresh()->price_level_id, 'auto-levelling is OFF by default');

        ResellerTrust::save($shop->fresh(), 'auto_level', true);
        Artisan::call('bot:reseller-trust');
        $this->assertNotNull($r->fresh()->price_level_id);
        $out = $this->outboxText();
        $this->assertStringContainsString('ارتقا یافتید', $out);
        $this->assertStringContainsString('reseller:mylevel', $out);
    }

    public function test_a_suspended_shops_resellers_are_not_scored_or_moved(): void
    {
        $shop = $this->shop();
        $r = $this->reseller($shop);
        $this->perfect($r);
        $shop->update(['status' => 'suspended']);

        Artisan::call('bot:reseller-trust');
        $this->assertNull($r->fresh()->trust_score);
    }

    // ── panels gated by level ───────────────────────────────────────────

    public function test_a_panel_gated_to_a_level_is_hidden_from_resellers_below_it_until_they_are_promoted(): void
    {
        $shop = $this->shop();
        [$silver, $gold] = $this->levels($shop);
        $panel = Panel::create(['tenant_id' => $shop->id, 'name' => 'Gold server', 'type' => '3x-ui', 'base_url' => 'https://p.test', 'token' => 't', 'status' => 'active', 'meta' => [ResellerTrust::PANEL_KEY => $gold->id]]);
        $open = Panel::create(['tenant_id' => $shop->id, 'name' => 'Open', 'type' => '3x-ui', 'base_url' => 'https://q.test', 'token' => 't', 'status' => 'active']);
        $r = $this->reseller($shop, [], ['price_level_id' => $silver->id]);
        $sub = Tenant::create([
            'type' => 'reseller', 'name' => 'Sub', 'slug' => 'sub-'.Str::lower(Str::random(6)), 'bot_token' => '9:sub',
            'status' => 'active', 'currency' => 'IRT', 'parent_tenant_id' => $shop->id, 'reseller_id' => $r->id,
        ]);

        $this->assertSame([(int) $panel->id], ResellerTrust::gatedPanels($r->fresh()));
        $hidden = ServiceTargets::hiddenPanels($sub->fresh());
        $this->assertContains((int) $panel->id, $hidden);
        $this->assertNotContains((int) $open->id, $hidden);
        // The owner's own stored list is untouched — a gated panel never leaks into it.
        $this->assertSame([], ResellerProgram::hiddenPanelsOf($r->fresh()));

        $r->update(['price_level_id' => $gold->id]);
        $this->assertSame([], ResellerTrust::gatedPanels($r->fresh()));
        $this->assertNotContains((int) $panel->id, ServiceTargets::hiddenPanels($sub->fresh()));

        // A reseller with no level at all is below any gate.
        $r->update(['price_level_id' => null]);
        $this->assertSame([(int) $panel->id], ResellerTrust::gatedPanels($r->fresh()));
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_the_owner_settings_are_typed_one_prompt_at_a_time_and_each_is_cancelable(): void
    {
        $shop = $this->shop();
        $this->assertStringContainsString('خاموش', $this->tap($shop, 'rtrust'));
        $this->tap($shop, 'rtrusttoggle');
        $this->assertTrue(ResellerTrust::settings($shop->fresh())['auto_level']);

        $this->tap($shop, 'rtrustnum:grace');
        $this->assertStringContainsString('❌', $this->say($shop, 'abc'), 'a non-number re-asks');
        $saved = $this->say($shop, '14');
        $this->assertSame(14, ResellerTrust::settings($shop->fresh())['grace_days']);
        $this->assertStringContainsString('rtrust', $saved);

        $this->tap($shop, 'rtrustnum:w.sales');
        $this->say($shop, '35');
        $this->assertSame(35, ResellerTrust::settings($shop->fresh())['weights']['sales']);
        $this->tap($shop, 'rtrustnum:t.sales_30');
        $this->say($shop, '50');
        $this->assertSame(50, ResellerTrust::settings($shop->fresh())['targets']['sales_30']);
        // A later save of another programme setting keeps them.
        ResellerProgram::save($shop->fresh(), ['discount_percent' => 20]);
        $this->assertSame(35, ResellerTrust::settings($shop->fresh())['weights']['sales']);

        // Cancel returns to the weights screen and changes nothing.
        $this->tap($shop, 'rtrustnum:w.age');
        $cancel = $this->tap($shop, 'cancel');
        $this->assertStringContainsString('وزن‌ها', $cancel);
        $this->assertSame(10, ResellerTrust::settings($shop->fresh())['weights']['age']);
    }

    public function test_a_levels_minimum_score_is_typed_with_a_no_condition_button_and_the_list_has_an_add_button(): void
    {
        $shop = $this->shop();
        $level = ResellerLevel::create(['tenant_id' => $shop->id, 'name' => 'Gold', 'price_per_gb' => 2000]);

        $list = $this->tap($shop, 'rtrustlvls');
        $this->assertStringContainsString('rlvlnew', $list, '➕ on every list');
        $this->assertStringContainsString("rtrustmin:{$level->id}", $list);

        $prompt = $this->tap($shop, "rtrustmin:{$level->id}");
        $this->assertStringContainsString("rtrustminclear:{$level->id}", $prompt);
        $this->assertStringContainsString('❌', $this->say($shop, '150'));
        $this->say($shop, '70');
        $this->assertSame(70, (int) $level->fresh()->min_score);

        $this->tap($shop, "rtrustminclear:{$level->id}");
        $this->assertNull($level->fresh()->min_score);
    }

    public function test_the_owner_card_shows_the_breakdown_recomputes_and_locks_and_the_reseller_sees_their_own_level(): void
    {
        $shop = $this->shop();
        [$silver, $gold] = $this->levels($shop);
        $r = $this->reseller($shop, [], ['price_level_id' => $silver->id]);
        $this->perfect($r);

        $this->assertStringContainsString("aresscore:{$r->id}", $this->tap($shop, "adminres:{$r->id}"));
        $card = $this->tap($shop, "aresscorerun:{$r->id}");
        $this->assertSame(100, (int) $r->fresh()->trust_score);
        $this->assertStringContainsString('جزئیات امتیاز', $card);
        $this->assertStringContainsString('Gold', $card, 'the next level and what it needs / is reached');

        $this->tap($shop, "areslock:{$r->id}");
        $this->assertTrue($r->fresh()->level_locked);
        $this->tap($shop, "areslock:{$r->id}");
        $this->assertFalse($r->fresh()->level_locked);

        $mine = $this->tap($shop, 'reseller:mylevel', self::CUSTOMER);
        $this->assertStringContainsString('سطح من', $mine);
        $this->assertStringContainsString('Silver', $mine);
        $this->assertStringContainsString('reseller:limits', $mine);

        // A customer who is not a reseller gets nothing.
        BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 5555, 'first_name' => 'X']);
        $this->assertStringNotContainsString('جزئیات امتیاز', $this->tap($shop, 'reseller:mylevel', 5555));
        // And cannot lock a level.
        $this->tap($shop, "areslock:{$r->id}", 5555);
        $this->assertFalse($r->fresh()->level_locked);
    }

    public function test_a_panels_minimum_level_is_picked_from_the_shops_levels_or_cleared(): void
    {
        $shop = $this->shop();
        [, $gold] = $this->levels($shop);
        $panel = Panel::create(['tenant_id' => $shop->id, 'name' => 'P', 'type' => '3x-ui', 'base_url' => 'https://p.test', 'token' => 't', 'status' => 'active']);

        $this->assertStringContainsString("pmlvlset:{$panel->id}:{$gold->id}", $this->tap($shop, "pmlvl:{$panel->id}"));
        $this->tap($shop, "pmlvlset:{$panel->id}:{$gold->id}");
        $this->assertSame((int) $gold->id, (int) $panel->fresh()->meta[ResellerTrust::PANEL_KEY]);
        $this->tap($shop, "pmlvlset:{$panel->id}:0");
        $this->assertArrayNotHasKey(ResellerTrust::PANEL_KEY, (array) $panel->fresh()->meta);

        // Another shop's level is refused.
        $other = $this->shop();
        $foreign = ResellerLevel::create(['tenant_id' => $other->id, 'name' => 'F', 'price_per_gb' => 1]);
        $this->tap($shop, "pmlvlset:{$panel->id}:{$foreign->id}");
        $this->assertArrayNotHasKey(ResellerTrust::PANEL_KEY, (array) $panel->fresh()->meta);
    }

    // ── smart application (auto-approval) ───────────────────────────────

    private function customer(Tenant $shop, array $attrs = []): BotUser
    {
        return BotUser::create(array_merge(['tenant_id' => $shop->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust', 'created_at' => now()->subDays(60)], $attrs));
    }

    private function apply(Tenant $shop): ResellerApplication
    {
        $this->tap($shop, 'reseller:request', self::CUSTOMER);
        $this->tap($shop, 'rappopt:0:2', self::CUSTOMER);
        $this->tap($shop, 'rappopt:1:1', self::CUSTOMER);
        $this->tap($shop, 'rappopt:2:0', self::CUSTOMER);
        $this->tap($shop, 'rappopt:3:2', self::CUSTOMER);
        $this->say($shop, 't.me/mychannel', self::CUSTOMER);
        $this->tap($shop, 'rappskip:5', self::CUSTOMER);
        $this->applicantSaw = $this->tap($shop, 'rappsend', self::CUSTOMER);

        return ResellerApplication::latest('id')->firstOrFail();
    }

    private function paidOrder(Tenant $shop, BotUser $u, int $amount, string $status = 'active', array $extra = []): void
    {
        Order::create(array_merge(['tenant_id' => $shop->id, 'bot_user_id' => $u->id, 'type' => 'new', 'amount' => $amount, 'currency' => 'IRT', 'status' => $status], $extra));
    }

    public function test_auto_approval_is_off_by_default_and_the_application_waits(): void
    {
        $shop = $this->shop();
        $this->customer($shop);
        $app = $this->apply($shop);

        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);
        $this->assertStringContainsString("rappok:{$app->id}", $this->outboxText());
    }

    public function test_an_applicant_meeting_every_criterion_is_approved_through_the_normal_path_with_the_programme_defaults(): void
    {
        $shop = $this->shop(['discount_percent' => 25, 'auto_approve' => ['on' => true, 'min_age_days' => 30, 'min_orders' => 2, 'min_spend' => 300000, 'phone' => true]]);
        $c = $this->customer($shop, ['phone_verified_at' => now()]);
        $this->paidOrder($shop, $c, 200000);
        $this->paidOrder($shop, $c, 200000);

        $app = $this->apply($shop);

        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertNull($app->fresh()->decided_by, 'no admin decided');
        $r = $c->fresh()->reseller;
        $this->assertSame('active', $r->status);
        $this->assertSame(25.0, (float) $r->discount_percent, 'the programme defaults, via activate()');
        $out = $this->outboxText();
        $this->assertStringContainsString('درخواست نمایندگی شما تأیید شد', $this->applicantSaw.$out);
        $this->assertStringContainsString('تأیید خودکار', $out);
        $this->assertStringNotContainsString("rappok:{$app->id}", $out, 'no card to decide');
        $audit = AuditLog::where('action', 'reseller.approved')->firstOrFail();
        $this->assertTrue((bool) ($audit->changes['auto'] ?? false));
        $this->assertTrue(AuditLog::where('action', 'reseller.auto_approved')->exists());
    }

    public function test_an_applicant_who_fails_stays_pending_and_the_card_lists_what_failed(): void
    {
        $shop = $this->shop(['auto_approve' => ['on' => true, 'min_orders' => 3, 'phone' => true, 'no_refund_days' => 30]]);
        $c = $this->customer($shop);
        $this->paidOrder($shop, $c, 100000);
        $this->paidOrder($shop, $c, 100000, 'refunded', ['refunded_at' => now()->subDays(3)]);

        $app = $this->apply($shop);

        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);
        $this->assertSame('pending', $c->fresh()->reseller->status);
        $alert = $this->outboxText();
        $this->assertStringContainsString('تأیید خودکار انجام نشد', $alert);
        $this->assertStringContainsString('خرید (لازم: ۳)', $alert);
        $this->assertStringContainsString('شمارهٔ تلفن تأیید نشده', $alert);
        $this->assertStringContainsString('بازپرداخت', $alert);
        $this->assertStringContainsString("rappok:{$app->id}", $alert, 'the manual buttons are still there');

        $card = $this->tap($shop, "rapp:{$app->id}");
        $this->assertStringContainsString('تأیید خودکار انجام نشد', $card);
    }

    public function test_a_banned_applicant_is_never_auto_approved_and_the_criterion_can_be_dropped(): void
    {
        $shop = $this->shop(['auto_approve' => ['on' => true]]);
        $c = $this->customer($shop);
        $this->assertSame([], ResellerAutoApproval::failures($shop->fresh(), $c));
        $c->forceFill(['is_banned' => true])->save();
        $this->assertCount(1, ResellerAutoApproval::failures($shop->fresh(), $c->fresh()));
        ResellerAutoApproval::save($shop->fresh(), 'not_banned', false);
        $this->assertSame([], ResellerAutoApproval::failures($shop->fresh(), $c->fresh()));
    }

    public function test_the_criteria_screen_asks_one_criterion_at_a_time_with_no_condition_and_cancel(): void
    {
        $shop = $this->shop();
        $this->assertStringContainsString('خاموش', $this->tap($shop, 'rauto'));
        // With no criterion a new account cannot meet, «on» would approve everyone: refused.
        $this->tap($shop, 'rautotoggle');
        $this->assertFalse(ResellerAutoApproval::settings($shop->fresh())['on']);
        ResellerAutoApproval::save($shop->fresh(), 'min_age_days', 7);
        $this->tap($shop, 'rautotoggle');
        $this->assertTrue(ResellerAutoApproval::settings($shop->fresh())['on']);
        ResellerAutoApproval::save($shop->fresh(), 'min_age_days', 0);

        $prompt = $this->tap($shop, 'rautonum:min_orders');
        $this->assertStringContainsString('rautoclear:min_orders', $prompt, '«بدون شرط» beside cancel');
        $this->assertStringContainsString('❌', $this->say($shop, 'many'));
        $this->say($shop, '3');
        $this->assertSame(3, ResellerAutoApproval::settings($shop->fresh())['min_orders']);

        $this->tap($shop, 'rautonum:min_orders');
        $this->tap($shop, 'rautoclear:min_orders');
        $this->assertSame(0, ResellerAutoApproval::settings($shop->fresh())['min_orders']);

        $this->tap($shop, 'rautoflag:phone');
        $this->assertTrue(ResellerAutoApproval::settings($shop->fresh())['phone']);

        $this->tap($shop, 'rautonum:min_age_days');
        $this->assertStringContainsString('rauto', $this->tap($shop, 'cancel'));
        $this->assertSame(0, ResellerAutoApproval::settings($shop->fresh())['min_age_days']);
        // The settings survive an unrelated programme save.
        ResellerProgram::save($shop->fresh(), ['discount_percent' => 20]);
        $this->assertTrue(ResellerAutoApproval::settings($shop->fresh())['phone']);
    }

    public function test_rechecking_approves_waiting_applications_that_now_qualify(): void
    {
        $shop = $this->shop();
        $c = $this->customer($shop);
        $app = $this->apply($shop);
        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);

        ResellerAutoApproval::save($shop->fresh(), 'on', true);
        // On with no evidence criterion approves nobody, even if the data says «on».
        $this->tap($shop, 'rautorun');
        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);

        ResellerAutoApproval::save($shop->fresh(), 'min_age_days', 30);
        $this->tap($shop, 'rautorun');
        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertSame('active', $c->fresh()->reseller->status);
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /** @param  array<string,mixed>  $payload */
    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->send($tenant->fresh(), ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->send($tenant->fresh(), ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function outboxText(): string
    {
        $out = '';
        foreach ($this->outbox->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
