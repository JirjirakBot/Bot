<?php

namespace Tests\Feature;

use App\Bot\Screens\TrialScreenCustomer;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/** «🎁 تست رایگان» as a switch the reseller owns, on their own menu. */
class ResellerTrialSwitchTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResellerWorld();
    }

        public function test_switching_it_off_refuses_the_test_at_the_entry_and_the_parent_is_untouched(): void
    {
        $this->tap($this->sub, 'admin:toggle:trial', self::RESELLER);
        $sub = $this->sub->fresh();

        $this->assertSame('تست رایگان غیرفعال است.', TrialScreenCustomer::closedReason($sub));
        $out = $this->tap($sub, 'menu:trial', self::CUSTOMER);
        $this->assertStringContainsString('تست رایگان غیرفعال است', $out);

        $this->assertNull(TrialScreenCustomer::closedReason($this->shop->fresh()), 'the parent shop still gives tests');
        $this->assertArrayNotHasKey('trial', (array) $this->shop->fresh()->switches);
    }

    public function test_a_customer_cannot_flip_the_switch(): void
    {
        $this->tap($this->sub, 'admin:toggle:trial', self::CUSTOMER);

        $this->assertTrue($this->sub->fresh()->switch('trial', true));
    }

    public function test_the_trial_api_refuses_while_it_is_off(): void
    {
        $this->sub->update(['switches' => array_merge($this->sub->switches, ['trial' => false])]);

        $this->assertNotNull(TrialScreenCustomer::closedReason(Tenant::find($this->sub->id)));
    }
}
