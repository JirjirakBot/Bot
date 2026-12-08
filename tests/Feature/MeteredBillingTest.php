<?php

namespace Tests\Feature;

use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\MeteredBilling;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Selling traffic by the gigabyte, out of the wallet.
 *
 * The arithmetic is the whole feature, so most of this is about the two byte counters rather than
 * the screens. Three properties have to hold or the meter is either a leak or a theft:
 *
 *  1. NOTHING IS GIVEN AWAY. A pass bills whole Toman and advances the mark by exactly the bytes
 *     that money bought. Advancing to `used` instead would forgive up to a Toman per sync — at
 *     forty-eight syncs a day, per service, that is a real number.
 *  2. NOTHING IS CHARGED TWICE. The mark is what makes a re-run idempotent; a naive «delta since
 *     last sync» would bill the same gigabyte again on any pass that ran twice.
 *  3. RUNNING OUT IS A DEBT. Usage is reported after the fact, so a customer can always outrun their
 *     balance. What they used is settled from the next top-up, not forgiven.
 */
class MeteredBillingTest extends TestCase
{
    use RefreshDatabase;

    private const GB = MeteredBilling::BYTES_PER_GB;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failSetDataLimit = false;
        FakePanelAdapter::$failSetEnabled = false;
        FakePanelAdapter::$dataLimits = [];
    }

    /** @return array{0:Tenant,1:BotUser,2:Account} */
    private function world(int $balance = 100000, int $ratePerGb = 5000, array $planAttrs = []): array
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "b{$n}",
            'branding' => ['admin_ids' => [900], 'price_per_gb' => 9999],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7000 + $n, 'first_name' => 'C']);
        $user->forceFill(['wallet_balance' => $balance])->save();

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => (string) $n, 'sale_enabled' => true,
        ]);

        $category = Category::create([
            'tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true,
            'default_duration_days' => 30, 'sort_order' => 0,
        ]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Metered', 'duration_days' => 30,
            'data_limit_gb' => null, 'protocols' => ['vless'], 'price_retail' => 0,
            'visibility' => 'public', 'is_active' => true,
            'billing' => 'metered', 'price_per_gb' => $ratePerGb,
        ], $planAttrs));

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "u{$n}", 'data_limit_gb' => null,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        return [$tenant, $user, $account];
    }

    private function billing(): MeteredBilling
    {
        return app(MeteredBilling::class);
    }

    /** Report $bytes of usage from the panel and settle against it. */
    private function use(Account $account, int|float $bytes): Account
    {
        $account->forceFill(['used_traffic_bytes' => (int) $bytes])->save();
        $this->billing()->settle($account);

        return $account->fresh();
    }

    // ── The arithmetic ──────────────────────────────────────────────────

    public function test_a_gigabyte_costs_the_rate(): void
    {
        $this->assertSame(5000, MeteredBilling::due(self::GB, 5000)['cost']);
        $this->assertSame(2500, MeteredBilling::due((int) (self::GB / 2), 5000)['cost']);
    }

    /**
     * The mark advances by the bytes the money bought, never by everything used — otherwise every
     * pass quietly forgives the sub-Toman remainder.
     */
    public function test_it_bills_whole_toman_and_carries_the_remainder(): void
    {
        $bytes = self::GB + 100;             // a hair over one gigabyte
        $bill = MeteredBilling::due($bytes, 5000);

        $this->assertSame(5000, $bill['cost'], 'the extra 100 bytes are not worth a Toman yet');
        $this->assertSame(self::GB, $bill['bytes'], 'so only a gigabyte is marked paid');
    }

    public function test_traffic_too_small_to_price_costs_nothing_and_is_not_written_off(): void
    {
        $bill = MeteredBilling::due(1000, 5000);

        $this->assertSame(0, $bill['cost']);
        $this->assertSame(0, $bill['bytes'], 'nothing is marked paid, so it accrues');
    }

    public function test_a_zero_rate_never_charges(): void
    {
        $this->assertSame(0, MeteredBilling::due(self::GB * 10, 0)['cost']);
    }

    /** A petabyte at the maximum rate must not silently become a float. */
    public function test_the_arithmetic_survives_absurd_numbers(): void
    {
        $cost = MeteredBilling::due(self::GB * 1_000_000, 100_000_000)['cost'];

        $this->assertIsInt($cost);
        $this->assertGreaterThan(0, $cost);
    }

    // ── Settling ────────────────────────────────────────────────────────

    public function test_using_two_gigabytes_debits_the_wallet_once(): void
    {
        [, $user, $account] = $this->world(balance: 100000, ratePerGb: 5000);

        $account = $this->use($account, self::GB * 2);

        $this->assertSame(90000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(self::GB * 2, (int) $account->metered_billed_bytes);
        $this->assertSame(10000, (int) $account->metered_spent);
    }

    /** The mark is what makes a second pass over the same figure free. */
    public function test_settling_the_same_usage_again_charges_nothing(): void
    {
        [, $user, $account] = $this->world();

        $account = $this->use($account, self::GB * 2);
        $this->billing()->settle($account->fresh());

        $this->assertSame(90000, (int) $user->fresh()->wallet_balance);
    }

    public function test_imported_usage_is_anchored_not_billed_on_the_first_settle(): void
    {
        [, $user, $account] = $this->world(balance: 100000);
        $account->stampMeta(['metered_import_anchor' => true]);
        $account->forceFill(['used_traffic_bytes' => self::GB * 10])->save();

        $this->billing()->settle($account->fresh());

        $this->assertSame(100000, (int) $user->fresh()->wallet_balance, 'history from the old bot is not a bill');
        $this->assertSame(self::GB * 10, (int) $account->fresh()->metered_billed_bytes);
        $this->assertFalse((bool) ($account->fresh()->meta['metered_import_anchor'] ?? false));
    }

    public function test_only_the_new_traffic_is_billed_on_the_next_pass(): void
    {
        [, $user, $account] = $this->world();

        $account = $this->use($account, self::GB);
        $account = $this->use($account, self::GB * 3);

        $this->assertSame(85000, (int) $user->fresh()->wallet_balance, '3 GB total at 5,000');
    }

    /**
     * The panel's counter is not a ledger — an admin can reset it. Re-anchor rather than bill, or
     * the first use of the panel's own reset button charges the customer for everything twice.
     */
    public function test_a_traffic_reset_on_the_panel_re_anchors_instead_of_billing(): void
    {
        [, $user, $account] = $this->world();

        $account = $this->use($account, self::GB * 4);
        $balance = (int) $user->fresh()->wallet_balance;

        $account = $this->use($account, 0);

        $this->assertSame($balance, (int) $user->fresh()->wallet_balance, 'nothing charged');
        $this->assertSame(0, (int) $account->metered_billed_bytes, 'and the mark follows it down');
    }

    public function test_the_debit_is_recorded_against_the_service(): void
    {
        [$tenant, $user, $account] = $this->world();

        $this->use($account, self::GB);

        $txn = WalletTransaction::where('bot_user_id', $user->id)->latest('id')->first();
        $this->assertSame('metered', $txn->type);
        $this->assertSame(-5000, (int) $txn->amount);
        $this->assertSame($account->id, (int) $txn->reference_id);
    }

    public function test_a_fixed_price_plan_is_never_metered(): void
    {
        [, $user, $account] = $this->world(planAttrs: ['billing' => 'fixed', 'data_limit_gb' => 50]);

        $this->use($account, self::GB * 3);

        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_cron_switch_stops_the_meter(): void
    {
        [$tenant, $user, $account] = $this->world();
        $tenant->forceFill(['switches' => array_merge($tenant->switches ?? [], ['cron_meter' => false])])->save();

        $this->use($account->fresh(), self::GB * 3);

        $this->assertSame(100000, (int) $user->fresh()->wallet_balance);
    }

    // ── Running out ─────────────────────────────────────────────────────

    /**
     * Usage is reported after the fact, so somebody can always outrun their balance. Take what is
     * there, stop the service, and leave the shortfall on the mark — never write it off.
     */
    public function test_running_out_takes_what_is_left_suspends_and_keeps_the_debt(): void
    {
        [, $user, $account] = $this->world(balance: 12000, ratePerGb: 5000);

        $account = $this->use($account, self::GB * 4);   // 20,000 owed, 12,000 held

        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'everything they had');
        $this->assertTrue((bool) $account->metered_suspended);
        $this->assertSame('disabled', $account->status);
        $this->assertLessThan(self::GB * 4, (int) $account->metered_billed_bytes, 'the shortfall is still owed');
    }

    public function test_a_top_up_that_cannot_clear_the_debt_does_not_reconnect(): void
    {
        [, $user, $account] = $this->world(balance: 12000);
        $account = $this->use($account, self::GB * 4);

        app(WalletService::class)->credit($user->fresh(), 3000, 'topup');

        $this->assertFalse($this->billing()->resume($account->fresh()));
        $this->assertTrue((bool) $account->fresh()->metered_suspended);
    }

    /** Clearing the debt with something left over is what actually buys the service back. */
    public function test_a_top_up_that_clears_the_debt_reconnects_and_the_debt_is_then_settled(): void
    {
        [, $user, $account] = $this->world(balance: 12000);
        $account = $this->use($account, self::GB * 4);
        $owedBytes = self::GB * 4 - (int) $account->metered_billed_bytes;
        $owed = MeteredBilling::due($owedBytes, 5000)['cost'];

        app(WalletService::class)->credit($user->fresh(), $owed + 20000, 'topup');

        $this->assertTrue($this->billing()->resume($account->fresh()));
        $account->refresh();
        $this->assertFalse((bool) $account->metered_suspended);
        $this->assertSame('active', $account->status);

        // The next sync settles what was left owing. Not to the byte: what stays behind is the
        // sub-Toman remainder the meter deliberately carries rather than rounding either way.
        $this->billing()->settle($account);
        $account->refresh();
        $this->assertSame(
            0,
            MeteredBilling::due(self::GB * 4 - (int) $account->metered_billed_bytes, 5000)['cost'],
            'nothing chargeable is left owing',
        );
    }

    /**
     * A panel that refused the stop must NOT leave a service marked suspended.
     *
     * `metered_suspended` + `disabled` is exactly the set the sync does not pull, so marking it on a
     * failed write parks a service that is still running on the panel: no longer metered, customer
     * told it had stopped, free traffic until somebody noticed. Staying active costs one more
     * attempt next pass — the wallet is already empty, so the debt keeps accruing on the mark.
     */
    public function test_a_panel_that_refuses_the_stop_leaves_the_service_running_and_metered(): void
    {
        [, $user, $account] = $this->world(balance: 5000, ratePerGb: 5000);
        FakePanelAdapter::$failSetEnabled = true;

        try {
            $account = $this->use($account, self::GB * 3);   // 15,000 owed, 5,000 held
        } finally {
            FakePanelAdapter::$failSetEnabled = false;
        }

        $this->assertFalse((bool) $account->metered_suspended, 'nothing was actually stopped');
        $this->assertSame('active', $account->status, 'so the sync keeps pulling and retrying it');
        $this->assertSame(0, (int) $user->fresh()->wallet_balance, 'what they had was still taken');
        $this->assertLessThan(self::GB * 3, (int) $account->metered_billed_bytes, 'and the rest is still owed');
    }

    /** Once the panel does accept it, the account parks and the debt is still on the mark. */
    public function test_the_retry_suspends_once_the_panel_accepts_it(): void
    {
        [, , $account] = $this->world(balance: 5000, ratePerGb: 5000);
        FakePanelAdapter::$failSetEnabled = true;
        try {
            $account = $this->use($account, self::GB * 3);
        } finally {
            FakePanelAdapter::$failSetEnabled = false;
        }

        $this->billing()->settle($account);

        $this->assertTrue((bool) $account->fresh()->metered_suspended);
        $this->assertSame('disabled', $account->fresh()->status);
    }

    public function test_a_suspended_service_is_not_suspended_twice(): void
    {
        [, , $account] = $this->world(balance: 0);

        $account = $this->use($account, self::GB);
        $this->billing()->settle($account);

        $this->assertTrue((bool) $account->fresh()->metered_suspended);
    }

    // ── The rate ────────────────────────────────────────────────────────

    public function test_the_plans_own_rate_wins_over_the_shops(): void
    {
        [, , $account] = $this->world(ratePerGb: 5000);

        $this->assertSame(5000, $this->billing()->rateFor($account));
    }

    public function test_a_plan_with_no_rate_falls_back_to_the_shop(): void
    {
        [, , $account] = $this->world(planAttrs: ['price_per_gb' => null]);

        $this->assertSame(9999, $this->billing()->rateFor($account));
    }

    // ── The ceiling the panel enforces ──────────────────────────────────

    /** What the panel was last told this account's cap is, in bytes. */
    private function panelCap(Account $account): ?int
    {
        $gb = FakePanelAdapter::$dataLimits[$account->external_id] ?? null;

        return $gb === null ? null : (int) round($gb * self::GB);
    }

    public function test_the_panel_is_given_a_ceiling_the_wallet_pays_for(): void
    {
        // 100,000 Toman at 5,000/GB buys twenty gigabytes, and that is the number the panel gets —
        // not «unlimited», which is what a metered account used to be created with.
        [, , $account] = $this->world(balance: 100000, ratePerGb: 5000);

        $this->use($account, 0);

        $this->assertSame(20 * self::GB, $this->panelCap($account));
    }

    public function test_using_traffic_does_not_move_the_ceiling(): void
    {
        // The point of the formula. The billed mark climbs by exactly the bytes the falling balance
        // stops covering, so a customer who is merely using their service costs no panel writes —
        // which is what makes a ceiling affordable to maintain on every account on every pass.
        [, , $account] = $this->world(balance: 100000, ratePerGb: 5000);

        $this->use($account, 0);
        $first = $this->panelCap($account);
        FakePanelAdapter::$dataLimits = [];

        $this->use($account, 5 * self::GB);

        $this->assertSame(20 * self::GB, $first);
        $this->assertSame([], FakePanelAdapter::$dataLimits, 'the panel was written to for nothing');
        $this->assertSame(20 * self::GB, (int) $account->fresh()->metered_ceiling_bytes);
    }

    public function test_a_loaded_user_relation_does_not_inflate_the_ceiling_after_debit(): void
    {
        // SyncPanelAccountsJob eager-loads botUser, then calls settle() on that same model.
        // refresh() on the account does not reload the relation, so the ceiling used to be
        // computed from the wallet BEFORE the debit — billed + old balance, which is larger
        // than what the customer can still pay, and a panel write they should not have needed.
        [, , $account] = $this->world(balance: 100000, ratePerGb: 5000);

        $this->use($account, 0);
        $account = $account->fresh()->load('botUser');
        $account->forceFill(['used_traffic_bytes' => 5 * self::GB])->save();
        FakePanelAdapter::$dataLimits = [];

        $this->billing()->settle($account);

        $this->assertSame(20 * self::GB, (int) $account->fresh()->metered_ceiling_bytes);
        $this->assertSame([], FakePanelAdapter::$dataLimits, 'the ceiling did not move');
        $this->assertSame(75000, (int) $account->botUser()->first()->wallet_balance);
    }

    public function test_a_top_up_raises_the_ceiling(): void
    {
        [, $user, $account] = $this->world(balance: 50000, ratePerGb: 5000);

        $this->use($account, 0);
        $this->assertSame(10 * self::GB, $this->panelCap($account));

        $user->forceFill(['wallet_balance' => 100000])->save();
        $this->billing()->settle($account->fresh());

        $this->assertSame(20 * self::GB, $this->panelCap($account));
    }

    public function test_an_empty_wallet_is_never_sent_as_unlimited(): void
    {
        // Every x-ui-lineage panel reads a limit of zero as «no limit», so the honest answer for a
        // customer with no money is the one number that would hand them everything. This is the
        // inversion the whole safeguard turns on.
        [, , $account] = $this->world(balance: 0, ratePerGb: 5000);

        $this->use($account, 0);

        $cap = $this->panelCap($account);
        $this->assertNotNull($cap);
        $this->assertGreaterThan(0, $cap);
        $this->assertLessThan(self::GB, $cap, 'an empty wallet must not buy a gigabyte');
    }

    public function test_the_ceiling_sits_on_top_of_what_was_already_paid_for(): void
    {
        // A customer who has paid for forty gigabytes and holds a wallet worth five may use
        // forty-five. A ceiling of five would stop a service that is fully paid up.
        // 250,000 rather than 200,000: forty gigabytes costs exactly 200,000, and a wallet left at
        // zero suspends — which is a different test.
        [, $user, $account] = $this->world(balance: 250000, ratePerGb: 5000);

        $this->use($account, 40 * self::GB);
        $user->forceFill(['wallet_balance' => 25000])->save();
        FakePanelAdapter::$dataLimits = [];
        $this->billing()->settle($account->fresh());

        $this->assertSame(45 * self::GB, $this->panelCap($account));
    }

    public function test_a_panel_side_traffic_reset_pulls_the_ceiling_back_down(): void
    {
        // Re-anchoring the mark without re-anchoring the ceiling would leave the panel honouring an
        // allowance computed from the OLD mark — the customer's entire previous usage, handed back.
        [, , $account] = $this->world(balance: 100000, ratePerGb: 5000);

        $this->use($account, 15 * self::GB);
        FakePanelAdapter::$dataLimits = [];

        // The panel's counter goes backwards: an admin pressed reset.
        $account->forceFill(['used_traffic_bytes' => 0])->save();
        $this->billing()->settle($account->fresh());

        $this->assertSame(0, (int) $account->fresh()->metered_billed_bytes);
        $this->assertLessThanOrEqual(20 * self::GB, (int) $this->panelCap($account));
    }

    public function test_resuming_raises_the_ceiling_before_turning_the_service_back_on(): void
    {
        // The panel stopped this service for reaching its ceiling. Re-enabling under the same
        // ceiling gives the customer a service that dies on its first packet, moments after the bot
        // congratulated them on their top-up.
        [, $user, $account] = $this->world(balance: 10000, ratePerGb: 5000);

        $this->use($account, 5 * self::GB);
        $account = $account->fresh();
        $this->assertTrue((bool) $account->metered_suspended, 'fixture did not reach suspension');

        $user->forceFill(['wallet_balance' => 100000])->save();
        FakePanelAdapter::$dataLimits = [];

        $this->assertTrue($this->billing()->resume($account));
        $this->assertGreaterThan(5 * self::GB, (int) $this->panelCap($account));
        $this->assertFalse((bool) $account->fresh()->metered_suspended);
    }

    public function test_resume_does_not_enable_the_service_when_the_ceiling_cannot_be_raised(): void
    {
        [, $user, $account] = $this->world(balance: 10000, ratePerGb: 5000);

        $this->use($account, 5 * self::GB);
        $account = $account->fresh();
        $this->assertTrue((bool) $account->metered_suspended);

        $user->forceFill(['wallet_balance' => 100000])->save();
        FakePanelAdapter::$failSetDataLimit = true;

        $this->assertFalse($this->billing()->resume($account));
        $this->assertTrue((bool) $account->fresh()->metered_suspended, 'left stopped rather than enabled under the old cap');
    }

    public function test_a_ceiling_is_never_shown_to_the_customer_as_a_quota(): void
    {
        // data_limit_gb drives every usage bar and «۸۰٪ حجم مصرف شد» notice in the product, and the
        // sync reads it back from the panel — where, for a metered account, it is now the wallet
        // ceiling. Read back, it would count a pay-as-you-go customer down against a plan they
        // never bought. The ordinary account in the same pass is the control: it proves the sync
        // still writes the number for everybody else, so this is a carve-out and not a break.
        [$tenant, $user, $metered] = $this->world(balance: 100000, ratePerGb: 5000);
        $panelId = $metered->panel_id;

        $flat = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $metered->order->plan->category_id,
            'name' => 'Flat', 'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $flatOrder = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $flat->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $ordinary = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panelId,
            'order_id' => $flatOrder->id, 'external_id' => 'flat-1', 'data_limit_gb' => null,
            'expires_at' => now()->addDays(30), 'status' => 'active',
        ]);

        (new SyncPanelAccountsJob($panelId))->handle(app(PanelAdapterFactory::class));

        $this->assertNull($metered->fresh()->data_limit_gb);
        $this->assertSame(10.0, (float) $ordinary->fresh()->data_limit_gb);
    }
}
