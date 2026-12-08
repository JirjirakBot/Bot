<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What one TON costs in Toman, read from a market that answers from inside Iran.
 *
 * A coin that moves ten percent in an afternoon, priced from a number typed last week, drifts: this
 * gives the TON gateways a market figure.
 *
 * ── Two sources, in order ───────────────────────────────────────────────────────────────────
 *
 *   1. Nobitex, TON/RLS — an Iranian exchange, reachable from an Iranian server without a proxy,
 *      quoting the coin directly in rials. The ASK side («bestSell», the cheapest seller on the book)
 *      because this answers «what would buying one cost us», not what a TON would fetch.
 *   2. CoinGecko TON/USD × the tether's rial price. For the day the first market is closed, has
 *      delisted the pair (it had, when this was written), or is simply unreachable. The tether is read
 *      from Nobitex's own USDT/RLS book when it answers — a real tether price rather than the dollar —
 *      and from the Bonbast dollar the rest of the install already uses when it does not.
 *
 * ── Every answer is checked before it is believed ───────────────────────────────────────────
 *
 * Rials and Toman differ by exactly ten, and «forgot to divide» is the mistake a market integration
 * makes once. So a figure must imply a dollar price inside [MIN_USD, MAX_USD] when the dollar is
 * known, and a Toman figure inside [MIN_TOMAN, MAX_TOMAN] when it is not. ExchangeRate adds the
 * second guard, against the last good reading, because a bounds check alone cannot tell 1.6 dollars
 * from 16.
 *
 * Every failure is a null, never a zero or a guess — the Bonbast rule, for the Bonbast reason.
 */
final class TonMarket
{
    public const NOBITEX = 'nobitex';

    public const COINGECKO = 'coingecko';

    /** A TON priced outside this band, in dollars, is a parsing error rather than a market. */
    public const MIN_USD = 0.05;

    public const MAX_USD = 100.0;

    /** The same idea when the dollar itself is unknown: wide, because it has to survive inflation. */
    public const MIN_TOMAN = 5_000;

    public const MAX_TOMAN = 50_000_000;

    private const COINGECKO_URL = 'https://api.coingecko.com/api/v3/simple/price';

    /**
     * The first source that gives a believable answer, and which one it was.
     *
     * `$usdToman` is the Bonbast dollar, for the plausibility check and as the tether's last resort.
     *
     * @return array{toman:int, source:string}|null
     */
    public static function fetch(?int $usdToman): ?array
    {
        $direct = self::nobitex('ton');
        if ($direct !== null && self::plausible($direct, $usdToman)) {
            return ['toman' => $direct, 'source' => self::NOBITEX];
        }

        $toman = self::viaDollar($usdToman);

        return $toman !== null ? ['toman' => $toman, 'source' => self::COINGECKO] : null;
    }

    /** The second source alone: CoinGecko's dollar price × the tether, if it is believable. */
    public static function viaDollar(?int $usdToman): ?int
    {
        $usd = self::coingeckoUsd();
        $tether = self::nobitex('usdt') ?? (($usdToman ?? 0) > 0 ? $usdToman : null);
        if ($usd === null || $tether === null) {
            return null;
        }

        $toman = (int) ceil($usd * $tether);

        return self::plausible($toman, $usdToman) ? $toman : null;
    }

    /**
     * What the OTHER market says, for a reading that moved further than ExchangeRate believes on its
     * own: two independent books agreeing on a big move is the market; one of them alone is a slip.
     */
    public static function corroborate(string $source, ?int $usdToman): ?int
    {
        if ($source === self::NOBITEX) {
            return self::viaDollar($usdToman);
        }

        $direct = self::nobitex('ton');

        return $direct !== null && self::plausible($direct, $usdToman) ? $direct : null;
    }

    /** Does this Toman price for one TON look like a market rather than a mistake? */
    public static function plausible(int $toman, ?int $usdToman): bool
    {
        if ($toman < self::MIN_TOMAN || $toman > self::MAX_TOMAN) {
            return false;
        }
        if (($usdToman ?? 0) <= 0) {
            return true;
        }

        $impliedUsd = $toman / $usdToman;

        return $impliedUsd >= self::MIN_USD && $impliedUsd <= self::MAX_USD;
    }

    /**
     * Toman for one unit of `$coin` on Nobitex's rial book, or null.
     *
     * Nobitex quotes in RIALS. Divided by ten here and nowhere else, so no caller can do it twice or
     * forget to.
     */
    public static function nobitex(string $coin, bool $bid = false): ?int
    {
        $pair = strtolower($coin).'-rls';

        try {
            $response = Http::acceptJson()->timeout(10)->get(self::nobitexBase().'/market/stats', [
                'srcCurrency' => strtolower($coin),
                'dstCurrency' => 'rls',
            ]);
            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            // `{"status":"failed","code":"InvalidCurrency"}` is a 200 as well — the delisted-pair
            // answer — so the status field is read, not only the HTTP code.
            if (! is_array($data) || ($data['status'] ?? null) !== 'ok') {
                return null;
            }

            $stats = $data['stats'][$pair] ?? null;
            if (! is_array($stats) || ($stats['isClosed'] ?? false)) {
                return null;   // a closed market's last price is yesterday's, dressed as today's
            }

            // The ask by default (what buying costs); the bid when the question is what selling fetches.
            $rials = self::number($stats[$bid ? 'bestBuy' : 'bestSell'] ?? null) ?? self::number($stats['latest'] ?? null);

            return $rials === null ? null : (int) ($bid ? floor($rials / 10) : ceil($rials / 10));
        } catch (ConnectionException) {
            return null;   // unreachable is an expected answer from a market, not a bug to report
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Dollars for one TON on CoinGecko's public price endpoint, or null. */
    public static function coingeckoUsd(): ?float
    {
        try {
            $response = Http::acceptJson()->timeout(10)->get(self::COINGECKO_URL, [
                'ids' => 'the-open-network',
                'vs_currencies' => 'usd',
            ]);
            if (! $response->successful()) {
                return null;
            }

            $usd = self::number($response->json('the-open-network.usd'));

            return $usd !== null && $usd > 0 ? $usd : null;
        } catch (ConnectionException) {
            return null;   // unreachable is an expected answer from a market, not a bug to report
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** «۱۲٬۳۴۵٫۶» / "12345.6" / 12345.6 → 12345.6; anything else → null. */
    private static function number(mixed $value): ?float
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return null;
        }
        $clean = str_replace([',', '٬', ' '], '', Num::normalize((string) $value));
        $clean = str_replace('٫', '.', $clean);
        if (! is_numeric($clean) || (float) $clean <= 0) {
            return null;
        }

        return (float) $clean;
    }

    private static function nobitexBase(): string
    {
        return rtrim((string) config('services.nobitex.base', 'https://apiv2.nobitex.ir'), '/');
    }
}
