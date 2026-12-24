<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports a gzipped SQL dump produced by {@see DatabaseDumper}, overwriting the current database.
 * Splits statements with a quote-aware scanner (so semicolons/newlines inside string literals do
 * not break statements) and disables FK checks for the duration. DESTRUCTIVE — the caller must gate
 * and confirm before invoking this.
 */
class SqlImporter
{
    public function __construct(private readonly ?string $connection = null) {}

    /** Bytes pulled off the gzip stream per read. Peak memory is this plus one statement. */
    private const READ_CHUNK = 262144;

    /**
     * Import a gzipped dump by STREAMING it.
     *
     * This used to hold the whole restore in memory four times over: the compressed file
     * (file_get_contents), the decompressed SQL (gzdecode), a preg_replace copy, and then an array
     * of every statement in the dump. A few hundred MB of backup needed gigabytes of PHP heap — and
     * this is the disaster-recovery path, the worst possible place to run out of memory. The old
     * splitter also walked the SQL one character at a time with `$buf .= $c`, which on a large dump
     * is slow enough to look like a hang.
     *
     * @throws RuntimeException on an unreadable/invalid gzip file
     */
    public function importGz(string $path): int
    {
        $gz = @gzopen($path, 'rb');
        if ($gz === false) {
            throw new RuntimeException('فایل پشتیبان قابل خواندن نیست.');
        }

        // gzopen accepts plain files too, so verify this really is gzip before touching the DB.
        $magic = @file_get_contents($path, false, null, 0, 2);
        if ($magic !== "\x1f\x8b") {
            gzclose($gz);
            throw new RuntimeException('فایل پشتیبان یک فایل gzip معتبر نیست.');
        }

        try {
            return $this->runStatements($this->streamStatements($gz));
        } finally {
            gzclose($gz);
        }
    }

    /**
     * Yield one complete SQL statement at a time from an open gzip handle, so only the current
     * statement is ever in memory.
     *
     * @param  resource  $gz
     * @return \Generator<int, string>
     */
    private function streamStatements($gz): \Generator
    {
        $buf = '';
        $inString = false;
        $quote = '';

        while (! gzeof($gz)) {
            $block = gzread($gz, self::READ_CHUNK);
            if ($block === false || $block === '') {
                break;
            }

            $len = strlen($block);
            $start = 0;
            for ($i = 0; $i < $len; $i++) {
                $c = $block[$i];

                if ($inString) {
                    if ($c === '\\') {
                        $i++;   // the escaped character is part of the literal, never a delimiter

                        continue;
                    }
                    if ($c === $quote) {
                        $inString = false;
                    }

                    continue;
                }

                if ($c === "'" || $c === '"') {
                    $inString = true;
                    $quote = $c;
                } elseif ($c === ';') {
                    // Append in slices rather than character by character.
                    yield $buf.substr($block, $start, $i - $start);
                    $buf = '';
                    $start = $i + 1;
                }
            }

            $buf .= substr($block, $start);
        }

        if (trim($buf) !== '') {
            yield $buf;
        }
    }

    /**
     * Run every statement in an in-memory dump. Kept for callers that already hold the SQL as a
     * string (tests, small fixtures); importGz() is the streaming path for real backups.
     */
    public function importSql(string $sql): int
    {
        return $this->runStatements($this->split($sql));
    }

    /**
     * Execute a stream of statements with foreign keys disabled. Accepts a generator, so a
     * streamed restore never has more than one statement resident.
     *
     * @param  iterable<int, string>  $statements
     */
    private function runStatements(iterable $statements): int
    {
        $db = DB::connection($this->connection);
        $driver = $db->getDriverName();

        $this->toggleForeignKeys($db, $driver, false);
        $ran = 0;
        $generated = [];   // table => its computed columns, read once the dump has created it
        try {
            foreach ($statements as $statement) {
                // Comment lines are stripped per statement rather than with one preg_replace over
                // the whole dump, which was itself a full extra copy of it.
                $statement = trim((string) preg_replace('/^\s*--.*$/m', '', $statement));
                if ($statement === '') {
                    continue;
                }
                if (preg_match('/^INSERT INTO `([^`]+)` \(/', $statement, $m) === 1) {
                    $generated[$m[1]] ??= DatabaseDumper::generatedColumns($db, $m[1]);
                    $statement = self::withoutColumns($statement, $generated[$m[1]]);
                } elseif (preg_match('/^(?:DROP|CREATE) TABLE (?:IF EXISTS )?[`"]?([^`"\s(]+)/i', $statement, $m) === 1) {
                    unset($generated[$m[1]]);
                }
                $db->unprepared($statement);
                $ran++;
            }
        } finally {
            $this->toggleForeignKeys($db, $driver, true);
        }

        return $ran;
    }

    /**
     * Take computed columns out of one of DatabaseDumper's INSERTs. Dumps made between the release that
     * added such a column (`discount_codes.live_code`) and the one that taught the dumper to skip it
     * carry its value, and the database refuses the whole row — those backups must still restore.
     *
     * @param  list<string>  $columns
     */
    private static function withoutColumns(string $statement, array $columns): string
    {
        if ($columns === [] || preg_match('/^(INSERT INTO `[^`]+` \()([^)]*)(\) VALUES \()/', $statement, $m) !== 1) {
            return $statement;
        }
        $names = explode(',', str_replace('`', '', $m[2]));
        if (array_intersect($names, $columns) === []) {
            return $statement;
        }

        // The values as they are written — a quoted literal or a bare word — so nothing is re-escaped.
        $body = substr($statement, strlen($m[0]), -1);
        $values = [];
        $start = 0;
        $quoted = false;
        for ($i = 0, $len = strlen($body); $i < $len; $i++) {
            if ($quoted && $body[$i] === '\\') {
                $i++;
            } elseif ($body[$i] === "'") {
                $quoted = ! $quoted;
            } elseif (! $quoted && $body[$i] === ',') {
                $values[] = substr($body, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $values[] = substr($body, $start);
        if (count($values) !== count($names)) {
            return $statement;   // not one of ours: let the database judge it
        }

        $keep = array_diff($names, $columns);

        return $m[1].'`'.implode('`,`', $keep).'`'.$m[3].implode(',', array_intersect_key($values, $keep)).')';
    }

    private function toggleForeignKeys($db, string $driver, bool $on): void
    {
        if ($driver === 'mysql') {
            $db->unprepared('SET FOREIGN_KEY_CHECKS='.($on ? '1' : '0'));
        } elseif ($driver === 'sqlite') {
            $db->unprepared('PRAGMA foreign_keys = '.($on ? 'ON' : 'OFF'));
        }
    }

    /**
     * Split a SQL script into statements on top-level semicolons, ignoring semicolons and
     * newlines that appear inside '...' or "..." string literals (handles \\ escapes and doubled
     * quotes).
     *
     * @return array<int,string>
     */
    private function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $inString = false;
        $quote = '';

        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $buf .= $c;

            if ($inString) {
                if ($c === '\\' && $i + 1 < $len) {
                    $buf .= $sql[++$i]; // consume the escaped char verbatim

                    continue;
                }
                if ($c === $quote) {
                    $inString = false;
                }

                continue;
            }

            if ($c === "'" || $c === '"') {
                $inString = true;
                $quote = $c;
            } elseif ($c === ';') {
                $out[] = substr($buf, 0, -1);
                $buf = '';
            }
        }

        if (trim($buf) !== '') {
            $out[] = $buf;
        }

        return $out;
    }
}
