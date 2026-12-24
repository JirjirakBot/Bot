<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\WalletService;
use App\Support\MiniAppInvoice;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app's order-based checkout: an invoice the customer sees before they are charged.
 *
 * Every test here is about a moment the one-request buy() did not have — a code typed onto the
 * invoice, a price that moved while the sheet was open, a wallet that came up short — and about the
 * two things a money endpoint must never do: charge twice, or charge a figure nobody was shown.
 */
class MiniAppCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:CHECKOUT_V2';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'co', 'name' => 'CO', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'cobot', 'branding' => ['admin_ids' => [999]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 180000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($this->user, 450000, 'topup', 'seed');
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAco',
            'user' => json_encode(['id' => 4242, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $path, array $body = [])
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData()] + $body);
    }

    private function open()
    {
        return $this->api('checkoutOpen', ['plan' => $this->plan->id, 'panel' => $this->panel->id]);
    }

    private function wallet(): int
    {
        return (int) $this->user->fresh()->wallet_balance;
    }

    public function test_opening_the_sheet_draws_an_invoice_and_charges_nothing(): void
    {
        $order = $this->open()->assertOk()->json('order');

        $this->assertSame('open', $order['stage']);
        $this->assertSame(180000, $order['amount']);
        $this->assertSame(180000, $order['base']);
        $this->assertSame(0, $order['discount']);
        $this->assertSame(450000, $order['wallet']);
        $this->assertSame(0, $order['short']);
        $this->assertTrue($order['canPay']);
        $this->assertSame('50GB', $order['plan']['name']);
        $this->assertSame('آلمان', $order['server']['name']);
        $this->assertSame(450000, $this->wallet());
        $this->assertSame(0, Payment::count());
    }

    public function test_reopening_the_sheet_hands_back_the_same_invoice(): void
    {
        $first = $this->open()->json('order.id');
        $second = $this->open()->json('order.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::count());
    }

    public function test_a_shop_can_send_the_same_invoice_to_the_bot_without_debiting_the_wallet(): void
    {
        $this->tenant->update(['switches' => ['miniapp_pay_in_bot' => true, 'payment_wallet' => false]]);
        $order = $this->open()->assertOk()->assertJsonPath('order.payInBot', true)->json('order');

        $this->api('checkoutPay', ['order' => $order['id'], 'expect' => $order['amount']])
            ->assertOk()->assertJsonPath('handoff', true)->assertJsonPath('sent', true)->assertJsonPath('payload', null);   // the invoice went into the chat

        $this->assertSame('pending', Order::findOrFail($order['id'])->status);
        $this->assertFalse(Payment::where('order_id', $order['id'])->exists());
    }

    public function test_paying_charges_the_wallet_once_and_delivers_the_service(): void
    {
        $id = $this->open()->json('order.id');

        $paid = $this->api('checkoutPay', ['order' => $id, 'expect' => 180000])->assertOk();

        $this->assertSame(270000, $paid->json('wallet'));
        $this->assertSame(270000, $this->wallet());
        $this->assertContains($paid->json('order.stage'), ['preparing', 'ready']);
        $this->assertSame(1, Payment::where('order_id', $id)->where('status', 'confirmed')->count());
        $this->assertSame(1, Account::where('order_id', $id)->count());
    }

    public function test_a_second_tap_is_answered_as_paid_and_does_not_charge_again(): void
    {
        $id = $this->open()->json('order.id');
        $this->api('checkoutPay', ['order' => $id])->assertOk();

        $again = $this->api('checkoutPay', ['order' => $id])->assertOk();

        $this->assertTrue($again->json('already'));
        $this->assertSame(270000, $this->wallet());
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->user->id)->where('type', 'purchase')->count());
        $this->assertSame(1, Account::where('order_id', $id)->count());
    }

    public function test_a_short_wallet_is_told_the_shortfall_and_keeps_the_invoice(): void
    {
        $this->plan->update(['price_retail' => 490000]);
        $order = $this->open()->json('order');
        $this->assertSame(40000, $order['short']);
        $this->assertFalse($order['canPay']);

        $this->api('checkoutPay', ['order' => $order['id']])
            ->assertStatus(422)
            ->assertJson(['code' => 'insufficient', 'price' => 490000, 'wallet' => 450000, 'short' => 40000]);

        $this->assertSame(450000, $this->wallet());
        $this->assertSame('pending', Order::find($order['id'])->status);
        $this->assertSame(0, Account::count());

        // The top-up arrives; the same invoice is then paid with one more tap.
        app(WalletService::class)->credit($this->user, 40000, 'topup', 'gap');
        $this->assertTrue($this->api('order', ['id' => $order['id']])->json('order.canPay'));
        $this->api('checkoutPay', ['order' => $order['id']])->assertOk();
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_price_that_moved_while_the_sheet_was_open_stops_the_charge(): void
    {
        $id = $this->open()->json('order.id');
        $this->plan->update(['price_retail' => 200000]);

        $this->api('checkoutPay', ['order' => $id, 'expect' => 180000])
            ->assertStatus(409)
            ->assertJson(['code' => 'price_changed', 'order' => ['amount' => 200000]]);

        $this->assertSame(450000, $this->wallet());
        $this->assertSame(0, Account::count());

        // Shown the new figure, the customer confirms it.
        $this->api('checkoutPay', ['order' => $id, 'expect' => 200000])->assertOk();
        $this->assertSame(250000, $this->wallet());
    }

    public function test_a_figure_the_customer_was_not_shown_is_never_charged(): void
    {
        $id = $this->open()->json('order.id');

        $this->api('checkoutPay', ['order' => $id, 'expect' => 150000])
            ->assertStatus(409)
            ->assertJson(['code' => 'price_changed']);

        $this->assertSame(450000, $this->wallet());
    }

    public function test_a_code_comes_off_the_total_and_is_charged_at_the_discounted_price(): void
    {
        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'OFF10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $id = $this->open()->json('order.id');

        $this->api('checkoutCode', ['order' => $id, 'code' => 'off10'])
            ->assertOk()
            ->assertJson(['order' => ['amount' => 162000, 'base' => 180000, 'discount' => 18000, 'code' => 'OFF10']]);

        $this->api('checkoutPay', ['order' => $id, 'expect' => 162000])->assertOk();
        $this->assertSame(450000 - 162000, $this->wallet());
    }

    public function test_removing_the_code_restores_the_price_and_gives_the_use_back(): void
    {
        $code = DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'ONCE', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'max_uses' => 1]);
        $id = $this->open()->json('order.id');
        $this->api('checkoutCode', ['order' => $id, 'code' => 'ONCE'])->assertOk();
        $this->assertSame(1, (int) $code->fresh()->used_count);

        $this->api('checkoutCode', ['order' => $id, 'code' => ''])
            ->assertOk()
            ->assertJson(['order' => ['amount' => 180000, 'discount' => 0, 'code' => null]]);

        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    public function test_a_wrong_code_is_refused_and_leaves_the_invoice_as_it_was(): void
    {
        $id = $this->open()->json('order.id');

        $this->api('checkoutCode', ['order' => $id, 'code' => 'NOPE'])
            ->assertStatus(422)
            ->assertJson(['order' => ['amount' => 180000, 'code' => null]]);
    }

    public function test_a_code_worth_the_whole_invoice_is_delivered_without_a_payment_row(): void
    {
        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'FREE', 'type' => 'percent', 'value' => 100, 'is_active' => true]);
        $id = $this->open()->json('order.id');
        $this->api('checkoutCode', ['order' => $id, 'code' => 'FREE'])->assertOk()->assertJson(['order' => ['amount' => 0]]);

        $this->api('checkoutPay', ['order' => $id, 'expect' => 0])->assertOk();

        $this->assertSame(450000, $this->wallet());
        $this->assertSame(0, Payment::where('order_id', $id)->count());
        $this->assertSame(1, Account::where('order_id', $id)->count());
    }

    public function test_a_plan_taken_off_sale_after_the_invoice_is_refused_before_any_charge(): void
    {
        $id = $this->open()->json('order.id');
        $this->plan->update(['is_active' => false]);

        $this->api('checkoutPay', ['order' => $id])->assertStatus(422)->assertJson(['code' => 'gone']);

        $this->assertSame(450000, $this->wallet());
        $this->assertSame(0, Account::count());
    }

    public function test_another_customers_invoice_cannot_be_paid_coded_or_read(): void
    {
        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777]);
        $theirs = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $other->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 180000, 'currency' => 'IRT',
            'meta' => ['checkout' => 'miniapp'],
        ]);

        $this->api('checkoutPay', ['order' => $theirs->id])->assertStatus(404);
        $this->api('checkoutCode', ['order' => $theirs->id, 'code' => 'X'])->assertStatus(404);
        $this->api('order', ['id' => $theirs->id])->assertStatus(404);

        $this->assertSame(450000, $this->wallet());
        $this->assertSame('pending', $theirs->fresh()->status);
    }

    public function test_an_invoice_the_bot_drew_is_not_payable_through_this_endpoint(): void
    {
        $bots = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 1, 'currency' => 'IRT', 'meta' => [],
        ]);

        $this->api('checkoutPay', ['order' => $bots->id])->assertStatus(404);

        $this->assertSame(450000, $this->wallet());

        // The page is told so, and sends the customer to the bot instead of drawing a pay button.
        $this->assertFalse($this->api('order', ['id' => $bots->id])->assertOk()->json('order.inApp'));
        $this->assertTrue($this->open()->json('order.inApp'));
    }

    public function test_a_closed_shop_draws_no_invoice_and_takes_no_payment(): void
    {
        $id = $this->open()->json('order.id');
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['sales' => false])]);

        $this->open()->assertStatus(403);
        $this->api('checkoutPay', ['order' => $id])->assertStatus(403);
        $this->assertSame(450000, $this->wallet());
    }

    public function test_the_order_history_lists_the_customers_own_orders_newest_first(): void
    {
        $first = $this->open()->json('order.id');
        $this->api('checkoutPay', ['order' => $first])->assertOk();
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777])
            ->orders()->create(['tenant_id' => $this->tenant->id, 'type' => 'new', 'status' => 'pending', 'amount' => 5, 'currency' => 'IRT']);

        $list = $this->api('orders')->assertOk()->json();

        $this->assertSame(1, $list['total']);
        $this->assertFalse($list['more']);
        $this->assertSame($first, $list['orders'][0]['id']);
        $this->assertSame('50GB', $list['orders'][0]['title']);
    }

    public function test_a_request_without_a_valid_signature_reaches_nothing(): void
    {
        foreach (['checkoutOpen', 'checkoutCode', 'checkoutPay', 'order', 'orders'] as $path) {
            $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => 'forged', 'order' => 1, 'plan' => $this->plan->id])
                ->assertStatus(401);
        }
        $this->assertSame(0, Order::count());
    }

    // ── «پرداخت ترکیبی»: the shortfall, charged on a rail, then the invoice paid on its own ─────────

    private function cardShop(): void
    {
        $this->tenant->update(['payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی']]]);
    }

    public function test_a_split_payment_raises_a_top_up_for_exactly_the_shortfall(): void
    {
        $this->cardShop();
        $this->plan->update(['price_retail' => 490000]);
        $id = $this->open()->json('order.id');

        $json = $this->api('topup', ['order' => $id])->assertOk()->json();

        $this->assertTrue($json['hybrid']);
        $this->assertTrue($json['card']);
        $topup = Order::find($json['topup']);
        $this->assertSame(40000, (int) $topup->amount);
        $this->assertTrue($topup->meta['hybrid']);
        $this->assertSame($id, $topup->meta['then_pay_order']);
        $this->assertSame($topup->id, Order::find($id)->meta['hybrid_topup_order']);
        $this->assertSame(450000, $this->wallet(), 'nothing is taken before the top-up is paid');

        // A second tap hands back the same top-up rather than a second one.
        $this->assertSame($topup->id, $this->api('topup', ['order' => $id])->json('topup'));
    }

    public function test_once_the_shortfall_is_paid_the_invoice_settles_from_the_wallet_by_itself(): void
    {
        $this->cardShop();
        $this->plan->update(['price_retail' => 490000]);
        $id = $this->open()->json('order.id');
        $topup = Order::find($this->api('topup', ['order' => $id])->json('topup'));

        $topup->payments()->where('status', 'pending')->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        app(OrderService::class)->markPaid($topup->fresh());

        $this->assertContains(Order::find($id)->status, Order::PAID_STATES);
        $this->assertSame(0, $this->wallet());
        $this->assertSame(1, Account::where('order_id', $id)->count());
    }

    public function test_a_split_payment_is_refused_when_it_is_not_one(): void
    {
        $this->cardShop();
        $id = $this->open()->json('order.id');

        // The wallet already covers it: that is a plain payment.
        $this->api('topup', ['order' => $id])->assertStatus(409)->assertJson(['code' => 'covered']);

        // An empty wallet: that is a plain top-up of the whole amount.
        DB::table('bot_users')->where('id', $this->user->id)->update(['wallet_balance' => 0]);
        $this->api('topup', ['order' => $id])->assertStatus(409)->assertJson(['code' => 'empty_wallet']);

        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_a_shop_with_split_payment_off_refuses_it(): void
    {
        $this->cardShop();
        $this->plan->update(['price_retail' => 490000]);
        $id = $this->open()->json('order.id');
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], [PaymentKeyboard::HYBRID_SWITCH => false])]);

        $this->api('topup', ['order' => $id])->assertStatus(403)->assertJson(['code' => 'hybrid_off']);
        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_another_customers_invoice_cannot_be_split_paid(): void
    {
        $this->cardShop();
        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777]);
        $theirs = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $other->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 900000, 'currency' => 'IRT', 'meta' => ['checkout' => 'miniapp'],
        ]);

        $this->api('topup', ['order' => $theirs->id])->assertStatus(404);
        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    // ── review round: the invite-only door, the closed side, receipts, free invoices ─────────────

    public function test_an_invite_only_shop_keeps_a_stranger_out_of_the_checkout(): void
    {
        $this->tenant->update(['switches' => ['invite_only' => true]]);

        $this->open()->assertStatus(403)->assertJson(['code' => 'invite_only']);
        $this->api('checkoutPay', ['order' => 1])->assertStatus(403)->assertJson(['code' => 'invite_only']);
        $this->assertSame(0, Order::count());
        $this->assertSame(450000, $this->wallet());
    }

    public function test_the_wallet_debit_refuses_an_order_whose_receipt_is_under_review(): void
    {
        $id = $this->open()->json('order.id');
        Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $id, 'rail' => 'card', 'amount' => 180000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'receipts/1/x.jpg',
        ]);

        $this->assertFalse(app(OrderService::class)->settleFromWallet(Order::find($id)));

        $this->assertSame(450000, $this->wallet());
        $this->assertSame(0, Payment::where('order_id', $id)->where('status', 'confirmed')->count());
    }

    public function test_a_free_invoice_is_completed_even_with_the_wallet_rail_off(): void
    {
        $this->plan->update(['price_retail' => 0]);
        $order = $this->open()->assertOk()->json('order');
        $this->assertSame(0, $order['amount']);
        $this->tenant->update(['switches' => ['payment_wallet' => false]]);

        $this->api('checkoutPay', ['order' => $order['id']])->assertOk();

        $this->assertContains(Order::find($order['id'])->status, Order::PAID_STATES);
        $this->assertSame(450000, $this->wallet());
    }

    public function test_a_renewal_invoice_is_still_payable_while_new_sales_are_closed(): void
    {
        $id = $this->open()->json('order.id');
        Order::whereKey($id)->update(['type' => 'renew']);
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['sales' => false])]);

        $reply = $this->api('checkoutPay', ['order' => $id]);

        $this->assertNotSame('فروش موقتاً بسته است.', $reply->json('error'));
        $this->assertNotSame(403, $reply->status());
    }

    public function test_a_split_payments_receipt_under_review_shows_on_the_invoice(): void
    {
        $this->cardShop();
        $this->plan->update(['price_retail' => 490000]);
        $id = $this->open()->json('order.id');
        $topup = $this->api('topup', ['order' => $id])->assertOk()->json('topup');
        $this->assertSame('open', MiniAppInvoice::view(Order::find($id), $this->user)['stage']);

        $payment = Payment::where('order_id', $topup)->first() ?? Payment::create(['tenant_id' => $this->tenant->id, 'order_id' => $topup,
            'rail' => 'card', 'amount' => 40000, 'currency' => 'IRT', 'status' => 'pending']);
        $payment->update(['receipt_path' => 'receipts/x.jpg']);

        $this->assertSame('review', MiniAppInvoice::view(Order::find($id), $this->user)['stage']);
    }
}
