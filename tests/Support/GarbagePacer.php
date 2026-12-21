<?php

namespace Tests\Support;

/**
 * Collects the garbage of a bot walk in batches instead of letting PHP's cycle collector run on its
 * own threshold.
 *
 * Every update a test hands the bot builds a fresh `Nutgram::fake()` and registers the whole handler
 * set on it: thousands of Handler objects, each wrapped in middleware closures, all of them cycles.
 * They are garbage the moment the update is done, and PHP's collector runs every 10 000 possible
 * roots — two or three times per update here. Each run also walks the live graph reachable from those
 * roots, and under a test that is the whole booted application plus everything the walk has kept so
 * far, so a run costs ~10 ms and grows as the walk goes on.
 *
 * Measured on BackButtonMapTest's admin walk (4 000 taps): 9 975 collector runs, 106 s of a 155 s
 * test, and each run slower than the last as the walk kept more. Paced, the same walk takes 83 s.
 *
 * So, once a test has built a bot, automatic collection is off and the garbage is freed in one pass
 * each time memory has grown by BATCH_BYTES since the last pass. Memory stays bounded, and the live
 * graph is walked once per batch instead of three times per update. Nothing a test observes
 * changes: the same objects are freed, only later and together. `gc_collect_cycles()` still works
 * while automatic collection is off, so a test that calls it itself (MemoryFootprintTest) is
 * unaffected.
 *
 * TestCase calls tick() at the end of every `BotHandlers::register()` and reset() after every test,
 * which turns automatic collection back on for the next one.
 */
final class GarbagePacer
{
    /**
     * Memory growth between two collection passes.
     *
     * Measured on WizardGarbageInputTest: 8 MB ran in 47 s against 64–80 s with automatic
     * collection; 2 MB was slower (more passes) and 16–64 MB no faster, at a higher peak. On
     * BackButtonMapTest every size from 8 to 64 MB took the same time.
     */
    private const BATCH_BYTES = 8 * 1024 * 1024;

    /** Whether tick() has taken over collection for the current test. */
    private static bool $active = false;

    /** Whether automatic collection was on when tick() took over, so reset() puts it back. */
    private static bool $wasEnabled = false;

    private static int $collectAbove = 0;

    public static function tick(): void
    {
        if (! self::$active) {
            self::$active = true;
            self::$wasEnabled = gc_enabled();
            gc_disable();
            self::$collectAbove = memory_get_usage() + self::BATCH_BYTES;

            return;
        }

        if (memory_get_usage() >= self::$collectAbove) {
            gc_collect_cycles();
            self::$collectAbove = memory_get_usage() + self::BATCH_BYTES;
        }
    }

    public static function reset(): void
    {
        if (self::$active && self::$wasEnabled) {
            gc_enable();
        }
        self::$active = false;
    }
}
