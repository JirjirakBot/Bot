<?php

namespace Tests\Unit;

use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\ResellerProgram;
use PHPUnit\Framework\TestCase;

/**
 * The reseller programme's stored settings, read back safely from whatever was stored.
 */
class ResellerProgramTest extends TestCase
{
    private function tenant(mixed $program): Tenant
    {
        $tenant = new Tenant;
        $tenant->branding = ['reseller_program' => $program];

        return $tenant;
    }

    public function test_an_untouched_shop_gets_what_approval_always_wrote(): void
    {
        $program = ResellerProgram::forTenant($this->tenant(null));

        $this->assertSame('normal', $program['tier']);
        $this->assertSame(15, $program['discount_percent']);
        $this->assertSame(0, $program['credit_ceiling']);
        $this->assertSame(Reseller::DEFAULT_MAX_BOTS, $program['max_bots']);
        $this->assertSame([], $program['hidden_panels']);
        $this->assertNull($program['intro']);
    }

    public function test_stored_values_are_clamped_and_cleaned(): void
    {
        $program = ResellerProgram::forTenant($this->tenant([
            'tier' => 'gold', 'discount_percent' => 400, 'credit_ceiling' => -5,
            'max_bots' => 99, 'hidden_panels' => [3, '4', 'x', 3], 'intro' => '   ', 'requirements' => str_repeat('ا', 3000),
        ]));

        $this->assertSame('normal', $program['tier']);
        $this->assertSame(ResellerProgram::MAX_DISCOUNT, $program['discount_percent']);
        $this->assertSame(0, $program['credit_ceiling']);
        $this->assertSame(Reseller::MAX_BOTS_CAP, $program['max_bots']);
        $this->assertSame([3, 4], $program['hidden_panels']);
        $this->assertNull($program['intro'], 'a blank intro falls back to the default');
        $this->assertSame(ResellerProgram::TEXT_MAX, mb_strlen((string) $program['requirements']));
    }

    public function test_the_intro_carries_the_requirements_under_it(): void
    {
        $this->assertSame(ResellerProgram::DEFAULT_INTRO, ResellerProgram::introText($this->tenant([])));
        $this->assertStringEndsWith(
            "📋 شرایط نمایندگی:\nده فروش در ماه",
            ResellerProgram::introText($this->tenant(['intro' => 'بیا', 'requirements' => 'ده فروش در ماه'])),
        );
    }
}
