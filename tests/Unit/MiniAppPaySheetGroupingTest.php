<?php

namespace Tests\Unit;

use App\Support\PaymentKeyboard;
use PHPUnit\Framework\TestCase;

/** The mini-app payment sheet groups rails exactly as the bot's invoice does (PaymentKeyboard::GROUPS). */
class MiniAppPaySheetGroupingTest extends TestCase
{
    private function js(string $tree): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2)."/{$tree}/js/miniapp-v2/flow-wallet.js");
    }

    public function test_both_copies_carry_the_same_grouping(): void
    {
        $this->assertSame($this->js('resources'), $this->js('public'));
    }

    public function test_the_js_groups_list_the_same_rails_as_the_bot(): void
    {
        $js = $this->js('resources');
        foreach (PaymentKeyboard::GROUPS as $key => $def) {
            $this->assertMatchesRegularExpression("/{$key}: \\{[^}]*rails: \\[([^\\]]*)\\]/", $js);
            preg_match("/{$key}: \\{[^}]*rails: \\[([^\\]]*)\\]/", $js, $m);
            $rails = array_map(fn ($r) => trim($r, " '"), explode(',', $m[1]));
            $this->assertSame($def['rails'], $rails, "{$key} rails");
        }
        $this->assertStringContainsString("label: 'ارز دیجیتال'", $js);
        $this->assertStringContainsString("label: 'درگاه آنلاین'", $js);
    }

    public function test_a_group_collapses_only_when_more_than_one_rail_is_ready(): void
    {
        $js = $this->js('resources');
        $this->assertStringContainsString('counts[g] > 1', $js);
        $this->assertStringContainsString("JK.on('topup-group'", $js);
    }
}
