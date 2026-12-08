<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * `accounts.configs` on the way in and out: gzipped in the database, a plain array in PHP.
 *
 * Every reader in the application asks for `$account->configs` and gets a list of connection
 * links; that does not change. What changes is where the bytes live — `configs_gz` (BLOB) instead
 * of `configs` (JSON) — which is worth ~89% of the largest table in the database. See the
 * migration for the measurements.
 *
 * ── Reading has to answer for BOTH shapes, for as long as any row is un-backfilled ──────────
 *
 * A row written before this release still has its links in `configs`, and `bot:compress-configs`
 * moves them in throttled chunks over a live system. So a read prefers the compressed column and
 * falls back to the plain one, and both paths are live simultaneously by design rather than by
 * accident. Once the backfill is finished the fallback simply stops matching anything.
 *
 * A corrupt or truncated BLOB falls back too instead of throwing: the links are a copy of what the
 * panel already knows, and handing the customer the older plain copy is better than failing their
 * service screen. Corruption is not silently repaired, though — the fallback is what a later
 * `--verify` pass detects.
 */
class CompressedConfigs implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        $packed = $attributes['configs_gz'] ?? null;

        if (is_string($packed) && $packed !== '') {
            // @ rather than a try: gzdecode warns on a bad payload, and a warning in a model
            // accessor would surface as noise on a page that is otherwise fine.
            $json = @gzdecode($packed);

            if (is_string($json)) {
                $decoded = json_decode($json, true);

                if (is_array($decoded)) {
                    return array_values($decoded);
                }
            }
        }

        return self::plain($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === []) {
            // Both columns, or an emptied list would keep serving from whichever one was missed.
            return ['configs' => null, 'configs_gz' => null];
        }

        $list = array_values(array_filter(
            (array) $value,
            static fn ($line) => is_string($line) && trim($line) !== '',
        ));

        if ($list === []) {
            return ['configs' => null, 'configs_gz' => null];
        }

        $json = json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            // Unencodable input is not worth losing the write over — keep the old behaviour and
            // let the JSON column reject it, where the failure is visible.
            return ['configs' => $value, 'configs_gz' => null];
        }

        // Level 6 is gzip's default and the knee of the curve here: these are short, highly
        // repetitive URLs, and 9 costs noticeably more CPU for about a percent more saving on a
        // payload this size. The write happens on every provision and every sync pass.
        return ['configs' => null, 'configs_gz' => gzencode($json, 6)];
    }

    /**
     * The plain JSON column, decoded — the pre-compression shape, still authoritative for any row
     * the backfill has not reached.
     *
     * @return list<string>
     */
    public static function plain(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        return [];
    }
}
