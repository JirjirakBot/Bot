<?php

namespace App\Support;

use Generator;
use RuntimeException;

/**
 * A backup that is one JSON document — WizSky's «پشتیبان کامل» — read as tables.
 *
 * Every top-level key is a table. A list is its rows; an object of objects (WizSky keys
 * `user_profiles` by Telegram id) is its rows too, the key being redundant with a field inside each
 * one. Anything else under a key (`payment_settings`, `custom_texts`) is a settings block rather than
 * a table, and is reachable through section() for the source that wants it.
 *
 * Nothing in the file is executed or evaluated — json_decode builds arrays and that is all — so the
 * worst a hostile file can do is hand the importer rows it then validates, exactly as with SqlDump.
 *
 * ── Why it is read whole ────────────────────────────────────────────────────────────────────
 *
 * JSON has no row boundary a stream can find without a real parser, and the files are small: the
 * 11 MB WizSky backup this was built against peaks at 44 MB decoded. The ceiling below is what
 * keeps a much larger file (a 20 MB zip expands ten-fold) from taking the queue worker down with an
 * out-of-memory abort part-way through a migration; it is refused up front with a message instead.
 */
final class JsonDump implements BackupDump
{
    /**
     * Largest document decoded — ~4× this in memory, and it is decoded inside the webhook that
     * received the upload, beside everything else that worker holds. The 11 MB backup this was built
     * against peaks at 44 MB; three times that is room for a much older shop.
     */
    public const MAX_BYTES = 32 * 1024 * 1024;

    private ?array $data = null;

    public function __construct(private readonly string $path)
    {
        if (! is_readable($this->path)) {
            throw new RuntimeException('فایل پشتیبان قابل خواندن نیست.');
        }
    }

    public function counts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = count($this->table($table));
        }

        return $counts;
    }

    public function hasTable(string $table): bool
    {
        return $this->table($table) !== [];
    }

    public function columns(string $table): array
    {
        foreach ($this->table($table) as $row) {
            return array_map('strval', array_keys($row));
        }

        return [];
    }

    public function hasColumns(string $table, string ...$columns): bool
    {
        $declared = $this->columns($table);

        foreach ($columns as $column) {
            if (! in_array($column, $declared, true)) {
                return false;
            }
        }

        return $columns !== [];
    }

    public function rows(string $table): Generator
    {
        yield from $this->table($table);
    }

    /** A top-level key exactly as the file holds it — a settings block, a list, or null. */
    public function section(string $key): mixed
    {
        return $this->data()[$key] ?? null;
    }

    /** Does the document have this top-level key at all, even empty? */
    public function hasSection(string $key): bool
    {
        return array_key_exists($key, $this->data());
    }

    /**
     * The rows under one key: each array member of a list or of an object. Scalars are dropped —
     * a table row the importer cannot index is not a row.
     *
     * @return list<array<string,mixed>>
     */
    private function table(string $key): array
    {
        $value = $this->data()[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    private function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        if ((int) @filesize($this->path) > self::MAX_BYTES) {
            throw new RuntimeException('این فایل JSON بزرگ‌تر از آن است که بشود یک‌جا خواند (حداکثر ۳۲ مگابایت).');
        }

        $raw = (string) file_get_contents($this->path);
        // A BOM is what Windows editors put on a file somebody opened and saved; json_decode refuses it.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $decoded = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
        unset($raw);

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('فایل JSON سالم نیست یا کامل آپلود نشده. دوباره بفرستید.');
        }

        return $this->data = $decoded;
    }
}
