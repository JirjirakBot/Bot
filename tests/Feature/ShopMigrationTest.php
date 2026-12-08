<?php

namespace Tests\Feature;

use App\Bot\Screens\MigrationScreen;
use App\Jobs\ProvisionAccountJob;
use App\Jobs\ShopImportJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\Migration\MigrationSource;
use App\Services\Migration\MirzaSource;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Services\Migration\WizWizSource;
use App\Services\WalletService;
use App\Support\SqlDump;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * Migrating a WizWiz shop into this one.
 *
 * The fixture is synthetic and deliberately awkward: a service name containing a comma AND a
 * bracket, an escaped quote, a NULL, a customer with no Telegram id, and a payment whose service is
 * on a server the seller never mapped. Every one of those is a real row in the 10 MB dump this was
 * built against, and every one of them breaks a parser written with `explode(',')`.
 *
 * The property that matters most is `test_running_it_twice_changes_nothing`. A migration is never one
 * clean run — it is a rehearsal, a fuller export, and a final one on the night of the switch — so an
 * importer that duplicates on the second pass is one that doubles a shop's revenue figures and its
 * customers' wallets the first time it is used the way it will actually be used.
 */
class ShopMigrationTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'wiz').'.sql';
        file_put_contents($this->path, $this->fixture());
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    // ── the parser ──────────────────────────────────────────────────────

    public function test_it_reads_rows_without_executing_a_line_of_the_file(): void
    {
        $dump = new SqlDump($this->path);
        $detected = SourceDetector::detect($dump);

        $this->assertSame('wizwiz', $detected['key']);
        $counts = $detected['source']->summary()['counts'];
        $this->assertSame(3, $counts['customers']);
        $this->assertSame(2, $counts['wallet']);
        $this->assertSame(4, $counts['services']);
        $this->assertSame(3, $counts['payments']);
        // The DROP TABLE in the fixture is read as text and never run — the tables are still here.
        $this->assertSame(0, BotUser::count());
    }

    /** A comma and a bracket inside a quoted name are content, not structure. */
    public function test_a_service_name_with_punctuation_survives(): void
    {
        $rows = iterator_to_array((new SqlDump($this->path))->rows('orders_list'));

        $this->assertSame('sara, (vip) — ali\'s', $rows[1]['remark']);
    }

    public function test_null_is_null_and_an_empty_string_is_not(): void
    {
        $rows = iterator_to_array((new SqlDump($this->path))->rows('users'));

        $this->assertNull($rows[1]['phone'], 'an unquoted NULL');
        $this->assertSame('', $rows[1]['username'], "…and '' is an empty string, not null");
    }

    public function test_a_file_that_is_not_a_wizwiz_backup_is_recognised(): void
    {
        $other = tempnam(sys_get_temp_dir(), 'x').'.sql';
        file_put_contents($other, "CREATE TABLE `cats` (`id` int);\nINSERT INTO `cats` (`id`) VALUES ('1');\n");

        $this->assertNull(SourceDetector::detect(new SqlDump($other)));
        @unlink($other);
    }

    // ── the import ──────────────────────────────────────────────────────

    public function test_customers_arrive_with_their_wallet_and_their_join_date(): void
    {
        [$tenant] = $this->shop();
        $this->import($tenant);

        $user = BotUser::where('telegram_id', 111)->firstOrFail();
        $this->assertSame('Ali', $user->first_name);
        $this->assertSame(50000, (int) $user->wallet_balance);
        // Their real join date, so «new customers today» does not report the whole shop arriving at once.
        $this->assertSame('2023-06-03', $user->created_at->format('Y-m-d'));
        $this->assertSame(7, (int) $user->meta['wizwiz']['id']);
    }

    /** A row with no Telegram id is a customer nothing can ever message. */
    public function test_a_user_with_no_telegram_id_is_skipped_and_counted(): void
    {
        [$tenant] = $this->shop();
        $counts = $this->import($tenant);

        $this->assertSame(2, $counts['users']);
        $this->assertSame(1, $counts['users_skipped']);
        $this->assertSame(2, BotUser::count());
    }

    public function test_the_wallet_ledger_comes_across_with_a_running_balance(): void
    {
        [$tenant] = $this->shop();
        $this->import($tenant);

        $rows = WalletTransaction::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(100000, (int) $rows[0]->amount);
        $this->assertSame(100000, (int) $rows[0]->balance_after);
        // WizWiz records a movement as two columns and keeps no total; the position is replayed.
        $this->assertSame(-50000, (int) $rows[1]->amount);
        $this->assertSame(50000, (int) $rows[1]->balance_after);
    }

    public function test_a_service_lands_on_the_panel_the_seller_mapped_it_to(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $account = Account::where('external_id', 'ali-vip')->firstOrFail();
        $this->assertSame($panel->id, $account->panel_id);
        $this->assertSame(50.0, (float) $account->data_limit_gb);
        $this->assertSame('active', $account->status);
        // Its order exists too — `accounts.order_id` is NOT NULL, and the order is what «سوابق خرید»
        // and every revenue figure read.
        $this->assertNotNull($account->order);
        $this->assertSame(160000, (int) $account->order->amount);
    }

    /** Volume 0 in WizWiz means unlimited, which here is no cap at all — not a cap of zero. */
    public function test_an_unlimited_service_arrives_without_a_cap(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertNull(Account::where('external_id', 'sara, (vip) — ali\'s')->firstOrFail()->data_limit_gb);
    }

    public function test_a_service_whose_expiry_has_passed_arrives_expired(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame('expired', Account::where('external_id', 'old-one')->firstOrFail()->status);
    }

    /**
     * A service on an unmapped server is skipped, never guessed at.
     *
     * Attaching it to some other panel produces a service the bot shows and can never renew, because
     * the account is not on that machine — which the customer discovers on the day they pay.
     */
    public function test_a_service_on_an_unmapped_server_is_skipped_and_reported(): void
    {
        [$tenant, $panel] = $this->shop();
        $counts = $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(3, $counts['services'], 'the three on server 3');
        $this->assertSame(1, $counts['services_unmapped'], 'the one on server 9');
        $this->assertSame(0, Account::where('external_id', 'unmapped-one')->count());
    }

    public function test_payments_keep_their_outcome_and_their_rail(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $paid = Payment::whereJsonContains('payload->wizwiz->payment', '1')->firstOrFail();
        $this->assertSame('confirmed', $paid->status);
        $this->assertSame('wallet', $paid->rail);
        $this->assertNotNull($paid->confirmed_at);

        // A declined attempt must not become revenue.
        $declined = Payment::whereJsonContains('payload->wizwiz->payment', '3')->firstOrFail();
        $this->assertSame('failed', $declined->status);
        // `canceled`, not `pending`: a pending order is a live invoice to the rest of the bot, and
        // bot:purge deletes those after three days — taking the imported history with them.
        $this->assertSame('canceled', $declined->order->status);
    }

    /**
     * A wallet top-up has no service behind it, so it needs an order of its own — without one the
     * money the shop took would be invisible in every figure the new bot shows.
     */
    public function test_a_top_up_gets_its_own_order_typed_as_a_top_up(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $order = Payment::whereJsonContains('payload->wizwiz->payment', '2')->firstOrFail()->order;
        $this->assertSame('topup', $order->type);
        // Terminal, so bot:recover-orders never mistakes migrated history for a service it owes.
        $this->assertSame('active', $order->status);
    }

    /** A payment for an imported service attaches to THAT order rather than inventing a second one. */
    public function test_a_service_payment_attaches_to_the_service_order(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $payment = Payment::whereJsonContains('payload->wizwiz->payment', '1')->firstOrFail();
        $this->assertSame('1', (string) $payment->order->meta['wizwiz']['service'], 'the service it paid for');
    }

    // ── imported orders are history, not work ───────────────────────────

    /**
     * The bug a seller hit within an hour of the first real migration.
     *
     * A migrated payment was written as `paid`, which to the rest of this bot means «the money
     * arrived and the service has not been built». `bot:recover-orders` hunts exactly that, so it
     * swept years of another shop's sales history into provisioning and alerted the seller
     * «⚠️ خطا در ساخت سرویس · Order #4095 has no plan to provision» for a purchase made elsewhere
     * in 2023. Nothing reached a panel — provisioning refuses a planless order first — but a
     * migration must never push an order toward building anything on a server.
     */
    public function test_an_imported_payment_is_not_left_looking_like_work_to_be_done(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        // Every imported order is terminal: nothing sits in the states the recovery sweep collects.
        $this->assertSame(0, Order::whereIn('status', ['paid', 'provisioning'])->count());
        // …and the money still counts, because `active` is a paid state too.
        $this->assertGreaterThan(0, Order::query()->sales()->count());
    }

    /** A payment that never completed is not a live invoice either — bot:purge deletes those. */
    public function test_an_unresolved_imported_payment_is_canceled_not_left_pending(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $declined = Payment::whereJsonContains('payload->wizwiz->payment', '3')->firstOrFail();
        $this->assertSame('failed', $declined->status);
        $this->assertSame('canceled', $declined->order->status);
        $this->assertSame(0, Order::where('status', 'pending')->count());
    }

    /**
     * And the sweep refuses them even if one somehow arrives in a sweepable state — because this is
     * the one job whose whole purpose is to CREATE an account on a server.
     */
    public function test_the_recovery_sweep_never_touches_an_imported_order(): void
    {
        Queue::fake();
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        // Force one back into the state the sweep collects, as the first migration left them.
        $order = Payment::whereJsonContains('payload->wizwiz->payment', '2')->firstOrFail()->order;
        $order->forceFill(['status' => 'paid', 'updated_at' => now()->subDay()])->saveQuietly();
        Account::where('order_id', $order->id)->delete();

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── running it more than once ───────────────────────────────────────

    /**
     * The realistic migration is a rehearsal, a fuller export, then a final run on switch night.
     * An importer that duplicates on the second pass doubles the shop's revenue and its customers'
     * ledgers the first time it is used the way it will really be used.
     */
    public function test_running_it_twice_changes_nothing(): void
    {
        [$tenant, $panel] = $this->shop();
        $map = ['3' => ['panel_id' => $panel->id, 'location_id' => null]];

        $this->import($tenant, $map);
        $before = [BotUser::count(), Order::count(), Account::count(), Payment::count(), WalletTransaction::count()];

        $this->import($tenant->fresh(), $map);
        $after = [BotUser::count(), Order::count(), Account::count(), Payment::count(), WalletTransaction::count()];

        $this->assertSame($before, $after);
    }

    /** The balances stay right on a re-run, rather than being replayed from zero on top of themselves. */
    public function test_a_second_run_does_not_move_the_wallet(): void
    {
        [$tenant] = $this->shop();
        $this->import($tenant);
        $this->import($tenant->fresh());

        $this->assertSame(50000, (int) BotUser::where('telegram_id', 111)->firstOrFail()->wallet_balance);
        $this->assertSame(50000, (int) WalletTransaction::orderBy('id')->get()->last()->balance_after);
    }

    public function test_a_reimport_does_not_rewind_a_wallet_that_has_moved_here(): void
    {
        [$tenant] = $this->shop();
        $this->import($tenant);
        $user = BotUser::where('telegram_id', 111)->firstOrFail();
        app(WalletService::class)->debit($user, 10000, 'purchase', 'spent after migrate', null, false);

        $this->import($tenant->fresh());

        $this->assertSame(40000, (int) $user->fresh()->wallet_balance, 'the dump must not restore spent funds');
    }

    public function test_an_imported_wallet_load_is_not_counted_as_a_sale(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $load = Order::where('type', 'topup')->where('amount', 100000)->firstOrFail();
        $this->assertTrue((bool) ($load->meta['wallet_topup'] ?? false));
        $this->assertSame(0, Order::query()->sales()->whereKey($load->id)->count());
    }

    /** Nothing reaches another shop, whatever ids happen to line up. */
    public function test_the_import_stays_inside_the_tenant_it_was_given(): void
    {
        [$mine, $panel] = $this->shop();
        [$theirs] = $this->shop('b');

        $this->import($mine, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(0, BotUser::where('tenant_id', $theirs->id)->count());
        $this->assertSame(0, Order::where('tenant_id', $theirs->id)->count());
        $this->assertSame(0, Payment::where('tenant_id', $theirs->id)->count());
    }

    // ── the screen ──────────────────────────────────────────────────────

    /**
     * The bug this test exists for: a screen reached by UPLOADING cannot edit a message in place.
     *
     * `editMessageText` with no explicit target falls back to the current update's message id, which
     * after a file upload is the ADMIN's own message. Telegram refuses to let a bot edit a message it
     * did not send, so the call threw and the handler died — leaving the seller looking at «⏳ در حال
     * خواندن فایل…» indefinitely, with the file read, the counts computed and nothing shown.
     */
    public function test_the_summary_is_sen_t_after_an_upload_not_edited_in_place(): void
    {
        [$tenant] = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        // A copy, because analyse() takes ownership of the path and may delete it.
        $copy = tempnam(sys_get_temp_dir(), 'wizc').'.sql';
        copy($this->path, $copy);
        $bot = $this->uploadContext($tenant);

        $this->onScreen(MigrationScreen::class, 'analyse', $bot, $tenant, $copy);

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = (string) $r['request']->getUri();
            }
        }

        $this->assertNotEmpty(array_filter($calls, fn ($u) => str_contains($u, 'sendMessage')),
            'the seller is shown the summary');
        $this->assertEmpty(array_filter($calls, fn ($u) => str_contains($u, 'editMessageText')),
            'and nothing tries to edit the message the ADMIN sent');

        @unlink($copy);
    }

    public function test_the_upload_leaves_the_file_and_its_reading_on_the_admins_wizard(): void
    {
        [$tenant] = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        $copy = tempnam(sys_get_temp_dir(), 'wizc').'.sql';
        copy($this->path, $copy);
        $bot = $this->uploadContext($tenant);

        $this->onScreen(MigrationScreen::class, 'analyse', $bot, $tenant, $copy);

        $wizard = $admin->fresh()->meta['migration_wizard'];
        $this->assertSame($copy, $wizard['path']);
        $this->assertSame('wizwiz', $wizard['source'], 'the bot was recognised from the file itself');
        $this->assertSame(4, $wizard['counts']['services']);
        // Servers biggest-first, because the one carrying the most services is the answer that
        // matters most and should be the first thing on the screen.
        // Keys are their server ids; the values are the counts, biggest first.
        $this->assertSame(['3', '9'], array_map('strval', array_keys($wizard['servers'])));
        $this->assertSame([3, 1], array_column($wizard['servers'], 'services'));
        $this->assertSame([], $wizard['map'], 'nothing mapped, and nothing written to the shop yet');
        $this->assertArrayNotHasKey('awaiting', $admin->fresh()->meta, 'the upload step is finished');

        @unlink($copy);
    }

    /** Reading the file writes nothing — the shop is untouched until the confirming tap. */
    public function test_reading_the_file_changes_nothing_about_the_shop(): void
    {
        [$tenant] = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        $copy = tempnam(sys_get_temp_dir(), 'wizc').'.sql';
        copy($this->path, $copy);
        $bot = $this->uploadContext($tenant);

        $this->onScreen(MigrationScreen::class, 'analyse', $bot, $tenant, $copy);

        $this->assertSame(1, BotUser::count(), 'only the admin, who already existed');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Account::count());

        @unlink($copy);
    }

    /** Somebody else's backup is refused, and its upload is deleted rather than left on disk. */
    public function test_a_file_that_is_not_a_wizwiz_backup_is_refused_and_deleted(): void
    {
        [$tenant] = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        $other = tempnam(sys_get_temp_dir(), 'x').'.sql';
        file_put_contents($other, "INSERT INTO `cats` (`id`) VALUES ('1');\n");

        $bot = $this->uploadContext($tenant);
        $this->onScreen(MigrationScreen::class, 'analyse', $bot, $tenant, $other);

        $this->assertFileDoesNotExist($other, 'a rejected upload is not left lying around');
        $this->assertArrayNotHasKey('migration_wizard', $admin->fresh()->meta ?? []);
    }

    // ── Mirza ───────────────────────────────────────────────────────────

    /**
     * Mirza's mysqldump omits the column list — `INSERT INTO `user` VALUES (…)`.
     *
     * WizWiz's names its columns, so the reader was written expecting a header and found no rows at
     * all in a Mirza file: detection failed and the seller was told their backup was not recognised.
     * The names come from the CREATE TABLE instead, in declaration order, which is the order an
     * unheadered INSERT supplies its values in.
     */
    public function test_a_dump_whose_inserts_omit_the_column_list_is_still_read(): void
    {
        $path = $this->mirzaFixture();
        $detected = SourceDetector::detect(new SqlDump($path));

        $this->assertSame('mirza', $detected['key']);
        $counts = $detected['source']->summary()['counts'];
        $this->assertSame(2, $counts['customers']);
        $this->assertSame(3, $counts['services']);
        $this->assertSame(2, $counts['payments']);

        @unlink($path);
    }

    /** Mirza names its panels, so the mapping screen asks about «🌱 اقتصادی», not «server 3». */
    public function test_mirza_servers_are_offered_by_their_panel_name(): void
    {
        $path = $this->mirzaFixture();
        $servers = SourceDetector::detect(new SqlDump($path))['source']->summary()['servers'];

        $this->assertSame(['🌱 اقتصادی', '⚡️ ویژه'], array_column($servers, 'label'));
        $this->assertSame([2, 1], array_column($servers, 'services'));

        @unlink($path);
    }

    public function test_a_mirza_shop_arrives_with_its_customers_services_and_money(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();

        $counts = $this->importMirza($tenant, $path, ['🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(2, $counts['users']);
        $this->assertSame(2, $counts['services'], 'the two delivered on the mapped panel');
        // The third is unpaid, and «never became a service» is checked before «which panel» — an
        // invoice that delivered nothing is not a mapping problem to report to the seller.
        $this->assertSame(1, $counts['services_undelivered']);
        $this->assertSame(0, $counts['services_unmapped']);

        $user = BotUser::where('telegram_id', 111)->firstOrFail();
        $this->assertSame(50000, (int) $user->wallet_balance);
        $this->assertSame('2023-06-03', $user->created_at->format('Y-m-d'));

        $account = Account::where('external_id', '111_abc')->firstOrFail();
        $this->assertSame($panel->id, $account->panel_id);
        $this->assertSame(100.0, (float) $account->data_limit_gb);

        @unlink($path);
    }

    /**
     * Mirza records a duration and no expiry instant, and the unit is not knowable from the data —
     * the monthly product says 30 and the trial says 24. A derived date would be confidently wrong
     * on every service; null lets the next panel sync fill in the truth.
     */
    public function test_a_mirza_service_arrives_without_an_invented_expiry(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();

        $this->importMirza($tenant, $path, ['🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $account = Account::where('external_id', '111_abc')->firstOrFail();
        $this->assertNull($account->expires_at);
        $this->assertSame('active', $account->status, 'and it is not called expired on no evidence');
        $this->assertSame('30', $account->meta['mirza']['service_time'], 'the duration is kept, not acted on');

        @unlink($path);
    }

    /** An invoice that was never paid never became a service on any panel. */
    public function test_an_unpaid_mirza_invoice_becomes_no_service(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();

        $counts = $this->importMirza($tenant, $path, [
            '🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null],
            '⚡️ ویژه' => ['panel_id' => $panel->id, 'location_id' => null],
        ]);

        $this->assertSame(1, $counts['services_undelivered']);
        $this->assertSame(0, Account::where('external_id', '222_unpaid')->count());

        @unlink($path);
    }

    /** «add balance by admin» is not a card sale, and must not be counted as one. */
    public function test_an_admin_balance_adjustment_is_not_recorded_as_card_revenue(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();

        $this->importMirza($tenant, $path, ['🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame('wallet', Payment::whereJsonContains('payload->mirza->payment', '2')->firstOrFail()->rail);
        $this->assertSame('card', Payment::whereJsonContains('payload->mirza->payment', '1')->firstOrFail()->rail);

        $card = Payment::whereJsonContains('payload->mirza->payment', '1')->firstOrFail();
        $service = Account::where('external_id', '111_abc')->firstOrFail();
        $this->assertSame($service->order_id, $card->order_id, 'the card payment belongs on the service it bought');
        $this->assertSame(1, Order::query()->sales()->where('amount', 160000)->count(), 'the 160k is not booked twice');

        $walletLoad = Order::where('type', 'topup')->where('amount', 50000)->firstOrFail();
        $this->assertTrue((bool) ($walletLoad->meta['wallet_topup'] ?? false));

        @unlink($path);
    }

    public function test_a_mirza_import_is_idempotent(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();
        $map = ['🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null]];

        $this->importMirza($tenant, $path, $map);
        $before = [BotUser::count(), Order::count(), Account::count(), Payment::count()];
        $this->importMirza($tenant->fresh(), $path, $map);

        $this->assertSame($before, [BotUser::count(), Order::count(), Account::count(), Payment::count()]);

        @unlink($path);
    }

    private function importMirza(Tenant $tenant, string $path, array $map): array
    {
        return (new ShopImport($tenant, new MirzaSource(new SqlDump($path)), 'mirza', $map))->run();
    }

    /** A miniature Mirza dump — headerless INSERTs, `none` placeholders, a Y/m/d payment stamp. */
    private function mirzaFixture(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mz').'.sql';
        file_put_contents($path, <<<'SQL'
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
        INSERT INTO `user` VALUES ('111','ali','09120000000',50000,'f','0','none','1685823703'),('222','sara','09121111111',0,'t','111','سارا','1685823800');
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
          `Status` varchar(200) DEFAULT NULL,
          PRIMARY KEY (`id_invoice`)
        ) ENGINE=InnoDB;
        INSERT INTO `invoice` VALUES ('inv1','111','111_abc','🌱 اقتصادی','1719379071','یک ماهه','160000','100','30',NULL,'active'),('inv2','222','222_def','🌱 اقتصادی','1719379071','یک ماهه','90000','10','30',NULL,'disabled'),('inv3','222','222_unpaid','⚡️ ویژه','1719379071','یک ماهه','90000','10','30',NULL,'unpaid');
        CREATE TABLE `Payment_report` (
          `id` int unsigned NOT NULL AUTO_INCREMENT,
          `id_user` varchar(200) DEFAULT NULL,
          `id_order` varchar(2000) DEFAULT NULL,
          `time` varchar(200) DEFAULT NULL,
          `price` varchar(200) DEFAULT NULL,
          `Payment_Method` varchar(400) DEFAULT NULL,
          `payment_Status` varchar(100) DEFAULT NULL,
          `id_invoice` varchar(1000) DEFAULT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB;
        INSERT INTO `Payment_report` VALUES (1,'111','a1','2026/08/13 01:42:12','160000','cart to cart','paid','getconfigafterpay|111_abc'),(2,'111','a2','2026/08/13 14:03:36','50000','add balance by admin','paid','0|0');
        SQL);

        return $path;
    }

    // ── the products behind the services ────────────────────────────────

    /**
     * `orders_list.volume` is 0 on every row of a real WizWiz dump — all 337 of them in the shop
     * this was found on — because WizWiz sizes the account from the PRODUCT and never writes the
     * figure back onto the order. Reading it imported every service as «نامحدود»: wrong for all of
     * them, and permanent for the ones the panel sync can never find to correct.
     */
    public function test_a_service_is_sized_from_its_product_when_the_order_says_zero(): void
    {
        [$tenant, $panel] = $this->shop('p');
        $this->usePlansFixture();

        $this->import($tenant, ['58' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(25.0, (float) Account::where('external_id', 'road-1')->value('data_limit_gb'));
        // The order's own column still wins where a build does fill it in — it describes that one
        // service, where the product only speaks for all of them.
        $this->assertSame(7.0, (float) Account::where('external_id', 'road-3')->value('data_limit_gb'));
        // And 0 in the product is «unlimited» there too, so no cap rather than a 0 GB one.
        $this->assertNull(Account::where('external_id', 'road-4')->value('data_limit_gb'));
    }

    /**
     * The device limit is the one field no panel sync ever reads back: `SyncPanelAccountsJob` writes
     * expiry, quota and usage from 3x-ui and never `limitIp`. So a `limitip` not imported here is
     * «👥 کاربر اضافه» permanently unavailable for every migrated customer — the button is gated on
     * `ip_limit >= 1` — and no sharing alert with a baseline to compare against.
     */
    public function test_the_device_limit_comes_across_because_nothing_else_can_recover_it(): void
    {
        [$tenant, $panel] = $this->shop('q');
        $this->usePlansFixture();

        $this->import($tenant, ['58' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(2, (int) Account::where('external_id', 'road-1')->value('ip_limit'));
        // limitip 0 is WizWiz's «unlimited», which is null here rather than a limit of zero.
        $this->assertNull(Account::where('external_id', 'road-4')->value('ip_limit'));
    }

    /** `status` is 1 on every row ever seen; `update_section` is the column that carries a state. */
    public function test_a_service_the_other_bot_had_cut_off_arrives_disabled(): void
    {
        [$tenant, $panel] = $this->shop('r');
        $this->usePlansFixture();

        $this->import($tenant, ['58' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame('disabled', Account::where('external_id', 'road-2')->value('status'));
        $this->assertSame('active', Account::where('external_id', 'road-1')->value('status'));
    }

    public function test_the_products_in_use_are_offered_for_mapping_biggest_first(): void
    {
        $this->usePlansFixture();

        $plans = (new WizWizSource(new SqlDump($this->path)))->summary()['plans'];

        // Only products services actually sit on: `server_plans` keeps everything the shop ever
        // sold, and a screen listing the retired ones is a screen nobody finishes.
        // Numeric keys: PHP casts '157' to 157 on the way into the array, both here and in the map.
        $this->assertSame(['157', '160'], array_map('strval', array_keys($plans)));
        $this->assertSame([3, 1], array_column($plans, 'services'));
        $this->assertSame('۲۵ گیگ | بدون محدودیت کاربر', $plans['157']['label']);
        $this->assertSame(25.0, $plans['157']['volume_gb']);
        $this->assertSame(30, $plans['157']['days']);
        $this->assertSame(175000, $plans['157']['price']);
    }

    /**
     * The whole point of mapping the plans: a renewal in this bot IS a plan, so a service imported
     * without one is a live service the customer cannot renew.
     */
    public function test_a_mapped_product_gives_its_services_a_plan_to_renew_on(): void
    {
        [$tenant, $panel] = $this->shop('s');
        $this->usePlansFixture();
        $plan = $this->localPlan($tenant, $panel);

        $counts = $this->import(
            $tenant,
            ['58' => ['panel_id' => $panel->id, 'location_id' => null]],
            ['157' => ['plan_id' => $plan->id]],
        );

        $mapped = Account::where('external_id', 'road-1')->first();
        $this->assertSame($plan->id, $mapped->order->plan_id);

        // Product 160 was left unmapped: still imported — it is a real service on a real panel —
        // and counted, so the report can tell the seller to run it again with the map filled in.
        $unmapped = Account::where('external_id', 'road-4')->first();
        $this->assertNotNull($unmapped);
        $this->assertNull($unmapped->order->plan_id);
        $this->assertSame(1, $counts['services_unplanned']);
    }

    /**
     * A migration is a rehearsal, a fuller export, and a final run on the night of the switch — and
     * the second run used to zero the meter of every live account it touched. A shop reading «۰ از
     * ۲۵ گیگ» until the next sync pass is the seller's traffic alerts and the customer's own usage
     * screen both lying, on the day they are watched hardest.
     */
    public function test_a_second_run_does_not_reset_what_the_services_have_used(): void
    {
        [$tenant, $panel] = $this->shop('t');
        $this->usePlansFixture();
        $map = ['58' => ['panel_id' => $panel->id, 'location_id' => null]];

        $this->import($tenant, $map);
        Account::where('external_id', 'road-1')->update(['used_traffic_bytes' => 9 * 1073741824]);

        $this->import($tenant, $map);

        $this->assertSame(9 * 1073741824, (int) Account::where('external_id', 'road-1')->value('used_traffic_bytes'));
    }

    /**
     * Nor does it hand back what the customer bought after the move, or re-expire what the seller
     * has already extended. Once the panel has been read, the panel is right and the file is history.
     */
    public function test_a_second_run_does_not_undo_what_the_panel_taught_the_bot(): void
    {
        [$tenant, $panel] = $this->shop('w');
        $this->usePlansFixture();
        $map = ['58' => ['panel_id' => $panel->id, 'location_id' => null]];

        $this->import($tenant, $map);
        // A sync pass, a «حجم اضافه» top-up, an extension and an extra device — the ordinary life of
        // a service in the weeks between the rehearsal import and the final one.
        Account::where('external_id', 'road-1')->update([
            'last_sync_at' => now(), 'data_limit_gb' => 80.0,
            'expires_at' => now()->addDays(90), 'ip_limit' => 5,
        ]);

        $this->import($tenant, $map);

        $again = Account::where('external_id', 'road-1')->first();
        $this->assertSame(80.0, (float) $again->data_limit_gb, 'the top-up must survive a re-import');
        $this->assertTrue($again->expires_at->isAfter(now()->addDays(80)), 'and so must the extension');
        $this->assertSame(5, (int) $again->ip_limit, 'and the extra devices they paid for');

        // A never-synced account still takes the file's figures — that is what a re-run is FOR when
        // the first one was made before the plan map existed.
        $this->assertSame(25.0, (float) Account::where('external_id', 'road-2')->value('data_limit_gb'));
    }

    /** …and it does not take away a plan the service learned from a renewal it was paid on. */
    public function test_a_second_run_without_a_plan_map_keeps_a_plan_already_learned(): void
    {
        [$tenant, $panel] = $this->shop('u');
        $this->usePlansFixture();
        $plan = $this->localPlan($tenant, $panel);
        $map = ['58' => ['panel_id' => $panel->id, 'location_id' => null]];

        $this->import($tenant, $map);
        $order = Account::where('external_id', 'road-1')->first()->order;
        $order->forceFill(['plan_id' => $plan->id])->save();   // what ProvisioningService::renew stamps

        $this->import($tenant, $map);

        $this->assertSame($plan->id, $order->fresh()->plan_id);
    }

    public function test_the_upload_offers_the_products_for_mapping_and_the_tap_records_one(): void
    {
        [$tenant, $panel] = $this->shop('v');
        $this->usePlansFixture();
        $plan = $this->localPlan($tenant, $panel);
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $admin->update(['meta' => ['awaiting' => 'migrationfile']]);

        $copy = tempnam(sys_get_temp_dir(), 'wizc').'.sql';
        copy($this->path, $copy);
        $this->onScreen(MigrationScreen::class, 'analyse', $this->uploadContext($tenant), $tenant, $copy);

        $wizard = $admin->fresh()->meta['migration_wizard'];
        $this->assertSame(['157', '160'], array_map('strval', array_keys($wizard['plans'])));
        $this->assertSame([], $wizard['planmap'], 'nothing mapped by reading the file');

        // Row 0 is product 157 (biggest first), addressed by position like the servers are.
        $this->onScreen(MigrationScreen::class, 'setPlan', $this->uploadContext($tenant), $tenant, 0, $plan->id);

        $this->assertSame(['157' => ['plan_id' => $plan->id]], $admin->fresh()->meta['migration_wizard']['planmap']);

        @unlink($copy);
    }

    // ── what a second run, an earlier customer and a bad row must not break ──

    /**
     * A customer who pressed /start in the new bot before the migration ran already existed, and the
     * wallet used to be written only onto customers the import created — so their old balance never
     * arrived. It arrives once, with a ledger row saying where it came from.
     */
    public function test_a_customer_who_was_here_before_the_migration_gets_their_old_balance_once(): void
    {
        [$tenant, $panel] = $this->shop();
        $early = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 111, 'first_name' => 'Ali']);
        $early->forceFill(['wallet_balance' => 1000])->save();
        $map = ['3' => ['panel_id' => $panel->id, 'location_id' => null]];

        $counts = $this->import($tenant, $map);
        $this->assertSame(51000, (int) $early->fresh()->wallet_balance);
        $this->assertSame(1, $counts['wallet_adjusted']);
        $moved = WalletTransaction::where('bot_user_id', $early->id)->where('type', 'adjustment')->sole();
        $this->assertSame(50000, (int) $moved->amount);
        $this->assertSame(51000, (int) $moved->balance_after);

        $this->import($tenant->fresh(), $map);
        $this->assertSame(51000, (int) $early->fresh()->wallet_balance, 'never the whole balance twice');
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $early->id)->where('type', 'adjustment')->count());
    }

    /**
     * The Thursday export follows two more days of the old bot: top-ups, spending. It moves exactly
     * that difference — onto whatever the customer has done here since, never over it.
     */
    public function test_a_newer_export_moves_only_what_changed_in_the_old_bot(): void
    {
        [$tenant, $panel] = $this->shop();
        $map = ['3' => ['panel_id' => $panel->id, 'location_id' => null]];
        $this->import($tenant, $map);

        $ali = BotUser::where('telegram_id', 111)->firstOrFail();
        $ali->forceFill(['wallet_balance' => 20000])->save();   // spent 30 000 here since

        file_put_contents($this->path, str_replace("'ali_tg', '50000'", "'ali_tg', '80000'", $this->fixture()));
        $this->import($tenant->fresh(), $map);

        $this->assertSame(50000, (int) $ali->fresh()->wallet_balance, '20 000 here + the 30 000 topped up there');
    }

    /**
     * Run 1 leaves a server unmapped, so the payment for a service on it mints an order of its own.
     * Run 2 maps it — as the report tells the seller to — and the payment moves to the service's
     * order. The stand-in used to stay behind as a second active order: the same sale, twice.
     */
    public function test_mapping_a_server_on_a_later_run_moves_its_payment_instead_of_counting_the_sale_twice(): void
    {
        [$tenant, $panel] = $this->shop();
        file_put_contents($this->path, str_replace(
            "'declined', NULL, '0.00', NULL);",
            "'declined', NULL, '0.00', NULL),\n('4', '111', 'BUY_SUB', '4', '50000', '1719379071', 'approved', NULL, '0.00', NULL);",
            $this->fixture(),
        ));

        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);
        $sales = (int) Order::query()->sales()->sum('amount');
        $standIn = Payment::whereJsonContains('payload->wizwiz->payment', '4')->sole()->order_id;

        $this->import($tenant->fresh(), [
            '3' => ['panel_id' => $panel->id, 'location_id' => null],
            '9' => ['panel_id' => $panel->id, 'location_id' => null],
        ]);

        $payment = Payment::whereJsonContains('payload->wizwiz->payment', '4')->sole();
        $this->assertSame(Account::where('external_id', 'unmapped-one')->value('order_id'), $payment->order_id);
        $this->assertNull(Order::find($standIn), 'the stand-in order goes');
        $this->assertSame($sales, (int) Order::query()->sales()->sum('amount'));
    }

    /** A referred customer who bought in the old bot already earned their referrer's one reward there. */
    public function test_a_referred_customer_who_already_bought_does_not_pay_their_referrer_again(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $sara = BotUser::where('telegram_id', 222)->firstOrFail();
        $this->assertNotNull($sara->referrer_id);
        $this->assertTrue((bool) ($sara->meta['referral_rewarded'] ?? false));
        // Nobody referred Ali, so there is nothing to settle.
        $this->assertArrayNotHasKey('referral_rewarded', BotUser::where('telegram_id', 111)->value('meta') ?? []);
    }

    /** A referred customer who never bought there still pays their referrer the first time they do. */
    public function test_a_referred_customer_who_never_bought_is_left_eligible(): void
    {
        [$tenant] = $this->shop();
        // No server mapped and Sara's only payment declined: she has bought nothing that arrives.
        $this->import($tenant, []);

        $this->assertFalse((bool) (BotUser::where('telegram_id', 222)->value('meta')['referral_rewarded'] ?? false));
    }

    /**
     * Every date column is a MySQL TIMESTAMP, which ends in 2038 — and in strict mode one «lifetime»
     * expiry refused its row. Milliseconds are read as the seconds they mean; a relative word is not
     * a stored date.
     */
    public function test_dates_the_database_cannot_hold_are_clamped_or_dropped(): void
    {
        $source = new class(new SqlDump($this->path)) extends MigrationSource
        {
            public static function label(): string
            {
                return 't';
            }

            public function matches(): bool
            {
                return false;
            }

            public function summary(): array
            {
                return [];
            }

            public function customers(): \Generator
            {
                yield from [];
            }

            public function walletMovements(): \Generator
            {
                yield from [];
            }

            public function services(): \Generator
            {
                yield from [];
            }

            public function payments(): \Generator
            {
                yield from [];
            }

            public function at(mixed $v): ?int
            {
                return $this->moment($v);
            }
        };

        $this->assertSame(1719379071, $source->at('1719379071000'), 'milliseconds');
        $this->assertSame(2145916800, $source->at('4102444800'), 'the year 2100, clamped inside TIMESTAMP');
        $this->assertSame(2145916800, $source->at('2099-01-01 00:00:00'));
        $this->assertNull($source->at('-1'));
        $this->assertNull($source->at('tomorrow'));
        $this->assertNull($source->at('0'));
    }

    /**
     * One row the database refuses used to abort the whole job half way — customers in, services
     * partial, payments never reached, the file already deleted. It now costs itself.
     */
    public function test_a_row_the_database_refuses_costs_only_itself(): void
    {
        [$tenant, $panel] = $this->shop();

        // A plan id that does not exist: every service on it fails its foreign key.
        $import = new ShopImport($tenant, new WizWizSource(new SqlDump($this->path)), 'wizwiz',
            ['3' => ['panel_id' => $panel->id, 'location_id' => null]], ['5' => ['plan_id' => 999999]]);
        $counts = $import->run();

        $this->assertSame(3, $counts['rows_failed']);
        $this->assertSame(0, $counts['services']);
        $this->assertNotNull($import->firstError);
        // …and everything else still arrived.
        $this->assertSame(2, $counts['users']);
        $this->assertSame(3, $counts['payments']);
        $this->assertSame(2, $counts['wallet']);
    }

    /** A panel or plan deleted between the mapping and the job is dropped, not a foreign-key abort. */
    public function test_the_job_drops_a_target_deleted_after_the_mapping(): void
    {
        [$tenant, $panel] = $this->shop();
        $job = new ShopImportJob($tenant->id, $this->path, 'wizwiz', [
            '3' => ['panel_id' => $panel->id, 'location_id' => null],
            '9' => ['panel_id' => 999999, 'location_id' => null],
            '7' => ['skip' => true],
        ], 900, ['5' => ['plan_id' => 999999]]);

        $reflected = new \ReflectionMethod($job, 'liveMaps');
        [$servers, $plans] = $reflected->invoke($job, $tenant);

        $this->assertSame(['3', '7'], array_map('strval', array_keys($servers)));
        $this->assertSame([], $plans);
    }

    /** A location that is gone, or belongs to another panel, is dropped — the server itself is kept. */
    public function test_the_job_drops_a_location_that_is_gone_but_keeps_its_server(): void
    {
        [$tenant, $panel] = $this->shop();
        [, $other] = $this->shop('b');
        $theirs = Location::create(['tenant_id' => $other->tenant_id, 'panel_id' => $other->id, 'name' => 'x']);
        $mine = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'y']);

        $job = new ShopImportJob($tenant->id, $this->path, 'wizwiz', [
            '3' => ['panel_id' => $panel->id, 'location_id' => $mine->id],
            '5' => ['panel_id' => $panel->id, 'location_id' => 999999],
            '6' => ['panel_id' => $panel->id, 'location_id' => $theirs->id],
        ], 900);
        [$servers] = (new \ReflectionMethod($job, 'liveMaps'))->invoke($job, $tenant);

        $this->assertSame($mine->id, $servers['3']['location_id']);
        $this->assertNull($servers['5']['location_id']);
        $this->assertNull($servers['6']['location_id']);
    }

    /**
     * A renewal names the service it renewed, and attaching it there dropped its money from revenue:
     * the service's order already carries the purchase. It keeps an order of its own.
     */
    public function test_a_renewal_payment_keeps_its_own_order(): void
    {
        [$tenant, $panel] = $this->shop();
        file_put_contents($this->path, str_replace(
            "'declined', NULL, '0.00', NULL);",
            "'declined', NULL, '0.00', NULL),\n('4', '111', 'RENEW_ACCOUNT', '1', '160000', '1719379071', 'approved', NULL, '0.00', NULL);",
            $this->fixture(),
        ));

        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $renewal = Payment::whereJsonContains('payload->wizwiz->payment', '4')->sole();
        $this->assertNotSame(Account::where('external_id', 'ali-vip')->value('order_id'), $renewal->order_id);
        $this->assertSame('renew', $renewal->order->type);
        $this->assertSame(2, Order::query()->sales()->where('amount', 160000)->count(), 'the purchase and the renewal');
    }

    public function test_a_server_the_seller_chose_to_skip_is_reported_as_skipped_not_unmapped(): void
    {
        [$tenant, $panel] = $this->shop();

        $counts = $this->import($tenant, [
            '3' => ['panel_id' => $panel->id, 'location_id' => null],
            '9' => ['skip' => true],
        ]);

        $this->assertSame(1, $counts['services_skipped']);
        $this->assertSame(0, $counts['services_unmapped']);
    }

    /** What happened here since the first run stays happened: a deleted service, a refunded order. */
    public function test_a_rerun_does_not_resurrect_a_deleted_service_or_revive_a_refunded_order(): void
    {
        [$tenant, $panel] = $this->shop();
        $map = ['3' => ['panel_id' => $panel->id, 'location_id' => null]];
        $this->import($tenant, $map);

        Account::where('external_id', 'old-one')->delete();
        $refunded = Account::where('external_id', 'ali-vip')->firstOrFail()->order;
        $refunded->forceFill(['status' => 'refunded'])->save();

        $counts = $this->import($tenant->fresh(), $map);

        $this->assertSame(0, Account::where('external_id', 'old-one')->count());
        $this->assertSame(1, $counts['services_removed']);
        $this->assertSame('refunded', $refunded->fresh()->status);
    }

    /**
     * A payment never resolved before the export will never be now. Imported `pending` it was a live
     * payment in this bot — the one the customer's next mini-app receipt attached itself to.
     */
    public function test_an_unresolved_payment_arrives_expired_not_pending(): void
    {
        [$tenant, $panel] = $this->shop();
        file_put_contents($this->path, str_replace("'declined', NULL", "'have_sent', NULL", $this->fixture()));

        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame('expired', Payment::whereJsonContains('payload->wizwiz->payment', '3')->sole()->status);
        $this->assertSame(0, Payment::where('status', 'pending')->count());
    }

    /** Imported moments are the moments they were — not three and a half hours early. */
    public function test_imported_dates_keep_their_instant_in_the_app_time_zone(): void
    {
        [$tenant, $panel] = $this->shop();
        $this->import($tenant, ['3' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame(1685823703, BotUser::where('telegram_id', 111)->firstOrFail()->created_at->getTimestamp());
        $this->assertSame(1719379071, Account::where('external_id', 'ali-vip')->firstOrFail()->created_at->getTimestamp());
    }

    /** Mirzabot's own «warned» and «on hold» are usable services, not undelivered invoices. */
    public function test_a_mirza_service_that_was_only_warned_is_still_imported(): void
    {
        [$tenant, $panel] = $this->shop();
        $path = $this->mirzaFixture();
        file_put_contents($path, str_replace("'30',NULL,'disabled')", "'30',NULL,'sendedwarn')", file_get_contents($path)));

        $this->importMirza($tenant, $path, ['🌱 اقتصادی' => ['panel_id' => $panel->id, 'location_id' => null]]);

        $this->assertSame('active', Account::where('external_id', '222_def')->value('status'));

        @unlink($path);
    }

    /** An upload nobody finished with does not sit on disk holding a shop's customer list forever. */
    public function test_the_purge_deletes_abandoned_migration_uploads(): void
    {
        $dir = storage_path('app/migrations');
        @mkdir($dir, 0700, true);
        $old = $dir.'/t0-test-old.sql';
        $fresh = $dir.'/t0-test-fresh.sql';
        file_put_contents($old, 'x');
        file_put_contents($fresh, 'x');
        touch($old, time() - 3 * 86400);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        @unlink($fresh);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** A plan of the seller's own, for the product map to point at. */
    private function localPlan(Tenant $tenant, Panel $panel): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '25GB',
            'duration_days' => 30, 'data_limit_gb' => 25, 'protocols' => ['vless'],
            'price_retail' => 175000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return $plan;
    }

    /** Swap the fixture for one shaped like the real dump: a `server_plans` table, and volume 0. */
    private function usePlansFixture(): void
    {
        file_put_contents($this->path, $this->plansFixture());
    }

    /**
     * A WizWiz dump the way the real ones come: the size lives in `server_plans`, `orders_list`
     * carries `volume`/`days` of 0, and one service has been cut off through `update_section`.
     */
    private function plansFixture(): string
    {
        $future = time() + 86400 * 30;

        return <<<SQL
        CREATE TABLE `users` (`id` int(11) NOT NULL, `userid` varchar(40) NOT NULL) ENGINE=MyISAM;
        INSERT INTO `users` (`id`, `userid`, `name`, `username`, `wallet`, `date`, `phone`, `refered_by`, `is_agent`) VALUES
        ('7', '111', 'Ali', 'ali_tg', '0', '1685823703', NULL, '0', '0');
        INSERT INTO `server_plans` (`id`, `server_id`, `inbound_id`, `limitip`, `title`, `protocol`, `days`, `volume`, `price`) VALUES
        ('157', '58', '4', '2', '۲۵ گیگ | بدون محدودیت کاربر', 'vless', '30', '25', '175000'),
        ('160', '58', '4', '0', 'اشتراک VIP (تانل)', 'vless', '1', '0', '0'),
        ('999', '58', '4', '1', 'محصول بازنشسته', 'vless', '30', '10', '90000');
        INSERT INTO `orders_list` (`id`, `userid`, `fileid`, `volume`, `days`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `update_section`) VALUES
        ('1', '111', '157', '0', '0', '58', '4', 'road-1', 'uuid-1', 'vless', '{$future}', '[]', '175000', '1', '1719379071', ''),
        ('2', '111', '157', '0', '0', '58', '4', 'road-2', 'uuid-2', 'vless', '{$future}', '[]', '175000', '1', '1719379071', 'قطع دسترسی'),
        ('3', '111', '157', '7', '0', '58', '4', 'road-3', 'uuid-3', 'vless', '{$future}', '[]', '175000', '1', '1719379071', 'تمدید کانفیگ'),
        ('4', '111', '160', '0', '0', '58', '4', 'road-4', 'uuid-4', 'vless', '{$future}', '[]', '0', '1', '1719379071', '');
        INSERT INTO `pays` (`id`, `user_id`, `type`, `order_id`, `price`, `request_date`, `state`, `digital_gate`, `tron_price`, `discount_code`) VALUES
        ('1', '111', 'BUY_SUB', '1', '175000', '1719379071', 'paid_with_wallet', NULL, '0.00', NULL);
        SQL;
    }

    /**
     * A fake bot whose current update is a document message from the admin.
     *
     * Handlers are deliberately NOT registered: processUpdate here exists only to give the bot a
     * current update, which is what `$context->user()` resolves from and what `editMessageText`
     * would fall back to. Registering them would send the upload back through receive() and out to
     * the network.
     */
    private function uploadContext(Tenant $tenant, int $telegramId = 900): Nutgram
    {
        $bot = Nutgram::fake();
        $bot->processUpdate((new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 77, 'date' => 1000,
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'document' => ['file_id' => 'f1', 'file_unique_id' => 'u1', 'file_name' => 'backup.sql', 'file_size' => 1024],
            ],
        ], Update::class));

        return $bot;
    }

    /** @return array{0:Tenant,1:Panel} */
    private function shop(string $suffix = 'a'): array
    {
        $tenant = Tenant::create([
            'slug' => "wiz-{$suffix}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$suffix}", 'bot_username' => "wizbot{$suffix}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE-1',
            'base_url' => "https://p{$suffix}.test", 'token' => 'x', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel];
    }

    private function import(Tenant $tenant, array $map = [], array $planMap = []): array
    {
        return (new ShopImport($tenant, new WizWizSource(new SqlDump($this->path)), 'wizwiz', $map, $planMap))->run();
    }

    /**
     * A miniature WizWiz dump carrying every shape the real one does.
     *
     * The DROP TABLE is here on purpose: it proves the reader treats the file as text. A migration
     * tool that executed a stranger's backup to read it would run that line against the shop it was
     * meant to fill.
     */
    private function fixture(): string
    {
        $future = time() + 86400 * 30;
        $past = time() - 86400 * 30;

        return <<<SQL
        -- WizWiz backup
        DROP TABLE IF EXISTS `bot_users`;
        CREATE TABLE `users` (`id` int(11) NOT NULL, `userid` varchar(40) NOT NULL) ENGINE=MyISAM;
        INSERT INTO `users` (`id`, `userid`, `name`, `username`, `wallet`, `date`, `phone`, `refered_by`, `is_agent`) VALUES
        ('7', '111', 'Ali', 'ali_tg', '50000', '1685823703', '09120000000', '0', '0'),
        ('8', '222', 'Sara', '', '0', '1685823800', NULL, '111', '1'),
        ('9', '', 'Ghost', 'ghost', '999', '1685823900', NULL, '0', '0');
        INSERT INTO `wallet_history` (`id`, `user_id`, `date`, `description`, `amount_in`, `amount_out`) VALUES
        ('1', '111', '1685823703', 'شارژ کارت به کارت', '100000', '0'),
        ('2', '111', '1685823800', 'خرید سرویس', '0', '50000');
        INSERT INTO `orders_list` (`id`, `userid`, `fileid`, `volume`, `days`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`) VALUES
        ('1', '111', '5', '50', '30', '3', '4', 'ali-vip', 'uuid-1', 'vless', '{$future}', '["vless:\\\\/\\\\/uuid-1@h:443"]', '160000', '1', '1719379071'),
        ('2', '222', '5', '0', '30', '3', '4', 'sara, (vip) — ali\\'s', 'uuid-2', 'vless', '{$future}', '[]', '90000', '1', '1719379071'),
        ('3', '111', '5', '10', '30', '3', '4', 'old-one', 'uuid-3', 'vless', '{$past}', '[]', '50000', '1', '1719379071'),
        ('4', '111', '5', '10', '30', '9', '4', 'unmapped-one', 'uuid-4', 'vless', '{$future}', '[]', '50000', '1', '1719379071');
        INSERT INTO `pays` (`id`, `user_id`, `type`, `order_id`, `price`, `request_date`, `state`, `digital_gate`, `tron_price`, `discount_code`) VALUES
        ('1', '111', 'BUY_SUB', '1', '160000', '1719379071', 'paid_with_wallet', NULL, '0.00', NULL),
        ('2', '111', 'INCREASE_WALLET', '0', '100000', '1719379071', 'approved', NULL, '0.00', NULL),
        ('3', '222', 'BUY_SUB', '0', '90000', '1719379071', 'declined', NULL, '0.00', NULL);
        SQL;
    }
}
