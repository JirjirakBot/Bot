<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\AutoRenewCommand;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use App\Support\MoneyInFlight;
use App\Support\TelegramSender;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\TimeoutAfterAddAdapter;
use Tests\Support\WalksBot;
use Tests\Support\XuiLikeAdapter;
use Tests\TestCase;

/**
 * A job that changes an EXISTING service, run a second time.
 *
 * Every retry path — the queue's own, «🔄 تلاش مجدد», a second renewal of the same service — used to
 * recompute from the account row, which by then already says what the first run wrote (or what the
 * sync copied from the panel). A move deleted the live service, a renewal extended twice and was
 * refundable on top, extra volume landed two or three times, and two renewals charged twice.
 */
class ProvisioningIdempotencyTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const CUSTOMER = 6101;

    private Tenant $tenant;

    private Panel $panel;

    private Location $there;

    private Plan $plan;

    private BotUser $user;

    private Account $account;

    private ?Nutgram $bot = null;

    protected function setUp(): void
    {
        parent::setUp();

        XuiLikeAdapter::$enabled = [];
        XuiLikeAdapter::$calls = [];
        XuiLikeAdapter::$failEnable = false;
        TimeoutAfterAddAdapter::$limits = [];
        TimeoutAfterAddAdapter::$timeout = false;
        TimeoutAfterAddAdapter::$down = false;
        TimeoutAfterAddAdapter::$failCap = false;
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new TimeoutAfterAddAdapter($panel);
            }
        });
        BotFactory::fakeUsing(fn () => $this->bot ??= Nutgram::fake());
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'idem', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:IDEM', 'bot_username' => 'idembot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $here = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $other = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->there = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $other->id, 'name' => 'NL',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$here->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER]);
        app(WalletService::class)->credit($this->user, 500000, 'topup', 'seed');
        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'meta' => ['location_id' => $here->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => $this->panel->id,
            'location_id' => $here->id, 'order_id' => $sold->id, 'external_id' => 'acc-1',
            'data_limit_gb' => 50.0, 'status' => 'active', 'expires_at' => now()->addDays(10),
        ]);
        TimeoutAfterAddAdapter::$limits['acc-1'] = 50.0;
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function order(string $type, array $meta, int $amount = 100000): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => $type, 'status' => 'paid', 'amount' => $amount, 'currency' => 'IRT',
            'meta' => ['account_id' => $this->account->id] + $meta,
        ]);
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $this->tenant->id, 'rail' => 'wallet',
            'amount' => $amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return $order;
    }

    private function runJob(Order $order, bool $expectFailure = false): void
    {
        try {
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        } catch (RuntimeException $e) {
            if (! $expectFailure) {
                throw $e;
            }

            return;
        }
        $this->assertFalse($expectFailure, 'the attempt should have failed');
    }

    // ── B1: a move run again ─────────────────────────────────────────────

    public function test_rerunning_a_move_that_landed_keeps_the_moved_service(): void
    {
        $move = $this->order('migrate', ['location_id' => $this->there->id], 0);
        $this->runJob($move);
        $moved = $this->account->fresh()->external_id;
        $this->assertSame(['acc-1'], FakePanelAdapter::$deleted, 'the first run removes the old account');

        // A later write failed after the row was rewritten, and «🔄 تلاش مجدد» runs it again.
        Order::whereKey($move->id)->update(['status' => 'failed']);
        $this->runJob($move);

        $this->assertNotContains($moved, FakePanelAdapter::$deleted, 'the re-run deleted the live service');
        $this->assertCount(1, FakePanelAdapter::$createdSpecs, 'the re-run moved the moved service again');
        $this->assertSame($moved, $this->account->fresh()->external_id);
        $this->assertSame('active', $move->fresh()->status);
    }

    public function test_a_move_rerun_before_its_report_was_stamped_still_spares_the_new_account(): void
    {
        $move = $this->order('migrate', ['location_id' => $this->there->id], 0);
        $this->runJob($move);
        $moved = $this->account->fresh()->external_id;

        // The row was rewritten, and the write of `moved` onto the order is what failed.
        $meta = $move->fresh()->meta;
        unset($meta['moved']);
        Order::whereKey($move->id)->update(['status' => 'failed', 'meta' => json_encode($meta)]);
        $this->runJob($move);

        $this->assertNotContains($moved, FakePanelAdapter::$deleted, 'the re-run deleted the account it had just adopted');
    }

    public function test_the_customer_cannot_retry_an_order_a_worker_may_still_be_building(): void
    {
        Queue::fake();
        $move = $this->order('migrate', ['location_id' => $this->there->id], 0);
        Order::whereKey($move->id)->update(['status' => 'provisioning']);

        $this->tap($this->tenant, "provretry:{$move->id}", self::CUSTOMER);

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── B2: a renewal / add-time the panel already took ──────────────────

    /** ADD mode, and x-ui left the client switched off, so the job fails right after the extend. */
    private function renewalThatFailsAfterTheExtend(): Order
    {
        $this->panel->update(['meta' => ['renew_mode' => 'add']]);
        XuiLikeAdapter::$enabled['acc-1'] = false;
        XuiLikeAdapter::$failEnable = true;
        $renewal = $this->order('renew', []);
        $this->runJob($renewal, expectFailure: true);
        $this->assertSame('failed', $renewal->fresh()->status);

        return $renewal;
    }

    public function test_a_failed_renewal_the_panel_already_extended_is_not_refunded_by_the_failure_button(): void
    {
        $renewal = $this->renewalThatFailsAfterTheExtend();
        $balance = (int) $this->user->fresh()->wallet_balance;

        $this->assertSame(ProvisionAccountJob::ADD_ON_APPLIED, ProvisionAccountJob::refundOrder($renewal->fresh()));
        $this->assertSame($balance, (int) $this->user->fresh()->wallet_balance, 'money back for a period the service has');
    }

    /** …but once that service went with its panel, no retry can finish it, and the money goes back. */
    public function test_a_failed_renewal_whose_service_is_gone_is_refunded_by_the_failure_button(): void
    {
        $renewal = $this->renewalThatFailsAfterTheExtend();
        $balance = (int) $this->user->fresh()->wallet_balance;
        MoneyInFlight::recordDeletion($this->account, 'admin:panel', 999, 'its panel was deleted');
        $this->account->delete();

        $this->assertNotSame(ProvisionAccountJob::ADD_ON_APPLIED, ProvisionAccountJob::refundOrder($renewal->fresh()));
        $this->assertSame($balance + (int) $renewal->amount, (int) $this->user->fresh()->wallet_balance);
    }

    /** A service the customer deleted themselves had the period to use — no full refund for it. */
    public function test_a_failed_renewal_whose_service_the_customer_deleted_is_not_refunded_by_the_failure_button(): void
    {
        $renewal = $this->renewalThatFailsAfterTheExtend();
        $balance = (int) $this->user->fresh()->wallet_balance;
        MoneyInFlight::recordDeletion($this->account, 'customer', self::CUSTOMER, 'customer deleted it');
        $this->account->delete();

        $this->assertSame(ProvisionAccountJob::ADD_ON_APPLIED, ProvisionAccountJob::refundOrder($renewal->fresh()));
        $this->assertSame($balance, (int) $this->user->fresh()->wallet_balance, 'refunded a renewal the customer had used');
    }

    public function test_retrying_a_renewal_after_the_sync_copied_the_new_date_does_not_extend_twice(): void
    {
        $was = $this->account->expires_at;
        $renewal = $this->renewalThatFailsAfterTheExtend();

        // Within 15 minutes the sync copies the panel's new date and cap into the row.
        $this->account->update(['expires_at' => $was->copy()->addDays(30), 'data_limit_gb' => 100.0]);
        XuiLikeAdapter::$failEnable = false;
        $this->runJob($renewal);

        $account = $this->account->fresh();
        $this->assertSame('active', $renewal->fresh()->status);
        $this->assertEqualsWithDelta($was->copy()->addDays(30)->timestamp, $account->expires_at->timestamp, 5, 'extended twice');
        $this->assertEqualsWithDelta(100.0, (float) $account->data_limit_gb, 0.001, 'the plan volume was added twice');
    }

    public function test_retrying_add_time_after_the_sync_copied_the_new_date_does_not_add_the_days_twice(): void
    {
        $was = $this->account->expires_at;
        XuiLikeAdapter::$enabled['acc-1'] = false;
        XuiLikeAdapter::$failEnable = true;
        $days = $this->order('topup', ['add_days' => 10], 20000);
        $this->runJob($days, expectFailure: true);

        $this->account->update(['expires_at' => $was->copy()->addDays(10)]);
        XuiLikeAdapter::$failEnable = false;
        $this->runJob($days);

        $this->assertEqualsWithDelta($was->copy()->addDays(10)->timestamp, $this->account->fresh()->expires_at->timestamp, 5);
    }

    public function test_retrying_a_renewal_after_a_later_renewal_landed_does_not_roll_it_back(): void
    {
        $was = $this->account->expires_at;
        $first = $this->renewalThatFailsAfterTheExtend();
        $this->account->update(['expires_at' => $was->copy()->addDays(30), 'data_limit_gb' => 100.0]);

        // The next day a second renewal lands on top: +30 days, cap 150.
        $this->travel(1)->days();
        XuiLikeAdapter::$failEnable = false;
        $this->runJob($this->order('renew', []));
        $this->assertEqualsWithDelta(150.0, (float) $this->account->fresh()->data_limit_gb, 0.001);

        $this->runJob($first);

        $account = $this->account->fresh();
        $this->assertEqualsWithDelta($was->copy()->addDays(60)->timestamp, $account->expires_at->timestamp, 5, 'the later renewal\'s days were taken back');
        $this->assertEqualsWithDelta(150.0, (float) $account->data_limit_gb, 0.001);
        $this->assertEqualsWithDelta(150.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001, 'the panel cap was set back');
    }

    /** The first renewal's date landed and its volume did not; a later one then added its own. */
    public function test_a_renewal_whose_volume_never_landed_still_adds_it_after_a_later_renewal(): void
    {
        $this->panel->update(['meta' => ['renew_mode' => 'add']]);
        TimeoutAfterAddAdapter::$failCap = true;
        $first = $this->order('renew', []);
        $this->runJob($first, expectFailure: true);
        TimeoutAfterAddAdapter::$failCap = false;

        $this->travel(1)->days();
        $this->runJob($this->order('renew', []));
        $this->assertEqualsWithDelta(100.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001);

        $this->runJob($first);

        $this->assertEqualsWithDelta(150.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001, 'the first renewal\'s volume was never given');
        $this->assertSame('active', $first->fresh()->status);
    }

    public function test_retrying_add_time_after_a_later_renewal_landed_does_not_roll_it_back(): void
    {
        $this->panel->update(['meta' => ['renew_mode' => 'add']]);
        $was = $this->account->expires_at;
        XuiLikeAdapter::$enabled['acc-1'] = false;
        XuiLikeAdapter::$failEnable = true;
        $days = $this->order('topup', ['add_days' => 10], 20000);
        $this->runJob($days, expectFailure: true);
        $this->account->update(['expires_at' => $was->copy()->addDays(10)]);

        $this->travel(1)->days();
        XuiLikeAdapter::$failEnable = false;
        $this->runJob($this->order('renew', []));
        $this->runJob($days);

        $this->assertEqualsWithDelta($was->copy()->addDays(40)->timestamp, $this->account->fresh()->expires_at->timestamp, 5);
    }

    // ── a write that landed while its read-back timed out ────────────────

    public function test_a_renewal_whose_extend_landed_but_timed_out_is_not_extended_twice(): void
    {
        $this->panel->update(['meta' => ['renew_mode' => 'add']]);
        $was = $this->account->expires_at;
        $renewal = $this->order('renew', []);
        TimeoutAfterAddAdapter::$timeout = true;
        $this->runJob($renewal, expectFailure: true);
        TimeoutAfterAddAdapter::$timeout = false;

        // The sync copies the date the panel took; then «🔄 تلاش مجدد».
        $this->account->update(['expires_at' => $was->copy()->addDays(30)]);
        $this->runJob($renewal);

        $account = $this->account->fresh();
        $this->assertSame('active', $renewal->fresh()->status);
        $this->assertEqualsWithDelta($was->copy()->addDays(30)->timestamp, $account->expires_at->timestamp, 5, 'extended twice');
        $this->assertEqualsWithDelta(100.0, (float) $account->data_limit_gb, 0.001);
    }

    public function test_add_time_whose_extend_landed_but_timed_out_is_not_added_twice(): void
    {
        $was = $this->account->expires_at;
        $days = $this->order('topup', ['add_days' => 10], 20000);
        TimeoutAfterAddAdapter::$timeout = true;
        $this->runJob($days, expectFailure: true);
        TimeoutAfterAddAdapter::$timeout = false;

        $this->account->update(['expires_at' => $was->copy()->addDays(10)]);
        $this->runJob($days);

        $this->assertEqualsWithDelta($was->copy()->addDays(10)->timestamp, $this->account->fresh()->expires_at->timestamp, 5);
    }

    // ── B3: extra volume whose read-back timed out ───────────────────────

    public function test_extra_volume_the_panel_took_before_timing_out_is_not_added_again(): void
    {
        $topup = $this->order('topup', ['add_gb' => 20], 20000);

        TimeoutAfterAddAdapter::$timeout = true;
        $this->runJob($topup, expectFailure: true);
        TimeoutAfterAddAdapter::$timeout = false;
        $this->runJob($topup);

        $this->assertCount(1, array_keys(XuiLikeAdapter::$calls, 'addTraffic'), 'the gigabytes were asked for again');
        $this->assertEqualsWithDelta(70.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001);
        $this->assertEqualsWithDelta(70.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_a_retried_add_on_keeps_the_volume_another_add_on_bought_meanwhile(): void
    {
        $first = $this->order('topup', ['add_gb' => 20], 20000);
        TimeoutAfterAddAdapter::$down = true;
        $this->runJob($first, expectFailure: true);
        TimeoutAfterAddAdapter::$down = false;

        $this->travel(1)->minutes();
        $this->runJob($this->order('topup', ['add_gb' => 20], 20000));
        $this->runJob($first);

        $this->assertEqualsWithDelta(90.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001, 'paid for 40 GB, got 20');
        $this->assertEqualsWithDelta(90.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    /** An admin's «تغییر حجم» leaves no order behind; the retry still sees the cap moved and adds on top. */
    public function test_a_retried_add_on_keeps_a_volume_change_made_without_an_order(): void
    {
        $first = $this->order('topup', ['add_gb' => 20], 20000);
        TimeoutAfterAddAdapter::$down = true;
        $this->runJob($first, expectFailure: true);
        TimeoutAfterAddAdapter::$down = false;

        // The admin sets 60 GB by hand.
        TimeoutAfterAddAdapter::$limits['acc-1'] = 60.0;
        $this->account->update(['data_limit_gb' => 60.0]);
        $this->runJob($first);

        $this->assertEqualsWithDelta(80.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001, 'the stamped 70 took back the admin\'s change');
    }

    public function test_two_add_ons_that_failed_in_one_outage_both_land(): void
    {
        TimeoutAfterAddAdapter::$down = true;
        $first = $this->order('topup', ['add_gb' => 20], 20000);
        $this->runJob($first, expectFailure: true);
        $second = $this->order('topup', ['add_gb' => 20], 20000);
        $this->runJob($second, expectFailure: true);
        TimeoutAfterAddAdapter::$down = false;

        $this->travel(1)->minutes();
        $this->runJob($first);
        $this->runJob($second);

        $this->assertEqualsWithDelta(90.0, TimeoutAfterAddAdapter::$limits['acc-1'], 0.001, 'both stamped 70 and one was lost');
        $this->assertEqualsWithDelta(90.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    // ── B4: two renewals of one service ──────────────────────────────────

    public function test_auto_renew_does_not_charge_while_a_bought_renewal_is_waiting_on_a_retry(): void
    {
        Queue::fake();
        $this->account->update(['expires_at' => now()->addHours(5), 'meta' => ['auto_renew' => true]]);
        $failed = $this->order('renew', []);
        Order::whereKey($failed->id)->update(['status' => 'failed']);
        $balance = (int) $this->user->fresh()->wallet_balance;

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame($balance, (int) $this->user->fresh()->wallet_balance, 'charged again on top of a paid renewal');
        $this->assertSame(1, Order::where('type', 'renew')->count());
    }

    public function test_the_renew_button_refuses_while_a_paid_renewal_is_queued(): void
    {
        $this->order('renew', []);

        $this->tap($this->tenant, "svcrenew:{$this->account->id}", self::CUSTOMER);

        $this->assertStringContainsString('هنوز اعمال نشده', $this->alerts());
        $this->assertSame(0, Order::where('type', 'renew')->where('status', 'pending')->count(), 'a second invoice was opened');
    }

    public function test_two_renewals_of_one_service_never_run_at_once(): void
    {
        $renewal = $this->order('renew', []);
        $held = Cache::lock("renew:{$this->account->id}", 120);
        $this->assertTrue($held->get());
        Sleep::fake(syncWithCarbon: true);

        try {
            app(ProvisioningService::class)->renew($renewal);
            $this->fail('ran beside the renewal holding the lock');
        } catch (LockTimeoutException) {
        } finally {
            $held->release();
        }

        $this->assertNotContains('extend', XuiLikeAdapter::$calls);
    }

    public function test_a_renewal_that_only_waited_for_the_lock_goes_back_in_line_instead_of_failing(): void
    {
        $renewal = $this->order('renew', []);
        $held = Cache::lock("renew:{$this->account->id}", 120);
        $this->assertTrue($held->get());
        Sleep::fake(syncWithCarbon: true);

        $job = (new ProvisionAccountJob($renewal->id))->withFakeQueueInteractions();
        try {
            $job->handle(app(ProvisioningService::class));
        } finally {
            $held->release();
        }

        $job->assertReleased(30);
        $job->assertNotFailed();
        $this->assertSame('paid', $renewal->fresh()->status);
        $this->assertArrayNotHasKey('error', $renewal->fresh()->meta);
    }

    public function test_a_renewal_stuck_for_over_a_month_no_longer_blocks_renewing(): void
    {
        $stuck = $this->order('renew', []);
        Order::whereKey($stuck->id)->update(['status' => 'provisioning', 'updated_at' => now()->subDays(31)]);

        $this->assertNull($this->account->fresh()->pendingRenewal());
    }

    public function test_auto_renew_held_back_by_a_pending_renewal_tells_the_customer_once(): void
    {
        Queue::fake();
        $this->account->update(['expires_at' => now()->addHours(5), 'meta' => ['auto_renew' => true]]);
        $failed = $this->order('renew', []);
        Order::whereKey($failed->id)->update(['status' => 'failed']);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $sent = array_filter(
            $this->bot?->getRequestHistory() ?? [],
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage'),
        );
        $this->assertCount(1, $sent, 'skipped in silence, or told on every run');
    }
}
