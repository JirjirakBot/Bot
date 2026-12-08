<?php

namespace App\Support;

/**
 * The Super Admin panel's illustrations: drawn for us, dropped into
 * public/images/admin, used the moment they exist. Until then every caller gets null and draws its
 * CSS fallback — no broken image, no layout that waits for art.
 *
 * The URL carries the file's mtime, so a replaced picture is fetched again instead of being served
 * from a browser cache that still holds the old one.
 */
final class AdminArt
{
    /** @var array<string, string> key => path under public/ */
    public const FILES = [
        'mascot' => 'images/admin/jirjirak-mascot.webp',
        'mark' => 'images/admin/jirjirak-mark.webp',
        'hero' => 'images/admin/dashboard-hero.webp',
        'sidebar' => 'images/admin/sidebar-mascot.webp',
        'empty' => 'images/admin/empty-state.webp',
        'login' => 'images/admin/login-hero.webp',
    ];

    /** @var array<string, string|null> */
    private static array $memo = [];

    public static function url(string $key): ?string
    {
        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }
        $path = self::FILES[$key] ?? null;
        $file = $path === null ? null : public_path($path);

        return self::$memo[$key] = ($file !== null && is_file($file))
            ? asset($path).'?v='.filemtime($file)
            : null;
    }
}
