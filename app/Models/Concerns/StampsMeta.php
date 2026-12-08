<?php

namespace App\Models\Concerns;

/**
 * Write individual `meta` keys without rewriting the whole JSON column.
 *
 * Several background jobs stamp their own "already done this" key on the same row — the sync job
 * writes traffic_alerts, expiry reminders write reminders_sent, grace writes grace_granted, the
 * order paths write reseller_charged / refunded / cashback_credited. Every one of them used
 * `update(['meta' => array_merge($model->meta, …)])`, which reads the column into PHP and writes
 * all of it back, so whichever committed last silently erased the others' stamps.
 *
 * Those stamps are idempotency guards, so losing one means doing the guarded thing again: a
 * repeated quota warning, a second expiry reminder, or — the expensive ones — a second free grace
 * extension, a second emergency config, a second refund. The writers run genuinely concurrently on
 * the queue, so the window is not narrow.
 *
 * A JSON-path update touches only the named keys (MySQL and sqlite both compile it to json_set),
 * so concurrent stamps of DIFFERENT keys no longer overwrite one another.
 *
 * ── Why the column has to be an OBJECT before any of that works ─────────────────────────────
 *
 * MySQL's `JSON_SET` has two silent no-ops, and `meta` lands in both of them routinely:
 *
 *     JSON_SET(NULL, '$.k', v)  ->  NULL      -- a NULL document stays NULL
 *     JSON_SET('[]',  '$.k', v)  ->  []        -- a JSON ARRAY has no place to put a key
 *     JSON_SET('{}',  '$.k', v)  ->  {"k": v}  -- only an object takes one
 *
 * Every `meta` column is nullable with no default, and half the code that creates these rows writes
 * `'meta' => []`, which is stored as a JSON array. So on MySQL the stamp was written, reported
 * success, and changed nothing — for exactly the rows that had never been stamped before.
 *
 * Which is the worst possible shape for an idempotency guard: the FIRST pass is the one that fails
 * to record itself, so the guarded thing repeats for ever. A customer's expiry reminder every hour,
 * their traffic alert re-sent on every sync, an imported service billed for the history the anchor
 * exists to forgive.
 *
 * sqlite is forgiving here — its `json_set` happily makes an object out of nothing — so the whole
 * suite passed on it while the live database dropped every first stamp. That divergence is the
 * reason the suite can now be pointed at a real MySQL (see tests/TestCase.php).
 *
 * The normalisation is decided in PHP rather than in the WHERE clause, because `meta = '[]'` does
 * NOT match a JSON array on MySQL — it compares against the JSON *string* «[]» — so the obvious SQL
 * guard silently covers only the NULL half.
 */
trait StampsMeta
{
    /** @param array<string, mixed> $keys top-level meta keys to set */
    public function stampMeta(array $keys): void
    {
        // Decided by the DATABASE at write time, never by the copy in memory.
        //
        // The first version of this asked `$this->meta === null` and wrote `{}` if so — and that is a
        // stale-read data loss waiting for a page loop: SyncPanelAccountsJob loads a hundred accounts,
        // the expiry job stamps one of them a second later, and the sync job's copy still says null.
        // Writing `{}` on that belief erased the other job's stamp — the exact loss this trait exists
        // to prevent, moved one line up.
        //
        // So the condition lives in the WHERE and the UPDATE matches nothing on a row that already
        // holds an object. `JSON_TYPE` is the predicate because it is the one that behaves
        // identically on both engines the code runs on: sqlite's `json_type` and MySQL's `JSON_TYPE`
        // both answer ARRAY for `[]` and OBJECT for `{…}` (case aside, hence the UPPER). The obvious
        // `meta = '[]'` does not — on MySQL it compares against the JSON *string* «[]» and matches
        // nothing — and `JSON_LENGTH` is 0 for an empty object on MySQL but for EVERY object on
        // sqlite, which would have wiped a populated row on the very engine the suite runs on.
        static::query()->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull('meta')->orWhereRaw("UPPER(JSON_TYPE(meta)) = 'ARRAY'"))
            ->update(['meta' => '{}']);

        $paths = [];
        foreach ($keys as $key => $value) {
            $paths["meta->{$key}"] = $value;
        }

        static::query()->whereKey($this->getKey())->update($paths);

        // Keep the in-memory model consistent without spending a SELECT — these run inside loops
        // over whole pages of rows.
        $meta = $this->meta ?? [];
        foreach ($keys as $key => $value) {
            $meta[$key] = $value;
        }
        $this->setAttribute('meta', $meta);
        $this->syncOriginalAttribute('meta');
    }
}
