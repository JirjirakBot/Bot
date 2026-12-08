<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What a code a customer TYPES is allowed to look like, and whether the shop already has one.
 *
 * Two screens mint codes — «🎟 کد تخفیف» and «🎁 کد هدیه» — and neither had ever decided either
 * question. Both took the raw text and wrote it with
 * `updateOrCreate(['tenant_id', 'code'])`, which is the quiet version of the worst thing this feature
 * can do:
 *
 *   A seller has «WELCOME» in a channel: 50٬000 toman, five uses, three already redeemed. Months
 *   later they make a welcome code again, type the same word, and answer «1000000». The row is not
 *   created — it is OVERWRITTEN. `used_count` stays at three, the amount becomes a million, the cap
 *   becomes unlimited, and the bot answers «✅ کد هدیه «WELCOME» ساخته شد». Everyone still holding
 *   the old code is now holding a million toman.
 *
 * The discount side is the same shape with an extra edge: `updateOrCreate` replaces the value and the
 * caps and leaves `min_amount`, `plan_id`, `panel_ids`, `group_id` and `expires_at` from the code it
 * replaced — so the seller gets a code that is half the one they just described and half one they
 * had forgotten about.
 *
 * ── Why the clash check is case-insensitive, and why that is not optional ────────────────────
 *
 * MySQL's default collation makes `WELCOME` and `welcome` the same string, so on the real database
 * `updateOrCreate` MATCHES a differently-cased code and overwrites it, while the unique index makes
 * the second row impossible anyway. SQLite compares them as different, so the test suite saw two
 * rows and MySQL saw one destroyed. A check that spells the comparison out with `UPPER()`
 * behaves identically on both, which is the only way this can be reasoned about at all.
 *
 * Codes are canonicalised to upper-case ASCII, which is what every machine-minted code
 * (OfferCode, the lottery) already writes into the same column.
 */
final class PromoCode
{
    /**
     * The largest cap (uses, per person) a code may carry. The columns are 32-bit: «5000000000» was a
     * database error on MySQL (a 500 mid-wizard) and passed on SQLite.
     */
    public const MAX_USES = 1_000_000;

    /** The largest toman figure a code may carry — one admin typo of four extra zeros is a fortune given away. */
    public const MAX_TOMAN = 1_000_000_000;

    /** Longest code. Telegram shows it on a button and a customer has to retype it. */
    public const MAX = 40;

    /** Shortest that is worth having: a one-character code is a code somebody hits by accident. */
    public const MIN = 2;

    /**
     * The code as it will be STORED, or null when what was typed cannot be one.
     *
     * Persian digits are folded to Latin first — a seller typing on a Persian keyboard produces
     * «OFF۲۰», and refusing that is refusing their own keyboard. Everything outside `[A-Z0-9_-]` is
     * dropped rather than rejected, because the usual offender is a space or a stray «٪» and the
     * seller's intent is not in doubt; what IS rejected is a result with nothing usable left.
     */
    public static function canonical(string $raw): ?string
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9_-]/', '', Num::normalize(trim($raw))));

        return mb_strlen($code) >= self::MIN ? mb_substr($code, 0, self::MAX) : null;
    }

    /**
     * The row that already owns this code in the given (tenant-scoped) table, or null.
     *
     * Takes a query rather than a table name so the caller keeps the scoping it already applies —
     * a tenant's codes are never compared against another shop's.
     */
    public static function clash(Builder $scoped, string $code, ?int $exceptId = null): ?Model
    {
        return $scoped
            ->whereRaw('UPPER(code) = ?', [strtoupper($code)])
            ->when($exceptId, fn (Builder $q) => $q->where('id', '!=', $exceptId))
            ->first();
    }
}
