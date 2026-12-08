<?php

namespace Tests\Feature;

use App\Support\RateCadence;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The dollar is read about once a minute, never on a fixed beat (RateCadence).
 */
class RateCadenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_first_ask_is_yes_and_the_next_waits_out_its_gap(): void
    {
        $this->freezeTime();

        $this->assertTrue(RateCadence::claim(RateCadence::USD));
        $this->assertFalse(RateCadence::claim(RateCadence::USD), 'a second caller in the same second gets no');

        $this->travel(49)->seconds();
        $this->assertFalse(RateCadence::claim(RateCadence::USD), 'never sooner than the shortest gap');

        $this->travel(31)->seconds();   // 80 s: past the longest gap
        $this->assertTrue(RateCadence::claim(RateCadence::USD));
    }

    public function test_the_gap_is_drawn_inside_its_bounds_and_is_not_always_the_same(): void
    {
        $this->freezeTime();
        [$min, $max] = RateCadence::GAPS[RateCadence::USD];
        $gaps = [];

        for ($i = 0; $i < 40; $i++) {
            RateCadence::reset(RateCadence::USD);
            RateCadence::claim(RateCadence::USD);
            $gaps[] = RateCadence::nextAt(RateCadence::USD) - now()->getTimestamp();
        }

        $this->assertGreaterThanOrEqual($min, min($gaps));
        $this->assertLessThanOrEqual($max, max($gaps));
        $this->assertGreaterThan(1, count(array_unique($gaps)), 'no fixed beat');
    }

    public function test_each_source_keeps_its_own_turn(): void
    {
        $this->freezeTime();

        $this->assertTrue(RateCadence::claim(RateCadence::USD));
        $this->assertTrue(RateCadence::claim(RateCadence::TON), 'the dollar booking says nothing about TON');
        $this->assertTrue(RateCadence::claim(RateCadence::BONBAST));

        $this->travel(90)->seconds();
        $this->assertTrue(RateCadence::claim(RateCadence::USD));
        $this->assertFalse(RateCadence::claim(RateCadence::TON), 'TON keeps its five minutes');
        $this->assertFalse(RateCadence::claim(RateCadence::BONBAST), 'and so does the scrape');
    }

    public function test_the_scheduler_asks_every_five_seconds_and_lets_the_cadence_decide(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'bot:fetch-rate'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--paced', (string) $event->command);
        $this->assertTrue($event->isRepeatable());

        $this->freezeTime();
        RateCadence::reset(RateCadence::USD);
        $this->assertTrue($event->filtersPass($this->app), 'due: runs');
        $this->assertFalse($event->filtersPass($this->app), 'inside its gap: skipped');
    }

    public function test_paced_runs_read_ton_only_on_its_own_turn_and_a_hand_run_reads_it_always(): void
    {
        $this->freezeTime();
        RateCadence::claim(RateCadence::TON);   // TON was read a moment ago
        Http::fake(['*' => Http::response('', 500)]);

        $this->artisan('bot:fetch-rate --paced')->doesntExpectOutputToContain('TON')->assertSuccessful();
        $this->artisan('bot:fetch-rate')->expectsOutputToContain('TON')->assertSuccessful();
    }
}
