<?php

namespace App\Console\Commands;

use App\Bot\BotFactory;
use App\Models\Tenant;
use App\Services\DatabaseDumper;
use App\Support\TelegramUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use Throwable;

/**
 * Scheduled logical backup of the database, gzipped to storage and (if configured)
 * delivered to an admin over Telegram. Portable PHP dump — no mysqldump
 * binary required. This exists because losing this DB once already cost real data.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'bot:backup {--keep=7 : How many local backups to retain}';

    protected $description = 'Dump the database, gzip it, and send it to the backup admin';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->warn('Backup supports MySQL only; skipping.');

            return self::SUCCESS;
        }

        $filename = 'backup-'.now()->format('Ymd-His').'.sql.gz';
        $path = Storage::disk('local')->path("backups/{$filename}");

        // Streamed straight to the gzip file by DatabaseDumper.
        //
        // This command used to build its own dump: the ENTIRE database concatenated into one PHP
        // string (the chunk() bounded the query, not the `$out .=` behind it), then gzencode()
        // made a second full copy in memory before writing. Peak memory was roughly
        // uncompressed-dump + compressed-dump, on an unattended 03:00 cron — so the backup was
        // guaranteed to start failing at exactly the size where having one matters. DatabaseDumper
        // holds 500 rows at a time and never materialises the dump at all.
        //
        // A dump that dies part-way leaves a truncated .sql.gz behind, and it used to stay: prune()
        // counted it among the --keep newest, so the next good night removed an older GOOD backup
        // to make room for a broken one. Removed instead, and the failure is said, not just thrown.
        try {
            (new DatabaseDumper)->dumpTo($path);
        } catch (Throwable $e) {
            @unlink($path);
            report($e);
            $this->error('Backup failed and was not kept: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->prune((int) $this->option('keep'));
        $this->deliver($filename);

        $this->info("Backup written: {$filename} (".number_format((int) @filesize($path)).' bytes gzipped)');

        return self::SUCCESS;
    }

    private function prune(int $keep): void
    {
        $files = collect(Storage::disk('local')->files('backups'))
            ->filter(fn ($f) => str_ends_with($f, '.sql.gz'))
            ->sort()
            ->values();

        $files->slice(0, max(0, $files->count() - $keep))
            ->each(fn ($f) => Storage::disk('local')->delete($f));
    }

    private function deliver(string $filename): void
    {
        [$token, $chatId] = $this->target();
        if (! $token || ! $chatId) {
            return;
        }

        $path = Storage::disk('local')->path("backups/{$filename}");
        $maxBytes = max(1, (int) config('backup.telegram_max_mb', 45)) * 1024 * 1024;
        $size = (int) @filesize($path);

        // Telegram refuses bot uploads over 50MB. config/backup.php has always documented this
        // limit and promised we would "notify the admin instead of failing silently" — but nothing
        // ever read the setting, so an oversized dump just threw, got swallowed by report(), and
        // left the operator believing their off-server backups were arriving. The message below is
        // the whole point: a backup that stayed on the server has to say so.
        if ($size > $maxBytes) {
            $mb = round($size / 1048576, 1);
            $capMb = (int) config('backup.telegram_max_mb', 45);
            try {
                BotFactory::make($token)->sendMessage(
                    text: "⚠️ پشتیبان دیتابیس ارسال نشد: حجم فایل {$mb}MB است و از سقف {$capMb}MB تلگرام بیشتر است.\n"
                        ."فایل روی سرور نگهداری شد:\nbackups/{$filename}\n\n"
                        .'لطفاً آن را دستی از سرور دریافت کنید.',
                    chat_id: (int) $chatId,
                );
            } catch (Throwable $e) {
                report($e);
            }
            Log::warning("DB backup {$filename} ({$mb}MB) exceeds the {$capMb}MB Telegram limit; kept on disk only.");

            return;
        }

        try {
            $stream = fopen($path, 'r');
            // Its own timeout: the client's 30 s is sized for messages, and a 45 MB dump over a slow
            // link never finished inside it — the failure went to report() and the copies stopped.
            BotFactory::make($token)->sendDocument(
                document: InputFile::make($stream, $filename),
                chat_id: (int) $chatId,
                caption: '🗄 Database backup — '.now()->toDateTimeString(),
                clientOpt: TelegramUpload::options($size),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{0:?string,1:?int|string} bot token + chat id for delivery. */
    private function target(): array
    {
        // SECURITY: the dump contains EVERY tenant's data plus the Filament admin password
        // hashes. It must only ever go to an explicitly-configured, operator-owned target —
        // NEVER a tenant's bot/admin (that would DM the whole database to one seller).
        // When unconfigured we skip delivery; the archive still lands on the local disk.
        $token = config('backup.bot_token');
        $chatId = config('backup.chat_id');

        if ($token && $chatId) {
            return [$token, $chatId];
        }

        Log::warning('DB backup not delivered: BACKUP_BOT_TOKEN/BACKUP_CHAT_ID are not configured.');

        return [null, null];
    }
}
