<?php

namespace Tests\Feature;

use App\Bot\Screens\DiscountScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RefundService;
use App\Support\OrderPromise;
use App\Support\PlanLabel;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Four defect shapes that an audit of this database found, each of them invisible from the code alone.
 *
 *  1. A column something READS and nothing WRITES. `discount_codes.expires_at` was the one that got
 *     noticed, because an expired code refusing every order while the card said «🟢 فعال» is a
 *     support ticket. The same shape was sitting on seven other columns.
 *  2. A single row GUESSED with `latest()` and no bound. 202 orders in this database carry more than
 *     one confirmed payment — up to 21, spanning 319 days — and the refund path read the newest
 *     one's rail to decide where a customer's money goes back to.
 *  3. A state the card cannot SAY. 80 of the 129 active services here have vanished from their
 *     panel; every one drew 🟢 فعال next to a future expiry date.
 *  4. A fixed message that ASSUMES. «سرویس شما فعال می‌شود» on a wallet top-up activates nothing.
 *
 * The tests are written against the observable behaviour rather than the internals, because the
 * defect in every case was that the behaviour and the data disagreed while the code read fine.
 */
class UnwrittenColumnsAndSilentStatesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function shop(): Tenant
    {
        $n = ++$this->n;

        return Tenant::create([
            'slug' => "audit{$n}", 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:A{$n}", 'branding' => ['admin_ids' => [900]],
        ]);
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 7000 + $this->n, 'first_name' => 'C',
        ]);
    }

    // ── 2. The payment that settled the order ───────────────────────────────────────────────

    /**
     * An imported order carries a year of renewals as confirmed payments on the ORIGINAL order.
     * `latest('id')` reads the newest of those; the one that settled the order is the first.
     */
    public function test_the_settling_payment_is_the_one_that_made_the_order_paid(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 160000, 'currency' => 'IRT',
        ]);

        $settled = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 160000, 'currency' => 'IRT',
            'confirmed_at' => now()->subDays(400),
        ]);
        // …and eleven months of renewals filed against the same order.
        $later = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'crypto',
            'status' => 'confirmed', 'amount' => 175000, 'currency' => 'IRT',
            'confirmed_at' => now()->subDays(20),
        ]);

        $this->assertSame($settled->id, $order->settlingPayment()?->id,
            'the sale, not the newest thing filed against it');
        $this->assertNotSame($later->id, $order->settlingPayment()?->id);

        // And the ambiguity is reported rather than swallowed, so a refund can be explained after.
        $this->assertSame(2, $order->settlementCandidates());
    }

    /** An ordinary order — one confirmed payment — reports no ambiguity at all. */
    public function test_an_ordinary_order_reports_no_settlement_ambiguity(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 50000, 'currency' => 'IRT',
        ]);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'wallet',
            'status' => 'confirmed', 'amount' => 50000, 'currency' => 'IRT', 'confirmed_at' => now(),
        ]);
        // A failed retry was never a candidate — it is the case the old docblock was reasoning about.
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'gateway',
            'status' => 'failed', 'amount' => 50000, 'currency' => 'IRT',
        ]);

        $this->assertSame(0, $order->settlementCandidates());
        $this->assertSame('wallet', $order->settlingPayment()?->rail);
    }

    /**
     * The refund follows the rail that PAID, and records which payment it read.
     *
     * The newest confirmed payment on this order is `rcredit`; the one that settled it is `card`. A
     * refund routed by the newest would push a retail customer's money into a reseller credit
     * balance — or, on a reseller's order, the reverse.
     */
    public function test_a_refund_records_which_payment_decided_where_the_money_went(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $settled = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 100000, 'currency' => 'IRT',
            'confirmed_at' => now()->subDays(300),
        ]);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'rcredit',
            'status' => 'confirmed', 'amount' => 100000, 'currency' => 'IRT', 'confirmed_at' => now(),
        ]);

        $result = app(RefundService::class)->refund($order, deleteService: false, actorTelegramId: 900);

        $this->assertNotNull($result);
        $this->assertFalse($result['to_credit'], 'a card sale refunds to the wallet, not to credit');
        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);

        $audit = AuditLog::where('action', 'order.refunded')->latest('id')->first();
        $this->assertSame($settled->id, (int) ($audit->changes['paid_via_payment'] ?? 0));
        $this->assertSame(2, (int) ($audit->changes['settlement_candidates'] ?? 0));
    }

    // ── 3. States the card could not say ────────────────────────────────────────────────────

    public function test_a_service_the_panel_has_lost_is_not_drawn_as_active(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1, 'currency' => 'IRT',
        ]);

        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(30),
        ]);

        $this->assertSame('🟢', Ui::accountDot($account), 'an ordinary active service is unchanged');

        // Three consecutive sweeps could not find it — the threshold Account::hasVanished() names.
        $account->forceFill(['missing_strikes' => Account::VANISHED_STRIKES, 'missing_since' => now()])->save();

        $this->assertTrue($account->hasVanished());
        $this->assertSame('👻', Ui::accountDot($account));
        $this->assertStringNotContainsString('فعال', Ui::accountStatus($account),
            'the status column still says active; the SERVICE is not');
    }

    public function test_a_discount_code_with_no_uses_left_does_not_report_itself_as_active(): void
    {
        $tenant = $this->shop();

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'FULL', 'type' => 'percent', 'value' => 20,
            'max_uses' => 10, 'used_count' => 10, 'is_active' => true,
        ]);

        $state = new ReflectionMethod(DiscountScreen::class, 'state');
        [$dot, $label] = $state->invoke(app(DiscountScreen::class), $code);

        $this->assertNotSame('🟢', $dot);
        $this->assertStringNotContainsString('فعال', $label);
        $this->assertStringContainsString('ظرفیت', $label, 'and it says WHY, which is the point');
    }

    public function test_a_scheduled_discount_code_reads_as_scheduled_not_active(): void
    {
        $tenant = $this->shop();

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'SOON', 'type' => 'percent', 'value' => 20,
            'starts_at' => now()->addDays(3), 'is_active' => true,
        ]);

        $state = new ReflectionMethod(DiscountScreen::class, 'state');
        [$dot, $label] = $state->invoke(app(DiscountScreen::class), $code);

        $this->assertSame('🟡', $dot);
        $this->assertStringContainsString('شروع', $label);
    }

    /** Expiry still wins over exhaustion — a code can be both, and the end date is the harder stop. */
    public function test_an_expired_code_reads_as_expired_even_when_it_is_also_exhausted(): void
    {
        $tenant = $this->shop();

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'BOTH', 'type' => 'percent', 'value' => 20,
            'max_uses' => 5, 'used_count' => 5, 'expires_at' => now()->subDay(), 'is_active' => true,
        ]);

        $state = new ReflectionMethod(DiscountScreen::class, 'state');
        [$dot] = $state->invoke(app(DiscountScreen::class), $code);

        $this->assertSame('⚪️', $dot);
    }

    // ── 4. Messages that assumed ────────────────────────────────────────────────────────────

    public function test_a_wallet_top_up_is_never_told_a_service_is_being_activated(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $topUp = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);

        foreach ([OrderPromise::afterPayment($topUp), OrderPromise::afterApproval($topUp)] as $said) {
            $this->assertStringContainsString('کیف پول', $said);
            $this->assertStringNotContainsString('لینک اشتراک', $said);
            $this->assertStringNotContainsString('سرویس شما فعال', $said);
        }
    }

    public function test_a_hybrid_top_up_says_the_purchase_is_still_coming(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        // The customer was short on an invoice; the shop charged the gap so it could pay it. Saying
        // only «کیف پول شارژ شد» leaves them waiting for a purchase they think failed.
        $hybrid = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => 1],
        ]);

        $this->assertStringContainsString('سرویس', OrderPromise::afterPayment($hybrid));
        $this->assertStringContainsString('کیف پول', OrderPromise::afterPayment($hybrid));
    }

    /**
     * Every order shape ProvisionAccountJob's own header match knows about gets a sentence of its
     * own, so the `default` arm's promise of a service and a link is never made about something else.
     */
    public function test_each_order_shape_gets_its_own_promise(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $make = fn (array $meta, string $type = 'new') => new Order([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => $type,
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT', 'meta' => $meta,
        ]);

        $cases = [
            'migrate' => [$make([], 'migrate'), 'لوکیشن'],
            'add_gb' => [$make(['add_gb' => 20], 'topup'), 'حجم'],
            'add_days' => [$make(['add_days' => 10], 'topup'), 'مدت'],
            'add_users' => [$make(['add_users' => 2], 'topup'), 'اتصال هم‌زمان'],
            'renew' => [$make([], 'renew'), 'تمدید'],
        ];

        foreach ($cases as $name => [$order, $expected]) {
            foreach ([OrderPromise::afterPayment($order), OrderPromise::afterApproval($order)] as $said) {
                $this->assertStringContainsString($expected, $said, "«{$name}» must not fall through to the default");
                $this->assertStringNotContainsString('لینک اشتراک', $said, "«{$name}» promises no subscription link");
            }
        }

        // …and a plain purchase still gets the sentence the default was written for.
        $this->assertStringContainsString('لینک اشتراک', OrderPromise::afterPayment($make([])));
    }

    // ── 5. Two buttons that looked the same ─────────────────────────────────────────────────

    /**
     * An inbound is usually named for its port, so one server offers «8880» twice — once over vless,
     * once over vmess. Both pickers printed flag + name and nothing else.
     */
    public function test_two_locations_sharing_a_name_are_told_apart_by_protocol(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);

        $vless = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => '8880',
            'protocol' => 'vless', 'port' => 8880, 'sale_enabled' => true,
        ]);
        $vmess = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => '8880',
            'protocol' => 'vmess', 'port' => 8880, 'sale_enabled' => true,
        ]);

        $labels = Ui::locationLabels([$vless, $vmess]);

        $this->assertNotSame($labels[$vless->id], $labels[$vmess->id]);
        $this->assertStringContainsString('vless', $labels[$vless->id]);
        $this->assertStringContainsString('vmess', $labels[$vmess->id]);
    }

    /** A shop whose locations really are distinct sees no decoration added to them. */
    public function test_distinct_location_names_are_left_alone(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p2.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);

        $de = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'آلمان',
            'flag' => '🇩🇪', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $fi = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'فنلاند',
            'flag' => '🇫🇮', 'protocol' => 'vmess', 'sale_enabled' => true,
        ]);

        $labels = Ui::locationLabels([$de, $fi]);

        $this->assertSame('🇩🇪 آلمان', $labels[$de->id]);
        $this->assertSame('🇫🇮 فنلاند', $labels[$fi->id]);
    }

    /**
     * Three plans named «۱۰۰ گیگ» at 190,000 / 570,000 / 1,140,000 — the live catalogue of this
     * shop. A picker printing the name alone offers three identical buttons and a sixfold price
     * difference behind them.
     */
    public function test_plans_sharing_a_name_are_told_apart_on_an_admin_row(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'sort_order' => 0]);

        $rows = [];
        foreach ([[30, 190000], [90, 570000], [180, 1140000]] as [$days, $price]) {
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۱۰۰ گیگ',
                'duration_days' => $days, 'data_limit_gb' => 100, 'price_retail' => $price,
                'visibility' => 'public', 'is_active' => true,
            ]);
            $rows[] = PlanLabel::adminRow($plan->load('locations.panel'));
        }

        $this->assertCount(3, array_unique($rows), 'three plans, three distinguishable rows');
        foreach (['190,000', '570,000', '1,140,000'] as $price) {
            $this->assertTrue(
                (bool) array_filter($rows, fn (string $r) => str_contains($r, $price)),
                "the row has to carry the price, or the seller is choosing blind ({$price})",
            );
        }
    }

    // ── 1. Columns that now have a writer ───────────────────────────────────────────────────

    /** `payments.provider` was NULL on all 17,390 rows here, and shown on two admin tables. */
    public function test_a_gateway_payment_records_which_driver_it_was_sent_to(): void
    {
        $tenant = $this->shop();
        $tenant->forceFill(['payment_config' => ['gateway' => ['driver' => 'zibal', 'merchant_id' => 'm']]])->save();
        $user = $this->buyer($tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'gateway',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT',
        ]);

        $this->assertSame('zibal', $payment->fresh()->provider);
    }

    /** An internal rail has no provider, and inventing one would be noise on every wallet purchase. */
    public function test_an_internal_rail_records_no_provider(): void
    {
        $tenant = $this->shop();
        $user = $this->buyer($tenant);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'wallet',
            'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT',
        ]);

        $this->assertNull($payment->fresh()->provider);
    }
}
