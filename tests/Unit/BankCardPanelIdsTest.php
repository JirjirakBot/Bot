<?php

namespace Tests\Unit;

use App\Support\BankCards;
use PHPUnit\Framework\TestCase;

class BankCardPanelIdsTest extends TestCase
{
    public function test_panel_ids_are_normalized_with_a_legacy_fallback(): void
    {
        $this->assertSame([], BankCards::panelIds([]));
        $this->assertSame([3], BankCards::panelIds(['panel_id' => '3']));
        $this->assertSame([7, 2], BankCards::panelIds([
            'panel_id' => 3,
            'panel_ids' => ['7', 0, -1, 7, 2, true, 'invalid', []],
        ]));
        $this->assertSame([], BankCards::panelIds(['panel_id' => 3, 'panel_ids' => []]));
    }
}
