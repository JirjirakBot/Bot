<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\GarbagePacer;

/**
 * The pacer turns automatic garbage collection off for the rest of a test and must put it back
 * exactly as it found it: a test that leaves it off slows every later test in the same worker
 * down only in memory, which nobody would notice until a worker ran out of it.
 */
class GarbagePacerTest extends TestCase
{
    protected function tearDown(): void
    {
        GarbagePacer::reset();
        gc_enable();
        parent::tearDown();
    }

    public function test_the_first_tick_pauses_collection_and_reset_turns_it_back_on(): void
    {
        gc_enable();

        GarbagePacer::tick();
        $this->assertFalse(gc_enabled());

        GarbagePacer::tick();
        $this->assertFalse(gc_enabled());

        GarbagePacer::reset();
        $this->assertTrue(gc_enabled());
    }

    public function test_reset_leaves_collection_off_when_it_was_off_before_the_first_tick(): void
    {
        gc_disable();

        GarbagePacer::tick();
        GarbagePacer::reset();

        $this->assertFalse(gc_enabled());
    }

    public function test_reset_without_a_tick_changes_nothing(): void
    {
        gc_enable();
        GarbagePacer::reset();
        $this->assertTrue(gc_enabled());

        gc_disable();
        GarbagePacer::reset();
        $this->assertFalse(gc_enabled());
    }

    public function test_a_paused_walk_still_frees_its_cycles_once_memory_grows_past_a_batch(): void
    {
        gc_enable();
        gc_collect_cycles();
        GarbagePacer::tick();
        $before = gc_status()['runs'];

        // Cycles only the collector can free, well past one batch in total.
        for ($i = 0; $i < 400; $i++) {
            $a = new \stdClass;
            $a->self = $a;
            $a->payload = str_repeat('x', 64 * 1024);
            unset($a);
            GarbagePacer::tick();
        }

        $this->assertGreaterThan($before, gc_status()['runs']);
        $this->assertFalse(gc_enabled());
    }
}
