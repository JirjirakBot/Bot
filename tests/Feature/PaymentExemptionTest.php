<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\Exemptions;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «معافیت» — an admin (by default) or an exempted reseller taking their own purchase for free.
 *
 * What is pinned: the free option is offered only to the person it covers, is decided again on the
 * tap, and settles through the ordinary fulfilment at amount 0 with none of the money side effects —
 * no referral, no cashback, no reseller credit, no discount redemption, no revenue.
 */
class PaymentExemptionTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const SCOPED = 901;

    private const CUSTOMER = 7100;

    private const RESELLER = 7200;

    private Tenant $tenant;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);

        $this->tenant = Tenant::create([
            'slug' => 'exm', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:EXM', 'bot_username' => 'exmbot',
            'branding' => [
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['tickets']],
                'referral_reward' => 20000,
                'cashback_percent' => 10,
            ],
            'switches' => ['service_name' => false],
            // A card to pay into: card-to-card is only offered when the shop has an active card.
            'payment_config' => ['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'Shop']]]],
        ]);
        foreach ([self::OWNER => 'Owner', self::SCOPED => 'Scoped', self::CUSTOMER => 'Cust', self::RESELLER => 'Res'] as $id => $name) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function user(int $telegramId, ?Tenant $tenant = null): BotUser
    {
        return BotUser::where('tenant_id', ($tenant ?? $this->tenant)->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function node(?Tenant $tenant = null): Location
    {
        $tenant ??= $this->tenant;
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P'.random_int(1, 99999),
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        return Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function plan(array $attrs = [], ?Location $at = null, ?Tenant $tenant = null): Plan
    {
        $tenant ??= $this->tenant;
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Monthly',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => false,
        ], $attrs));
        if ($at) {
            $plan->locations()->sync([$at->id => ['price_delta' => 0]]);
        }

        return $plan;
    }

    private function order(BotUser $buyer, array $attrs = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $buyer->tenant_id, 'bot_user_id' => $buyer->id,
            'plan_id' => $this->plan([], null, Tenant::find($buyer->tenant_id))->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ], $attrs));
    }

    private function tap(string $data, int $from, ?Tenant $tenant = null): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant ?? $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 1, 'date' => time(),
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function keyboard(Order $order, ?Tenant $tenant = null): string
    {
        return json_encode(PaymentKeyboard::forOrder($tenant ?? $this->tenant, $order->id, 'menu:buy'), JSON_UNESCAPED_UNICODE);
    }

    private function reseller(array $attrs = []): Reseller
    {
        return Reseller::create(array_merge([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::RESELLER)->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
        ], $attrs));
    }

    // ── admins, by default ──────────────────────────────────────────────

    public function test_an_admin_is_exempt_from_everything_by_default(): void
    {
        $this->assertSame(array_keys(Exemptions::KINDS), Exemptions::forAdmin($this->tenant, self::OWNER));
        $this->assertSame(array_keys(Exemptions::KINDS), Exemptions::forAdmin($this->tenant, self::SCOPED), 'scopes narrow what an admin may MANAGE, not what they may take');
    }

    public function test_the_invoice_offers_the_free_option_to_an_admin_and_to_nobody_else(): void
    {
        $mine = $this->order($this->user(self::OWNER));
        $theirs = $this->order($this->user(self::CUSTOMER));

        $this->assertStringContainsString("payexempt:{$mine->id}", $this->keyboard($mine));
        $this->assertStringContainsString("pay:{$mine->id}:card", $this->keyboard($mine), 'an exempt admin may still choose to pay');
        $this->assertStringNotContainsString('payexempt:', $this->keyboard($theirs));
    }

    public function test_the_invoice_drawn_by_the_buy_flow_carries_the_free_option(): void
    {
        $node = $this->node();
        $plan = $this->plan([], $node);

        $out = $this->tap("buypp:{$node->panel_id}:{$plan->id}", self::OWNER);

        $order = Order::where('bot_user_id', $this->user(self::OWNER)->id)->firstOrFail();
        $this->assertStringContainsString("payexempt:{$order->id}", $out);
        $this->assertStringContainsString('دریافت رایگان (معاف)', $out);
    }

    public function test_the_free_option_settles_at_zero_with_none_of_the_money_side_effects(): void
    {
        $owner = $this->user(self::OWNER);
        $referrer = $this->user(self::CUSTOMER);
        $owner->update(['referrer_id' => $referrer->id]);

        // A code already reserved against this invoice — it must be handed back, not consumed.
        $code = DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'OFF10', 'type' => 'percent', 'value' => 10, 'max_uses' => 5, 'used_count' => 1]);
        $order = $this->order($owner, [
            'amount' => 180000, 'discount_code' => 'OFF10',
            'meta' => ['base_amount' => 200000, 'discount_id' => $code->id],
        ]);
        DB::table('discount_code_redemptions')->insert(['discount_code_id' => $code->id, 'bot_user_id' => $owner->id, 'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);

        $out = $this->tap("payexempt:{$order->id}", self::OWNER);

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertNull($order->discount_code);
        $this->assertSameIgnoringKeyOrder(['by' => self::OWNER, 'role' => 'admin', 'kind' => 'purchase', 'list_price' => 200000], array_intersect_key($order->meta['exempt'], array_flip(['by', 'role', 'kind', 'list_price'])));
        $this->assertStringContainsString('دریافت رایگان ثبت شد', $out);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        $this->assertSame(0, (int) $referrer->fresh()->wallet_balance, 'no referral reward on a free order');
        $this->assertSame(0, (int) $owner->fresh()->wallet_balance, 'no cashback on a free order');
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the discount slot went back');
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
        $this->assertSame(0, $order->payments()->where('status', 'confirmed')->count());

        $log = AuditLog::where('tenant_id', $this->tenant->id)->where('action', 'order.exempt')->firstOrFail();
        $this->assertSame(self::OWNER, (int) $log->actor_id);
        $this->assertSame($order->id, (int) $log->subject_id);
        $this->assertSame(200000, (int) $log->changes['list_price']);
    }

    public function test_the_order_is_really_built_by_the_ordinary_provisioning(): void
    {
        $node = $this->node();
        $plan = $this->plan([], $node);
        $order = $this->order($this->user(self::OWNER), ['plan_id' => $plan->id, 'meta' => ['location_id' => $node->id]]);

        $this->tap("payexempt:{$order->id}", self::OWNER);
        // The job the tap queued, run the way a worker runs it.
        app()->call([new ProvisionAccountJob($order->id), 'handle']);

        $this->assertSame('active', $order->fresh()->status);
        $this->assertTrue(Account::where('order_id', $order->id)->exists());
    }

    public function test_an_open_card_invoice_is_retired_so_it_cannot_pay_twice(): void
    {
        $order = $this->order($this->user(self::OWNER));
        $payment = $order->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 200000, 'currency' => 'IRT', 'status' => 'pending', 'expected_amount' => 200123]);

        $this->tap("payexempt:{$order->id}", self::OWNER);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->expected_amount);
    }

    // ── saved settings, and the re-check on the tap ─────────────────────

    public function test_a_saved_setting_without_purchase_hides_the_option_and_refuses_a_crafted_tap(): void
    {
        Exemptions::saveAdmin($this->tenant, self::OWNER, [Exemptions::RENEW]);
        $order = $this->order($this->user(self::OWNER));

        $this->assertStringNotContainsString('payexempt:', $this->keyboard($order));

        $out = $this->tap("payexempt:{$order->id}", self::OWNER);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(200000, (int) $order->fresh()->amount);
        $this->assertStringContainsString('معافیت شما برای این نوع خرید فعال نیست', $out);
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame(0, AuditLog::where('action', 'order.exempt')->count());
    }

    public function test_a_stale_button_drawn_before_the_exemption_was_removed_is_refused(): void
    {
        $order = $this->order($this->user(self::OWNER));
        $this->assertStringContainsString('payexempt:', $this->keyboard($order));

        Exemptions::saveAdmin($this->tenant, self::OWNER, []);
        $this->tap("payexempt:{$order->id}", self::OWNER);

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_customer_cannot_use_the_free_option(): void
    {
        $order = $this->order($this->user(self::CUSTOMER));

        $this->tap("payexempt:{$order->id}", self::CUSTOMER);

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_admins_free_button_tapped_by_someone_else_does_nothing(): void
    {
        $order = $this->order($this->user(self::OWNER));

        $out = $this->tap("payexempt:{$order->id}", self::CUSTOMER);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertStringContainsString('سفارش نامعتبر است', $out);
    }

    public function test_a_second_tap_on_a_settled_order_settles_nothing(): void
    {
        $order = $this->order($this->user(self::OWNER));

        $this->tap("payexempt:{$order->id}", self::OWNER);
        $this->tap("payexempt:{$order->id}", self::OWNER);

        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertSame(1, AuditLog::where('action', 'order.exempt')->count());
    }

    // ── the five kinds ──────────────────────────────────────────────────

    /** @return array<string, Order> one pending order of each payable kind, all the owner's */
    private function oneOfEach(): array
    {
        $owner = $this->user(self::OWNER);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id,
            'order_id' => $this->order($owner, ['status' => 'active'])->id,
            'panel_id' => $this->node()->panel_id, 'external_id' => 'u1', 'status' => 'active',
        ]);

        return [
            Exemptions::PURCHASE => $this->order($owner),
            Exemptions::DIGITAL => $this->order($owner, ['plan_id' => $this->plan(['is_manual' => true, 'name' => 'Spotify'])->id, 'meta' => ['manual' => true]]),
            Exemptions::RENEW => $this->order($owner, ['type' => 'renew', 'meta' => ['account_id' => $account->id]]),
            Exemptions::UPGRADE => $this->order($owner, ['type' => 'topup', 'plan_id' => null, 'amount' => 30000, 'meta' => ['account_id' => $account->id, 'add_gb' => 10]]),
        ];
    }

    public function test_orders_are_classified_into_the_kinds(): void
    {
        foreach ($this->oneOfEach() as $kind => $order) {
            $this->assertSame($kind, Exemptions::kindOf($order), $kind);
        }
        $owner = $this->user(self::OWNER);
        $this->assertSame(Exemptions::PURCHASE, Exemptions::kindOf($this->order($owner, ['plan_id' => null, 'meta' => ['custom' => true]])));
        $this->assertSame(Exemptions::UPGRADE, Exemptions::kindOf($this->order($owner, ['type' => 'migrate'])));
        $this->assertSame(Exemptions::UPGRADE, Exemptions::kindOf($this->order($owner, ['type' => 'topup', 'plan_id' => null, 'meta' => ['add_days' => 5]])));
        $this->assertNull(Exemptions::kindOf($this->order($owner, ['type' => 'topup', 'plan_id' => null, 'meta' => ['wallet_topup' => true]])), 'loading the wallet is never exempt');
        $this->assertNull(Exemptions::kindOf($this->order($owner, ['plan_id' => null, 'meta' => ['trial' => true]])));
    }

    public function test_each_kind_covers_its_own_orders_and_no_other(): void
    {
        $orders = $this->oneOfEach();

        foreach (array_keys($orders) as $granted) {
            Exemptions::saveAdmin($this->tenant, self::OWNER, [$granted]);
            foreach ($orders as $kind => $order) {
                $offered = str_contains($this->keyboard($order->fresh()), "payexempt:{$order->id}");
                $this->assertSame($kind === $granted, $offered, "granted {$granted}, order {$kind}");
            }
        }
    }

    public function test_every_kind_settles_free_through_its_own_fulfilment(): void
    {
        foreach ($this->oneOfEach() as $kind => $order) {
            $this->tap("payexempt:{$order->id}", self::OWNER);

            $order->refresh();
            $this->assertSame('paid', $order->status, $kind);
            $this->assertSame(0, (int) $order->amount, $kind);
            $this->assertSame($kind, $order->meta['exempt']['kind']);
            Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
        }

        // A renewal and an add-on are free EXTENSIONS, not deliveries — booked where their kind is.
        $this->assertSame(2, Order::where('tenant_id', $this->tenant->id)->freeExtensions()->count());
    }

    // ── trial caps ──────────────────────────────────────────────────────

    public function test_an_exempt_admin_takes_a_test_past_the_cap_and_a_customer_does_not(): void
    {
        $node = $this->node();
        $used = ['trials' => [['panel_id' => $node->panel_id, 'at' => now()->toIso8601String()]], 'trial_used' => true];
        $this->user(self::OWNER)->update(['meta' => $used]);
        $this->user(self::CUSTOMER)->update(['meta' => $used]);

        $this->tap("trialpanel:{$node->panel_id}", self::CUSTOMER);
        $this->assertSame(0, Order::where('meta->trial', true)->count(), 'the cap still applies to customers');

        $this->tap("trialpanel:{$node->panel_id}", self::OWNER);

        $trial = Order::where('meta->trial', true)->firstOrFail();
        $this->assertSame($this->user(self::OWNER)->id, (int) $trial->bot_user_id);
        $this->assertTrue((bool) $trial->meta['trial_exempt']);
        $this->assertSame(1, AuditLog::where('action', 'order.exempt_trial')->count());
    }

    public function test_an_admin_without_the_trial_exemption_is_held_to_the_cap(): void
    {
        $node = $this->node();
        Exemptions::saveAdmin($this->tenant, self::OWNER, [Exemptions::PURCHASE]);
        $this->user(self::OWNER)->update(['meta' => ['trials' => [['panel_id' => $node->panel_id, 'at' => now()->toIso8601String()]], 'trial_used' => true]]);

        $this->tap("trialpanel:{$node->panel_id}", self::OWNER);

        $this->assertSame(0, Order::where('meta->trial', true)->count());
    }

    public function test_the_trial_exemption_does_not_open_a_switched_off_trial(): void
    {
        $node = $this->node();
        $this->tenant->update(['switches' => ['service_name' => false, 'trial' => false]]);

        $this->tap("trialpanel:{$node->panel_id}", self::OWNER);

        $this->assertSame(0, Order::where('meta->trial', true)->count());
    }

    // ── resellers ───────────────────────────────────────────────────────

    public function test_a_reseller_is_not_exempt_by_default(): void
    {
        $this->reseller();
        $order = $this->order($this->user(self::RESELLER), ['amount' => 160000]);

        $this->assertSame([], Exemptions::forReseller(Reseller::firstOrFail()));
        $this->assertStringNotContainsString('payexempt:', $this->keyboard($order));
        $this->assertStringContainsString("pay:{$order->id}:rcredit", $this->keyboard($order));
    }

    public function test_an_exempt_reseller_buys_in_the_parent_bot_without_touching_their_credit(): void
    {
        $reseller = $this->reseller();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);
        $order = $this->order($this->user(self::RESELLER), ['amount' => 160000]);

        $this->assertStringContainsString("payexempt:{$order->id}", $this->keyboard($order));
        $this->tap("payexempt:{$order->id}", self::RESELLER);

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame('reseller', $order->meta['exempt']['role']);
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
        $this->assertSame(0, ResellerTransaction::count());
    }

    public function test_a_suspended_reseller_loses_the_exemption(): void
    {
        $reseller = $this->reseller(['status' => 'suspended']);
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);

        $this->assertNull(Exemptions::holder($this->tenant, $this->user(self::RESELLER)));
    }

    /** @return array{0: Tenant, 1: Reseller, 2: Plan, 3: Location} */
    private function resellerBot(): array
    {
        $reseller = $this->reseller();
        $sub = Tenant::create([
            'slug' => 'sub-exm', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id, 'currency' => 'IRT',
            'bot_token' => '2:SUB', 'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
            'switches' => ['service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res']);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
        $node = $this->node();
        $plan = $this->plan([], $node);

        return [$sub, $reseller, $plan, $node];
    }

    public function test_a_reseller_bots_admin_does_not_get_the_admin_default(): void
    {
        [$sub] = $this->resellerBot();

        $holder = Exemptions::holder($sub, $this->user(self::RESELLER, $sub));

        $this->assertSame('reseller', $holder['role']);
        $this->assertSame([], $holder['flags'], 'in a reseller bot the parent decides, and it has not');
        $this->assertNull(Exemptions::holder($sub, $this->user(self::CUSTOMER, $sub)));
    }

    public function test_an_unexempt_reseller_stock_buy_still_charges_credit_on_the_spot(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();

        $this->tap("rbuyplan:{$plan->id}", self::RESELLER, $sub);
        $out = $this->tap("rbuyloc:{$plan->id}:{$node->id}", self::RESELLER, $sub);

        $this->assertStringNotContainsString('rbuyfree:', $out);
        $this->assertSame(500000 - 160000, (int) $reseller->fresh()->credit);
    }

    public function test_an_exempt_reseller_takes_stock_free_in_their_own_bot(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);

        $choice = $this->tap("rbuyloc:{$plan->id}:{$node->id}", self::RESELLER, $sub);
        $this->assertStringContainsString("rbuyfree:{$plan->id}:{$node->id}", $choice);
        $this->assertStringContainsString("rbuypay:{$plan->id}:{$node->id}", $choice);
        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'asked, not charged');

        $this->tap("rbuyfree:{$plan->id}:{$node->id}", self::RESELLER, $sub);

        $order = Order::where('tenant_id', $sub->id)->firstOrFail();
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame(160000, (int) $order->meta['exempt']['list_price']);
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
        $this->assertSame(0, ResellerTransaction::count());
        $this->assertSame(1, AuditLog::where('tenant_id', $sub->id)->where('action', 'order.exempt')->count());
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        // …and the stuck-order sweep's markPaid() retry must not bill it behind the exemption's back.
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    public function test_a_crafted_free_stock_tap_without_the_exemption_is_refused(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();

        $this->tap("rbuyfree:{$plan->id}:{$node->id}", self::RESELLER, $sub);

        $this->assertSame(0, Order::where('tenant_id', $sub->id)->count());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    public function test_an_exempt_sale_in_a_reseller_bot_is_never_billed_wholesale(): void
    {
        [$sub, $reseller, $plan] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);
        $order = $this->order($this->user(self::RESELLER, $sub), ['plan_id' => $plan->id]);

        $this->tap("payexempt:{$order->id}", self::RESELLER, $sub);

        $this->assertSame('paid', $order->fresh()->status);
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    // ── the panel: draft, save, discard ─────────────────────────────────

    public function test_toggling_edits_a_draft_that_only_save_persists(): void
    {
        $this->tap('admexm:'.self::SCOPED, self::OWNER);
        $out = $this->tap('admexmt:'.self::SCOPED.':purchase', self::OWNER);

        $this->assertContains(Exemptions::PURCHASE, Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED), 'a tap is not a save');
        $this->assertStringContainsString('تغییرات ذخیره‌نشده', $out);
        $this->assertStringContainsString('❌ معافیت از پرداخت خرید', $out);

        $this->tap('admexms:'.self::SCOPED, self::OWNER);

        $saved = Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED);
        $this->assertNotContains(Exemptions::PURCHASE, $saved);
        $this->assertContains(Exemptions::RENEW, $saved);
        $this->assertSame(1, AuditLog::where('action', 'admins.exemptions')->count());
    }

    public function test_leaving_without_saving_discards_the_draft(): void
    {
        $this->tap('admexm:'.self::SCOPED, self::OWNER);
        $this->tap('admexmt:'.self::SCOPED.':purchase', self::OWNER);

        // Back in later: the panel starts again from what is saved.
        $out = $this->tap('admexm:'.self::SCOPED, self::OWNER);
        $this->assertStringNotContainsString('تغییرات ذخیره‌نشده', $out);
        $this->assertStringContainsString('✅ معافیت از پرداخت خرید', $out);

        $this->tap('admexms:'.self::SCOPED, self::OWNER);
        $this->assertContains(Exemptions::PURCHASE, Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED));
    }

    public function test_reset_returns_an_admin_to_the_default(): void
    {
        Exemptions::saveAdmin($this->tenant, self::SCOPED, []);

        $this->tap('admexmd:'.self::SCOPED, self::OWNER);

        $this->assertFalse(Exemptions::adminCustomised($this->tenant->fresh(), self::SCOPED));
        $this->assertSame(array_keys(Exemptions::KINDS), Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED));
    }

    public function test_the_scopes_screen_links_to_the_exemption_panel(): void
    {
        $out = $this->tap('admscopes:'.self::SCOPED, self::OWNER);

        $this->assertStringContainsString('admexm:'.self::SCOPED, $out);
    }

    public function test_removing_an_admin_forgets_their_exemptions(): void
    {
        Exemptions::saveAdmin($this->tenant, self::SCOPED, []);

        $this->tap('admdel:'.self::SCOPED, self::OWNER);

        $this->assertArrayNotHasKey((string) self::SCOPED, $this->tenant->fresh()->branding['admin_exemptions'] ?? []);
    }

    // ── who may edit ────────────────────────────────────────────────────

    public function test_an_admin_without_admin_management_cannot_edit_anyones_exemptions(): void
    {
        Exemptions::saveAdmin($this->tenant, self::OWNER, [Exemptions::RENEW]);

        $this->tap('admexm:'.self::OWNER, self::SCOPED);
        $this->tap('admexmt:'.self::OWNER.':purchase', self::SCOPED);
        $this->tap('admexms:'.self::OWNER, self::SCOPED);
        $this->tap('admexmd:'.self::OWNER, self::SCOPED);

        $this->assertSame([Exemptions::RENEW], Exemptions::forAdmin($this->tenant->fresh(), self::OWNER));
    }

    public function test_an_admin_without_admin_management_cannot_grant_themselves(): void
    {
        Exemptions::saveAdmin($this->tenant, self::SCOPED, []);

        $this->tap('admexm:'.self::SCOPED, self::SCOPED);
        $this->tap('admexmt:'.self::SCOPED.':purchase', self::SCOPED);
        $this->tap('admexms:'.self::SCOPED, self::SCOPED);
        $this->tap('admexmd:'.self::SCOPED, self::SCOPED);

        $this->assertSame([], Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED));
    }

    public function test_reseller_exemptions_need_the_reseller_management_scope(): void
    {
        $reseller = $this->reseller();

        $this->tap("resexm:{$reseller->id}", self::SCOPED);
        $this->tap("resexmt:{$reseller->id}:purchase", self::SCOPED);
        $this->tap("resexms:{$reseller->id}", self::SCOPED);
        $this->assertSame([], Exemptions::forReseller($reseller->fresh()));

        $this->tap("resexm:{$reseller->id}", self::OWNER);
        $this->tap("resexmt:{$reseller->id}:purchase", self::OWNER);
        $this->tap("resexms:{$reseller->id}", self::OWNER);
        $this->assertSame([Exemptions::PURCHASE], Exemptions::forReseller($reseller->fresh()));
        $this->assertSame(1, AuditLog::where('action', 'reseller.exemptions')->count());
    }

    public function test_a_reseller_cannot_edit_exemptions_from_their_own_bot(): void
    {
        [$sub] = $this->resellerBot();

        $this->tap('admexm:'.self::RESELLER, self::RESELLER, $sub);
        $this->tap('admexmt:'.self::RESELLER.':purchase', self::RESELLER, $sub);
        $this->tap('admexms:'.self::RESELLER, self::RESELLER, $sub);

        $this->assertArrayNotHasKey('admin_exemptions', $sub->fresh()->branding ?? []);
    }

    // ── tenancy ─────────────────────────────────────────────────────────

    public function test_exemptions_do_not_cross_shops(): void
    {
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '3:OTH', 'branding' => ['name' => 'Other', 'admin_ids' => [555]],
            'switches' => ['service_name' => false],
        ]);
        // The same person, a customer over there.
        $there = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $order = $this->order($there);

        $this->assertNull(Exemptions::holder($other, $there));
        $this->assertStringNotContainsString('payexempt:', $this->keyboard($order, $other));
        $this->tap("payexempt:{$order->id}", self::OWNER, $other);
        $this->assertSame('pending', $order->fresh()->status);

        // …and this shop's order is not reachable through the other bot.
        $mine = $this->order($this->user(self::OWNER));
        $this->tap("payexempt:{$mine->id}", self::OWNER, $other);
        $this->assertSame('pending', $mine->fresh()->status);

        // A reseller of another shop is not found here.
        $foreign = Reseller::create(['parent_tenant_id' => $other->id, 'bot_user_id' => $there->id, 'status' => 'active', 'tier' => 'normal']);
        $this->tap("resexm:{$foreign->id}", self::OWNER);
        $this->tap("resexmt:{$foreign->id}:purchase", self::OWNER);
        $this->tap("resexms:{$foreign->id}", self::OWNER);
        $this->assertSame([], Exemptions::forReseller($foreign->fresh()));
    }

    // ── what the books say ──────────────────────────────────────────────

    public function test_an_exempt_order_is_not_revenue_but_is_a_free_delivery(): void
    {
        $order = $this->order($this->user(self::OWNER));
        $this->tap("payexempt:{$order->id}", self::OWNER);

        $this->assertSame(0, Order::where('tenant_id', $this->tenant->id)->sales()->count());
        $this->assertSame(0, (int) Order::where('tenant_id', $this->tenant->id)->sales()->sum('amount'));
        $this->assertSame(0, (int) Payment::where('tenant_id', $this->tenant->id)->where('status', 'confirmed')->sum('amount'));
        $this->assertSame(1, Order::where('tenant_id', $this->tenant->id)->freeFulfilments()->count());
    }

    public function test_the_exempt_list_shows_who_took_what_for_how_much(): void
    {
        $order = $this->order($this->user(self::OWNER));
        $this->tap("payexempt:{$order->id}", self::OWNER);

        $out = $this->tap('exmlog:0', self::OWNER);

        $this->assertStringContainsString($order->fresh()->tracking_number, $out);
        $this->assertStringContainsString('200,000', $out);
        $this->assertStringContainsString('('.self::OWNER.')', $out);

        $this->assertStringContainsString('exmlog:0', $this->tap('admin:admins', self::OWNER), 'reachable from the admin team screen');
        $this->assertStringNotContainsString($order->fresh()->tracking_number, $this->tap('exmlog:0', self::CUSTOMER));
    }

    // ── auto-renew keeps charging ───────────────────────────────────────

    public function test_auto_renew_still_charges_an_exempt_admins_wallet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', config('app.timezone')));
        $owner = $this->user(self::OWNER);
        $node = $this->node();
        $plan = $this->plan(['price_retail' => 1000], $node);
        $bought = $this->order($owner, ['plan_id' => $plan->id, 'status' => 'active', 'amount' => 1000, 'meta' => ['location_id' => $node->id]]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'order_id' => $bought->id,
            'panel_id' => $node->panel_id, 'external_id' => 'u'.$bought->id, 'status' => 'active',
            'data_limit_gb' => 5, 'expires_at' => now()->addHours(20),
            'meta' => ['auto_renew' => true, 'auto_renew_notified_for' => now()->addHours(20)->toIso8601String()],
        ]);
        app(WalletService::class)->credit($owner, 50000, 'topup');

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $renewal = Order::where('type', 'renew')->where('meta->account_id', $account->id)->first();
        $this->assertNotNull($renewal, 'auto-renew ran');
        $this->assertSame(1000, (int) $renewal->amount, 'an unattended renewal is never taken free');
        // 1,000 debited, then the shop's own 10% purchase cashback — an ordinary paid renewal.
        $this->assertSame(50000 - 1000 + 100, (int) $owner->fresh()->wallet_balance);
    }

    // ── second review: money that already moved, stale taps, crafted ids ─

    public function test_a_card_receipt_under_review_blocks_the_free_option_until_it_is_decided(): void
    {
        $order = $this->order($this->user(self::OWNER));
        // The buyer transferred and filed the receipt; it waits in the admins' review queue.
        $payment = $order->payments()->create([
            'tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 200000, 'currency' => 'IRT',
            'status' => 'pending', 'expected_amount' => 200123, 'receipt_path' => 'file-id-1',
        ]);

        $out = $this->tap("payexempt:{$order->id}", self::OWNER);

        $this->assertSame('pending', $order->fresh()->status, 'a transfer on record is not thrown away');
        $this->assertSame('pending', $payment->fresh()->status, 'the receipt stays in the review queue');
        $this->assertSame(200123, (int) $payment->fresh()->expected_amount);
        $this->assertStringContainsString('در حال بررسی است', $out);
        Queue::assertNotPushed(ProvisionAccountJob::class);

        // Rejected, the free option is there again.
        $payment->update(['status' => 'failed']);
        $this->tap("payexempt:{$order->id}", self::OWNER);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_an_admin_removed_from_the_team_cannot_use_an_old_free_button(): void
    {
        $order = $this->order($this->user(self::SCOPED));
        $this->assertStringContainsString("payexempt:{$order->id}", $this->keyboard($order));

        $branding = $this->tenant->branding;
        $branding['admin_ids'] = [self::OWNER];
        $this->tenant->update(['branding' => $branding]);

        $out = $this->tap("payexempt:{$order->id}", self::SCOPED);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(200000, (int) $order->fresh()->amount);
        $this->assertStringContainsString('معافیت', $out);
        $this->assertStringNotContainsString('payexempt:', $this->keyboard($order->fresh()));
    }

    public function test_the_free_option_refuses_an_order_that_is_no_longer_pending(): void
    {
        $owner = $this->user(self::OWNER);
        foreach (['canceled', 'failed', 'paid', 'provisioning', 'active', 'refunded'] as $status) {
            $order = $this->order($owner, ['status' => $status]);

            $this->tap("payexempt:{$order->id}", self::OWNER);

            $this->assertSame($status, $order->fresh()->status, $status);
            $this->assertSame(200000, (int) $order->fresh()->amount, $status);
        }
        Queue::assertNotPushed(ProvisionAccountJob::class);
        $this->assertSame(0, AuditLog::where('action', 'order.exempt')->count());
    }

    public function test_a_gateway_confirmation_arriving_after_the_free_option_pays_nothing_twice(): void
    {
        $owner = $this->user(self::OWNER);
        $order = $this->order($owner);
        $gateway = $order->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'gateway', 'amount' => 200000, 'currency' => 'IRT', 'status' => 'pending']);

        $this->tap("payexempt:{$order->id}", self::OWNER);
        $this->assertSame('failed', $gateway->fresh()->status);

        // The bank's callback lands late: the retired invoice cannot be claimed…
        $decision = app(PaymentReviewService::class)->approve($gateway->fresh(), null, 'gateway');
        $this->assertFalse($decision['processed']);
        // …and a stray markPaid (the stuck-order sweep) settles nothing a second time.
        app(OrderService::class)->markPaid($order->fresh());

        $order->refresh();
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame(0, $order->payments()->where('status', 'confirmed')->count());
        $this->assertSame(0, (int) $owner->fresh()->wallet_balance, 'no cashback, no wallet credit');
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_hybrid_top_up_paid_after_the_free_option_stays_in_the_wallet(): void
    {
        $owner = $this->user(self::OWNER);
        $order = $this->order($owner);
        $topup = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id],
        ]);
        $order->update(['meta' => ['hybrid_topup_order' => $topup->id]]);

        $this->tap("payexempt:{$order->id}", self::OWNER);

        // The top-up's own card transfer is confirmed afterwards — money that really arrived.
        $topup->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 50000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now()]);
        app(OrderService::class)->markPaid($topup->fresh());

        $this->assertSame(50000, (int) $owner->fresh()->wallet_balance, 'the transfer is kept as wallet credit');
        $this->assertSame(0, $order->fresh()->payments()->where('rail', 'wallet')->count(), 'the free order is not paid for again');
        $this->assertSame(0, (int) $order->fresh()->amount);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_refunding_a_free_order_pays_nothing_back(): void
    {
        $owner = $this->user(self::OWNER);
        $order = $this->order($owner, ['meta' => ['base_amount' => 200000]]);
        $this->tap("payexempt:{$order->id}", self::OWNER);

        $result = app(RefundService::class)->refund($order->fresh(), false, self::OWNER);

        $this->assertSame(0, $result['amount']);
        $this->assertSame(0, (int) $owner->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $owner->id)->count());
    }

    public function test_the_phone_gate_still_applies_to_an_exempt_admins_test(): void
    {
        $node = $this->node();
        $this->tenant->update(['switches' => ['service_name' => false, 'require_phone' => true]]);

        $this->tap("trialpanel:{$node->panel_id}", self::OWNER);

        $this->assertSame(0, Order::where('meta->trial', true)->count());
    }

    public function test_an_admin_of_the_parent_shop_is_not_exempt_inside_a_resellers_bot(): void
    {
        [$sub, $reseller] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);
        $there = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $order = $this->order($there);

        $this->assertNull(Exemptions::holder($sub, $there));
        $this->assertStringNotContainsString('payexempt:', $this->keyboard($order, $sub));
        $this->tap("payexempt:{$order->id}", self::OWNER, $sub);
        $this->assertSame('pending', $order->fresh()->status);
    }

    /** @return array<string, array{0: string}> */
    public static function unstockable(): array
    {
        return [
            'a switched-off plan' => ['inactive'],
            'a plan hidden from resellers' => ['hidden'],
            'a digital product' => ['manual'],
            'a server that is not the plan\'s' => ['foreign_location'],
            'a server hidden from this reseller' => ['hidden_panel'],
            'a disabled server' => ['disabled_panel'],
        ];
    }

    #[DataProvider('unstockable')]
    public function test_a_crafted_stock_tap_cannot_reach_what_the_lists_hide(string $case): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);

        match ($case) {
            'inactive' => $plan->update(['is_active' => false]),
            'hidden' => $plan->update(['visibility' => 'hidden']),
            'manual' => $plan->update(['is_manual' => true]),
            'foreign_location' => $node = $this->node(),
            'hidden_panel' => $reseller->update(['limits' => ['hidden_panels' => [$node->panel_id]]]),
            'disabled_panel' => Panel::whereKey($node->panel_id)->update(['status' => 'disabled']),
        };

        foreach (['rbuyfree', 'rbuypay', 'rbuyloc'] as $action) {
            $out = $this->tap("{$action}:{$plan->id}:{$node->id}", self::RESELLER, $sub);
            $this->assertStringContainsString('انتخاب نامعتبر', $out, "{$case} via {$action}");
        }

        $this->assertSame(0, Order::where('tenant_id', $sub->id)->count(), $case);
        $this->assertSame(500000, (int) $reseller->fresh()->credit, $case);
    }

    public function test_the_mini_app_never_settles_an_order_for_free(): void
    {
        $owner = $this->user(self::OWNER);
        app(WalletService::class)->credit($owner, 500000, 'topup');
        $node = $this->node();
        $plan = $this->plan([], $node);

        $this->postJson("/app/{$this->tenant->slug}/api/buy", [
            'initData' => $this->miniAppInitData(self::OWNER), 'plan' => $plan->id,
            // Nothing the web app sends can ask for the exemption.
            'exempt' => true, 'rail' => 'exempt', 'free' => 1,
        ])->assertOk();

        $order = Order::where('bot_user_id', $owner->id)->firstOrFail();
        $this->assertSame(200000, (int) $order->amount);
        $this->assertArrayNotHasKey('exempt_free', $order->meta ?? []);
        // Paid from the wallet, as always — 200,000 debited, then the shop's own 10% cashback.
        $this->assertSame(500000 - 200000 + 20000, (int) $owner->fresh()->wallet_balance);
    }

    // ── second-review fixtures ──────────────────────────────────────────

    /** Everything the faked bot sent, decoded, one request per line. */
    private function sentTexts(): string
    {
        $out = '';
        foreach ($this->fake->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function miniAppInitData(int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', (string) $this->tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }
}
