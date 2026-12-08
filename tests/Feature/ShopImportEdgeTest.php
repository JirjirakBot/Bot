<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\Migration\ShopImport;
use App\Support\JsonDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ArraySource;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The importer's rules, fed rows of any shape by a source that is only arrays.
 *
 * The bot-specific suites prove each dialect reads its own file; these prove the half that WRITES
 * keeps its promises on the rows those files rarely contain — a customer the import touched under an
 * older release, a balance that fell between exports, an account the panel has already answered for,
 * two customers who share a remark on two panels.
 */
class ShopImportEdgeTest extends TestCase
{
    use RefreshDatabase;

    private string $empty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empty = tempnam(sys_get_temp_dir(), 'arr').'.json';
        file_put_contents($this->empty, '{}');
    }

    protected function tearDown(): void
    {
        @unlink($this->empty);
        parent::tearDown();
    }

    // ── the wallet ──────────────────────────────────────────────────────

    /**
     * A customer imported by the release before the wallet was stamped already had the file's balance
     * moved onto them. Reading the missing stamp as «nothing moved» would credit it a second time.
     */
    public function test_a_customer_imported_before_the_stamp_existed_is_not_credited_twice(): void
    {
        [$tenant] = $this->shop();
        $legacy = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 111, 'first_name' => 'A']);
        $legacy->forceFill(['wallet_balance' => 50000, 'meta' => ['arr' => ['id' => '111']]])->save();

        $counts = $this->run_($tenant, customers: [$this->customer(111, wallet: 50000)]);

        $this->assertSame(50000, (int) $legacy->fresh()->wallet_balance);
        $this->assertSame(0, $counts['wallet_adjusted']);
        $this->assertSame(50000, $legacy->fresh()->meta['arr']['wallet'], 'and it is stamped now');
    }

    /** Spent in the old bot between exports, spent here too: the balance stops at zero, not below. */
    public function test_a_balance_that_fell_between_exports_never_goes_negative(): void
    {
        [$tenant] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111, wallet: 80000)]);

        $ali = BotUser::where('telegram_id', 111)->firstOrFail();
        $ali->forceFill(['wallet_balance' => 10000])->save();

        $this->run_($tenant->fresh(), customers: [$this->customer(111, wallet: 20000)]);

        $this->assertSame(0, (int) $ali->fresh()->wallet_balance);
        $moved = WalletTransaction::where('bot_user_id', $ali->id)->where('type', 'adjustment')->sole();
        $this->assertSame(-10000, (int) $moved->amount, 'the ledger says what actually moved, not what was asked');
    }

    /** The second row for the same person is not read as a change to the first one's balance. */
    public function test_a_duplicate_row_for_the_same_person_is_ignored(): void
    {
        [$tenant] = $this->shop();
        $counts = $this->run_($tenant, customers: [$this->customer(111, wallet: 50000), $this->customer(111, wallet: 999)]);

        $this->assertSame(1, $counts['users']);
        $this->assertSame(50000, (int) BotUser::where('telegram_id', 111)->value('wallet_balance'));
    }

    // ── bans and trials ─────────────────────────────────────────────────

    /** A ban arrives on a customer the import creates — never onto one who was already here. */
    public function test_a_ban_is_carried_only_onto_a_customer_the_import_creates(): void
    {
        [$tenant] = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 222, 'first_name' => 'S']);

        $this->run_($tenant, customers: [
            $this->customer(111, banned: true),
            $this->customer(222, banned: true),
        ]);

        $this->assertTrue((bool) BotUser::where('telegram_id', 111)->value('is_banned'));
        $this->assertFalse((bool) BotUser::where('telegram_id', 222)->value('is_banned'));
    }

    /** Trials taken here since are the truer record; the old bot's are not stamped over them. */
    public function test_old_trials_are_not_stamped_over_a_trial_taken_here(): void
    {
        [$tenant] = $this->shop();
        $here = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 111, 'first_name' => 'A']);
        $here->forceFill(['meta' => ['trials' => [['panel_id' => 5, 'at' => '2026-09-01T10:00:00+03:30']], 'trial_used' => true]])->save();

        $this->run_($tenant, customers: [$this->customer(111, trials: [1780000000, null, null])]);

        $this->assertSameIgnoringKeyOrder([['panel_id' => 5, 'at' => '2026-09-01T10:00:00+03:30']], $here->fresh()->meta['trials']);
    }

    public function test_undated_trials_arrive_as_undated_marks(): void
    {
        [$tenant] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111, trials: [null, 1780000000])]);

        $trials = BotUser::where('telegram_id', 111)->value('meta')['trials'];
        $this->assertCount(2, $trials);
        $this->assertNull($trials[0]['at']);
        $this->assertNotNull($trials[1]['at']);
    }

    // ── the services ────────────────────────────────────────────────────

    /**
     * Before the panel has answered for an account, a re-run with a corrected map moves it — that is
     * how a wrong first mapping is fixed. After, the panel's word (and the seller's moves) stand.
     */
    public function test_a_remap_moves_an_unsynced_account_but_not_a_synced_one(): void
    {
        [$tenant, $a] = $this->shop();
        $b = $this->panel($tenant, 'B');
        $services = [$this->service('1', 111, 'fresh', configs: ['vless://one']), $this->service('2', 111, 'synced', configs: ['vless://two'])];

        $this->run_($tenant, customers: [$this->customer(111)], services: $services, map: ['S' => $a->id]);
        Account::where('external_id', 'synced')->firstOrFail()->forceFill(['last_sync_at' => now(), 'configs' => ['vless://from-panel']])->save();

        $this->run_($tenant->fresh(), customers: [$this->customer(111)], services: [
            $this->service('1', 111, 'fresh', configs: null),
            $this->service('2', 111, 'synced', configs: null),
        ], map: ['S' => $b->id]);

        $fresh = Account::where('external_id', 'fresh')->firstOrFail();
        $this->assertSame($b->id, $fresh->panel_id, 'unsynced: the corrected map wins');
        $this->assertSame(['vless://one'], $fresh->configs, 'a file with no configs does not wipe the ones it had');

        $synced = Account::where('external_id', 'synced')->firstOrFail();
        $this->assertSame($a->id, $synced->panel_id, 'synced: the panel has answered, the account stays');
        $this->assertSame(['vless://from-panel'], $synced->configs);
    }

    /** Values a MySQL column cannot hold are clamped rather than refusing the row. */
    public function test_a_device_limit_or_volume_past_the_column_is_clamped(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [
            $this->service('1', 111, 'huge', ipLimit: 999999, volume: 5e12),
        ], map: ['S' => $panel->id]);

        $account = Account::where('external_id', 'huge')->firstOrFail();
        $this->assertSame(65535, (int) $account->ip_limit);
        $this->assertEquals(999999999, (float) $account->data_limit_gb);
    }

    /** A migrated service is bookkeeping for an account the shop already had, not a free delivery. */
    public function test_an_imported_zero_amount_service_is_not_a_free_delivery(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [
            $this->service('1', 111, 'gift', amount: 0),
            $this->service('2', 111, 'test', amount: 0, trial: true),
        ], map: ['S' => $panel->id]);

        $this->assertSame(0, Order::query()->freeFulfilments()->count());
        $this->assertSame(0, Order::query()->sales()->count());
    }

    // ── the money ───────────────────────────────────────────────────────

    /**
     * Two customers with the same remark on two panels. A payment naming the remark attaches to ITS
     * customer's service — keyed by the remark alone, the last one imported won for both.
     */
    public function test_a_payment_naming_a_remark_attaches_to_its_own_customers_service(): void
    {
        [$tenant, $a] = $this->shop();
        $b = $this->panel($tenant, 'B');

        $this->run_($tenant,
            customers: [$this->customer(111), $this->customer(222)],
            services: [$this->service('1', 111, 'same', server: 'S'), $this->service('2', 222, 'same', server: 'T')],
            payments: [$this->payment('p1', 111, service: 'same'), $this->payment('p2', 222, service: 'same')],
            map: ['S' => $a->id, 'T' => $b->id],
        );

        $ali = Account::where('panel_id', $a->id)->where('external_id', 'same')->firstOrFail();
        $sara = Account::where('panel_id', $b->id)->where('external_id', 'same')->firstOrFail();
        $this->assertSame($ali->order_id, Payment::whereJsonContains('payload->arr->payment', 'p1')->sole()->order_id);
        $this->assertSame($sara->order_id, Payment::whereJsonContains('payload->arr->payment', 'p2')->sole()->order_id);
    }

    /** A payment for a service imported on an EARLIER run finds that service's order. */
    public function test_a_payment_in_a_later_export_finds_the_service_an_earlier_run_imported(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [$this->service('1', 111, 'svc')], map: ['S' => $panel->id]);

        // Thursday's export: the service row is gone (deleted in the old bot), its payment is not.
        $this->run_($tenant->fresh(), customers: [$this->customer(111)], payments: [$this->payment('p1', 111, service: '1')], map: ['S' => $panel->id]);

        $this->assertSame(
            Account::where('external_id', 'svc')->value('order_id'),
            Payment::whereJsonContains('payload->arr->payment', 'p1')->sole()->order_id,
        );
        $this->assertSame(1, Order::count(), 'no stand-in order minted beside it');
    }

    // ── what the reviewer found ─────────────────────────────────────────

    /**
     * A service whose account fails after its order was written rolls both back — and the run must not
     * remember the order it just lost. Remembered, the purchase payment attached to a rolled-back id and
     * the sale vanished; now it mints its own order and the money stays counted.
     */
    public function test_a_service_that_fails_half_way_does_not_take_its_payment_with_it(): void
    {
        [$tenant, $panel] = $this->shop();
        $source = new ArraySource(new JsonDump($this->empty),
            [$this->customer(111)],
            [$this->service('1', 111, 'svc', amount: 90000)],
            [$this->payment('p1', 111, service: '1')],
        );

        // A location that does not exist: the order saves, the account's foreign key refuses.
        $counts = (new ShopImport($tenant, $source, 'arr', ['S' => ['panel_id' => $panel->id, 'location_id' => 999999]]))->run();

        $this->assertSame(1, $counts['rows_failed']);
        $this->assertSame(0, Order::whereJsonContains('meta->arr->service', '1')->count(), 'the service order rolled back');
        $payment = Payment::whereJsonContains('payload->arr->payment', 'p1')->sole();
        $this->assertNotNull(Order::find($payment->order_id), 'the payment sits on a real order');
        $this->assertSame(100000, (int) Order::query()->sales()->sum('amount'));
    }

    /** A payment naming another customer's service ref does not attach to that customer's order. */
    public function test_a_payment_never_attaches_to_another_customers_service_by_ref(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant,
            customers: [$this->customer(111), $this->customer(222)],
            services: [$this->service('9', 111, 'ali')],
            payments: [$this->payment('p1', 222, service: '9')],
            map: ['S' => $panel->id],
        );

        $order = Payment::whereJsonContains('payload->arr->payment', 'p1')->sole()->order;
        $this->assertSame(BotUser::where('telegram_id', 222)->value('id'), $order->bot_user_id);
        $this->assertNotSame(Account::where('external_id', 'ali')->value('order_id'), $order->id);
    }

    /** A test is a test on the account too, where the lifeline and the sweeps ask. */
    public function test_a_migrated_test_is_marked_on_the_account(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [$this->service('1', 111, 't', trial: true)], map: ['S' => $panel->id]);

        $this->assertTrue((bool) Account::where('external_id', 't')->value('meta')['trial']);
    }

    /** «How was your test?» is for a test this bot gave — not one migrated from another bot. */
    public function test_the_trial_cleanup_does_not_survey_a_migrated_test(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [
            array_merge($this->service('1', 111, 'old-test', trial: true), ['expires_at' => time() - 86400 * 30]),
        ], map: ['S' => $panel->id]);

        // A test this bot built, beside it, as the control: it IS surveyed.
        $own = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => BotUser::where('telegram_id', 111)->value('id'),
            'order_id' => Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => BotUser::where('telegram_id', 111)->value('id'),
                'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true]])->id,
            'panel_id' => $panel->id, 'external_id' => 'own-test', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'meta' => ['trial' => true],
        ]);

        $this->assertSame('expired', Account::where('external_id', 'old-test')->value('status'), 'a real candidate for the cleanup');

        // A panel that answers: one that refuses keeps the bot's own test for the next run
        // (Account::removeForSweep), and the survey is asked only once it really goes.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $surveyed = Feedback::pluck('account_ref')->all();
        $this->assertSame(['own-test'], $surveyed);
        $this->assertNull(Account::find($own->id));
    }

    /**
     * An expired account with no date is given «today» so the sync revisits it — which must not read
     * as having JUST lapsed: the lifeline would cut free configs.
     */
    public function test_an_undated_expired_import_is_not_a_fresh_lapse_for_the_sweeps(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->run_($tenant, customers: [$this->customer(111)], services: [
            array_merge($this->service('1', 111, 'gone'), ['status' => 'expired']),
            array_merge($this->service('2', 111, 'dated'), ['status' => 'expired', 'expires_at' => time() - 86400]),
        ], map: ['S' => $panel->id]);

        $gone = Account::where('external_id', 'gone')->firstOrFail();
        $this->assertNotNull($gone->expires_at);
        $this->assertTrue((bool) $gone->meta['emergency_offered']);

        // A real expiry date is a real lapse, and is left to the sweeps as any other.
        $dated = Account::where('external_id', 'dated')->firstOrFail();
        $this->assertArrayNotHasKey('emergency_offered', $dated->meta ?? []);
    }

    /** The source's own «has made a purchase» outranks the inference, both ways. */
    public function test_the_sources_word_on_a_purchase_settles_the_referral(): void
    {
        [$tenant, $panel] = $this->shop();
        $referrer = $this->customer(100);
        $said = fn (int $id, ?bool $bought) => ['referred_by' => 100] + ($bought === null ? [] : ['bought' => $bought]) + $this->customer($id);

        $this->run_($tenant,
            customers: [$referrer, $said(1, false), $said(2, true), $said(3, null)],
            // 1 holds a service (a free exempt one, say) but the source says no purchase; 3 is inferred.
            services: [$this->service('a', 1, 'free-one', amount: 0), $this->service('c', 3, 'paid-one')],
            map: ['S' => $panel->id],
        );

        $flag = fn (int $id) => (bool) (BotUser::where('telegram_id', $id)->value('meta')['referral_rewarded'] ?? false);
        $this->assertFalse($flag(1));
        $this->assertTrue($flag(2));
        $this->assertTrue($flag(3));
    }

    /** A customer the older release stamped, whose balance here disagrees with the file, is reported. */
    public function test_a_legacy_customer_whose_balance_disagrees_is_reported_not_guessed(): void
    {
        [$tenant] = $this->shop();
        $legacy = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 111, 'first_name' => 'A']);
        $legacy->forceFill(['wallet_balance' => 0, 'meta' => ['arr' => ['id' => '111']]])->save();

        $counts = $this->run_($tenant, customers: [$this->customer(111, wallet: 70000)]);

        $this->assertSame(1, $counts['wallet_unverified']);
        $this->assertSame(0, (int) $legacy->fresh()->wallet_balance, 'reported, not credited on a guess');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string,int> */
    private function run_(Tenant $tenant, array $customers = [], array $services = [], array $payments = [], array $map = []): array
    {
        $source = new ArraySource(new JsonDump($this->empty), $customers, $services, $payments);

        return (new ShopImport($tenant, $source, 'arr', array_map(
            fn (int $panelId) => ['panel_id' => $panelId, 'location_id' => null],
            $map,
        )))->run();
    }

    private function customer(int $id, int $wallet = 0, bool $banned = false, array $trials = []): array
    {
        return [
            'ref' => (string) $id, 'telegram_id' => $id, 'name' => null, 'username' => null, 'phone' => null,
            'wallet' => $wallet, 'joined_at' => null, 'referred_by' => null, 'is_agent' => false,
            'banned' => $banned, 'trials' => $trials,
        ];
    }

    private function service(string $ref, int $user, string $remark, string $server = 'S', ?array $configs = null,
        ?int $ipLimit = null, ?float $volume = 10, int $amount = 100000, bool $trial = false): array
    {
        return [
            'ref' => $ref, 'telegram_id' => $user, 'server' => $server, 'plan' => null, 'remark' => $remark,
            'volume_gb' => $volume, 'ip_limit' => $ipLimit, 'expires_at' => null, 'created_at' => null,
            'amount' => $amount, 'configs' => $configs, 'status' => null, 'trial' => $trial, 'extra' => [],
        ];
    }

    private function payment(string $ref, int $user, ?string $service = null): array
    {
        return [
            'ref' => $ref, 'telegram_id' => $user, 'service_ref' => $service, 'amount' => 100000, 'at' => null,
            'status' => 'confirmed', 'rail' => 'card', 'kind' => 'new', 'wallet_load' => false, 'extra' => [],
        ];
    }

    /** @return array{0:Tenant,1:Panel} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'edge', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:EDGE', 'bot_username' => 'edgebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);

        return [$tenant, $this->panel($tenant, 'A')];
    }

    private function panel(Tenant $tenant, string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'https://'.strtolower($name).'.test', 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);
    }
}
