<?php

namespace Tests\Unit;

use App\Models\Plan;
use App\Support\Num;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading the volume a seller types — the one place «۰٫۵» must mean half, not five.
 */
class PlanVolumeInputTest extends TestCase
{
    /** @return list<array{0:string, 1:?float}> */
    public static function decimals(): array
    {
        return [
            ['0.5', 0.5],
            ['۰٫۵', 0.5],
            ['۰.۲۵', 0.25],
            ['0,5', 0.5],
            ['12', 12.0],
            ['۱۲', 12.0],
            [' 3 ', 3.0],
            ['.5', 0.5],
            ['', null],
            ['نیم', null],
            ['1.2.3', null],
            ['-1', null],
            ['10 گیگ', null],
        ];
    }

    #[DataProvider('decimals')]
    public function test_decimal_or_null(string $input, ?float $expected): void
    {
        $this->assertSame($expected, Num::decimalOrNull($input));
    }

    public function test_parse_volume_keeps_fractions_rounds_to_a_megabyte_and_refuses_a_cap_below_ten(): void
    {
        $this->assertSame(0.5, Plan::parseVolume('۰٫۵'));
        $this->assertSame(0.01, Plan::parseVolume('0.01'));
        $this->assertSame(1.235, Plan::parseVolume('1.2345'));
        $this->assertSame(0.0, Plan::parseVolume('0'), 'zero is «unlimited», a legal answer');
        $this->assertNull(Plan::parseVolume('0.001'), 'a megabyte cap is not a product');
        $this->assertNull(Plan::parseVolume('پنجاه'));
    }
}
