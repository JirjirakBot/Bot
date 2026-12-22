<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\DiscountEntryScreen;
use App\Bot\Screens\ImportServiceScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PaymentCashbackRule;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Services\OrderService;
use App\Support\BotText;
use App\Support\ConfigDelivery;
use App\Support\OrderPricing;
use App\Support\Phone;
use App\Support\PremiumEmoji;
use App\Support\TelegramWebAppAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

class CodesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function seedWorld(): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'bot_token' => null, 'branding' => ['referral_reward' => 20000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return compact('tenant', 'plan', 'location');
    }

    public function test_discount_is_recorded_once_on_payment(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1, 'wallet_balance' => 0]);

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'SAVE20', 'type' => 'percent', 'value' => 20,
            'is_active' => true, 'used_count' => 0, 'max_uses' => 100, 'per_user_limit' => 1,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->update(['discount_code' => 'SAVE20']);

        app(OrderService::class)->markPaid($order);

        $this->assertSame(1, $code->fresh()->used_count);
        $this->assertSame(1, DB::table('discount_code_redemptions')
            ->where('discount_code_id', $code->id)->where('bot_user_id', $user->id)->count());

        // Idempotent: re-running markPaid must not double-count the same order.
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(1, $code->fresh()->used_count);
    }

    public function test_a_reused_code_name_records_its_use_on_the_new_code(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 1, 'wallet_balance' => 0]);

        $old = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'AGAIN', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'used_count' => 0, 'per_user_limit' => 1,
        ]);
        $first = app(OrderService::class)->createNew($user, $plan, $location);
        $first->update(['discount_code' => 'AGAIN']);
        app(OrderService::class)->markPaid($first);
        $old->update(['is_active' => false, 'archived_at' => now()]);

        $new = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'AGAIN', 'type' => 'percent', 'value' => 30,
            'is_active' => true, 'used_count' => 0, 'per_user_limit' => 1,
        ]);
        $second = app(OrderService::class)->createNew($user, $plan, $location);
        $second->update(['discount_code' => 'AGAIN']);
        app(OrderService::class)->markPaid($second);

        $this->assertSame(1, $old->fresh()->used_count, 'the old code keeps its own history');
        $this->assertSame(1, $new->fresh()->used_count);
        $this->assertSame([$first->id], DB::table('discount_code_redemptions')->where('discount_code_id', $old->id)->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([$second->id], DB::table('discount_code_redemptions')->where('discount_code_id', $new->id)->pluck('order_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_referrer_is_rewarded_once_on_first_paid_order(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 10, 'wallet_balance' => 0]);
        $referred = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 11, 'wallet_balance' => 0,
            'referrer_id' => $referrer->id,
        ]);

        $first = app(OrderService::class)->createNew($referred, $plan, $location);
        app(OrderService::class)->markPaid($first);
        $this->assertSame(20000, $referrer->fresh()->wallet_balance);

        // Second purchase must NOT reward again.
        $second = app(OrderService::class)->createNew($referred, $plan, $location);
        app(OrderService::class)->markPaid($second);
        $this->assertSame(20000, $referrer->fresh()->wallet_balance);
    }

    public function test_referral_min_purchase_blocks_commission_below_threshold(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        // Require a 300k first purchase for commission; the plan costs 200k → below threshold.
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['referral_min_purchase' => 300000])]);

        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 40, 'wallet_balance' => 0]);
        $referred = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 41, 'wallet_balance' => 0,
            'referrer_id' => $referrer->id,
        ]);

        $order = app(OrderService::class)->createNew($referred, $plan, $location);
        app(OrderService::class)->markPaid($order);
        $this->assertSame(0, $referrer->fresh()->wallet_balance, 'a purchase below the minimum earns no commission');

        // Lowering the minimum below the price lets the NEXT first-buyer earn it.
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['referral_min_purchase' => 100000])]);
        $referred2 = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 42, 'wallet_balance' => 0,
            'referrer_id' => $referrer->id,
        ]);
        $order2 = app(OrderService::class)->createNew($referred2, $plan, $location);
        app(OrderService::class)->markPaid($order2);
        $this->assertSame(20000, $referrer->fresh()->wallet_balance, 'a purchase above the minimum earns the commission');
    }

    public function test_bot_text_cms_override_default_and_miniapp_merge(): void
    {
        ['tenant' => $tenant] = $this->seedWorld();

        // Default (unchanged) when no override.
        $this->assertSame("🛒 خرید سرویس\n━━━━━━━━━━━━━━\nسرور موردنظر خود را انتخاب کنید:", BotText::get($tenant, 'buy_intro'));

        // Override + {token} interpolation.
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['texts' => ['welcome' => 'درود {name}']])]);
        $this->assertSame('درود Acme', BotText::get($tenant->fresh(), 'welcome', ['name' => 'Acme']));

        // Legacy welcome_text is honoured as the welcome default when no CMS override exists.
        $t2 = Tenant::create(['slug' => 'legacy', 'name' => 'Legacy', 'type' => 'seller', 'currency' => 'IRT', 'branding' => ['welcome_text' => 'قدیمی {name}']]);
        $this->assertSame('قدیمی Bob', BotText::get($t2, 'welcome', ['name' => 'Bob']));

        // Mini-app texts: override one, others fall back to defaults.
        $tenant->update(['branding' => array_merge($tenant->fresh()->branding, ['miniapp_texts' => ['greeting' => 'Hi {name}']])]);
        $mt = BotText::miniappTexts($tenant->fresh());
        $this->assertSame('Hi {name}', $mt['greeting']);
        $this->assertSame(BotText::MINIAPP['buy_secure'][1], $mt['buy_secure']);

        // Premium emoji: recognised as markup, and reduced to its fallback glyph by default.
        $this->assertFalse(PremiumEmoji::has('سلام'));
        $this->assertTrue(PremiumEmoji::has('سلام <tg-emoji emoji-id="5">✨</tg-emoji>'));
        // Falling back is the DEFAULT, because a bot without a Fragment username cannot send one.
        $this->assertSame('سلام ✨', PremiumEmoji::strip('سلام <tg-emoji emoji-id="5">✨</tg-emoji>'));
    }

    public function test_ticket_threading_and_read_receipts(): void
    {
        ['tenant' => $tenant] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 90, 'wallet_balance' => 0]);
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'subject' => 'help', 'status' => 'open', 'last_message_at' => now(),
        ]);

        $ticket->post('user', 'first message');
        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame('open', $ticket->fresh()->status);

        // An admin reply keeps the ticket threaded (pending, NOT auto-closed) and starts unread.
        $ticket->post('admin', 'a reply');
        $this->assertSame('pending', $ticket->fresh()->status);
        $adminMsg = $ticket->messages()->where('sender', 'admin')->first();
        $this->assertNull($adminMsg->read_at);

        // The user reading the thread stamps the admin message read → double-tick.
        $ticket->markReadBy('user');
        $this->assertNotNull($adminMsg->fresh()->read_at);

        // A fresh user reply re-opens a closed ticket.
        $ticket->update(['status' => 'closed']);
        $ticket->post('user', 'reopen please');
        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame(3, $ticket->messages()->count());
    }

    public function test_config_delivery_mode_honors_per_panel_override(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['delivery_mode' => 'both'])]);
        $panel = Panel::where('tenant_id', $tenant->id)->first();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 50, 'wallet_balance' => 0]);
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);

        // No override → tenant default (both).
        $this->assertSame('both', ConfigDelivery::mode($account));

        // Override: sub off, config on → configs only.
        $panel->update(['meta' => ['send_sub' => false, 'send_config' => true]]);
        $this->assertSame('configs', ConfigDelivery::mode($account->fresh()));

        // Override: sub on, config off → sublink only.
        $panel->update(['meta' => ['send_sub' => true, 'send_config' => false]]);
        $this->assertSame('sublink', ConfigDelivery::mode($account->fresh()));
    }

    public function test_markpaid_is_idempotent_across_repeated_calls(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 30, 'wallet_balance' => 0]);
        $referred = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 31, 'wallet_balance' => 0,
            'referrer_id' => $referrer->id,
        ]);

        $order = app(OrderService::class)->createNew($referred, $plan, $location);

        // Simulate a replayed/duplicated confirmation: markPaid three times on one order.
        app(OrderService::class)->markPaid($order);
        app(OrderService::class)->markPaid($order->fresh());
        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame(20000, $referrer->fresh()->wallet_balance, 'referrer rewarded exactly once');
        $this->assertSame(1, Account::where('order_id', $order->id)->count(), 'provisioned exactly once');
    }

    public function test_reseller_subtenant_sale_debits_reseller_credit(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();

        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub Bot', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 77, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'discount_percent' => 25, 'credit' => 500000,
        ]);

        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 78, 'wallet_balance' => 0]);
        $order = app(OrderService::class)->createNew($customer, $plan, $location); // retail 200000

        app(OrderService::class)->markPaid($order);

        // reseller cost = 200000 * (1 - 0.25) = 150000; credit 500000 - 150000 = 350000
        $this->assertSame(350000, (int) $reseller->fresh()->credit);
        $this->assertTrue((bool) ($order->fresh()->meta['reseller_charged'] ?? false));

        // The sale wrote a ledger entry with the running balance (before → after).
        $tx = ResellerTransaction::where('reseller_id', $reseller->id)->latest('id')->first();
        $this->assertNotNull($tx, 'a credit-ledger row is written on a sub-bot sale');
        $this->assertSame(-150000, (int) $tx->amount);
        $this->assertSame('purchase', $tx->type);
        $this->assertSame(350000, (int) $tx->balance_after);
        $this->assertSame(500000, $tx->balanceBefore());

        // Idempotent: re-confirming must not double-charge (nor double-log).
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(350000, (int) $reseller->fresh()->credit);
        $this->assertSame(1, ResellerTransaction::where('reseller_id', $reseller->id)->count());
    }

    /**
     * A node change is not a sale. The migrate order carries the account's plan_id only so
     * provisioning knows what to rebuild, so billing it charged the reseller a whole second plan
     * for a change that is normally free — and, because a free change skips the point-of-sale
     * guard entirely, could push them past their floor and auto-suspend their shop.
     */
    public function test_a_node_change_does_not_bill_the_reseller_a_second_plan(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $sub = Tenant::create([
            'slug' => 'sub-migrate', 'name' => 'Sub Bot', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 93, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'discount_percent' => 25, 'credit' => 500000,
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 94, 'wallet_balance' => 0]);

        $sale = app(OrderService::class)->createNew($customer, $plan, $location);
        app(OrderService::class)->markPaid($sale);
        $this->assertSame(350000, (int) $reseller->fresh()->credit, 'the sale itself bills normally');

        // Free node change on the service that sale produced.
        $account = Account::where('order_id', $sale->id)->firstOrFail();
        $migrate = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $location->id, 'migrate' => true],
        ]);
        app(OrderService::class)->markPaid($migrate);

        $this->assertSame(350000, (int) $reseller->fresh()->credit, 'a node change bills nothing');
        $this->assertFalse((bool) ($migrate->fresh()->meta['reseller_charged'] ?? false));
        $this->assertSame(1, ResellerTransaction::where('reseller_id', $reseller->id)->count());
    }

    public function test_undoing_a_subtenant_sale_gives_the_reseller_its_cost_back(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $sub = Tenant::create([
            'slug' => 'sub-rev', 'name' => 'Sub Bot', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 91, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'discount_percent' => 25, 'credit' => 500000,
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 92, 'wallet_balance' => 0]);

        $order = app(OrderService::class)->createNew($customer, $plan, $location);
        app(OrderService::class)->markPaid($order);
        $this->assertSame(350000, (int) $reseller->fresh()->credit);

        // Refunding the customer must not leave the reseller paying for the order.
        app(OrderService::class)->reverseResellerCharge($order->fresh());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);

        // Idempotent — a second refund path (auto + admin) must not credit twice.
        app(OrderService::class)->reverseResellerCharge($order->fresh());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);

        $tx = ResellerTransaction::where('reseller_id', $reseller->id)->latest('id')->first();
        $this->assertSame('refund', $tx->type);
        $this->assertSame(150000, (int) $tx->amount);
    }

    public function test_normal_reseller_is_suspended_when_credit_would_go_negative(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $sub = Tenant::create([
            'slug' => 'sub-n', 'name' => 'Sub', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 771, 'wallet_balance' => 0]);
        // Normal (N) reseller: floor is 0. Cost will be 150000 but credit is only 100000.
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'normal', 'discount_percent' => 25, 'credit' => 100000,
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 781, 'wallet_balance' => 0]);
        $order = app(OrderService::class)->createNew($customer, $plan, $location);

        app(OrderService::class)->markPaid($order);

        $reseller->refresh();
        $this->assertSame(-50000, (int) $reseller->credit);        // 100000 - 150000
        $this->assertSame('suspended', $reseller->status);          // breached floor 0 → suspended
    }

    public function test_advanced_reseller_may_go_negative_within_ceiling(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $sub = Tenant::create([
            'slug' => 'sub-n2', 'name' => 'Sub2', 'type' => 'reseller',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => null,
        ]);
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 772, 'wallet_balance' => 0]);
        // Advanced (N2): ceiling 200000 → floor -200000. Cost 150000, credit 0 → -150000 is allowed.
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => 'advanced', 'credit_ceiling' => 200000,
            'discount_percent' => 25, 'credit' => 0,
        ]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 782, 'wallet_balance' => 0]);
        $order = app(OrderService::class)->createNew($customer, $plan, $location);

        app(OrderService::class)->markPaid($order);

        $reseller->refresh();
        $this->assertSame(-150000, (int) $reseller->credit);        // within the -200000 floor
        $this->assertSame('active', $reseller->status);             // still active
    }

    public function test_referral_percent_rewards_a_share_of_the_first_purchase(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['referral_percent' => 10])]);
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 30, 'wallet_balance' => 0]);
        $referred = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 31, 'wallet_balance' => 0, 'referrer_id' => $referrer->id]);

        $order = app(OrderService::class)->createNew($referred, $plan, $location); // amount 200000
        app(OrderService::class)->markPaid($order);

        // 10% of 200000 = 20000, not the flat default.
        $this->assertSame(20000, $referrer->fresh()->wallet_balance);
    }

    public function test_telegram_webapp_initdata_validation(): void
    {
        $token = '123456:ABC-TEST-TOKEN';
        $sign = function (array $params) use ($token) {
            ksort($params);
            $dcs = implode("\n", array_map(fn ($k) => "{$k}={$params[$k]}", array_keys($params)));
            $secret = hash_hmac('sha256', $token, 'WebAppData', true);

            return http_build_query(array_merge($params, ['hash' => hash_hmac('sha256', $dcs, $secret)]));
        };

        $good = $sign(['auth_date' => (string) time(), 'query_id' => 'q1', 'user' => json_encode(['id' => 555, 'first_name' => 'Ali'])]);
        $res = TelegramWebAppAuth::validate($good, $token);
        $this->assertNotNull($res);
        $this->assertSame(555, $res['user']['id']);

        // Tampered data / wrong token / stale auth_date are all rejected.
        $this->assertNull(TelegramWebAppAuth::validate($good.'ff', $token));
        $this->assertNull(TelegramWebAppAuth::validate($good, 'other:token'));
        $stale = $sign(['auth_date' => (string) (time() - 999999), 'user' => json_encode(['id' => 1])]);
        $this->assertNull(TelegramWebAppAuth::validate($stale, $token));

        // Current Telegram initData includes a `signature` field that IS part of the hashed
        // data-check-string — it must still validate (this was the mini-app auth_failed bug).
        $withSig = $sign(['auth_date' => (string) time(), 'query_id' => 'q1', 'signature' => 'AbC_edDSAsig123', 'user' => json_encode(['id' => 777, 'first_name' => 'Sig'])]);
        $res2 = TelegramWebAppAuth::validate($withSig, $token);
        $this->assertNotNull($res2, 'initData with a signature field must validate');
        $this->assertSame(777, $res2['user']['id']);
    }

    public function test_iranian_mobile_validation(): void
    {
        $call = fn (string $p) => Phone::isIranianMobile($p);

        $this->assertTrue($call('09123456789'));    // local
        $this->assertTrue($call('+989123456789'));   // +98
        $this->assertTrue($call('00989123456789'));  // 0098
        $this->assertTrue($call('۰۹۱۲۳۴۵۶۷۸۹'));     // Persian digits
        $this->assertFalse($call('12025550123'));    // US number
        $this->assertFalse($call('0912345'));        // too short
    }

    public function test_reseller_pays_own_purchase_from_credit_going_negative_within_ceiling(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 901, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $owner->id, 'status' => 'active',
            'tier' => 'advanced', 'credit' => 100000, 'credit_ceiling' => 200000, 'discount_percent' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $parent->id, 'bot_user_id' => $owner->id, 'plan_id' => $plan->id, 'reseller_id' => $reseller->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $parent->id, 'rail' => 'rcredit', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        app(PaymentManager::class)->forRail('rcredit')->createInvoice($payment);

        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(-150000, (int) $reseller->fresh()->credit); // 100000 - 250000, within -200000 floor
    }

    public function test_reseller_credit_payment_rejected_past_ceiling(): void
    {
        ['tenant' => $parent, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 902, 'wallet_balance' => 0]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $owner->id, 'status' => 'active',
            'tier' => 'advanced', 'credit' => 0, 'credit_ceiling' => 100000, 'discount_percent' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $parent->id, 'bot_user_id' => $owner->id, 'plan_id' => $plan->id, 'reseller_id' => $reseller->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $parent->id, 'rail' => 'rcredit', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        // 0 - 250000 = -250000 is past the -100000 floor → rejected, credit untouched.
        $this->expectException(\RuntimeException::class);
        try {
            app(PaymentManager::class)->forRail('rcredit')->createInvoice($payment);
        } finally {
            $this->assertSame(0, (int) $reseller->fresh()->credit);
        }
    }

    public function test_cashback_credited_to_wallet_on_purchase(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['cashback_percent' => 5])]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 90, 'wallet_balance' => 0]);

        $order = app(OrderService::class)->createNew($user, $plan, $location); // amount 200000
        app(OrderService::class)->markPaid($order);

        // 5% of 200000 = 10000 credited to the buyer's wallet.
        $this->assertSame(10000, $user->fresh()->wallet_balance);

        // Idempotent: re-confirming must not credit cashback twice.
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(10000, $user->fresh()->wallet_balance);
    }

    /**
     * The reported bug, end to end: a cashback RULE now pays on a sale, through markPaid().
     *
     * The isolated service test proves the rule matches; this proves the sale actually reaches it.
     * Before, markPaid() only ever consulted the flat `branding['cashback_percent']` — a setting no
     * screen has ever written — so the configurable engine behind «💰 کش‌بک» was unreachable from a
     * purchase no matter how the rule was written.
     */
    public function test_a_cashback_rule_pays_out_on_a_real_purchase(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 91, 'wallet_balance' => 0]);
        PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => 'کارت', 'rail' => 'card', 'applies_to' => 'purchase',
            'min_amount' => 0, 'reward_type' => 'percent', 'reward_value' => 5,
            'max_reward' => 999999, 'is_active' => true,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location); // amount 200000
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($order);

        $this->assertSame(10000, (int) $user->fresh()->wallet_balance, '5% of 200,000');

        // Re-confirming pays once, like every other money path here.
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertSame(10000, (int) $user->fresh()->wallet_balance);
    }

    /**
     * The two cashback systems must not both pay for one order.
     *
     * `branding['cashback_percent']` and the rule engine were independent and could never collide,
     * because rules ignored purchases entirely. Now that they do not, an order matching a rule must
     * not also collect the flat percentage on top.
     */
    public function test_a_rule_and_the_flat_percent_do_not_both_pay(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['cashback_percent' => 5])]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 92, 'wallet_balance' => 0]);
        PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => 'کارت', 'rail' => 'card', 'applies_to' => 'both',
            'min_amount' => 0, 'reward_type' => 'percent', 'reward_value' => 10,
            'max_reward' => 999999, 'is_active' => true,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 200000,
            'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($order);

        // The rule's 10%, and NOT the flat 5% on top of it.
        $this->assertSame(20000, (int) $user->fresh()->wallet_balance);
    }

    public function test_trial_order_does_not_reward_referrer(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 20, 'wallet_balance' => 0]);
        $referred = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 21, 'wallet_balance' => 0,
            'referrer_id' => $referrer->id,
        ]);

        $trial = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $referred->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['trial' => true, 'location_id' => $location->id, 'trial_gb' => 1, 'trial_days' => 1],
        ]);
        app(OrderService::class)->markPaid($trial);

        $this->assertSame(0, $referrer->fresh()->wallet_balance);
    }

    public function test_referrer_not_rewarded_again_after_refund_and_rebuy(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 40, 'wallet_balance' => 0]);
        $referred = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 41, 'wallet_balance' => 0, 'referrer_id' => $referrer->id,
        ]);

        $first = app(OrderService::class)->createNew($referred, $plan, $location);
        app(OrderService::class)->markPaid($first);
        $this->assertSame(20000, $referrer->fresh()->wallet_balance);

        // Refund the first order (its status leaves paid/active) ...
        $first->update(['status' => 'refunded']);

        // ... then buy again. The referrer must NOT be paid a second time (no commission farming).
        $second = app(OrderService::class)->createNew($referred, $plan, $location);
        app(OrderService::class)->markPaid($second);
        $this->assertSame(20000, $referrer->fresh()->wallet_balance, 'refund + rebuy did not re-reward the referrer');
    }

    public function test_changing_the_family_size_rebases_the_discount_instead_of_undercharging(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 77, 'wallet_balance' => 0]);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'TEN', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 100,
        ]);

        // 200,000 plan → 2 configs = 400,000, coupon applied → 360,000 (base_amount = 400,000).
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->update([
            'amount' => 360000,
            'discount_code' => 'TEN',
            'meta' => array_merge($order->meta ?? [], [
                'base_amount' => 400000, 'discount_id' => $code->id,
                'family_qty' => 2, 'family_unit' => 200000,
            ]),
        ]);

        // Buyer now switches to 6 configs. The pre-discount base must follow the new bundle;
        // leaving the 2-config base behind let a re-apply of the same code charge 360,000 for six.
        [$amount, $meta] = OrderPricing::reprice($order, 6 * 200000, $order->meta);

        $this->assertSame(1200000, $meta['base_amount']);
        $this->assertSame(1080000, $amount);              // 10% off the SIX-config total
    }

    public function test_family_unit_price_ignores_an_already_discounted_total(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 78, 'wallet_balance' => 0]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        // A coupon was applied before any family pick: `amount` is discounted, `base_amount` isn't.
        $order->update(['amount' => 180000, 'meta' => array_merge($order->meta ?? [], ['base_amount' => 200000])]);

        // Multiplying the DISCOUNTED amount would compound the discount into every extra config.
        $this->assertSame(200000, OrderPricing::unitPrice($order->fresh(), $order->fresh()->meta));
    }

    public function test_swapping_to_a_full_discount_code_keeps_the_original_reservation(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 79, 'wallet_balance' => 0]);

        $held = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'HELD', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 100,
        ]);
        $full = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'FULL', 'type' => 'percent', 'value' => 50,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 1,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->update(['discount_code' => 'HELD', 'meta' => array_merge($order->meta ?? [], ['discount_id' => $held->id])]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $held->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $reserve = new \ReflectionMethod(DiscountEntryScreen::class, 'reserve');

        $this->assertSame('max_uses', $reserve->invoke(app(DiscountEntryScreen::class), $full, $user, $order));

        // FULL is at its cap, so nothing changes — crucially the buyer must NOT be left holding
        // no reservation at all while the order still carries HELD and its discounted price.
        $this->assertSame(1, (int) $held->fresh()->used_count);
        $this->assertSame(1, (int) $full->fresh()->used_count);
        $this->assertSame(1, DB::table('discount_code_redemptions')
            ->where('order_id', $order->id)->where('discount_code_id', $held->id)->count());
    }

    public function test_swapping_to_an_available_discount_code_frees_the_previous_slot(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 80, 'wallet_balance' => 0]);

        $held = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'OLD', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 100,
        ]);
        $next = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'NEW', 'type' => 'percent', 'value' => 30,
            'is_active' => true, 'used_count' => 0, 'max_uses' => 100,
        ]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->update(['discount_code' => 'OLD', 'meta' => array_merge($order->meta ?? [], ['discount_id' => $held->id])]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $held->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $reserve = new \ReflectionMethod(DiscountEntryScreen::class, 'reserve');
        $this->assertSame('ok', $reserve->invoke(app(DiscountEntryScreen::class), $next, $user, $order));

        // One code held per order: the new one takes the slot, the old one gets it back.
        $this->assertSame(0, (int) $held->fresh()->used_count);
        $this->assertSame(1, (int) $next->fresh()->used_count);
        $this->assertSame([$next->id], DB::table('discount_code_redemptions')
            ->where('order_id', $order->id)->pluck('discount_code_id')->all());
    }

    /**
     * Adopting a config the customer bought elsewhere — the whole path, not just the parser.
     *
     * `accounts.order_id` is NOT NULL, and this screen created an account without one, so the very
     * last statement of a successful panel probe threw «Field 'order_id' doesn't have a default
     * value». The customer pasted their config and got no answer of any kind, every time. Only the
     * identifier parser had a test, which is exactly why nothing noticed.
     */
    public function test_importing_a_config_from_the_panel_adopts_it_with_an_order_behind_it(): void
    {
        ['tenant' => $tenant] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4001, 'first_name' => 'C']);

        app(ImportServiceScreen::class)->save($this->contextFor($tenant, $user), $user, FakePanelAdapter::linkFor('adopted-1'));

        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->first();
        $this->assertNotNull($account, 'the pasted config was never adopted');
        $this->assertSame('adopted-1', $account->external_id);
        $this->assertTrue((bool) ($account->meta['imported'] ?? false));

        $order = $account->order;
        $this->assertNotNull($order, 'an account with no order cannot be renewed or counted');
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame('active', $order->status);
        $this->assertTrue((bool) ($order->meta['imported'] ?? false));
        // Zero-amount, so it is a fulfilment rather than a sale and stays out of revenue.
        $this->assertSame(0, Order::sales()->count());
    }

    public function test_a_config_already_tracked_by_the_bot_cannot_be_adopted_twice(): void
    {
        ['tenant' => $tenant] = $this->seedWorld();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4002, 'first_name' => 'C']);
        $context = $this->contextFor($tenant, $user);

        app(ImportServiceScreen::class)->save($context, $user, FakePanelAdapter::linkFor('adopted-2'));
        app(ImportServiceScreen::class)->save($context, $user, FakePanelAdapter::linkFor('adopted-2'));

        $this->assertSame(1, Account::where('external_id', 'adopted-2')->count());
    }

    /** A context for a screen call: a fake bot that reports this customer's chat, and the shop. */
    private function contextFor(Tenant $tenant, BotUser $user): BotContext
    {
        $bot = Nutgram::fake();
        $bot->processUpdate((new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
                'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
                'text' => 'x',
            ],
        ]));

        return new BotContext($bot, $tenant);
    }

    public function test_extract_config_identifier_parses_links(): void
    {
        $m = new \ReflectionMethod(ImportServiceScreen::class, 'identifierIn');
        $call = fn (string $s) => $m->invoke(app(ImportServiceScreen::class), $s);

        $this->assertSame('user-abc', $call(FakePanelAdapter::linkFor('user-abc')));
        $this->assertSame('کاربر ۱', $call('trojan://pw@host:443#'.rawurlencode('کاربر ۱')));
        $this->assertNull($call('plainuser'));                            // a bare username proves nothing
        $this->assertSame('vmuser', $call('vmess://'.base64_encode((string) json_encode(['ps' => 'vmuser', 'add' => 'h']))));
        $this->assertNull($call('https://example.com/whatever'));          // a URL we can't map
        $this->assertNull($call(''));
    }
}
