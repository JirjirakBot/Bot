<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/** Phase 0 (user-groups, cron switches) + Phase 1 (lifecycle crons). */
class CronAndGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'acme-'.uniqid(), 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'bot_token' => null,
        ], $attrs));
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    /** Create an account with its backing order (accounts.order_id is NOT NULL). */
    private function account(Tenant $tenant, Panel $panel, BotUser $user, array $attrs): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000,
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'used_traffic_bytes' => 0,
        ], $attrs));
    }

    public function test_deleting_a_group_nulls_member_group_id(): void
    {
        $tenant = $this->tenant();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 10, 'is_default' => true]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1, 'group_id' => $group->id]);

        $this->assertSame($group->id, $user->fresh()->group_id);
        $this->assertSame(1, $group->users()->count());

        $group->delete();
        $this->assertNull($user->fresh()->group_id); // FK nullOnDelete
    }

    public function test_cron_switch_defaults_on_and_can_be_disabled(): void
    {
        $tenant = $this->tenant();
        $this->assertTrue($tenant->switch('cron_monitor', true)); // default on

        $tenant->update(['switches' => ['cron_monitor' => false]]);
        $this->assertFalse($tenant->fresh()->switch('cron_monitor', true));
    }

    public function test_monitor_panels_marks_unreachable_offline_and_reachable_online(): void
    {
        $tenant = $this->tenant();
        // Fake adapter reports reachable:true → an 'unreachable' panel should flip to 'active'.
        $panel = $this->panel($tenant, ['status' => 'unreachable']);

        $this->artisan('bot:monitor-panels')->assertSuccessful();

        $panel->refresh();
        $this->assertSame('active', $panel->status);
        $this->assertNotNull($panel->last_health_at);
        $this->assertTrue((bool) ($panel->health['reachable'] ?? false));
    }

    public function test_monitor_panels_skips_manually_disabled_panels(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, ['status' => 'disabled']);

        $this->artisan('bot:monitor-panels')->assertSuccessful();

        $this->assertSame('disabled', $panel->fresh()->status); // never overwritten
    }

    /**
     * Node discovery had no schedule at all: it ran when a panel was added and when an admin tapped
     * «همگام‌سازی», and nowhere else. So an inbound deleted on the panel stayed «🟢 قابل فروش» in
     * the bot indefinitely and every order for it failed at creation — the shop's location list was
     * a photograph of the panel taken on the day it was connected.
     */
    public function test_the_nightly_pass_brings_a_panels_inbound_list_up_to_date(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $gone = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'Deleted upstream',
            'external_ref' => '404', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);

        // The fake panel reports inbound '1' and nothing else, so '404' has gone.
        $this->artisan('bot:sync-panel-nodes')->assertSuccessful();

        $this->assertSame('missing', $gone->fresh()->sync_status);
        $this->assertFalse($gone->fresh()->sale_enabled, 'a vanished inbound stops selling');
        $this->assertTrue(
            Location::where('panel_id', $panel->id)->where('external_ref', '1')->exists(),
            'and a new one is discovered',
        );
    }

    public function test_the_nightly_pass_leaves_a_disabled_panel_alone(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant, ['status' => 'disabled']);

        $this->artisan('bot:sync-panel-nodes')->assertSuccessful();

        $this->assertSame(0, Location::where('panel_id', $panel->id)->count());
    }

    public function test_cleanup_trials_deletes_burnt_trial_from_bot(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 2]);

        $trial = $this->account($tenant, $panel, $user, [
            'external_id' => 'trial1', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'data_limit_gb' => 1, 'meta' => ['trial' => true],
        ]);
        $paid = $this->account($tenant, $panel, $user, [
            'external_id' => 'paid1', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'data_limit_gb' => 50, 'meta' => ['trial' => false],
        ]);

        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $this->assertNull(Account::find($trial->id));   // burnt trial removed
        $this->assertNotNull(Account::find($paid->id));  // paid service untouched
    }

    public function test_cleanup_trials_is_not_starved_by_older_expired_paid_services(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4]);

        // More burnt PAID services than the run limit, all with lower ids than the trial.
        for ($i = 0; $i < 5; $i++) {
            $this->account($tenant, $panel, $user, [
                'external_id' => "paid{$i}", 'status' => 'expired', 'expires_at' => now()->subDay(),
                'data_limit_gb' => 50, 'meta' => ['trial' => false],
            ]);
        }
        $trial = $this->account($tenant, $panel, $user, [
            'external_id' => 'trial-late', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'data_limit_gb' => 1, 'meta' => ['trial' => true],
        ]);

        // The limit caps how many TRIALS a run deletes. Applying it to the raw query and
        // filtering afterwards meant these five paid rows ate the whole budget and the trial
        // was never reached — on a real tenant, permanently.
        $this->artisan('bot:cleanup-trials --limit=2')->assertSuccessful();

        $this->assertNull(Account::find($trial->id));
        $this->assertSame(5, Account::where('tenant_id', $tenant->id)->count()); // paid ones untouched
    }

    public function test_cleanup_trials_respects_disabled_switch(): void
    {
        $tenant = $this->tenant(['switches' => ['cron_cleanup' => false]]);
        $panel = $this->panel($tenant);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 3]);
        $trial = $this->account($tenant, $panel, $user, [
            'external_id' => 'trial2', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'data_limit_gb' => 1, 'meta' => ['trial' => true],
        ]);

        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $this->assertNotNull(Account::find($trial->id)); // switch off → kept
    }

    public function test_purge_removes_old_expired_accounts_and_stale_orders(): void
    {
        $tenant = $this->tenant();
        $panel = $this->panel($tenant);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4]);

        $oldExpired = $this->account($tenant, $panel, $user, [
            'external_id' => 'old1', 'status' => 'expired', 'expires_at' => now()->subDays(30),
            'data_limit_gb' => 10,
        ]);
        $recentExpired = $this->account($tenant, $panel, $user, [
            'external_id' => 'recent1', 'status' => 'expired', 'expires_at' => now()->subDay(),
            'data_limit_gb' => 10,
        ]);
        $staleOrder = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000, 'created_at' => now()->subDays(10),
        ]);
        $freshOrder = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 1000,
        ]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull(Account::find($oldExpired->id));      // > 14d expired → gone
        $this->assertNotNull(Account::find($recentExpired->id)); // recent → kept
        $this->assertNull(Order::find($staleOrder->id));         // > 3d unpaid → gone
        $this->assertNotNull(Order::find($freshOrder->id));      // fresh → kept
    }

    /**
     * An order with an uploaded card receipt is money already sent, waiting on a human — it is
     * exactly what the admin «درخواست‌های خرید» queue lists, and it stays `pending` until someone
     * taps approve. Purging it after a slow weekend destroyed the payment and left that queue's
     * button reporting "not found", with nothing left to approve or refund.
     */
    public function test_purge_keeps_a_stale_order_whose_receipt_is_still_awaiting_review(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5]);

        $awaitingReview = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'created_at' => now()->subDays(10),
        ]);
        $receipt = Payment::create([
            'order_id' => $awaitingReview->id, 'tenant_id' => $tenant->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
            'receipt_path' => 'receipts/1/proof.jpg',
        ]);

        // A same-age order whose customer never sent anything is still cruft and must go.
        $neverPaid = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'created_at' => now()->subDays(10),
        ]);
        Payment::create([
            'order_id' => $neverPaid->id, 'tenant_id' => $tenant->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Order::find($awaitingReview->id), 'a receipt awaiting review is not "never paid"');
        $this->assertNotNull(Payment::find($receipt->id), 'the admin must still have a payment to approve');
        $this->assertNull(Order::find($neverPaid->id), 'a receiptless stale order is still purged');
    }
}
