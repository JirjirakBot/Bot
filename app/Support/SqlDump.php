<?php

namespace App\Support;

use Generator;
use RuntimeException;

/**
 * Reading rows out of somebody else's mysqldump, WITHOUT executing a line of it.
 *
 * The obvious way to read a foreign backup is to load it into a database and query it. That is
 * exactly what must not happen here: this file is a stranger's schema, it arrives from whoever the
 * seller got it from, and SqlImporter — the class that does execute SQL — overwrites the database it
 * is pointed at. A migration tool that runs untrusted `DROP TABLE`/`INSERT` statements to read a
 * customer list is a way to lose the shop it was meant to fill.
 *
 * So this parses. It understands exactly one construct — `INSERT INTO \`t\` (\`c\`, …) VALUES (…),(…);`
 * — and everything else in the file (schema, locks, session variables, comments, triggers) is skipped
 * without being interpreted. The worst a malicious dump can do is produce rows the importer then
 * validates.
 *
 * ── Why it streams ──────────────────────────────────────────────────────────────────────────
 *
 * The dump this was built against is 10 MB, which would fit in memory. A shop three years older is
 * not, and the failure mode of loading it whole is an out-of-memory abort part-way through a
 * migration — the one operation where a half-finished run is worst. It reads a fixed buffer and
 * yields one row at a time, so peak memory is the buffer plus the longest single row, whatever the
 * file weighs.
 *
 * ── The scanner ─────────────────────────────────────────────────────────────────────────────
 *
 * mysqldump quotes with single quotes and escapes with backslashes, so a naive `explode(',')` breaks
 * on the first Persian service name containing a comma and a naive `)` search breaks on the first
 * one containing a bracket. Both are common. The scanner tracks quote state and escapes, which is
 * the whole reason it is a character loop rather than a regular expression.
 */
final class SqlDump implements BackupDump
{
    /** Bytes pulled off the file per read. Peak memory is this plus the current row. */
    private const READ_CHUNK = 262144;

    public function __construct(private readonly string $path)
    {
        if (! is_readable($this->path)) {
            throw new RuntimeException('فایل پشتیبان قابل خواندن نیست.');
        }
    }

    /**
     * How many rows each of these tables holds.
     *
     * Used to show the seller what is in the file BEFORE anything is written — «۵۱۶۸ کاربر، ۴۵۲۴
     * سرویس» is the difference between a migration they can sanity-check and one they must take on
     * faith. One pass per table; a source that needs more out of the same read does it itself.
     *
     * @param  list<string>  $tables
     * @return array<string,int>
     */
    public function counts(array $tables): array
    {
        $counts = [];

        foreach ($tables as $table) {
            $counts[$table] = 0;
            foreach ($this->rows($table) as $_) {
                $counts[$table]++;
            }
        }

        return $counts;
    }

    /** Does this dump contain a table by this name, with at least one row in it? */
    public function hasTable(string $table): bool
    {
        foreach ($this->rows($table) as $_) {
            return true;
        }

        return false;
    }

    /**
     * The columns a table was declared with — for telling two forks of the same bot apart.
     *
     * `hasTable()` cannot do it: Foxima is a Mirzabot fork whose tables have the same NAMES, and the
     * columns its fork added (`invoice.source_panel_code`, `Payment_report.crypto_iranian_mode`) are
     * the only thing in the file that says which of the two produced it. Read from `CREATE TABLE`
     * rather than from a row, so an empty table still identifies itself — a shop that has never
     * taken a crypto payment still has the column.
     *
     * @return list<string> empty when the dump has no such table, or is data-only
     */
    public function columns(string $table): array
    {
        return $this->declaredColumns($table) ?? [];
    }

    /** Does this dump's `$table` declare all of these columns? */
    public function hasColumns(string $table, string ...$columns): bool
    {
        $declared = $this->columns($table);

        foreach ($columns as $column) {
            if (! in_array($column, $declared, true)) {
                return false;
            }
        }

        return $columns !== [];
    }

    /**
     * Every row of one table, as column => value, with SQL NULL as PHP null.
     *
     * A generator so the caller decides how much to hold. Values come back as strings (or null)
     * because that is what the file contains and what the importer wants to cast deliberately —
     * a `volume` of `0` meaning «take it from the plan» is a decision, not a type.
     *
     * @return Generator<int, array<string,?string>>
     */
    public function rows(string $table): Generator
    {
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('فایل پشتیبان قابل خواندن نیست.');
        }

        // Matched against the raw text, so the table name is escaped: a caller cannot turn a table
        // name into a pattern that matches somebody else's INSERT. The trailing backtick is what
        // keeps `user` from also matching `user_settings`.
        $needle = 'INSERT INTO `'.$table.'`';

        // Two dialects of the same statement, and both are in the wild: WizWiz's dump names its
        // columns («INSERT INTO `users` (`id`, …) VALUES»), Mirza's does not («INSERT INTO `user`
        // VALUES»). Without the header the column names have to come from the CREATE TABLE, so it
        // is read once, up front, and only when it is actually needed.
        $declared = null;

        try {
            $buffer = '';

            while (! feof($handle) || $buffer !== '') {
                if (! feof($handle) && strlen($buffer) < self::READ_CHUNK) {
                    $chunk = fread($handle, self::READ_CHUNK);
                    if ($chunk === false) {
                        break;
                    }
                    $buffer .= $chunk;
                }

                $at = strpos($buffer, $needle);
                if ($at === false) {
                    if (feof($handle)) {
                        break;
                    }
                    // Keep a tail long enough that a header split across two reads still matches.
                    $keep = strlen($needle) + 8;
                    $buffer = strlen($buffer) > $keep ? substr($buffer, -$keep) : $buffer;

                    continue;
                }

                $buffer = substr($buffer, $at + strlen($needle));

                // Enough to tell «(`a`, `b`) VALUES» from «VALUES» apart, whatever the read boundary.
                while (strlen($buffer) < 16 && $this->top($handle, $buffer)) {
                    // topping up
                }

                if (str_starts_with(ltrim($buffer), '(')) {
                    // The column list, then the tuples. Both may run past the current buffer, so
                    // each read tops it up rather than assuming the statement arrived whole.
                    $columns = $this->readColumns($handle, $buffer);
                } else {
                    $columns = $declared ??= $this->declaredColumns($table);
                    // Skip to the first tuple's opening bracket, past the VALUES keyword.
                    while (($open = strpos($buffer, '(')) === false) {
                        if (! $this->top($handle, $buffer)) {
                            break 2;
                        }
                    }
                    $buffer = substr($buffer, $open + 1);
                }

                if ($columns === null || $columns === []) {
                    break;
                }

                foreach ($this->readTuples($handle, $buffer) as $values) {
                    // A row whose arity does not match the header is not this statement's row —
                    // skipped rather than zipped into a wrong-keyed array that the importer would
                    // then write somebody's phone number into the wrong column of.
                    if (count($values) === count($columns)) {
                        yield array_combine($columns, $values);
                    }
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The column names a table was DECLARED with, for the dumps whose INSERTs omit them.
     *
     * Read from `CREATE TABLE`, in declaration order — which is the order an unheadered INSERT
     * supplies its values in, and the only place that order is written down. Lines that do not begin
     * with a backticked name (`PRIMARY KEY`, `KEY`, `CONSTRAINT`) are not columns and are skipped,
     * which is what stops an index name being read as one and shifting every value by a column.
     *
     * @return list<string>|null
     */
    private function declaredColumns(string $table): ?array
    {
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            return null;
        }

        $needle = 'CREATE TABLE `'.$table.'` (';

        try {
            $buffer = '';
            $inside = false;

            while (! feof($handle) || $buffer !== '') {
                if (! feof($handle) && strlen($buffer) < self::READ_CHUNK) {
                    $chunk = fread($handle, self::READ_CHUNK);
                    if ($chunk === false || $chunk === '') {
                        if (! $inside) {
                            return null;
                        }
                        break;
                    }
                    $buffer .= $chunk;
                }

                if (! $inside) {
                    $at = strpos($buffer, $needle);
                    if ($at === false) {
                        if (feof($handle)) {
                            return null;
                        }
                        $keep = strlen($needle) + 8;
                        $buffer = strlen($buffer) > $keep ? substr($buffer, -$keep) : $buffer;

                        continue;
                    }
                    $buffer = substr($buffer, $at + strlen($needle));
                    $inside = true;
                }

                // The whole definition, which for a 48-column table is still only a few kilobytes.
                if (($end = strpos($buffer, "\n)")) !== false) {
                    $buffer = substr($buffer, 0, $end);
                    break;
                }
                if (feof($handle)) {
                    break;
                }
            }

            preg_match_all('/^\s*`([^`]+)`/m', $buffer, $m);

            return $m[1] === [] ? null : $m[1];
        } finally {
            fclose($handle);
        }
    }

    /**
     * `\`id\`, \`userid\`, …) VALUES` — consumed up to and including the VALUES keyword.
     *
     * @return list<string>|null
     */
    private function readColumns($handle, string &$buffer): ?array
    {
        while (($close = strpos($buffer, ')')) === false) {
            if (! $this->top($handle, $buffer)) {
                return null;
            }
        }

        $header = substr($buffer, 0, $close);
        $buffer = substr($buffer, $close + 1);

        // Skip whatever sits between `)` and the first `(` of the first tuple — ` VALUES`, newlines.
        while (($open = strpos($buffer, '(')) === false) {
            if (! $this->top($handle, $buffer)) {
                return null;
            }
        }
        $buffer = substr($buffer, $open + 1);

        preg_match_all('/`([^`]+)`/', $header, $m);

        return $m[1];
    }

    /**
     * Yield each tuple's values until the statement's terminating `;`.
     *
     * Enters positioned just after the first tuple's opening bracket, and leaves the buffer just
     * after the `;`, so the outer loop can look for the next INSERT.
     *
     * @return Generator<int, list<?string>>
     */
    private function readTuples($handle, string &$buffer): Generator
    {
        $values = [];
        $current = '';
        $quoted = false;
        $escaped = false;
        $i = 0;

        while (true) {
            if ($i >= strlen($buffer)) {
                $buffer = substr($buffer, $i);
                $i = 0;
                if (! $this->top($handle, $buffer)) {
                    return;
                }
            }

            $char = $buffer[$i++];

            if ($escaped) {
                $current .= $this->unescape($char);
                $escaped = false;

                continue;
            }

            if ($quoted) {
                if ($char === '\\') {
                    $escaped = true;

                    continue;
                }
                if ($char === "'") {
                    $quoted = false;

                    continue;
                }
                $current .= $char;

                continue;
            }

            if ($char === "'") {
                // A quote opening a value marks it as a STRING, which is how `''` stays an empty
                // string rather than becoming null the way an unquoted NULL does.
                $quoted = true;
                $current = $current === '' ? '' : $current;

                continue;
            }

            if ($char === ',') {
                $values[] = $this->literal($current);
                $current = '';

                continue;
            }

            if ($char === ')') {
                $values[] = $this->literal($current);
                yield $values;

                $values = [];
                $current = '';

                // Either `,(` for the next tuple, or `;` ending the statement.
                while (true) {
                    if ($i >= strlen($buffer)) {
                        $buffer = substr($buffer, $i);
                        $i = 0;
                        if (! $this->top($handle, $buffer)) {
                            return;
                        }
                    }
                    $next = $buffer[$i++];
                    if ($next === '(') {
                        break;
                    }
                    if ($next === ';') {
                        $buffer = substr($buffer, $i);

                        return;
                    }
                    // Whitespace and the separating comma — skipped.
                }

                continue;
            }

            $current .= $char;
        }
    }

    /** Top the buffer up from the file. False when there is nothing left to read. */
    private function top($handle, string &$buffer): bool
    {
        if (feof($handle)) {
            return false;
        }

        $chunk = fread($handle, self::READ_CHUNK);
        if ($chunk === false || $chunk === '') {
            return false;
        }

        $buffer .= $chunk;

        return true;
    }

    /** An unquoted token: `NULL` is null, everything else is its own text. */
    private function literal(string $raw): ?string
    {
        $trimmed = trim($raw);

        return strcasecmp($trimmed, 'NULL') === 0 ? null : $trimmed;
    }

    /** mysqldump's backslash escapes, as the characters they stand for. */
    private function unescape(string $char): string
    {
        return match ($char) {
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            '0' => "\0",
            'b' => chr(8),
            'Z' => chr(26),
            default => $char,   // \' \" \\ and anything else stand for themselves
        };
    }
}
