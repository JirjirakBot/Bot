<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Restores a (possibly encrypted) gzipped dump AFTER first taking a snapshot of the current
 * database — so a bad or wrong restore is always recoverable. Auto-decrypts encrypted uploads.
 */
class SafeRestore
{
    /**
     * Tables the app cannot function without. A restore that leaves any of them unreadable did not
     * produce a working database, whatever the statement count said.
     */
    private const CORE_TABLES = ['migrations', 'tenants', 'bot_users', 'orders', 'accounts', 'payments'];

    public function __construct(private readonly ?string $connection = null) {}

    /**
     * @return array{snapshot:string,statements:int}
     */
    public function restore(string $incomingPath): array
    {
        // 1) Snapshot the current DB into durable storage before touching anything.
        $tmp = tempnam(sys_get_temp_dir(), 'snap').'.sql.gz';
        (new DatabaseDumper($this->connection))->dumpTo($tmp);
        $snapshot = (new BackupStore)->keep($tmp, 'pre-restore');
        @unlink($tmp);

        // 2) Decrypt the incoming file if it is encrypted.
        $sqlGz = $incomingPath;
        $decrypted = null;
        if (Crypter::isEncrypted($incomingPath)) {
            $decrypted = tempnam(sys_get_temp_dir(), 'dec').'.sql.gz';
            Crypter::decryptFile($incomingPath, $decrypted, Crypter::passphrase());
            $sqlGz = $decrypted;
        }

        // 3) Import.
        //
        // A dump is applied statement by statement with foreign keys off, and MySQL commits DDL
        // implicitly — so there is no transaction to roll back and a failure part-way leaves the
        // database HALF restored: some tables from the dump, some from before, some missing. That
        // is the one outcome worse than a failed restore, and previously it surfaced only as an
        // exception with no mention of the snapshot that could undo it.
        try {
            $count = (new SqlImporter($this->connection))->importGz($sqlGz);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'بازیابی ناتمام ماند و دیتابیس ممکن است ناسازگار باشد. '
                ."نسخهٔ پیش از بازیابی اینجاست: {$snapshot} — برای بازگشت، همان فایل را بازیابی کنید.\n"
                .'خطا: '.$e->getMessage(),
                previous: $e,
            );
        } finally {
            if ($decrypted) {
                @unlink($decrypted);
            }
        }

        // 4) Verify. A statement count proves statements ran, not that the result is a database
        // the app can serve — a truncated or foreign dump can apply "successfully" and still leave
        // core tables missing.
        $this->assertUsable($snapshot);

        return ['snapshot' => $snapshot, 'statements' => $count];
    }

    /**
     * Confirm the restored database is one the app can actually run against, and point at the
     * snapshot if it is not. Cheap — a COUNT on each core table — but it is the difference between
     * "the restore reported success" and "the restore worked".
     */
    private function assertUsable(string $snapshot): void
    {
        $db = DB::connection($this->connection);

        foreach (self::CORE_TABLES as $table) {
            try {
                $db->table($table)->count();
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "بازیابی انجام شد اما دیتابیس سالم نیست: جدول «{$table}» قابل خواندن نیست. "
                    ."نسخهٔ پیش از بازیابی اینجاست: {$snapshot} — برای بازگشت، همان فایل را بازیابی کنید.",
                    previous: $e,
                );
            }
        }
    }
}
