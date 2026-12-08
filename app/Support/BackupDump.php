<?php

namespace App\Support;

use Generator;

/**
 * Another bot's backup, read as named tables of rows — whatever format the file actually is.
 *
 * WizWiz, Mirza and Foxima hand the seller a mysqldump; WizSky hands them one JSON document. The
 * migration sources only ever ask the same four questions of either («is this table here», «what
 * are its rows», «how many», «what columns»), so the format is this interface's business and not
 * theirs. See BackupFile::open() for which one a given upload becomes.
 */
interface BackupDump
{
    /**
     * @param  list<string>  $tables
     * @return array<string,int>
     */
    public function counts(array $tables): array;

    /** Does this backup contain a table by this name, with at least one row in it? */
    public function hasTable(string $table): bool;

    /** @return list<string> empty when there is no such table */
    public function columns(string $table): array;

    public function hasColumns(string $table, string ...$columns): bool;

    /** @return Generator<int, array<string,mixed>> */
    public function rows(string $table): Generator;
}
