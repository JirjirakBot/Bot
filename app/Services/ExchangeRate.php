<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\Bonbast;
use App\Support\RateCadence;
use App\Support\TetherMarket;
use App\Support\TonMarket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What a dollar is worth in Toman, for every part of the product that has to convert one.
 *
 * NowPayments prices in foreign currency (USD) and read a rate a seller had to type by hand. Nobody retypes a number twice an hour, so in practice the rate
 * was whatever it had been on the day the shop was set up, and every crypto sale after that was
 * priced against a market that had moved. That is not a rounding error at these spreads; it is
 * selling at a discount nobody agreed to.
 *
 * ── Where the number comes from ─────────────────────────────────────────────────────────────
 *
 * The tether's Toman books on Nobitex, Wallex and Bitpin (TetherMarket), which trade day and night;
 * bonbast.com (Bonbast) on the day none of them gives a believable answer. It was Bonbast alone
 * until a seller pointed out what that costs: its figure stops in the evening and on holidays, and
 * a shop that sells at midnight was converting at a rate hours behind the one its customers see.
 * The source of the stored figure is kept beside it, so a screen can say which one it is showing.
 *
 * ── Where the number lives ──────────────────────────────────────────────────────────────────
 *
 * PlatformSetting rather than the cache. A rate held only in the cache is gone the first time
 * anybody flushes it, and «gone» here means every crypto invoice in the install falls back to a
 * constant from .env that was last true years ago. The row survives a flush, a deploy and a Redis
 * restart, and carries the timestamp that lets a screen say how fresh it is instead of implying it
 * is live.
 *
 * ── Precedence, and why the shop still wins ─────────────────────────────────────────────────
 *
 * A shop's own figure beats the market one, always. A seller who deliberately prices at a margin
 * over market — most of them do — must not have that quietly overwritten twice an hour by a fetch
 * they did not ask for. The automatic rate is what fills the gap when they have set nothing, which
 * until now was «❌ تنظیم نشده» and a fallback constant.
 */
class ExchangeRate
{
    private const KEY = 'usd_irt_rate';

    private const KEY_AT = 'usd_irt_rate_at';

    /** Which market the stored figure came from: the books joined by «+», or self::BONBAST. */
    private const KEY_SOURCE = 'usd_irt_rate_source';

    public const BONBAST = 'bonbast';

    /** @var array<string,string> */
    public const SOURCE_LABELS = [
        TetherMarket::NOBITEX => 'نوبیتکس',
        TetherMarket::WALLEX => 'والکس',
        TetherMarket::BITPIN => 'بیت‌پین',
        self::BONBAST => 'بن‌بست',
    ];

    /** The stored figure is kept to this many Toman: «۲۶۹٬۵۵۰», not «۲۶۹٬۵۴۹». */
    private const ROUND_TO = 50;

    /**
     * How far a reading must sit from the stored figure before it replaces it.
     *
     * A book's middle moves by a few Toman on every read, and every change of this number reprices
     * each dollar-priced product in the install and writes an audit row for it — 288 times a day,
     * for prices that end one rounding step apart. A tenth of a percent is under any spread a dollar
     * is really exchanged at, so the rate still follows the market and the shelf stops flickering.
     * The read is still recorded as fresh: an unchanged figure is an answer, not a missed run.
     */
    public const STEP = 0.001;

    /**
     * How old the stored rate may get before a screen should stop presenting it as current.
     *
     * Twice the fetch interval, plus five minutes' slack: one missed run is a blip, two in a row means
     * the scrape is broken and somebody should be told rather than shown a day-old number with no
     * caveat on it.
     *
     * Tied to the five-minute cadence in routes/console.php: two intervals plus five minutes.
     */
    private const STALE_AFTER_MINUTES = 15;

    /** The last successfully fetched market rate, in Toman. Null if one has never been fetched. */
    public function market(): ?int
    {
        $value = (int) PlatformSetting::get(self::KEY, '0');

        return $value > 0 ? $value : null;
    }

    public function fetchedAt(): ?Carbon
    {
        $at = PlatformSetting::get(self::KEY_AT);

        return $at ? Carbon::parse($at) : null;
    }

    public function isStale(): bool
    {
        $at = $this->fetchedAt();

        return $at === null || $at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /** Where the stored figure came from — «nobitex+wallex+bitpin», «bonbast» — or null before the first read. */
    public function source(): ?string
    {
        return PlatformSetting::get(self::KEY_SOURCE) ?: null;
    }

    /** «نوبیتکس، والکس، بیت‌پین» / «بن‌بست», for a line that says where the number is from. */
    public function sourceLabel(): ?string
    {
        $source = $this->source();
        if ($source === null) {
            return null;
        }

        return implode('، ', array_map(
            fn (string $name): string => self::SOURCE_LABELS[$name] ?? $name,
            explode('+', $source),
        ));
    }

    /** Is the stored figure a tether price from the exchanges, rather than the Bonbast dollar? */
    public function fromTetherMarket(): bool
    {
        $source = $this->source();

        return $source !== null && $source !== self::BONBAST;
    }

    /**
     * Go and get it. Returns the stored rate, or null if no source could be read.
     *
     * The tether books first, Bonbast when they give nothing believable — in that order because the
     * books are the ones that are open when a shop is selling, and because a scrape is the source
     * that should be asked least.
     *
     * Not on the first silent run, though. The tether sits a little under one percent over Bonbast's
     * buy column, so handing the rate to Bonbast for the five minutes three exchanges were slow and
     * taking it back on the next run would move every dollar-priced product down and up again for
     * nothing. A tether figure that is still fresh is kept, and the run reported as a miss; Bonbast
     * takes over once that figure has gone stale — the point at which the books are really out.
     *
     * A failed fetch deliberately leaves the stored rate ALONE. The last known market price is a far
     * better answer than no answer — a rate of zero, or a fall back to the .env constant, would
     * reprice every crypto invoice in the install the moment every source had a bad afternoon.
     */
    public function refresh(): ?int
    {
        $previous = $this->market();
        $reading = TetherMarket::fetch($previous);

        if ($reading === null && $this->fromTetherMarket() && ! $this->isStale()) {
            return null;
        }

        [$usd, $source] = $reading !== null
            ? [$reading['toman'], implode('+', $reading['sources'])]
            // The scrape keeps its own pace whatever the tether books do: the books are read about once
            // a minute now, and a fallback asked at that rate is a scrape twelve times what Bonbast::AGENT
            // promises. A turn skipped here is a miss, and the last rate stands (see below).
            : [RateCadence::claim(RateCadence::BONBAST) ? Bonbast::usd() : null, self::BONBAST];

        if ($usd === null) {
            return null;
        }

        $usd = (int) (round($usd / self::ROUND_TO) * self::ROUND_TO);
        if ($previous !== null && abs($usd / $previous - 1) < self::STEP) {
            $usd = $previous;
        }

        PlatformSetting::put(self::KEY, (string) $usd);
        PlatformSetting::put(self::KEY_AT, now()->toIso8601String());
        PlatformSetting::put(self::KEY_SOURCE, $source);

        return $usd;
    }

    // ── TON ─────────────────────────────────────────────────────────────────────────────────

    private const TON_KEY = 'ton_irt_rate';

    private const TON_KEY_AT = 'ton_irt_rate_at';

    private const TON_KEY_SOURCE = 'ton_irt_rate_source';

    /** When a market last ANSWERED, believed or doubted — see tonBaselineTrusted(). */
    private const TON_KEY_SEEN = 'ton_irt_rate_seen_at';

    /**
     * How far one reading may move from a FRESH previous one before it is doubted rather than stored.
     *
     * TonMarket's bounds catch a figure that is wrong by a factor of a thousand; they cannot tell
     * 1.6 dollars from 16, which is what a rial read as a Toman looks like. The last good reading
     * can: against it, the tenfold mistake is a 900٪ move. A real move that large in ten minutes is
     * a market in crisis, and holding the previous figure for one more run is the cautious answer.
     *
     * Only against a reading that is itself fresh. A stale one is exactly the case where a big move
     * is expected — the fetch has been broken for hours — and refusing it would pin the rate to the
     * last day it worked, for ever.
     */
    public const TON_MAX_JUMP = 0.35;

    /** The last believed TON price, in Toman. Null if one has never been read. */
    public function ton(): ?int
    {
        $value = (int) PlatformSetting::get(self::TON_KEY, '0');

        return $value > 0 ? $value : null;
    }

    public function tonFetchedAt(): ?Carbon
    {
        $at = PlatformSetting::get(self::TON_KEY_AT);

        return $at ? Carbon::parse($at) : null;
    }

    /** Which market answered last — TonMarket::NOBITEX or TonMarket::COINGECKO. */
    public function tonSource(): ?string
    {
        return PlatformSetting::get(self::TON_KEY_SOURCE);
    }

    /** Same cadence, same threshold as the dollar: the one scheduled command fetches both. */
    public function tonIsStale(): bool
    {
        $at = $this->tonFetchedAt();

        return $at === null || $at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /**
     * Read TON again. Returns the stored figure, or null when nothing believable came back.
     *
     * A failed or doubted read leaves the last good rate ALONE, as refresh() does for the dollar.
     */
    public function refreshTon(): ?int
    {
        $reading = TonMarket::fetch($this->market());
        if ($reading === null) {
            return null;
        }

        $previous = $this->ton();
        if ($previous !== null && $this->tonBaselineTrusted()
            && abs($reading['toman'] / $previous - 1) > self::TON_MAX_JUMP) {
            // A move this big is believed only when the other market says the same. Without this, a
            // real crash would be held back until the baseline went stale; with the baseline aged by
            // answers alone (below), it would be held back for ever.
            $other = TonMarket::corroborate($reading['source'], $this->market());
            if ($other === null || abs($reading['toman'] / $other - 1) > self::TON_MAX_JUMP) {
                // The market DID answer — it is the answer that is doubted. Noted, so a slip that
                // persists keeps the guard up instead of outlasting it: the stored figure going stale
                // used to be what lowered the guard, and a rejected reading is exactly what never
                // refreshes the stored figure, so a lasting tenfold error was stored 25 minutes in.
                PlatformSetting::put(self::TON_KEY_SEEN, now()->toIso8601String());
                Log::warning('TON rate reading doubted and discarded', [
                    'reading' => $reading['toman'], 'source' => $reading['source'], 'previous' => $previous, 'other' => $other,
                ]);

                return null;
            }
        }

        PlatformSetting::put(self::TON_KEY, (string) $reading['toman']);
        PlatformSetting::put(self::TON_KEY_AT, now()->toIso8601String());
        PlatformSetting::put(self::TON_KEY_SEEN, now()->toIso8601String());
        PlatformSetting::put(self::TON_KEY_SOURCE, $reading['source']);

        return $reading['toman'];
    }

    /**
     * Is the last good reading a fair yardstick for this one?
     *
     * Yes while the markets have been ANSWERING recently — stored or doubted alike. After a real
     * outage (nothing heard for longer than the stale window) a big move is expected, not suspicious,
     * and the guard stands aside; a run of doubted answers is not an outage and keeps it up.
     */
    private function tonBaselineTrusted(): bool
    {
        $seen = PlatformSetting::get(self::TON_KEY_SEEN);
        $at = $seen ? Carbon::parse($seen) : $this->tonFetchedAt();

        return $at !== null && $at->gte(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    // ── one question, any currency ──────────────────────────────────────────────────────────

    /**
     * The market's Toman price for one unit of `$currency`, or null when no market publishes it.
     *
     * The tether is the dollar here, as everywhere else in this class (usdtFor says why).
     */
    public function marketFor(string $currency): ?int
    {
        return match (strtoupper(trim($currency))) {
            'USD', 'USDT' => $this->market(),
            'TON' => $this->ton(),
            default => null,
        };
    }

    public function fetchedAtFor(string $currency): ?Carbon
    {
        return strtoupper(trim($currency)) === 'TON' ? $this->tonFetchedAt() : $this->fetchedAt();
    }

    public function isStaleFor(string $currency): bool
    {
        return strtoupper(trim($currency)) === 'TON' ? $this->tonIsStale() : $this->isStale();
    }

    /** Toman per USD for the NowPayments rail: its own figure, else a fresh market, else 0. */
    public function usdFor(?Tenant $tenant): int
    {
        return $this->rateFor($tenant, 'nowpay', 'usd_irt_rate');
    }

    /**
     * Toman per USDT for the Cryptomus rail.
     *
     * The same figure as the dollar, which is now usually the tether's own price on the exchanges
     * (see the class comment) and the Bonbast dollar only when those are silent — a stablecoin is
     * within a fraction of a percent of it on any normal day. A shop that wants its own spread can
     * still type its own figure, and that figure still wins.
     */
    public function usdtFor(?Tenant $tenant): int
    {
        return $this->rateFor($tenant, 'crypto', 'usdt_irt_rate');
    }

    /**
     * Toman per USD for the Plisio rail.
     *
     * A rate of its own rather than a shared one, because a shop may well run two crypto providers
     * at different margins — and because the alternative, reading another rail's field, would mean
     * a seller who has never opened the NowPayments screen silently inherits a number from it.
     */
    public function plisioUsdFor(?Tenant $tenant): int
    {
        return $this->rateFor($tenant, 'plisio', 'usd_irt_rate');
    }

    /**
     * How old the market figure may be and still price an invoice.
     *
     * Long enough to ride out an evening the exchanges were unreachable, short enough that a shop does not sell at last
     * week's dollar. Past it a rail with no rate of its own is not offered — see sells().
     */
    public const SELLABLE_HOURS = 6;

    /**
     * The precedence every rail shares: the shop's own figure, then a market figure young enough to sell at, then 0 —
     * «cannot be priced». Written once so a rail added later cannot get the order subtly wrong.
     *
     * The last step used to be a constant from .env, 60,000 Toman to the dollar out of the box: on a server that had
     * never reached a market, a 600,000-Toman service was invoiced at ten dollars when the dollar was over 200,000.
     */
    private function rateFor(?Tenant $tenant, string $rail, string $field): int
    {
        $own = (int) ($tenant?->payment_config[$rail][$field] ?? 0);
        if ($own > 0) {
            return $own;
        }
        $at = $this->fetchedAt();

        return $at !== null && $at->gt(now()->subHours(self::SELLABLE_HOURS)) ? (int) $this->market() : 0;
    }

    /** Can this rail turn a Toman price into an invoice right now? True for every rail that is not priced in dollars. */
    public function sells(Tenant $tenant, string $rail): bool
    {
        return match ($rail) {
            'nowpay' => $this->usdFor($tenant) > 0,
            'plisio' => $this->plisioUsdFor($tenant) > 0,
            'crypto' => $this->usdtFor($tenant) > 0,
            default => true,
        };
    }

    /**
     * What is wrong with a rate a seller typed, next to the market — or null. Only what cannot be a margin: a figure in
     * rials, or one with a digit missing, which would invoice every customer at a tenth of the price or ten times it.
     */
    public function rateProblem(int $rate, string $currency = 'USD'): ?string
    {
        $market = $this->isStaleFor($currency) ? null : $this->marketFor($currency);
        if ($market === null || $market <= 0 || ($rate >= $market / 2 && $rate <= $market * 2)) {
            return null;
        }

        return 'این نرخ با بازار نمی‌خواند (بازار الان حدود '.number_format($market).' تومان است). '
            .($rate > $market ? 'شاید به ریال نوشته‌اید یا یک صفر زیاد دارد.' : 'شاید یک رقم جا افتاده است.');
    }
}
