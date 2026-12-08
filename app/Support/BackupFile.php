<?php

namespace App\Support;

/**
 * Which reader an uploaded backup needs, decided by its bytes.
 *
 * Not by its name: Telegram's filename is the sender's to choose, and a seller who renamed
 * `backup.json` to `backup.sql` because the screen asked for one still sent a JSON document. A file
 * whose first meaningful character opens an object is JSON; everything else is read as a mysqldump,
 * which is what every SQL-producing bot hands over.
 */
final class BackupFile
{
    public static function open(string $path): BackupDump
    {
        return self::isJson($path) ? new JsonDump($path) : new SqlDump($path);
    }

    public static function isJson(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $head = (string) fread($handle, 512);
        fclose($handle);

        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
        }

        return str_starts_with(ltrim($head), '{');
    }
}
