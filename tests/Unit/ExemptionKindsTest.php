<?php

namespace Tests\Unit;

use App\Support\Exemptions;
use PHPUnit\Framework\TestCase;

/**
 * The stored exemption list, read back from anything that could be in the database.
 */
class ExemptionKindsTest extends TestCase
{
    public function test_garbage_reads_as_no_exemptions(): void
    {
        foreach ([null, 'purchase', 5, true, []] as $raw) {
            $this->assertSame([], Exemptions::normalise($raw));
        }
    }

    public function test_unknown_and_repeated_kinds_are_dropped_and_the_panel_order_is_kept(): void
    {
        $this->assertSame(
            [Exemptions::PURCHASE, Exemptions::RENEW, Exemptions::TRIAL],
            Exemptions::normalise(['trial', 'free_everything', 'renew', 'purchase', 'renew']),
        );
    }

    public function test_there_are_exactly_the_five_kinds_the_panel_shows(): void
    {
        $this->assertSame(['purchase', 'digital', 'renew', 'upgrade', 'trial'], array_keys(Exemptions::KINDS));
        foreach (array_keys(Exemptions::KINDS) as $kind) {
            $this->assertNotSame($kind, Exemptions::kindLabel($kind), 'every kind has a Persian name');
        }
    }
}
