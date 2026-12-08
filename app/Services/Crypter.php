<?php

namespace App\Services;

use RuntimeException;

/**
 * Optional at-rest encryption for backup files using libsodium's secretstream (streamed, chunked,
 * authenticated). Format: MAGIC + pwhash salt + secretstream header + encrypted chunks. Enabled
 * only when a backup passphrase is configured; restore auto-detects encrypted files via the magic.
 */
class Crypter
{
    private const MAGIC = "ENCB1\n";

    private const CHUNK = 8192;

    public static function enabled(): bool
    {
        return (string) config('backup.passphrase', '') !== '';
    }

    public static function passphrase(): string
    {
        return (string) config('backup.passphrase', '');
    }

    public static function isEncrypted(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return false;
        }
        $magic = fread($fh, strlen(self::MAGIC));
        fclose($fh);

        return $magic === self::MAGIC;
    }

    public static function encryptFile(string $in, string $out, string $pass): void
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
            $pass, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        );

        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);

        $fin = fopen($in, 'rb');
        $fout = fopen($out, 'wb');
        fwrite($fout, self::MAGIC);
        fwrite($fout, $salt);
        fwrite($fout, $header);

        while (! feof($fin)) {
            $chunk = fread($fin, self::CHUNK);
            $tag = feof($fin)
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            fwrite($fout, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag));
        }
        fclose($fin);
        fclose($fout);
    }

    public static function decryptFile(string $in, string $out, string $pass): void
    {
        $fin = fopen($in, 'rb');
        $magic = fread($fin, strlen(self::MAGIC));
        if ($magic !== self::MAGIC) {
            fclose($fin);
            throw new RuntimeException('فایل رمزنگاری‌شدهٔ معتبر نیست.');
        }
        $salt = fread($fin, SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $header = fread($fin, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

        $key = sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
            $pass, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        );

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $cipherChunk = self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

        $fout = fopen($out, 'wb');
        while (! feof($fin)) {
            $chunk = fread($fin, $cipherChunk);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
            if ($res === false) {
                fclose($fin);
                fclose($fout);
                throw new RuntimeException('رمزگشایی ناموفق بود (گذرواژه نادرست یا فایل خراب).');
            }
            fwrite($fout, $res[0]);
        }
        fclose($fin);
        fclose($fout);
    }
}
