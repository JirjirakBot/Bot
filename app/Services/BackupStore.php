<?php

namespace App\Services;

/**
 * Durable, rotated backup storage. Copies a produced dump into storage/app/{dir}/{kind}/,
 * optionally encrypts it, and prunes to the configured retention count. Survives container
 * restarts (storage is a persisted volume).
 */
class BackupStore
{
    public function baseDir(): string
    {
        return storage_path('app/'.trim((string) config('backup.dir', 'backups'), '/'));
    }

    /** Persist $sourcePath under the given kind (encrypting if configured); returns the stored path. */
    public function keep(string $sourcePath, string $kind): string
    {
        $kind = preg_replace('/[^a-z0-9_-]+/i', '-', $kind) ?: 'backup';
        $dir = $this->baseDir().'/'.$kind;
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $name = $kind.'-'.now()->format('Ymd_His').'-'.substr(md5(uniqid('', true)), 0, 6);
        $dest = $dir.'/'.$name.'.sql.gz';
        copy($sourcePath, $dest);

        if (Crypter::enabled()) {
            $enc = $dest.'.enc';
            Crypter::encryptFile($dest, $enc, Crypter::passphrase());
            @unlink($dest);
            $dest = $enc;
        }

        $this->prune($dir);

        return $dest;
    }

    private function prune(string $dir): void
    {
        $keep = max(1, (int) config('backup.retain', 14));
        $files = array_filter((array) glob($dir.'/*'), 'is_file');
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
