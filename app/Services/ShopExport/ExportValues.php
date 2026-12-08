<?php

namespace App\Services\ShopExport;

use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * The small conversions every section shares: refs, dates, links, and the settings scrub.
 */
final class ExportValues
{
    /**
     * Key NAMES that mean «credential», wherever they turn up inside a settings blob.
     *
     * The settings section is an allow-list of top-level keys, and that is the real guard. This is the
     * second one, for the values nested inside those keys: a custom menu button or a trial config is
     * content today, and the day somebody stores an API key inside one, it is stripped here instead of
     * exported.
     */
    private const SECRET_KEY = '/(token|secret|passw|api_?key|apikey|merchant|passphrase|private|signature|webhook|cookie|session|auth)/i';

    /**
     * An opaque handle for a record that has no public one — «P-3f9a1c7e2b».
     *
     * Keyed on the app key so it cannot be reversed into a row id by hashing candidates, and on the
     * shop so two shops' plans never share a ref. Stable across exports: the same plan has the same
     * ref next month, which is what makes two exports comparable.
     */
    public static function ref(string $prefix, int $tenantId, string $kind, int|string|null $id): ?string
    {
        if ($id === null || $id === '' || (int) $id === 0) {
            return null;
        }

        return $prefix.'-'.substr(hash_hmac('sha256', "{$tenantId}:{$kind}:{$id}", (string) config('app.key')), 0, 10);
    }

    /** ISO 8601 with the shop's offset, or null. */
    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $carbon = $value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value);
        } catch (InvalidFormatException) {
            // A stored string that is not a date (an import's «0000-00-00») exports as «no date»,
            // not as a failed export.
            return null;
        }

        return $carbon->setTimezone((string) config('app.timezone'))->toIso8601String();
    }

    /**
     * The customer's subscription link, only when it is one they could be handed as-is.
     *
     * A link a panel issues is the customer's own public URL, and the export carries it because a
     * shop moving elsewhere needs it. A URL with credentials in it (`https://user:pass@host/…`) is
     * not that, whatever column it sits in, and neither is anything that is not http(s).
     */
    public static function publicLink(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || empty($parts['host'])) {
            return null;
        }

        return $url;
    }

    /**
     * A nested settings value with anything credential-shaped and every internal id removed.
     *
     * Ids are removed by key: `plan_id`, `group_id`, `id` are our rows and mean nothing outside this
     * database. Telegram's own emoji ids are not ours and are kept, or a premium-emoji text would come
     * back as plain glyphs.
     */
    public static function scrub(mixed $value): mixed
    {
        if (! is_array($value)) {
            return is_string($value) ? self::scrubString($value) : $value;
        }

        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                if (preg_match(self::SECRET_KEY, $key)) {
                    continue;
                }
                $isEmojiId = str_contains($key, 'emoji_id');
                if (! $isEmojiId && ($key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ids'))) {
                    continue;
                }
            }
            $out[$key] = self::scrub($item);
        }

        return array_is_list($value) ? array_values($out) : $out;
    }

    /** A URL inside a text keeps its host and path and loses any `user:pass@` in front of them. */
    private static function scrubString(string $value): string
    {
        return (string) preg_replace('#\b(https?://)[^\s/@:]+(?::[^\s/@]*)?@#i', '$1', $value);
    }

    public static function gb(int|float|string|null $bytes): float
    {
        return round(((float) $bytes) / 1073741824, 3);
    }

    /** A whole number, or null for «not set» — never a 0 standing in for a blank. */
    public static function int(mixed $value): ?int
    {
        return ($value === null || $value === '' || ! is_numeric($value)) ? null : (int) $value;
    }

    /**
     * A decimal (0.5 GB, a 1.25 ratio, a dollar price), or null.
     *
     * A non-finite float is null too: json_encode refuses INF and NAN outright, and one division by
     * zero somewhere upstream would otherwise fail the whole export at the row that carries it.
     */
    public static function num(mixed $value, int $precision = 6): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $float = (float) $value;

        return is_finite($float) ? round($float, $precision) : null;
    }

    /** `https://api.example.com/v2?key=…` → `api.example.com`: where a service is, and nothing a path or query could carry. */
    public static function host(?string $url): ?string
    {
        $host = parse_url(trim((string) $url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
