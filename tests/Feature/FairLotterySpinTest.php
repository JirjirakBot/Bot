<?php

namespace Tests\Feature;

use App\Bot\Screens\LotteryScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class FairLotterySpinTest extends TestCase
{
    use RefreshDatabase;

    public function test_spin_records_cooldown_and_wallet_credit_in_one_tenant_scoped_operation(): void
    {
        $tenant = Tenant::create([
            'slug' => 'lottery-one', 'name' => 'Lottery One', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 101]);

        $result = $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [0, 10000, 20000], 24, fn (int $count): int => 2);

        $this->assertTrue($result['allowed']);
        // A prize is a shape now — cash, or a one-use coupon — so its amount is read off it.
        $this->assertSame('cash', $result['prize']['kind']);
        $this->assertSame(20000, $result['prize']['amount']);
        $this->assertNull($result['code'], 'a cash win mints no code');
        $this->assertSame(20000, $user->fresh()->wallet_balance);
        $this->assertSame(20000, $user->fresh()->meta['last_spin_prize']['amount']);
        $this->assertNotEmpty($user->fresh()->meta['last_spin']);
        $this->assertDatabaseHas('wallet_transactions', [
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'amount' => 20000,
            'description' => 'Lottery win',
        ]);

        $second = $this->onScreenRaw(
            LotteryScreen::class,
            'spin',
            $user->fresh(),
            [0, 10000, 20000],
            24,
            fn (int $count): int => throw new RuntimeException('cooldown must stop before drawing'),
        );

        $this->assertFalse($second['allowed']);
        $this->assertNull($second['prize']);
        $this->assertNotNull($second['next_at']);
        $this->assertSame(20000, $user->fresh()->wallet_balance);
        $this->assertSame(1, WalletTransaction::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->count());
    }

    /**
     * A coupon prize mints a real code, inside the same transaction that consumed the spin.
     *
     * Cash was the wheel's only prize, and cash is the most expensive reward a shop has: spendable on
     * anything, worth its face value whether or not the winner ever buys again. A code costs nothing
     * unless it produces a sale — and it produces one because it expires. «چرا نمیتونم گردونه شانس رو
     * با کد تخفیف بذارم» was asking for exactly that.
     *
     * Minted inside the spin on purpose: a crash between «cooldown consumed» and «code created»
     * would leave the customer with a spent spin and no prize.
     */
    public function test_a_coupon_prize_mints_a_single_use_code_for_the_winner(): void
    {
        $tenant = Tenant::create([
            'slug' => 'lottery-coupon', 'name' => 'Coupon Shop', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 202]);

        $result = $this->onScreenRaw(
            LotteryScreen::class,
            'spin',
            $user,
            [['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 7]],
            24,
            fn (int $count): int => 0,
            $tenant,
        );

        $this->assertTrue($result['allowed']);
        $this->assertSame('discount', $result['prize']['kind']);

        $code = $result['code'];
        $this->assertNotNull($code, 'the prize IS the code');
        $this->assertSame($tenant->id, (int) $code->tenant_id);
        $this->assertSame('percent', $code->type);
        $this->assertSame(20, (int) $code->value);
        $this->assertSame(1, (int) $code->max_uses, 'a prize nobody else can spend');
        $this->assertSame(1, (int) $code->per_user_limit);
        $this->assertTrue($code->is_active);
        $this->assertTrue($code->expires_at->between(now()->addDays(6), now()->addDays(8)));

        // Nothing was credited: the whole point is that this prize is not cash.
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $user->id)->count());
    }

    /** A fixed-amount coupon is the same prize in the other currency of discounts. */
    public function test_a_fixed_amount_coupon_prize_is_minted_as_a_toman_code(): void
    {
        $tenant = Tenant::create([
            'slug' => 'lottery-fixed', 'name' => 'Fixed Shop', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 203]);

        $result = $this->onScreenRaw(
            LotteryScreen::class,
            'spin',
            $user,
            [['kind' => 'discount', 'type' => 'fixed', 'value' => 30000, 'days' => 3]],
            24,
            fn (int $count): int => 0,
            $tenant,
        );

        $this->assertSame('fixed', $result['code']->type);
        $this->assertSame(30000, (int) $result['code']->value);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_each_user_and_tenant_has_an_independent_spin_lock(): void
    {
        $firstTenant = Tenant::create([
            'slug' => 'lottery-a', 'name' => 'Lottery A', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $secondTenant = Tenant::create([
            'slug' => 'lottery-b', 'name' => 'Lottery B', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $first = BotUser::create(['tenant_id' => $firstTenant->id, 'telegram_id' => 202]);
        $second = BotUser::create(['tenant_id' => $secondTenant->id, 'telegram_id' => 202]);

        $firstResult = $this->onScreenRaw(LotteryScreen::class, 'spin', $first, [0], 24, fn (int $count): int => 0);
        $secondResult = $this->onScreenRaw(LotteryScreen::class, 'spin', $second, [5000], 24, fn (int $count): int => 0);

        $this->assertTrue($firstResult['allowed']);
        $this->assertTrue($secondResult['allowed']);
        $this->assertSame(0, $first->fresh()->wallet_balance);
        $this->assertSame(5000, $second->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('tenant_id', $firstTenant->id)->count());
        $this->assertSame(1, WalletTransaction::where('tenant_id', $secondTenant->id)->count());
    }

    public function test_a_concurrent_meta_merge_cannot_unlock_another_spin(): void
    {
        $tenant = Tenant::create([
            'slug' => 'lottery-meta', 'name' => 'Lottery Meta', 'type' => 'seller', 'currency' => 'IRT',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 404]);

        $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [5000], 24, fn (int $count): int => 0);

        // The classic lost update: a wizard wrote `meta` from a copy that never saw last_spin.
        $user->fresh()->update(['meta' => ['awaiting' => 'something']]);

        $second = $this->onScreenRaw(
            LotteryScreen::class,
            'spin',
            $user->fresh(),
            [5000],
            24,
            fn (int $count): int => throw new RuntimeException('cooldown must survive a meta clobber'),
        );

        $this->assertFalse($second['allowed']);
        $this->assertSame(5000, (int) $user->fresh()->wallet_balance);
        $this->assertNotNull($user->fresh()->last_lottery_spin_at);
    }

    public function test_a_disabled_wheel_does_not_pay_inside_the_spin_lock(): void
    {
        $tenant = Tenant::create([
            'slug' => 'lottery-off', 'name' => 'Off', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['lottery' => ['enabled' => false, 'prizes' => [10000]]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 505]);

        $result = $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [10000], 24, fn (int $count): int => 0);

        $this->assertFalse($result['allowed']);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }
}
