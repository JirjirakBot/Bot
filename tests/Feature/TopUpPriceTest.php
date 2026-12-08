<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\TopUpPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What an extra gigabyte and an extra day cost, per panel.
 *
 * Both prices lived in `branding`, one pair for the whole shop, while the plans themselves have
 * been per-panel from the beginning. A seller running a cheap German box beside an expensive
 * Iranian one had to choose a single figure that was wrong for one of them: too low and the pricey
 * panel's top-ups sell at a loss, too high and the cheap panel's are priced out of the market.
 */
class TopUpPriceTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @return array{Tenant, Account} */
    private function world(array $branding = [], array $panelPrices = []): array
    {
        $n = ++$this->n;

        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "b{$n}",
            'branding' => array_merge(['admin_ids' => [900]], $branding),
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 700 + $n, 'first_name' => 'C']);
        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ], $panelPrices));
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "u{$n}", 'status' => 'active',
        ]);

        return [$tenant, $account->fresh()];
    }

    public function test_a_panel_with_its_own_price_uses_it(): void
    {
        [$tenant, $account] = $this->world(
            branding: ['price_per_gb' => 5000, 'price_per_day' => 1000],
            panelPrices: ['price_per_gb' => 12000, 'price_per_day' => 3000],
        );

        $this->assertSame(12000, TopUpPrice::perGb($tenant, $account));
        $this->assertSame(3000, TopUpPrice::perDay($tenant, $account));
    }

    public function test_a_panel_that_set_nothing_follows_the_shop(): void
    {
        [$tenant, $account] = $this->world(branding: ['price_per_gb' => 7000, 'price_per_day' => 2000]);

        $this->assertSame(7000, TopUpPrice::perGb($tenant, $account));
        $this->assertSame(2000, TopUpPrice::perDay($tenant, $account));
    }

    public function test_a_panel_priced_at_zero_stays_at_zero(): void
    {
        // The reason the column is nullable rather than defaulting to 0. A truthiness check here
        // would send a seller who gives extra volume away on one node straight back to the shop's
        // price — the exact opposite of what they set.
        [$tenant, $account] = $this->world(
            branding: ['price_per_gb' => 5000],
            panelPrices: ['price_per_gb' => 0],
        );

        $this->assertSame(0, TopUpPrice::perGb($tenant, $account));
    }

    public function test_a_shop_that_set_nothing_falls_back_to_the_documented_default(): void
    {
        [$tenant, $account] = $this->world();

        $this->assertSame(TopUpPrice::DEFAULT_PER_GB, TopUpPrice::perGb($tenant, $account));
        $this->assertSame(TopUpPrice::DEFAULT_PER_DAY, TopUpPrice::perDay($tenant, $account));
    }

    public function test_a_shop_price_of_zero_is_honoured_too(): void
    {
        [$tenant, $account] = $this->world(branding: ['price_per_gb' => 0]);

        $this->assertSame(0, TopUpPrice::perGb($tenant, $account));
    }

    public function test_two_panels_in_one_shop_can_be_priced_apart(): void
    {
        // The whole point, stated once.
        [$tenant, $cheap] = $this->world(panelPrices: ['price_per_gb' => 3000]);
        $expensive = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'IR',
            'base_url' => 'http://ir.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all', 'price_per_gb' => 25000,
        ]);
        $onExpensive = $cheap->replicate()->fill(['panel_id' => $expensive->id, 'external_id' => 'other']);
        $onExpensive->save();

        $this->assertSame(3000, TopUpPrice::perGb($tenant, $cheap));
        $this->assertSame(25000, TopUpPrice::perGb($tenant, $onExpensive->fresh()));
    }

    public function test_a_service_with_no_panel_still_gets_a_price(): void
    {
        // A pool-sold config has no panel at all; the shop's figure has to answer for it.
        [$tenant, $account] = $this->world(branding: ['price_per_gb' => 9000]);
        $account->update(['panel_id' => null]);

        $this->assertSame(9000, TopUpPrice::perGb($tenant, $account->fresh()));
        $this->assertSame(9000, TopUpPrice::perGb($tenant, null));
    }
}
