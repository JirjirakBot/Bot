<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * What the wheel can pay out, and how likely each outcome is.
 *
 * ── A prize used to be a number ─────────────────────────────────────────────────────────────
 *
 * The whole game was a list of toman amounts credited to the wallet. That is one reward, and it is
 * the most expensive one a shop has: cash in a wallet is spendable on anything, refundable in
 * practice, and worth exactly its face value to the customer whether or not they ever buy again.
 * «چرا نمیتونم گردونه شانس رو با کد تخفیف بذارم» is the right question — a discount code costs the
 * shop nothing unless it produces a sale, and it produces one because it expires.
 *
 * So a prize is now a SHAPE, and the three shapes are:
 *
 *   ['kind' => 'cash',     'amount' => 50000]
 *   ['kind' => 'discount', 'type' => 'percent'|'fixed', 'value' => 20, 'days' => 7]
 *   ['kind' => 'config',   'plan_id' => 12, 'name' => 'یک ماهه ۵۰ گیگ']
 *
 * A bare integer is still read as cash, because that is what every shop's configuration currently
 * holds and a migration that silently emptied the wheel would take the game off every one of them.
 *
 * ── Equal odds by default, the seller's percentages on request ──────────────────────────────
 *
 * In the default mode every distinct prize gets exactly one slot, so the odds are 1/n and the screen
 * can say so. A repeated prize must never act as a hidden weight: two «۵۰٬۰۰۰ تومان» rows would
 * double that outcome's chance while the screen still promised equal ones. The identity of a prize is
 * therefore its whole shape — a 20% coupon for 7 days and a 20% coupon for 30 days are two prizes.
 *
 * «🎲 حالت شانسی» (`mode = weighted`) lets the seller give each prize its own percentage, and the
 * blank («پوچ») a share of its own. The weights live beside the prizes, keyed by the prize's
 * identity (`weights[key] = percent`), so the prize list keeps its compact shape and switching the
 * mode off and on again loses nothing. Both modes draw through the same pick(): equal odds are
 * simply every weight being one.
 */
final class FairLottery
{
    public const CASH = 'cash';

    public const DISCOUNT = 'discount';

    /**
     * A free service built from one of the shop's plans — «🎁 کانفیگ». Delivered the way a raffle's
     * plan prize is: a zero-toman PAID order the provisioning job builds, so no wholesale charge, no
     * referral commission and no cashback ever ride on it (none of them run outside markPaid()).
     */
    public const CONFIG = 'config';

    /** `branding.lottery.mode`: every prize one slot (the default), or the seller's percentages. */
    public const EQUAL = 'equal';

    public const WEIGHTED = 'weighted';

    /** How long a won coupon lasts when the seller did not say. A week: long enough to use, short
     * enough to be the reason they come back this week rather than one day. */
    public const DEFAULT_DAYS = 7;

    /**
     * The wheel's prizes, each in canonical shape, distinct, in the seller's own order.
     *
     * @return list<array{kind:string, amount:int, type:string, value:int, days:int, plan_id:int, name:string}>
     */
    public static function normalize(mixed $prizes): array
    {
        if (! is_array($prizes)) {
            return [];
        }

        $out = [];
        $seen = [];

        foreach ($prizes as $prize) {
            $entry = self::entry($prize);
            if ($entry === null) {
                continue;
            }

            $key = self::key($entry);
            if (! isset($seen[$key])) {
                $out[] = $entry;
                $seen[$key] = true;
            }
        }

        return $out;
    }

    /**
     * One configured prize in canonical shape, or null if it is not a prize at all.
     *
     * @return array{kind:string, amount:int, type:string, value:int, days:int, plan_id:int, name:string}|null
     */
    private static function entry(mixed $prize): ?array
    {
        // The legacy shape, and still the commonest: a bare amount means cash.
        if (is_numeric($prize)) {
            return self::cash((int) $prize);
        }

        if (! is_array($prize)) {
            return null;
        }

        if (($prize['kind'] ?? null) === self::CONFIG) {
            $planId = (int) ($prize['plan_id'] ?? 0);

            return $planId > 0 ? self::config($planId, (string) ($prize['name'] ?? '')) : null;
        }

        if (($prize['kind'] ?? self::CASH) !== self::DISCOUNT) {
            return is_numeric($prize['amount'] ?? null) ? self::cash((int) $prize['amount']) : null;
        }

        $value = (int) ($prize['value'] ?? 0);
        if ($value <= 0) {
            return null;   // a 0% coupon is not a prize; it is a broken row
        }

        $type = ($prize['type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';

        return [
            'kind' => self::DISCOUNT,
            'amount' => 0,
            'type' => $type,
            // A percentage above 100 would price the order below zero.
            'value' => $type === 'percent' ? min(100, $value) : $value,
            'days' => max(1, (int) ($prize['days'] ?? self::DEFAULT_DAYS)),
            'plan_id' => 0,
            'name' => '',
        ];
    }

    /** @return array{kind:string, amount:int, type:string, value:int, days:int, plan_id:int, name:string} */
    public static function cash(int $amount): array
    {
        return ['kind' => self::CASH, 'amount' => max(0, $amount), 'type' => 'fixed', 'value' => 0, 'days' => 0, 'plan_id' => 0, 'name' => ''];
    }

    /** @return array{kind:string, amount:int, type:string, value:int, days:int, plan_id:int, name:string} */
    public static function discount(string $type, int $value, int $days = self::DEFAULT_DAYS): array
    {
        return self::entry(['kind' => self::DISCOUNT, 'type' => $type, 'value' => $value, 'days' => $days])
            ?? self::cash(0);
    }

    /**
     * A free service from this plan. `name` is the plan's name when the prize was set — kept so the
     * prize can be named without a query (a label is drawn per row, per spin). The plan itself is
     * looked up again at the spin, so a plan since deleted or sold out is never handed out.
     *
     * @return array{kind:string, amount:int, type:string, value:int, days:int, plan_id:int, name:string}
     */
    public static function config(int $planId, string $name = ''): array
    {
        return [
            'kind' => self::CONFIG, 'amount' => 0, 'type' => '', 'value' => 0, 'days' => 0,
            'plan_id' => max(0, $planId), 'name' => mb_substr(trim($name), 0, 60),
        ];
    }

    /**
     * The prize as it is STORED, which is not the same as the prize as it is read.
     *
     * Cash goes back to a bare integer, because that is the shape every shop's `branding.lottery`
     * already holds and the shape the mini-app and the seeders write. Only a coupon or a config needs
     * the object, so only they get one: a shop that never offers one has a configuration
     * byte-identical to the one it had before prizes had kinds.
     *
     * @param  array{kind:string, amount:int, type:string, value:int, days:int}  $entry
     */
    public static function compact(array $entry): int|array
    {
        if (($entry['kind'] ?? null) === self::CONFIG) {
            return ['kind' => self::CONFIG, 'plan_id' => (int) $entry['plan_id'], 'name' => (string) ($entry['name'] ?? '')];
        }

        if (($entry['kind'] ?? self::CASH) !== self::DISCOUNT) {
            return (int) ($entry['amount'] ?? 0);
        }

        return [
            'kind' => self::DISCOUNT,
            'type' => $entry['type'],
            'value' => (int) $entry['value'],
            'days' => (int) $entry['days'],
        ];
    }

    /** What makes two prizes the same prize. */
    public static function key(array $entry): string
    {
        return match ($entry['kind'] ?? self::CASH) {
            self::DISCOUNT => self::DISCOUNT.':'.$entry['type'].':'.$entry['value'].':'.$entry['days'],
            // The plan is the prize; its remembered name is only how it reads.
            self::CONFIG => self::CONFIG.':'.(int) ($entry['plan_id'] ?? 0),
            default => self::CASH.':'.(int) ($entry['amount'] ?? 0),
        };
    }

    /**
     * The id a prize row's buttons carry — derived from the prize, so it is stable.
     *
     * The 🗑 used to name a prize by its POSITION in the list: delete one, and a confirmation still
     * on screen for the prize that used to be third deleted whichever one is third now. The identity
     * of a prize is already its shape (duplicates are refused), so the id is a digest of that: a stale
     * button names the prize it was drawn for, or nothing at all. It starts with a letter so a bare
     * index from an old message can never be read as one.
     */
    public static function id(array $entry): string
    {
        return 'w'.substr(sha1(self::key($entry)), 0, 9);
    }

    public static function isId(string $ref): bool
    {
        return preg_match('/^w[0-9a-f]{9}$/', $ref) === 1;
    }

    /** The prize whose id this is, or null — a stale or legacy (positional) button. */
    public static function find(mixed $prizes, string $ref): ?array
    {
        if (! self::isId($ref)) {
            return null;
        }
        foreach (self::normalize($prizes) as $entry) {
            if (self::id($entry) === $ref) {
                return $entry;
            }
        }

        return null;
    }

    // ── odds ────────────────────────────────────────────────────────────

    /** Is this wheel set to the seller's own percentages rather than equal odds? */
    public static function isWeighted(array $config): bool
    {
        return ($config['mode'] ?? self::EQUAL) === self::WEIGHTED;
    }

    /** The share a prize was given, in whole percent — 0 when none was set. */
    public static function weightOf(array $config, array $entry): int
    {
        $weights = is_array($config['weights'] ?? null) ? $config['weights'] : [];

        return max(0, min(100, (int) ($weights[self::key($entry)] ?? 0)));
    }

    /** The «پوچ» share of a weighted wheel — stored as the blank prize's own weight. */
    public static function blankWeight(array $config): int
    {
        return self::weightOf($config, self::cash(0));
    }

    /**
     * Every outcome the wheel can land on, with its weight.
     *
     * Equal mode is exactly the wheel as it always was: each distinct prize one slot of weight one.
     * Weighted mode gives each prize the percentage the seller set, and the blank («پوچ») its own
     * share — once, whether or not a «۰ تومان» row also sits in the list, so «پوچ» cannot be counted
     * twice. `$available` drops a prize that cannot be given right now (a config whose plan was
     * deleted or sold out): it leaves the table and the rest keep their proportions. The seller's
     * «📊 شانس‌ها» reads this same table, so what they see is what the draw does; the customer is
     * shown none of it — only whether anything can be won (LotteryScreen).
     *
     * @param  (callable(array): bool)|null  $available
     * @return list<array{prize: array, weight: int}>
     */
    public static function odds(array $config, ?callable $available = null): array
    {
        $prizes = self::normalize($config['prizes'] ?? []);
        if ($available !== null) {
            $prizes = array_values(array_filter($prizes, $available));
        }

        if (! self::isWeighted($config)) {
            return array_map(fn (array $p) => ['prize' => $p, 'weight' => 1], $prizes);
        }

        $out = [];
        foreach ($prizes as $prize) {
            if (! self::isBlank($prize)) {
                $out[] = ['prize' => $prize, 'weight' => self::weightOf($config, $prize)];
            }
        }
        if (($blank = self::blankWeight($config)) > 0) {
            $out[] = ['prize' => self::cash(0), 'weight' => $blank];
        }

        return $out;
    }

    /** The sum of the weights — 100 when the seller's percentages add up. */
    public static function total(array $odds): int
    {
        return array_sum(array_map(fn (array $o) => max(0, (int) $o['weight']), $odds));
    }

    /**
     * The sum of the percentages the seller set on a weighted wheel, blank included — what the
     * admin screen checks against 100.
     */
    public static function configuredTotal(array $config): int
    {
        return self::total(self::odds(array_merge($config, ['mode' => self::WEIGHTED])));
    }

    /**
     * Each outcome's real chance, in percent, normalised to the total.
     *
     * Percentages that do not add up to 100 are not refused — an admin raising one prize before
     * lowering another passes through a total of 120 on the way — they are read in proportion, and
     * the admin screen says so. 30 out of 120 is a 25% chance, and 25% is what the customer is shown.
     *
     * @param  list<array{prize: array, weight: int}>  $odds
     * @return list<float>
     */
    public static function chances(array $odds): array
    {
        $total = self::total($odds);

        return array_map(fn (array $o) => $total > 0 ? (float) (max(0, (int) $o['weight']) * 100 / $total) : 0.0, $odds);
    }

    /**
     * Pick one outcome, each in proportion to its weight, with random_int (the OS CSPRNG).
     *
     * One number in [0, total) and a walk along the cumulative weights: equal odds are the special
     * case of every weight being one, which is why draw() below is this same function. A table whose
     * weights are all zero pays the blank — nothing was given a chance, so nothing can be won.
     * The optional picker is for deterministic tests only; it receives the total and must return an
     * integer in [0, total).
     *
     * @param  list<array{prize: array, weight: int}>  $odds
     */
    public static function pick(array $odds, ?callable $picker = null): array
    {
        $total = self::total($odds);
        if ($total <= 0) {
            return self::cash(0);
        }

        $roll = $picker ? $picker($total) : random_int(0, $total - 1);
        if (! is_int($roll) || $roll < 0 || $roll >= $total) {
            throw new InvalidArgumentException('Lottery picker returned an invalid index.');
        }

        foreach ($odds as $outcome) {
            $roll -= max(0, (int) $outcome['weight']);
            if ($roll < 0) {
                return $outcome['prize'];
            }
        }

        return self::cash(0); // unreachable: the roll is below the total
    }

    /**
     * Select one prize with uniform probability using PHP's cryptographically secure random_int.
     * The optional picker is solely for deterministic tests and must return an index in range.
     *
     * @return array{kind:string, amount:int, type:string, value:int, days:int}
     */
    public static function draw(mixed $prizes, ?callable $picker = null): array
    {
        $odds = self::odds(['prizes' => $prizes]) ?: [['prize' => self::cash(0), 'weight' => 1]];

        return self::pick($odds, $picker);
    }

    public static function probability(mixed $prizes): float
    {
        $count = count(self::normalize($prizes));

        return 1 / max(1, $count);
    }

    /**
     * Percentages to start a weighted wheel from: the current equal odds, in whole percent.
     *
     * Switching the mode on must not change a single chance by itself — the seller turns it on to
     * adjust the odds, and a wheel that jumped to «all zero» the moment they did would pay only
     * blanks until every row was edited. The remainder of 100 goes to the first rows.
     *
     * @return array<string, int> prize key => percent
     */
    public static function evenWeights(mixed $prizes): array
    {
        $prizes = self::normalize($prizes);
        $n = count($prizes);
        if ($n === 0) {
            return [];
        }

        $out = [];
        foreach ($prizes as $i => $prize) {
            $out[self::key($prize)] = intdiv(100, $n) + ($i < 100 % $n ? 1 : 0);
        }

        return $out;
    }

    /** «۳۳.۳۳٪», «۲۵٪» — a chance as the screens print it. */
    public static function percentLabel(float $chance): string
    {
        $rounded = round($chance, 2);
        $text = floor($rounded) == $rounded ? (string) (int) $rounded : number_format($rounded, 2);

        return Num::persian($text).'٪';
    }

    /** Is this the empty slot — the one the wheel can land on and pay nothing for? */
    public static function isBlank(array $entry): bool
    {
        return ($entry['kind'] ?? self::CASH) === self::CASH && (int) ($entry['amount'] ?? 0) <= 0;
    }

    /**
     * One prize in words, for a prize table, a confirmation and a win message alike.
     *
     * One function because the three used to be three: the admin list said «۵۰٬۰۰۰ تومان», the
     * delete confirmation said it again from its own expression, and the customer's win message
     * built a third sentence. A prize that gained a shape would have had to be taught to all three.
     */
    public static function label(mixed $prize): string
    {
        $entry = self::entry($prize) ?? self::cash(0);

        if ($entry['kind'] === self::CONFIG) {
            return 'کانفیگ رایگان «'.($entry['name'] !== '' ? $entry['name'] : 'پلن #'.Num::persian((string) $entry['plan_id'])).'»';
        }

        if ($entry['kind'] === self::DISCOUNT) {
            $amount = $entry['type'] === 'percent'
                ? Num::persian((string) $entry['value']).'٪'
                : Num::persian(number_format($entry['value'])).' تومان';

            return 'کد تخفیف '.$amount.' ('.Num::persian((string) $entry['days']).' روزه)';
        }

        return $entry['amount'] > 0
            ? Num::persian(number_format($entry['amount'])).' تومان'
            : 'پوچ (۰)';
    }
}
