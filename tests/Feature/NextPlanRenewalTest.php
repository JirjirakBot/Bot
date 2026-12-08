<?php

namespace Tests\Feature;

use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\NextPlanRenewal;
use App\Support\RenewMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\ReservingFakePanelAdapter;
use Tests\TestCase;

/**
 * «🗓 تمدید رزروی»: a renewal of a service that is still running, queued as PasarGuard's next_plan.
 *
 * Every test is about money: a paid renewal is either queued, or applied now — never lost, never both.
 */
class NextPlanRenewalTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new ReservingFakePanelAdapter($panel);
            }
        });
        ReservingFakePanelAdapter::$reserved = [];
        ReservingFakePanelAdapter::$cleared = [];
        ReservingFakePanelAdapter::$extended = [];
        ReservingFakePanelAdapter::$refuse = false;
        ReservingFakePanelAdapter::$failClear = false;
    }

    private function world(string $nextMode = NextPlanRenewal::RESERVE, array $meta = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "nextplan{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:NP{$n}", 'bot_username' => "npbot{$n}",
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => "http://pg{$n}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => array_merge(['next_plan_mode' => $nextMode], $meta),
        ]);
        $location = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 700 + $n, 'wallet_balance' => 0]);

        return compact('tenant', 'panel', 'plan', 'user');
    }

    private function service(array $w, array $attrs = []): Account
    {
        $sold = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 90000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $sold->id, 'external_id' => 'acc-'.uniqid(), 'data_limit_gb' => 50.0,
            'used_traffic_bytes' => 10 * 1073741824, 'status' => 'active', 'expires_at' => now()->addDays(6),
        ], $attrs));
    }

    private function renewalOf(array $w, Account $account, array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'plan_id' => $w['plan']->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 90000,
            'meta' => array_merge(['account_id' => $account->id], $meta),
        ]);
    }

    private function renew(Order $order): Account
    {
        return app(ProvisioningService::class)->renew($order)->fresh();
    }

    public function test_a_live_service_is_reserved_not_renewed(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $before = $account->expires_at->toDateTimeString();
        $order = $this->renewalOf($w, $account);

        $fresh = $this->renew($order);

        $this->assertSame([[$account->external_id, 50.0, 30 * 86400, false]], ReservingFakePanelAdapter::$reserved);
        $this->assertSame([], ReservingFakePanelAdapter::$extended, 'the running period is not touched');
        $this->assertSame($before, $fresh->expires_at->toDateTimeString());
        $this->assertSame(10 * 1073741824, (int) $fresh->used_traffic_bytes, 'usage is not zeroed');
        $this->assertSame($order->id, NextPlanRenewal::reserved($fresh)['order_id']);
        $this->assertIsArray($order->fresh()->meta['next_plan_reserved']);
        $this->assertStringContainsString('تمدید رزرو شده', NextPlanRenewal::serviceLine($fresh));
    }

    public function test_the_carry_setting_asks_for_add_remaining_traffic_only_on_capped_services(): void
    {
        $w = $this->world(NextPlanRenewal::CARRY);
        $capped = $this->service($w);
        $this->renew($this->renewalOf($w, $capped));
        $unlimited = $this->service($w, ['data_limit_gb' => null]);
        $this->renew($this->renewalOf($w, $unlimited));

        $this->assertTrue(ReservingFakePanelAdapter::$reserved[0][3]);
        $this->assertFalse(ReservingFakePanelAdapter::$reserved[1][3], 'PasarGuard would compute a negative remainder on an uncapped service');
    }

    public function test_the_default_and_every_non_live_state_renews_immediately(): void
    {
        $cases = [
            'setting off' => [NextPlanRenewal::OFF, []],
            'expired' => [NextPlanRenewal::RESERVE, ['expires_at' => now()->subDay(), 'status' => 'expired']],
            'limited' => [NextPlanRenewal::RESERVE, ['status' => 'limited']],
            'out of volume' => [NextPlanRenewal::RESERVE, ['used_traffic_bytes' => 50 * 1073741824]],
            'paused' => [NextPlanRenewal::RESERVE, ['meta' => ['paused_at' => now()->toIso8601String()]]],
        ];
        foreach ($cases as $label => [$mode, $attrs]) {
            ReservingFakePanelAdapter::$reserved = [];
            ReservingFakePanelAdapter::$extended = [];
            $w = $this->world($mode);
            $account = $this->service($w, $attrs);
            $this->renew($this->renewalOf($w, $account));

            $this->assertSame([], ReservingFakePanelAdapter::$reserved, $label);
            $this->assertSame([$account->external_id], ReservingFakePanelAdapter::$extended, "{$label}: applied now");
        }
    }

    public function test_other_renew_modes_and_admin_renewals_are_applied_now(): void
    {
        $w = $this->world(NextPlanRenewal::RESERVE, ['renew_mode' => RenewMode::ADD]);
        $this->renew($this->renewalOf($w, $this->service($w)));
        $this->assertSame([], ReservingFakePanelAdapter::$reserved, 'a date-only/add renewal cannot be a next plan');

        $w = $this->world();
        $this->renew($this->renewalOf($w, $this->service($w), ['admin_renew' => 999]));
        $this->assertSame([], ReservingFakePanelAdapter::$reserved);
    }

    public function test_a_refusing_panel_falls_back_to_a_normal_renewal_and_the_customer_is_told(): void
    {
        ReservingFakePanelAdapter::$refuse = true;
        $w = $this->world();
        $account = $this->service($w);
        $order = $this->renewalOf($w, $account);

        $fresh = $this->renew($order);

        $this->assertSame([$account->external_id], ReservingFakePanelAdapter::$extended, 'the paid renewal is applied now');
        $this->assertSame([$account->external_id], ReservingFakePanelAdapter::$cleared, 'a next plan the panel may have kept is removed first');
        $this->assertNull(NextPlanRenewal::reserved($fresh));
        $this->assertSame('refused', $order->fresh()->meta['next_plan_fallback']);
        $this->assertGreaterThan(now()->addDays(29), $fresh->expires_at);
    }

    public function test_a_second_renewal_never_replaces_a_reserved_one(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $first = $this->renewalOf($w, $account);
        $this->renew($first);

        $second = $this->renewalOf($w, $account->fresh());
        $fresh = $this->renew($second);

        $this->assertCount(1, ReservingFakePanelAdapter::$reserved, 'one reservation on the panel');
        $this->assertSame($first->id, NextPlanRenewal::reserved($fresh)['order_id'], 'the first is still the reserved one');
        $this->assertSame('already_reserved', $second->fresh()->meta['next_plan_fallback']);
        $this->assertSame([$account->external_id], ReservingFakePanelAdapter::$extended, 'the second, already paid, is applied now');
    }

    public function test_a_retried_job_does_not_reserve_or_charge_twice(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $order = $this->renewalOf($w, $account);
        $this->renew($order);
        $this->renew($order->fresh());

        $this->assertCount(1, ReservingFakePanelAdapter::$reserved);
        $this->assertSame([], ReservingFakePanelAdapter::$extended);
    }

    public function test_refunding_the_order_cancels_the_reservation_on_the_panel(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $order = $this->renewalOf($w, $account);
        $this->renew($order);

        $this->assertNull(NextPlanRenewal::onRefund($order->fresh()));

        $this->assertSame([$account->external_id], ReservingFakePanelAdapter::$cleared);
        $this->assertNull(NextPlanRenewal::reserved($account->fresh()));
    }

    public function test_a_refund_of_another_order_leaves_the_reservation_alone(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $this->renew($this->renewalOf($w, $account));
        $other = $this->renewalOf($w, $account, ['next_plan_reserved' => ['order_id' => 0]]);

        NextPlanRenewal::onRefund($other);

        $this->assertSame([], ReservingFakePanelAdapter::$cleared);
        $this->assertNotNull(NextPlanRenewal::reserved($account->fresh()));
    }

    public function test_a_refund_whose_panel_call_fails_still_clears_locally_and_tells_the_operator(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $order = $this->renewalOf($w, $account);
        $this->renew($order);
        ReservingFakePanelAdapter::$failClear = true;

        $note = NextPlanRenewal::onRefund($order->fresh());

        $this->assertStringContainsString($account->external_id, (string) $note);
        $this->assertNull(NextPlanRenewal::reserved($account->fresh()));
    }

    public function test_the_refund_service_tells_the_operator_when_the_panel_kept_the_reservation(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $order = $this->renewalOf($w, $account);
        $this->renew($order);
        ReservingFakePanelAdapter::$failClear = true;

        $outcome = app(RefundService::class)->refund($order->fresh(), false);

        $this->assertNotNull($outcome);
        $this->assertStringContainsString($account->external_id, (string) ($outcome['next_plan_note'] ?? ''));
    }

    public function test_the_sync_clears_a_consumed_reservation_and_rearms_alerts(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $this->renew($this->renewalOf($w, $account));
        $account = $account->fresh();
        $account->stampMeta(['traffic_alerts' => ['80' => true]]);

        // The panel switched over: next_plan is gone, the usage fell back and the date jumped.
        $r = new AccountResult($account->external_id, null, [], 0, 50.0, now()->addDays(30), 'active', raw: ['next_plan' => null]);
        NextPlanRenewal::reconcile($account->fresh(), $r, true, 40 * 1073741824);

        $fresh = $account->fresh();
        $this->assertNull(NextPlanRenewal::reserved($fresh));
        $this->assertSame([], $fresh->meta['traffic_alerts']);
    }

    public function test_the_sync_does_not_touch_it_while_the_panel_still_holds_it_or_says_nothing(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $this->renew($this->renewalOf($w, $account));
        $account = $account->fresh();

        NextPlanRenewal::reconcile($account, new AccountResult($account->external_id, null, [], 0, 50.0, now()->addDays(5), 'active', raw: ['next_plan' => ['data_limit' => 1]]), false, 0);
        NextPlanRenewal::reconcile($account, new AccountResult($account->external_id, null, [], 0, 50.0, now()->addDays(5), 'active', raw: []), false, 0);

        $this->assertNotNull(NextPlanRenewal::reserved($account->fresh()));
    }

    public function test_a_reservation_that_vanished_without_the_period_turning_over_is_cleared(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $this->renew($this->renewalOf($w, $account));
        $account = $account->fresh();

        // removed in the panel's own UI: next_plan null, nothing else moved
        NextPlanRenewal::reconcile($account, new AccountResult($account->external_id, null, [], 10 * 1073741824, 50.0, now()->addDays(5), 'active', raw: ['next_plan' => null]), false, 10 * 1073741824);

        $this->assertNull(NextPlanRenewal::reserved($account->fresh()));
    }

    public function test_reconcile_works_from_the_current_row_not_the_copy_a_slow_sync_page_loaded(): void
    {
        $w = $this->world();
        $account = $this->service($w);
        $this->renew($this->renewalOf($w, $account));
        $stale = Account::find($account->id);

        // while the page was being read from the panel: another job stamped something, and a seller cancelled the reservation
        $account->fresh()->stampMeta(['other_job_stamp' => 'x']);
        NextPlanRenewal::cancel($account->fresh());

        NextPlanRenewal::reconcile($stale, new AccountResult($account->external_id, null, [], 0, 50.0, now()->addDays(5), 'active', raw: ['next_plan' => null]), false, 0);

        $this->assertSame('x', $account->fresh()->meta['other_job_stamp'] ?? null, 'the other job\'s stamp survives');
    }

    public function test_auto_renew_skips_a_service_with_a_reserved_renewal_and_still_charges_one_without(): void
    {
        $w = $this->world();
        app(WalletService::class)->credit($w['user'], 500000, 'topup', 'seed');
        $reserved = $this->service($w, ['expires_at' => now()->addHours(5), 'meta' => ['auto_renew' => true]]);
        $reserved->stampMeta(['next_plan' => ['order_id' => 1, 'plan_name' => 'x', 'gb' => 50, 'seconds' => 86400]]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'a reserved renewal starts by itself — charging again pays twice');

        // negative control: the same service without a reservation renews
        $reserved->stampMeta(['next_plan' => null]);
        $meta = $reserved->fresh()->meta;
        unset($meta['next_plan']);
        $reserved->forceFill(['meta' => $meta])->save();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->assertSame(1, Order::where('type', 'renew')->count());
    }

    public function test_the_pasarguard_adapter_writes_the_documented_shape_and_verifies_it(): void
    {
        $w = $this->world();
        $stored = null;
        Http::fake(function ($request) use (&$stored) {
            if ($request->method() === 'PUT') {
                $stored = $request->data()['next_plan'] ?? null;

                return Http::response(['username' => 'u']);
            }

            return Http::response(['username' => 'u', 'status' => 'active', 'next_plan' => $stored]);
        });
        $adapter = new PasarGuardAdapter($w['panel']);

        $adapter->reserveNextPlan('u', 50.0, 2592000, true);

        $this->assertSame(['user_template_id' => null, 'data_limit' => 50 * 1073741824, 'expire' => 2592000, 'add_remaining_traffic' => true], $stored);
    }

    public function test_the_adapter_refuses_to_call_it_a_reservation_when_the_panel_holds_nothing(): void
    {
        $w = $this->world();
        // an older panel: accepts the PUT, ignores the unknown field, returns no next_plan
        Http::fake(fn () => Http::response(['username' => 'u', 'status' => 'active']));

        $this->expectException(\RuntimeException::class);
        (new PasarGuardAdapter($w['panel']))->reserveNextPlan('u', 50.0, 2592000, false);
    }

    public function test_only_pasarguard_panels_can_hold_the_setting(): void
    {
        $w = $this->world();
        $other = Panel::create(['tenant_id' => $w['tenant']->id, 'type' => '3x-ui', 'name' => 'X', 'base_url' => 'http://x.test', 'token' => 't', 'status' => 'active', 'audience' => 'all', 'meta' => ['next_plan_mode' => 'reserve']]);

        $this->assertSame(NextPlanRenewal::OFF, NextPlanRenewal::of($other));
        $this->assertFalse(NextPlanRenewal::save($other, NextPlanRenewal::RESERVE));
        $this->assertFalse(NextPlanRenewal::save($w['panel'], 'bogus'));
        $this->assertTrue(NextPlanRenewal::save($w['panel'], NextPlanRenewal::CARRY));
    }
}
