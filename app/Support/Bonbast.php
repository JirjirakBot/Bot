<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The free-market dollar price, read from bonbast.com.
 *
 * Since the tether books became the first source (TetherMarket), this is the FALLBACK: it is asked
 * only on a run where those gave nothing believable, so most runs never touch the site at all.
 *
 * Iran's official rate and its market rate are different numbers, and only one of them is what a
 * customer paying in crypto is actually converting against. A shop pricing in Toman and settling in
 * USDT that uses a stale or official figure is not making a rounding error — at the spreads these
 * rates move by, it is selling at a discount it never agreed to.
 *
 * ── Why this is a scrape and not an API call ────────────────────────────────────────────────
 *
 * Bonbast publishes no public API. The site's own table is filled by a POST to /json carrying a
 * `param` token that the homepage embeds in its JavaScript, so that is what this does: fetch the
 * page, lift the token, spend it. The token is single-use and comma-joined
 * («hash,salt,timestamp») — reading only the leading hex, which is the obvious thing to do, gets a
 * polite `{"reset":1}` and no rates.
 *
 * Being a scrape is the whole reason for the shape of the rest of this class. It WILL break the day
 * Bonbast changes that markup, so every failure path returns null and never a zero or a guess: a
 * caller that cannot get a rate must keep using the last good one, not price an order at zero.
 */
final class Bonbast
{
    private const COOLDOWN = 'bonbast:retry-after';

    private const HOME = 'https://bonbast.com/';

    private const JSON = 'https://bonbast.com/json';

    /**
     * A browser's User-Agent, because the site does not answer a bare client.
     *
     * Not cloaking — the request is for one number from a page that shows it to everybody, twelve
     * times an hour. It is the minimum needed to be served the same HTML a person would be.
     *
     * That figure is the schedule in routes/console.php, and the two have to be changed together:
     * this sentence is the only place the politeness ceiling is written down, and it was «twice an
     * hour» while the fetch ran half-hourly. A manual product priced in dollars is repriced from
     * this number, so the fetch now runs every five minutes — which is how stale a shelf price may
     * be, not merely how old the crypto rails' rate is.
     */
    private const AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
        .'(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

    /**
     * Toman per US dollar, or null if the site could not be read.
     *
     * `usd2` is the BUY column — what the market pays for a dollar — and it is the right side of
     * the spread for this. A shop here RECEIVES dollars and thinks in Toman, so the honest question
     * is what those dollars fetch, not what it would cost to buy them. It is also the lower of the
     * two, which means the arithmetic that divides an order's Toman by this rate errs towards
     * charging the customer slightly more rather than the shop absorbing the difference.
     */
    public static function usd(): ?int
    {
        $rates = self::rates();

        return self::toman($rates['usd2'] ?? null) ?? self::toman($rates['usd1'] ?? null);
    }

    /**
     * Every rate the page carries, keyed as Bonbast keys them. Empty on any failure.
     *
     * @return array<string,mixed>
     */
    public static function rates(): array
    {
        if ((int) Cache::get(self::COOLDOWN, 0) > now()->timestamp) {
            return [];
        }
        try {
            $home = Http::withHeaders(['User-Agent' => self::AGENT])->timeout(15)->get(self::HOME);

            if (self::throttled($home) || ! $home->successful()) {
                return [];
            }

            if (! preg_match('/param:\s*"([^"]+)"/', $home->body(), $m)) {
                return [];
            }

            $json = Http::withHeaders([
                'User-Agent' => self::AGENT,
                'X-Requested-With' => 'XMLHttpRequest',
                'Referer' => self::HOME,
            ])
                ->withOptions(['cookies' => $home->cookies()])
                ->timeout(15)
                ->asForm()
                ->post(self::JSON, ['param' => $m[1]]);

            if (self::throttled($json) || ! $json->successful()) {
                return [];
            }

            $data = $json->json();

            // `{"reset":1}` is what a refused or spent token gets. It is a 200 with no rates in it,
            // so a caller checking only the status code would read it as success and then find
            // nothing — which is how this failed the first time it was tried by hand.
            return is_array($data) && ! isset($data['reset']) ? $data : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** One cooldown for the entire install. Never retry a 429 inside the same run. */
    private static function throttled(Response $response): bool
    {
        if ($response->status() !== 429 && ! ($response->status() === 503 && $response->header('Retry-After'))) {
            return false;
        }
        $retry = trim((string) $response->header('Retry-After'));
        $seconds = ctype_digit($retry) ? (int) $retry : (($at = strtotime($retry)) === false ? 900 : $at - now()->timestamp);
        $until = now()->addSeconds(max(60, min(86400, $seconds)));
        Cache::put(self::COOLDOWN, $until->timestamp, $until);

        return true;
    }

    /** A Bonbast figure («۲۰۰,۳۰۰» / «200,300») as whole Toman, or null if it is not a number. */
    private static function toman(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', Num::normalize((string) $value));

        return $digits === '' || (int) $digits <= 0 ? null : (int) $digits;
    }
}
