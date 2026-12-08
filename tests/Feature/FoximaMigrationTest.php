<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Migration\FoximaSource;
use App\Services\Migration\MirzaSource;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Support\BackupArchive;
use App\Support\SqlDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Migrating a Foxima shop — and Foxima is a Mirzabot FORK, which is what every test here is about.
 *
 * A fork does not fail loudly. Handed to MirzaSource a Foxima backup imports, reports success, and
 * is wrong in a handful of specific ways that only surface later, from the customers: services that
 * do not exist, trials sized a thousandfold too big and listed as live forever, renewals filed as
 * wallet top-ups, and credit an admin took back counted as money the shop received.
 *
 * So these are not «does the importer work» tests — ShopMigrationTest covers that once for all
 * sources. Each one below pins a place where reading Foxima as Mirza produced a plausible, silent,
 * wrong answer, with the count it produced on the real 856-invoice dump this was built against.
 */
class FoximaMigrationTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'fox').'.sql';
        file_put_contents($this->path, $this->fixture());
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    // ── telling the fork from its parent ────────────────────────────────

    /**
     * The whole premise. `MirzaSource::matches()` asks for `invoice` + `user` + `Payment_report`,
     * and Foxima has all three — so without a more specific source asked FIRST, every Foxima
     * backup is imported as Mirza and every difference below happens quietly.
     */
    public function test_a_foxima_backup_is_not_read_as_the_mirzabot_it_was_forked_from(): void
    {
        $detected = SourceDetector::detect(new SqlDump($this->path));

        $this->assertSame('foxima', $detected['key']);
        $this->assertSame('فوکسیما', $detected['source']::label());
        // …and MirzaSource would indeed have claimed it, which is why the order in SOURCES matters.
        $this->assertTrue((new MirzaSource(new SqlDump($this->path)))->matches());
    }

    /** …and the parent is still recognised as itself: the markers are columns Mirzabot lacks. */
    public function test_a_real_mirza_backup_is_still_read_as_mirza(): void
    {
        $mirza = tempnam(sys_get_temp_dir(), 'mz').'.sql';
        // One column per line, as mysqldump writes them — `SqlDump` reads a headerless INSERT's
        // column order out of the CREATE TABLE, and it reads it line by line.
        file_put_contents($mirza, <<<'SQL'
        CREATE TABLE `user` (
          `id` varchar(500) NOT NULL,
          `username` varchar(500) NOT NULL,
          `number` varchar(300) NOT NULL,
          `Balance` int NOT NULL,
          `agent` varchar(100) NOT NULL,
          `affiliates` varchar(100) NOT NULL,
          `namecustom` varchar(300) NOT NULL,
          `register` varchar(100) NOT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `user` VALUES ('111','ali','09120000000',0,'f','0','none','1685823703');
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
          `Status` varchar(200) DEFAULT NULL,
          PRIMARY KEY (`id_invoice`)
        ) ENGINE=InnoDB;
        INSERT INTO `invoice` VALUES ('inv1','111','111_abc','🌱','1719379071','یک ماهه','160000','100','30','active');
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
        INSERT INTO `Payment_report` VALUES (1,'111','2026/08/13 01:42:12','160000','cart to cart','paid','getconfigafterpay|111_abc');
        SQL);

        $this->assertSame('mirza', SourceDetector::detect(new SqlDump($mirza))['key']);
        @unlink($mirza);
    }

    // ── the statuses ────────────────────────────────────────────────────

    /**
     * `disabledn` is not «disabled». index.php:1557 writes it the moment a panel answers «User not
     * found» — the account is GONE. Read as Mirza reads it (anything but active/disabled → unpaid)
     * it happened to be dropped; read as «disabled» it would be 29 configs in «سرویس‌های من», on the
     * dump this was built against, that no panel has ever heard of and no renewal can ever fix.
     */
    public function test_an_account_the_panel_no_longer_has_is_not_imported(): void
    {
        [$tenant, $panel] = $this->shop('gone');
        $counts = $this->import($tenant, $this->mapped($panel));

        foreach (['111_gone', '222_cut', '222_unpaid'] as $absent) {
            $this->assertSame(0, Account::where('external_id', $absent)->count(), $absent.' is not on any panel');
        }
        $this->assertSame(3, $counts['services_undelivered']);
    }

    /**
     * The other side of the same coin, and the expensive one: Foxima's own reports count
     * `send_on_hold` and `sendedwarn` as live services (admin.php:241). Mirza's reading sends both
     * to «never became a service» — so the seller migrates, and the customers holding those configs
     * simply do not have them any more.
     */
    public function test_a_service_only_on_hold_or_warned_is_still_a_live_service(): void
    {
        [$tenant, $panel] = $this->shop('live');
        $this->import($tenant, $this->mapped($panel));

        $this->assertSame('active', Account::where('external_id', '111_hold')->value('status'));
        $this->assertSame('active', Account::where('external_id', '222_warn')->value('status'));
    }

    /**
     * An account out of time or out of volume is on the panel and renewable — but it is not active,
     * and no expiry date in the file says so. Both used to arrive as «active» because the only
     * status a source could express was `disabled`.
     */
    public function test_a_clock_or_a_quota_that_ran_out_arrives_as_that_and_not_as_active(): void
    {
        [$tenant, $panel] = $this->shop('ends');
        $this->import($tenant, $this->mapped($panel));

        $this->assertSame('expired', Account::where('external_id', '222_time')->value('status'));
        $this->assertSame('limited', Account::where('external_id', '222_vol')->value('status'));
        $this->assertSame('disabled', Account::where('external_id', '111_off')->value('status'));
    }

    // ── the trial, which is the one row Foxima writes itself ────────────

    /**
     * `invoice.Volume` is gigabytes for everything in the seller's catalogue and MEGABYTES for the
     * trial, because index.php:553 writes `val_usertest * 1048576` bytes. A 100 MB trial read as GB
     * is a 100 GB service — and there were 363 trials in one shop.
     */
    public function test_a_trial_is_sized_in_megabytes_because_that_is_what_foxima_wrote(): void
    {
        [$tenant, $panel] = $this->shop('mb');
        $this->import($tenant, $this->mapped($panel));

        // 100 MB, to the three decimals `accounts.data_limit_gb` holds.
        $this->assertSame(0.098, (float) Account::where('external_id', '111_trial')->value('data_limit_gb'));
        // …and a catalogue product is still plain gigabytes.
        $this->assertSame(20.0, (float) Account::where('external_id', '111_live')->value('data_limit_gb'));
    }

    /**
     * The one place an expiry IS derived. Foxima's trial clock is `+N hours` (index.php:551) and a
     * trial is never renewed, so the arithmetic is the source bot's own rather than a guess — and the
     * alternative is worse than a wrong date: a dead 24-hour trial with no expiry is listed as live
     * forever, because the panel it would be corrected from deleted the account months ago.
     */
    public function test_a_dead_trial_arrives_expired_because_its_clock_is_in_hours(): void
    {
        [$tenant, $panel] = $this->shop('hrs');
        $this->import($tenant, $this->mapped($panel));

        $trial = Account::where('external_id', '111_trial')->firstOrFail();
        $this->assertSame('expired', $trial->status);
        // Sold ten days ago with 24 hours on it: nine days past, not thirty days in the future.
        $this->assertSame(
            (int) $trial->created_at->timestamp + 24 * 3600,
            (int) $trial->expires_at->timestamp,
        );

        // Everything else keeps Mirza's refusal to invent one — the panel knows, a guess would not.
        $this->assertNull(Account::where('external_id', '111_live')->value('expires_at'));
    }

    /** An on-hold account has not started counting down: its clock starts on the first connection. */
    public function test_an_on_hold_trial_is_given_no_expiry_because_its_clock_has_not_started(): void
    {
        [$tenant, $panel] = $this->shop('hold');
        $this->import($tenant, $this->mapped($panel));

        $this->assertNull(Account::where('external_id', '111_hold')->value('expires_at'));
        $this->assertSame('active', Account::where('external_id', '111_hold')->value('status'));
    }

    // ── the money ───────────────────────────────────────────────────────

    /**
     * `getextenduser|<account>%<code>` is a renewal. Mirza's reading types it as a wallet top-up,
     * which excludes it from the shop's sales — the seller's migrated revenue quietly short by every
     * renewal they ever took.
     *
     * It gets its OWN order rather than joining the service's: that order was already paid for by
     * the original purchase, so attaching the renewal there would file the money against a settled
     * invoice and lose it from every figure just the same.
     */
    public function test_a_renewal_is_its_own_sale_and_not_a_wallet_top_up(): void
    {
        [$tenant, $panel] = $this->shop('renew');
        $this->import($tenant, $this->mapped($panel));

        $renewal = Order::where('type', 'renew')->firstOrFail();
        $this->assertSame(70000, (int) $renewal->amount);
        $this->assertFalse((bool) ($renewal->meta['wallet_topup'] ?? false));
        $this->assertSame(1, Order::query()->sales()->where('amount', 70000)->count());
        // The account it renewed is named, even though it is not linked — it is the only record of
        // WHICH service the money was for.
        $this->assertSame('111_live', $renewal->meta['foxima']['account']);

        // The purchase, by contrast, belongs on the order of the service it bought.
        $bought = Payment::whereJsonContains('payload->foxima->payment', '1')->firstOrFail();
        $this->assertSame(
            (int) Account::where('external_id', '111_live')->value('order_id'),
            (int) $bought->order_id,
        );
    }

    /**
     * «add balance by admin» and «low balance by admin» differ by one word, and both arrive with a
     * positive price and «paid». Imported alike, the clawback reads as money received: a shop's
     * migrated top-ups overstated by every adjustment the seller ever reversed.
     */
    public function test_credit_an_admin_took_back_is_not_recorded_as_money_received(): void
    {
        [$tenant, $panel] = $this->shop('claw');
        $this->import($tenant, $this->mapped($panel));

        $clawback = Payment::whereJsonContains('payload->foxima->payment', '5')->firstOrFail();
        $this->assertSame('refunded', $clawback->status);
        $this->assertSame('wallet', $clawback->rail);
        $this->assertNull($clawback->confirmed_at);
        $this->assertSame('canceled', Order::find($clawback->order_id)->status);
        $this->assertSame(0, Order::query()->sales()->where('amount', 30000)->count());
        // Nor a top-up the shop is holding: `walletTopUps()` is the figure, and it only counts
        // orders that reached a paid state. (`onlyWalletTopUp()` deliberately has no status filter —
        // it classifies a row rather than totalling one — so it is not the question here.)
        $this->assertSame(0, Order::query()->walletTopUps()->where('amount', 30000)->count());
        $this->assertSame(1, Order::query()->walletTopUps()->where('amount', 50000)->count());

        // The credit beside it is untouched: it did land in the wallet.
        $credit = Payment::whereJsonContains('payload->foxima->payment', '4')->firstOrFail();
        $this->assertSame('confirmed', $credit->status);
        $this->assertSame('wallet', $credit->rail);
        $this->assertTrue((bool) (Order::find($credit->order_id)->meta['wallet_topup'] ?? false));
    }

    /** Foxima takes crypto; Mirza's reading has no rail for it and calls it a gateway payment. */
    public function test_a_crypto_payment_keeps_the_rail_it_was_taken_on(): void
    {
        [$tenant, $panel] = $this->shop('crypto');
        $this->import($tenant, $this->mapped($panel));

        $payment = Payment::whereJsonContains('payload->foxima->payment', '6')->firstOrFail();
        $this->assertSame('crypto', $payment->rail);
        $this->assertSame('USDT', $payment->payload['foxima']['crypto']);
        $this->assertSame('TRC20', $payment->payload['foxima']['network']);
        $this->assertSame('0xdeadbeef', $payment->payload['foxima']['tx']);
    }

    /** Foxima's own word for a card transfer whose window closed; `payments.status` has the same one. */
    public function test_a_card_transfer_that_timed_out_keeps_its_own_outcome(): void
    {
        [$tenant, $panel] = $this->shop('exp');
        $this->import($tenant, $this->mapped($panel));

        $this->assertSame('expired', Payment::whereJsonContains('payload->foxima->payment', '7')->firstOrFail()->status);
    }

    // ── the catalogue and the customers ─────────────────────────────────

    /**
     * Unlike Mirza, a shared Foxima backup keeps its `product` table — so the mapping screen offers
     * the seller's own catalogue figures instead of whatever the first matching invoice said. Here
     * the product is priced at 250,000 and the invoice was sold at 200,000 on a discount.
     */
    public function test_the_mapping_screen_is_sized_from_the_catalogue_not_the_first_invoice(): void
    {
        $plans = (new FoximaSource(new SqlDump($this->path)))->summary()['plans'];

        $this->assertSame(250000, $plans['۲۰ گیگ']['price']);
        $this->assertSame(20.0, $plans['۲۰ گیگ']['volume_gb']);
        $this->assertSame(30, $plans['۲۰ گیگ']['days']);

        // A trial has no place in a catalogue: its size is the panel's trial allowance in MB and its
        // duration is in hours, so «days» is left empty rather than filled with 24.
        //
        // 0.049 is 50 MB — the first trial invoice in the file, not the 100 MB one after it. A
        // product sold at two sizes under one name reports the first size seen, here and in
        // MirzaSource, because the seller maps the NAME once and the invoices keep their own sizes.
        $this->assertSame(0.049, $plans['سرویس تست']['volume_gb']);
        $this->assertNull($plans['سرویس تست']['days']);
        $this->assertNull($plans['سرویس تست']['price']);
    }

    /** A real dump carries half-created products that are NULL in every column. */
    public function test_a_product_row_with_no_name_is_not_offered_for_mapping(): void
    {
        $plans = (new FoximaSource(new SqlDump($this->path)))->summary()['plans'];

        $this->assertSame(['۲۰ گیگ', 'سرویس تست'], array_keys($plans));
    }

    /**
     * «none» is Foxima's placeholder for a field it never collected, and `number` is «none» on
     * nearly every row — 511 of 512 in the dump this was checked against. Left alone every one of
     * those customers arrives with a phone number of «none», which shows in the admin's «📱 شماره»
     * as data rather than as the absence of it.
     */
    public function test_the_none_placeholder_does_not_arrive_as_a_phone_number(): void
    {
        [$tenant, $panel] = $this->shop('none');
        $this->import($tenant, $this->mapped($panel));

        $ali = BotUser::where('telegram_id', 111)->firstOrFail();
        $this->assertNull($ali->phone);
        $this->assertNull($ali->first_name);
        $this->assertSame('ali', $ali->username);

        // A number that IS one still arrives.
        $this->assertSame('09121111111', BotUser::where('telegram_id', 222)->value('phone'));
    }

    /**
     * `invoice.user_info` is Foxima's cache of the panel's last answer, and on some panels it holds
     * the subscription link itself. It is the only thing an imported service can hand a customer
     * before `bot:sync-accounts` has read the real one — and on a panel this bot cannot reach, ever.
     */
    public function test_the_subscription_link_the_other_bot_stored_comes_across(): void
    {
        [$tenant, $panel] = $this->shop('sub');
        $this->import($tenant, $this->mapped($panel));

        $this->assertSame(
            'https://sub.example.com/x/abc',
            Account::where('external_id', '222_sub')->value('subscription_url'),
        );
        // A blob with no link in it is not guessed at.
        $this->assertNull(Account::where('external_id', '111_live')->value('subscription_url'));
    }

    // ── running it again, which is how a migration is actually used ─────

    public function test_running_it_twice_changes_nothing(): void
    {
        [$tenant, $panel] = $this->shop('twice');
        $map = $this->mapped($panel);

        $this->import($tenant, $map);
        $before = [BotUser::count(), Order::count(), Account::count(), Payment::count()];
        $this->import($tenant->fresh(), $map);

        $this->assertSame($before, [BotUser::count(), Order::count(), Account::count(), Payment::count()]);
    }

    /**
     * A seller who rehearsed the migration BEFORE this class existed has a shop stamped `mirza`.
     * Idempotency is the stamp, so the run they do afterwards — the real one, on the night of the
     * switch — would not update those rows. It would mint a second copy of every customer, order and
     * payment, which is the single worst thing this importer can do.
     */
    public function test_a_shop_already_imported_as_mirza_is_updated_and_not_duplicated(): void
    {
        [$tenant, $panel] = $this->shop('was');
        $map = $this->mapped($panel);

        // The old reading, under the old key: Mirza reads the same live statuses Foxima does (the
        // fork inherited Mirzabot's vocabulary), so eight services — and, because it cannot see a
        // renewal, six orders of its own behind the seven payments.
        (new ShopImport($tenant, new MirzaSource(new SqlDump($this->path)), 'mirza', $map))->run();
        $this->assertSame([2, 8, 7], [BotUser::count(), Account::count(), Payment::count()]);

        $this->import($tenant->fresh(), $map);

        // Every payment is the SAME row it was, not a second copy of it. This is the assertion the
        // legacy key exists for: without it each of the seven is re-inserted and each of the six
        // orders behind them re-minted, doubling the shop's migrated revenue.
        $this->assertSame(7, Payment::count());
        $this->assertSame(1, Account::where('external_id', '111_live')->count());
        $this->assertSame(2, BotUser::count());

        // The order behind the renewal is the one the earlier run minted — still carrying only the
        // key it was stamped with then, because a row that is found is left alone rather than
        // rewritten. A second copy under the new key is exactly what must not appear.
        $this->assertSame(1, Order::whereJsonContains('meta->mirza->payment', '2')->count());
        $this->assertSame(0, Order::whereJsonContains('meta->foxima->payment', '2')->count());

        // Eight services, not sixteen: every one Mirza had is updated in place.
        $this->assertSame(8, Account::count());
        // 8 services + the 6 orders the payments needed, all reused. Without the legacy key it is 24.
        $this->assertSame(14, Order::count());

        // …and the rows Mirza did import are CORRECTED rather than merely left alone: the trial it
        // sized in gigabytes is the one the customer would otherwise keep seeing.
        $this->assertSame(0.098, (float) Account::where('external_id', '111_trial')->value('data_limit_gb'));
        $this->assertSame('expired', Account::where('external_id', '111_trial')->value('status'));
    }

    // ── the zip it actually arrives in ──────────────────────────────────

    /**
     * Foxima's own «پشتیبان» button produces a ZIP — the dump beside a copy of the bot's source —
     * and that is the file the seller forwards, because it is the file they were given. Told the
     * upload must be a `.sql` they have nowhere to go: it is in there, and they are on a phone.
     */
    public function test_the_dump_is_read_out_of_the_zip_foxima_hands_the_seller(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'fox').'.zip';
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFile($this->path, 'backup_2026-09-02.sql');
        // The source tree Foxima ships beside it, which must not be mistaken for the dump.
        $archive->addFromString('vpnbot/update/index.php', str_repeat('<?php // bot source ', 5000));
        $archive->addEmptyDir('vpnbot/Default');
        $archive->close();

        $sql = BackupArchive::sqlWithin($zip);

        $this->assertNotSame($zip, $sql);
        $this->assertSame('foxima', SourceDetector::detect(new SqlDump($sql))['key']);
        // The archive is deleted once its dump is out: it holds the same customer list.
        $this->assertFileDoesNotExist($zip);

        @unlink($sql);
    }

    /**
     * A member name is the one thing in an archive an attacker fully controls, and
     * `ZipArchive::extractTo()` writes it wherever it points. Nothing here calls it.
     */
    public function test_a_zip_member_cannot_write_itself_outside_the_upload_directory(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'slip').'.zip';
        $escape = sys_get_temp_dir().'/foxima-zip-slip-probe.sql';
        @unlink($escape);

        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('../../../../..'.$escape, file_get_contents($this->path));
        $archive->close();

        $sql = BackupArchive::sqlWithin($zip);

        $this->assertFileDoesNotExist($escape, 'the member never chose its own path');
        $this->assertStringContainsString(sys_get_temp_dir(), $sql);
        $this->assertSame('foxima', SourceDetector::detect(new SqlDump($sql))['key']);

        @unlink($sql);
    }

    public function test_a_zip_with_no_dump_in_it_says_so_rather_than_reading_as_an_unknown_bot(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'nosql').'.zip';
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('vpnbot/index.php', '<?php');
        $archive->close();

        $this->expectExceptionMessage('داخل این zip هیچ فایل .sql یا .json نبود');

        try {
            BackupArchive::sqlWithin($zip);
        } finally {
            @unlink($zip);
        }
    }

    /** A plain `.sql` is not an archive and is handed straight back, untouched. */
    public function test_a_plain_dump_passes_through_the_unwrapper(): void
    {
        $this->assertSame($this->path, BackupArchive::sqlWithin($this->path));
        $this->assertFileExists($this->path);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array{0:Tenant,1:Panel} */
    private function shop(string $suffix): array
    {
        $tenant = Tenant::create([
            'slug' => "fox-{$suffix}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:F{$suffix}", 'bot_username' => "foxbot{$suffix}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE-1',
            'base_url' => "https://f{$suffix}.test", 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel];
    }

    /** Foxima keys a service to the panel's own NAME, which is what the invoices carry. */
    private function mapped(Panel $panel): array
    {
        return ['DE 🌍' => ['panel_id' => $panel->id, 'location_id' => null]];
    }

    private function import(Tenant $tenant, array $map, array $planMap = []): array
    {
        return (new ShopImport(
            $tenant,
            new FoximaSource(new SqlDump($this->path)),
            'foxima',
            $map,
            $planMap,
        ))->run();
    }

    private function localPlan(Tenant $tenant, Panel $panel): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '20GB',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 250000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return $plan;
    }

    /**
     * A miniature Foxima dump — the fork's own schema, with a row for every status it writes.
     *
     * Named-column INSERTs, because that is the dialect the real backup uses; the marker columns
     * (`invoice.source_panel_code`, `Payment_report.crypto_iranian_mode`, `user.auth_exempt`) are
     * here because they are what tells this file apart from the Mirzabot it was forked from.
     */
    private function fixture(): string
    {
        $now = time();
        $trialSoldAt = $now - 86400 * 10;   // a 24-hour trial, sold ten days ago

        return <<<SQL
        CREATE TABLE `user` (
          `id` varchar(500) NOT NULL,
          `username` varchar(500) NOT NULL,
          `number` varchar(300) NOT NULL,
          `Balance` int(255) NOT NULL,
          `agent` varchar(100) NOT NULL,
          `affiliates` varchar(100) NOT NULL,
          `namecustom` varchar(300) NOT NULL,
          `register` varchar(100) NOT NULL,
          `auth_exempt` varchar(20) DEFAULT NULL,
          `antispam_muted_until` varchar(20) DEFAULT NULL,
          `hide_mini_app_instruction` varchar(20) DEFAULT '0',
          `lang` varchar(5) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `user` (`id`, `username`, `number`, `Balance`, `agent`, `affiliates`, `namecustom`, `register`, `auth_exempt`, `antispam_muted_until`, `hide_mini_app_instruction`, `lang`) VALUES
        ('111','ali','none',50000,'f','0','none','1685823703','0','0','0','fa'),
        ('222','sara','09121111111',0,'t','111','سارا','1685823800','0','0','0','fa');

        CREATE TABLE `product` (
          `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
          `code_product` varchar(200) DEFAULT NULL,
          `name_product` varchar(255) DEFAULT NULL,
          `price_product` varchar(2000) DEFAULT NULL,
          `Volume_constraint` varchar(2000) DEFAULT NULL,
          `Location` varchar(200) DEFAULT NULL,
          `Service_time` varchar(200) DEFAULT NULL,
          `agent` varchar(100) DEFAULT NULL,
          `hide_panel` text NOT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `product` (`id`, `code_product`, `name_product`, `price_product`, `Volume_constraint`, `Location`, `Service_time`, `agent`, `hide_panel`) VALUES
        ('60','3cfa','۲۰ گیگ','250000','20','DE 🌍','30','f','{}'),
        ('74',NULL,NULL,NULL,NULL,'DE 🌍',NULL,NULL,'');

        CREATE TABLE `marzban_panel` (
          `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
          `code_panel` varchar(200) DEFAULT NULL,
          `name_panel` varchar(255) DEFAULT NULL,
          `status` varchar(500) DEFAULT NULL,
          `url_panel` varchar(2000) DEFAULT NULL,
          `national_net_status` varchar(50) DEFAULT NULL,
          `stock_source_panel` varchar(191) DEFAULT NULL,
          `guard_service_ids` text DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `marzban_panel` (`id`, `code_panel`, `name_panel`, `status`, `url_panel`, `national_net_status`, `stock_source_panel`, `guard_service_ids`) VALUES
        ('52','3086','DE 🌍','active','https://p.test:2053',NULL,NULL,NULL);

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
          `note` varchar(500) DEFAULT NULL,
          `user_info` text DEFAULT NULL,
          `bottype` varchar(200) DEFAULT NULL,
          `time_cron` varchar(100) DEFAULT NULL,
          `Status` varchar(200) DEFAULT NULL,
          `source_panel_code` varchar(191) DEFAULT NULL,
          PRIMARY KEY (`id_invoice`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `invoice` (`id_invoice`, `id_user`, `username`, `Service_location`, `time_sell`, `name_product`, `price_product`, `Volume`, `Service_time`, `note`, `user_info`, `bottype`, `time_cron`, `Status`, `source_panel_code`) VALUES
        ('inv-live','111','111_live','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'{"status":true}','','{$now}','active',NULL),
        ('inv-hold','111','111_hold','DE 🌍','{$now}','سرویس تست','0','50','24',NULL,'','','','send_on_hold',NULL),
        ('inv-warn','222','222_warn','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','sendedwarn',NULL),
        ('inv-time','222','222_time','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','end_of_time',NULL),
        ('inv-vol','222','222_vol','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','end_of_volume',NULL),
        ('inv-off','111','111_off','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','disabled',NULL),
        ('inv-gone','111','111_gone','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','disabledn',NULL),
        ('inv-cut','222','222_cut','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','removetime',NULL),
        ('inv-unpaid','222','222_unpaid','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'','','','unpaid',NULL),
        ('inv-trial','111','111_trial','DE 🌍','{$trialSoldAt}','سرویس تست','0','100','24',NULL,'','','','active',NULL),
        ('inv-sub','222','222_sub','DE 🌍','{$now}','۲۰ گیگ','200000','20','30',NULL,'https://sub.example.com/x/abc','','','active','d500');

        CREATE TABLE `Payment_report` (
          `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
          `id_user` varchar(200) DEFAULT NULL,
          `id_order` varchar(2000) DEFAULT NULL,
          `time` varchar(200) DEFAULT NULL,
          `price` varchar(200) DEFAULT NULL,
          `Payment_Method` varchar(400) DEFAULT NULL,
          `payment_Status` varchar(100) DEFAULT NULL,
          `bottype` varchar(300) DEFAULT NULL,
          `id_invoice` varchar(1000) DEFAULT NULL,
          `source` varchar(20) DEFAULT NULL,
          `charge_bonus` varchar(20) DEFAULT NULL,
          `crypto_currency` varchar(20) DEFAULT NULL,
          `crypto_network` varchar(20) DEFAULT NULL,
          `crypto_tx_hash` varchar(255) DEFAULT NULL,
          `crypto_sender_address` varchar(255) DEFAULT NULL,
          `crypto_iranian_mode` tinyint(1) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `Payment_report` (`id`, `id_user`, `id_order`, `time`, `price`, `Payment_Method`, `payment_Status`, `bottype`, `id_invoice`, `source`, `charge_bonus`, `crypto_currency`, `crypto_network`, `crypto_tx_hash`, `crypto_sender_address`, `crypto_iranian_mode`) VALUES
        ('1','111','a1','2026/06/04 17:30:03','200000','cart to cart','paid','','getconfigafterpay|111_live',NULL,NULL,NULL,NULL,NULL,NULL,'0'),
        ('2','111','a2','2026/06/08 05:51:00','70000','cart to cart','paid','','getextenduser|111_live%9e7d',NULL,NULL,NULL,NULL,NULL,NULL,'0'),
        ('3','222','a3','2026/06/10 11:00:00','100450','cart to cart','paid','','0|0','miniapp',NULL,NULL,NULL,NULL,NULL,'0'),
        ('4','222','a4','2026/06/11 09:00:00','50000','add balance by admin','paid','','',NULL,NULL,NULL,NULL,NULL,NULL,'0'),
        ('5','222','a5','2026/06/12 09:00:00','30000','low balance by admin','paid','','',NULL,NULL,NULL,NULL,NULL,NULL,'0'),
        ('6','111','a6','2026/06/13 09:00:00','500000','crypto','paid','','0|0',NULL,NULL,'USDT','TRC20','0xdeadbeef','0xsender','0'),
        ('7','222','a7','2026/06/14 09:00:00','90000','cart to cart','expire','','0|0',NULL,NULL,NULL,NULL,NULL,NULL,'0');
        SQL;
    }
}
