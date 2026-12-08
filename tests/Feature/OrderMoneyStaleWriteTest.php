<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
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
use App\Models\WalletTransaction;
use App\Panels\AbstractPanelAdapter;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\ResellerPurchaseService;
use App\Support\ReferralGift;
use App\Support\TelegramSender;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * Money flags written by one step of a sale and erased by a later step holding an older copy.
 *
 * Every guard here is a meta key — `referral_rewarded`, `reseller_charged`, `refunded` — and each is
 * only worth anything if nothing downstream writes the whole JSON column back from a copy read before
 * the key existed. These pin the places that did exactly that, plus the refund/provisioning race and
 * the orphan panel account a local fault after createAccount() used to leave behind.
 */
class OrderMoneyStaleWriteTest extends TestCase
{
    use RefreshDatabase;

    /** Runs inside the fake panel's createAccount(), to model something happening mid-build. */
    public static ?Closure $duringCreate = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$failMessage = null;
        self::$duringCreate = null;
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$failMessage = null;
        self::$duringCreate = null;
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,panel:Panel} */
    private function shop(array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'stale-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'branding' => array_merge(['admin_ids' => [9000]], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Pro',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return compact('tenant', 'plan', 'location', 'panel');
    }

    /** @return array{parent:Tenant,sub:Tenant,plan:Plan,reseller:Reseller,location:Location} */
    private function resellerShop(array $subBranding = []): array
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->shop();
        $plan->update(['price_reseller' => 120000]);

        $sub = Tenant::create([
            'slug' => 'sub-'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'status' => 'active', 'currency' => 'IRT', 'branding' => $subBranding,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 7001]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'advanced', 'credit' => 500000,
            'credit_ceiling' => 0, 'discount_percent' => 10,
        ]);

        return compact('parent', 'sub', 'plan', 'reseller', 'location');
    }

    private function paidOrder(Tenant $tenant, BotUser $buyer, Plan $plan, array $attrs = []): Order
    {
        $order = Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ], $attrs));
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return $order;
    }

    private function useAdapter(PanelAdapterFactory $factory): void
    {
        $this->app->instance(PanelAdapterFactory::class, $factory);
    }

    /** A fake panel that runs {@see $duringCreate} before answering createAccount(). */
    private function panelWithHook(): PanelAdapterFactory
    {
        return new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new class($panel) extends FakePanelAdapter
                {
                    public function createAccount(AccountSpec $spec): AccountResult
                    {
                        $result = parent::createAccount($spec);
                        if (OrderMoneyStaleWriteTest::$duringCreate) {
                            (OrderMoneyStaleWriteTest::$duringCreate)($spec);
                        }

                        return $result;
                    }
                };
            }
        };
    }

    // ── 1. The referrer is paid once, even when the first purchase spent the welcome code ─────

    public function test_spending_the_welcome_code_does_not_re_arm_the_referral_reward(): void
    {
        Queue::fake();
        ['tenant' => $tenant, 'plan' => $plan] = $this->shop(['referral_reward' => 20000]);
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7101]);
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 7250, 'referrer_id' => $referrer->id,
            'meta' => [ReferralGift::POCKET_KEY => 'WELCOME1'],
        ]);

        // First purchase carried the pocket code — markPaid rewards the referrer AND empties the pocket.
        app(OrderService::class)->markPaid($this->paidOrder($tenant, $user, $plan, ['discount_code' => 'WELCOME1']));

        $this->assertNull(ReferralGift::pocket($user->fresh()), 'the pocket was emptied');
        $this->assertTrue((bool) ($user->fresh()->meta['referral_rewarded'] ?? false), 'the one-time flag survived the pocket write');

        // A second full-price purchase must not pay the referrer again.
        app(OrderService::class)->markPaid($this->paidOrder($tenant, $user->fresh(), $plan));

        $this->assertSame(1, WalletTransaction::where('bot_user_id', $referrer->id)->where('type', 'commission')->count());
        $this->assertSame(20000, (int) $referrer->fresh()->wallet_balance);
    }

    public function test_emptying_the_pocket_leaves_every_other_key_written_since_the_copy_was_read(): void
    {
        ['tenant' => $tenant] = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7300, 'meta' => [ReferralGift::POCKET_KEY => 'X']]);
        $stale = $user->fresh();

        // Somebody else stamps a key after `$stale` was read.
        $other = $user->fresh();
        $other->forceFill(['meta' => array_merge($other->meta, ['milestones_claimed' => [3]])])->save();

        ReferralGift::emptyPocket($stale);

        $meta = $user->fresh()->meta;
        $this->assertArrayNotHasKey(ReferralGift::POCKET_KEY, $meta);
        $this->assertSame([3], $meta['milestones_claimed'] ?? null);
        $this->assertSame([3], $stale->meta['milestones_claimed'] ?? null, 'the caller copy is re-synced');
    }

    // ── 2. reseller_charged is not wiped by the cashback / buyer-bonus stamps ─────────────────

    public function test_cashback_does_not_erase_the_reseller_charge_flag(): void
    {
        Queue::fake();
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller] = $this->resellerShop(['cashback_percent' => 10]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7400]);
        $order = $this->paidOrder($sub, $buyer, $plan);

        app(OrderService::class)->markPaid($order);

        $meta = $order->fresh()->meta;
        $this->assertTrue((bool) ($meta['cashback_credited'] ?? false), 'cashback was paid');
        $this->assertTrue((bool) ($meta['reseller_charged'] ?? false), 'the wholesale charge flag survived');
        $this->assertSame(120000, (int) ($meta['reseller_cost'] ?? 0));

        // …which is what a refund reads to hand the wholesale cost back.
        $this->assertSame(380000, (int) $reseller->fresh()->credit);
        app(OrderService::class)->reverseResellerCharge($order->fresh());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    public function test_the_buyer_referral_bonus_does_not_erase_the_reseller_charge_flag(): void
    {
        Queue::fake();
        ['sub' => $sub, 'plan' => $plan] = $this->resellerShop([
            'referral_reward_mode' => 'days', 'referral_reward_days' => 5,
        ]);
        $referrer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7401]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7402, 'referrer_id' => $referrer->id]);
        $order = $this->paidOrder($sub, $buyer, $plan);

        app(OrderService::class)->markPaid($order);

        $meta = $order->fresh()->meta;
        $this->assertSame(5, (int) ($meta['bonus_days'] ?? 0));
        $this->assertTrue((bool) ($meta['reseller_charged'] ?? false));
    }

    // ── 3. Refund vs provisioning ─────────────────────────────────────────────────────────────

    public function test_the_failure_refund_is_refused_while_the_order_is_provisioning(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->shop();
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7500]);
        $order = $this->paidOrder($tenant, $buyer, $plan, ['status' => 'provisioning']);

        $this->assertSame(ProvisionAccountJob::IN_PROGRESS, ProvisionAccountJob::refundOrder($order));
        $this->assertSame(0, (int) $buyer->fresh()->wallet_balance);
        $this->assertSame('provisioning', $order->fresh()->status);
    }

    public function test_the_failure_refund_is_refused_once_the_order_has_a_service(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'panel' => $panel] = $this->shop();
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7501]);
        $order = $this->paidOrder($tenant, $buyer, $plan, ['status' => 'failed']);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'built', 'status' => 'active',
        ]);

        $this->assertSame(ProvisionAccountJob::IN_PROGRESS, ProvisionAccountJob::refundOrder($order));
        $this->assertSame(0, (int) $buyer->fresh()->wallet_balance);
    }

    public function test_a_refund_landing_mid_build_is_not_overwritten_to_active(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->shop();
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7502]);
        $order = $this->paidOrder($tenant, $buyer, $plan, ['status' => 'paid']);
        $this->useAdapter($this->panelWithHook());

        // A refund commits while the panel is building the account.
        self::$duringCreate = function () use ($order): void {
            Order::whereKey($order->id)->update([
                'status' => 'refunded',
                'meta' => json_encode(['refunded' => true, 'reseller_charge_reversed' => true, 'cashback_reversed' => true]),
            ]);
        };

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $fresh = $order->fresh();
        $this->assertSame('refunded', $fresh->status, 'the refund is not overwritten to active');
        $this->assertTrue((bool) ($fresh->meta['refunded'] ?? false));
        $this->assertTrue((bool) ($fresh->meta['reseller_charge_reversed'] ?? false));
        $this->assertTrue((bool) ($fresh->meta['cashback_reversed'] ?? false));
        // The service built for a refunded order is switched off, not handed over.
        $this->assertSame('disabled', Account::where('order_id', $order->id)->value('status'));
    }

    public function test_a_failed_build_does_not_wipe_the_flags_of_a_refund_that_landed_meanwhile(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->shop();
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7503]);
        $order = $this->paidOrder($tenant, $buyer, $plan, ['status' => 'paid']);
        $this->useAdapter($this->panelWithHook());

        self::$duringCreate = function () use ($order): void {
            Order::whereKey($order->id)->update([
                'status' => 'refunded',
                'meta' => json_encode(['refunded' => true, 'cashback_reversed' => true]),
            ]);
            throw new RuntimeException('panel timed out');
        };

        try {
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
            $this->fail('the panel error is re-thrown for the queue');
        } catch (RuntimeException $e) {
            $this->assertSame('panel timed out', $e->getMessage());
        }

        $fresh = $order->fresh();
        $this->assertSame('refunded', $fresh->status);
        $this->assertTrue((bool) ($fresh->meta['refunded'] ?? false));
        $this->assertTrue((bool) ($fresh->meta['cashback_reversed'] ?? false));
    }

    // ── 4. A reseller stock buy is refunded to the reseller's credit ─────────────────────────

    public function test_a_failed_reseller_stock_buy_is_refunded_to_the_resellers_credit(): void
    {
        Queue::fake();
        ['sub' => $sub, 'plan' => $plan, 'reseller' => $reseller, 'location' => $location] = $this->resellerShop();
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7600]);

        $order = app(ResellerPurchaseService::class)->buy($reseller, $sub, $customer, $plan, $location);
        $debited = (int) $reseller->fresh()->credit;
        $this->assertLessThan(500000, $debited);
        $order->update(['status' => 'failed']);

        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($order->fresh()));

        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'the reseller gets the stock price back');
        $this->assertSame(0, (int) $customer->fresh()->wallet_balance, 'not the end customer');
    }

    // ── 5. A local fault after the panel built the account ────────────────────────────────────

    public function test_a_local_fault_after_create_does_not_build_a_second_account_elsewhere(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $first] = $this->shop();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $second = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'NL',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$second->id => ['price_delta' => 0]]);

        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7700]);
        $order = $this->paidOrder($tenant, $buyer, $plan, ['status' => 'paid']);

        // The panel answers; writing the account row locally then fails — once.
        $failures = 1;
        Account::creating(function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new RuntimeException('deadlock writing accounts');
            }
        });

        Exceptions::fake();

        try {
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
            $this->fail('the local fault is re-thrown so the queue retries');
        } catch (Throwable $e) {
            $this->assertSame('deadlock writing accounts', $e->getMessage());
        }

        $this->assertCount(1, FakePanelAdapter::$createdSpecs, 'no second account was built on another panel');
        $recorded = $order->fresh()->meta['unrecorded_build'] ?? null;
        $this->assertSame($first->id, (int) ($recorded['location_id'] ?? 0), 'the orphan is written down');
        $this->assertNotEmpty($recorded['external_id'] ?? null);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'deadlock writing accounts');

        // The retry lands on the SAME panel — even when the least-loaded node has moved on meanwhile.
        $first->update(['sort_order' => 5]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $account = Account::where('order_id', $order->id)->firstOrFail();
        $this->assertSame($first->panel_id, (int) $account->panel_id);
        $this->assertSame($recorded['external_id'], $account->external_id);
        $this->assertSame('active', $order->fresh()->status);
        $this->assertNull($order->fresh()->meta['unrecorded_build'] ?? null, 'cleared once it is adopted');
    }

    // ── 6. A create whose answer was lost ──────────────────────────────────────────────────────

    /** @return array{0:Order,1:Location,2:Location} a paid order whose plan sells on two panels */
    private function twoPanelOrder(): array
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $first] = $this->shop();
        $panel2 = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $second = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel2->id, 'name' => 'NL',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$second->id => ['price_delta' => 0]]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7800]);

        return [$this->paidOrder($tenant, $buyer, $plan, ['status' => 'paid']), $first, $second];
    }

    private function runJob(Order $order): ?Throwable
    {
        try {
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    public function test_a_read_timeout_on_create_retries_the_same_panel_before_building_elsewhere(): void
    {
        [$order, $first] = $this->twoPanelOrder();
        FakePanelAdapter::$failPanelIds = [(int) $first->panel_id];
        FakePanelAdapter::$failMessage = 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received';

        $this->assertNotNull($this->runJob($order), 'thrown for the queue to retry');
        $this->assertCount(1, FakePanelAdapter::$createdSpecs, 'no second account built on the other panel');
        $this->assertSame($first->id, (int) ($order->fresh()->meta['ambiguous_build']['location_id'] ?? 0));

        // The retry: the panel answers this time — on the same panel, where `claim` would adopt.
        FakePanelAdapter::$failPanelIds = [];
        $this->assertNull($this->runJob($order));

        $account = Account::where('order_id', $order->id)->firstOrFail();
        $this->assertSame((int) $first->panel_id, (int) $account->panel_id);
        $this->assertNull($order->fresh()->meta['ambiguous_build'] ?? null, 'cleared once built');
    }

    public function test_a_second_lost_answer_falls_over_and_the_shop_is_told(): void
    {
        [$order, $first, $second] = $this->twoPanelOrder();
        FakePanelAdapter::$failPanelIds = [(int) $first->panel_id];
        FakePanelAdapter::$failMessage = 'cURL error 56: Recv failure: Connection reset by peer';
        $order->tenant->update(['bot_token' => '1:STALE']);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();

        try {
            $this->runJob($order);
            $this->assertNull($this->runJob($order), 'lost again: built on the other panel');
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $this->assertSame((int) $second->panel_id, (int) Account::where('order_id', $order->id)->value('panel_id'));
        $notices = array_map(fn ($r) => (string) (TelegramRequests::decode($r['request'])['text'] ?? ''), $bot->getRequestHistory());
        $this->assertNotEmpty(array_filter($notices, fn ($t) => str_contains($t, 'احتمال اکانت اضافه')), 'the shop is told to look');
        $this->assertNull($order->fresh()->meta['ambiguous_build'] ?? null);
    }

    /** What leaves «did the create land?» open, and what does not. */
    public function test_which_failures_may_have_landed(): void
    {
        $this->assertTrue(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('Marzban createAccount failed (HTTP 524)', 524)));
        $this->assertTrue(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('gateway timeout', 504)));
        $this->assertTrue(AbstractPanelAdapter::mayHaveLanded(new RuntimeException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received')));
        $this->assertTrue(AbstractPanelAdapter::mayHaveLanded(new RuntimeException('wrapped', 0, new RuntimeException('cURL error 52: Empty reply from server'))));

        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new RuntimeException('cURL error 28: Connection timed out after 5000 milliseconds')));
        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new RuntimeException('cURL error 7: Failed to connect: Connection refused')));
        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('bad gateway', 502)));
        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('origin down', 521)));
        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('login timed out', 504, login: true)));
        $this->assertFalse(AbstractPanelAdapter::mayHaveLanded(new PanelRequestFailed('User already exists', 409)));
    }

    public function test_a_refused_connection_still_falls_over_at_once(): void
    {
        [$order, $first, $second] = $this->twoPanelOrder();
        FakePanelAdapter::$failPanelIds = [(int) $first->panel_id];
        FakePanelAdapter::$failMessage = 'cURL error 7: Failed to connect to p.test port 80: Connection refused';

        $this->assertNull($this->runJob($order));

        $this->assertSame((int) $second->panel_id, (int) Account::where('order_id', $order->id)->value('panel_id'));
        $this->assertNull($order->fresh()->meta['ambiguous_build'] ?? null);
    }
}
