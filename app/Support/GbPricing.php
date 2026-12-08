<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * A plan's price as volume × a per-gigabyte rate — the arithmetic behind «🪄 چند پلن با قیمت هر گیگ»
 * (PlanBatchScreen), in one place so the preview and
 * what is written can never disagree.
 *
 * ── One rate per DURATION, never one rate for the shop ──────────────────────────────────────
 *
 * «قیمت یک ماهه با ۲ ماهه فرق داره». Ten gigabytes that must be used in thirty days and ten that last
 * ninety are different products, and a single shop-wide rate would price them the same. A multiplier
 * per duration («دو ماهه = ۱.۵ برابر») is a second number the seller has to invent and then check;
 * what they actually know is «هر گیگ یک ماهه ۲۰۰۰، سه ماهه ۲۵۰۰». So the rate is asked per duration,
 * and a duration left without one is not touched.
 *
 * ── Rounded, because nobody sells a plan at 37,350 تومان ───────────────────────────────────
 *
 * 15 GB × 2,490 is 37,350. The seller picks the step (a thousand by default) and the price is rounded
 * to the nearest one of it, never below a step — so a tiny plan at a tiny rate is a thousand toman,
 * not zero.
 */
final class GbPricing
{
    /** The rounding steps a seller cycles through; 1 = «بدون گرد کردن». The first is the default. */
    public const ROUNDINGS = [1000, 5000, 10000, 1];

    /** No per-gigabyte rate above this — a pasted wall of nines is a typo, not a price. */
    public const MAX_RATE = 100_000_000;

    /** Volumes offered for a batch, and the ones ticked when the picker first opens. */
    public const SUGGESTED = [5, 10, 15, 20, 25, 30, 40, 50, 60, 75, 100, 150, 200, 250, 300, 400];

    public const PRESELECTED = [10, 20, 30, 50, 100];

    /** The most plans one batch may create — a keyboard and a preview past this stop being readable. */
    public const MAX_BATCH = 20;

    public static function price(float $gb, int $rate, int $rounding = 1000): int
    {
        $rounding = in_array($rounding, self::ROUNDINGS, true) ? $rounding : self::ROUNDINGS[0];
        $raw = $gb * max(0, $rate);
        if ($raw <= 0) {
            return 0;
        }

        return (int) max($rounding, round($raw / $rounding) * $rounding);
    }

    /** The step after this one, for the «🔢 گرد کردن» button. */
    public static function nextRounding(int $rounding): int
    {
        $i = array_search($rounding, self::ROUNDINGS, true);

        return self::ROUNDINGS[$i === false ? 0 : ($i + 1) % count(self::ROUNDINGS)];
    }

    public static function roundingLabel(int $rounding): string
    {
        return $rounding <= 1 ? 'بدون گرد کردن' : 'به نزدیک‌ترین '.Num::persian(number_format($rounding)).' تومان';
    }

    /**
     * The typed rate, or null when it is not one plain whole number in range.
     *
     * «تومان» and thousands separators are read, as the bulk-price amount reads them; anything else
     * (a fraction, a range, two numbers) is asked again rather than guessed at.
     */
    public static function parseRate(string $input): ?int
    {
        $text = trim((string) preg_replace('/\s*(تومان|ت)$/u', '', trim(Num::normalize($input))));
        $rate = Num::whole($text);

        return $rate !== null && $rate > 0 && $rate <= self::MAX_RATE ? $rate : null;
    }

    /**
     * Can this plan be priced from its volume? It needs a volume and a single price.
     *
     * Unlimited plans have no volume to multiply, metered ones are already sold per gigabyte, and a
     * per-unit or pooled product is not a server plan at all.
     */
    public static function applies(Plan $plan): bool
    {
        return (float) $plan->data_limit_gb > 0
            && ! $plan->isMetered()
            && ! $plan->isUnitPriced()
            && ! $plan->is_manual
            && ! ProductKind::isProduct($plan);
    }

    /**
     * What these plans charge per gigabyte today, on average — the hint beside every rate question,
     * so a seller who wants «a bit more than now» does not have to divide thirty prices in their head.
     *
     * @param  Collection<int,Plan>  $plans
     */
    public static function currentRate(Collection $plans): ?int
    {
        $priced = $plans->filter(fn (Plan $p) => (float) $p->data_limit_gb > 0 && (int) $p->price_retail > 0);
        if ($priced->isEmpty()) {
            return null;
        }

        return (int) round($priced->sum(fn (Plan $p) => (int) $p->price_retail) / $priced->sum(fn (Plan $p) => (float) $p->data_limit_gb));
    }
}
