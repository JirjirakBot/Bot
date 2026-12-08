<?php

namespace Tests\Feature;

use App\Jobs\BroadcastMessageJob;
use Tests\TestCase;

class BroadcastWaitingRestoreTest extends TestCase
{
    public function test_a_waiting_root_round_trips(): void
    {
        $job = new BroadcastMessageJob(7, [1, 2], 'hello', 99, null, 2, null, null, true);

        $back = BroadcastMessageJob::restoreWaiting(serialize($job));

        $this->assertInstanceOf(BroadcastMessageJob::class, $back);
        $this->assertSame(7, $back->tenantId);
        $this->assertSame([1, 2], $back->telegramIds);
        $this->assertSame('hello', $back->message);
        $this->assertTrue($back->pin);
    }

    public function test_a_foreign_class_in_the_cache_is_not_instantiated(): void
    {
        $evil = serialize(new \ArrayObject(['x' => 1]));

        $this->assertNull(BroadcastMessageJob::restoreWaiting($evil));
        $this->assertNull(BroadcastMessageJob::restoreWaiting('garbage'));
    }
}
