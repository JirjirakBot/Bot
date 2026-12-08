<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\MigrationScreen;
use App\Jobs\ShopImportJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Services\Migration\WizSkySource;
use App\Support\BackupArchive;
use App\Support\BackupFile;
use App\Support\JsonDump;
use App\Support\SqlDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use ZipArchive;

/**
 * Migrating a WizSky shop — the one source whose backup is a JSON document, not a mysqldump.
 *
 * The fixture is a miniature of the real 11 MB backup, carrying each of its shapes: a panel WizSky
 * has since deleted, a plan it has since deleted (recoverable only from a renewal's snapshot), a
 * subscription link with the panel's address glued in front, a test, a sign-up bonus the ledger never
 * logged, a receipt still waiting for approval, an old-era `pending` that means done, an admin credit
 * that is not revenue and a card-receipt credit that is.
 */
class WizSkyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'sky').'.json';
        file_put_contents($this->path, json_encode($this->fixture(), JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    // ── telling it apart ────────────────────────────────────────────────

    public function test_a_wizsky_backup_is_recognised_by_its_bytes_whatever_its_name(): void
    {
        $renamed = tempnam(sys_get_temp_dir(), 'sky').'.sql';
        // With a BOM, the way a Windows editor saves it.
        file_put_contents($renamed, "\xEF\xBB\xBF".file_get_contents($this->path));

        $dump = BackupFile::open($renamed);
        $this->assertInstanceOf(JsonDump::class, $dump);
        $this->assertSame('wizsky', SourceDetector::detect($dump)['key']);

        @unlink($renamed);
    }

    public function test_a_json_that_is_not_wizsky_is_not_claimed_and_sql_is_not_read_as_json(): void
    {
        $other = tempnam(sys_get_temp_dir(), 'x').'.json';
        file_put_contents($other, json_encode(['users' => [['id' => 1]]]));
        $this->assertNull(SourceDetector::detect(BackupFile::open($other)));

        file_put_contents($other, "INSERT INTO `users` (`id`, `userid`) VALUES ('1', '5');\nINSERT INTO `pays` (`id`) VALUES ('1');\n");
        $this->assertInstanceOf(SqlDump::class, BackupFile::open($other));
        $this->assertSame('wizwiz', SourceDetector::detect(BackupFile::open($other))['key']);

        @unlink($other);
    }

    /**
     * Zipped, the JSON is found — but a `.sql` beside it always wins, because the source tree beside a
     * Foxima dump is full of JSON (`package-lock.json`) that can outweigh a young shop's database.
     */
    public function test_a_zip_yields_its_json_but_prefers_a_dump_over_a_lockfile(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'skyz').'.zip';
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('auto_backup_full.json', file_get_contents($this->path));
        $archive->close();

        $out = BackupArchive::sqlWithin($zip);
        $this->assertStringEndsWith('.json', $out);
        $this->assertSame('wizsky', SourceDetector::detect(BackupFile::open($out))['key']);
        @unlink($out);

        $zip = tempnam(sys_get_temp_dir(), 'skyz').'.zip';
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('bot/package-lock.json', str_repeat('{"a":1}', 5000));
        $archive->addFromString('db.sql', "INSERT INTO `users` (`id`) VALUES ('1');\n");
        $archive->close();

        $out = BackupArchive::sqlWithin($zip);
        $this->assertStringEndsWith('.sql', $out);
        @unlink($out);
    }

    // ── what the seller is shown ────────────────────────────────────────

    public function test_the_summary_names_live_panels_and_describes_deleted_ones_by_their_host(): void
    {
        $summary = $this->source()->summary();

        $this->assertSame(['customers' => 3, 'wallet' => 4, 'services' => 4, 'payments' => 7], $summary['counts']);

        $this->assertSame('Location Germany 🇩🇪', $summary['servers']['22']['label']);
        $this->assertSame(3, $summary['servers']['22']['services']);
        $this->assertContains('de.example.com', $summary['servers']['22']['hosts']);
        $this->assertSame('سرور 10 (حذف‌شده) · sub.jet.example.com', $summary['servers']['10']['label']);
    }

    /** A plan deleted from WizSky is rebuilt from the copy a receipt renewal kept of it. */
    public function test_a_deleted_plan_is_recovered_from_a_renewal_snapshot_and_tests_are_not_plans(): void
    {
        $plans = $this->source()->summary()['plans'];

        $this->assertEqualsCanonicalizing(['305', '177', '400'], array_map('strval', array_keys($plans)));
        $this->assertSame('10 گیگ | یکماهه', $plans['177']['label']);
        $this->assertEquals(10, $plans['177']['volume_gb']);
        $this->assertSame(30, $plans['177']['days']);
    }

    // ── the import ──────────────────────────────────────────────────────

    public function test_customers_arrive_with_balance_phone_referrer_ban_and_the_tests_they_took(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $ali = BotUser::where('telegram_id', 111)->firstOrFail();
        $this->assertSame(70000, (int) $ali->wallet_balance);
        $this->assertSame('09120000000', $ali->phone);
        $this->assertSame('2026-01-10', $ali->created_at->format('Y-m-d'));
        // One test taken there — no second free one here.
        $this->assertTrue((bool) $ali->meta['trial_used']);
        $this->assertCount(1, $ali->meta['trials']);
        $this->assertStringStartsWith('2026-06-01', $ali->meta['trials'][0]['at']);

        $sara = BotUser::where('telegram_id', 222)->firstOrFail();
        // The unlogged sign-up bonus: the profile is the authority on the balance, not the ledger.
        $this->assertSame(5000, (int) $sara->wallet_balance);
        $this->assertSame($ali->id, $sara->referrer_id);
        // She already bought in WizSky, so Ali's reward for her was already paid there.
        $this->assertTrue((bool) ($sara->meta['referral_rewarded'] ?? false));

        $this->assertTrue((bool) BotUser::where('telegram_id', 333)->value('is_banned'));
    }

    public function test_the_wallet_ledger_is_typed_and_its_balance_is_anchored_at_the_end(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $row = fn (string $ref) => WalletTransaction::whereJsonContains('meta->wizsky->id', $ref)->firstOrFail();

        $this->assertSame('adjustment', $row('2')->type, 'an admin credit is not a top-up the shop was paid for');
        $this->assertSame(50000, (int) $row('2')->balance_after);
        $this->assertSame('purchase', $row('4')->type);
        $this->assertSame(-5000, (int) $row('4')->amount);
        $this->assertSame(45000, (int) $row('4')->balance_after);
        $this->assertSame('commission', $row('7')->type);
        $this->assertSame(70000, (int) $row('7')->balance_after, 'the last row ends on the balance the profile holds');
        $this->assertSame('topup', $row('8')->type);
        $this->assertSame(4, WalletTransaction::count());
    }

    public function test_a_service_arrives_on_its_panel_with_a_repaired_link_and_the_plans_size(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $live = Account::where('external_id', 'ali-20')->firstOrFail();
        $this->assertSame($de->id, $live->panel_id);
        $this->assertSame('https://sub.de.example.com/sub/abc', $live->subscription_url);
        $this->assertEquals(20, $live->data_limit_gb);
        $this->assertNull($live->ip_limit, '«connections: 1» is every plan\'s default, not a device limit');
        $this->assertNull($live->expires_at, 'WizSky records no expiry; the panel sync fills it');
        $this->assertSame('active', $live->status);
        $this->assertFalse($live->builtByBot(), 'never deleted from the seller\'s panel by the purge');

        $duo = Account::where('external_id', 'sara-duo')->firstOrFail();
        $this->assertSame($jet->id, $duo->panel_id);
        $this->assertSame(2, (int) $duo->ip_limit);
        $this->assertEquals(50, $duo->data_limit_gb);
    }

    /**
     * A test that has already run out is not a service anybody has: it is left behind and counted, and
     * the test itself still arrives on the customer — no second free one. A test still running arrives
     * dated, and marked as a test on the order and the account so nothing treats it as a sale.
     */
    public function test_a_spent_test_stays_behind_and_a_running_one_arrives_as_a_test(): void
    {
        $document = $this->fixture();
        $document['user_services']['111'][] = [
            'id' => 5, 'user_telegram_id' => 111, 'openvpn_username' => 'test-now', 'panel_id' => 22,
            'sub_url' => null, 'purchase_date' => date('Y-m-d'), 'plan_id' => null, 'plan_name' => 'تست',
            'price_at_purchase' => 0, 'is_test' => true, 'is_admin_created' => false, 'is_active_in_panel' => true,
            'panel_status' => 'active', 'initial_specs' => ['data' => 0.1953125, 'days' => 1, 'connections' => 1],
        ];
        file_put_contents($this->path, json_encode($document, JSON_UNESCAPED_UNICODE));

        [$tenant, $de, $jet] = $this->shop();
        $counts = $this->import($tenant, $de, $jet);

        $this->assertSame(0, Account::where('external_id', 'test-ali')->count(), 'the June test is long over');
        $this->assertSame(1, $counts['services_undelivered']);
        $this->assertTrue((bool) BotUser::where('telegram_id', 111)->value('meta')['trial_used']);

        $running = Account::where('external_id', 'test-now')->firstOrFail();
        $this->assertSame('active', $running->status);
        $this->assertTrue($running->expires_at->isFuture());
        $this->assertTrue((bool) $running->meta['trial']);
        $this->assertTrue((bool) $running->order->meta['trial']);
        $this->assertEquals(0.195, round((float) $running->data_limit_gb, 3));
        $this->assertSame(0, (int) Order::query()->sales()->where('id', $running->order_id)->count());
    }

    /**
     * An account WizSky last saw switched off is imported expired — and given a date, because the
     * sync only sweeps an expired account whose expiry is within the last month: undated, it would
     * read «منقضی» forever even after the seller renewed it on the panel.
     */
    public function test_an_inactive_service_is_expired_with_a_date_the_sync_will_revisit(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $old = Account::where('external_id', 'ali-old')->firstOrFail();
        $this->assertSame('expired', $old->status);
        $this->assertNotNull($old->expires_at);
        $this->assertEquals(10, $old->data_limit_gb, 'sized from the recovered plan');
    }

    /**
     * What WizSky last saw on the panel is honoured, not only its `is_active_in_panel` boolean.
     *
     * `panel_status` carries the panel's own word. A service it saw expired, out of traffic or switched
     * off is imported as that — not as a live service with no end date — and one it saw deleted is not
     * imported at all, as Mirza's remove* states are not: importing it puts a config in «سرویس‌های من»
     * that no panel has.
     */
    public function test_the_panel_status_wizsky_last_saw_is_honoured(): void
    {
        $document = $this->fixture();
        foreach (['expired' => 'sky-exp', 'limited' => 'sky-lim', 'disabled' => 'sky-off', 'deleted' => 'sky-gone', 'on_hold' => 'sky-hold'] as $state => $remark) {
            $document['user_services']['222'][] = [
                'id' => 100 + count($document['user_services']['222']), 'user_telegram_id' => 222,
                'openvpn_username' => $remark, 'panel_id' => 22, 'sub_url' => null, 'purchase_date' => '2026-07-10',
                'plan_id' => 305, 'plan_name' => '20 گیگ', 'price_at_purchase' => 0, 'is_test' => false,
                'initial_specs' => null, 'is_admin_created' => false, 'is_active_in_panel' => true,
                'panel_status' => $state, 'source_type' => 'personal_panel',
            ];
        }
        file_put_contents($this->path, json_encode($document, JSON_UNESCAPED_UNICODE));

        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $this->assertSame('expired', Account::where('external_id', 'sky-exp')->value('status'));
        $this->assertSame('limited', Account::where('external_id', 'sky-lim')->value('status'));
        $this->assertSame('disabled', Account::where('external_id', 'sky-off')->value('status'));
        $this->assertSame(0, Account::where('external_id', 'sky-gone')->count(), 'deleted on the panel is not a service');
        $this->assertSame('active', Account::where('external_id', 'sky-hold')->value('status'), 'on hold is live, waiting to start');
    }

    /**
     * A live service with no known end date is imported as live — hiding a working service from its
     * owner on no evidence would be worse — but never SILENTLY «active, unlimited»: it is marked as
     * awaiting the panel's confirmation, which the first sync that reads it clears. On production many
     * such imports were services no panel had; the mark is what lets the sync (and the seller) tell
     * «never confirmed» from «in use».
     */
    public function test_a_live_service_with_no_known_expiry_awaits_the_panels_confirmation(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $live = Account::where('external_id', 'ali-20')->firstOrFail();
        $this->assertSame('active', $live->status);
        $this->assertNull($live->expires_at);
        $this->assertTrue((bool) ($live->meta['unverified_import'] ?? false), 'an unconfirmed import must say so');

        $old = Account::where('external_id', 'ali-old')->firstOrFail();
        $this->assertArrayNotHasKey('unverified_import', $old->meta ?? [], 'an expired one is not claiming to be live');
    }

    public function test_payments_attach_to_what_they_bought_and_revenue_equals_the_ledger(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);

        $payment = fn (string $ref) => Payment::whereJsonContains('payload->wizsky->payment', $ref)->firstOrFail();

        // A purchase pairs with its service, and the service's order carries what was PAID.
        $live = Account::where('external_id', 'ali-20')->firstOrFail();
        $this->assertSame($live->order_id, $payment('1')->order_id);
        $this->assertSame(160000, (int) $live->order->amount);

        // The old-era `pending` receipt is a sale; the one still «در انتظار» was never approved.
        $duo = Account::where('external_id', 'sara-duo')->firstOrFail();
        $this->assertSame('confirmed', $payment('6')->status);
        $this->assertSame($duo->order_id, $payment('6')->order_id);
        $this->assertSame('expired', $payment('5')->status);
        $this->assertSame('canceled', $payment('5')->order->status);

        // A renewal is money of its own, not folded into the service it renewed.
        $this->assertSame('renew', $payment('3')->order->type);
        $this->assertNotSame(Account::where('external_id', 'ali-old')->value('order_id'), $payment('3')->order_id);
        // …and the service it renewed, with no purchase of its own in the ledger, carries none.
        $this->assertSame(0, (int) Account::where('external_id', 'ali-old')->firstOrFail()->order->amount);

        // A card-receipt credit is revenue-less wallet money; an admin credit is no payment at all.
        $this->assertTrue((bool) $payment('8')->order->meta['wallet_topup']);
        $this->assertSame(0, Payment::whereJsonContains('payload->wizsky->payment', '2')->count());
        // Free rows (a test) are not payments.
        $this->assertSame(0, Payment::whereJsonContains('payload->wizsky->payment', '9')->count());

        // Every toman the ledger took for a sale, once: 160k + 250k + 150k renewal + 5k wallet
        // purchase + 45k custom build whose service is gone.
        $this->assertSame(610000, (int) Order::query()->sales()->sum('amount'));
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        [$tenant, $de, $jet] = $this->shop();
        $this->import($tenant, $de, $jet);
        $before = [BotUser::count(), Order::count(), Account::count(), Payment::count(), WalletTransaction::count(),
            (int) Order::query()->sales()->sum('amount'), (int) BotUser::sum('wallet_balance')];

        $this->import($tenant->fresh(), $de, $jet);

        $this->assertSame($before, [BotUser::count(), Order::count(), Account::count(), Payment::count(), WalletTransaction::count(),
            (int) Order::query()->sales()->sum('amount'), (int) BotUser::sum('wallet_balance')]);
    }

    /**
     * Every source the detector knows marks its accounts as adopted. The list in Account used to be a
     * copy, and a source missing from the copy had its migrated services deleted from the seller's own
     * panel by the purge, fourteen days after they lapsed.
     */
    public function test_every_migration_source_protects_its_accounts_from_panel_deletion(): void
    {
        foreach (array_keys(SourceDetector::SOURCES) as $key) {
            $account = new Account(['meta' => [$key => ['service' => '1']]]);
            $this->assertFalse($account->builtByBot(), "{$key} accounts must never be deleted from the panel");
        }
    }

    // ── the screen ──────────────────────────────────────────────────────

    /** WizSky keeps its panels' addresses, so a panel of the seller's on the same host is pre-mapped. */
    public function test_servers_and_plans_the_seller_already_has_are_mapped_before_they_are_asked(): void
    {
        [$tenant, $de] = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'is_visible' => true]);
        $twin = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => ' 20  گیگ ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 160000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        $upload = tempnam(sys_get_temp_dir(), 'sky').'.json';
        copy($this->path, $upload);

        $this->onScreen(MigrationScreen::class, 'analyse', $this->uploadContext($tenant), $tenant, $upload);

        $wizard = $admin->fresh()->meta['migration_wizard'];
        $this->assertSame('wizsky', $wizard['source']);
        $this->assertSame($de->id, $wizard['map']['22']['panel_id']);
        $this->assertTrue($wizard['map']['22']['auto']);
        $this->assertArrayNotHasKey('10', $wizard['map'], 'a host nobody has here is left for the seller');

        // A plan the seller rebuilt under the same name is mapped too; the others are left to ask.
        $this->assertSame($twin->id, $wizard['planmap']['305']['plan_id']);
        $this->assertArrayNotHasKey('400', $wizard['planmap']);

        @unlink($upload);
    }

    /** Two panels on one host is the seller's question; a pre-filled guess would be worse than none. */
    public function test_an_ambiguous_host_or_plan_name_is_left_for_the_seller(): void
    {
        [$tenant] = $this->shop();
        Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'DE-2', 'base_url' => 'https://x.test',
            'sub_url_base' => 'https://de.example.com/sub', 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'is_visible' => true]);
        foreach (['20 گیگ', '20 گیگ'] as $name) {
            Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
                'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
                'price_retail' => 1, 'visibility' => 'public', 'is_active' => true,
            ]);
        }

        $wizard = $this->analyse($tenant);

        $this->assertArrayNotHasKey('22', $wizard['map'], 'de.example.com is both panels\' host');
        $this->assertArrayNotHasKey('305', $wizard['planmap'], 'two plans share the name');
    }

    /**
     * One name sold at two sizes is two products: neither is pointed at the single plan of that name
     * here. The same name at the same size is one product sold twice, and both map.
     */
    public function test_a_name_sold_at_two_sizes_is_asked_not_mapped(): void
    {
        [$tenant] = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'is_visible' => true]);
        $twin = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '20 گیگ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 1, 'visibility' => 'public', 'is_active' => true,
        ]);

        $wizard = fn (array $plan) => $this->onScreenRaw(MigrationScreen::class, 'suggestPlanMap',
            new BotContext($this->uploadContext($tenant), $tenant), [
                '305' => ['label' => '20 گیگ', 'volume_gb' => 20.0, 'days' => 30],
                '306' => $plan,
            ]);

        $this->assertSame([], $wizard(['label' => '20 گیگ', 'volume_gb' => 40.0, 'days' => 30]));
        $this->assertSame(['305', '306'], array_map('strval', array_keys(
            $wizard(['label' => '20 گیگ', 'volume_gb' => 20.0, 'days' => 30]),
        )));
        $this->assertSame($twin->id, $wizard(['label' => '20 گیگ', 'volume_gb' => 20.0, 'days' => 30])['306']['plan_id']);
    }

    /** A queued import's file is marked fresh, so the purge's age sweep cannot take it before the job runs. */
    public function test_start_marks_the_file_fresh_for_the_purge(): void
    {
        Queue::fake();
        [$tenant, $de] = $this->shop();
        $wizard = $this->analyse($tenant);
        $this->setMap($tenant, ['22' => ['panel_id' => $de->id, 'location_id' => null]]);
        touch($wizard['path'], time() - 5 * 86400);
        clearstatcache();

        $this->onScreen(MigrationScreen::class, 'start', $this->callbackContext(), $tenant);
        clearstatcache();

        $this->assertGreaterThan(time() - 60, filemtime($wizard['path']));
        @unlink($wizard['path']);
    }

    /** A second upload replaces the first session and deletes the first file, which nothing points at any more. */
    public function test_a_second_upload_deletes_the_first_one(): void
    {
        [$tenant] = $this->shop();
        $first = $this->analyse($tenant)['path'];
        $this->assertFileExists($first);

        $second = $this->analyse($tenant, fresh: false)['path'];

        $this->assertFileDoesNotExist($first);
        $this->assertFileExists($second);
        @unlink($second);
    }

    /** A truncated upload is refused with its reason, and deleted — not left holding a customer list. */
    public function test_a_broken_upload_is_refused_and_deleted(): void
    {
        [$tenant] = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);
        $upload = tempnam(sys_get_temp_dir(), 'sky').'.json';
        file_put_contents($upload, '{"user_profiles": {"1": ');

        $bot = $this->uploadContext($tenant);
        $this->onScreen(MigrationScreen::class, 'analyse', $bot, $tenant, $upload);

        $this->assertFileDoesNotExist($upload);
        $this->assertArrayNotHasKey('migration_wizard', $admin->fresh()->meta ?? []);
        $sent = collect($bot->getRequestHistory())->map(fn ($r) => isset($r['request']) ? TelegramRequests::raw($r['request']) : '')->implode(' ');
        $this->assertStringContainsString('JSON', urldecode($sent));
    }

    /**
     * A migration already running holds the job's unique lock, and a dispatch it refuses is dropped in
     * silence. «شروع انتقال» asks first — so the admin hears it and keeps their session.
     */
    public function test_start_refuses_while_a_migration_is_running_and_keeps_the_session(): void
    {
        Queue::fake();
        [$tenant, $de] = $this->shop();
        $wizard = $this->analyse($tenant);
        $this->setMap($tenant, ['22' => ['panel_id' => $de->id, 'location_id' => null], '10' => ['skip' => true]]);

        // The lock exactly as ShouldBeUnique takes it: dispatching the job acquires it.
        ShopImportJob::dispatch($tenant->id, $wizard['path'], 'wizsky', [], 900);
        Queue::assertPushed(ShopImportJob::class, 1);

        $this->onScreen(MigrationScreen::class, 'start', $this->callbackContext(), $tenant);

        Queue::assertPushed(ShopImportJob::class, 1);
        $this->assertArrayHasKey('migration_wizard', BotUser::where('telegram_id', 900)->value('meta'));
        @unlink($wizard['path']);
    }

    public function test_start_queues_the_job_with_the_skipped_servers_and_clears_the_session(): void
    {
        Queue::fake();
        [$tenant, $de] = $this->shop();
        $wizard = $this->analyse($tenant);
        $this->setMap($tenant, ['22' => ['panel_id' => $de->id, 'location_id' => null], '10' => ['skip' => true]]);

        $this->onScreen(MigrationScreen::class, 'start', $this->callbackContext(), $tenant);

        Queue::assertPushed(ShopImportJob::class, fn (ShopImportJob $job) => $job->sourceKey === 'wizsky'
            && isset($job->serverMap['22']['panel_id'])
            && ($job->serverMap['10']['skip'] ?? false) === true);
        $this->assertArrayNotHasKey('migration_wizard', BotUser::where('telegram_id', 900)->value('meta') ?? []);
        @unlink($wizard['path']);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Run the upload analysis as admin 900 and return the wizard it left. */
    private function analyse(Tenant $tenant, bool $fresh = true): array
    {
        $admin = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 900], ['first_name' => 'A']);
        $admin->update(['meta' => array_merge($fresh ? [] : ($admin->fresh()->meta ?? []), ['awaiting' => 'migrationfile'])]);

        $upload = tempnam(sys_get_temp_dir(), 'sky').'.json';
        copy($this->path, $upload);
        $this->onScreen(MigrationScreen::class, 'analyse', $this->uploadContext($tenant), $tenant, $upload);

        return $admin->fresh()->meta['migration_wizard'];
    }

    private function setMap(Tenant $tenant, array $map): void
    {
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 900)->firstOrFail();
        $meta = $admin->meta;
        $meta['migration_wizard']['map'] = $map;
        $admin->update(['meta' => $meta]);
    }

    /** A fake bot whose current update is admin 900 tapping a button on the bot's own message. */
    private function callbackContext(int $telegramId = 900): Nutgram
    {
        $bot = Nutgram::fake();
        $bot->processUpdate((new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => random_int(1, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'wzstart',
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $telegramId, 'type' => 'private'],
                    'from' => ['id' => $telegramId, 'is_bot' => true, 'first_name' => 'Bot'],
                ],
            ],
        ], Update::class));

        return $bot;
    }

    private function source(): WizSkySource
    {
        return new WizSkySource(BackupFile::open($this->path));
    }

    private function import(Tenant $tenant, Panel $de, Panel $jet): array
    {
        return (new ShopImport($tenant, $this->source(), 'wizsky', [
            '22' => ['panel_id' => $de->id, 'location_id' => null],
            '10' => ['panel_id' => $jet->id, 'location_id' => null],
        ]))->run();
    }

    /** @return array{0:Tenant,1:Panel,2:Panel} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'sky', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SKY', 'bot_username' => 'skybot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $de = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'DE',
            'base_url' => 'https://de.example.com:8000', 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);
        $jet = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'JET',
            'base_url' => 'https://other.test', 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $de, $jet];
    }

    private function uploadContext(Tenant $tenant, int $telegramId = 900): Nutgram
    {
        $bot = Nutgram::fake();
        $bot->processUpdate((new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 77, 'date' => 1000,
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'document' => ['file_id' => 'f1', 'file_unique_id' => 'u1', 'file_name' => 'backup.json', 'file_size' => 1024],
            ],
        ], Update::class));

        return $bot;
    }

    private function fixture(): array
    {
        $service = fn (array $over) => $over + [
            'sub_url' => null, 'plan_name' => null, 'plan_id' => null, 'price_at_purchase' => 0,
            'is_test' => false, 'initial_specs' => null, 'is_admin_created' => false,
            'is_active_in_panel' => true, 'panel_status' => 'active', 'source_type' => 'personal_panel',
        ];
        $profile = fn (array $over) => $over + [
            'balance' => 0, 'is_banned' => false, 'test_account_uses' => 0, 'ban_expiry_timestamp' => null,
            'phone_number' => null, 'created_at' => '2026-01-10T08:00:00.123456+00:00', 'referrer_id' => null,
            'reseller_status' => null,
        ];
        $tx = fn (array $over) => $over + [
            'is_exempt' => false, 'authority' => null, 'ref_id' => null, 'gift_code_data' => null,
        ];

        return [
            'panels' => [
                ['id' => 22, 'friendly_name' => 'Location Germany 🇩🇪', 'protocol' => 'https', 'ip' => 'de.example.com',
                    'port' => 8000, 'username' => 'admin', 'password' => 'secret', 'panel_type' => 'pasarguard'],
            ],
            'plans' => [
                ['id' => 305, 'name' => '20 گیگ', 'data' => 20, 'days' => 30, 'connections' => 1, 'price' => 160000, 'data_unit' => 'GB', 'panel_id' => 22],
                ['id' => 400, 'name' => 'دو کاربر', 'data' => 50, 'days' => 30, 'connections' => 2, 'price' => 250000, 'data_unit' => 'GB', 'panel_id' => 22],
            ],
            'user_profiles' => [
                '111' => $profile(['telegram_id' => 111, 'balance' => 70000, 'phone_number' => '09120000000', 'test_account_uses' => 1]),
                '222' => $profile(['telegram_id' => 222, 'balance' => 5000, 'referrer_id' => 111]),
                '333' => $profile(['telegram_id' => 333, 'balance' => 100000, 'is_banned' => true]),
            ],
            'user_services' => [
                '111' => [
                    $service(['id' => 1, 'user_telegram_id' => 111, 'openvpn_username' => 'ali-20', 'panel_id' => 22,
                        'sub_url' => 'https://panel.de.example.com:2096https://sub.de.example.com/sub/abc',
                        'purchase_date' => '2026-07-01', 'plan_id' => 305, 'plan_name' => '20 گیگ', 'price_at_purchase' => 160000]),
                    $service(['id' => 2, 'user_telegram_id' => 111, 'openvpn_username' => 'test-ali', 'panel_id' => 22,
                        'purchase_date' => '2026-06-01', 'is_test' => true, 'plan_name' => 'تست',
                        'initial_specs' => ['data' => 0.1953125, 'days' => 1, 'connections' => 1, 'expiry_unit' => null]]),
                    $service(['id' => 3, 'user_telegram_id' => 111, 'openvpn_username' => 'ali-old', 'panel_id' => 22,
                        'purchase_date' => '2026-05-01', 'plan_id' => 177, 'plan_name' => '10 گیگ | یکماهه',
                        'price_at_purchase' => 150000, 'is_active_in_panel' => false]),
                ],
                '222' => [
                    $service(['id' => 4, 'user_telegram_id' => 222, 'openvpn_username' => 'sara-duo', 'panel_id' => 10,
                        'sub_url' => 'https://sub.jet.example.com/sub/x', 'purchase_date' => '2026-07-10',
                        'plan_id' => 400, 'plan_name' => 'دو کاربر', 'price_at_purchase' => 250000]),
                ],
            ],
            'transactions' => [
                $tx(['id' => 1, 'user_telegram_id' => 111, 'amount' => 160000, 'transaction_type' => 'purchase', 'status' => 'completed',
                    'description' => 'خرید موفق پلن «20 گیگ» با فیش', 'created_at' => '2026-07-01T10:00:00+00:00',
                    'authority' => 'p_111_1', 'gift_code_data' => ['plan_id' => 305, 'custom_username' => null]]),
                $tx(['id' => 2, 'user_telegram_id' => 111, 'amount' => 50000, 'transaction_type' => 'credit', 'status' => 'pending',
                    'description' => 'شارژ کیف پول توسط ادمین 900', 'created_at' => '2026-07-02T10:00:00+00:00']),
                $tx(['id' => 3, 'user_telegram_id' => 111, 'amount' => 150000, 'transaction_type' => 'renewal', 'status' => 'completed',
                    'description' => 'در انتظار تایید فیش تمدید سرویس', 'created_at' => '2026-07-03T10:00:00+00:00',
                    'authority' => 'r_111_1', 'gift_code_data' => ['service_id' => 3, 'renewal_details' => [
                        'id' => 177, 'name' => '10 گیگ | یکماهه', 'data' => 10, 'days' => 30, 'price' => 150000,
                        'data_unit' => 'GB', 'connections' => 1,
                    ]]]),
                $tx(['id' => 4, 'user_telegram_id' => 111, 'amount' => 5000, 'transaction_type' => 'purchase_wallet', 'status' => 'pending',
                    'description' => 'خرید پلن «ارزان» از کیف پول', 'created_at' => '2026-07-04T10:00:00+00:00']),
                $tx(['id' => 5, 'user_telegram_id' => 222, 'amount' => 250000, 'transaction_type' => 'purchase', 'status' => 'pending',
                    'description' => 'در انتظار تایید فیش پلن: دو کاربر', 'created_at' => '2026-07-09T10:00:00+00:00',
                    'authority' => 'p_222_1', 'gift_code_data' => ['plan_id' => 400]]),
                $tx(['id' => 6, 'user_telegram_id' => 222, 'amount' => 250000, 'transaction_type' => 'purchase', 'status' => 'pending',
                    'description' => 'خرید پلن «دو کاربر» با فیش', 'created_at' => '2026-07-10T09:00:00+00:00']),
                $tx(['id' => 7, 'user_telegram_id' => 111, 'amount' => 25000, 'transaction_type' => 'referral_commission', 'status' => 'pending',
                    'description' => 'پورسانت خرید زیرمجموعه (sara)', 'created_at' => '2026-07-10T09:05:00+00:00']),
                $tx(['id' => 8, 'user_telegram_id' => 333, 'amount' => 100000, 'transaction_type' => 'credit', 'status' => 'completed',
                    'description' => 'شارژ کیف پول توسط ادمین 900', 'created_at' => '2026-07-11T10:00:00+00:00', 'authority' => 'c_333_1']),
                $tx(['id' => 9, 'user_telegram_id' => 111, 'amount' => 0, 'transaction_type' => 'test_account', 'status' => 'pending',
                    'description' => 'دریافت اکانت تست (معاف از محدودیت)', 'created_at' => '2026-06-01T10:00:00+00:00', 'is_exempt' => true]),
                $tx(['id' => 10, 'user_telegram_id' => 111, 'amount' => 45000, 'transaction_type' => 'purchase', 'status' => 'completed',
                    'description' => 'خرید موفق پلن «ali-custom» با فیش', 'created_at' => '2026-07-12T10:00:00+00:00',
                    'authority' => 'p_111_2', 'gift_code_data' => ['custom_username' => 'ali-custom']]),
            ],
            'resellers' => (object) [],
            'custom_texts' => ['start_welcome_message' => 'سلام'],
        ];
    }
}
