<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\BankCards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The card-to-card list, and why deleting a card looked broken.
 *
 * Cards used to live in `payment_config.card.number` as a single value; they now live in
 * `payment_config.card.cards` as a rotating list. The migration ran inline on the settings screen and
 * COPIED the legacy value without consuming it — so the two representations coexisted, and the screen
 * preferred whichever was non-empty.
 *
 * That made the delete button a no-op in the most confusing possible way: tapping 🗑 emptied `cards`,
 * the screen re-rendered, the migration saw an empty list with `card.number` still set, and restored
 * the very same card. The admin got «کارت حذف شد» and the card was still on screen. Reported as
 * "delete has issue and not delete", and a real shop was sitting in exactly that state.
 */
class CardListTest extends TestCase
{
    use RefreshDatabase;

    private function cardsOf(Tenant $tenant): array
    {
        return BankCards::of($tenant);
    }

    private function tenant(array $card): Tenant
    {
        return Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'payment_config' => ['card' => $card],
        ]);
    }

    public function test_a_legacy_single_card_becomes_a_one_item_list(): void
    {
        $tenant = $this->tenant(['number' => '6362141111222239', 'holder' => 'علی']);

        $cards = $this->cardsOf($tenant);

        $this->assertCount(1, $cards);
        $this->assertSame('6362141111222239', $cards[0]['number']);
        $this->assertSame('علی', $cards[0]['holder']);
    }

    /**
     * The heart of it: once migrated, the legacy key must be GONE. While it exists it is a second
     * source of truth that outlives every delete.
     */
    public function test_migrating_consumes_the_legacy_key(): void
    {
        $tenant = $this->tenant(['number' => '6362141111222239', 'holder' => 'علی']);

        $this->cardsOf($tenant);

        $card = $tenant->fresh()->payment_config['card'];
        $this->assertArrayNotHasKey('number', $card, 'the legacy key can resurrect a deleted card');
        $this->assertArrayNotHasKey('holder', $card);
        $this->assertCount(1, $card['cards']);
    }

    /** The reported bug, end to end: delete the only card and it must stay deleted. */
    public function test_deleting_the_only_card_actually_removes_it(): void
    {
        $tenant = $this->tenant(['number' => '6362141111222239', 'holder' => 'علی']);
        $this->cardsOf($tenant);   // as the settings screen would, on first view

        $cards = $this->cardsOf($tenant);
        unset($cards[0]);
        $pc = $tenant->payment_config;
        $pc['card']['cards'] = array_values($cards);
        $tenant->update(['payment_config' => $pc]);

        // Re-reading is what used to bring it back.
        $this->assertSame([], $this->cardsOf($tenant->fresh()), 'the deleted card came back');
    }

    /**
     * A real shop's actual state: BOTH representations populated at once, which is what a
     * half-finished migration leaves behind. Reading must not duplicate the card, and must still
     * clear the legacy key so a later delete sticks.
     */
    public function test_a_half_migrated_tenant_is_repaired_without_duplicating(): void
    {
        $tenant = $this->tenant([
            'number' => '6362141111222239',
            'holder' => 'علی',
            'cards' => [['number' => '6362141111222239', 'holder' => 'علی']],
        ]);

        $cards = $this->cardsOf($tenant);

        $this->assertCount(1, $cards, 'the same card must not appear twice');
        $this->assertArrayNotHasKey('number', $tenant->fresh()->payment_config['card']);
    }

    public function test_a_tenant_with_no_card_configured_reads_as_empty(): void
    {
        $this->assertSame([], $this->cardsOf($this->tenant([])));
    }

    /** Multiple cards keep their order and their indexes stay usable as callback data. */
    public function test_a_multi_card_list_is_returned_in_order_and_reindexed(): void
    {
        $tenant = $this->tenant(['cards' => [
            ['number' => '1111111111111111', 'holder' => 'A'],
            ['number' => '2222222222222222', 'holder' => 'B'],
            ['number' => '3333333333333333', 'holder' => 'C'],
        ]]);

        $cards = $this->cardsOf($tenant);

        $this->assertSame([0, 1, 2], array_keys($cards));
        $this->assertSame('2222222222222222', $cards[1]['number']);
    }

    /** Deleting from the middle must not renumber the survivors out from under the buttons. */
    public function test_deleting_a_middle_card_leaves_the_rest_intact(): void
    {
        $tenant = $this->tenant(['cards' => [
            ['number' => '1111111111111111', 'holder' => 'A'],
            ['number' => '2222222222222222', 'holder' => 'B'],
            ['number' => '3333333333333333', 'holder' => 'C'],
        ]]);

        $cards = $this->cardsOf($tenant);
        unset($cards[1]);
        $pc = $tenant->payment_config;
        $pc['card']['cards'] = array_values($cards);
        $tenant->update(['payment_config' => $pc]);

        $left = $this->cardsOf($tenant->fresh());
        $this->assertSame(['1111111111111111', '3333333333333333'], array_column($left, 'number'));
    }
}
