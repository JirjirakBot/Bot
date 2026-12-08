<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\ServiceUsername;
use App\Support\UsernameStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «🎲 تصادفی» and «🔢 ترتیبی» (WS3) give a service its name once, on the order that bought it. A
 * location change («تغییر لوکیشن») rebuilds the service under a migration name — and for these two
 * styles that name dropped the tail or the number: «vpn_0042» came back as «vpn_o412», a service
 * neither the customer nor the seller could find by the name they knew.
 */
class RelocationKeepsServiceNameTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Account, Order} the service (bought on an order carrying `$meta`) and the move order */
    private function world(string $style, array $meta, array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'reloc'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RELOC', 'bot_username' => 'relocbot',
            'branding' => array_merge(['name' => 'Shop', 'username_prefix' => 'vpn', 'username_style' => $style], $branding),
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6788755, 'first_name' => 'Milad']);
        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active',
            'amount' => 100000, 'currency' => 'IRT', 'meta' => $meta,
        ]);
        $account = new Account;
        $account->forceFill([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $bought->id,
            'external_id' => 'vpn_0042', 'status' => 'active',
        ])->save();
        $move = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'migrate', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return [$account->fresh(), $move];
    }

    public function test_a_sequential_service_keeps_its_number_when_it_moves(): void
    {
        [$account, $move] = $this->world(UsernameStyle::SEQUENTIAL, ['username_seq' => 42]);

        $this->assertSame("vpn_0042_o{$move->id}", ServiceUsername::forMigration($account, $move));
    }

    public function test_a_random_service_keeps_its_tail_when_it_moves(): void
    {
        [$account, $move] = $this->world(UsernameStyle::RANDOM, ['username_random' => 'k3x9q2m7']);
        $this->assertSame("vpn_k3x9q2m7_o{$move->id}", ServiceUsername::forMigration($account, $move));

        [$bare, $move2] = $this->world(UsernameStyle::RANDOM, ['username_random' => 'k3x9q2m7'], ['username_random' => ['prefix' => false]]);
        $this->assertSame("k3x9q2m7_o{$move2->id}", ServiceUsername::forMigration($bare, $move2));
    }

    public function test_a_service_bought_before_the_style_still_gets_a_name(): void
    {
        [$account, $move] = $this->world(UsernameStyle::SEQUENTIAL, []);

        $this->assertSame("vpn_o{$move->id}", ServiceUsername::forMigration($account, $move));
    }
}
