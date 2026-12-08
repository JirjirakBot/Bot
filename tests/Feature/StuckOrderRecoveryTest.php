<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * A paid order that never became a service must not be able to sit there silently.
 *
 * markPaid() flips pending → paid atomically and dispatches provisioning afterwards, and that flip
 * is the idempotency guard — so if the dispatch is lost (Redis blip, process killed between the
 * two, queue flushed by a deploy), nothing retries it and nothing notices. The customer has paid.
 */
class StuckOrderRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{Tenant,BotUser,Order} */
    private function stuckOrder(string $status = 'paid', array $meta = [], string $type = 'new'): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TEST', 'branding' => ['admin_ids' => [999]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => $type,
            'status' => $status, 'amount' => 200000, 'currency' => 'IRT', 'meta' => $meta,
        ]);
        // Old enough to count as stuck.
        Order::whereKey($order->id)->update(['updated_at' => now()->subHour()]);

        return [$tenant, $user, $order->fresh()];
    }

    public function test_a_paid_order_whose_provisioning_was_never_dispatched_is_re_dispatched(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('paid');

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
        $this->assertSame(1, (int) $order->fresh()->meta['recovery_attempts']);
    }

    public function test_recovery_retries_the_wholesale_charge_before_provisioning(): void
    {
        // markPaid flipped pending→paid, then chargeResellerCredit threw. The sweep used to
        // dispatch provisioning alone and the parent ate the wholesale cost.
        Queue::fake();
        $parent = Tenant::create([
            'slug' => 'par-'.uniqid(), 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'price_reseller' => 120000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        $sub = Tenant::create([
            'slug' => 'sub-'.uniqid(), 'name' => 'Sub', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'status' => 'active', 'currency' => 'IRT',
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'advanced', 'credit' => 500000, 'discount_percent' => 10,
        ]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8100]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        Order::whereKey($order->id)->update(['updated_at' => now()->subHour()]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame(380000, (int) $reseller->fresh()->credit, 'wholesale taken on the sweep');
        $this->assertTrue((bool) $order->fresh()->meta['reseller_charged']);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertSame(380000, (int) $reseller->fresh()->credit, 'a second sweep must not debit twice');
    }

    /** An order killed mid-provision is the same problem one step later. */
    public function test_an_order_stuck_provisioning_is_re_dispatched(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('provisioning');

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_an_adopted_config_order_is_not_rebuilt_by_recovery(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('paid', ['imported' => true]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * A sweep must never re-run a job that APPLIES A DELTA.
     *
     * The «already provisioned, so leave it alone» check was `Account::where('order_id', …)` — which
     * only ever matches a new purchase, because that is the one order type that owns an account row.
     * A renewal, a node change, or a «حجم اضافه» works on an account belonging to an EARLIER order
     * and adds to it, so the check found nothing, the sweep re-dispatched, and the customer got a
     * second free month / a second helping of gigabytes / a second lot of connections — plus a
     * second charge against the panel's sale quota, all without paying anything.
     *
     * Escalated to the admins instead: an order stuck mid-provision on a service that already exists
     * needs a person to look at the panel, which is exactly what nobody can do if the bot has
     * silently «fixed» it twice.
     *
     * @return list<array{0:string, 1:array<string,mixed>}>
     */
    public static function deltaOrders(): array
    {
        return [
            'a renewal' => ['renew', []],
            'a node change' => ['migrate', []],
            'extra volume' => ['new', ['add_gb' => 30]],
            'extra days' => ['new', ['add_days' => 15]],
            'extra connections' => ['new', ['add_users' => 2]],
        ];
    }

    #[DataProvider('deltaOrders')]
    public function test_an_order_that_adds_to_an_existing_service_is_never_re_dispatched(string $type, array $meta): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('provisioning', $meta, $type);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame(
            'provisioning',
            $order->fresh()->status,
            'and it is left for a person rather than quietly re-run',
        );
    }

    /** The plain purchase, for contrast: nothing exists yet, so re-running it is the whole point. */
    public function test_a_stuck_new_purchase_is_still_re_dispatched(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('provisioning');

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    /** A recently-paid order is still in flight — sweeping it would race the real job. */
    public function test_a_fresh_paid_order_is_left_alone(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('paid');
        Order::whereKey($order->id)->update(['updated_at' => now()]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * If the account exists, provisioning DID work and only the status write was lost. Rebuilding
     * would be wrong; the order just needs to stop lying about itself.
     */
    public function test_an_order_that_already_has_its_account_is_marked_active_not_rebuilt(): void
    {
        Queue::fake();
        [$tenant, $user, $order] = $this->stuckOrder('provisioning');
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1', 'status' => 'active',
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('active', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** Wallet top-ups only move money — they own no account. */
    public function test_orders_that_legitimately_have_no_account_are_skipped(): void
    {
        Queue::fake();
        $this->stuckOrder('paid', ['wallet_topup' => true]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * The orders that are skipped must not COST anything to skip.
     *
     * A wallet top-up stays `paid` for ever by design, so they accumulate in the
     * exact window this sweep reads and `orderBy('id')` hands them the page first. Filtered in PHP
     * after the fetch they still consumed the `--limit`, so a shop with a page-full of them swept
     * nothing at all — silently, and only once it was big enough for it to matter.
     *
     * The limit is set to the number of decoys so the real order can only be reached if they were
     * excluded in SQL rather than discarded afterwards.
     */
    public function test_permanently_paid_orders_do_not_crowd_a_real_one_out_of_the_page(): void
    {
        Queue::fake();

        for ($i = 0; $i < 3; $i++) {
            $this->stuckOrder('paid', ['wallet_topup' => true]);
        }

        // Created last, so it has the HIGHEST id — the far end of a page the decoys would fill.
        [, , $real] = $this->stuckOrder('paid');

        $this->artisan('bot:recover-orders', ['--limit' => 9])->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $real->id);
    }

    /**
     * Retrying forever would hide the problem. After the budget is spent the order becomes a person
     * the admins are told about — once, not on every sweep.
     */
    public function test_an_unrecoverable_order_escalates_to_the_admins_exactly_once(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('paid', ['recovery_attempts' => 3]);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $before = count($this->fakeBot->getRequestHistory());
        $this->assertGreaterThan(0, $before, 'the admins were told');
        $this->assertTrue((bool) $order->fresh()->meta['recovery_alerted']);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertSame($before, count($this->fakeBot->getRequestHistory()), 'and told only once');

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── online payments whose callback never arrived ─────────────────────

    /**
     * A gateway return is a browser redirect and a crypto confirmation is a webhook: on mobile the
     * buyer routinely pays and then closes the tab before either lands. The money moved and this
     * side never heard. Worse than a missing notification — bot:purge deletes never-paid pending
     * orders after three days, so a real payment whose callback was lost left no trace at all.
     */
    // ── Transient failures retry themselves ─────────────────────────────

    /**
     * A panel that timed out is retried without waiting for an admin.
     *
     * The three job retries are ten seconds apart — all inside the same outage — and then the order
     * used to sit at `failed` until somebody tapped «تلاش مجدد». Worse, the alert usually reaches
     * the seller as a FORWARD, and Telegram strips inline keyboards off forwards, so the button the
     * message talks about is not there to tap.
     */
    public function test_a_failure_that_reads_as_temporary_is_retried_on_its_own(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('failed', [
            'error' => 'cURL error 28: Operation timed out after 30000 milliseconds',
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
        $this->assertSame(1, (int) $order->fresh()->meta['transient_retries']);
    }

    /**
     * A failure that will never fix itself is left for a human.
     *
     * The safe direction to be wrong in: a missed retry costs one admin tap, while retrying a broken
     * configuration on a schedule is a background loop nobody asked for and an admin who learns to
     * ignore the alerts.
     */
    public function test_a_permanent_failure_is_not_retried_forever(): void
    {
        Queue::fake();
        $this->stuckOrder('failed', [
            'error' => 'PasarGuard createAccount failed (HTTP 403): Permission denied: groups.read',
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** «inbound does not exist» contains «exist» but is not a retryable outage. */
    public function test_a_misconfigured_panel_is_not_mistaken_for_an_outage(): void
    {
        Queue::fake();
        $this->stuckOrder('failed', ['error' => '3x-ui createAccount failed: inbound does not exist']);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** Money already returned means the order is closed — rebuilding it would be a free service. */
    public function test_a_refunded_order_is_never_retried(): void
    {
        Queue::fake();
        $this->stuckOrder('failed', ['error' => 'connection timed out', 'refunded' => true]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** The gap widens, so a five-hour outage is not asked the same question every ten minutes. */
    public function test_retries_back_off_instead_of_hammering_a_sick_panel(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('failed', [
            'error' => 'connection timed out',
            'transient_retries' => 3,
            // Third retry waits 40 minutes; 20 have passed.
            'transient_last_at' => now()->subMinutes(20)->toIso8601String(),
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        Queue::assertNotPushed(ProvisionAccountJob::class);

        $order->stampMeta(['transient_last_at' => now()->subMinutes(45)->toIso8601String()]);
        $this->artisan('bot:recover-orders')->assertSuccessful();
        Queue::assertPushed(ProvisionAccountJob::class);
    }

    /** After the last automatic attempt it stops and tells a human, exactly once. */
    public function test_retrying_gives_up_and_escalates_once(): void
    {
        Queue::fake();
        [, , $order] = $this->stuckOrder('failed', [
            'error' => 'connection timed out',
            'transient_retries' => 6,
            'transient_last_at' => now()->subDays(1)->toIso8601String(),
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertTrue($order->fresh()->meta['transient_alerted']);
    }

    /** CubePay's callback is not retried, so the sweep is the only net under a lost one. */
    public function test_a_cubepay_payment_whose_callback_was_lost_is_found_by_the_sweep_exactly_once(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['cubepay' => ['api_token' => 'cube-token']]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'cubepay', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [], 'external_ref' => 'AUTH9',
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHour()]);
        Http::fake(['cubevps.ir/*' => Http::response(['success' => true, 'order_id' => (string) $payment->id, 'amount' => 2000000, 'status' => 'verified'])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    /** An order whose account exists after all is not rebuilt on top of itself. */
    public function test_a_failure_that_actually_produced_an_account_is_not_retried(): void
    {
        Queue::fake();
        [$tenant, $user, $order] = $this->stuckOrder('failed', ['error' => 'connection timed out']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'p',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active',
        ]);
        Account::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'panel_id' => $panel->id, 'external_id' => 'x', 'status' => 'active',
        ]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    public function test_an_online_payment_whose_callback_was_lost_is_found_and_fulfilled(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHour()]);
        // The seller's own server says it was paid all along.
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('customgw', $payment->fresh()->payload['approved_via']);
        $this->assertTrue($payment->fresh()->payload['reconciled']);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    /**
     * A Plisio sale whose callback was lost, found by the sweep with no request in sight.
     *
     * This rail authenticates its callback from the inbound POST — which the console does not have.
     * A provider that read only the request body would be a silent no-op here, so the sweep would
     * report success and the customer would still be waiting. Asking Plisio about the transaction id
     * we stored at invoice time is what makes the rail reconcilable at all, and running the real
     * command is the only way to prove it: verify() sees a request object either way, just an empty
     * one, and a direct call cannot tell the two apart.
     */
    public function test_a_plisio_payment_whose_callback_was_lost_is_found_by_the_sweep(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'plisio', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            'external_ref' => '5ee0e502283675293c450d0e',
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHour()]);
        Http::fake(['api.plisio.net/*' => Http::response(['status' => 'success', 'data' => [
            'id' => '5ee0e502283675293c450d0e',
            'status' => 'completed',
            'amount' => '3.34000000',
            'pending_sum' => '0.00000000',
            'params' => ['order_number' => (string) $payment->id],
        ]])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    /** …and the same sweep must not confirm a Plisio invoice that belongs to another sale. */
    public function test_the_sweep_still_binds_a_plisio_answer_to_the_order_it_describes(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['plisio' => ['api_key' => 'plisio-secret-key-1234567890']]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'plisio', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            'external_ref' => '5ee0e502283675293c450d0e',
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHour()]);
        Http::fake(['api.plisio.net/*' => Http::response(['status' => 'success', 'data' => [
            'id' => '5ee0e502283675293c450d0e',
            'status' => 'completed',
            'amount' => '3.34000000',
            'pending_sum' => '0.00000000',
            'params' => ['order_number' => '999999'],
        ]])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * Confirm-only, on purpose. Telling everyone who idly opened a gateway and walked away that
     * their payment failed is worse than saying nothing — the callback handles the buyer who was
     * actually there. This sweep exists to find money, not to close abandoned checkouts.
     */
    public function test_the_sweep_never_closes_a_payment_the_provider_has_not_taken(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subHour()]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'unpaid'])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** A payment made moments ago is still in flight — its real callback has not had a chance yet. */
    public function test_a_fresh_online_payment_is_left_for_its_own_callback(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
        ]]]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    // ── none of the four branches may be clogged by rows it can never finish ─────────────

    public function test_escalated_orders_do_not_crowd_a_real_one_out_of_the_page(): void
    {
        // An escalated order stays `paid` for ever — it is a human's now.
        Queue::fake();
        for ($i = 0; $i < 3; $i++) {
            $this->stuckOrder('paid', ['recovery_attempts' => 3, 'recovery_alerted' => true]);
        }
        [, , $real] = $this->stuckOrder('paid');

        $this->artisan('bot:recover-orders', ['--limit' => 3])->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $real->id);
    }

    public function test_permanent_failures_do_not_crowd_a_temporary_one_out_of_the_retries(): void
    {
        Queue::fake();
        for ($i = 0; $i < 4; $i++) {
            $this->stuckOrder('failed', ['error' => 'PasarGuard createAccount failed (HTTP 401): invalid token']);
        }
        [, , $real] = $this->stuckOrder('failed', ['error' => 'cURL error 28: Operation timed out']);

        $this->artisan('bot:recover-orders', ['--limit' => 3])->assertSuccessful();

        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $real->id);
    }

    public function test_the_payment_check_takes_turns_instead_of_asking_the_same_hundred(): void
    {
        // Abandoned invoices are most pending payments. As «the oldest 100», a real payment whose
        // callback was lost waited behind them for days.
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify']]]);
        $abandoned = [];
        for ($i = 0; $i < 100; $i++) {
            $p = $order->payments()->create([
                'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            ]);
            Payment::whereKey($p->id)->update(['created_at' => now()->subHours(2)]);
            $abandoned[] = $p->id;
        }
        [, , $realOrder] = $this->stuckOrder('pending');
        $real = $realOrder->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        Payment::whereKey($real->id)->update(['created_at' => now()->subHours(3), 'tenant_id' => $tenant->id]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'unpaid'])]);

        // First pass: never-asked first and the newest of those first — a lost callback is almost
        // always a recent one — so the real payment is asked about at once, though a hundred older
        // ones were queued ahead of it by id.
        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertNotNull($real->fresh()->last_verified_at);
        $this->assertSame(99, Payment::whereIn('id', $abandoned)->whereNotNull('last_verified_at')->count());

        // Second pass: the one left over gets its turn, instead of the same hundred again.
        $this->artisan('bot:recover-orders')->assertSuccessful();
        $this->assertSame(100, Payment::whereIn('id', $abandoned)->whereNotNull('last_verified_at')->count());
    }

    public function test_looking_at_a_payment_does_not_count_as_changing_it(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->stuckOrder('pending');
        $tenant->update(['payment_config' => ['customgw' => ['pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify']]]);
        $p = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 200000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $then = now()->subHours(2)->startOfSecond();
        Payment::whereKey($p->id)->update(['created_at' => $then, 'updated_at' => $then]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'unpaid'])]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame($then->toDateTimeString(), $p->fresh()->updated_at->toDateTimeString());
    }

    public function test_a_suspended_shops_receipts_do_not_block_everyone_elses(): void
    {
        Queue::fake();
        [$dead, , $deadOrder] = $this->stuckOrder('pending');
        $dead->update(['status' => 'suspended']);
        for ($i = 0; $i < 3; $i++) {
            $p = $deadOrder->payments()->create([
                'tenant_id' => $dead->id, 'rail' => 'card', 'amount' => 1000, 'currency' => 'IRT', 'status' => 'pending',
                'payload' => [], 'receipt_path' => 'r.jpg',
            ]);
            Payment::whereKey($p->id)->update(['updated_at' => now()->subHour()]);
        }
        [$live, , $liveOrder] = $this->stuckOrder('pending');
        $real = $liveOrder->payments()->create([
            'tenant_id' => $live->id, 'rail' => 'card', 'amount' => 1000, 'currency' => 'IRT', 'status' => 'pending',
            'payload' => [], 'receipt_path' => 'r.jpg',
        ]);
        Payment::whereKey($real->id)->update(['updated_at' => now()->subHour()]);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        Queue::assertPushed(DeliverReceiptForReviewJob::class, 1);
        Queue::assertPushed(DeliverReceiptForReviewJob::class, fn ($job) => $job->paymentId === $real->id);

        // And a retried receipt waits its turn rather than being re-sent every ten minutes.
        $this->artisan('bot:recover-orders')->assertSuccessful();
        Queue::assertPushed(DeliverReceiptForReviewJob::class, 1);
    }
}
