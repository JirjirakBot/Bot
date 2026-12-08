<?php

namespace Tests\Unit;

use App\Support\Ui;
use PHPUnit\Framework\TestCase;

/** The usage bar on the service card, in characters every Telegram client draws. */
class UiBarTest extends TestCase
{
    public function test_a_fraction_is_drawn_as_a_bar_with_its_percent(): void
    {
        $this->assertSame('▰▰▰▱▱▱▱▱▱▱ ۳۰٪', Ui::bar(0.3));
        $this->assertSame('▱▱▱▱▱▱▱▱▱▱ ۰٪', Ui::bar(0));
        $this->assertSame('▰▰▰▰▰▰▰▰▰▰ ۱۰۰٪', Ui::bar(1.7), 'over the cap is a full bar, not a longer one');
        $this->assertSame('▰▰▰▰▰▰▰▰▰▱ ۹۹٪', Ui::bar(0.998), 'nearly full is not «full»: the service still has room');
        $this->assertSame('▱▱▱▱▱ ۰٪', Ui::bar(-0.5, 5));
    }
}
