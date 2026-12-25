<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PricingService;
use Illuminate\Support\Collection;

/**
 * A list of digital products as buttons, none of which a phone cuts.
 *
 * A button is one line as wide as the phone, about thirty characters, and it carries the name, its
 * emoji, the stock mark and the price. Only the NAME used to be measured, so «Midjourney Standard
 * یک‌ماهه | 10,815,000 تومان» — a name of 27 characters — was drawn as it was and cut in the middle:
 * a seller kept shortening names that were already short.
 *
 * So the whole button is measured, for the list as one:
 *
 *  - every button fits → name and price on the button;
 *  - the names fit without their prices → the button is the full name, the prices are in the message;
 *  - a name is too long by itself, or two are the same → the rows are numbered as well, and the
 *    message holds the full names beside those numbers.
 *
 * The message's buttons and the bottom keyboard (ReplyNav) both read this, so their numbers agree.
 */
final class ProductShelf
{
    /** What a full-width button shows on an ordinary phone. */
    public const FITS = 32;

    /** Longer lists keep everything on the buttons: the message has no room for it. */
    public const LISTED = 40;

    /** What the lines above the buttons may take of a message's 4096 characters. */
    private const ROOM = 2800;

    /**
     * @param  array<int, string>  $labels  plan id → its button in the message, stock mark included
     * @param  array<int, string>  $bare  plan id → its button on the bottom keyboard, without what changes by itself
     * @param  array<int, string>  $numbers  plan id → «۱. », empty when the rows are not numbered
     * @param  string  $text  the lines the message carries above the buttons, or ''
     */
    private function __construct(
        public readonly array $labels,
        public readonly array $bare,
        public readonly array $numbers,
        public readonly string $text,
    ) {}

    /**
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, mixed>  $special  PricingService::shelfPrices()
     */
    public static function of(Collection $plans, array $special, Tenant $tenant): self
    {
        $rows = [];
        foreach ($plans as $plan) {
            $rows[(int) $plan->id] = [
                'sold' => PlanStock::soldOut($plan) ? '⛔️ ' : '',
                'mark' => PlanStock::soldOut($plan) ? '⛔️ ' : PlanStock::mark($plan, $tenant),
                'name' => PlanLabel::what($plan),
                'price' => PlanLabel::amount($plan, PricingService::shelfPrice($special, $plan)),
            ];
        }

        $whole = fn (array $r): string => self::priced($r['name'], $r['price']);
        if (count($rows) > self::LISTED || ! self::any($rows, fn (array $r) => self::width($r['mark'].$whole($r)) > self::FITS)) {
            return new self(
                array_map(fn (array $r) => $r['mark'].$whole($r), $rows),
                array_map(fn (array $r) => $r['sold'].$whole($r), $rows),
                [],
                '',
            );
        }

        $names = array_map(fn (array $r) => PremiumEmoji::strip($r['name']), $rows);
        $numbered = count(array_unique($names)) < count($names)
            || self::any($rows, fn (array $r) => self::width($r['mark'].$r['name']) > self::FITS);
        $each = max(20, min(130, intdiv(self::ROOM, count($rows)) - 30));

        $labels = $bare = $numbers = $lines = [];
        $n = 0;
        foreach ($rows as $id => $r) {
            $number = $numbered ? Num::persian((string) ++$n).'. ' : '';
            if ($numbered) {
                $numbers[$id] = $number;
            }
            $room = self::FITS - self::width($number.$r['mark']);
            $name = self::width($r['name']) > $room ? rtrim(PremiumEmoji::truncate($r['name'], $room - 1)).'…' : $r['name'];
            $labels[$id] = $number.$r['mark'].$name;
            $bare[$id] = $number.$r['sold'].$name;
            $lines[] = PlanLabel::RLM.($numbered ? $number : '▫️ ').self::priced(PremiumEmoji::truncate($r['name'], $each), $r['price']);
        }

        return new self($labels, $bare, $numbers, implode("\n", $lines));
    }

    /** How many characters a reader sees: no tag markup, no direction mark, no half-space. */
    public static function width(string $label): int
    {
        return mb_strlen((string) preg_replace('/[\x{200B}-\x{200F}\x{FE0F}]/u', '', PremiumEmoji::strip($label)));
    }

    private static function priced(string $name, string $price): string
    {
        return $name.PlanLabel::RLM.' | '.PlanLabel::RLM.$price;
    }

    /** @param  array<int, array<string, string>>  $rows */
    private static function any(array $rows, callable $test): bool
    {
        return array_filter($rows, $test) !== [];
    }
}
