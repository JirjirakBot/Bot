<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\JourneyEvent;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\Journey;
use App\Support\PurchaseJourneyReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The purchase-journey report: the definitions it states are the ones it computes. Each test pins a
 * distinction a wrong report would blur — first vs repeat purchase, wallet funding vs sales, raw
 * steps vs unique customers, first-touch acquisition vs the last-touch sale label — and that no
 * figure reads another shop.
 */
class PurchaseJourneyReportTest extends TestCase
{
    use RefreshDatabase;

    private int $people = 0;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 15:00:00', config('app.timezone')));
    }

    private function shop(): Tenant
    {
        $i = ++$this->shops;

        return Tenant::create([
            'slug' => "pj{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PJ{$i}", 'bot_username' => "pjbot{$i}",
            'branding' => ['name' => "Shop {$i}", 'admin_ids' => [900]],
        ]);
    }

    private function customer(Tenant $t, array $over = []): BotUser
    {
        return BotUser::create(array_merge(['tenant_id' => $t->id, 'telegram_id' => 8000 + (++$this->people), 'first_name' => 'C'], $over));
    }

    /** A sale settled by one payment confirmed at $confirmedAt. */
    private function sale(Tenant $t, BotUser $u, int $amount, Carbon $confirmedAt, array $over = [], string $rail = 'card', array $payload = []): Order
    {
        $order = Order::create(array_merge([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'active',
            'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
            'created_at' => $confirmedAt->copy()->subMinutes(30),
        ], $over));
        Payment::create([
            'tenant_id' => $t->id, 'order_id' => $order->id, 'rail' => $rail, 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => $confirmedAt, 'payload' => $payload,
            'receipt_path' => $rail === 'card' ? 'file' : null,
        ]);

        return $order;
    }

    private function report(Tenant $t, int $days = 7): array
    {
        return (new PurchaseJourneyReport($t, $days))->build();
    }

    public function test_a_first_paid_purchase_is_the_customers_earliest_sale_ever(): void
    {
        $shop = $this->shop();
        $fresh = $this->customer($shop);
        $this->sale($shop, $fresh, 100000, now()->subDay());
        $this->sale($shop, $fresh, 50000, now()->subHours(2), ['type' => 'renew']);   // repeat, same window

        $returning = $this->customer($shop);
        $this->sale($shop, $returning, 80000, now()->subDays(40));                  // bought before
        $this->sale($shop, $returning, 80000, now()->subDay());

        // Refunded earlier: still a customer who bought. Not first-time now.
        $refunded = $this->customer($shop);
        $this->sale($shop, $refunded, 90000, now()->subDays(20), ['status' => 'refunded', 'refunded_at' => now()->subDays(19)]);
        $this->sale($shop, $refunded, 90000, now()->subDay());

        // A trial and a wallet top-up are never a first purchase.
        $trialOnly = $this->customer($shop);
        Order::create(['tenant_id' => $shop->id, 'bot_user_id' => $trialOnly->id, 'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true]]);
        $this->sale($shop, $trialOnly, 100000, now()->subDay(), ['type' => 'topup', 'meta' => ['wallet_topup' => true]]);

        $c = $this->report($shop)['customers'];

        $this->assertSame(1, $c['first_time_payers']);
        $this->assertSame(1, $c['first_purchases']);
        $this->assertSame(3, $c['repeat_purchases']);
        $this->assertSame(['new' => 3, 'renew' => 1, 'addon' => 0, 'other' => 0], $c['sales_by_type']);
        $this->assertSame(1, $c['trials']);
    }

    public function test_a_sale_paid_from_the_wallet_is_counted_once_and_the_top_up_is_funding_not_revenue(): void
    {
        $shop = $this->shop();
        $u = $this->customer($shop);
        // Split payment: a card top-up for the shortfall, then the order settled from the wallet.
        $order = $this->sale($shop, $u, 300000, now()->subHour(), rail: 'wallet');
        $this->sale($shop, $u, 120000, now()->subHours(2), ['type' => 'topup', 'meta' => ['wallet_topup' => true, 'then_pay_order' => $order->id]]);
        // A plain wallet load.
        $this->sale($shop, $u, 50000, now()->subHours(3), ['type' => 'topup', 'meta' => ['wallet_topup' => true]]);

        $m = $this->report($shop)['money'];

        $this->assertSame(300000, $m['gross_sales']);
        $this->assertSame(170000, $m['wallet_funding']);
        $this->assertSame(120000, $m['wallet_funding_for_split_payments']);
        $this->assertSame(300000, $m['net_sales']);
    }

    public function test_a_sale_belongs_to_the_day_it_was_paid_not_the_day_its_invoice_was_drawn(): void
    {
        $shop = $this->shop();
        $u = $this->customer($shop);
        // Invoice drawn 10 days ago, paid yesterday: in a 7-day window.
        $this->sale($shop, $u, 100000, now()->subDay(), ['created_at' => now()->subDays(10)]);
        // Invoice drawn yesterday, paid 8 days ago is impossible; paid 9 days ago: outside.
        $this->sale($shop, $this->customer($shop), 70000, now()->subDays(9));

        $this->assertSame(100000, $this->report($shop)['money']['gross_sales']);
    }

    public function test_repeated_steps_are_one_customer_and_the_funnel_is_one_nested_cohort(): void
    {
        $shop = $this->shop();
        $a = $this->customer($shop);
        $b = $this->customer($shop);
        $outsider = $this->customer($shop);   // reached an invoice through a link, never opened the flow
        // Tracking has been running for longer than the window, so the cohort is complete.
        JourneyEvent::create(['tenant_id' => $shop->id, 'bot_user_id' => $outsider->id, 'stage' => Journey::BUY_ENTRY, 'day' => now()->subDays(20)->toDateString()]);

        foreach (range(1, 5) as $_) {
            Journey::mark($shop, $a, Journey::BUY_ENTRY);
        }
        Journey::mark($shop, $b, Journey::BUY_ENTRY);
        Journey::mark($shop, $a, Journey::PLANS, 3);
        Journey::mark($shop, $b, Journey::PLANS, 3);

        $this->assertSame(1, JourneyEvent::where('bot_user_id', $a->id)->where('stage', Journey::BUY_ENTRY)->count());

        // a: invoice → receipt filed → paid → delivered. b: invoice, never paid.
        $this->sale($shop, $a, 100000, now()->subHour(), ['created_at' => now()->subHours(2)]);
        Order::create(['tenant_id' => $shop->id, 'bot_user_id' => $b->id, 'type' => 'new', 'status' => 'pending', 'amount' => 90000, 'currency' => 'IRT']);
        $this->sale($shop, $outsider, 100000, now()->subHour());

        $f = $this->report($shop)['funnel'];

        $this->assertSame([
            'entered_purchase_flow' => 2, 'viewed_plans' => 2, 'created_invoice' => 2, 'submitted_payment' => 1,
            'payment_confirmed' => 1, 'fulfilled' => 1,
        ], $f['steps']);
        $this->assertSame(50.0, $f['step_rate_percent']['submitted_payment']);
        $this->assertNull($f['step_rate_percent']['entered_purchase_flow']);
        $this->assertTrue($f['complete']);
    }

    public function test_a_window_older_than_the_tracking_says_the_funnel_is_incomplete(): void
    {
        $shop = $this->shop();
        Journey::mark($shop, $this->customer($shop), Journey::BUY_ENTRY);

        $f = $this->report($shop, 30)['funnel'];

        $this->assertFalse($f['complete']);
        $this->assertNotNull($f['note']);
    }

    public function test_review_time_is_measured_only_from_a_recorded_filing_time(): void
    {
        $shop = $this->shop();
        $u = $this->customer($shop);
        $this->sale($shop, $u, 100000, now()->subMinutes(10), payload: ['receipt_at' => now()->subMinutes(40)->toIso8601String(), 'approved_via' => 'manual']);
        $this->sale($shop, $u, 100000, now()->subMinutes(5), payload: ['receipt_at' => now()->subMinutes(7)->toIso8601String(), 'approved_via' => 'auto']);
        // Filed before filing times were recorded: invoice 3 hours old, not a 3-hour review.
        $this->sale($shop, $u, 100000, now()->subMinute(), ['created_at' => now()->subHours(3)], payload: ['approved_via' => 'manual']);

        $r = $this->report($shop)['latency']['review'];

        $this->assertSame(['n' => 1, 'median_seconds' => 1800, 'p90_seconds' => 1800], $r['manual']);
        $this->assertSame(['n' => 1, 'median_seconds' => 120, 'p90_seconds' => 120], $r['auto']);
        $this->assertSame(1, $r['untimed']);
    }

        public function test_acquisition_keeps_the_referral_and_the_last_touch_source_apart(): void
    {
        $shop = $this->shop();
        $referrer = $this->customer($shop);
        $u = $this->customer($shop, ['referrer_id' => $referrer->id]);
        // The order was last-touch credited to a broadcast.
        $this->sale($shop, $u, 100000, now()->subHour(), ['source' => 'broadcast']);
        WalletTransaction::create(['tenant_id' => $shop->id, 'bot_user_id' => $referrer->id, 'amount' => 20000, 'type' => 'commission', 'balance_after' => 20000, 'description' => 'Referral X1']);

        $r = $this->report($shop);

        $this->assertSame(1, $r['new_payers_by_acquisition']['referred']);
        $this->assertSame(['broadcast' => 1], $r['new_payers_by_acquisition']['by_sale_source']);
        $this->assertSame(1, $r['referral']['qualifying_first_purchases']);
        $this->assertSame(20000, $r['referral']['wallet_rewards_amount']);
    }

    public function test_the_connection_signal_is_the_panels(): void
    {
        $shop = $this->shop();
        $panel = Panel::create(['tenant_id' => $shop->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        foreach ([now()->subHour(), null] as $i => $connected) {
            $u = $this->customer($shop);
            $o = $this->sale($shop, $u, 100000, now()->subHours(3));
            Account::create(['tenant_id' => $shop->id, 'bot_user_id' => $u->id, 'order_id' => $o->id, 'panel_id' => $panel->id,
                'external_id' => 'e'.$i, 'sub_token' => 'tok'.$i.'xxxxxxxxxxxxxxxx', 'status' => 'active', 'last_connect_at' => $connected]);
        }

        $u = $this->report($shop)['use_after_delivery'];

        $this->assertSame(2, $u['paid_panel_services_delivered']);
        $this->assertSame(1, $u['panel_saw_connection']);
    }

    public function test_no_figure_reads_another_shop(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $this->sale($theirs, $this->customer($theirs), 999000, now()->subHour());
        Journey::mark($theirs, $this->customer($theirs), Journey::BUY_ENTRY);

        $r = $this->report($mine);

        $this->assertSame(0, $r['money']['gross_sales']);
        $this->assertSame(0, $r['customers']['first_time_payers']);
        $this->assertSame(0, $r['funnel']['steps']['entered_purchase_flow']);
    }
}
