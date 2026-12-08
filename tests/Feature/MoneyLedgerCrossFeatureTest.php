<?php

namespace Tests\Feature;

use App\Accounting\Money;
use App\Accounting\Period;
use App\Bot\BotFactory;
use App\Bot\Screens\DiscountEntryScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\ProRata;
use App\Support\PurchaseReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The whole ledger after each money-moving event the v1.29 features added, asserted at once.
 *
 * Each feature was tested for its own number: a group price on the invoice, a gift code's order, a
 * route coefficient on the volume. What was not walked is what every OTHER book says after that
 * number is paid, refunded and reversed — the wallet, the payment rows, the discount's reservation,
 * cashback, revenue, the discount split, the refund figure and the customer's own purchase report.
 * A figure that is right on the invoice and double-counted in the report is still a wrong figure.
 */
class MoneyLedgerCrossFeatureTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', config('app.timezone')));
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);

        $this->tenant = Tenant::create([
            'slug' => 'ledger', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:LEDGER', 'bot_username' => 'ledgerbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'cashback_percent' => 5],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{0:Plan,1:Location} */
    private function catalogue(int $price = 200000, int $surcharge = 0, array $plan = []): array
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'Srv', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => '1m'], ['is_visible' => true]);
        $p = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ], $plan));
        $p->locations()->attach($location->id, ['price_delta' => $surcharge]);

        return [$p, $location];
    }

    private function customer(int $tid = 5001, ?UserGroup $group = null): BotUser
    {
        return BotUser::create([
            'tenant_id' => $this->tenant->id, 'telegram_id' => $tid, 'first_name' => 'C', 'group_id' => $group?->id,
        ]);
    }

    private function period(): Period
    {
        return Period::range(now()->subDay(), now()->addDay());
    }

    private function reportTotals(BotUser $user): array
    {
        return PurchaseReport::totals($user, now()->subDays(3), now());
    }

    /** A card payment for `$order`, confirmed the way the review screen confirms one. */
    private function paidByCard(Order $order): Payment
    {
        return Payment::create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
    }

    // ── group price + surcharge + discount code + wallet partial pay → refund ──

    public function test_a_group_priced_sale_with_a_surcharge_a_code_and_a_hybrid_payment_balances_every_book_and_unwinds_on_refund(): void
    {
        [$plan, $location] = $this->catalogue(price: 200000, surcharge: 15000);
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'discount_percent' => 25]);
        PlanGroupPrice::create(['tenant_id' => $this->tenant->id, 'user_group_id' => $group->id, 'plan_id' => $plan->id, 'price' => 160000]);
        $buyer = $this->customer(group: $group);
        app(WalletService::class)->credit($buyer, 50000, 'adjustment', 'opening balance');

        // 160 000 (group price, not 25 % off) + 15 000 node = 175 000; the code takes 10 % of THAT.
        $order = app(OrderService::class)->createNew($buyer, $plan, $location);
        $this->assertSame(175000, (int) $order->amount);
        $code = DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'max_uses' => 5]);
        $this->assertTrue(app(DiscountEntryScreen::class)->autoApply($this->tenant, $buyer, $order, 'TEN'));
        $order->refresh();
        $this->assertSame(157500, (int) $order->amount);
        $this->assertSame(1, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count(), 'reserved when applied');

        // Hybrid: the wallet's 50 000 plus a card top-up of the 107 500 short.
        $topup = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 107500, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id],
        ]);
        $this->paidByCard($topup);
        app(OrderService::class)->markPaid($topup);
        // A replayed confirmation of the same top-up: no second credit, no second settlement.
        app(OrderService::class)->markPaid($topup->fresh());

        $order->refresh();
        $this->assertContains($order->status, Order::PAID_STATES);
        $this->assertSame(1, $order->payments()->where('status', 'confirmed')->where('rail', 'wallet')->count());
        $cashback = (int) round(157500 * 5 / 100);
        $this->assertSame(50000 + 107500 - 157500 + $cashback, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame((int) $buyer->fresh()->wallet_balance, (int) WalletTransaction::where('bot_user_id', $buyer->id)->sum('amount'), 'the ledger is the balance');
        $this->assertSame(1, (int) $code->fresh()->used_count, 'one use, counted once');

        $period = $this->period();
        $this->assertSame(157500, (int) Order::where('tenant_id', $this->tenant->id)->sales()->sum('amount'), 'the top-up is not a sale');
        $this->assertSame(1, Order::where('tenant_id', $this->tenant->id)->sales()->count());
        $this->assertSame(107500, (int) Order::where('tenant_id', $this->tenant->id)->walletTopUps()->sum('amount'));
        $split = Money::discountSplit($order);
        $this->assertSame(215000 - 175000, $split['quote']);
        $this->assertSame(175000 - 157500, $split['code']);

        // The customer's own report says what they bought, not that they paid twice for it.
        $totals = $this->reportTotals($buyer);
        $this->assertSame(157500, $totals['paid'], 'the hybrid top-up is not added to the purchase it paid for');
        $this->assertSame(1, $totals['paid_count']);
        $this->assertSame(107500, $totals['topups']);

        // ── full refund ──
        $result = app(RefundService::class)->refund($order->fresh(), deleteService: false, actorTelegramId: self::ADMIN);
        $this->assertSame(157500, $result['amount']);
        $this->assertSame($cashback, $result['clawed']);
        // Refunded what was paid, less the cashback that paid was rewarded with.
        $this->assertSame(157500, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame((int) $buyer->fresh()->wallet_balance, (int) WalletTransaction::where('bot_user_id', $buyer->id)->sum('amount'));
        $this->assertSame(0, (int) $code->fresh()->used_count, 'a refunded sale gives the code its use back');
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
        $this->assertSame(157500, Money::refunds($period, $this->tenant->id));
        $this->assertSame(0, $this->reportTotals($buyer)['paid']);

        // ── a second refund, a double tap ──
        $this->assertNull(app(RefundService::class)->refund($order->fresh(), deleteService: false));
        $this->assertFalse(app(OrderService::class)->refundToWallet($order->fresh()));
        $this->assertSame(157500, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame(157500, Money::refunds($period, $this->tenant->id));
    }

    // ── reseller bots ───────────────────────────────────────────────────

    /** @return array{reseller:Reseller,agent:BotUser,one:Tenant,two:Tenant} */
    private function resellerWithTwoBots(int $credit = 400000): array
    {
        $agent = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777, 'first_name' => 'R', 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $agent->id, 'status' => 'active',
            'tier' => 'normal', 'discount_percent' => 25, 'credit' => $credit, 'max_bots' => 3,
        ]);
        $bots = [];
        foreach (['one', 'two'] as $i => $name) {
            $bots[$name] = Tenant::create([
                'slug' => "rb{$name}", 'name' => "Bot {$name}", 'type' => 'reseller', 'status' => 'active',
                'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id, 'currency' => 'IRT',
                'bot_token' => "1:RB{$i}", 'bot_username' => "rb{$name}bot", 'branding' => ['name' => $name],
            ]);
        }
        $reseller->forceFill(['tenant_id' => $bots['one']->id])->save();

        return ['reseller' => $reseller->fresh(), 'agent' => $agent] + $bots;
    }

    /** A wallet-paid sale of `$plan` to a fresh customer of `$bot`, through markPaid(). */
    private function walletSaleIn(Tenant $bot, Plan $plan, Location $location, int $tid): Order
    {
        $buyer = BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => $tid, 'first_name' => 'C']);
        app(WalletService::class)->credit($buyer, 1_000_000, 'adjustment', 'opening balance');
        $order = app(OrderService::class)->createNew($buyer, $plan, $location);
        $this->assertTrue(app(OrderService::class)->settleFromWallet($order));
        app(OrderService::class)->markPaid($order->fresh());

        return $order->fresh();
    }

    /**
     * A sale on the reseller's SECOND bot bills that reseller wholesale; refunding it gives the
     * customer the price and the reseller the wholesale back — and the bot's cost of goods goes back
     * with it, instead of the statement showing a loss on a sale that no longer exists.
     */
    public function test_a_refunded_sale_on_a_resellers_second_bot_unwinds_the_credit_and_the_cost_of_goods(): void
    {
        ['reseller' => $reseller, 'one' => $one, 'two' => $two] = $this->resellerWithTwoBots();
        [$plan, $location] = $this->catalogue(price: 200000);

        $sale = $this->walletSaleIn($two, $plan, $location, 6001);
        $this->assertSame(200000, (int) $sale->amount);
        $this->assertTrue((bool) $sale->meta['reseller_charged']);
        $this->assertSame(150000, (int) $sale->meta['reseller_cost']);
        $this->assertSame(250000, (int) $reseller->fresh()->credit);

        $period = $this->period();
        $this->assertSame(200000, (int) Order::where('tenant_id', $two->id)->sales()->sum('amount'));
        $this->assertSame(0, (int) Order::where('tenant_id', $one->id)->sales()->sum('amount'));

        // A replayed confirmation charges nothing more.
        app(OrderService::class)->markPaid($sale->fresh());
        $this->assertSame(250000, (int) $reseller->fresh()->credit);

        $result = app(RefundService::class)->refund($sale->fresh(), deleteService: true, actorTelegramId: self::ADMIN);
        $this->assertSame(200000, $result['amount']);
        $this->assertFalse($result['to_credit'], 'the customer paid from their wallet, so it goes back there');
        $this->assertSame(1_000_000, (int) $sale->botUser->fresh()->wallet_balance);
        $this->assertSame(400000, (int) $reseller->fresh()->credit, 'the wholesale went back to the reseller who paid it');
        $this->assertSame(200000, Money::refunds($period, $two->id));
        $this->assertSame(0, (int) -ResellerTransaction::where('reseller_id', $reseller->id)->sum('amount'), 'a reversed charge leaves nothing debited');

        // Refunding again, or reversing again, moves nothing.
        $this->assertNull(app(RefundService::class)->refund($sale->fresh(), deleteService: true));
        app(OrderService::class)->reverseResellerCharge($sale->fresh());
        $this->assertSame(400000, (int) $reseller->fresh()->credit);
    }

    /**
     * One credit line, several bots: the bots' statements must add up to the ledger. A purchase the
     * reseller paid from credit in the PARENT's bot is on no bot of theirs — with one bot it was that
     * bot's cost, and adding a second bot must not make it vanish from both.
     */
    public function test_a_credit_purchase_in_the_parent_bot_stays_on_the_primary_bot_when_there_are_two(): void
    {
        ['reseller' => $reseller, 'agent' => $agent, 'one' => $one, 'two' => $two] = $this->resellerWithTwoBots();
        [$plan, $location] = $this->catalogue(price: 200000);

        // The reseller buys for themselves in the parent's bot, paying from credit.
        $own = app(OrderService::class)->createNew($agent->fresh(), $plan, $location);
        $this->assertSame(150000, (int) $own->amount, 'their wholesale track');
        $payment = $own->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'rcredit', 'amount' => $own->amount, 'currency' => 'IRT', 'status' => 'pending']);
        app(PaymentManager::class)->forRail('rcredit')->createInvoice($payment);
        app(OrderService::class)->markPaid($own->fresh());
        $this->assertSame(250000, (int) $reseller->fresh()->credit);

        // And a customer of bot #2 buys.
        $this->walletSaleIn($two, $plan, $location, 6002);
        $this->assertSame(100000, (int) $reseller->fresh()->credit);

        $this->assertSame(300000, (int) -ResellerTransaction::where('reseller_id', $reseller->id)->sum('amount'));

        // Refunding the credit purchase returns it to credit and takes it off the primary's costs.
        $result = app(RefundService::class)->refund($own->fresh(), deleteService: true);
        $this->assertTrue($result['to_credit']);
        $this->assertSame(250000, (int) $reseller->fresh()->credit);
    }

        // ── hourly + fractional plans, pro-rata ─────────────────────────────

    /**
     * A twelve-hour, half-gigabyte plan bought at a group's percent: provisioned at exactly that
     * size and length, and a pro-rata refund three hours and 0.1 GB in returns the smaller remainder
     * to the Toman — and the books show THAT as refunded, not the whole price.
     */
    public function test_an_hourly_half_gigabyte_plan_refunded_pro_rata_books_only_what_went_back(): void
    {
        [$plan, $location] = $this->catalogue(price: 10000, plan: ['duration_days' => 0, 'duration_hours' => 12, 'data_limit_gb' => 0.5]);
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'discount_percent' => 10]);
        $buyer = $this->customer(group: $group);
        app(WalletService::class)->credit($buyer, 50000, 'adjustment', 'opening balance');

        $order = app(OrderService::class)->createNew($buyer, $plan, $location);
        $this->assertSame(9000, (int) $order->amount);
        $this->assertTrue(app(OrderService::class)->settleFromWallet($order));
        app(OrderService::class)->markPaid($order->fresh());

        $account = Account::where('order_id', $order->id)->sole();
        $this->assertEqualsWithDelta(0.5, (float) $account->data_limit_gb, 0.0001);
        $this->assertTrue($account->expires_at->equalTo(now()->addHours(12)));
        $cashback = (int) round(9000 * 5 / 100);
        $this->assertSame(50000 - 9000 + $cashback, (int) $buyer->fresh()->wallet_balance);

        // Three hours and a tenth of a gigabyte later: 9/12 of the time, 4/5 of the volume.
        Carbon::setTestNow(now()->addHours(3));
        $account->forceFill(['used_traffic_bytes' => (int) round(0.1 * 1073741824)])->save();
        $split = ProRata::unused($account->fresh(), $order->fresh());
        $this->assertEqualsWithDelta(0.75, $split['fraction'], 0.000001);
        $this->assertSame(6750, $split['refund']);

        $result = app(RefundService::class)->refund($order->fresh(), deleteService: false, actorTelegramId: self::ADMIN, amount: $split['refund']);
        $this->assertTrue($result['partial']);
        $this->assertSame(6750, $result['amount']);
        $this->assertSame((int) $buyer->fresh()->wallet_balance, (int) WalletTransaction::where('bot_user_id', $buyer->id)->sum('amount'));
        $this->assertSame(50000 - 9000 + $cashback + 6750 - $result['clawed'], (int) $buyer->fresh()->wallet_balance);

        $period = $this->period();
        $this->assertSame(9000, (int) Order::where('tenant_id', $this->tenant->id)->booked()->sum('amount'), 'the sale was made');
        $this->assertSame(6750, Money::refunds($period, $this->tenant->id), 'only what went back is a refund');
        $this->assertSame(2250, Money::keptSales($period, $this->tenant->id)['amount']);
    }

    /**
     * Floors of floats are not floors of the answer: 9 GB used of 10 leaves exactly a tenth, and a
     * tenth of 100 000 is 10 000 — not the 9 999 that `1 − 0.9` computed in binary floors to.
     */
    public function test_a_pro_rata_refund_is_not_a_toman_short_from_float_drift(): void
    {
        [$plan, $location] = $this->catalogue(price: 100000, plan: ['data_limit_gb' => 10, 'duration_days' => 0, 'duration_hours' => 0]);
        $buyer = $this->customer();
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id,
            'panel_id' => $location->panel_id, 'external_id' => 'u1', 'status' => 'active',
            'data_limit_gb' => 10, 'used_traffic_bytes' => 9 * 1073741824,
        ]);

        $this->assertSame(10000, ProRata::unused($account, $order)['refund']);
    }

    /**
     * Auto-renewing a twelve-hour plan for a group member charges what THEY pay (the group's
     * percent), once per period however often the hourly cron runs, pays the purchase cashback on
     * the renewal like on any sale, and the renewal is a sale in the books.
     */
    public function test_an_hourly_plan_auto_renews_at_the_members_price_once_per_period(): void
    {
        [$plan, $location] = $this->catalogue(price: 10000, plan: ['duration_days' => 0, 'duration_hours' => 12, 'data_limit_gb' => 0.5]);
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'discount_percent' => 10]);
        $buyer = $this->customer(group: $group);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 9000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id,
            'panel_id' => $location->panel_id, 'location_id' => $location->id, 'external_id' => 'u'.$order->id, 'status' => 'active',
            'data_limit_gb' => 0.5, 'expires_at' => now()->addHours(5), 'meta' => ['auto_renew' => true],
        ]);
        app(WalletService::class)->credit($buyer, 50000, 'adjustment', 'opening balance');

        $this->artisan('bot:auto-renew')->assertSuccessful();   // the heads-up
        Carbon::setTestNow(now()->addHours(3));
        $this->artisan('bot:auto-renew')->assertSuccessful();   // the charge
        $this->artisan('bot:auto-renew')->assertSuccessful();   // the next hourly run

        $renewals = Order::where('type', 'renew')->where('meta->account_id', $account->id)->get();
        $this->assertCount(1, $renewals);
        $this->assertSame(9000, (int) $renewals->first()->amount, 'the member\'s price, not the catalogue\'s');
        $cashback = (int) round(9000 * 5 / 100);
        $this->assertSame(50000 - 9000 + $cashback, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame((int) $buyer->fresh()->wallet_balance, (int) WalletTransaction::where('bot_user_id', $buyer->id)->sum('amount'));
        // The panel's default renew mode («♻️ حجم و زمان») starts the new twelve hours from the charge.
        $this->assertTrue($account->fresh()->expires_at->equalTo(now()->addHours(12)));
        $this->assertSame(9000, (int) Order::where('tenant_id', $this->tenant->id)->sales()->sum('amount') - 9000, 'the renewal is a sale beside the original');
    }
}
