<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a shop is called, once a seller has changed which bot runs it.
 *
 * `tenants.name` is written once, at signup, to the bot's USERNAME, and nothing has updated it
 * since. `bot_username` does get corrected — the panel's health check does that — so the two drift
 * apart the moment a seller moves to a new bot, and the stale one is the one every customer reads.
 *
 * A live shop is the case this was written from: running @ExampleVpnBot, still named
 * «OldName_bot» in its mini-app title, its storefront heading and its <title> tag — the
 * username of a bot it no longer uses. Telegram had been answering «🛍 EXAMPLE SHOP» to getMe() the
 * whole time; nobody was storing it.
 */
class BrandNameTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function tenant(array $attrs = []): Tenant
    {
        $n = ++$this->n;

        return Tenant::create(array_merge([
            'slug' => "shop{$n}", 'name' => 'OldName_bot', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => 'ExampleVpnBot',
            'branding' => ['admin_ids' => [900]],
        ], $attrs));
    }

    public function test_the_sellers_own_name_beats_everything(): void
    {
        $t = $this->tenant(['branding' => ['name' => 'فروشگاه من', 'bot_name' => '🛍 EXAMPLE SHOP']]);

        $this->assertSame('فروشگاه من', $t->brandName());
    }

    public function test_the_bots_display_name_beats_a_stale_row(): void
    {
        // The whole fix, in one assertion: the shop is called what Telegram says the bot is called,
        // not the username of a bot it stopped using.
        $t = $this->tenant(['branding' => ['bot_name' => '🛍 EXAMPLE SHOP']]);

        $this->assertSame('🛍 EXAMPLE SHOP', $t->brandName());
    }

    public function test_without_either_it_still_falls_back_rather_than_going_blank(): void
    {
        $this->assertSame('OldName_bot', $this->tenant()->brandName());
    }

    public function test_a_blank_name_is_not_a_name(): void
    {
        // An empty string in branding is what a seller who cleared the field leaves behind, and
        // `??` would happily return it — a shop with no name at all at the top of the mini app.
        $t = $this->tenant(['branding' => ['name' => '   ', 'bot_name' => '🛍 EXAMPLE SHOP']]);

        $this->assertSame('🛍 EXAMPLE SHOP', $t->brandName());
    }

    public function test_a_tenant_with_nothing_at_all_answers_with_the_bot(): void
    {
        $t = $this->tenant(['name' => '', 'branding' => []]);

        $this->assertSame('ExampleVpnBot', $t->brandName());
    }
}
