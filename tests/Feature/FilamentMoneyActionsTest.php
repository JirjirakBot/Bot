<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin-console money actions: credit adjustments must hit the ledger, and cost widgets
 * must subtract supplier credit notes the same way the books do.
 */
class FilamentMoneyActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjusting_reseller_credit_writes_the_ledger(): void
    {
        $parent = Tenant::create([
            'slug' => 'par-fil', 'name' => 'P', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 100000,
        ]);

        $reseller->adjustCredit(50000, 'تنظیم اعتبار توسط اپراتور پنل');

        $this->assertSame(150000, (int) $reseller->fresh()->credit);
        $this->assertSame(1, ResellerTransaction::where('reseller_id', $reseller->id)->count());
        $this->assertSame(50000, (int) ResellerTransaction::first()->amount);

        $reseller->adjustCredit(0, 'noop');
        $this->assertSame(1, ResellerTransaction::count(), 'zero is not a movement');
    }
}
