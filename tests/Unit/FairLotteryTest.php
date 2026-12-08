<?php

namespace Tests\Unit;

use App\Support\FairLottery;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The wheel's two promises: every outcome is equally likely, and a prize is whatever the seller said.
 *
 * A prize used to be an integer amount of toman. It is now a shape — cash to the wallet, or a
 * one-use discount code with an expiry — and a bare integer still reads as cash, because that is what
 * every shop's stored configuration holds. A migration that silently emptied the wheel would take the
 * game off all of them.
 */
class FairLotteryTest extends TestCase
{
    public function test_a_bare_amount_is_still_read_as_cash(): void
    {
        $prizes = FairLottery::normalize([0, '10000', 0, -5, 20000, 'bad']);

        $this->assertSame(
            [FairLottery::cash(0), FairLottery::cash(10000), FairLottery::cash(20000)],
            $prizes,
            'distinct, non-negative, in the order the seller configured',
        );
        $this->assertSame([], FairLottery::normalize(['bad', null]));
    }

    public function test_a_coupon_prize_keeps_its_type_value_and_expiry(): void
    {
        $prizes = FairLottery::normalize([
            5000,
            ['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 7],
            ['kind' => 'discount', 'type' => 'fixed', 'value' => 30000, 'days' => 3],
        ]);

        $this->assertCount(3, $prizes);
        $this->assertSame('cash', $prizes[0]['kind']);
        $this->assertSame(['discount', 'percent', 20, 7], [
            $prizes[1]['kind'], $prizes[1]['type'], $prizes[1]['value'], $prizes[1]['days'],
        ]);
        $this->assertSame(['discount', 'fixed', 30000, 3], [
            $prizes[2]['kind'], $prizes[2]['type'], $prizes[2]['value'], $prizes[2]['days'],
        ]);
    }

    /** A percentage over 100 would price an order below zero; a 0% coupon is not a prize at all. */
    public function test_a_nonsensical_coupon_is_clamped_or_dropped(): void
    {
        $prizes = FairLottery::normalize([
            ['kind' => 'discount', 'type' => 'percent', 'value' => 250],
            ['kind' => 'discount', 'type' => 'percent', 'value' => 0],
        ]);

        $this->assertCount(1, $prizes);
        $this->assertSame(100, $prizes[0]['value']);
        $this->assertSame(FairLottery::DEFAULT_DAYS, $prizes[0]['days'], 'an unsaid expiry gets the default');
    }

    /**
     * The identity of a prize is its whole shape.
     *
     * A 20% coupon for seven days and a 20% coupon for thirty are two different prizes, and two of
     * the SAME one would double that outcome's chance while the screen still promises equal odds.
     */
    public function test_duplicates_collapse_on_the_whole_shape(): void
    {
        $prizes = FairLottery::normalize([
            ['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 7],
            ['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 7],
            ['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 30],
        ]);

        $this->assertCount(2, $prizes);
    }

    public function test_every_distinct_prize_owns_exactly_one_selectable_index(): void
    {
        $prizes = [0, 10000, 20000, 50000];

        foreach ($prizes as $index => $expected) {
            $actual = FairLottery::draw($prizes, fn (int $count): int => $index);
            $this->assertSame($expected, $actual['amount']);
        }

        // Repeating a value cannot secretly increase its probability.
        $this->assertSame(50000, FairLottery::draw([0, 0, 50000, 50000], fn (int $count): int => $count - 1)['amount']);
        $this->assertSame(0.25, FairLottery::probability($prizes));
    }

    public function test_invalid_test_picker_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FairLottery::draw([10, 20], fn (int $count): int => $count);
    }

    /** «پوچ» is the one prize the wheel pays nothing for, and it has to be recognisable as such. */
    public function test_the_blank_slot_is_recognised(): void
    {
        $this->assertTrue(FairLottery::isBlank(FairLottery::cash(0)));
        $this->assertFalse(FairLottery::isBlank(FairLottery::cash(1)));
        $this->assertFalse(FairLottery::isBlank(FairLottery::discount('percent', 10)));
    }

    public function test_a_prize_states_itself_in_one_place(): void
    {
        $this->assertStringContainsString('پوچ', FairLottery::label(0));
        $this->assertStringContainsString('تومان', FairLottery::label(50000));
        $this->assertStringContainsString('٪', FairLottery::label(FairLottery::discount('percent', 20, 7)));
        $this->assertStringContainsString('روزه', FairLottery::label(FairLottery::discount('fixed', 30000, 3)));
    }

    // ── 🎁 کانفیگ ──────────────────────────────────────────────────────

    public function test_a_config_prize_is_its_plan_and_round_trips_through_storage(): void
    {
        $prize = FairLottery::config(12, '۵۰ گیگ');

        $this->assertSame('config:12', FairLottery::key($prize));
        $this->assertSame(['kind' => 'config', 'plan_id' => 12, 'name' => '۵۰ گیگ'], FairLottery::compact($prize));
        $this->assertSame([$prize], FairLottery::normalize([FairLottery::compact($prize)]));
        $this->assertStringContainsString('۵۰ گیگ', FairLottery::label($prize));
        $this->assertFalse(FairLottery::isBlank($prize));

        // A renamed plan is still the same prize; a config without a plan is no prize at all.
        $this->assertCount(1, FairLottery::normalize([FairLottery::compact($prize), ['kind' => 'config', 'plan_id' => 12, 'name' => 'x']]));
        $this->assertSame([], FairLottery::normalize([['kind' => 'config', 'plan_id' => 0]]));
    }

    public function test_a_prize_id_is_stable_distinct_and_never_a_bare_index(): void
    {
        $a = FairLottery::id(FairLottery::cash(10000));

        $this->assertSame($a, FairLottery::id(FairLottery::cash(10000)));
        $this->assertNotSame($a, FairLottery::id(FairLottery::cash(20000)));
        $this->assertTrue(FairLottery::isId($a));
        $this->assertFalse(FairLottery::isId('1'));
        $this->assertNull(FairLottery::find([10000], '0'), 'a positional button from an old message names nothing');
        $this->assertSame(10000, FairLottery::find([0, 10000], $a)['amount']);
    }

    // ── 🎲 حالت شانسی ───────────────────────────────────────────────────

    public function test_equal_mode_is_every_prize_one_slot(): void
    {
        $odds = FairLottery::odds(['prizes' => [0, 10000], 'weights' => ['cash:10000' => 90]]);

        $this->assertSame([1, 1], array_column($odds, 'weight'), 'weights are ignored until the mode is on');
    }

    public function test_weighted_mode_uses_the_percentages_and_counts_the_blank_once(): void
    {
        $odds = FairLottery::odds([
            'mode' => 'weighted',
            // A «۰ تومان» row AND a blank share: «پوچ» must still be ONE outcome.
            'prizes' => [0, 10000, 50000],
            'weights' => ['cash:10000' => 60, 'cash:50000' => 10, 'cash:0' => 30],
        ]);

        $this->assertSame([10000, 50000, 0], array_map(fn ($o) => $o['prize']['amount'], $odds));
        $this->assertSame([60, 10, 30], array_column($odds, 'weight'));
        $this->assertSame(100, FairLottery::total($odds));
    }

    public function test_the_weighted_pick_walks_the_cumulative_weights(): void
    {
        $odds = [
            ['prize' => FairLottery::cash(1), 'weight' => 60],
            ['prize' => FairLottery::cash(2), 'weight' => 0],
            ['prize' => FairLottery::cash(3), 'weight' => 40],
        ];

        $this->assertSame(1, FairLottery::pick($odds, fn (int $t): int => 0)['amount']);
        $this->assertSame(1, FairLottery::pick($odds, fn (int $t): int => 59)['amount']);
        $this->assertSame(3, FairLottery::pick($odds, fn (int $t): int => 60)['amount'], 'a zero share is never landed on');
        $this->assertSame(3, FairLottery::pick($odds, fn (int $t): int => 99)['amount']);
    }

    public function test_an_all_zero_table_pays_the_blank_and_an_out_of_range_roll_is_refused(): void
    {
        $this->assertTrue(FairLottery::isBlank(FairLottery::pick([['prize' => FairLottery::cash(5), 'weight' => 0]])));

        $this->expectException(InvalidArgumentException::class);
        FairLottery::pick([['prize' => FairLottery::cash(5), 'weight' => 10]], fn (int $t): int => 10);
    }

    public function test_a_total_that_is_not_100_is_read_in_proportion(): void
    {
        $odds = [['prize' => FairLottery::cash(1), 'weight' => 30], ['prize' => FairLottery::cash(2), 'weight' => 90]];

        $this->assertSame([25.0, 75.0], FairLottery::chances($odds));
        $this->assertSame('۲۵٪', FairLottery::percentLabel(25.0));
        $this->assertSame('۳۳.۳۳٪', FairLottery::percentLabel(100 / 3));
    }

    public function test_even_weights_reproduce_the_equal_odds_and_sum_to_100(): void
    {
        $weights = FairLottery::evenWeights([0, 10000, 20000]);

        $this->assertSame(['cash:0' => 34, 'cash:10000' => 33, 'cash:20000' => 33], $weights);
        $this->assertSame(100, array_sum(FairLottery::evenWeights(range(1, 7))));
        $this->assertSame([], FairLottery::evenWeights([]));
    }

    public function test_the_weighted_draw_is_statistically_proportional(): void
    {
        $odds = [['prize' => FairLottery::cash(1), 'weight' => 70], ['prize' => FairLottery::cash(2), 'weight' => 30]];
        $wins = 0;
        $draws = 40000;
        for ($i = 0; $i < $draws; $i++) {
            $wins += FairLottery::pick($odds)['amount'] === 1 ? 1 : 0;
        }

        $this->assertEqualsWithDelta(0.70, $wins / $draws, 0.02);
    }

    public function test_secure_draw_is_statistically_uniform_with_a_wide_non_flaky_bound(): void
    {
        $prizes = [0, 10000, 20000, 50000];
        $draws = 80000;
        $expected = $draws / count($prizes);
        $counts = array_fill_keys($prizes, 0);

        for ($i = 0; $i < $draws; $i++) {
            $counts[FairLottery::draw($prizes)['amount']]++;
        }

        foreach ($counts as $count) {
            $relativeDeviation = abs($count - $expected) / $expected;
            $this->assertLessThan(0.06, $relativeDeviation);
        }
    }
}
