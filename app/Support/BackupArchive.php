<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * The `.sql` inside whatever the seller actually sent.
 *
 * Foxima's own «پشتیبان» button hands the seller a ZIP — the dump plus a copy of the bot's source
 * tree — and that is the file they forward to this bot, because it is the file their old bot gave
 * them. Told «فایل باید .sql باشد» they have nowhere to go: the .sql is in there, they just cannot
 * get it out from a phone. So the zip is unwrapped here instead.
 *
 * Everything below treats the archive as hostile, because it is: it arrives from whoever the seller
 * got it from, over Telegram, and is opened by a bot that holds every other tenant's data on the
 * same disk.
 *
 * ── What that means concretely ──────────────────────────────────────────────────────────────
 *
 * Member names are never used as paths. A zip may legally contain `../../../.env` or an absolute
 * path, and `ZipArchive::extractTo()` is the classic way to write it there («zip-slip»); nothing
 * here calls it. Each candidate is read through a stream and written to a name this class generates.
 *
 * Extraction is capped. A 20 MB zip of zeroes expands to gigabytes, and the disk it would fill is
 * shared with the shop's own database — so the copy stops at a limit and the file is deleted rather
 * than left as a half-written dump for the parser to find.
 *
 * The declared size is not trusted either: it is the archive's own claim about its content, so it is
 * used only to CHOOSE a member, never as the reason to stop copying. The byte counter does that.
 */
final class BackupArchive
{
    /** `PK\x03\x04` — a local file header, which is how every non-empty zip starts. */
    private const MAGIC = "PK\x03\x04";

    /**
     * Most a member may expand to.
     *
     * Telegram will not hand a bot more than 20 MB, and SQL compresses roughly ten-fold, so a real
     * shop's dump lands far under this; what the ceiling is actually for is the archive that claims
     * to be one.
     */
    private const MAX_EXTRACTED = 512 * 1024 * 1024;

    /** Copy buffer. */
    private const CHUNK = 262144;

    /**
     * The path to read the dump from: the file itself, or the `.sql` unpacked out of its zip.
     *
     * The zip is deleted once its dump is out — it holds the same customer list, and leaving it
     * behind doubles what a stray backup of `storage/` would leak.
     *
     * @param  string  $path  a downloaded file, whatever shape it is in
     * @return string a path to a `.sql`; the original when it was never an archive
     */
    public static function sqlWithin(string $path): string
    {
        if (! self::isZip($path)) {
            return $path;
        }

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('این سرور نمی‌تواند فایل zip را باز کند. همان فایل .sql را بفرستید.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('فایل zip سالم نیست یا کامل آپلود نشده. دوباره بفرستید.');
        }

        try {
            $member = self::biggestDump($zip);

            if ($member === null) {
                throw new RuntimeException('داخل این zip هیچ فایل .sql یا .json نبود. پشتیبان دیتابیس را بفرستید.');
            }

            // Beside the zip, with a generated name — never the member's own, which is the one thing
            // in the archive an attacker fully controls.
            // The extension follows the member's, so a WizSky `.json` stays one — BackupFile reads
            // the bytes anyway, but a path that says what it holds is one less surprise.
            $extension = str_ends_with(strtolower((string) $zip->getNameIndex($member)), '.json') ? '.json' : '.sql';
            $target = preg_replace('/\.zip$/i', '', $path).'-'.bin2hex(random_bytes(4)).$extension;

            self::copyOut($zip, $member, $target);
        } finally {
            $zip->close();
        }

        @unlink($path);

        return $target;
    }

    /** Read by its first bytes, not its name: Telegram's filename is the sender's to choose. */
    public static function isZip(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $head = (string) fread($handle, 4);
        fclose($handle);

        return $head === self::MAGIC;
    }

    /**
     * The member most likely to be the database, by its declared size.
     *
     * Largest rather than first because a Foxima archive carries the dump beside a whole copy of the
     * bot's source, and a shop that keeps two exports in one zip means the fuller one. Directories
     * and the junk a Mac adds when it zips a folder are not candidates.
     *
     * A `.sql` always wins over a `.json`, whatever the sizes: WizSky's backup is a JSON document,
     * but the source tree beside a Foxima dump is full of JSON too (`composer.lock`, a
     * `package-lock.json`), and one of those outweighing a young shop's dump would hand the detector
     * a lockfile. A `.json` is chosen only from an archive with no SQL in it at all.
     */
    private static function biggestDump(ZipArchive $zip): ?int
    {
        $best = ['sql' => null, 'json' => null];
        $bestSize = ['sql' => -1, 'json' => -1];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }

            $name = (string) $stat['name'];

            // A directory entry, by the convention every writer follows.
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (str_starts_with($name, '__MACOSX/') || str_starts_with(basename($name), '._')) {
                continue;
            }

            $kind = match (true) {
                str_ends_with(strtolower($name), '.sql') => 'sql',
                str_ends_with(strtolower($name), '.json') => 'json',
                default => null,
            };
            if ($kind === null) {
                continue;
            }

            $size = (int) ($stat['size'] ?? 0);
            if ($size > $bestSize[$kind]) {
                $best[$kind] = $i;
                $bestSize[$kind] = $size;
            }
        }

        return $best['sql'] ?? $best['json'];
    }

    /** Stream one member to a path of ours, stopping if it turns out to be bigger than it claimed. */
    private static function copyOut(ZipArchive $zip, int $member, string $target): void
    {
        $in = $zip->getStream($zip->getNameIndex($member));
        if ($in === false) {
            // An encrypted archive opens fine and only refuses at the point of reading, so this is
            // where a password-protected backup is caught — and it is worth naming, because «could
            // not read» sends the seller looking for a corrupt file they do not have.
            throw new RuntimeException('این zip رمز دارد یا خوانده نمی‌شود. یک zip بدون رمز بفرستید.');
        }

        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($in);

            throw new RuntimeException('نوشتن فایل روی سرور ممکن نشد.');
        }

        $written = 0;

        try {
            while (! feof($in)) {
                $bytes = fread($in, self::CHUNK);
                if ($bytes === false || $bytes === '') {
                    break;
                }

                $written += strlen($bytes);
                if ($written > self::MAX_EXTRACTED) {
                    throw new RuntimeException('محتوای این zip بیش از حد بزرگ است.');
                }

                if (fwrite($out, $bytes) === false) {
                    throw new RuntimeException('نوشتن فایل روی سرور ممکن نشد.');
                }
            }
        } catch (RuntimeException $e) {
            fclose($in);
            fclose($out);
            // Never leave a truncated dump behind: the parser would read it happily and import a
            // shop missing whatever came after the cut.
            @unlink($target);

            throw $e;
        }

        fclose($in);
        fclose($out);

        if ($written === 0) {
            @unlink($target);

            throw new RuntimeException('فایل .sql داخل این zip خالی بود.');
        }
    }
}
