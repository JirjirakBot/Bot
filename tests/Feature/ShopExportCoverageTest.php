<?php

namespace Tests\Feature;

use App\Services\ShopExport\ExportCoverage;
use App\Services\ShopExport\ExportSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * «📦 خروجی کامل اطلاعات» must carry EVERY table and column of the shop's business data — and no
 * secret. Both halves are decisions somebody has to make when a migration lands, so both are pinned
 * here against the migrated schema, the way TenantIsolationTest pins the tenant scope:
 *
 *   • a new TABLE fails until it is exported (ExportCoverage::TABLES) or excluded with a reason;
 *   • a new COLUMN of an exported table fails until it is listed as exported or excluded with a reason.
 *
 * The allow-list in ExportSchema still decides what actually reaches the file; this is the audit that
 * nothing was forgotten on the way.
 */
class ShopExportCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function tables(): array
    {
        $names = array_map(fn (array $t) => (string) $t['name'], Schema::getTables());

        // sqlite's own bookkeeping; not a table any migration created.
        return array_values(array_filter($names, fn (string $n) => ! str_starts_with($n, 'sqlite_')));
    }

    public function test_every_table_is_either_exported_or_excluded_with_a_reason(): void
    {
        $unaccounted = [];
        foreach ($this->tables() as $table) {
            $exported = array_key_exists($table, ExportCoverage::TABLES);
            $excluded = array_key_exists($table, ExportCoverage::EXCLUDED_TABLES);

            if ($exported && $excluded) {
                $this->fail("[{$table}] is both exported and excluded — decide which.");
            }
            if (! $exported && ! $excluded) {
                $unaccounted[] = $table;
            }
        }

        $this->assertSame([], $unaccounted, "These tables are neither exported nor excluded from the shop export:\n  "
            .implode("\n  ", $unaccounted)
            ."\nExport them (ExportSchema + ShopExporter + ExportCoverage::TABLES) or add them to ExportCoverage::EXCLUDED_TABLES with a reason.");

        foreach (ExportCoverage::EXCLUDED_TABLES as $table => $reason) {
            $this->assertNotSame('', trim($reason), "[{$table}] is excluded without a reason.");
        }
    }

    public function test_the_coverage_lists_name_no_table_that_does_not_exist(): void
    {
        $tables = $this->tables();

        foreach (array_keys(ExportCoverage::TABLES + ExportCoverage::EXCLUDED_TABLES) as $table) {
            $this->assertContains($table, $tables, "[{$table}] is in ExportCoverage but not in the schema — a stale entry nobody will re-examine.");
        }
    }

    public function test_every_column_of_an_exported_table_is_either_exported_or_excluded_with_a_reason(): void
    {
        $problems = [];

        foreach (ExportCoverage::TABLES as $table => $audit) {
            $columns = Schema::getColumnListing($table);
            $exported = $audit['exported'];
            $excluded = array_keys($audit['excluded']);

            foreach (array_diff($columns, $exported, $excluded) as $column) {
                $problems[] = "{$table}.{$column} is new — export it or exclude it with a reason";
            }
            foreach (array_diff(array_merge($exported, $excluded), $columns) as $column) {
                $problems[] = "{$table}.{$column} is listed but the column does not exist";
            }
            foreach (array_intersect($exported, $excluded) as $column) {
                $problems[] = "{$table}.{$column} is both exported and excluded";
            }
            foreach ($audit['excluded'] as $column => $reason) {
                if (trim($reason) === '') {
                    $problems[] = "{$table}.{$column} is excluded without a reason";
                }
            }
            foreach (array_keys($audit['partial'] ?? []) as $column) {
                if (! in_array($column, $exported, true)) {
                    $problems[] = "{$table}.{$column} is marked partial but not exported";
                }
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_every_audited_table_names_real_sections_and_every_section_has_a_source(): void
    {
        $known = array_merge(array_keys(ExportSchema::SECTIONS), ['catalog', 'settings', 'manifest']);
        $used = [];

        foreach (ExportCoverage::TABLES as $table => $audit) {
            $this->assertNotEmpty($audit['sections'], "[{$table}] says it is exported but names no section.");
            foreach ($audit['sections'] as $section) {
                $this->assertContains($section, $known, "[{$table}] names an export section that does not exist: {$section}");
                $used[$section] = true;
            }
        }

        foreach (array_keys(ExportSchema::SECTIONS) as $section) {
            $this->assertArrayHasKey($section, $used, "Section [{$section}] has no source table in ExportCoverage::TABLES.");
        }
    }

    /** A credential column is never on an `exported` list — whatever else changes, these stay out. */
    public function test_no_credential_column_is_marked_exported(): void
    {
        $credential = '/(^password$|token|secret|credentials|^payload$|remember_token|file_id$|^raw$|^configs(_gz)?$)/';

        foreach (ExportCoverage::TABLES as $table => $audit) {
            foreach ($audit['exported'] as $column) {
                $this->assertDoesNotMatchRegularExpression($credential, $column, "{$table}.{$column} looks like a credential and is marked exported.");
            }
        }
    }
}
