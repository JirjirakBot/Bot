<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Portable, version-agnostic SQL dumper over the existing PDO connection — no `mysqldump`
 * binary required. Writes a gzipped `.sql.gz` (schema via SHOW CREATE TABLE, data via chunked
 * INSERTs). Fine for the application database; not intended for huge binary blobs.
 */
class DatabaseDumper
{
    public function __construct(private readonly ?string $connection = null) {}

    /** Dump the whole database to a gzipped file at $path. Returns $path. */
    public function dumpTo(string $path): string
    {
        $db = DB::connection($this->connection);
        $driver = $db->getDriverName();
        $pdo = $db->getPdo();
        $name = $db->getDatabaseName();

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        // For InnoDB/MySQL, read every table inside one consistent snapshot so a backup taken
        // while the app is writing is still a coherent point-in-time image.
        $consistent = $driver === 'mysql';
        if ($consistent) {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        }

        $gz = gzopen($path, 'wb9');
        gzwrite($gz, "-- Backup of database `{$name}` ({$driver})\n");
        if ($driver === 'mysql') {
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n");
        }

        try {
            foreach ($this->tables($db, $driver) as $table) {
                gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n".$this->createStatement($db, $driver, $table).";\n\n");

                // Keyset pagination, not OFFSET. Two separate reasons, and the second is the
                // serious one:
                //
                //  1. `LIMIT n OFFSET k` makes the database walk and discard k rows before it
                //     returns anything, so dumping a table costs O(rows²). Measured on a live
                //     server: `SELECT * FROM wallet_transactions LIMIT ? OFFSET ?` examined 22,672
                //     rows per call and 26.4 MILLION rows in a day — for a table holding 45,363.
                //     It was the single largest source of row reads in the database, ahead of
                //     everything the bot itself does.
                //
                //  2. There was no ORDER BY. Without one the engine may return rows in any order
                //     it likes, and it is free to choose differently between two calls — so
                //     consecutive pages could overlap or leave a gap, and the dump would silently
                //     contain a duplicated row or be missing one. A backup that is quietly wrong
                //     is worse than a slow one, because it is discovered while restoring.
                //
                // Ordering by the primary key and remembering the last one read fixes both: each
                // page is an index range scan, and the order is total, so no row can be read twice
                // or skipped. A table with no single-column key falls back to the old paging, with
                // an explicit order so at least it is deterministic.
                $limit = 500;
                $key = $this->primaryKey($db, $table);
                $generated = array_flip(self::generatedColumns($db, $table));
                $after = null;

                do {
                    if ($key !== null) {
                        $where = $after === null ? '' : "WHERE `{$key}` > ".$pdo->quote((string) $after).' ';
                        $rows = $db->select("SELECT * FROM `{$table}` {$where}ORDER BY `{$key}` ASC LIMIT {$limit}");
                    } else {
                        $rows = $db->select("SELECT * FROM `{$table}` ORDER BY 1 ASC LIMIT {$limit} OFFSET ".(int) $after);
                    }

                    foreach ($rows as $r) {
                        $r = array_diff_key((array) $r, $generated);
                        $cols = '`'.implode('`,`', array_keys($r)).'`';
                        $vals = implode(',', array_map(
                            fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v),
                            array_values($r),
                        ));
                        gzwrite($gz, "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals});\n");

                        if ($key !== null) {
                            $after = $r[$key] ?? $after;
                        }
                    }

                    if ($key === null) {
                        $after = (int) $after + $limit;
                    }
                } while (count($rows) === $limit);

                gzwrite($gz, "\n");
            }
        } finally {
            if ($driver === 'mysql') {
                gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            }
            gzclose($gz);
            if ($consistent) {
                $pdo->exec('ROLLBACK'); // read-only snapshot — release it
            }
        }

        return $path;
    }

    /**
     * The single-column primary key to page by, or null when the table has none (or a composite).
     *
     * Asked per table rather than assumed to be `id`, because a pivot table with a composite key
     * would page wrongly on either half of it — and answering null there is what makes the caller
     * fall back instead of producing a dump that looks fine and is missing rows.
     */
    private function primaryKey($db, string $table): ?string
    {
        try {
            foreach ($db->getSchemaBuilder()->getIndexes($table) as $index) {
                if (($index['primary'] ?? false) && count($index['columns'] ?? []) === 1) {
                    return (string) $index['columns'][0];
                }
            }
        } catch (\Throwable) {
            // A driver that cannot describe its indexes is not a reason to abandon the backup.
        }

        return null;
    }

    /**
     * The columns the database computes itself. They are part of the schema, never of the data: an
     * INSERT that names one is refused, and a dump that holds one stops half way through its restore.
     *
     * @return list<string>
     */
    public static function generatedColumns(Connection $db, string $table): array
    {
        return array_values(array_column(
            array_filter($db->getSchemaBuilder()->getColumns($table), fn (array $c) => ($c['generation'] ?? null) !== null),
            'name',
        ));
    }

    /** @return array<int,string> */
    private function tables($db, string $driver): array
    {
        if ($driver === 'sqlite') {
            return array_map(fn ($r) => $r->name, $db->select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"));
        }

        return array_map(fn ($r) => array_values((array) $r)[0], $db->select('SHOW TABLES'));
    }

    private function createStatement($db, string $driver, string $table): string
    {
        if ($driver === 'sqlite') {
            $row = (array) $db->select('SELECT sql FROM sqlite_master WHERE name = ?', [$table])[0];

            return (string) ($row['sql'] ?? '');
        }
        $row = (array) $db->select("SHOW CREATE TABLE `{$table}`")[0];

        return $row['Create Table'] ?? array_values($row)[1];
    }
}
