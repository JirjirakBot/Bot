<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\OrderPricing;
use App\Support\PaymentKeyboard;
use App\Support\ResellerDiscountCodes;
use App\Support\ResellerProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Discount codes on service top-ups, never on wallet top-ups, and the reseller switches.
 *
 * Two gaps closed together because they share one gate (DiscountCode::closedFor / scopeRefusal):
 *
 *  · «افزایش حجم / زمان / کاربر» could not be targeted by a code: `applies_to` had no top-up value
 *    and every plan-bound code refused every top-up (plan_id null). Now there is a `topup` scope and a
 *    plan-bound code reads the topped-up service's plan.
 *  · A reseller could stack a public code on wholesale prices, and the parent could not switch codes
 *    off inside a reseller's bot. Now two switches — OWN (the reseller's purchases in the main bot)
 *    and SUB (the sub-bot's customers) — each with a programme default and a per-reseller override.
 */
class DiscountTopUpAndResellerCodesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7101;

    private const BUYER = 7202;

    private const RESELLER = 7303;

    private const SUB_CUSTOMER = 7404;

    private Tenant $shop;

    private Plan $planA;

    private Plan $planB;

    private Location $loc;

    private Panel $panel;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->shop = Tenant::create([
            'slug' => 'dtr'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DTR', 'bot_username' => 'dtrbot',
            'branding' => ['admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $category = Category::create(['tenant_id' => $this->shop->id, 'name' => '1m', 'is_visible' => true]);
        $this->panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->loc = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $this->panel->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true]);
        $mk = function (string $name) use ($category): Plan {
            $plan = Plan::create([
                'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => $name,
                'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$this->loc->id => ['price_delta' => 0]]);

            return $plan;
        };
        $this->planA = $mk('Alpha');
        $this->planB = $mk('Bravo');
        $this->buyer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 500000]);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────────────────────

    private function code(Tenant $tenant, array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $tenant->id, 'code' => 'OFF'.random_int(100, 999999), 'type' => 'percent',
            'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    /** A live panel-backed service of the buyer, sold on `$plan` (null: an imported sale with no plan). */
    private function service(?Plan $plan, ?BotUser $owner = null): Account
    {
        $owner ??= $this->buyer;
        $sale = Order::create([
            'tenant_id' => $owner->tenant_id, 'bot_user_id' => $owner->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->loc->id],
        ]);

        return Account::create([
            'tenant_id' => $owner->tenant_id, 'bot_user_id' => $owner->id, 'order_id' => $sale->id,
            'panel_id' => $this->panel->id, 'location_id' => $this->loc->id,
            'external_id' => 'e'.random_int(1, 999999), 'sub_token' => 't'.random_int(1, 999999),
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ]);
    }

    /** The shape ServiceTopUpScreen::volumeOrder writes. */
    private function topUp(Account $account): Order
    {
        return Order::create([
            'tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 20],
        ]);
    }

    private function walletTopUp(BotUser $user): Order
    {
        return Order::create([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);
    }

    private function order(BotUser $user, string $type = 'new', ?Plan $plan = null): Order
    {
        return Order::create([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => ($plan ?? $this->planA)->id,
            'type' => $type, 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->loc->id],
        ]);
    }

    /** @return array{reseller:Reseller,resUser:BotUser,sub:Tenant,subCustomer:BotUser} */
    private function resellerWorld(): array
    {
        $resUser = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R', 'role' => 'reseller', 'wallet_balance' => 500000]);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->shop->id, 'bot_user_id' => $resUser->id,
            'status' => 'active', 'discount_percent' => 30, 'credit' => 1000000, 'max_bots' => 1,
        ]);
        $sub = Tenant::create([
            'slug' => 'dtrsub'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:DTRS', 'bot_username' => 'dtrsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        $reseller->update(['tenant_id' => $sub->id]);
        $subCustomer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::SUB_CUSTOMER, 'first_name' => 'S', 'wallet_balance' => 500000]);

        return ['reseller' => $reseller->fresh(), 'resUser' => $resUser, 'sub' => $sub, 'subCustomer' => $subCustomer];
    }

    // ── 1. the «افزایش حجم/زمان» scope ───────────────────────────────────────────────────────

    public function test_a_topup_scoped_code_applies_to_a_service_top_up(): void
    {
        $code = $this->code($this->shop, ['applies_to' => 'topup']);
        $order = $this->topUp($this->service($this->planA));

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);

        $this->assertSame(80000, (int) $fresh->amount);
        $this->assertSame($code->code, $fresh->discount_code);
        $this->assertSame(1, (int) $code->fresh()->used_count, 'reserved at apply-time');
    }

    public function test_a_topup_scoped_code_refuses_a_new_purchase_and_a_renewal(): void
    {
        $code = $this->code($this->shop, ['applies_to' => 'topup']);

        foreach (['new', 'renew'] as $type) {
            [$fresh, $said] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer, $type), $code->code);
            $this->assertSame(100000, (int) $fresh->amount, "{$type} is not a top-up");
            $this->assertStringContainsString('افزایش حجم، زمان یا کاربر', $said);
        }
        $this->assertSame(0, (int) $code->fresh()->used_count, 'a refused code reserves nothing');
    }

    public function test_a_volume_only_code_covers_extra_volume_and_nothing_else(): void
    {
        $code = $this->code($this->shop, ['applies_to' => 'topup_gb']);
        $account = $this->service($this->planA);

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->topUp($account), $code->code);
        $this->assertSame(80000, (int) $fresh->amount, 'a volume-only code refused extra volume');

        foreach (['add_days' => 'زمان', 'add_users' => 'کاربر'] as $key => $what) {
            $other = $this->topUp($account);
            $other->update(['meta' => ['account_id' => $account->id, $key => 5]]);
            [$fresh, $said] = $this->applyCode($this->shop, self::BUYER, $other, $code->code);
            $this->assertSame(100000, (int) $fresh->amount, "a volume-only code took extra {$what}");
            $this->assertStringContainsString('حجم اضافه', $said);
        }
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer, 'renew'), $code->code);
        $this->assertSame(100000, (int) $fresh->amount, 'a volume-only code took a renewal');
    }

    public function test_a_time_only_and_a_user_only_code_each_cover_their_own_add_on(): void
    {
        $account = $this->service($this->planA);
        foreach (['topup_days' => 'add_days', 'topup_users' => 'add_users'] as $scope => $key) {
            $code = $this->code($this->shop, ['applies_to' => $scope]);

            $mine = $this->topUp($account);
            $mine->update(['meta' => ['account_id' => $account->id, $key => 5]]);
            [$fresh] = $this->applyCode($this->shop, self::BUYER, $mine, $code->code);
            $this->assertSame(80000, (int) $fresh->amount, "{$scope} refused its own add-on");

            [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->topUp($account), $code->code);   // extra volume
            $this->assertSame(100000, (int) $fresh->amount, "{$scope} took extra volume");
        }
    }

    public function test_the_combined_add_on_scope_still_covers_all_three(): void
    {
        $account = $this->service($this->planA);
        foreach (['add_gb', 'add_days', 'add_users'] as $key) {
            $order = $this->topUp($account);
            $order->update(['meta' => ['account_id' => $account->id, $key => 5]]);
            [$fresh] = $this->applyCode($this->shop, self::BUYER, $order, $this->code($this->shop, ['applies_to' => 'topup'])->code);
            $this->assertSame(80000, (int) $fresh->amount, "«افزایش حجم/زمان/کاربر» refused {$key}");
        }
    }

    public function test_the_other_scopes_are_unchanged(): void
    {
        $topUp = fn () => $this->topUp($this->service($this->planA));

        // «همه سفارش‌ها» covers a service top-up, as it always did.
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $topUp(), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount);

        // «فقط خرید جدید» / «فقط تمدید» refuse it, and keep covering their own type.
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $topUp(), $this->code($this->shop, ['applies_to' => 'new'])->code);
        $this->assertSame(100000, (int) $fresh->amount);
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $topUp(), $this->code($this->shop, ['applies_to' => 'renew'])->code);
        $this->assertSame(100000, (int) $fresh->amount);

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer, 'new'), $this->code($this->shop, ['applies_to' => 'new'])->code);
        $this->assertSame(80000, (int) $fresh->amount);
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer, 'renew'), $this->code($this->shop, ['applies_to' => 'renew'])->code);
        $this->assertSame(80000, (int) $fresh->amount);
    }

    public function test_a_service_top_up_invoice_offers_the_code_button(): void
    {
        $order = $this->topUp($this->service($this->planA));

        $this->assertStringContainsString("discount:{$order->id}", $this->keyboard($this->shop, $order));
    }

    public function test_the_scope_picker_sets_each_scope_and_the_card_names_it(): void
    {
        $code = $this->code($this->shop);

        foreach (['new', 'renew', 'topup', 'topup_gb', 'topup_days', 'topup_users'] as $scope) {
            $card = $this->tap($this->shop, self::ADMIN, "dscopeset:{$code->id}:{$scope}");
            $this->assertSame($scope, $code->fresh()->applies_to);
            $this->assertStringContainsString(DiscountCode::ORDER_SCOPES[$scope], $card, 'the card names the new scope');
        }
        $card = $this->tap($this->shop, self::ADMIN, "dscopeset:{$code->id}:all");
        $this->assertNull($code->fresh()->applies_to);
        $this->assertStringContainsString('همه سفارش‌ها', $card);
    }

    // ── 2. wallet top-ups are never discountable ─────────────────────────────────────────────

    public function test_a_wallet_top_up_takes_no_code_of_any_scope(): void
    {
        foreach ([null, 'topup'] as $scope) {
            $code = $this->code($this->shop, ['applies_to' => $scope]);
            $order = $this->walletTopUp($this->buyer);

            [$fresh, $said] = $this->applyCode($this->shop, self::BUYER, $order, $code->code);

            $this->assertSame(100000, (int) $fresh->amount, 'scope '.var_export($scope, true));
            $this->assertNull($fresh->discount_code);
            $this->assertStringContainsString('شارژ کیف پول', $said);
            $this->assertSame(0, (int) $code->fresh()->used_count);
        }
    }

    public function test_a_wallet_top_up_has_no_code_button_and_a_crafted_tap_is_refused(): void
    {
        $order = $this->walletTopUp($this->buyer);

        $this->assertStringNotContainsString("discount:{$order->id}", $this->keyboard($this->shop, $order));

        $body = $this->tap($this->shop, self::BUYER, "discount:{$order->id}");
        $this->assertStringContainsString('شارژ کیف پول', $body);
        $this->assertArrayNotHasKey('awaiting', $this->buyer->fresh()->meta ?? [], 'no step armed for a code that cannot apply');
    }

    // ── 3. a plan-bound code on a top-up ─────────────────────────────────────────────────────

    public function test_a_plan_bound_code_applies_to_a_top_up_of_that_plans_service(): void
    {
        $code = $this->code($this->shop, ['plan_id' => $this->planA->id]);

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->topUp($this->service($this->planA)), $code->code);

        $this->assertSame(80000, (int) $fresh->amount);
        $this->assertSame($this->planA->id, DiscountCode::planIdOf($fresh));
    }

    public function test_a_plan_bound_code_refuses_a_top_up_of_another_plans_service(): void
    {
        $code = $this->code($this->shop, ['plan_id' => $this->planA->id]);

        [$fresh, $said] = $this->applyCode($this->shop, self::BUYER, $this->topUp($this->service($this->planB)), $code->code);

        $this->assertSame(100000, (int) $fresh->amount);
        $this->assertStringContainsString('محصول انتخاب‌شده', $said);
    }

    public function test_a_plan_bound_code_refuses_a_top_up_whose_service_plan_cannot_be_told(): void
    {
        $code = $this->code($this->shop, ['plan_id' => $this->planA->id]);

        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->topUp($this->service(null)), $code->code);

        $this->assertSame(100000, (int) $fresh->amount, 'an unknown plan fails closed');
    }

    public function test_a_top_up_code_re_scoped_after_it_was_applied_comes_off_at_payment(): void
    {
        $code = $this->code($this->shop, ['plan_id' => $this->planA->id]);
        [$order] = $this->applyCode($this->shop, self::BUYER, $this->topUp($this->service($this->planA)), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition');

        $code->update(['plan_id' => $this->planB->id]);
        $body = $this->tap($this->shop, self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertSame('pending', $order->status);
        $this->assertSame(100000, (int) $order->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count);
        $this->assertStringContainsString('برداشته شد', $body);
    }

    // ── 4. the reseller's OWN purchases ──────────────────────────────────────────────────────

    public function test_by_default_a_reseller_may_still_use_a_code_on_their_own_purchase(): void
    {
        $w = $this->resellerWorld();
        $order = $this->order($w['resUser']);

        $this->assertStringContainsString("discount:{$order->id}", $this->keyboard($this->shop, $order));
        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $order, $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount);
    }

    public function test_the_programme_switch_closes_codes_on_a_resellers_own_purchase(): void
    {
        $w = $this->resellerWorld();
        ResellerProgram::save($this->shop, ['codes_own' => false]);
        $order = $this->order($w['resUser']);
        $code = $this->code($this->shop);

        $this->assertStringNotContainsString("discount:{$order->id}", $this->keyboard($this->shop, $order), 'button hidden');
        [$fresh, $said] = $this->applyCode($this->shop, self::RESELLER, $order, $code->code);
        $this->assertSame(100000, (int) $fresh->amount);
        $this->assertStringContainsString('خرید نماینده‌ها فعال نیست', $said);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'nothing reserved');

        // An ordinary customer of the same shop is not a reseller and keeps their codes.
        [$fresh] = $this->applyCode($this->shop, self::BUYER, $this->order($this->buyer), $code->code);
        $this->assertSame(80000, (int) $fresh->amount);
    }

    public function test_the_per_reseller_override_beats_the_programme_either_way(): void
    {
        $w = $this->resellerWorld();
        $r = $w['reseller'];

        // Programme OFF, this reseller ON.
        ResellerProgram::save($this->shop, ['codes_own' => false]);
        $r->update(['limits' => ['codes_own' => 'on']]);
        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount, 'override on');

        // Programme ON, this reseller OFF.
        ResellerProgram::save($this->shop, ['codes_own' => true]);
        $r->update(['limits' => ['codes_own' => 'off']]);
        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $this->assertSame(100000, (int) $fresh->amount, 'override off');

        // Back to «پیش‌فرض»: follows the programme, live.
        $r->update(['limits' => []]);
        ResellerProgram::save($this->shop, ['codes_own' => false]);
        $this->assertFalse(ResellerDiscountCodes::allows($r->fresh(), ResellerDiscountCodes::OWN));
        ResellerProgram::save($this->shop, ['codes_own' => true]);
        $this->assertTrue(ResellerDiscountCodes::allows($r->fresh(), ResellerDiscountCodes::OWN));
    }

    public function test_a_suspended_reseller_is_an_ordinary_customer_again(): void
    {
        $w = $this->resellerWorld();
        ResellerProgram::save($this->shop, ['codes_own' => false]);
        $w['reseller']->update(['status' => 'suspended']);

        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount, 'not buying at reseller prices, so nothing to stack on');
    }

    public function test_switching_own_codes_off_after_one_was_applied_takes_it_off_at_payment(): void
    {
        $w = $this->resellerWorld();
        // The fixture invoice says 100,000; make that the price this reseller is really quoted, or the
        // charge-time re-quote (OrderPricing::followCatalogue) moves it to their 30٪ rate first.
        $this->planA->update(['price_reseller' => 100000]);
        $code = $this->code($this->shop);
        [$order] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition');
        $this->assertSame(1, (int) $code->fresh()->used_count);

        ResellerProgram::save($this->shop, ['codes_own' => false]);

        // The invoice on screen now offers only to take it off.
        $kb = $this->keyboard($this->shop, $order->fresh());
        $this->assertStringContainsString("discrm:{$order->id}", $kb);
        $this->assertStringNotContainsString("discount:{$order->id}", $kb);

        $body = $this->tap($this->shop, self::RESELLER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertSame('pending', $order->status, 'not charged at the discounted price');
        $this->assertSame(100000, (int) $order->amount);
        $this->assertNull($order->discount_code);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the reserved slot went back');
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
        $this->assertStringContainsString('برداشته شد', $body);
    }

    public function test_reprice_does_not_re_apply_a_code_the_reseller_switch_now_forbids(): void
    {
        $w = $this->resellerWorld();
        [$order] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $w['reseller']->update(['limits' => ['codes_own' => 'off']]);

        [$amount] = OrderPricing::reprice($order->fresh(), 200000, $order->meta ?? []);

        $this->assertSame(200000, $amount);
    }

    // ── 5. codes inside the reseller's bot ───────────────────────────────────────────────────

    public function test_by_default_codes_work_in_the_resellers_bot(): void
    {
        $w = $this->resellerWorld();
        $order = $this->order($w['subCustomer']);

        $this->assertStringContainsString("discount:{$order->id}", $this->keyboard($w['sub'], $order));
        [$fresh] = $this->applyCode($w['sub'], self::SUB_CUSTOMER, $order, $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount, "the parent's code works in the sub-bot");
    }

    public function test_the_programme_switch_closes_every_code_in_the_resellers_bot(): void
    {
        $w = $this->resellerWorld();
        ResellerProgram::save($this->shop, ['codes_sub' => false]);

        $order = $this->order($w['subCustomer']);
        $this->assertStringNotContainsString("discount:{$order->id}", $this->keyboard($w['sub'], $order), 'button hidden');

        // The parent's code and the reseller's own code alike.
        foreach ([$this->code($this->shop), $this->code($w['sub'])] as $code) {
            [$fresh, $said] = $this->applyCode($w['sub'], self::SUB_CUSTOMER, $this->order($w['subCustomer']), $code->code);
            $this->assertSame(100000, (int) $fresh->amount);
            $this->assertStringContainsString('در این ربات فعال نیست', $said);
        }

        // The crafted / stale button says so instead of arming a step.
        $body = $this->tap($w['sub'], self::SUB_CUSTOMER, "discount:{$order->id}");
        $this->assertStringContainsString('در این ربات فعال نیست', $body);
    }

    public function test_the_sub_override_beats_the_programme_either_way(): void
    {
        $w = $this->resellerWorld();

        ResellerProgram::save($this->shop, ['codes_sub' => false]);
        $w['reseller']->update(['limits' => ['codes_sub' => 'on']]);
        [$fresh] = $this->applyCode($w['sub'], self::SUB_CUSTOMER, $this->order($w['subCustomer']), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount, 'override on');

        ResellerProgram::save($this->shop, ['codes_sub' => true]);
        $w['reseller']->update(['limits' => ['codes_sub' => 'off']]);
        [$fresh] = $this->applyCode($w['sub'], self::SUB_CUSTOMER, $this->order($w['subCustomer']), $this->code($this->shop)->code);
        $this->assertSame(100000, (int) $fresh->amount, 'override off');
    }

    public function test_the_two_switches_are_independent(): void
    {
        $w = $this->resellerWorld();

        // OWN off leaves the sub-bot's customers alone…
        $w['reseller']->update(['limits' => ['codes_own' => 'off']]);
        [$fresh] = $this->applyCode($w['sub'], self::SUB_CUSTOMER, $this->order($w['subCustomer']), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount);

        // …and SUB off leaves the reseller's own purchases alone.
        $w['reseller']->update(['limits' => ['codes_sub' => 'off']]);
        [$fresh] = $this->applyCode($this->shop, self::RESELLER, $this->order($w['resUser']), $this->code($this->shop)->code);
        $this->assertSame(80000, (int) $fresh->amount);
    }

    public function test_the_sub_bots_code_list_says_when_codes_are_off_there(): void
    {
        $w = $this->resellerWorld();
        BotUser::create(['tenant_id' => $w['sub']->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);

        $this->assertStringNotContainsString('خاموش کرده است', $this->tap($w['sub'], self::RESELLER, 'admin:discounts'));

        $w['reseller']->update(['limits' => ['codes_sub' => 'off']]);
        $this->assertStringContainsString('خاموش کرده است', $this->tap($w['sub'], self::RESELLER, 'admin:discounts'));
    }

    // ── 6. the admin switches ────────────────────────────────────────────────────────────────

    public function test_the_programme_switches_toggle_from_the_reseller_settings(): void
    {
        $body = $this->tap($this->shop, self::ADMIN, 'rshub');
        $this->assertStringContainsString('rshcode:own', $body);
        $this->assertStringContainsString('rshcode:sub', $body);

        $this->tap($this->shop, self::ADMIN, 'rshcode:own');
        $this->assertFalse(ResellerProgram::forTenant($this->shop->fresh())['codes_own']);
        $this->assertTrue(ResellerProgram::forTenant($this->shop->fresh())['codes_sub'], 'only the one tapped');

        $this->tap($this->shop, self::ADMIN, 'rshcode:own');
        $this->assertTrue(ResellerProgram::forTenant($this->shop->fresh())['codes_own']);
    }

    public function test_the_reseller_card_cycles_inherit_on_off(): void
    {
        $w = $this->resellerWorld();
        $r = $w['reseller'];

        $body = $this->tap($this->shop, self::ADMIN, "adminres:{$r->id}");
        $this->assertStringContainsString("arescode:{$r->id}:own", $body);
        $this->assertStringContainsString("arescode:{$r->id}:sub", $body);
        $this->assertStringContainsString('پیش‌فرض (روشن)', $body);

        foreach (['on', 'off', null] as $expected) {
            $this->tap($this->shop, self::ADMIN, "arescode:{$r->id}:sub");
            $this->assertSame($expected, $r->fresh()->limits['codes_sub'] ?? null);
        }
        $this->assertArrayNotHasKey('codes_own', $r->fresh()->limits ?? [], 'only the one tapped');
    }

    public function test_the_override_keeps_the_resellers_other_limits(): void
    {
        $w = $this->resellerWorld();
        $w['reseller']->update(['limits' => ['hidden_panels' => [$this->panel->id]]]);

        $this->tap($this->shop, self::ADMIN, "arescode:{$w['reseller']->id}:own");

        $this->assertSame([$this->panel->id], $w['reseller']->fresh()->limits['hidden_panels']);
    }

    public function test_a_stale_or_forged_case_matches_no_handler(): void
    {
        $w = $this->resellerWorld();

        $this->tap($this->shop, self::ADMIN, "arescode:{$w['reseller']->id}:all");
        $this->tap($this->shop, self::ADMIN, 'rshcode:all');

        $this->assertSame([], $w['reseller']->fresh()->limits ?? []);
        $this->assertTrue(ResellerProgram::forTenant($this->shop->fresh())['codes_own']);
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function keyboard(Tenant $tenant, Order $order): string
    {
        return json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:main'), JSON_UNESCAPED_UNICODE);
    }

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
