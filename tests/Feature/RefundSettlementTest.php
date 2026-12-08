<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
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
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What a refund does to the SERVICE, and whether the operator is told the truth about it.
 *
 * Money going back is one half of a refund; the other half is the thing it paid for being taken back.
 * Each test here is a case where the money moved and the service did not — or where it moved and the
 * screen said something else happened:
 *
 *  · a service the bot never built (imported, migrated) is not the bot's to delete from the seller's
 *    panel, so it was simply left running with the renewed days on it;
 *  · a panel that refused the delete or the switch-off was reported as «حذف شد»;
 *  · an add-on (extra volume, days, users) was refunded and never taken back, under «سرویس غیرفعال
 *    گردید» — a sentence about a service nobody touched;
 *  · a wallet top-up refunded into the wallet it had already loaded — one payment, twice the balance;
 *  · a reseller billed wholesale for a free (100٪ code) add-on that then failed never got it back.
 */
class RefundSettlementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9191;

    private const BUYER = 9292;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        Queue::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,panel:Panel,plan:Plan,account:Account,order:Order,buyer:BotUser} */
    private function world(array $accountAttrs = [], array $orderAttrs = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "rs{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:RS{$i}", 'bot_username' => "rsbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => "http://rs{$i}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه ۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $order = Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ], $orderAttrs));
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "svc{$i}", 'data_limit_gb' => 50.0,
            'used_traffic_bytes' => 0, 'status' => 'active', 'expires_at' => now()->addDays(20),
            'ip_limit' => 2,
        ], $accountAttrs));

        return compact('tenant', 'panel', 'plan', 'account', 'order', 'buyer');
    }

    /** A paid renewal of the world's service, in the shape InvoiceScreen::renew() leaves it. */
    private function renewal(array $w, int $amount, string $status = 'active'): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'renew', 'status' => $status, 'amount' => $amount, 'currency' => 'IRT',
            'meta' => ['account_id' => $w['account']->id],
        ]);
    }

    /** An extra-volume / days / users order on the world's service, as ServiceTopUpScreen writes it. */
    private function addOn(array $w, array $meta, string $status = 'active', int $amount = 10000): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => null,
            'type' => 'topup', 'status' => $status, 'amount' => $amount, 'currency' => 'IRT',
            'meta' => ['account_id' => $w['account']->id] + $meta,
        ]);
    }

    private function confirmedPayment(Order $order, string $rail = 'card'): void
    {
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $order->tenant_id, 'rail' => $rail,
            'amount' => (int) $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], $from);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]], $from);
    }

    /** Inside the tenant's context, as the webhook runs every update in production. */
    private function dispatch(Tenant $tenant, array $payload, int $from): string
    {
        return TenantContext::for($tenant, function () use ($tenant, $payload, $from): string {
            BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'A']);

            $bot = Nutgram::fake();
            BotHandlers::register($bot, $tenant);
            $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
            $bot->processUpdate($hydrator->hydrate(
                array_merge(['update_id' => random_int(1000, 99999)], $payload),
                Update::class,
            ));

            $out = '';
            foreach ($bot->getRequestHistory() as $call) {
                if (isset($call['request'])) {
                    $out .= TelegramRequests::raw($call['request'])."\n";
                }
            }

            return $out;
        });
    }

    // ── a service the bot did not build ─────────────────────────────────────────────────────

    /**
     * A service brought in with «➕ افزودن سرویس قبلی», renewed for money, refunded with its service.
     *
     * The bot may not delete an account it never created from the seller's own panel — that rule is
     * right — but the refund then did NOTHING on the panel: the customer had their 8,000 back and the
     * panel user kept running on the renewed days. Switching it off is reversible and takes nothing
     * the seller cannot hand back, so that is what a refund does to an account it may not delete.
     */
    public function test_refunding_an_imported_service_switches_it_off_on_the_panel_instead_of_leaving_it_on(): void
    {
        $w = $this->world(['meta' => ['imported' => true]], ['amount' => 0, 'plan_id' => null, 'meta' => ['imported' => true]]);
        $this->renewal($w, 8000);

        $body = $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}");

        $this->assertSame(8000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame([], FakePanelAdapter::$deleted, 'not the bot\'s to delete from the seller\'s panel');
        $this->assertContains([$w['account']->external_id, false], FakePanelAdapter::$enabledWrites, 'but switched off there');
        $this->assertNull(Account::find($w['account']->id), 'and gone from the bot, as asked');
        // Truthful about the panel: not «deleted», and the operator can find the user by name.
        $this->assertStringContainsString($w['account']->external_id, $body);
        $this->assertStringContainsString('غیرفعال', $body);
    }

    /** The plain «♻️ بازپرداخت + حذف کامل سرویس» on a migrated sale says the same. */
    public function test_the_tracking_code_refund_of_a_migrated_service_disables_it_on_the_panel(): void
    {
        $w = $this->world(['meta' => ['wizwiz' => true]]);

        $body = $this->tap($w['tenant'], "refunddel:{$w['order']->id}");

        $this->assertSame('refunded', $w['order']->fresh()->status);
        $this->assertSame([], FakePanelAdapter::$deleted);
        $this->assertContains([$w['account']->external_id, false], FakePanelAdapter::$enabledWrites);
        $this->assertStringContainsString('غیرفعال', $body);
        $this->assertStringContainsString($w['account']->external_id, $body);
    }

    // ── a panel that said no ───────────────────────────────────────────────────────────────

    /**
     * The panel refused the delete. The row goes anyway (RefundDeleteResilienceTest) — and the
     * operator is told the panel did NOT confirm it, as the plain «🗑 حذف سرویس» has always said, or
     * the customer keeps a working config the shop believes is gone.
     */
    public function test_a_panel_that_refuses_the_delete_is_reported_to_the_operator(): void
    {
        $w = $this->world();
        FakePanelAdapter::$failDelete = true;

        $body = $this->tap($w['tenant'], "refunddel:{$w['order']->id}");

        $this->assertSame('refunded', $w['order']->fresh()->status);
        $this->assertStringContainsString('⚠️', $body);
        $this->assertStringContainsString($w['account']->external_id, $body);
        $this->assertStringContainsString('دستی', $body, 'and told what to do about it');
    }

    public function test_a_panel_that_refuses_the_switch_off_is_reported_too(): void
    {
        $w = $this->world();
        FakePanelAdapter::$failSetEnabled = true;

        $body = $this->tap($w['tenant'], "refund:{$w['order']->id}");

        $this->assertSame('disabled', $w['account']->fresh()->status);
        $this->assertStringContainsString('⚠️', $body);
        $this->assertStringContainsString($w['account']->external_id, $body);
        $this->assertStringContainsString('دستی', $body);
    }

    public function test_the_service_cards_refund_reports_a_refused_delete(): void
    {
        $w = $this->world();
        FakePanelAdapter::$failDelete = true;

        $body = $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}");

        $this->assertSame(100000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertStringContainsString('⚠️', $body);
        $this->assertStringContainsString($w['account']->external_id, $body);
    }

    // ── an add-on is taken back, not «disabled» ────────────────────────────────────────────

    /**
     * «۱۰ گیگ اضافه» refunded: the money went back, the ten gigabytes stayed, and the operator read
     * «سرویس غیرفعال گردید» about a service nothing had touched.
     *
     * Taken back with the absolute setter (setDataLimit), from the local row — the same write the
     * operator's own «📊 تغییر حجم» makes — so the service carries on with what it had before.
     */
    public function test_refunding_applied_extra_volume_takes_the_volume_back(): void
    {
        $w = $this->world(['data_limit_gb' => 60.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10, 'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()]]);

        $body = $this->tap($w['tenant'], "refund:{$addOn->id}");

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('refunded', $addOn->fresh()->status);
        $this->assertSame(50.0, FakePanelAdapter::$dataLimits[$w['account']->external_id] ?? null, 'the panel was told the old ceiling');
        $this->assertEquals(50.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertSame('active', $w['account']->fresh()->status, 'the service the customer bought separately stays on');
        $this->assertSame([], FakePanelAdapter::$enabledWrites);
        $this->assertStringNotContainsString('غیرفعال گردید', $body);
        $this->assertStringContainsString('پس گرفته شد', $body);
    }

    public function test_refunding_applied_extra_days_takes_the_days_back(): void
    {
        $expiry = now()->addDays(40)->startOfSecond();
        $w = $this->world(['expires_at' => $expiry]);
        $addOn = $this->addOn($w, ['add_days' => 10]);

        $this->tap($w['tenant'], "refund:{$addOn->id}");

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertEqualsWithDelta($expiry->copy()->subDays(10)->timestamp, $w['account']->fresh()->expires_at->timestamp, 2);
        $this->assertSame('active', $w['account']->fresh()->status);
    }

    public function test_refunding_applied_extra_users_takes_the_users_back(): void
    {
        $w = $this->world(['ip_limit' => 4]);
        $addOn = $this->addOn($w, ['add_users' => 2]);

        $this->tap($w['tenant'], "refund:{$addOn->id}");

        $this->assertSame(2, FakePanelAdapter::$ipLimits[$w['account']->external_id] ?? null);
        $this->assertSame(2, (int) $w['account']->fresh()->ip_limit);
    }

    /** «حذف کامل سرویس» on an add-on refund still takes back only the add-on, never the service. */
    public function test_the_delete_flavour_of_an_add_on_refund_never_deletes_the_service(): void
    {
        $w = $this->world(['data_limit_gb' => 60.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10, 'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()]]);

        $this->tap($w['tenant'], "refunddel:{$addOn->id}");

        $this->assertNotNull(Account::find($w['account']->id));
        $this->assertSame([], FakePanelAdapter::$deleted);
        $this->assertEquals(50.0, (float) $w['account']->fresh()->data_limit_gb);
    }

    /**
     * Paid, not yet applied (the job has not run): nothing to take back, and the job stops at the
     * refunded guard. Revoking here would take ten gigabytes the customer never received.
     */
    public function test_an_add_on_refunded_before_it_was_applied_takes_nothing_back(): void
    {
        $w = $this->world(['data_limit_gb' => 50.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10], status: 'paid');

        $body = $this->tap($w['tenant'], "refund:{$addOn->id}");

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertArrayNotHasKey($w['account']->external_id, FakePanelAdapter::$dataLimits);
        $this->assertEquals(50.0, (float) $w['account']->fresh()->data_limit_gb);
        $this->assertStringNotContainsString('غیرفعال گردید', $body);
        $this->assertStringContainsString('اعمال نشده', $body);
    }

    /**
     * The panel refused the take-back: the money is already returned, so the operator must hear that
     * the gigabytes are still on the service and how many to remove by hand.
     */
    public function test_a_refused_take_back_is_reported_to_the_operator(): void
    {
        $w = $this->world(['data_limit_gb' => 60.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10, 'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()]]);
        FakePanelAdapter::$failSetDataLimit = true;

        $body = $this->tap($w['tenant'], "refund:{$addOn->id}");

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertStringContainsString('⚠️', $body);
        $this->assertStringContainsString('دستی', $body);
    }

    /**
     * «↩️ بازپرداخت به کاربر» on a failed top-up whose gigabytes the panel had already ACCEPTED.
     *
     * addTraffic() stamps `add_gb_applied` the moment the panel takes the add, and the order can still
     * fail after it (ReEnable, the local write). Refunding it here returned the money and left the
     * volume on the service: the customer had both.
     */
    public function test_a_failed_add_on_the_panel_already_applied_is_not_refunded_by_the_failure_button(): void
    {
        $w = $this->world(['data_limit_gb' => 60.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10, 'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()]], status: 'failed');
        $this->confirmedPayment($addOn);

        $body = $this->tap($w['tenant'], "provrefund:{$addOn->id}");

        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance, 'no money while the volume is on the service');
        $this->assertSame('failed', $addOn->fresh()->status);
        $this->assertStringNotContainsString('بازپرداخت انجام شد', $body);
        $this->assertStringContainsString('تلاش مجدد', $body, 'pointed at the way to finish it');
    }

    /** «💸 عودت» (OrderService::refundToWallet) refuses an applied add-on for the same reason. */
    public function test_the_fulfilment_refund_does_not_refund_an_applied_add_on(): void
    {
        $w = $this->world(['data_limit_gb' => 60.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10, 'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()]]);
        $this->confirmedPayment($addOn);

        $this->assertFalse(app(OrderService::class)->refundToWallet($addOn));

        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('active', $addOn->fresh()->status);
    }

    /** One the panel never accepted is still an ordinary failed order, refunded as before. */
    public function test_a_failed_add_on_the_panel_never_applied_is_refunded(): void
    {
        $w = $this->world(['data_limit_gb' => 50.0]);
        $addOn = $this->addOn($w, ['add_gb' => 10], status: 'failed');
        $this->confirmedPayment($addOn);

        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($addOn));
        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    // ── a top-up of a BALANCE is not a purchase to refund ──────────────────────────────────

    /**
     * «♻️ بازپرداخت» on a wallet top-up credited the wallet AGAIN: the 50,000 the customer loaded was
     * already in it, and the refund put another 50,000 next to it. One payment, twice the balance.
     */
    public function test_a_wallet_top_up_is_refused_by_the_tracking_code_refund(): void
    {
        $w = $this->world();
        $topUp = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'active', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);
        $w['buyer']->forceFill(['wallet_balance' => 50000])->save();

        $body = $this->tap($w['tenant'], "refund:{$topUp->id}");

        $this->assertSame(50000, (int) $w['buyer']->fresh()->wallet_balance, 'the balance it loaded, once');
        $this->assertSame('active', $topUp->fresh()->status);
        $this->assertStringContainsString('شارژ', $body, 'and the operator is told why');
        $this->assertNull(app(RefundService::class)->refund($topUp->fresh(), false));
        $this->assertFalse(app(OrderService::class)->refundToWallet($topUp->fresh()), 'nor through «💸 عودت»');
        $this->assertSame(50000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** A reseller's CREDIT top-up is the same: its amount is already on the credit line. */
    public function test_a_reseller_credit_top_up_is_refused_too(): void
    {
        $s = $this->subBot();
        $agent = BotUser::where('telegram_id', 7777)->firstOrFail();
        $topUp = Order::create([
            'tenant_id' => $s['parent']->id, 'bot_user_id' => $agent->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'active', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true, 'reseller_credit' => $s['reseller']->id],
        ]);

        $body = $this->tap($s['parent'], "refund:{$topUp->id}", from: 900);

        $this->assertSame(992000, (int) $s['reseller']->fresh()->credit);
        $this->assertSame(0, (int) $agent->fresh()->wallet_balance);
        $this->assertSame('active', $topUp->fresh()->status);
        $this->assertStringContainsString('اعتبار نمایندگی', $body);
    }

    /** The lookup screen does not offer the buttons at all. */
    public function test_the_lookup_offers_no_refund_on_a_wallet_top_up(): void
    {
        $w = $this->world();
        $topUp = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'active', 'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);

        $this->tap($w['tenant'], 'admin:refund');
        $body = $this->type($w['tenant'], (string) $topUp->tracking_number);

        $this->assertStringContainsString((string) $topUp->tracking_number, $body);
        $this->assertStringNotContainsString("refund:{$topUp->id}", $body);
        $this->assertStringNotContainsString("refunddel:{$topUp->id}", $body);
    }

    // ── refunded_at ────────────────────────────────────────────────────────────────────────

    /** The reports date a refund by `refunded_at`; the two failure refunds never wrote it. */
    public function test_the_failed_provisioning_refund_stamps_refunded_at(): void
    {
        $w = $this->world();
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'failed', 'amount' => 70000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $this->confirmedPayment($order);

        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($order));

        $this->assertNotNull($order->fresh()->refunded_at);
    }

    public function test_the_failed_fulfilment_refund_stamps_refunded_at(): void
    {
        $w = $this->world();
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 70000, 'currency' => 'IRT', 'meta' => ['gift' => true],
        ]);
        $this->confirmedPayment($order);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order));

        $this->assertSame(70000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNotNull($order->fresh()->refunded_at);
    }

    // ── a reseller's sub-bot ───────────────────────────────────────────────────────────────

    /** @return array{parent:Tenant,sub:Tenant,reseller:Reseller,panel:Panel,account:Account,buyer:BotUser} */
    private function subBot(): array
    {
        $parent = Tenant::create([
            'slug' => 'parent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PARENT', 'bot_username' => 'parentbot',
            'branding' => ['admin_ids' => [900], 'price_per_gb' => 1000, 'price_per_day' => 100],
        ]);
        $agent = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 7777, 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $agent->id, 'status' => 'active',
            'tier' => 'normal', 'discount_percent' => 20, 'credit' => 992000,
        ]);
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id,
            'currency' => 'IRT', 'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'branding' => ['admin_ids' => [7777]],
        ]);
        $reseller->forceFill(['tenant_id' => $sub->id])->save();
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'Srv', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 700, 'first_name' => 'C']);
        $origin = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'order_id' => $origin->id,
            'panel_id' => $panel->id, 'external_id' => 'sub-svc', 'status' => 'active',
            'used_traffic_bytes' => 0, 'data_limit_gb' => 60, 'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ]);

        return compact('parent', 'sub', 'reseller', 'panel', 'account', 'buyer');
    }

    /**
     * Extra volume a sub-bot customer bought, billed to the reseller at wholesale (3457600), then
     * refunded: the customer's money and the reseller's wholesale both came back and the parent's
     * panel kept serving the gigabytes. Taking them back is what makes the two reversals honest.
     */
    public function test_a_reseller_billed_add_on_refund_returns_the_wholesale_and_takes_the_volume_back(): void
    {
        $s = $this->subBot();
        $addOn = Order::create([
            'tenant_id' => $s['sub']->id, 'bot_user_id' => $s['buyer']->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'active', 'amount' => 10000, 'currency' => 'IRT',
            'meta' => [
                'account_id' => $s['account']->id, 'add_gb' => 10,
                'add_gb_applied' => ['limit' => 60.0, 'at' => now()->toIso8601String()],
                'reseller_charged' => true, 'reseller_cost' => 8000,
            ],
        ]);

        $outcome = TenantContext::for($s['sub'], fn () => app(RefundService::class)->refund($addOn->fresh(), false));

        $this->assertNotNull($outcome);
        $this->assertSame(1_000_000, (int) $s['reseller']->fresh()->credit, 'the wholesale came back');
        $this->assertSame(50.0, FakePanelAdapter::$dataLimits['sub-svc'] ?? null, 'and so did the volume');
        $this->assertEquals(50.0, (float) $s['account']->fresh()->data_limit_gb);
    }

    /**
     * A 100٪ code on extra volume: the customer paid 0, the reseller was billed 8,000 wholesale
     * (ResellerTopUpCustomBillingTest), and the order failed. The refund stopped at «nothing to
     * refund» before the reversal, so the reseller's 8,000 was gone for gigabytes nobody received.
     */
    public function test_a_failed_free_add_on_gives_the_reseller_their_wholesale_back(): void
    {
        $s = $this->subBot();
        $addOn = Order::create([
            'tenant_id' => $s['sub']->id, 'bot_user_id' => $s['buyer']->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'failed', 'amount' => 0, 'currency' => 'IRT',
            'meta' => [
                'account_id' => $s['account']->id, 'add_gb' => 10, 'base_amount' => 10000, 'discount_id' => 1,
                'reseller_charged' => true, 'reseller_cost' => 8000,
            ],
        ]);

        $body = $this->tap($s['sub'], "provrefund:{$addOn->id}", from: 7777);

        $this->assertSame(1_000_000, (int) $s['reseller']->fresh()->credit);
        $this->assertSame(8000, (int) ResellerTransaction::where('reseller_id', $s['reseller']->id)->where('type', 'refund')->sole()->amount);
        $this->assertSame('refunded', $addOn->fresh()->status, 'closed, so a retry cannot build it free of charge');
        $this->assertNotNull($addOn->fresh()->refunded_at);
        $this->assertSame(0, (int) $s['buyer']->fresh()->wallet_balance, 'the customer paid nothing and gets nothing');
        $this->assertStringNotContainsString('مبلغ به کاربر برگشت', $body);

        // Twice is still once.
        TenantContext::for($s['sub'], fn () => ProvisionAccountJob::refundOrder($addOn->fresh()));
        $this->assertSame(1_000_000, (int) $s['reseller']->fresh()->credit);
    }

    /** The same through OrderService::refundToWallet — a zero-priced custom build that never built. */
    public function test_a_free_reseller_charged_order_refunded_through_the_fulfilment_path_returns_the_wholesale(): void
    {
        $s = $this->subBot();
        $order = Order::create([
            'tenant_id' => $s['sub']->id, 'bot_user_id' => $s['buyer']->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['custom' => true, 'base_amount' => 33000, 'reseller_charged' => true, 'reseller_cost' => 8000],
        ]);

        $this->assertTrue(TenantContext::for($s['sub'], fn () => app(OrderService::class)->refundToWallet($order->fresh())));

        $this->assertSame(1_000_000, (int) $s['reseller']->fresh()->credit);
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->refunded_at);
        $this->assertSame(0, (int) $s['buyer']->fresh()->wallet_balance);
    }
}
