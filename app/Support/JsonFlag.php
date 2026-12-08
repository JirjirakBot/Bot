<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;

/**
 * Testing a JSON boolean in SQL so that it means the same thing on MySQL and on sqlite.
 *
 * Laravel handles a BOOLEAN binding on a JSON path correctly: `where('meta->trial', true)` compiles
 * to `json_extract(meta, '$."trial"') = true`, a JSON-literal comparison, and that is right on both
 * engines. The trap is any OTHER kind of binding on the same path. Give it an int or a string and the
 * MySQL grammar switches to
 *
 *      json_unquote(json_extract(`meta`, '$."shop_hidden"')) = ?
 *
 * which extracts the STRING `'true'` and then compares it to the binding NUMERICALLY, casting any
 * non-numeric string to zero. So `orWhere('meta->shop_hidden', 0)` — a clause written to catch a flag
 * some older release stored as the number 0 — matched every panel whose flag was `true`:
 *
 *      'true' = 0   →   0 = 0   →   TRUE
 *
 * That single arm is why a seller could switch «نمایش در فروشگاه» off and watch the panel keep
 * selling, and why the only thing that hid it was changing the panel's audience — `audience` is a
 * real column, so it compares as written. sqlite's json_extract returns an INTEGER 1/0, where the
 * same clause behaves exactly as it reads, so a suite pinned to sqlite (which this one is,
 * deliberately — see tests/TestCase.php) could not see the difference.
 *
 * ── What this compiles to instead ───────────────────────────────────────────────────────────
 *
 * One `IN` over every spelling a JSON boolean can arrive as, which is what makes it portable:
 *
 *                          MySQL (unquoted)    sqlite
 *      json true        →  'true'              1
 *      json 1  / "1"    →  '1'                 1
 *      json false       →  'false'             0
 *      json 0           →  '0'                 0
 *
 * `IN (1, '1', 'true')` therefore matches true and only true on both, and covers a flag written as a
 * number or a string by a release that is no longer around to ask. Everything else — false, zero, an
 * absent key — reads as not-true, which is what every caller wants.
 */
final class JsonFlag
{
    /**
     * Every value a JSON `true` can present as, across the drivers this application runs on.
     *
     * `1` covers sqlite's integer and a flag stored as a number; `'1'` the same stored as a string;
     * `'true'` MySQL's unquoted JSON literal.
     *
     * @var list<int|string>
     */
    public const TRUTHY = [1, '1', 'true'];

    /**
     * The flag is set.
     *
     * @param  string  $path  a JSON arrow path, e.g. `meta->trial` or `accounts.meta->trial`
     */
    public static function isTrue(BuilderContract $query, string $path): BuilderContract
    {
        return $query->whereIn($path, self::TRUTHY);
    }

    /**
     * The flag is NOT set — false, zero, absent, or null.
     *
     * The NULL arm is not decoration: an absent key is the common case for these flags, and `NOT IN`
     * is never true for NULL in SQL, so without it a panel that has simply never been hidden would be
     * filtered out of the shop alongside the ones that were.
     */
    public static function isNotTrue(BuilderContract $query, string $path): BuilderContract
    {
        return $query->where(fn ($q) => $q->whereNull($path)->orWhereNotIn($path, self::TRUTHY));
    }
}
