<?php

namespace App\Console\Commands;

use App\Services\ExchangeRate;
use App\Support\RateCadence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Fetch the free-market dollar price, and the TON one.
 *
 * Scheduled about once a minute at an irregular gap (RateCadence, with `--paced`): the dollar every
 * run, TON only when its own five-minute turn has come. Run by hand, without `--paced`, it reads both.
 *
 * The dollar is the tether's price on Nobitex, Wallex and Bitpin, and the bonbast.com scrape when
 * those give nothing believable (ExchangeRate::refresh).
 *
 * Quiet when it works and quiet when it fails once — somebody else's market data is
 * expected to miss occasionally, and a shop owner woken by every transient 502 stops reading the
 * alerts. It speaks up only when the rate has gone stale enough that crypto invoices are being
 * priced against yesterday, which is the point at which somebody has to look.
 */
class FetchExchangeRateCommand extends Command
{
    protected $signature = 'bot:fetch-rate {--paced : Read TON only when its own turn has come (the scheduler passes this)}';

    protected $description = 'Fetch the USD price (tether on Nobitex, Wallex and Bitpin; bonbast.com as fallback) and the TON price';

    public function handle(ExchangeRate $rates): int
    {
        $this->dollar($rates);
        // After the dollar, because the TON fallback converts through it and the plausibility check
        // reads it — this run's figure rather than the last one.
        if (! $this->option('paced') || RateCadence::claim(RateCadence::TON)) {
            $this->ton($rates);
        }

        return self::SUCCESS;
    }

    /**
     * TON, for the suppliers that quote in it. Same shape as the dollar: quiet on one miss, a log line
     * once it is stale, and the products that follow it repriced when — and only when — it moved.
     */
    private function ton(ExchangeRate $rates): void
    {
        $before = $rates->ton();
        $rate = $rates->refreshTon();

        if ($rate !== null) {
            $this->info('TON rate: '.number_format($rate).' Toman via '.$rates->tonSource()
                .($before && $before !== $rate ? ' (was '.number_format($before).')' : ''));

            return;
        }

        $this->warn('Could not read the TON rate; keeping '.($before ? number_format($before).' Toman' : 'nothing'));

        if ($rates->tonIsStale()) {
            Log::warning('TON rate is stale', [
                'last_rate' => $before,
                'last_fetch' => $rates->tonFetchedAt()?->toIso8601String(),
                'last_source' => $rates->tonSource(),
            ]);
        }
    }

    private function dollar(ExchangeRate $rates): void
    {
        $before = $rates->market();
        $rate = $rates->refresh();

        if ($rate !== null) {
            $this->info('USD rate: '.number_format($rate).' Toman via '.$rates->source()
                .($before && $before !== $rate ? ' (was '.number_format($before).')' : ''));

            return;
        }

        $this->warn('Could not read the dollar rate; keeping '
            .($before ? number_format($before).' Toman' : 'nothing'));

        // Only once it matters. `isStale()` is true from the second consecutive miss onwards, so a
        // single failed run says nothing to anybody. Logged rather than pushed at shop owners:
        // this is one install-wide number, the affected shops are whichever ones have a crypto rail
        // on, and the settings screen already tells each of them how old their rate is — which is
        // where somebody investigating a mispriced invoice will actually be looking.
        if ($rates->isStale()) {
            Log::warning('Dollar rate is stale', [
                'last_rate' => $before,
                'last_fetch' => $rates->fetchedAt()?->toIso8601String(),
                'last_source' => $rates->source(),
            ]);
        }
    }
}
