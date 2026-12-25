<?php

namespace Tests\Feature;

use App\Bot\Screens\CustomServiceScreen;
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
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\MiniApp;
use App\Support\PhoneGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app's other ways of buying: a renewal as an invoice, a custom build, a family bundle, a
 * gift — and the claim at the other end of a gift.
 *
 * The standing rule for every test here: nothing in this controller moves money. A write mints or
 * changes a pending invoice and the wallet is untouched until `checkoutPay`.
 */
class MiniAppPurchaseApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:PURCHASE_V2';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Location $location;

    private Plan $plan;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'pu', 'name' => 'PU', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'pubot', 'branding' => ['admin_ids' => [999]],
            'switches' => ['custom_service' => true],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 180000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->location->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'Buyer']);
        app(WalletService::class)->credit($this->user, 900000, 'topup', 'seed');

        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 180000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $sold->id,
            'panel_id' => $this->panel->id, 'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(3),
        ]);
    }

    private function initData(int $telegramId = 4242): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AApu',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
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

    private function api(string $path, array $body = [], int $as = 4242)
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData($as)] + $body);
    }

    private function wallet(): int
    {
        return (int) $this->user->fresh()->wallet_balance;
    }

    private function stranger(): BotUser
    {
        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5151, 'first_name' => 'Other']);
        app(WalletService::class)->credit($other, 500000, 'topup', 'seed');

        return $other;
    }

    /** An open plan invoice, drawn by the existing checkout endpoint. */
    private function planInvoice(): array
    {
        return $this->api('checkoutOpen', ['plan' => $this->plan->id, 'panel' => $this->panel->id])->assertOk()->json('order');
    }

    // ── renewal ─────────────────────────────────────────────────────────

    public function test_legacy_wallet_endpoints_cannot_charge_when_payment_is_in_the_bot(): void
    {
        $this->tenant->update(['switches' => $this->tenant->switches + [MiniApp::PAY_IN_BOT => true]]);

        $this->api('buy', ['plan' => $this->plan->id, 'panel' => $this->panel->id])
            ->assertConflict()->assertJsonPath('code', 'payment_in_bot');
        $this->api('renew', ['id' => $this->account->id])
            ->assertConflict()->assertJsonPath('code', 'payment_in_bot');
        $this->assertSame(1, Order::count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(900000, $this->wallet());
    }

    public function test_a_renewal_is_handed_off_with_its_existing_invoice_and_without_a_charge(): void
    {
        $this->tenant->update(['switches' => $this->tenant->switches + [MiniApp::PAY_IN_BOT => true]]);
        $id = $this->api('renewOpen', ['id' => $this->account->id])->assertOk()->json('order.id');

        $this->api('checkoutPay', ['order' => $id, 'expect' => 180000])->assertOk()
            ->assertJsonPath('handoff', true)->assertJsonPath('sent', true)
            ->assertJsonPath('botLink', 'https://t.me/pubot');   // the invoice is already in the chat
        $this->assertSame('pending', Order::findOrFail($id)->status);
        $this->assertSame(0, Payment::count());
        $this->assertSame(900000, $this->wallet());
    }

    public function test_renew_open_draws_a_renewal_invoice_and_charges_nothing(): void
    {
        $res = $this->api('renewOpen', ['id' => $this->account->id])->assertOk();

        $order = Order::find($res->json('order.id'));
        $this->assertSame('renew', $order->type);
        $this->assertSame('pending', $order->status);
        $this->assertSame($this->account->id, (int) $order->meta['account_id']);
        $this->assertSame($this->location->id, (int) $order->meta['location_id']);
        $this->assertSame('renew', $res->json('order.kind'));
        $this->assertSame(180000, $res->json('order.amount'));
        $this->assertSame('open', $res->json('order.stage'));
        $this->assertTrue($res->json('order.canPay'));
        $this->assertSame($this->account->id, $res->json('service.id'));
        $this->assertSame(900000, $this->wallet());
        $this->assertSame(0, Payment::count());
    }

    public function test_reopening_the_renewal_hands_back_the_same_invoice(): void
    {
        $first = $this->api('renewOpen', ['id' => $this->account->id])->json('order.id');
        $second = $this->api('renewOpen', ['id' => $this->account->id])->json('order.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::where('type', 'renew')->count());
    }

    public function test_paying_the_renewal_invoice_charges_once_and_runs_the_renewal(): void
    {
        $id = $this->api('renewOpen', ['id' => $this->account->id])->json('order.id');

        $paid = $this->api('checkoutPay', ['order' => $id, 'expect' => 180000])->assertOk();

        $this->assertSame(720000, $paid->json('wallet'));
        $this->assertSame(1, Payment::where('order_id', $id)->where('status', 'confirmed')->count());
        // markPaid dispatched the renewal (the sync queue ran it): the order left `pending` and the
        // service's expiry moved past the three days it had left.
        $this->assertNotSame('pending', Order::find($id)->status);
        $this->assertTrue(Order::find($id)->payments()->where('status', 'confirmed')->exists());
        $this->assertTrue($this->account->fresh()->expires_at->gt(now()->addDays(20)));

        $again = $this->api('checkoutPay', ['order' => $id])->assertOk();
        $this->assertTrue($again->json('already'));
        $this->assertSame(720000, $this->wallet());
    }

    public function test_a_code_scoped_to_renewals_comes_off_the_renewal_invoice(): void
    {
        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'RENEW10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'applies_to' => 'renew']);
        $id = $this->api('renewOpen', ['id' => $this->account->id])->json('order.id');

        $this->api('checkoutCode', ['order' => $id, 'code' => 'renew10'])
            ->assertOk()
            ->assertJson(['order' => ['amount' => 162000, 'base' => 180000, 'discount' => 18000, 'code' => 'RENEW10']]);

        $this->api('checkoutPay', ['order' => $id, 'expect' => 162000])->assertOk();
        $this->assertSame(900000 - 162000, $this->wallet());
    }

    public function test_a_new_purchase_only_code_is_refused_on_a_renewal(): void
    {
        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'NEWONLY', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'applies_to' => 'new']);
        $id = $this->api('renewOpen', ['id' => $this->account->id])->json('order.id');

        $this->api('checkoutCode', ['order' => $id, 'code' => 'NEWONLY'])->assertStatus(422);

        $this->assertSame(180000, Order::find($id)->amount);
    }

    public function test_renewal_is_refused_while_the_shop_switched_it_off(): void
    {
        $this->tenant->update(['switches' => ['renew' => false]]);

        $this->api('renewOpen', ['id' => $this->account->id])->assertStatus(403);

        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_another_customers_service_is_not_found(): void
    {
        $this->stranger();

        $this->api('renewOpen', ['id' => $this->account->id], as: 5151)->assertStatus(404);

        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_service_with_no_panel_is_refused_before_an_invoice_exists(): void
    {
        $this->account->update(['panel_id' => null]);

        $this->api('renewOpen', ['id' => $this->account->id])->assertStatus(422);

        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_server_closed_to_renewals_is_refused(): void
    {
        $this->panel->update(['meta' => ['no_renew' => true]]);

        $this->api('renewOpen', ['id' => $this->account->id])->assertStatus(422)->assertJson(['code' => 'refused']);
    }

    public function test_the_shops_renewal_window_is_enforced(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'renew_threshold_days' => 2]]);

        $this->api('renewOpen', ['id' => $this->account->id])
            ->assertStatus(422)
            ->assertJson(['error' => 'تمدید فقط از 2 روز مانده به انقضا امکان‌پذیر است.']);
    }

    public function test_a_renewal_already_paid_and_not_applied_blocks_a_second_invoice(): void
    {
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 180000, 'currency' => 'IRT',
            'meta' => ['account_id' => $this->account->id],
        ]);

        $this->api('renewOpen', ['id' => $this->account->id])->assertStatus(422)->assertJson(['code' => 'refused']);

        $this->assertSame(0, Order::where('type', 'renew')->where('status', 'pending')->count());
    }

    public function test_a_service_without_a_plan_is_asked_which_plan_to_renew_on(): void
    {
        $this->account->order->update(['plan_id' => null]);

        $ask = $this->api('renewOpen', ['id' => $this->account->id])->assertStatus(422)->assertJson(['code' => 'choose_plan']);
        $this->assertSame($this->plan->id, $ask->json('plans.0.id'));
        $this->assertSame(180000, $ask->json('plans.0.price'));
        $this->assertSame(0, Order::where('type', 'renew')->count());

        $this->api('renewOpen', ['id' => $this->account->id, 'plan' => 999999])->assertStatus(422)->assertJson(['code' => 'choose_plan']);

        $res = $this->api('renewOpen', ['id' => $this->account->id, 'plan' => $this->plan->id])->assertOk();
        $this->assertSame(180000, $res->json('order.amount'));
        $this->assertSame($this->plan->id, $res->json('order.plan.id'));
    }

    // ── custom service ──────────────────────────────────────────────────

    private function customBody(array $over = []): array
    {
        return $over + ['volume' => '20', 'days' => '30', 'location' => $this->location->id];
    }

    public function test_custom_limits_describe_the_builder(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'custom_limits' => ['min_gb' => 5, 'max_gb' => 100, 'min_days' => 7, 'max_days' => 90]]]);

        $res = $this->api('customLimits')->assertOk();

        $this->assertTrue($res->json('offered'));
        $this->assertSame('سرویس دلخواه', $res->json('name'));
        $this->assertSame(5, $res->json('volume.min'));
        $this->assertSame(100, $res->json('volume.max'));
        $this->assertFalse($res->json('volume.unlimited'));
        $this->assertSame(7, $res->json('days.min'));
        $this->assertSame(90, $res->json('days.max'));
        $this->assertSame($this->location->id, $res->json('locations.0.id'));
        $this->assertTrue($res->json('nameAsked'));
    }

    public function test_custom_limits_say_unlimited_is_on_while_the_floor_is_zero(): void
    {
        $this->assertTrue($this->api('customLimits')->json('volume.unlimited'));
    }

    public function test_custom_limits_say_not_offered_when_the_switch_is_off(): void
    {
        $this->tenant->update(['switches' => ['custom_service' => false]]);

        $this->api('customLimits')->assertOk()->assertJson(['offered' => false]);
        $this->api('customQuote', $this->customBody())->assertStatus(403);
        $this->api('customOrder', $this->customBody())->assertStatus(403);
        $this->assertSame(0, Order::where('meta->custom', true)->count());
    }

    public function test_a_quote_prices_the_build_and_creates_nothing(): void
    {
        $res = $this->api('customQuote', $this->customBody())->assertOk();

        $this->assertGreaterThan(0, $res->json('price'));
        $this->assertSame(20, $res->json('volume'));
        $this->assertSame(30, $res->json('days'));
        $this->assertSame($this->location->id, $res->json('location.id'));
        $this->assertSame(0, Order::where('meta->custom', true)->count());
    }

    public function test_a_quote_refuses_outside_the_shops_range_with_the_bots_sentence(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'custom_limits' => ['min_gb' => 5, 'max_gb' => 100, 'min_days' => 7, 'max_days' => 90]]]);

        $this->api('customQuote', $this->customBody(['volume' => '500']))
            ->assertStatus(422)->assertJson(['code' => 'volume'])
            ->assertJsonPath('error', fn (string $e) => str_contains($e, '❌ این حجم در محدودهٔ فروشگاه نیست. حجم مجاز: '));
        $this->api('customQuote', $this->customBody(['days' => '2']))
            ->assertStatus(422)->assertJson(['code' => 'days'])
            ->assertJsonPath('error', fn (string $e) => str_contains($e, '❌ این مدت در محدودهٔ فروشگاه نیست. مدت مجاز: '));
        $this->api('customQuote', $this->customBody(['volume' => 'ده گیگ']))
            ->assertStatus(422)->assertJson(['code' => 'volume', 'error' => CustomServiceScreen::NOT_A_NUMBER]);
        $this->api('customQuote', $this->customBody(['days' => '1.5']))
            ->assertStatus(422)->assertJson(['code' => 'days']);
        $this->api('customQuote', $this->customBody(['volume' => '0']))
            ->assertStatus(422)->assertJson(['code' => 'volume']);
    }

    public function test_a_quote_refuses_a_location_the_buyer_was_never_offered(): void
    {
        $this->panel->update(['status' => 'disabled']);
        $hidden = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'XX', 'external_ref' => '9', 'sale_enabled' => true]);

        $this->api('customQuote', $this->customBody(['location' => $hidden->id]))
            ->assertStatus(422)->assertJson(['code' => 'location', 'error' => 'لوکیشن نامعتبر.']);
        $this->api('customQuote', $this->customBody(['location' => 999999]))
            ->assertStatus(422)->assertJson(['code' => 'location']);
    }

    public function test_a_custom_order_is_minted_with_the_bots_meta_and_charges_nothing(): void
    {
        $res = $this->api('customOrder', $this->customBody(['name' => 'my-config']))->assertOk();

        $order = Order::find($res->json('order.id'));
        $this->assertSame('new', $order->type);
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->plan_id);
        $this->assertTrue($order->meta['custom']);
        $this->assertSame(20.0, (float) $order->meta['custom_gb']);
        $this->assertSame(30, $order->meta['custom_days']);
        $this->assertSame($this->location->id, $order->meta['location_id']);
        $this->assertSame('my-config', $order->meta['custom_name']);
        $this->assertSame('custom', $res->json('order.kind'));
        $this->assertSame($this->api('customQuote', $this->customBody())->json('price'), $res->json('order.amount'));
        $this->assertSame(900000, $this->wallet());
        $this->assertSame(0, Payment::count());
    }

    public function test_an_empty_name_becomes_a_random_one_as_in_the_bot(): void
    {
        $res = $this->api('customOrder', $this->customBody())->assertOk();

        $this->assertNotEmpty(Order::find($res->json('order.id'))->meta['custom_name']);
    }

    public function test_a_double_tap_on_a_custom_order_is_one_invoice(): void
    {
        $first = $this->api('customOrder', $this->customBody(['name' => 'a']))->json('order.id');
        $second = $this->api('customOrder', $this->customBody(['name' => 'a']))->json('order.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::where('meta->custom', true)->count());
    }

    public function test_a_custom_order_outside_the_range_creates_no_order(): void
    {
        $this->api('customOrder', $this->customBody(['days' => '99999']))->assertStatus(422);

        $this->assertSame(0, Order::where('meta->custom', true)->count());
    }

    public function test_a_custom_invoice_is_paid_through_checkout_pay(): void
    {
        $order = $this->api('customOrder', $this->customBody(['name' => 'paid-one']))->json('order');

        $this->api('checkoutPay', ['order' => $order['id'], 'expect' => $order['amount']])->assertOk();

        $this->assertSame(900000 - $order['amount'], $this->wallet());
        $this->assertSame(1, Payment::where('order_id', $order['id'])->where('status', 'confirmed')->count());
    }

    // ── family plan ─────────────────────────────────────────────────────

    public function test_another_customers_invoice_cannot_be_changed(): void
    {
        $order = $this->planInvoice();
        $this->stranger();

        $this->api('familySet', ['order' => $order['id'], 'qty' => 3], as: 5151)->assertStatus(404);
        $this->api('giftSet', ['order' => $order['id'], 'on' => true], as: 5151)->assertStatus(404);
        $this->api('purchaseOptions', ['order' => $order['id']], as: 5151)->assertStatus(404);

        $this->assertSame(180000, Order::find($order['id'])->amount);
        $this->assertArrayNotHasKey('family_qty', Order::find($order['id'])->meta);
    }

    // ── gift purchase ───────────────────────────────────────────────────

    // ── review round ────────────────────────────────────────────────────

    public function test_a_custom_invoice_is_not_reused_once_its_amount_differs(): void
    {
        $first = $this->api('customOrder', $this->customBody(['name' => 'a']))->json('order.id');
        Order::whereKey($first)->update(['amount' => 1]);

        $second = $this->api('customOrder', $this->customBody(['name' => 'a']))->json('order.id');

        $this->assertNotSame($first, $second);
    }

    /** A renewal invoice minted by renewOpen, ready for checkoutPay. */
    private function renewalInvoice(): int
    {
        return (int) $this->api('renewOpen', ['id' => $this->account->id])->assertOk()->json('order.id');
    }

    public function test_a_renewal_invoice_is_re_asked_its_entry_refusals_at_pay_time(): void
    {
        $id = $this->renewalInvoice();
        // Another renewal for the service was paid and not applied in the meantime.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 180000, 'currency' => 'IRT',
            'meta' => ['account_id' => $this->account->id],
        ]);

        $this->api('checkoutPay', ['order' => $id])->assertStatus(422)->assertJson(['code' => 'gone']);

        $this->assertSame(900000, $this->wallet());
        $this->assertSame('pending', Order::find($id)->status);
    }

    /** «کیف پول» switched off closes paying from it, not a plan that costs nothing. */
    public function test_a_closed_wallet_refuses_a_priced_plan_and_not_a_free_one(): void
    {
        $this->tenant->update(['switches' => $this->tenant->switches + ['payment_wallet' => false]]);

        $this->api('buy', ['plan' => $this->plan->id, 'panel' => $this->panel->id])->assertForbidden();
        $this->plan->update(['price_retail' => 0]);
        $this->api('buy', ['plan' => $this->plan->id, 'panel' => $this->panel->id])->assertOk();
    }

    public function test_a_renewal_is_paid_under_its_own_phone_section_not_the_buy_one(): void
    {
        $id = $this->renewalInvoice();
        $this->tenant->update(['switches' => ['custom_service' => true, PhoneGate::MASTER => true], 'branding' => ['admin_ids' => [999], 'phone_gate' => ['buy']]]);

        $this->api('checkoutPay', ['order' => $id])->assertOk();

        $this->assertLessThan(900000, $this->wallet());
    }

    public function test_a_location_move_invoice_is_re_asked_its_cap_at_pay_time(): void
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 5000, 'currency' => 'IRT',
            'meta' => ['checkout' => 'miniapp', 'checkout_kind' => 'move', 'account_id' => $this->account->id, 'location_id' => $this->location->id],
        ]);
        $this->account->update(['meta' => ['migrations' => 1]]);
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'max_location_changes' => 1]]);

        $this->api('checkoutPay', ['order' => $order->id])->assertStatus(422)->assertJson(['code' => 'gone']);

        $this->assertSame(900000, $this->wallet());
    }
}
