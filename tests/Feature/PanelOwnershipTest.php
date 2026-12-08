<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «من نمیخوام از پنل حذف بشه» — a seller, about a subscription the bot removed from their own panel.
 *
 * The bot's housekeeping deletes a long-expired account from the panel as well as from its own
 * tables, and it was asking «is this row expired?» rather than «did I put this there?». Two kinds of
 * account fail that question: one a customer adopted with «➕ افزودن سرویس قبلی», and — at a thousand
 * times the scale — every service carried across by the migrator, because a migrated shop's entire
 * estate lives on the seller's panel and was never created here.
 *
 * The rule: the bot removes from a panel only what it built there. Its own bookkeeping row it may
 * always drop; that part IS its.
 */
class PanelOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$deleted = [];
    }

    /** @return array{0:Tenant,1:Panel,2:BotUser} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'own'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:OWN', 'bot_username' => 'ownbot',
            'branding' => ['name' => 'S', 'admin_ids' => [1]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 991, 'first_name' => 'A']);

        return [$tenant, $panel, $user];
    }

    private function account(array $world, array $meta, int $expiredDaysAgo = 40): Account
    {
        [$tenant, $panel, $user] = $world;
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'acc-'.uniqid(), 'status' => 'expired',
            'data_limit_gb' => 10, 'expires_at' => now()->subDays($expiredDaysAgo), 'meta' => $meta,
        ]);
    }

    // ── what the rule says ──────────────────────────────────────────────

    public function test_an_account_the_bot_provisioned_is_its_own(): void
    {
        $this->assertTrue($this->account($this->shop(), [])->builtByBot());
        $this->assertTrue($this->account($this->shop(), ['trial' => true])->builtByBot());
    }

    public function test_an_adopted_or_migrated_account_is_the_sellers(): void
    {
        $this->assertFalse($this->account($this->shop(), ['imported' => true])->builtByBot());

        foreach (['wizwiz', 'foxima', 'mirza'] as $source) {
            $this->assertFalse(
                $this->account($this->shop(), [$source => ['service' => 'x']])->builtByBot(),
                "a service carried over from {$source} lives on the seller's panel",
            );
        }
    }

    /** An unknown row is treated as the bot's — the rule narrows what may be deleted, never widens it. */
    public function test_a_row_with_no_marker_keeps_the_old_behaviour(): void
    {
        $this->assertTrue($this->account($this->shop(), ['something' => 'else'])->builtByBot());
    }

    // ── the sweep that started it ───────────────────────────────────────

    public function test_the_purge_leaves_an_adopted_account_on_the_panel(): void
    {
        $world = $this->shop();
        $adopted = $this->account($world, ['imported' => true]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($adopted->id), 'the bookkeeping row is the bot\'s to drop');
        $this->assertNotContains(
            $adopted->external_id,
            FakePanelAdapter::$deleted,
            'the account on the seller\'s own panel must be left alone',
        );
    }

    public function test_the_purge_still_removes_what_the_bot_built(): void
    {
        $world = $this->shop();
        $mine = $this->account($world, []);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($mine->id));
        $this->assertContains($mine->external_id, FakePanelAdapter::$deleted);
    }

    /** The helper refuses rather than the caller remembering to ask. */
    public function test_delete_on_panel_reports_whether_it_touched_the_panel(): void
    {
        $world = $this->shop();

        $this->assertTrue($this->account($world, [])->deleteOnPanel());
        $this->assertFalse($this->account($world, ['imported' => true])->deleteOnPanel());
        $this->assertFalse($this->account($world, ['mirza' => ['service' => 'x']])->deleteOnPanel());
    }
}
