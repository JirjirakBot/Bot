<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\LocationSelector;
use App\Support\MigrationTargets;
use App\Support\ServiceTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two actions a per-user-licensed server cannot honour, and the switches that withdraw them.
 *
 * Both come from the same seller and the same kind of box — one bought from an upstream who locked
 * it, whose licence counts USERS rather than traffic:
 *
 *   «قفل کرده طرف که ازش خریدم. نه یوزر پاک میتونم کنم نه تمدید. باید جدید بخرن، حجم نمیشه اضافه
 *    کرد» — a renewal takes the money and then fails on the panel.
 *
 *   «نمیخوام تو بخش تغییر لوکیشن نمایش داده بشه، چون روش یوزر ساخته بشه ۱۵۰ گیگ سوخت میشه» — a
 *    move CREATES a user on the destination, spending a licence slot to relocate somebody who was
 *    already paid for.
 *
 * Neither was expressible before: `shop_hidden` stops new sales and leaves both on, and the add-on
 * flags say in as many words that renewal stays available.
 */
class PanelActionSwitchesTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'S', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT', 'branding' => ['admin_ids' => [1]],
        ]);
    }

    private function panel(Tenant $t, string $name, array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $t->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function node(Panel $p): Location
    {
        static $ref = 0;

        return Location::create([
            'tenant_id' => $p->tenant_id, 'panel_id' => $p->id, 'name' => 'n'.(++$ref),
            'external_ref' => (string) $ref, 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    // ── موجود بودن در «تغییر لوکیشن» ─────────────────────────────────────

    public function test_a_panel_closed_to_arrivals_is_not_offered_as_a_move_destination(): void
    {
        $t = $this->tenant();
        $open = $this->panel($t, 'Open');
        $closed = $this->panel($t, 'Closed', ['no_move_in' => true]);
        $this->node($open);
        $this->node($closed);

        $names = ServiceTargets::query($t, null, ServiceTargets::MOVE)->get()
            ->map(fn (Location $l) => $l->panel->name)->all();

        $this->assertContains('Open', $names);
        $this->assertNotContains('Closed', $names, 'a move would create a user and spend a licence slot');
    }

    public function test_closing_arrivals_does_not_stop_the_panel_selling(): void
    {
        // The distinction the existing flags could not express: the shop still sells this server to
        // new customers; it just will not accept somebody else's service moving in.
        $t = $this->tenant();
        $closed = $this->panel($t, 'Closed', ['no_move_in' => true]);
        $this->node($closed);

        $this->assertCount(1, ServiceTargets::query($t, null, ServiceTargets::SALE)->get(),
            'no_move_in must not behave like shop_hidden');
    }

    public function test_the_in_memory_check_agrees_with_the_query(): void
    {
        // allows() re-checks a candidate inside the failover loop; if the two disagreed, a move
        // refused by the list would still be built by the loop.
        $t = $this->tenant();
        $closed = $this->panel($t, 'Closed', ['no_move_in' => true]);
        $node = $this->node($closed)->load('panel');

        $this->assertFalse(ServiceTargets::allows($node, ['all'], [], ServiceTargets::MOVE));
        $this->assertTrue(ServiceTargets::allows($node, ['all'], [], ServiceTargets::SALE));
    }

    public function test_migration_targets_drops_a_panel_that_refuses_arrivals(): void
    {
        $t = $this->tenant();
        $from = $this->panel($t, 'From');
        $to = $this->panel($t, 'To', ['no_move_in' => true]);
        $a = $this->node($from);
        $b = $this->node($to);

        $category = Category::create(['tenant_id' => $t->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $category->id, 'name' => 'p',
            'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$a->id => ['price_delta' => 0], $b->id => ['price_delta' => 0]]);

        $user = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 777]);
        $order = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $a->id],
        ]);
        $account = Account::create([
            'tenant_id' => $t->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $from->id, 'location_id' => $a->id, 'external_id' => 'x',
            'status' => 'active', 'data_limit_gb' => 10,
        ]);

        $targets = MigrationTargets::forAccount($account, $t, $user);

        $this->assertFalse(
            $targets->contains(fn (array $x) => (int) $x['location']->id === $b->id),
            'the closed panel must not appear in تغییر لوکیشن',
        );
    }

    // ── تمدید ────────────────────────────────────────────────────────────

    public function test_a_panel_can_refuse_renewal_without_being_hidden_or_losing_its_add_ons(): void
    {
        $t = $this->tenant();
        $p = $this->panel($t, 'Locked', ['no_renew' => true]);

        $this->assertFalse($p->allowsRenew());
        // The three neighbouring flags are untouched — that separation is the whole reason this
        // is its own switch.
        $this->assertTrue($p->sellsInShop());
        $this->assertTrue($p->sellsExtraGb());
        $this->assertTrue($p->sellsExtraDays());
        $this->assertTrue($p->allowsMoveIn());
    }

    public function test_both_actions_default_to_allowed(): void
    {
        // Every panel that exists today has neither key, and must keep behaving exactly as before.
        $p = $this->panel($this->tenant(), 'Plain');

        $this->assertTrue($p->allowsRenew());
        $this->assertTrue($p->allowsMoveIn());
    }

    public function test_a_switched_off_panel_takes_no_renewal_whatever_its_renewal_switch_says(): void
    {
        // «اشتراک نامحدود» was switched off to close the product; its «🔄 امکان تمدید» was still on,
        // and a customer renewed on it an hour later.
        $t = $this->tenant();
        $off = $this->panel($t, 'Off');
        $off->update(['status' => 'disabled']);

        $this->assertTrue($off->allowsRenew(), 'the seller\'s own switch is left as it was');
        $this->assertFalse($off->renewable());
    }

    public function test_an_unreachable_panel_still_renews(): void
    {
        // A health check failing is a passing fault, not the seller closing the server.
        $flaky = $this->panel($this->tenant(), 'Flaky');
        $flaky->update(['status' => 'unreachable']);

        $this->assertTrue($flaky->renewable());
    }

    // ── «انتقال به این سرور: خاموش» must not touch a PURCHASE ────────────

    public function test_a_purchase_still_builds_on_the_node_its_own_order_names(): void
    {
        // The way this shipped broken. «مشکل از همین دکمهٔ جدید است»: the seller switched arrivals
        // off on the per-user-licensed panel, and the next sale on it — order #31983, 130,000
        // تومان, paid — died with «no location to provision on», because LocationSelector asked the
        // node the ORDER named whether services may MOVE onto it. It is not a move; it is the sale
        // the customer just paid for. See ServiceTargets::CHOSEN.
        $t = $this->tenant();
        $closed = $this->panel($t, 'Closed', ['no_move_in' => true]);
        $node = $this->node($closed);
        [$plan, $user] = $this->planAndBuyer($t, [$node]);

        $candidates = app(LocationSelector::class)->candidates($plan, $node, $t, $user);

        $this->assertTrue(
            $candidates->contains(fn (Location $l) => (int) $l->id === (int) $node->id),
            'closing arrivals must not stop the shop building what it just sold',
        );
    }

    public function test_the_named_node_is_still_refused_when_its_panel_is_dead(): void
    {
        // Only the two PERMISSIONS are lifted for the order's own node. Everything else — a dead
        // panel here — still refuses, which is what keeps CHOSEN from being a way past the checks.
        $t = $this->tenant();
        $closed = $this->panel($t, 'Closed', ['no_move_in' => true, 'shop_hidden' => true]);
        $closed->update(['status' => 'disabled']);
        $node = $this->node($closed);
        [$plan, $user] = $this->planAndBuyer($t, [$node]);

        $this->assertTrue(app(LocationSelector::class)->candidates($plan, $node, $t, $user)->isEmpty());
    }

    public function test_the_three_intents_ask_three_different_questions(): void
    {
        $t = $this->tenant();
        $panel = $this->panel($t, 'Closed', ['no_move_in' => true, 'shop_hidden' => true]);
        $node = $this->node($panel)->load('panel');

        $this->assertFalse(ServiceTargets::allows($node, ['all'], [], ServiceTargets::SALE), 'out of the shop');
        $this->assertFalse(ServiceTargets::allows($node, ['all'], [], ServiceTargets::MOVE), 'closed to arrivals');
        $this->assertTrue(ServiceTargets::allows($node, ['all'], [], ServiceTargets::CHOSEN), 'already sold');
    }

    /**
     * A plan on these nodes and somebody to buy it.
     *
     * @param  list<Location>  $nodes
     * @return array{0: Plan, 1: BotUser}
     */
    private function planAndBuyer(Tenant $t, array $nodes): array
    {
        $category = Category::create(['tenant_id' => $t->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $t->id, 'category_id' => $category->id, 'name' => 'p',
            'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 130000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($nodes)->mapWithKeys(
            fn (Location $l) => [$l->id => ['price_delta' => 0]]
        )->all());

        return [$plan, BotUser::create(['tenant_id' => $t->id, 'telegram_id' => random_int(1000, 999999)])];
    }
}
