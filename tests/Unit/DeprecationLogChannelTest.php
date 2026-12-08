<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * Production logged «Log [deprecations] is not defined» at EMERGENCY level on every PHP deprecation:
 * the channel only existed once HandleExceptions added it at runtime, into a config Octane's request
 * sandbox never read. It must be in config/logging.php itself.
 */
class DeprecationLogChannelTest extends TestCase
{
    public function test_the_deprecations_channel_is_defined_without_a_deprecation_having_happened(): void
    {
        $this->assertIsArray(config('logging.channels.deprecations'));
        $this->assertInstanceOf(LoggerInterface::class, Log::channel('deprecations'));
    }
}
