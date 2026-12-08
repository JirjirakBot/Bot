<?php

namespace Tests\Unit;

use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\ResellerBotState;
use Tests\TestCase;

/**
 * Why a reseller bot is off, decided in one order: deleted, then the admin's switch, then the
 * reseller's own pause, then the reseller as a whole. The order is what makes an admin disable
 * outrank anything the reseller can do.
 */
class ResellerBotStateTest extends TestCase
{
    private function bot(array $attrs = []): Tenant
    {
        return (new Tenant)->forceFill(array_merge(['type' => 'reseller', 'status' => 'active'], $attrs));
    }

    public function test_the_state_follows_the_decision_order(): void
    {
        $active = (new Reseller)->forceFill(['status' => 'active']);
        $suspended = (new Reseller)->forceFill(['status' => 'suspended']);

        $this->assertSame('active', $this->bot()->resellerBotState($active));
        $this->assertSame('suspended', $this->bot()->resellerBotState($suspended));
        $this->assertSame('paused', $this->bot(['reseller_paused_at' => now()])->resellerBotState($active));
        $this->assertSame('disabled', $this->bot(['reseller_paused_at' => now(), 'admin_disabled_at' => now()])->resellerBotState($active), 'the admin outranks the reseller');
        $this->assertSame('disabled', $this->bot(['admin_disabled_at' => now()])->resellerBotState($suspended));
        $this->assertSame('removed', $this->bot(['admin_disabled_at' => now(), 'removed_at' => now()])->resellerBotState($active));
    }

    public function test_every_state_has_its_own_icon_and_words(): void
    {
        $states = ['active', 'paused', 'disabled', 'suspended', 'removed'];
        $icons = array_map(fn ($s) => ResellerBotState::icon($s), $states);
        $labels = array_map(fn ($s) => ResellerBotState::label($s), $states);

        $this->assertSame($icons, array_unique($icons));
        $this->assertSame($labels, array_unique($labels));
        $this->assertSame('⛔', ResellerBotState::icon('disabled'));
        $this->assertStringContainsString('مدیر', ResellerBotState::label('disabled'));
    }
}
