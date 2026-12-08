<?php

namespace App\Console\Commands;

use App\Services\ShopExport\ExportFiles;
use Illuminate\Console\Command;

/**
 * Delete shop exports an interrupted run left on disk.
 *
 * A finished run deletes its own files, sent or failed. This is for the one that never reached its
 * `finally` — a worker killed by a deploy or a restart — and left a shop's customer list behind in
 * storage/app/private/exports.
 *
 * Every shop's directory is swept, suspended ones included, on purpose: this is retention, like
 * PurgeCommand, and it touches only files — no panel, no bot token, nothing a dead shop would make
 * wait. A suspended shop's leftover export holds its customers' phone numbers exactly as much as a
 * live one's does.
 */
class PurgeShopExportsCommand extends Command
{
    protected $signature = 'bot:purge-exports {--hours=24 : Delete export runs older than this}';

    protected $description = 'Delete leftover full-shop export files older than a day';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $removed = ExportFiles::purgeStale(time() - $hours * 3600);

        $this->info("Removed {$removed} leftover export run(s).");

        return self::SUCCESS;
    }
}
