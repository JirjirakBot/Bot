<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Migration\MigrationSource;
use App\Services\Migration\MirzaSource;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Support\BackupDump;
use App\Support\SqlDump;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A Mirzabot fork with no class of its own — so it falls through to MirzaSource, which has to read
 * the whole Mirzabot dialect. Built against a real 2 311-customer backup (agent panel, wallet
 * ledger, custom emoji, rotating shop cards) that the narrower reader imported wrong: 36 trials as
 * 50 GB services that never expire, renewals as top-ups, admin clawbacks as revenue, and every
 * purchase paid to a rotated card as a top-up attached to no service.
 */
class MirzaForkMigrationTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    /** @var list<string> files written by build(), removed in tearDown */
    private array $built = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'mzf').'.sql';
        file_put_contents($this->path, $this->fixture());
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        foreach ($this->built as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_the_fork_is_read_as_mirza(): void
    {
        $this->assertSame('mirza', SourceDetector::detect(new SqlDump($this->path))['key']);
    }

    /** `card:<number>|getconfigafterpay|<account>` is a purchase, not a top-up named «card:…». */
    /**
     * `limit_usertest` is the tests a customer has LEFT. Zero with no trial invoice means the test was
     * taken and its invoice is gone — not a fresh free test after the move. Unless the shop's own
     * allowance is zero, where every customer starts at zero and nothing was taken.
     */
    public function test_a_used_up_allowance_with_no_invoice_still_counts_as_a_test_taken(): void
    {
        $dump = fn (string $allowance) => <<<SQL
        CREATE TABLE `user` (
          `id` varchar(500) DEFAULT NULL,
          `agent` varchar(500) DEFAULT NULL,
          `namecustom` varchar(500) DEFAULT NULL,
          `limit_usertest` varchar(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        INSERT INTO `user` VALUES ('1','f','none','0'),('2','f','none','1'),('3','f','none','-2'),('4','f','none',NULL),('5','f','none','0');
        CREATE TABLE `invoice` (
          `id_invoice` varchar(500) DEFAULT NULL,
          `id_user` varchar(500) DEFAULT NULL,
          `name_product` varchar(500) DEFAULT NULL,
          `time_sell` varchar(500) DEFAULT NULL,
          `Status` varchar(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        INSERT INTO `invoice` VALUES ('t5','5','سرویس تست','1786179692','disabled');
        CREATE TABLE `setting` (
          `limit_usertest_all` varchar(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        INSERT INTO `setting` VALUES ('{$allowance}');
        SQL;

        $file = tempnam(sys_get_temp_dir(), 'mzl').'.sql';
        $this->built[] = $file;

        file_put_contents($file, $dump('1'));
        $customers = $this->keyed($this->source($file)->customers());
        $this->assertSame([null], $customers['1']['trials'], 'zero left, no invoice: one undated test taken');
        $this->assertSame([null], $customers['3']['trials'], 'below zero reads the same');
        $this->assertSame([], $customers['2']['trials'], 'a test still left: none taken');
        $this->assertSame([], $customers['4']['trials'], 'no figure at all: nothing inferred');
        $this->assertSame([1786179692], $customers['5']['trials'], 'the invoice wins — dated, and not doubled');

        file_put_contents($file, $dump('0'));
        $customers = $this->keyed($this->source($file)->customers());
        $this->assertSame([], $customers['1']['trials'], 'tests switched off: every customer starts at zero, none was taken');
    }

    public function test_a_purchase_paid_to_a_rotated_card_belongs_on_the_service_it_bought(): void
    {
        [$tenant] = $this->import();

        $payment = Payment::whereJsonContains('payload->mirza->payment', '1')->firstOrFail();
        $account = Account::where('external_id', '111_abc')->firstOrFail();

        $this->assertSame($account->order_id, $payment->order_id);
        $this->assertSame('6219861832601461', $payment->payload['mirza']['to_card']);
        $this->assertFalse((bool) (Order::find($payment->order_id)->meta['wallet_topup'] ?? false));
    }

    /** `card:<number>|0|0` is still a wallet top-up. */
    public function test_a_card_prefixed_wallet_charge_is_still_a_top_up(): void
    {
        $this->import();

        $payment = Payment::whereJsonContains('payload->mirza->payment', '2')->firstOrFail();
        $this->assertTrue((bool) (Order::find($payment->order_id)->meta['wallet_topup'] ?? false));
    }

    public function test_a_renewal_is_its_own_sale(): void
    {
        $this->import();

        $payment = Payment::whereJsonContains('payload->mirza->payment', '3')->firstOrFail();
        $order = Order::find($payment->order_id);
        $this->assertSame('renew', $order->type);
        $this->assertSame('111_abc', $payment->payload['mirza']['account']);
        $this->assertFalse((bool) ($order->meta['wallet_topup'] ?? false));
    }

    public function test_credit_an_admin_took_back_is_not_money_received(): void
    {
        $this->import();

        $this->assertSame('refunded', Payment::whereJsonContains('payload->mirza->payment', '4')->firstOrFail()->status);
    }

    /** «سرویس تست» is 50 MB for 1 hour — not a 50 GB service with no end. */
    public function test_a_trial_is_sized_in_megabytes_and_ends_by_the_hour(): void
    {
        $this->import();

        $trial = Account::where('external_id', '222_trial')->firstOrFail();
        $this->assertEqualsWithDelta(50 / 1024, (float) $trial->data_limit_gb, 0.001);
        $this->assertNotNull($trial->expires_at);
        $this->assertTrue($trial->expires_at->isPast());
    }

    /** The tests they took in the old bot travel with them, so the move is not a fresh free test. */
    public function test_the_trials_already_taken_come_across(): void
    {
        $this->import();

        $this->assertCount(1, BotUser::where('telegram_id', 222)->firstOrFail()->meta['trials'] ?? []);
        $this->assertArrayNotHasKey('trials', BotUser::where('telegram_id', 111)->firstOrFail()->meta ?? []);
    }

    /** Agents are `n` / `n2` in Mirzabot; reading only `t` counted none of them. */
    public function test_an_n_agent_is_counted_as_an_agent(): void
    {
        [, $counts] = $this->import();

        $this->assertSame(1, $counts['agents']);
    }

    /** `{emoji:gaming}` reads as a bug on the mapping screen; the key stays the raw name. */
    public function test_custom_emoji_tokens_are_rendered_on_the_mapping_screen(): void
    {
        $summary = SourceDetector::detect(new SqlDump($this->path))['source']->summary();

        $this->assertArrayHasKey('{emoji:gaming} گیمینگ', $summary['servers']);
        $this->assertSame('🎮 گیمینگ', $summary['servers']['{emoji:gaming} گیمینگ']['label']);
        $this->assertSame('10 گیگ', $summary['plans']['{emoji:nope} 10 گیگ']['label'], 'an unknown slug is dropped');
        $this->assertSame(30, $summary['plans']['{emoji:nope} 10 گیگ']['days'], 'sized from the product table');
    }

    // ── what `id_invoice` can hold ──────────────────────────────────────────

    /**
     * Every shape the column has been seen in, and the ones a fork could plausibly write next. The
     * failure is always the same and always silent: a purchase read as a wallet top-up attached to
     * nothing, or a top-up read as a purchase that never happened.
     */
    public function test_every_shape_of_id_invoice_reads_as_what_it_paid_for(): void
    {
        $rows = [
            // ref => id_invoice
            1 => 'card:|getconfigafterpay|acct1',
            2 => 'CARD:6037|GetConfigAfterPay| acct2 ',
            3 => 'card:6037',
            4 => 'card:6037|card:5022|getconfigafterpay|acct4',
            5 => 'getextenduser|acct5',
            6 => 'getextenduser|%abc',
            7 => 'getconfigafterpay|',
            8 => '0|0',
            9 => '',
            10 => null,
            11 => '7919751512_101|e86d',
            12 => str_repeat('x', 5000),
            13 => 'getconfigafterpay|acct13|junk',
            14 => '  getextenduser | acct14%a09f ',
            15 => 'card:6037|0|0',
        ];
        $payments = $this->payments(array_map(fn ($id) => [$id, '1', 'cart to cart', 'paid'], $rows));

        $expect = [
            // ref => [kind, service_ref, wallet_load, to_card, account note]
            1 => ['new', 'acct1', false, null, null],
            2 => ['new', 'acct2', false, '6037', null],
            3 => ['topup', null, true, '6037', null],
            4 => ['new', 'acct4', false, '6037', null],
            5 => ['renew', null, false, null, 'acct5'],
            6 => ['renew', null, false, null, null],
            7 => ['new', null, false, null, null],
            8 => ['topup', null, true, null, null],
            9 => ['topup', null, true, null, null],
            10 => ['topup', null, true, null, null],
            11 => ['topup', null, true, null, '7919751512_101'],
            12 => ['topup', null, true, null, null],
            13 => ['new', 'acct13', false, null, null],
            14 => ['renew', null, false, null, 'acct14'],
            15 => ['topup', null, true, '6037', null],
        ];

        foreach ($expect as $ref => [$kind, $serviceRef, $walletLoad, $card, $account]) {
            $p = $payments[(string) $ref];
            $this->assertSame($kind, $p['kind'], "kind of #{$ref}");
            $this->assertSame($serviceRef, $p['service_ref'], "service_ref of #{$ref}");
            $this->assertSame($walletLoad, $p['wallet_load'], "wallet_load of #{$ref}");
            $this->assertSame($card, $p['extra']['to_card'] ?? null, "to_card of #{$ref}");
            $this->assertSame($account, $p['extra']['account'] ?? null, "account of #{$ref}");
        }

        // An intent is only ever one the bot writes — never an account name or `card:…` filed as one.
        $this->assertArrayNotHasKey('intent', $payments['11']['extra']);
        $this->assertArrayNotHasKey('intent', $payments['3']['extra']);
        $this->assertArrayNotHasKey('intent', $payments['8']['extra']);
        $this->assertSame('getextenduser', $payments['14']['extra']['intent']);
    }

    public function test_payment_states_are_read_whatever_their_case(): void
    {
        $payments = $this->payments([
            1 => ['getconfigafterpay|a', '1', 'cart to cart', 'PAID'],
            2 => ['getconfigafterpay|a', '1', 'cart to cart', ' paid '],
            3 => ['getconfigafterpay|a', '1', 'cart to cart', 'Unpaid'],
            4 => ['getconfigafterpay|a', '1', 'cart to cart', 'waiting'],
            5 => ['getconfigafterpay|a', '1', 'cart to cart', 'Reject'],
            6 => ['getconfigafterpay|a', '1', 'cart to cart', 'expire'],
            7 => ['getconfigafterpay|a', '1', 'cart to cart', null],
        ]);

        $this->assertSame(
            ['1' => 'confirmed', '2' => 'confirmed', '3' => 'expired', '4' => 'expired', '5' => 'failed', '6' => 'expired', '7' => 'expired'],
            array_map(fn ($p) => $p['status'], $payments),
        );
    }

    /** Only an ADMIN taking credit back is a clawback; an admin putting it on is a confirmed top-up. */
    public function test_a_clawback_is_only_ever_an_admins(): void
    {
        $payments = $this->payments([
            1 => ['', '1', 'low balance by admin', 'paid'],
            2 => ['', '1', 'add balance by admin', 'paid'],
            3 => ['', '1', 'Currency Rial 1', 'paid'],
            4 => ['', '1', 'LOW BALANCE BY ADMIN', 'paid'],
        ]);

        $this->assertSame(['refunded', 'wallet', 'topup', true], [$payments['1']['status'], $payments['1']['rail'], $payments['1']['kind'], $payments['1']['wallet_load']]);
        $this->assertSame(['confirmed', 'wallet', 'topup', true], [$payments['2']['status'], $payments['2']['rail'], $payments['2']['kind'], $payments['2']['wallet_load']]);
        // No crypto columns in this dump at all, and a gateway is still a gateway.
        $this->assertSame(['confirmed', 'gateway'], [$payments['3']['status'], $payments['3']['rail']]);
        $this->assertSame('refunded', $payments['4']['status']);
    }

    /**
     * A purchase names its account by REMARK, and remarks are only unique per panel. A card-prefixed
     * purchase naming an account another customer happens to own must not land on their service.
     */
    public function test_a_card_purchase_never_attaches_to_another_customers_service(): void
    {
        $sql = $this->build(
            users: [['111', 'f'], ['222', 'f']],
            invoices: [['inv1', '111', 'same_name', 'S', time() - 3600, 'P', '10000', '10', '30', 'active', null]],
            payments: [[1, '222', 'card:6037|getconfigafterpay|same_name', '10000', 'cart to cart', 'paid']],
        );
        $this->importFile($sql);

        $payment = Payment::whereJsonContains('payload->mirza->payment', '1')->firstOrFail();
        $order = Order::findOrFail($payment->order_id);

        $this->assertSame(BotUser::where('telegram_id', 222)->value('id'), $order->bot_user_id);
        $this->assertNotSame(Account::where('external_id', 'same_name')->value('order_id'), $order->id);
    }

    /** A renewal naming a live service gets its own `renew` order — the service's order is the purchase. */
    public function test_a_renewal_of_a_live_service_never_folds_into_its_purchase(): void
    {
        $sql = $this->build(
            users: [['111', 'f']],
            invoices: [['inv1', '111', '111_live', 'S', time() - 3600, 'P', '10000', '10', '30', 'active', null]],
            payments: [
                [1, '111', 'getconfigafterpay|111_live', '10000', 'cart to cart', 'paid'],
                [2, '111', 'card:6037|getextenduser|111_live%a09f', '9000', 'cart to cart', 'paid'],
            ],
        );
        $this->importFile($sql);

        $service = Account::where('external_id', '111_live')->value('order_id');
        $renewal = Payment::whereJsonContains('payload->mirza->payment', '2')->firstOrFail();

        $this->assertSame($service, Payment::whereJsonContains('payload->mirza->payment', '1')->value('order_id'));
        $this->assertNotSame($service, $renewal->order_id);
        $this->assertSame('renew', Order::find($renewal->order_id)->type);
        $this->assertSame(10000, (int) Order::find($service)->amount, 'the purchase is not swollen by the renewal');
    }

    // ── re-reading a shop an older release imported ─────────────────────────

    /**
     * The re-run after an upgrade is the normal case: the rehearsal was imported by the old reader,
     * which took renewals for top-ups and clawbacks for money received. The payment is updated in
     * place — and so must be the order behind it, or the renewal stays out of sales for good.
     */
    public function test_a_rerun_rereads_the_orders_an_older_release_minted(): void
    {
        $sql = $this->build(
            users: [['111', 'f']],
            invoices: [],
            payments: [
                [1, '111', 'getextenduser|111_live%a09f', '9000', 'cart to cart', 'paid'],
                [2, '111', '', '5000', 'low balance by admin', 'paid'],
            ],
        );
        [$tenant, $panel] = $this->importFile($sql);

        $renewal = Order::find(Payment::whereJsonContains('payload->mirza->payment', '1')->value('order_id'));
        $clawback = Order::find(Payment::whereJsonContains('payload->mirza->payment', '2')->value('order_id'));

        // What the older release wrote.
        $renewal->forceFill(['type' => 'topup', 'meta' => $renewal->meta + ['wallet_topup' => true]])->save();
        $clawback->forceFill(['status' => 'active'])->save();

        $this->importFile($sql, $tenant, $panel);

        $renewal->refresh();
        $this->assertSame('renew', $renewal->type);
        $this->assertArrayNotHasKey('wallet_topup', $renewal->meta);
        $this->assertSame('canceled', $clawback->fresh()->status);
        $this->assertSame(2, Order::count(), 'nothing minted twice');
    }

    /** A transfer still `waiting` at the Tuesday export and `paid` by Thursday's is money received. */
    public function test_a_payment_that_was_pending_at_the_last_export_and_paid_by_this_one_is_revenue(): void
    {
        $waiting = $this->build(users: [['111', 'f']], invoices: [], payments: [[1, '111', '0|0', '50000', 'cart to cart', 'waiting']]);
        [$tenant, $panel] = $this->importFile($waiting);
        $order = Order::find(Payment::whereJsonContains('payload->mirza->payment', '1')->value('order_id'));
        $this->assertSame('canceled', $order->status);

        $paid = $this->build(users: [['111', 'f']], invoices: [], payments: [[1, '111', '0|0', '50000', 'cart to cart', 'paid']]);
        $this->importFile($paid, $tenant, $panel);

        $this->assertSame('active', $order->fresh()->status);
        $this->assertTrue((bool) $order->fresh()->meta['wallet_topup']);
    }

    /** …but an order the seller has since handled here is theirs, whatever the file says. */
    public function test_a_rerun_leaves_an_order_the_seller_refunded_here_alone(): void
    {
        $sql = $this->build(users: [['111', 'f']], invoices: [], payments: [[1, '111', '0|0', '50000', 'cart to cart', 'paid']]);
        [$tenant, $panel] = $this->importFile($sql);
        $order = Order::find(Payment::whereJsonContains('payload->mirza->payment', '1')->value('order_id'));
        $order->forceFill(['status' => 'refunded'])->save();

        $this->importFile($sql, $tenant, $panel);

        $this->assertSame('refunded', $order->fresh()->status);
    }

    // ── what counts as the trial ────────────────────────────────────────────

    public function test_the_trial_is_recognised_through_the_spelling_forks_give_it(): void
    {
        $at = time() - 86400;
        $services = $this->services([
            ['t1', '111', 'r1', 'S', $at, ' سرویس تست ', '0', '50', '1', 'disabled', null],
            ['t2', '111', 'r2', 'S', $at, "سرویس\u{200C}تست", '0', '50', '1', 'disabled', null],
            ['t3', '111', 'r3', 'S', $at, 'سرويس تست', '0', '50', '1', 'disabled', null],
            ['t4', '111', 'r4', 'S', $at, 'تست رایگان', '0', '50', '1', 'disabled', 'USERTEST'],
            // A seller's own product called «تست», sold for money: gigabytes, and no invented end.
            ['p1', '111', 'r5', 'S', $at, 'تست', '20000', '1', '49', 'active', null],
            ['p2', '111', 'r6', 'S', $at, 'سرویس تست ویژه', '20000', '5', '30', 'active', null],
        ]);

        foreach (['t1', 't2', 't3', 't4'] as $ref) {
            $this->assertTrue($services[$ref]['trial'], "{$ref} is the trial");
            $this->assertSame(round(50 / 1024, 3), $services[$ref]['volume_gb'], "{$ref} is in megabytes");
            $this->assertSame($at + 3600, $services[$ref]['expires_at'], "{$ref} ends by the hour");
        }

        $this->assertFalse($services['p1']['trial']);
        $this->assertSame(1.0, $services['p1']['volume_gb']);
        $this->assertNull($services['p1']['expires_at']);
        $this->assertFalse($services['p2']['trial']);
    }

    public function test_a_trial_with_a_nonsense_size_or_duration_gets_no_invented_figure(): void
    {
        $at = time() - 86400;
        $services = $this->services([
            ['v0', '111', 'a', 'S', $at, 'سرویس تست', '0', '0', '1', 'active', null],
            ['vx', '111', 'b', 'S', $at, 'سرویس تست', '0', 'abc', '1', 'active', null],
            ['vneg', '111', 'c', 'S', $at, 'سرویس تست', '0', '-50', '1', 'active', null],
            ['vbig', '111', 'd', 'S', $at, 'سرویس تست', '0', '99999999999', '1', 'active', null],
            ['t0', '111', 'e', 'S', $at, 'سرویس تست', '0', '50', '0', 'active', null],
            ['tneg', '111', 'f', 'S', $at, 'سرویس تست', '0', '50', '-3', 'active', null],
            ['tx', '111', 'g', 'S', $at, 'سرویس تست', '0', '50', 'abc', 'active', null],
            ['tbig', '111', 'h', 'S', $at, 'سرویس تست', '0', '50', '99999999', 'active', null],
            ['sold?', '111', 'i', 'S', 'garbage', 'سرویس تست', '0', '50', '1', 'active', null],
            ['sold-', '111', 'j', 'S', null, 'سرویس تست', '0', '50', '1', 'active', null],
            ['ms', '111', 'k', 'S', $at * 1000, 'سرویس تست', '0', '50', '1', 'active', null],
            ['hold', '111', 'l', 'S', $at, 'سرویس تست', '0', '50', '1', 'SEND_ON_HOLD', null],
        ]);

        $this->assertNull($services['v0']['volume_gb'], '0 is unlimited, as everywhere else');
        $this->assertNull($services['vx']['volume_gb']);
        $this->assertNull($services['vneg']['volume_gb']);
        $this->assertSame(round(99999999999 / 1024, 3), $services['vbig']['volume_gb']);

        foreach (['t0', 'tneg', 'tx', 'sold?', 'sold-', 'hold'] as $ref) {
            $this->assertNull($services[$ref]['expires_at'], "{$ref} has no end the data supports");
        }
        $this->assertSame($at + 3600, $services['ms']['expires_at'], 'a millisecond sale time is the second it means');

        // A date MySQL cannot hold refuses its whole row in strict mode — so it is clamped like every other.
        $this->assertLessThanOrEqual(2145916800, $services['tbig']['expires_at']);
    }

    /** A trial the panel refused to build was never the customer's test — Mirzabot does not count it either. */
    public function test_a_trial_that_was_never_built_is_not_a_trial_taken(): void
    {
        $at = time() - 86400;
        $customers = $this->customers(
            users: [['111', 'f'], ['222', 'f'], ['333', 'f']],
            invoices: [
                ['t1', '111', 'a', 'S', $at, 'سرویس تست', '0', '50', '1', 'Unsuccessful', null],
                ['t2', '222', 'b', 'S', $at, 'سرویس تست', '0', '50', '1', 'removebyuser', null],
                // An undated one still counts — as an undated test.
                ['t3', '333', 'c', 'S', null, 'سرویس تست', '0', '50', '1', 'disabled', null],
                ['t4', '333', 'd', 'S', $at, 'سرویس تست', '0', '50', '1', 'send_on_hold', null],
                // A trial whose customer is not in the `user` table belongs to nobody being imported.
                ['t5', '999', 'e', 'S', $at, 'سرویس تست', '0', '50', '1', 'disabled', null],
            ],
        );

        $this->assertSame([], $customers['111']['trials']);
        $this->assertSame([$at], $customers['222']['trials'], 'deleted since is still taken');
        $this->assertSame([null, $at], $customers['333']['trials']);
        $this->assertArrayNotHasKey('999', $customers);
    }

    /** The trials are worked out once per run, not re-read from the whole dump for every customer. */
    public function test_the_trials_are_read_once_not_once_per_customer(): void
    {
        $users = array_map(fn ($i) => [(string) (1000 + $i), 'f'], range(1, 25));
        $dump = new class(new SqlDump($this->build(users: $users, invoices: [['t1', '1001', 'a', 'S', time(), 'سرویس تست', '0', '50', '1', 'disabled', null]], payments: []))) implements BackupDump
        {
            public array $reads = [];

            public function __construct(private SqlDump $inner) {}

            public function counts(array $tables): array
            {
                return $this->inner->counts($tables);
            }

            public function hasTable(string $table): bool
            {
                return $this->inner->hasTable($table);
            }

            public function columns(string $table): array
            {
                return $this->inner->columns($table);
            }

            public function hasColumns(string $table, string ...$columns): bool
            {
                return $this->inner->hasColumns($table, ...$columns);
            }

            public function rows(string $table): Generator
            {
                $this->reads[$table] = ($this->reads[$table] ?? 0) + 1;

                yield from $this->inner->rows($table);
            }
        };

        $this->assertCount(25, iterator_to_array((new MirzaSource($dump))->customers(), false));
        $this->assertSame(1, $dump->reads['invoice']);
    }

    /**
     * Run twice, the tests are stamped once — and a customer who took a test in THIS bot between the
     * runs keeps that record, rather than having it replaced by the old bot's.
     */
    public function test_a_rerun_never_stamps_the_trials_twice_or_over_a_newer_record(): void
    {
        $at = time() - 86400 * 3;
        $sql = $this->build(
            users: [['111', 'f'], ['222', 'f']],
            invoices: [
                ['t1', '111', 'a', 'S', $at, 'سرویس تست', '0', '50', '1', 'disabled', null],
                ['t2', '222', 'b', 'S', $at, 'سرویس تست', '0', '50', '1', 'disabled', null],
            ],
            payments: [],
        );
        [$tenant, $panel] = $this->importFile($sql);

        $here = [['panel_id' => $panel->id, 'at' => now()->toIso8601String()]];
        $sara = BotUser::where('telegram_id', 222)->firstOrFail();
        $sara->forceFill(['meta' => array_merge($sara->meta ?? [], ['trials' => $here])])->save();

        $this->importFile($sql, $tenant, $panel);

        $this->assertCount(1, BotUser::where('telegram_id', 111)->firstOrFail()->meta['trials']);
        $this->assertSame($here, BotUser::where('telegram_id', 222)->firstOrFail()->meta['trials']);
    }

    // ── agents, statuses, labels ────────────────────────────────────────────

    public function test_only_the_agent_tiers_mirzabot_writes_are_agents(): void
    {
        $values = ['f', 'F', ' f ', 'n', 'N2', ' t ', 'n3', '0', '', null, 'none', 'false'];
        $users = [];
        foreach ($values as $i => $agent) {
            $users[] = [(string) (500 + $i), $agent];
        }
        $customers = $this->customers(users: $users, invoices: []);

        $agents = array_keys(array_filter($customers, fn ($c) => $c['is_agent']));
        $this->assertSame(['503', '504', '505', '506'], array_map('strval', $agents));
    }

    public function test_every_invoice_state_maps_whatever_its_case(): void
    {
        $at = time() - 3600;
        $states = [
            'active' => 'active', 'ACTIVE ' => 'active', 'send_on_hold' => 'active', 'sendedwarn' => 'active',
            'End_Of_Time' => 'expired', 'END_OF_VOLUME' => 'limited', 'Disabled' => 'disabled',
            'disabledn' => 'none', 'removebyuser' => 'none', 'removebyadmin' => 'none', 'removetime' => 'none',
            'Unsuccessful' => 'none', 'unpaid' => 'none', '' => 'none', 'something_new' => 'none',
        ];
        $invoices = [];
        $i = 0;
        foreach (array_keys($states) as $state) {
            $invoices[] = ['i'.$i++, '111', 'r'.$i, 'S', $at, 'P', '1000', '10', '30', $state, null];
        }

        $services = $this->services($invoices);

        $i = 0;
        foreach ($states as $state => $expected) {
            $this->assertSame($expected, $services['i'.$i++]['status'], "«{$state}»");
        }
    }

    public function test_emoji_tokens_become_labels_and_never_keys(): void
    {
        $emoji = "CREATE TABLE `bot_custom_emoji` (\n  `id` int,\n  `emoji_slug` varchar(100),\n  `emoji_utf8` varchar(100)\n) ENGINE=InnoDB;\n"
            ."INSERT INTO `bot_custom_emoji` VALUES (1,'gaming','🎮'),(2,'Wire','♻️'),(3,'kharid','\u{FE0F}');\n";
        $summary = $this->summary([
            ['i1', '111', 'a', '{emoji:GAMING} گیم', 1786657762, '{emoji:wire}{emoji:gaming} دو', '1', '10', '30', 'active', null],
            ['i2', '111', 'b', '{emoji:} خالی', 1786657762, '{emoji:kharid}نا محدود', '1', '10', '30', 'active', null],
            ['i3', '111', 'c', '{emoji:nope}', 1786657762, '{emoji:{emoji:gaming}} تو', '1', '10', '30', 'active', null],
            ['i4', '111', 'd', '{emoji:nope} 0', 1786657762, 'P', '1', '10', '30', 'active', null],
        ], $emoji);

        $this->assertSame('🎮 گیم', $summary['servers']['{emoji:GAMING} گیم']['label'], 'slugs match whatever their case');
        $this->assertSame('♻️🎮 دو', $summary['plans']['{emoji:wire}{emoji:gaming} دو']['label']);
        $this->assertSame('خالی', $summary['servers']['{emoji:} خالی']['label']);
        $this->assertSame('نا محدود', $summary['plans']['{emoji:kharid}نا محدود']['label'], 'an emoji that renders as nothing is nothing');
        $this->assertSame('{emoji:nope}', $summary['servers']['{emoji:nope}']['label'], 'never a blank row');
        $this->assertSame('0', $summary['servers']['{emoji:nope} 0']['label'], '«0» is a label, not nothing');
        $this->assertArrayHasKey('{emoji:{emoji:gaming}} تو', $summary['plans']);

        // No `bot_custom_emoji` table at all: the tokens are dropped, not left in, and nothing breaks.
        $bare = $this->summary([['i1', '111', 'a', '{emoji:gaming} گیم', 1786657762, 'P', '1', '10', '30', 'active', null]]);
        $this->assertSame('گیم', $bare['servers']['{emoji:gaming} گیم']['label']);
    }

    /** The catalogue's own figures win; a deleted product is sized from its invoice. */
    public function test_the_catalogue_sizes_the_mapping_screen(): void
    {
        $product = "CREATE TABLE `product` (\n  `id` int,\n  `code_product` varchar(200),\n  `name_product` varchar(200),\n  `price_product` varchar(200),\n  `Volume_constraint` varchar(200),\n  `Service_time` varchar(200)\n) ENGINE=InnoDB;\n"
            ."INSERT INTO `product` VALUES (1,'a','نامحدود','280000','0','30'),(2,'b','نامحدود','1','99','99'),(3,'c',NULL,NULL,NULL,NULL),(4,'d','بدون انقضا','72000','10','0');\n";
        $summary = $this->summary([
            ['i1', '111', 'a', 'S', 1786657762, 'نامحدود', '280000', '10', '30', 'active', null],
            ['i2', '111', 'b', 'S', 1786657762, 'بدون انقضا', '72000', '10', '0', 'active', null],
            ['i3', '111', 'c', 'S', 1786657762, 'حذف شده', '50000', '25', '60', 'active', null],
            ['i4', '111', 'd', 'S', 1786657762, null, '50000', '25', '60', 'active', null],
        ], $product);

        $this->assertSame(
            ['label' => 'نامحدود', 'services' => 1, 'volume_gb' => null, 'days' => 30, 'price' => 280000],
            $summary['plans']['نامحدود'],
            'the first row of a duplicated name, and 0 GB is unlimited even though the invoice said 10',
        );
        $this->assertNull($summary['plans']['بدون انقضا']['days'], '«بدون انقضا» has no duration to offer');
        $this->assertSame([25.0, 60], [$summary['plans']['حذف شده']['volume_gb'], $summary['plans']['حذف شده']['days']]);
        $this->assertCount(3, $summary['plans'], 'a nameless invoice offers nothing to map');
    }

    // ── telling the forks apart ─────────────────────────────────────────────

    public function test_two_foxima_markers_are_foxima_and_one_is_not(): void
    {
        $two = $this->build(users: [['111', 'f']], invoices: [], payments: [[1, '111', '', '1', 'cart to cart', 'paid']], foxima: true);
        $one = $this->build(users: [['111', 'f']], invoices: [], payments: [[1, '111', '', '1', 'cart to cart', 'paid']]);

        $this->assertSame('foxima', SourceDetector::detect(new SqlDump($two))['key']);
        $this->assertSame('mirza', SourceDetector::detect(new SqlDump($one))['key']);
    }

    /** @return array{0:Tenant,1:array<string,int>} */
    private function import(): array
    {
        $tenant = Tenant::create([
            'slug' => 'mzf', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:MZF', 'bot_username' => 'mzfbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://mzf.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $map = ['{emoji:gaming} گیمینگ' => ['panel_id' => $panel->id, 'location_id' => null]];
        $source = SourceDetector::detect(new SqlDump($this->path));

        return [$tenant, (new ShopImport($tenant, $source['source'], $source['key'], $map))->run()];
    }

    // ── building small dumps ────────────────────────────────────────────────

    /**
     * A Mirzabot-shaped dump from rows. `user` carries the fork's lone Foxima marker
     * (`hide_mini_app_instruction`), so every one of these is the fork that falls through to Mirza
     * unless `$foxima` adds a second witness.
     *
     * @param  list<array{0:string,1:?string}>  $users  [id, agent]
     * @param  list<array>  $invoices  [id_invoice, id_user, username, Service_location, time_sell, name_product,
     *                                 price_product, Volume, Service_time, Status, code_product]
     * @param  list<array>  $payments  [id, id_user, id_invoice, price, Payment_Method, payment_Status]
     */
    private function build(array $users, array $invoices, array $payments, string $extra = '', bool $foxima = false): string
    {
        $q = fn ($v) => $v === null ? 'NULL' : "'".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $v)."'";
        $tuples = fn (array $rows) => implode(',', array_map(fn ($r) => '('.implode(',', array_map($q, $r)).')', $rows));

        // One column per line, as mysqldump writes it — the only shape SqlDump reads a header from.
        $create = fn (string $table, array $columns) => "CREATE TABLE `{$table}` (\n"
            .implode(",\n", array_map(fn ($c) => "  `{$c}` varchar(500) DEFAULT NULL", $columns))."\n) ENGINE=InnoDB;\n";
        $insert = fn (string $table, array $rows) => $rows === [] ? '' : "INSERT INTO `{$table}` VALUES {$tuples($rows)};\n";

        $sql = $create('user', ['id', 'username', 'number', 'Balance', 'agent', 'affiliates', 'namecustom', 'register', 'hide_mini_app_instruction'])
            .$insert('user', array_map(fn ($u) => [$u[0], 'u'.$u[0], 'none', 0, $u[1], '0', 'none', '1685823703', null], $users))
            .$create('invoice', ['id_invoice', 'id_user', 'username', 'Service_location', 'time_sell', 'name_product', 'price_product', 'Volume', 'Service_time', 'Status', 'code_product', ...($foxima ? ['source_panel_code'] : [])])
            .$insert('invoice', array_map(fn ($i) => $foxima ? [...$i, null] : $i, $invoices))
            .$create('Payment_report', ['id', 'id_user', 'time', 'price', 'Payment_Method', 'payment_Status', 'id_invoice'])
            .$insert('Payment_report', array_map(fn ($p) => [$p[0], $p[1], '2026/08/14 01:19:25', $p[3], $p[4], $p[5], $p[2]], $payments));

        $file = tempnam(sys_get_temp_dir(), 'mzb').'.sql';
        file_put_contents($file, $sql.$extra);
        $this->built[] = $file;

        return $file;
    }

    /** @return array<string,array> MirzaSource::payments() keyed by ref. Rows are [id_invoice, id_user, method, state]. */
    private function payments(array $rows): array
    {
        $file = $this->build(
            users: [['1', 'f']],
            invoices: [],
            payments: array_map(fn ($ref, $r) => [$ref, $r[1], $r[0], '1000', $r[2], $r[3]], array_keys($rows), $rows),
        );

        return $this->keyed($this->source($file)->payments());
    }

    /** @return array<string,array> MirzaSource::services() keyed by ref */
    private function services(array $invoices): array
    {
        return $this->keyed($this->source($this->build(users: [['111', 'f']], invoices: $invoices, payments: []))->services());
    }

    /** @return array<string,array> MirzaSource::customers() keyed by ref */
    private function customers(array $users, array $invoices): array
    {
        // One payment row, so a dump of customers alone still has the two of three tables Mirza is told by.
        $file = $this->build(users: $users, invoices: $invoices, payments: [[1, '0', '', '1', 'cart to cart', 'paid']]);

        return $this->keyed($this->source($file)->customers());
    }

    private function summary(array $invoices, string $extra = ''): array
    {
        return $this->source($this->build(users: [['111', 'f']], invoices: $invoices, payments: [], extra: $extra))->summary();
    }

    private function source(string $file): MigrationSource
    {
        $detected = SourceDetector::detect(new SqlDump($file));
        $this->assertSame('mirza', $detected['key']);

        return $detected['source'];
    }

    private function keyed(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['ref']] = $row;
        }

        return $out;
    }

    /**
     * Import a built dump, every server named «S» mapped to one panel. Pass the tenant and panel back
     * in for the second run.
     *
     * @return array{0:Tenant,1:Panel}
     */
    private function importFile(string $file, ?Tenant $tenant = null, ?Panel $panel = null): array
    {
        $tenant ??= Tenant::create([
            'slug' => 'mzb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:MZB', 'bot_username' => 'mzbbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $panel ??= Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://mzb.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);

        (new ShopImport($tenant->fresh(), $this->source($file), 'mirza', ['S' => ['panel_id' => $panel->id, 'location_id' => null]]))->run();

        return [$tenant, $panel];
    }

    private function fixture(): string
    {
        $trialAt = time() - 86400 * 10;

        return <<<SQL
        CREATE TABLE `user` (
          `id` varchar(500) NOT NULL,
          `username` varchar(500) NOT NULL,
          `number` varchar(300) NOT NULL,
          `Balance` int NOT NULL,
          `agent` varchar(100) NOT NULL,
          `affiliates` varchar(100) NOT NULL,
          `namecustom` varchar(300) NOT NULL,
          `register` varchar(100) NOT NULL,
          `hide_mini_app_instruction` varchar(20) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `user` VALUES ('111','ali','none',0,'n','0','none','1685823703',NULL),('222','sara','none',0,'f','0','سارا','1685823800',NULL);
        CREATE TABLE `invoice` (
          `id_invoice` varchar(200) NOT NULL,
          `id_user` varchar(200) DEFAULT NULL,
          `username` varchar(200) DEFAULT NULL,
          `Service_location` varchar(200) DEFAULT NULL,
          `time_sell` varchar(200) DEFAULT NULL,
          `name_product` varchar(200) DEFAULT NULL,
          `price_product` varchar(200) DEFAULT NULL,
          `Volume` varchar(200) DEFAULT NULL,
          `Service_time` varchar(200) DEFAULT NULL,
          `user_info` text,
          `Status` varchar(200) DEFAULT NULL,
          `code_product` varchar(200) DEFAULT NULL,
          PRIMARY KEY (`id_invoice`)
        ) ENGINE=InnoDB;
        INSERT INTO `invoice` VALUES ('inv1','111','111_abc','{emoji:gaming} گیمینگ','1786657762','{emoji:nope} 10 گیگ','72000','10','30',NULL,'active',NULL),('inv2','222','222_trial','{emoji:gaming} گیمینگ','{$trialAt}','سرویس تست','0','50','1',NULL,'disabled','usertest');
        CREATE TABLE `Payment_report` (
          `id` int unsigned NOT NULL AUTO_INCREMENT,
          `id_user` varchar(200) DEFAULT NULL,
          `time` varchar(200) DEFAULT NULL,
          `price` varchar(200) DEFAULT NULL,
          `Payment_Method` varchar(400) DEFAULT NULL,
          `payment_Status` varchar(100) DEFAULT NULL,
          `id_invoice` varchar(1000) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `Payment_report` VALUES (1,'111','2026/08/14 01:19:25','72540','cart to cart','paid','card:6219861832601461|getconfigafterpay|111_abc'),(2,'111','2026/08/14 02:00:00','80533','cart to cart','paid','card:6219861832601461|0|0'),(3,'111','2026/09/14 02:00:00','50000','cart to cart','paid','getextenduser|111_abc%a09f'),(4,'111','2026/09/15 02:00:00','20000','low balance by admin','paid','');
        CREATE TABLE `product` (
          `id` int NOT NULL AUTO_INCREMENT,
          `code_product` varchar(200) DEFAULT NULL,
          `name_product` varchar(2000) DEFAULT NULL,
          `price_product` varchar(2000) DEFAULT NULL,
          `Volume_constraint` varchar(2000) DEFAULT NULL,
          `Service_time` varchar(200) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `product` VALUES (1,'02c8','{emoji:nope} 10 گیگ','72000','10','30');
        CREATE TABLE `bot_custom_emoji` (
          `id` int NOT NULL AUTO_INCREMENT,
          `emoji_name` varchar(100) DEFAULT NULL,
          `emoji_slug` varchar(100) DEFAULT NULL,
          `custom_emoji_id` varchar(100) DEFAULT NULL,
          `emoji_utf8` varchar(100) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `bot_custom_emoji` VALUES (1,'Gaming','gaming','5264946644318692070','🎮');
        SQL;
    }
}
