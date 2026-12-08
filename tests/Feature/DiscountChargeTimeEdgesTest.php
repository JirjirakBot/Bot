<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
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
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\OrderPricing;
use App\Support\ResellerDiscountCodes;
use App\Support\ResellerProgram;
use App\Support\UserCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The discount code between «اعمال شد» and the money moving — the edges the package tests left open.
 *
 *  · the per-invoice user count re-totalling an order that carries a code (fixed vs percent, and a
 *    code whose minimum the smaller count no longer meets — which used to burn its slot at the charge
 *    while taking nothing off);
 *  · a reservation released exactly once, however many times the drop runs;
 *  · a code deleted / expired between apply and pay;
 *  · a reseller suspended under an invoice priced at their wholesale rate (the OWN stack);
 *  · a code typed onto an invoice that another worker has just completed;
 *  · forged `discount:`, `dscope:` and `arescode:` taps across customers and shops;
 *  · garbage in the two switches' JSON, and the audit trail of both;
 *  · codes of a sibling reseller's bot, and auto offers in a sub-bot whose codes are off.
 */
class DiscountChargeTimeEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8101;

    private const BUYER = 8202;

    private const OTHER = 8203;

    private const RESELLER = 8303;

    private const SUB_CUSTOMER = 8404;

    private Tenant $shop;

    private Plan $plan;

    private Plan $planB;

    private Location $loc;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->shop = Tenant::create([
            'slug' => 'dce'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DCE', 'bot_username' => 'dcebot',
            'branding' => ['admin_ids' => [self::ADMIN], 'price_per_gb' => 1000, 'price_per_day' => 100, 'price_per_user' => 10000],
            'switches' => ['service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $category = Category::create(['tenant_id' => $this->shop->id, 'name' => '1m', 'is_visible' => true]);
        $panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->loc = Location::create([
            'tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $mk = function (string $name) use ($category): Plan {
            $plan = Plan::create([
                'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => $name,
                'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'ip_limit' => 1,
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$this->loc->id => ['price_delta' => 0]]);

            return $plan;
        };
        $this->plan = $mk('Alpha');
        $this->planB = $mk('Bravo');
        $this->buyer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 500000]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::OTHER, 'first_name' => 'O', 'wallet_balance' => 500000]);
        // `wallet_balance` is not mass-assignable; the pay tests need a funded wallet for real.
        $this->setWallet($this->buyer, 500000);
    }

    // ── a receipt under review freezes the total ─────────────────────────────────────────────

    /** A card payment the customer has already sent a receipt for — the money is in, a reviewer has it. */
    private function receiptUnderReview(Order $order, int $amount = 100000): Payment
    {
        return Payment::create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => $amount, 'expected_amount' => $amount, 'currency' => 'IRT',
            'status' => 'pending', 'receipt_path' => 'receipts/x.jpg',
        ]);
    }

    /**
     * Applying or removing a code, the family size, the gift switch: each reprices the order, and the
     * receipt under review is for the OLD figure. Failing it stranded the customer's money — the
     * approval found nothing pending — so the total is frozen until the reviewer decides.
     */
    public function test_nothing_reprices_an_invoice_whose_receipt_is_under_review(): void
    {
        $code = $this->code($this->shop);
        $order = $this->order($this->buyer);
        $payment = $this->receiptUnderReview($order);

        [$fresh, $said] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);
        $this->assertSame(100000, (int) $fresh->amount, 'no code applied over a paid-for total');
        $this->assertNull($fresh->discount_code);
        $this->assertStringContainsString('در حال بررسی', $said);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'no slot reserved');

        $this->tap($this->shop, self::BUYER, "familyset:{$order->id}:3");
        $this->tap($this->shop, self::BUYER, "giftbuy:{$order->id}");
        $fresh = $order->fresh();
        $this->assertSame(100000, (int) $fresh->amount);
        $this->assertArrayNotHasKey('family_qty', $fresh->meta ?? []);
        $this->assertArrayNotHasKey('gift', $fresh->meta ?? []);

        $payment->refresh();
        $this->assertSame('pending', $payment->status, 'the payment under review is untouched');
        $this->assertSame(100000, (int) $payment->expected_amount);
    }

    public function test_a_code_cannot_be_removed_while_its_receipt_is_under_review(): void
    {
        $code = $this->code($this->shop);
        $order = $this->order($this->buyer);
        [$applied] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);
        $this->assertNotNull($applied->discount_code);
        $payment = $this->receiptUnderReview($order, (int) $applied->amount);

        $this->tap($this->shop, self::BUYER, "discrm:{$order->id}");

        $this->assertNotNull($order->fresh()->discount_code, 'the code stays on the total that was paid');
        $this->assertSame('pending', $payment->fresh()->status);
    }

    /** The backstop: whatever moves a total, a payment with a receipt or TXID is never retired. */
    public function test_retiring_stale_invoices_never_touches_one_under_review(): void
    {
        $order = $this->order($this->buyer);
        $reviewed = $this->receiptUnderReview($order);
        $txid = Payment::create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => 'cryptowallet',
            'amount' => 100000, 'currency' => 'IRT', 'status' => 'pending', 'txid' => 'abc',
        ]);
        $stale = Payment::create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 100000, 'expected_amount' => 100123, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        $this->assertSame(1, OrderPricing::retirePendingPayments($order));
        $this->assertSame('pending', $reviewed->fresh()->status);
        $this->assertSame('pending', $txid->fresh()->status);
        $this->assertSame('failed', $stale->fresh()->status, 'an invoice nobody paid is still retired');
    }

    private function setWallet(BotUser $user, int $balance): void
    {
        DB::table('bot_users')->where('id', $user->id)->update(['wallet_balance' => $balance]);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────────────────────

    private function code(Tenant $tenant, array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $tenant->id, 'code' => 'OFF'.random_int(100, 999999), 'type' => 'percent',
            'value' => 10, 'is_active' => true,
        ], $attrs));
    }

    private function order(BotUser $user, array $attrs = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->loc->id],
        ], $attrs));
    }

    private function openUserCount(): void
    {
        $this->shop->update(['branding' => array_merge($this->shop->branding, [
            UserCount::KEY => ['plans' => [$this->plan->id]], 'custom_limits' => ['max_users' => 4],
        ])]);
        $this->shop->refresh();
    }

    private function redemptions(Order $order): int
    {
        return DB::table('discount_code_redemptions')->where('order_id', $order->id)->count();
    }

    /** @return array{reseller:Reseller,resUser:BotUser,sub:Tenant,subCustomer:BotUser} */
    private function resellerWorld(string $suffix = 'a', int $resTid = self::RESELLER, int $subTid = self::SUB_CUSTOMER): array
    {
        $resUser = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => $resTid, 'first_name' => 'R', 'role' => 'reseller', 'wallet_balance' => 500000]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->shop->id, 'bot_user_id' => $resUser->id,
            'status' => 'active', 'discount_percent' => 30, 'credit' => 1000000, 'max_bots' => 1,
        ]);
        $sub = Tenant::create([
            'slug' => 'dcesub'.$suffix.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:DCES'.$suffix, 'bot_username' => 'dcesub'.$suffix.'bot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [$resTid]],
        ]);
        $reseller->update(['tenant_id' => $sub->id]);
        $subCustomer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => $subTid, 'first_name' => 'S', 'wallet_balance' => 500000]);

        return ['reseller' => $reseller->fresh(), 'resUser' => $resUser, 'sub' => $sub, 'subCustomer' => $subCustomer];
    }

    // ── 1. the user-count chooser on an invoice with a code ──────────────────────────────────

    public function test_changing_the_user_count_keeps_a_fixed_code_fixed(): void
    {
        $this->openUserCount();
        $order = $this->order($this->buyer);
        $code = $this->code($this->shop, ['type' => 'fixed', 'value' => 15000]);
        [$order] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);
        $this->assertSame(85000, (int) $order->amount, 'precondition');

        $this->tap($this->shop, self::BUYER, "ouset:{$order->id}:3");
        $this->assertSame(105000, (int) $order->fresh()->amount, '120 000 − 15 000: a fixed code is not scaled');
        $this->assertSame(120000, (int) $order->fresh()->meta['base_amount']);

        $this->tap($this->shop, self::BUYER, "ouset:{$order->id}:1");
        $this->assertSame(85000, (int) $order->fresh()->amount);
        $this->assertSame(1, (int) $code->fresh()->used_count, 'one reservation through every re-total');
    }

    public function test_a_code_whose_minimum_the_smaller_count_no_longer_meets_is_handed_back_at_the_charge(): void
    {
        $this->openUserCount();
        $order = $this->order($this->buyer);
        $code = $this->code($this->shop, ['min_amount' => 110000, 'per_user_limit' => 1]);

        $this->tap($this->shop, self::BUYER, "ouset:{$order->id}:3");
        [$order] = $this->applyCode($this->shop, self::BUYER, $order->fresh(), $code->code);
        $this->assertSame(108000, (int) $order->amount, 'precondition: 10٪ off 120 000');

        // Back to one user: 100 000 is under the minimum, so the code stays on but takes nothing off.
        $this->tap($this->shop, self::BUYER, "ouset:{$order->id}:1");
        $this->assertSame(100000, (int) $order->fresh()->amount);
        $this->assertSame($code->code, $order->fresh()->discount_code, 'kept on the invoice while it is open');

        $this->tap($this->shop, self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertNotSame('pending', $order->status, 'charged at the same, undiscounted total');
        $this->assertSame(400000, (int) $this->buyer->fresh()->wallet_balance);
        $this->assertNull($order->discount_code, 'a code that took nothing off is not recorded on the sale');
        $this->assertSame(0, $this->redemptions($order), 'its slot went back instead of becoming a redemption');
        $this->assertSame(0, (int) $code->fresh()->used_count);

        // …so the buyer's one use of it is still theirs.
        [$next] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer, ['amount' => 120000]), $code->code);
        $this->assertSame(108000, (int) $next->amount);
    }

    public function test_a_code_still_worth_something_is_kept_as_the_redemption_at_the_charge(): void
    {
        $code = $this->code($this->shop);
        [$order] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $code->code);

        $this->tap($this->shop, self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertNotSame('pending', $order->status);
        $this->assertSame(90000, (int) $order->amount);
        $this->assertSame($code->code, $order->discount_code);
        $this->assertSame(1, $this->redemptions($order));
        $this->assertSame(1, (int) $code->fresh()->used_count);
    }

    public function test_raising_the_count_past_a_minimum_does_not_apply_a_code_that_was_refused_earlier(): void
    {
        $this->openUserCount();
        $order = $this->order($this->buyer);
        $code = $this->code($this->shop, ['min_amount' => 110000]);

        [$order, $said] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);
        $this->assertStringContainsString('حداقل مبلغ خرید', $said);

        $this->tap($this->shop, self::BUYER, "ouset:{$order->id}:3");
        $this->assertSame(120000, (int) $order->fresh()->amount, 'a refused code is not on the invoice to re-apply');
        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    // ── 2. a reservation is released once ────────────────────────────────────────────────────

    public function test_dropping_the_same_code_twice_releases_its_slot_once(): void
    {
        $code = $this->code($this->shop, ['plan_id' => $this->plan->id]);
        [$mine] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $code->code);
        $other = BotUser::where('telegram_id', self::OTHER)->first();
        $this->applyCode($this->shop, self::OTHER, $this->order($other), $code->code);
        $this->assertSame(2, (int) $code->fresh()->used_count, 'precondition');

        $code->update(['plan_id' => $this->planB->id]);
        // Two pay taps on two workers, each holding its own copy of the still-discounted invoice.
        $first = $mine->fresh();
        $second = $mine->fresh();
        $this->assertTrue(OrderPricing::dropOutOfScopeDiscount($first));
        OrderPricing::dropOutOfScopeDiscount($second);

        $this->assertSame(1, (int) $code->fresh()->used_count, "only this invoice's slot came back");
        $this->assertSame(100000, (int) $mine->fresh()->amount);
        $this->assertSame(1, DB::table('discount_code_redemptions')->where('discount_code_id', $code->id)->count());
    }

    // ── 3. the code changes between apply and pay ────────────────────────────────────────────

    public function test_a_code_deleted_between_apply_and_pay_comes_off_at_the_charge(): void
    {
        $code = $this->code($this->shop);
        [$order] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $code->code);
        $this->assertSame(90000, (int) $order->amount, 'precondition');

        $code->delete();
        $body = $this->tap($this->shop, self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertSame('pending', $order->status, 'not charged at the price of a code that no longer exists');
        $this->assertSame(100000, (int) $order->amount);
        $this->assertNull($order->discount_code);
        $this->assertStringContainsString('برداشته شد', $body);
        $this->assertSame(500000, (int) $this->buyer->fresh()->wallet_balance);
    }

    public function test_a_code_that_expired_after_it_was_applied_is_honoured_at_the_charge(): void
    {
        $code = $this->code($this->shop, ['expires_at' => now()->addHour()]);
        [$order] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $code->code);

        $this->travel(2)->hours();
        $this->tap($this->shop, self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertNotSame('pending', $order->status);
        $this->assertSame(90000, (int) $order->amount, 'the price the invoice promised');
        $this->assertSame(1, (int) $code->fresh()->used_count);
    }

    public function test_a_code_typed_onto_an_invoice_another_worker_just_completed_takes_nothing(): void
    {
        $code = $this->code($this->shop);
        $order = $this->order($this->buyer);
        $stale = $order->fresh();                       // what the typing worker loaded: pending
        $order->update(['status' => 'paid']);           // …and the pay tap completed it meanwhile

        $this->assertFalse(app(DiscountEntryScreen::class)->autoApply($this->shop, $this->buyer, $stale, $code->code));

        $order->refresh();
        $this->assertSame(100000, (int) $order->amount, 'the price of a paid sale is not rewritten');
        $this->assertNull($order->discount_code);
        $this->assertSame(0, $this->redemptions($order));
        $this->assertSame(0, (int) $code->fresh()->used_count, 'no use taken off the code');
    }

    // ── 4. a reseller suspended under a wholesale invoice ────────────────────────────────────

    public function test_a_suspended_reseller_cannot_stack_a_code_on_an_invoice_priced_at_wholesale(): void
    {
        $w = $this->resellerWorld();
        ResellerProgram::save($this->shop, ['codes_own' => false]);
        $wholesale = $this->order($w['resUser'], ['amount' => 70000, 'reseller_id' => $w['reseller']->id]);
        $w['reseller']->update(['status' => 'suspended']);
        $code = $this->code($this->shop);

        [$fresh, $said] = $this->applyCode($this->shop, self::RESELLER, $wholesale, $code->code);

        $this->assertSame(70000, (int) $fresh->amount, 'no public code on top of the wholesale price');
        $this->assertStringContainsString('خرید نماینده‌ها فعال نیست', $said);
        $this->assertSame(0, (int) $code->fresh()->used_count);

        // A retail invoice of the same (suspended) person is an ordinary purchase, as before.
        [$retail] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $code->code);
        $this->assertSame(90000, (int) $retail->amount);
    }

    public function test_a_wholesale_invoice_holding_a_code_loses_it_at_the_charge_after_the_suspension(): void
    {
        $w = $this->resellerWorld();
        $code = $this->code($this->shop);
        $wholesale = $this->order($w['resUser'], ['amount' => 70000, 'reseller_id' => $w['reseller']->id]);
        [$order] = $this->applyCode($this->shop, self::RESELLER, $wholesale, $code->code);
        $this->assertSame(63000, (int) $order->amount, 'precondition: OWN on');

        $w['reseller']->update(['status' => 'suspended', 'limits' => ['codes_own' => 'off']]);

        $this->assertTrue(OrderPricing::dropOutOfScopeDiscount($order->fresh()));
        $this->assertSame(70000, (int) $order->fresh()->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    public function test_someone_elses_reseller_id_on_an_order_does_not_close_codes_for_this_buyer(): void
    {
        $w = $this->resellerWorld();
        $w['reseller']->update(['limits' => ['codes_own' => 'off']]);
        $order = $this->order($this->buyer, ['reseller_id' => $w['reseller']->id]);

        $this->assertNull(DiscountCode::closedFor($this->shop, $order, $this->buyer));
    }

    // ── 5. forged taps ───────────────────────────────────────────────────────────────────────

    public function test_a_discount_tap_on_another_customers_order_is_refused(): void
    {
        $other = BotUser::where('telegram_id', self::OTHER)->first();
        $theirs = $this->order($other);

        $body = $this->tap($this->shop, self::BUYER, "discount:{$theirs->id}");

        $this->assertStringContainsString('سفارش نامعتبر', $body);
        $this->assertArrayNotHasKey('awaiting', $this->buyer->fresh()->meta ?? []);

        // A step armed (by whatever means) with their order id still cannot touch it.
        $code = $this->code($this->shop);
        $this->applyCode($this->shop, self::BUYER, $theirs, $code->code);
        $this->assertSame(100000, (int) $theirs->fresh()->amount);
        $this->assertNull($theirs->fresh()->discount_code);
        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    public function test_a_discount_tap_on_an_order_of_another_shop_is_refused(): void
    {
        $w = $this->resellerWorld();
        // The same Telegram account is a customer of the sub-bot as well.
        $twin = BotUser::create(['tenant_id' => $w['sub']->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);
        $subOrder = $this->order($twin);
        $code = $this->code($this->shop);

        $body = $this->tap($this->shop, self::BUYER, "discount:{$subOrder->id}");
        $this->assertStringContainsString('سفارش نامعتبر', $body);

        $this->applyCode($this->shop, self::BUYER, $subOrder, $code->code);
        $this->assertSame(100000, (int) $subOrder->fresh()->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    public function test_a_forged_scope_cycle_for_another_shops_code_changes_nothing(): void
    {
        $w = $this->resellerWorld();
        $theirs = $this->code($w['sub'], ['applies_to' => 'renew']);

        $body = $this->tap($this->shop, self::ADMIN, "dscope:{$theirs->id}");

        $this->assertSame('renew', $theirs->fresh()->applies_to);
        $this->assertStringContainsString('پیدا نشد', $body);

        // …nor can the reseller re-scope the parent's code from their own bot.
        BotUser::create(['tenant_id' => $w['sub']->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $parents = $this->code($this->shop);
        $this->tap($w['sub'], self::RESELLER, "dscope:{$parents->id}");
        $this->assertNull($parents->fresh()->applies_to);
    }

    public function test_the_scope_picker_lists_every_choice_and_sets_the_one_tapped(): void
    {
        $code = $this->code($this->shop, ['applies_to' => 'gift']);   // a value nothing knows

        $picker = $this->tap($this->shop, self::ADMIN, "dscope:{$code->id}");
        foreach (['all', 'new', 'renew', 'topup', 'topup_gb', 'topup_days', 'topup_users'] as $choice) {
            $this->assertStringContainsString("dscopeset:{$code->id}:{$choice}", $picker);
        }
        $this->assertSame('gift', $code->fresh()->applies_to, 'opening the picker changed the code');

        $this->tap($this->shop, self::ADMIN, "dscopeset:{$code->id}:topup_days");
        $this->assertSame('topup_days', $code->fresh()->applies_to);

        $this->tap($this->shop, self::ADMIN, "dscopeset:{$code->id}:all");
        $this->assertNull($code->fresh()->applies_to);
    }

    public function test_a_forged_scope_choice_changes_nothing(): void
    {
        $w = $this->resellerWorld();
        $theirs = $this->code($w['sub'], ['applies_to' => 'renew']);
        $this->tap($this->shop, self::ADMIN, "dscopeset:{$theirs->id}:new");
        $this->assertSame('renew', $theirs->fresh()->applies_to, 'another shop\'s code was re-scoped');

        $mine = $this->code($this->shop, ['applies_to' => 'renew']);
        $this->tap($this->shop, self::ADMIN, "dscopeset:{$mine->id}:gift");
        $this->assertSame('renew', $mine->fresh()->applies_to, 'a value outside the list was written');
    }

    public function test_arescode_for_another_shops_reseller_changes_nothing_and_logs_nothing(): void
    {
        $elsewhere = Tenant::create([
            'slug' => 'dceo'.uniqid(), 'name' => 'Other', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:DCEO', 'bot_username' => 'dceobot', 'branding' => ['admin_ids' => [9999]],
        ]);
        $u = BotUser::create(['tenant_id' => $elsewhere->id, 'telegram_id' => 9998, 'first_name' => 'X']);
        $foreign = Reseller::create([
            'parent_tenant_id' => $elsewhere->id, 'bot_user_id' => $u->id,
            'status' => 'active', 'discount_percent' => 10, 'credit' => 0, 'max_bots' => 1,
        ]);

        $body = $this->tap($this->shop, self::ADMIN, "arescode:{$foreign->id}:own");

        $this->assertSame([], $foreign->fresh()->limits ?? []);
        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(0, AuditLog::where('action', 'reseller.discount_codes_set')->count());
    }

    public function test_a_customer_cannot_flip_the_reseller_switches(): void
    {
        $w = $this->resellerWorld();

        $this->tap($this->shop, self::BUYER, "arescode:{$w['reseller']->id}:own");
        $this->tap($this->shop, self::BUYER, 'rshcode:own');

        $this->assertSame([], $w['reseller']->fresh()->limits ?? []);
        $this->assertTrue(ResellerProgram::forTenant($this->shop->fresh())['codes_own']);
    }

    // ── 6. the audit trail ───────────────────────────────────────────────────────────────────

    public function test_both_switches_leave_an_audit_line(): void
    {
        $w = $this->resellerWorld();

        $this->tap($this->shop, self::ADMIN, "arescode:{$w['reseller']->id}:sub");
        $this->tap($this->shop, self::ADMIN, "arescode:{$w['reseller']->id}:sub");
        $this->tap($this->shop, self::ADMIN, "arescode:{$w['reseller']->id}:sub");
        $this->tap($this->shop, self::ADMIN, 'rshcode:own');

        $lines = AuditLog::where('tenant_id', $this->shop->id)->where('action', 'reseller.discount_codes_set')->orderBy('id')->get();
        $this->assertSame(['on', 'off', 'inherit'], $lines->map(fn ($l) => $l->changes['override'])->all());
        $this->assertSame('sub', $lines->first()->changes['case']);
        $this->assertSame(self::ADMIN, (int) $lines->first()->actor_id);
        $this->assertSame($w['reseller']->id, (int) $lines->first()->subject_id);

        $programme = AuditLog::where('tenant_id', $this->shop->id)->where('action', 'reseller_program.updated')->firstOrFail();
        $this->assertSame(['codes_own' => false], $programme->changes);
    }

    // ── 7. garbage in the JSON ───────────────────────────────────────────────────────────────

    public function test_every_spelling_of_on_and_off_in_the_override_is_honoured_and_junk_is_no_opinion(): void
    {
        $w = $this->resellerWorld();
        $r = $w['reseller'];
        $cases = [
            ['on', true], ['ON', true], [' On ', true], [true, true], [1, true], ['1', true], ['true', true],
            ['off', false], ['OFF', false], [false, false], [0, false], ['0', false], ['false', false],
            [null, null], ['', null], ['maybe', null], [2, null], [['on'], null],
        ];
        foreach ($cases as [$stored, $expected]) {
            $r->update(['limits' => ['codes_own' => $stored]]);
            $this->assertSame($expected, ResellerDiscountCodes::override($r->fresh(), ResellerDiscountCodes::OWN), 'stored '.json_encode($stored));
        }

        // A hand-written `false` really closes the reseller's codes — it used to read as «پیش‌فرض» (on).
        $r->update(['limits' => ['codes_own' => false]]);
        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $this->assertSame(100000, (int) $fresh->amount);
    }

    public function test_a_limits_column_that_is_not_an_array_neither_throws_nor_blocks_the_cycle(): void
    {
        $w = $this->resellerWorld();
        DB::table('resellers')->where('id', $w['reseller']->id)->update(['limits' => json_encode('garbage')]);
        $r = $w['reseller']->fresh();

        $this->assertNull(ResellerDiscountCodes::override($r, ResellerDiscountCodes::SUB));
        $this->assertTrue(ResellerDiscountCodes::allows($r, ResellerDiscountCodes::SUB));

        $this->tap($this->shop, self::ADMIN, "arescode:{$r->id}:sub");
        $this->assertSame(['codes_sub' => 'on'], $r->fresh()->limits);
    }

    public function test_every_spelling_of_off_in_the_programme_closes_it_and_junk_leaves_it_on(): void
    {
        $cases = [
            ['off', false], ['false', false], ['0', false], [0, false], [false, false],
            ['on', true], [true, true], [1, true], [null, true], ['junk', true], [[], true],
        ];
        foreach ($cases as [$stored, $expected]) {
            $this->shop->update(['branding' => array_merge($this->shop->fresh()->branding, ['reseller_program' => ['codes_sub' => $stored]])]);
            $this->assertSame($expected, ResellerProgram::forTenant($this->shop->fresh())['codes_sub'], 'stored '.json_encode($stored));
        }
    }

    // ── 8. whose codes work where ────────────────────────────────────────────────────────────

    public function test_a_resellers_own_code_works_only_in_their_own_bot(): void
    {
        $a = $this->resellerWorld('a');
        $b = $this->resellerWorld('b', self::RESELLER + 1, self::SUB_CUSTOMER + 1);
        $aCode = $this->code($a['sub']);

        [$fresh] = $this->applyCode($a['sub'], self::SUB_CUSTOMER, $this->order($a['subCustomer']), $aCode->code);
        $this->assertSame(90000, (int) $fresh->amount, 'in its own bot');

        [$fresh, $said] = $this->applyCode($b['sub'], self::SUB_CUSTOMER + 1, $this->order($b['subCustomer']), $aCode->code);
        $this->assertSame(100000, (int) $fresh->amount, "not in a sibling reseller's bot");
        $this->assertStringContainsString('نامعتبر', $said);

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $aCode->code);
        $this->assertSame(100000, (int) $fresh->amount, "nor in the parent shop's bot");
        $this->assertSame(1, (int) $aCode->fresh()->used_count);
    }

    public function test_an_auto_offer_does_not_apply_in_a_sub_bot_whose_codes_are_off(): void
    {
        $w = $this->resellerWorld();
        $w['reseller']->update(['limits' => ['codes_sub' => 'off']]);
        $code = $this->code($this->shop);
        $order = $this->order($w['subCustomer']);

        $this->assertFalse(app(DiscountEntryScreen::class)->autoApply($w['sub'], $w['subCustomer'], $order, $code->code));

        $this->assertSame(100000, (int) $order->fresh()->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count);
    }

    public function test_a_hybrid_settlement_drops_a_code_the_reseller_switch_closed_in_between(): void
    {
        $w = $this->resellerWorld();
        // The fixture invoice says 100,000; make that the price this reseller is really quoted, or the
        // charge-time re-quote (OrderPricing::followCatalogue) moves it to their 30٪ rate first.
        $this->plan->update(['price_reseller' => 100000]);
        $this->setWallet($w['resUser'], 50000);
        $code = $this->code($this->shop, ['value' => 20]);
        [$order] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition');

        $this->tap($this->shop, self::RESELLER, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $this->shop->id)->where('meta->hybrid', true)->firstOrFail();
        $this->assertSame(30000, (int) $topup->amount);

        $w['reseller']->update(['limits' => ['codes_own' => 'off']]);
        $topup->payments()->create([
            'tenant_id' => $this->shop->id, 'rail' => 'card', 'amount' => 30000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($topup->fresh());

        $order->refresh();
        $this->assertSame('pending', $order->status);
        $this->assertNull($order->discount_code);
        $this->assertSame(100000, (int) $order->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count);
        $this->assertSame(80000, (int) $w['resUser']->fresh()->wallet_balance, 'the top-up stands, nothing debited');
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    /** @return array{0:Order,1:string} */
    private function applyCode(Tenant $tenant, int $tid, Order $order, string $code): array
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->firstOrFail();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "discount:{$order->id}"])]);

        $said = $this->dispatch($tenant, ['message' => [
            'message_id' => 5, 'date' => 1000, 'text' => $code,
            'chat' => ['id' => $tid, 'type' => 'private'],
            'from' => ['id' => $tid, 'is_bot' => false, 'first_name' => 'B'],
        ]]);

        return [$order->fresh(), $said];
    }

    private function tap(Tenant $tenant, int $from, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
