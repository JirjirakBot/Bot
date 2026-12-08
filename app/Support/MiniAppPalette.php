<?php

namespace App\Support;

/**
 * Ready-made colour palettes for the mini-app (replaces free-form hex entry). The seller picks
 * a palette by key; the mini-app derives its accent + gradient from it. A legacy `miniapp_color`
 * hex is still honoured as a fallback so existing tenants keep their colour.
 */
class MiniAppPalette
{
    /** @var array<string,array{name:string,accent:string}> */
    public const PALETTES = [
        'violet' => ['name' => 'بنفش',        'accent' => '#6d5efc'],
        'sky' => ['name' => 'آبی آسمانی',  'accent' => '#0ea5e9'],
        'emerald' => ['name' => 'زمرد',        'accent' => '#10b981'],
        'teal' => ['name' => 'فیروزه‌ای',   'accent' => '#14b8a6'],
        'indigo' => ['name' => 'نیلی',        'accent' => '#4f46e5'],
        'rose' => ['name' => 'رز',          'accent' => '#f43f5e'],
        'crimson' => ['name' => 'قرمز',        'accent' => '#e11d48'],
        'amber' => ['name' => 'کهربایی',     'accent' => '#f59e0b'],
        'slate' => ['name' => 'نقره‌ای',     'accent' => '#64748b'],
    ];

    /** Resolve the accent hex for a tenant's branding: palette key → legacy hex → null (default theme). */
    public static function accent(?array $branding): ?string
    {
        $branding ??= [];
        $key = $branding['miniapp_palette'] ?? null;
        if (is_string($key) && isset(self::PALETTES[$key])) {
            return self::PALETTES[$key]['accent'];
        }
        $hex = $branding['miniapp_color'] ?? null;

        return (is_string($hex) && preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) ? $hex : null;
    }

    /**
     * The text colour to put ON the accent — white or near-black, whichever a person can read.
     *
     * The nine palettes span from #f59e0b to #4f46e5, which is a luminance range no single
     * foreground survives. White text on the accent — what every primary button and the active nav
     * tab used to be — measured 2.15:1 on amber, 2.49:1 on teal and 2.54:1 on emerald: five of the
     * nine failed AA, on the most-tapped control in the app. Flipping to dark text fails the other
     * half (indigo 2.99:1).
     *
     * Choosing per accent clears 4.5:1 on all nine, worst case 4.51:1. It is decided here, in PHP,
     * rather than in CSS because `color-contrast()` is not deployable yet and this is already the
     * one place the accent is resolved — so the answer travels with it as `--on-accent`.
     */
    public static function onAccent(?string $accent): string
    {
        $accent ??= self::PALETTES['violet']['accent'];

        return self::contrast('#ffffff', $accent) >= self::contrast(self::ON_ACCENT_DARK, $accent)
            ? '#ffffff'
            : self::ON_ACCENT_DARK;
    }

    /** The dark half of the pair — the app's own canvas, so a light accent reads as a knockout. */
    public const ON_ACCENT_DARK = '#0b1120';

    /** WCAG 2.x contrast ratio between two `#rrggbb` colours. */
    private static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channel = static function (float $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((float) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((float) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((float) hexdec(substr($hex, 4, 2)));
    }

    public static function currentKey(?array $branding): ?string
    {
        $key = ($branding ?? [])['miniapp_palette'] ?? null;

        return (is_string($key) && isset(self::PALETTES[$key])) ? $key : null;
    }
}
