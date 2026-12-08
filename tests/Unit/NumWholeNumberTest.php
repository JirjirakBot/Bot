<?php

namespace Tests\Unit;

use App\Support\Num;
use PHPUnit\Framework\TestCase;

/**
 * Whole-number reading for counts and hours, and the overflow that turned a wall of digits into 0.
 */
class NumWholeNumberTest extends TestCase
{
    public function test_a_whole_number_in_any_digits_is_read(): void
    {
        $this->assertSame(47, Num::wholeOrNull('۴۷'));
        $this->assertSame(3, Num::wholeOrNull('٣'));
        $this->assertSame(0, Num::wholeOrNull('0'));
        $this->assertSame(1000, Num::wholeOrNull('1,000'), 'grouped thousands are one number');
        $this->assertSame(1000, Num::wholeOrNull('۱٬۰۰۰'));
        $this->assertSame(12, Num::wholeOrNull('12 ساعت'));
    }

    public function test_a_fraction_or_a_minus_is_not_a_whole_number(): void
    {
        foreach (['1.5', '۱٫۵', '2,5', '-3', '−3', ' -12', '', 'دو', '🙂'] as $bad) {
            $this->assertNull(Num::wholeOrNull($bad), "«{$bad}»");
        }
    }

    /**
     * Num::whole — money and caps. A separator counts only where it groups thousands, one kind
     * throughout, and then a dot reads like a comma. «1,5» used to lose its comma and become 15: a 15٪
     * discount from someone who typed one and a half.
     */
    public function test_strict_whole_reads_grouped_thousands_with_either_mark(): void
    {
        foreach (['1250000', '1,250,000', '1.250.000', '۱٬۲۵۰٬۰۰۰', '۱.۲۵۰.۰۰۰', '1 250 000', "1'250'000"] as $typed) {
            $this->assertSame(1250000, Num::whole($typed), "«{$typed}»");
        }
        $this->assertSame(50, Num::whole('۵۰'));
        $this->assertSame(0, Num::whole('0'));
    }

    public function test_strict_whole_refuses_anything_that_is_not_one_plain_number(): void
    {
        foreach (['1,5', '2,5', '1.5', '12.5', '1,25', '1.250,000', '1,2500', '1e5', '12abc', '2-3', '-5', 'ده', '', str_repeat('9', 19)] as $bad) {
            $this->assertNull(Num::whole($bad), "«{$bad}»");
        }
    }

    public function test_an_overlong_number_saturates_instead_of_wrapping_to_zero(): void
    {
        $this->assertSame(PHP_INT_MAX, Num::intOrNull(str_repeat('9', 400)));
        $this->assertSame(PHP_INT_MAX, Num::intOrNull(str_repeat('۹', 30)));
        $this->assertSame(5, Num::intOrNull('0000000000000000000000005'), 'leading zeros are not length');
    }
}
