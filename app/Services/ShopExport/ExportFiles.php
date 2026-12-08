<?php

namespace App\Services\ShopExport;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Where an export is built, and the sweep that makes sure nothing is left there.
 *
 * `storage/app/private/exports/{tenant}/{run}/`. A run deletes its own directory the moment its
 * files are sent or it fails; this is for the run that never got that far — a worker killed by a
 * deploy, a server restarted mid-export. What it left behind is a shop's whole customer list on
 * disk, so it goes after a day whatever else happens.
 */
final class ExportFiles
{
    public const STALE_SECONDS = 86400;

    public static function root(): string
    {
        return Storage::disk('local')->path('exports');
    }

    public static function tenantDir(int $tenantId): string
    {
        return self::root().'/'.$tenantId;
    }

    /**
     * Delete runs last touched before `$before` — one shop's, or every shop's.
     *
     * @return int how many runs were removed
     */
    public static function purgeStale(int $before, ?int $tenantId = null): int
    {
        $pattern = $tenantId === null ? self::root().'/*/*' : self::tenantDir($tenantId).'/*';
        $removed = 0;

        foreach (glob($pattern) ?: [] as $path) {
            if ((int) @filemtime($path) >= $before) {
                continue;
            }
            $ok = is_dir($path) ? File::deleteDirectory($path) : @unlink($path);
            if ($ok) {
                $removed++;
            }
        }

        // An emptied shop directory goes too, so the tree does not keep one folder per shop forever.
        foreach (glob(self::root().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if ((glob($dir.'/*') ?: []) === []) {
                @rmdir($dir);
            }
        }

        return $removed;
    }
}
