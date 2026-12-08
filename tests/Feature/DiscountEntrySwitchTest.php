<?php

namespace Tests\Feature;

use App\Bot\Kernel\FeatureSwitchboard;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\Switches;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «ورود کد تخفیف»: a shop-wide switch, ON unless the shop turns it off. */
class DiscountEntrySwitchTest extends TestCase
{
    use RefreshDatabase;

    private function world(array $switches = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'codesw', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CODESW', 'bot_username' => 'codeswbot', 'branding' => ['name' => 'Shop'],
            'switches' => $switches,
        ]);
        $user = TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8801, 'first_name' => 'A']));
        $order = TenantContext::for($tenant, fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ]));

        return [$tenant, $user, $order];
    }

    public function test_codes_are_allowed_by_default(): void
    {
        [$tenant, $user, $order] = $this->world();

        $this->assertTrue(Switches::defaultFor(DiscountCode::ENTRY_SWITCH));
        $this->assertNull(DiscountCode::closedFor($tenant, $order, $user));
    }

    public function test_turning_the_switch_off_closes_codes_for_every_order(): void
    {
        [$tenant, $user, $order] = $this->world([DiscountCode::ENTRY_SWITCH => false]);

        $this->assertNotNull(DiscountCode::closedFor($tenant, $order, $user));
    }

    public function test_the_switch_closes_typed_entry_only_not_a_code_already_on_the_order(): void
    {
        [$tenant, $user, $order] = $this->world([DiscountCode::ENTRY_SWITCH => false]);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'WIN-ABC123', 'type' => 'percent', 'value' => 10, 'is_active' => true,
        ]);

        $this->assertNotNull(DiscountCode::closedFor($tenant, $order, $user));
        $this->assertNull($code->scopeRefusal($order->fresh(), $user), 'the charge-time re-ask ignores the entry switch');
    }

    public function test_the_switch_is_on_the_feature_board_and_toggleable(): void
    {
        $this->assertContains(DiscountCode::ENTRY_SWITCH, Switches::toggleable());
        $this->assertContains(DiscountCode::ENTRY_SWITCH, array_column(FeatureSwitchboard::entries(), 'id'));
    }

    public function test_a_sub_bot_has_no_code_switch_on_the_board(): void
    {
        [$shop] = $this->world();
        $sub = Tenant::create([
            'slug' => 'codesw-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $shop->id, 'bot_token' => '1:CODESWSUB', 'bot_username' => 'codeswsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [8801]],
        ]);
        $entry = FeatureSwitchboard::find(DiscountCode::ENTRY_SWITCH);

        $this->assertTrue(FeatureSwitchboard::offeredIn($shop, $entry));
        $this->assertFalse(FeatureSwitchboard::offeredIn($sub, $entry));
    }
}
