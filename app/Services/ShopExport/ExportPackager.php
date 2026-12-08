<?php

namespace App\Services\ShopExport;

use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * The export's files, zipped into as many parts as Telegram needs.
 *
 * ── Why parts, and why each one is a whole ZIP ──────────────────────────────────────────────
 *
 * A bot may upload 50 MB and no more. A large shop's export compresses past that, and the one
 * answer that fails nobody is several ordinary ZIPs rather than a multi-volume archive: a seller on a
 * phone can open «بخش ۲ از ۳» on its own, while a `.z01/.z02` set is unreadable until every volume is
 * downloaded next to the others — and most phone unzippers cannot read one at all.
 *
 * Files are never cut: SectionWriter already rolls a large section over into `customers-2.json`,
 * so every file is small enough to fit a part by itself. Parts are filled in file order, which keeps
 * a section's pieces together, and every part carries its own manifest and README, so each one says
 * what it holds and which part of how many it is.
 *
 * ── Sizing ──────────────────────────────────────────────────────────────────────────────────
 *
 * What a file compresses to is estimated with a streaming deflate pass (no second copy on disk),
 * the parts are built, and then MEASURED. A part that still came out over the limit gives its last
 * file to the next part and the set is rebuilt; the estimate only saves rebuilding in the usual case.
 *
 * ── Encryption ──────────────────────────────────────────────────────────────────────────────
 *
 * Optional AES-256 (WinZip AE-2), when this PHP build's libzip can actually do it — see
 * supportsEncryption(). The password is used here and nowhere else: it is not written to any file,
 * not logged, and not returned.
 */
final class ExportPackager
{
    /** Fixed cost of one entry: local header, central directory record, AES header and trailer. */
    private const ENTRY_OVERHEAD = 200;

    private const MAX_REBUILDS = 8;

    private static ?bool $aes = null;

    /**
     * Can this build write an AES-256 ZIP that it can read back?
     *
     * `EM_AES_256` being defined is not the answer: it is defined whenever PHP was compiled against a
     * libzip new enough to NAME it, and a libzip built without a crypto backend still refuses at
     * close(). So a real one-file archive is written, reopened and read with the password — once per
     * process — and the button is offered only if that worked.
     */
    public static function supportsEncryption(): bool
    {
        if (self::$aes !== null) {
            return self::$aes;
        }

        if (! class_exists(ZipArchive::class) || ! defined(ZipArchive::class.'::EM_AES_256')
            || ! method_exists(ZipArchive::class, 'setEncryptionName')) {
            return self::$aes = false;
        }

        if (method_exists(ZipArchive::class, 'isEncryptionMethodSupported')
            && ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)) {
            return self::$aes = false;
        }

        $path = tempnam(sys_get_temp_dir(), 'aesprobe');
        if ($path === false) {
            return self::$aes = false;
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return self::$aes = false;
            }
            $zip->addFromString('probe.txt', 'probe');
            $set = $zip->setEncryptionName('probe.txt', ZipArchive::EM_AES_256, 'probe-password');
            if (! $set || ! $zip->close()) {
                return self::$aes = false;
            }

            $read = new ZipArchive;
            if ($read->open($path) !== true) {
                return self::$aes = false;
            }
            $stat = $read->statName('probe.txt');
            $read->setPassword('probe-password');
            $ok = ($read->getFromName('probe.txt') === 'probe')
                && (int) ($stat['encryption_method'] ?? 0) === ZipArchive::EM_AES_256;
            $read->close();

            return self::$aes = $ok;
        } catch (Throwable $e) {
            // Unsupported is an answer; WHY is worth knowing once, not guessing at later.
            report($e);

            return self::$aes = false;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  list<string>  $dataFiles  names inside `$dir`, in the order they should appear
     * @param  callable(int, int, list<string>): array<string,string>  $extras  part, of, that part's data files
     *                                                                          → the documents it also carries
     * @return list<string> the ZIP paths, in part order
     */
    public function pack(string $dir, array $dataFiles, string $baseName, int $limit, callable $extras, #[\SensitiveParameter] ?string $password = null): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZipArchive is not available on this server.');
        }
        if ($password !== null && ! self::supportsEncryption()) {
            throw new RuntimeException('AES-256 zip encryption is not supported by this PHP build.');
        }

        $dir = rtrim($dir, '/');
        $groups = $this->group($dir, $dataFiles, $limit, $extras);

        for ($attempt = 0; ; $attempt++) {
            $paths = $this->build($dir, $groups, $baseName, $extras, $password);

            $moved = false;
            foreach ($paths as $i => $path) {
                if ((int) filesize($path) > $limit && count($groups[$i]) > 1 && $attempt < self::MAX_REBUILDS) {
                    // The estimate was short. Hand this part's last file on and build the set again —
                    // the «of N» in every manifest changes with it, so it is all or nothing.
                    $last = array_pop($groups[$i]);
                    if (isset($groups[$i + 1])) {
                        array_unshift($groups[$i + 1], $last);
                    } else {
                        $groups[] = [$last];
                    }
                    $moved = true;
                    break;
                }
            }

            if (! $moved) {
                return $paths;
            }

            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * Fill parts in order against the estimated compressed sizes.
     *
     * @param  list<string>  $files
     * @return list<list<string>>
     */
    private function group(string $dir, array $files, int $limit, callable $extras): array
    {
        // The documents every part carries, sized once from a draft: the manifest lists every section
        // whichever part it is in, so its size barely moves from one part to the next.
        $base = 1024;
        foreach ($extras(1, 1, $files) as $name => $contents) {
            $base += self::estimateString($contents) + self::ENTRY_OVERHEAD + 2 * strlen($name);
        }

        $groups = [];
        $current = [];
        $size = $base;

        foreach ($files as $file) {
            $cost = self::estimateFile($dir.'/'.$file) + self::ENTRY_OVERHEAD + 2 * strlen($file);
            if ($current !== [] && $size + $cost > $limit) {
                $groups[] = $current;
                $current = [];
                $size = $base;
            }
            $current[] = $file;
            $size += $cost;
        }

        if ($current !== [] || $groups === []) {
            $groups[] = $current;
        }

        return $groups;
    }

    /**
     * @param  list<list<string>>  $groups
     * @return list<string>
     */
    private function build(string $dir, array $groups, string $baseName, callable $extras, #[\SensitiveParameter] ?string $password): array
    {
        $of = count($groups);
        $paths = [];

        foreach ($groups as $i => $files) {
            $part = $i + 1;
            $path = $dir.'/'.($of === 1 ? $baseName : "{$baseName}-part{$part}of{$of}").'.zip';

            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the export archive.');
            }

            $names = [];
            foreach ($extras($part, $of, $files) as $name => $contents) {
                $zip->addFromString($name, $contents);
                $names[] = $name;
            }
            foreach ($files as $file) {
                if (! $zip->addFile($dir.'/'.$file, $file)) {
                    throw new RuntimeException("Could not add {$file} to the export archive.");
                }
                $names[] = $file;
            }

            if ($password !== null) {
                foreach ($names as $name) {
                    if (! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
                        throw new RuntimeException('Could not encrypt the export archive.');
                    }
                }
            }

            if (! $zip->close()) {
                throw new RuntimeException('Could not write the export archive (disk full?).');
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /** Deflated size of a file, streamed — the file is read once and never held whole. */
    private static function estimateFile(string $path): int
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            return (int) @filesize($path);
        }

        $ctx = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
        $size = 0;
        while (! feof($in)) {
            $chunk = fread($in, 262144);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $size += strlen((string) deflate_add($ctx, $chunk, ZLIB_NO_FLUSH));
        }
        fclose($in);

        return $size + strlen((string) deflate_add($ctx, '', ZLIB_FINISH));
    }

    private static function estimateString(string $contents): int
    {
        return strlen((string) gzdeflate($contents, 6));
    }
}
