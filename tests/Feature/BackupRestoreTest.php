<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Services\DatabaseDumper;
use App\Services\SafeRestore;
use App\Services\SqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** Full-DB dump + restore used by the super-admin Backups page. */
class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A restore either produces a database the app can serve, or says so and names the snapshot.
     *
     * Statements are applied one at a time with foreign keys off, and MySQL commits DDL implicitly,
     * so there is no transaction to roll back — a failure part-way leaves the database half from
     * the dump and half from before. That is worse than a refused restore, and it used to surface
     * as a bare exception that never mentioned the pre-restore snapshot sitting right there.
     */
    public function test_a_broken_dump_names_the_snapshot_it_can_be_rolled_back_to(): void
    {
        Tenant::create(['name' => 'Before', 'slug' => 'before-'.uniqid()]);

        $broken = storage_path('app/backups/broken-'.uniqid().'.sql.gz');
        @mkdir(dirname($broken), 0775, true);
        file_put_contents($broken, gzencode('THIS IS NOT SQL AT ALL;'));

        try {
            (new SafeRestore)->restore($broken);
            $this->fail('a dump of garbage must not report success');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pre-restore', $e->getMessage(), 'the snapshot path is named');
        } finally {
            @unlink($broken);
        }
    }

    /** A dump that applies cleanly but leaves no usable schema must still be caught. */
    public function test_a_dump_that_applies_but_destroys_a_core_table_is_reported(): void
    {
        Tenant::create(['name' => 'Before', 'slug' => 'before-'.uniqid()]);

        // Valid SQL that runs without error and leaves the app unable to work.
        $bad = storage_path('app/backups/bad-'.uniqid().'.sql.gz');
        @mkdir(dirname($bad), 0775, true);
        file_put_contents($bad, gzencode('DROP TABLE IF EXISTS accounts;'));

        try {
            (new SafeRestore)->restore($bad);
            $this->fail('a restore that removes a core table is not a successful restore');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('accounts', $e->getMessage());
            $this->assertStringContainsString('pre-restore', $e->getMessage());
        } finally {
            @unlink($bad);
        }
    }

    public function test_statement_splitter_respects_string_literals(): void
    {
        $m = new ReflectionMethod(SqlImporter::class, 'split');
        $sql = implode("\n", [
            "INSERT INTO t VALUES ('a;b');",          // semicolon inside a string
            "INSERT INTO t VALUES ('line1\nline2');", // newline inside a string
            "INSERT INTO t VALUES ('it\\'s; ok');",   // escaped quote + semicolon
            "CREATE TABLE x (\n  a int\n);",          // multi-line statement
        ]);

        $stmts = array_values(array_filter(array_map('trim', $m->invoke(new SqlImporter, $sql))));

        $this->assertCount(4, $stmts, 'semicolons/newlines inside strings must not split statements');
    }

    public function test_dump_then_restore_round_trip(): void
    {
        $tenant = Tenant::create(['name' => 'RoundTrip', 'slug' => 'rt-'.uniqid()]);
        $id = $tenant->id;

        $path = storage_path('app/backups/test-'.uniqid().'.sql.gz');
        (new DatabaseDumper)->dumpTo($path);
        $this->assertFileExists($path);
        $this->assertSame("\x1f\x8b", substr((string) file_get_contents($path), 0, 2), 'file is gzip');

        // Mutate the DB, then restore from the dump.
        Tenant::where('id', $id)->delete();
        $this->assertDatabaseMissing('tenants', ['id' => $id]);

        $count = (new SqlImporter)->importGz($path);

        $this->assertGreaterThan(0, $count);
        $this->assertDatabaseHas('tenants', ['id' => $id, 'name' => 'RoundTrip']);

        @unlink($path);
    }

    /** `discount_codes.live_code` is computed by the database: a dump that carries it could never be restored. */
    public function test_a_shop_with_a_discount_code_restores(): void
    {
        $tenant = Tenant::create(['name' => 'Codes', 'slug' => 'codes-'.uniqid()]);
        $code = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'NOWRUZ', 'type' => 'percent', 'value' => 10]);
        $path = storage_path('app/backups/test-'.uniqid().'.sql.gz');
        (new DatabaseDumper)->dumpTo($path);
        $sql = (string) gzdecode((string) file_get_contents($path));
        $this->assertDoesNotMatchRegularExpression('/INSERT INTO `discount_codes` \([^)]*live_code/', $sql);
        $code->delete();

        // Only the table's own rows: inside a test's transaction sqlite keeps foreign keys on, and a
        // full restore would cascade over them.
        preg_match_all('/^INSERT INTO `discount_codes` .*;$/m', $sql, $rows);
        (new SqlImporter)->importSql(implode("\n", $rows[0]));

        $this->assertSame('NOWRUZ', DiscountCode::findOrFail($code->id)->live_code, 'the database computes it again');
        @unlink($path);
    }

    /** Backups made while the dumper still wrote the computed column are out there, and must restore too. */
    public function test_an_older_dump_that_carries_the_computed_column_still_restores(): void
    {
        $tenant = Tenant::create(['name' => 'Codes', 'slug' => 'codes-'.uniqid()]);

        (new SqlImporter)->importSql('INSERT INTO `discount_codes` (`id`,`tenant_id`,`code`,`type`,`value`,`live_code`,`campaign_name`) VALUES '
            ."('77','{$tenant->id}','A,B','percent','10','A,B','it''s, \"x\" (1)');");

        $code = DiscountCode::findOrFail(77);
        $this->assertSame(['A,B', 'A,B', 'it\'s, "x" (1)'], [$code->code, $code->live_code, $code->campaign_name]);
    }

    /**
     * Every row exactly once, across the page boundary.
     *
     * The dump paged with `LIMIT n OFFSET k` and no ORDER BY, which is not merely slow — the
     * engine may order two calls differently, so consecutive pages could overlap or leave a gap
     * and the dump would quietly contain a duplicate or be missing a row. That is discovered while
     * restoring, which is the worst possible moment.
     */
    public function test_the_dump_contains_every_row_exactly_once_across_pages(): void
    {
        $tenant = Tenant::create([
            'slug' => 'pagecheck', 'name' => 'S', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        // More rows than one page (the dumper reads 500 at a time), so paging is exercised.
        $ids = [];
        for ($i = 0; $i < 520; $i++) {
            $ids[] = BotUser::create([
                'tenant_id' => $tenant->id, 'telegram_id' => 900000 + $i, 'first_name' => "U{$i}",
            ])->id;
        }

        $path = sys_get_temp_dir().'/dump-pages-'.uniqid().'.sql.gz';
        (new DatabaseDumper)->dumpTo($path);
        $sql = (string) gzdecode((string) file_get_contents($path));
        @unlink($path);

        $lines = array_values(array_filter(
            explode("\n", $sql),
            fn (string $l) => str_starts_with($l, 'INSERT INTO `bot_users`'),
        ));

        $this->assertCount(520, $lines, 'a page boundary lost or repeated rows');
        $this->assertCount(520, array_unique($lines), 'the dump contains a duplicated row');
    }
}
