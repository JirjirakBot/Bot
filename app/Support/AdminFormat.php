<?php

namespace App\Support;

use App\Models\BotUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * How the Super Admin dashboard says a number: Persian digits, grouped; money in toman, shortened
 * where a card is narrow; a change as a signed percentage only when there is a period to compare;
 * trends and shares drawn as plain SVG — no chart library for a 14-point line. Pure: unit-tested.
 */
final class AdminFormat
{
    public static function num(int $n): string
    {
        return Jalali::digits(number_format($n));
    }

    public static function money(int $toman): string
    {
        return self::num($toman).' تومان';
    }

    /** «۴٫۲ میلیون» — a total on a small card, rounded to what a glance can read. */
    public static function compact(int $toman): string
    {
        $abs = abs($toman);
        [$div, $unit] = match (true) {
            $abs >= 1_000_000_000 => [1_000_000_000, ' میلیارد'],
            $abs >= 1_000_000 => [1_000_000, ' میلیون'],
            $abs >= 10_000 => [1_000, ' هزار'],
            default => [1, ''],
        };
        if ($div === 1) {
            return self::num($toman);
        }
        $v = round($toman / $div, 1);
        $text = fmod($v, 1.0) === 0.0 ? (string) (int) $v : str_replace('.', '٫', (string) $v);

        return Jalali::digits($text).$unit;
    }

    /**
     * The change from [previous] to [now] in percent, or null when there was nothing before to
     * compare with — «+۱۰۰٪» from zero says nothing true.
     *
     * @return array{pct: int, up: bool, text: string}|null
     */
    public static function delta(int $now, ?int $previous): ?array
    {
        if ($previous === null || $previous <= 0) {
            return null;
        }
        $pct = (int) round(($now - $previous) * 100 / $previous);

        return ['pct' => $pct, 'up' => $pct >= 0, 'text' => Jalali::digits(($pct >= 0 ? '+' : '−').abs($pct).'٪')];
    }

    /**
     * A sparkline as an SVG path in a 100×32 box, oldest at the start of the reading direction —
     * for RTL that is the right-hand side, so the line runs the way the eye reads the card.
     *
     * @param  list<int>  $values
     */
    public static function sparkPath(array $values, bool $rtl = true, int $w = 100, int $h = 32): ?string
    {
        $n = count($values);
        if ($n < 2) {
            return null;
        }
        $max = max($values);
        $min = min($values);
        $span = max(1, $max - $min);
        $points = [];
        foreach ($values as $i => $v) {
            $x = $w * $i / ($n - 1);
            if ($rtl) {
                $x = $w - $x;
            }
            $y = $h - 2 - ($v - $min) / $span * ($h - 4);
            $points[] = round($x, 2).','.round($y, 2);
        }

        return 'M'.implode(' L', $points);
    }

    /**
     * Donut arcs for circles of radius [r]: each part's dash length and offset along the circumference.
     *
     * @param  list<int>  $values
     * @return list<array{dash: float, gap: float, offset: float, share: int}>
     */
    public static function donut(array $values, float $r = 42): array
    {
        $total = array_sum($values);
        $c = 2 * M_PI * $r;
        $out = [];
        $done = 0.0;
        foreach ($values as $v) {
            $frac = $total > 0 ? $v / $total : 0;
            $len = $c * $frac;
            $out[] = [
                'dash' => round($len, 3),
                'gap' => round($c - $len, 3),
                'offset' => round(-$done, 3),
                'share' => (int) round($frac * 100),
            ];
            $done += $len;
        }

        return $out;
    }

    /** «۵ دقیقه پیش». */
    public static function ago(?int $timestamp): string
    {
        if ($timestamp === null) {
            return '—';
        }

        return Jalali::digits(Carbon::createFromTimestamp($timestamp)->setTimezone((string) config('app.timezone'))->locale('fa')->diffForHumans());
    }

    /**
     * A name in a data grid as the dashboard draws people and shops: an initial in a tinted tile,
     * the name, and an optional muted line under it. The tone follows the name, so the same shop
     * keeps its colour from page to page. Everything is escaped.
     */
    public static function who(?string $name, ?string $sub = null, bool $latin = false): HtmlString
    {
        $name = trim((string) $name);
        if ($name === '') {
            return new HtmlString('<span class="jj-who__copy"><small>—</small></span>');
        }
        $tones = ['primary', 'sky', 'pink', 'amber', 'green'];
        $tone = $tones[crc32($name) % count($tones)];
        $initial = e(mb_strtoupper(mb_substr(ltrim($name, '@'), 0, 1)));
        $subHtml = $sub !== null && $sub !== '' ? '<small>'.e($sub).'</small>' : '';

        return new HtmlString(
            '<span class="jj-who" title="'.e($name).'"><span class="jj-who__tile jj-tone-'.$tone.'" aria-hidden="true">'.$initial.'</span>'
            .'<span class="jj-who__copy"><strong'.($latin ? ' class="jj-ltr"' : '').'>'.e($name).'</strong>'.$subHtml.'</span></span>'
        );
    }

    /**
     * A customer in a grid: their name (or @username), and under it «@username · telegram id» —
     * the person first, the number only as a detail. Null-safe for a deleted user.
     */
    public static function person(?BotUser $u): HtmlString
    {
        if ($u === null) {
            return self::who(null);
        }
        $first = trim((string) $u->first_name);
        if ($first === '' && $u->username) {
            // No name: the @username itself is the name, drawn left to right.
            return self::who('@'.$u->username, $u->telegram_id ? (string) $u->telegram_id : null, latin: true);
        }
        $parts = array_filter([
            $u->username ? "\u{2066}@{$u->username}\u{2069}" : null,
            $u->telegram_id ? (string) $u->telegram_id : null,
        ]);

        return self::who($first !== '' ? $first : 'بدون نام', implode(' · ', $parts) ?: null);
    }
}
