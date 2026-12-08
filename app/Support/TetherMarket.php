<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What one tether costs in Toman, read from the three Iranian exchanges that trade it all day.
 *
 * The dollar every part of this product converts at was a scrape of bonbast.com (Bonbast). That
 * figure stops moving in the evening and on holidays, while a shop goes on selling: a dollar-priced
 * product at eleven at night was priced against nine o'clock, and on a Friday against Thursday. The
 * tether is the dollar a crypto payment actually settles in, its Toman books never close, and three
 * exchanges publish theirs without a key — so that is the market now, and Bonbast is what answers
 * on the day none of them does (ExchangeRate::refresh).
 *
 * ── Three books, and what they must agree on ────────────────────────────────────────────────
 *
 *   Nobitex  USDT/RLS  — quoted in RIALS, divided by ten here and nowhere else.
 *   Wallex   USDTTMN   — Toman.
 *   Bitpin   USDT_IRT  — Toman.
 *
 * Each gives the middle of its best bid and best ask. One book alone cannot tell 27,000 from
 * 270,000 — a rial read as a Toman is the mistake a market integration makes once — so a figure is
 * believed only when another book says the same (AGREEMENT), or, for a lone answer, when it sits
 * near the rate already stored (SOLO_JUMP). With three answers the middle one wins and whichever
 * strays from it is dropped; with two that disagree neither is believed.
 *
 * Every failure is a null, never a zero or a guess — the Bonbast rule, for the Bonbast reason.
 */
final class TetherMarket
{
    public const NOBITEX = 'nobitex';

    public const WALLEX = 'wallex';

    public const BITPIN = 'bitpin';

    /** A tether outside this band, in Toman, is a parsing error rather than a market. */
    public const MIN_TOMAN = 10_000;

    public const MAX_TOMAN = 100_000_000;

    /**
     * How far apart two books may be and still describe one market.
     *
     * The three sit within a few tenths of a percent of each other on a normal day; three percent is
     * room for a fast one, and still a fraction of the tenfold error this exists to catch.
     */
    public const AGREEMENT = 0.03;

    /**
     * How far a lone book may sit from the stored rate and still be believed without a second one.
     *
     * Wider than AGREEMENT because the stored rate may be hours old, narrower than anything a wrong
     * unit could produce.
     */
    public const SOLO_JUMP = 0.15;

    /**
     * The market's figure and which books it came from, or null when nothing believable came back.
     *
     * `$previous` is the rate already stored, for the one case a single book has to be judged alone.
     *
     * @return array{toman:int, sources:list<string>}|null
     */
    public static function fetch(?int $previous = null): ?array
    {
        return self::decide(self::quotes(), $previous);
    }

    /**
     * Each book that answered, as whole Toman for one tether.
     *
     * @return array<string,int>
     */
    public static function quotes(): array
    {
        $quotes = [
            self::NOBITEX => self::nobitex(),
            self::WALLEX => self::wallex(),
            self::BITPIN => self::bitpin(),
        ];

        return array_filter($quotes, fn (?int $toman): bool => $toman !== null
            && $toman >= self::MIN_TOMAN && $toman <= self::MAX_TOMAN);
    }

    /**
     * One figure out of the books that answered — the rules in the class comment, in one place.
     *
     * @param  array<string,int>  $quotes
     * @return array{toman:int, sources:list<string>}|null
     */
    public static function decide(array $quotes, ?int $previous = null): ?array
    {
        if (count($quotes) >= 3) {
            $middle = self::median(array_values($quotes));
            $quotes = array_filter($quotes, fn (int $toman): bool => abs($toman / $middle - 1) <= self::AGREEMENT);
        }

        if (count($quotes) === 2 && max($quotes) / min($quotes) - 1 > self::AGREEMENT) {
            return null;
        }

        if (count($quotes) === 1) {
            $only = (int) reset($quotes);
            if (($previous ?? 0) <= 0 || abs($only / $previous - 1) > self::SOLO_JUMP) {
                return null;
            }
        }

        if ($quotes === []) {
            return null;
        }

        return ['toman' => (int) round(self::median(array_values($quotes))), 'sources' => array_keys($quotes)];
    }

    /** Nobitex's rial book: `stats.usdt-rls.bestBuy` / `bestSell`, in rials. */
    public static function nobitex(): ?int
    {
        $data = self::get(self::base('nobitex', 'https://apiv2.nobitex.ir').'/market/stats', [
            'srcCurrency' => 'usdt',
            'dstCurrency' => 'rls',
        ]);

        // `{"status":"failed"}` is a 200 as well, so the status field is read and not only the code;
        // a closed market's last price is yesterday's, dressed as today's.
        $stats = $data['stats']['usdt-rls'] ?? null;
        if (($data['status'] ?? null) !== 'ok' || ! is_array($stats) || ($stats['isClosed'] ?? false)) {
            return null;
        }

        $rials = self::mid($stats['bestBuy'] ?? null, $stats['bestSell'] ?? null);

        return $rials === null ? null : (int) round($rials / 10);
    }

    /** Wallex's Toman book: `result.bid` and `result.ask` as rows with a `price`. */
    public static function wallex(): ?int
    {
        $data = self::get(self::base('wallex', 'https://api.wallex.ir').'/v1/depth', ['symbol' => 'USDTTMN']);
        if (($data['success'] ?? false) !== true) {
            return null;
        }

        $toman = self::mid(
            self::best($data['result']['bid'] ?? null, 'price', highest: true),
            self::best($data['result']['ask'] ?? null, 'price', highest: false),
        );

        return $toman === null ? null : (int) round($toman);
    }

    /** Bitpin's Toman book: `bids` and `asks` as [price, amount] rows. */
    public static function bitpin(): ?int
    {
        $data = self::get(self::base('bitpin', 'https://api.bitpin.ir').'/api/v1/mth/orderbook/USDT_IRT/');

        $toman = self::mid(
            self::best($data['bids'] ?? null, 0, highest: true),
            self::best($data['asks'] ?? null, 0, highest: false),
        );

        return $toman === null ? null : (int) round($toman);
    }

    /**
     * The best price on one side of a book: the highest bid, the lowest ask.
     *
     * Found, not assumed to be the first row. Both exchanges send the best row first today, and
     * neither promises to — and a book read from its far end still looks like a book: a bid and an
     * ask a few percent apart, inside every other check here.
     */
    private static function best(mixed $rows, int|string $priceKey, bool $highest): ?float
    {
        if (! is_array($rows)) {
            return null;
        }

        $prices = [];
        foreach ($rows as $row) {
            $price = is_array($row) ? self::number($row[$priceKey] ?? null) : null;
            if ($price !== null) {
                $prices[] = $price;
            }
        }

        return $prices === [] ? null : ($highest ? max($prices) : min($prices));
    }

    /**
     * The middle of a best bid and a best ask, or null when either is missing or they are crossed
     * far enough to be something other than one book.
     */
    private static function mid(mixed $bid, mixed $ask): ?float
    {
        $bid = self::number($bid);
        $ask = self::number($ask);
        if ($bid === null || $ask === null || abs($ask / $bid - 1) > self::AGREEMENT) {
            return null;
        }

        return ($bid + $ask) / 2;
    }

    /**
     * One public GET, decoded. Empty on any failure.
     *
     * @param  array<string,string>  $query
     * @return array<string,mixed>
     */
    private static function get(string $url, array $query = []): array
    {
        try {
            $response = Http::acceptJson()->timeout(10)->get($url, $query);
            $data = $response->successful() ? $response->json() : null;

            return is_array($data) ? $data : [];
        } catch (ConnectionException) {
            return [];   // unreachable is an expected answer from a market, not a bug to report
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** "269518" / 269518.5 → 269518.5; anything else → null. */
    private static function number(mixed $value): ?float
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return null;
        }
        $clean = str_replace([',', ' '], '', Num::normalize((string) $value));

        return is_numeric($clean) && (float) $clean > 0 ? (float) $clean : null;
    }

    /** @param  list<int>  $values */
    private static function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $half = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $values[$half] : ($values[$half - 1] + $values[$half]) / 2;
    }

    private static function base(string $service, string $default): string
    {
        return rtrim((string) config("services.{$service}.base", $default), '/');
    }
}
