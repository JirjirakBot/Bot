<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * «🖼 عکس پس‌زمینه» of the mini app — one picture per shop, drawn fixed behind the app.
 *
 * ── Where it lives ──────────────────────────────────────────────────────────────────────────
 *
 * The file goes on the `public` disk (`storage/app/public/miniapp-bg/{tenant id}/{version}.jpg`).
 * In production `/app/storage` is the named volume `app_storage`, so it survives a deploy; the image
 * layer is not where it sits. It is NOT served through the `public/storage` symlink (which only the
 * `app` container's entrypoint makes): MiniAppBackgroundController streams it from the disk, so the
 * feature does not depend on `storage:link`, and the URL is relative, so it works on every host a
 * tenant is reached on.
 *
 * The branding key `miniapp_bg` holds `{path, v}` on the shop's OWN branding row. A reseller's
 * sub-bot is its own tenant with its own row, and the page reads `$tenant->branding` — never the
 * parent's — so nothing the parent saves can replace or remove it.
 *
 * ── Why the picture is re-encoded ───────────────────────────────────────────────────────────
 *
 * The page loads it on every open, on mobile data, inside a webview. Telegram hands over photos up to
 * 2560px; anything above MAX_EDGE is scaled down and the JPEG quality is lowered until it fits
 * MAX_BYTES. Without GD the bytes cannot be touched, so only a file already under RAW_LIMIT is taken.
 */
final class MiniAppBackground
{
    public const KEY = 'miniapp_bg';

    /** Longest side kept, in pixels. */
    public const MAX_EDGE = 1600;

    /** Target size after re-encoding. */
    public const MAX_BYTES = 300 * 1024;

    /** Without GD the file is stored as it came, so the bound is on the upload itself. */
    public const RAW_LIMIT = 1024 * 1024;

    /** What the bot will even try to read — Telegram photos are far below this. */
    public const DOWNLOAD_LIMIT = 12 * 1024 * 1024;

    private const DISK = 'public';

    /** @return array{path: string, v: int}|null */
    public static function of(Tenant $tenant): ?array
    {
        $raw = ($tenant->branding ?? [])[self::KEY] ?? null;
        $path = is_array($raw) ? (string) ($raw['path'] ?? '') : '';
        if ($path === '' || ! str_starts_with($path, 'miniapp-bg/'.$tenant->id.'/') || str_contains($path, '..')) {
            return null;
        }

        return ['path' => $path, 'v' => (int) ($raw['v'] ?? 0)];
    }

    /** The URL the page loads, relative and versioned (the webview caches hard). Null when none is set. */
    public static function url(Tenant $tenant): ?string
    {
        $bg = self::of($tenant);
        if ($bg === null || ! $tenant->slug || ! Storage::disk(self::DISK)->exists($bg['path'])) {
            return null;
        }

        return '/app/'.rawurlencode((string) $tenant->slug).'/bg?v='.$bg['v'];
    }

    /** Absolute path on disk, for the controller and the preview. */
    public static function absolutePath(Tenant $tenant): ?string
    {
        $bg = self::of($tenant);

        return ($bg !== null && Storage::disk(self::DISK)->exists($bg['path']))
            ? Storage::disk(self::DISK)->path($bg['path'])
            : null;
    }

    /** What the stored file weighs, for the admin's status line. */
    public static function size(Tenant $tenant): ?int
    {
        $bg = self::of($tenant);

        return $bg !== null && Storage::disk(self::DISK)->exists($bg['path']) ? (int) Storage::disk(self::DISK)->size($bg['path']) : null;
    }

    /**
     * Process and keep one uploaded picture, replacing the shop's previous one.
     *
     * @return string|null a Persian refusal, or null when it was saved
     */
    public static function store(Tenant $tenant, string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::DOWNLOAD_LIMIT) {
            return 'حجم عکس مجاز نیست.';
        }

        try {
            $out = function_exists('imagecreatefromstring') && function_exists('imagejpeg')
                ? self::reencode($bytes)
                : self::rawIfSmall($bytes);
        } catch (Throwable $e) {
            report($e);
            $out = null;
        }
        if ($out === null) {
            return function_exists('imagecreatefromstring')
                ? 'این عکس خوانده نشد. یک عکس معمولی (JPG یا PNG) بفرستید.'
                : 'حجم عکس بیش از ۱ مگابایت است یا فرمتش پشتیبانی نمی‌شود. عکس کوچک‌تری بفرستید.';
        }

        [$data, $ext] = $out;
        $version = time();
        $path = "miniapp-bg/{$tenant->id}/{$version}.{$ext}";
        $previous = self::of($tenant);

        if (! Storage::disk(self::DISK)->put($path, $data)) {
            return 'ذخیرهٔ عکس روی سرور ممکن نشد.';
        }

        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = ['path' => $path, 'v' => $version];
        $tenant->update(['branding' => $branding]);

        if ($previous !== null && $previous['path'] !== $path) {
            Storage::disk(self::DISK)->delete($previous['path']);
        }

        return null;
    }

    /** Remove the picture and its file. */
    public static function clear(Tenant $tenant): void
    {
        $branding = $tenant->branding ?? [];
        unset($branding[self::KEY]);
        $tenant->update(['branding' => $branding]);
        Storage::disk(self::DISK)->deleteDirectory("miniapp-bg/{$tenant->id}");
    }

    /**
     * Scale to MAX_EDGE and lower the quality (then the size) until it fits MAX_BYTES.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function reencode(string $bytes): ?array
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $edge = self::MAX_EDGE;
        $best = null;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $scale = min(1.0, $edge / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));

            $canvas = imagecreatetruecolor($nw, $nh);
            // JPEG has no alpha: a transparent PNG is laid on white rather than black.
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

            foreach ([82, 72, 62, 52] as $quality) {
                ob_start();
                imagejpeg($canvas, null, $quality);
                $data = (string) ob_get_clean();
                $best = $data;
                if (strlen($data) <= self::MAX_BYTES) {
                    return [$data, 'jpg'];
                }
            }

            $edge = (int) ($edge * 0.8);
        }

        // Still over after the last, smallest attempt: refuse rather than ship a heavy page.
        return $best !== null && strlen($best) <= self::MAX_BYTES * 2 ? [$best, 'jpg'] : null;
    }

    /** @return array{0: string, 1: string}|null */
    private static function rawIfSmall(string $bytes): ?array
    {
        if (strlen($bytes) > self::RAW_LIMIT) {
            return null;
        }
        $head = substr($bytes, 0, 8);
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return [$bytes, 'jpg'];
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return [$bytes, 'png'];
        }

        return null;
    }
}
