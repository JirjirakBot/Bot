<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\ReplyNav;
use App\Bot\Screens\DiscountEntryScreen;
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
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\CustomServiceName;
use App\Support\InvoiceView;
use App\Support\ReceiptNotice;
use App\Support\UserCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The «impossible» cases around the custom build and the user count chosen at purchase.
 *
 * Every forged, stale, cross-shop and mid-flight path a customer or a seller can reach, and the money
 * questions behind them: a receipt already filed for the old total, a plan whose count moved after the
 * invoice, the wholesale a reseller owes for users its customer bought, a price typo that overflowed.
 */
class CustomServiceUserCountEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 700;

    private const OTHER = 701;

    private Tenant $tenant;

    private Panel $xui;

    private Panel $marzban;

    private Location $lx;

    private Location $lm;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'cse', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CSE', 'bot_username' => 'csebot', 'webhook_secret' => 'cse',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'price_per_gb' => 1000, 'price_per_day' => 100, 'price_per_user' => 10000,
                UserCount::KEY => ['custom' => true, 'buy' => true],
                'custom_limits' => ['max_users' => 5, 'base_users' => 1],
            ],
            'switches' => ['custom_service' => true, 'service_name' => false],
        ]);
        foreach ([self::ADMIN => 'Admin', self::CUSTOMER => 'C', self::OTHER => 'O'] as $tid => $name) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $tid, 'first_name' => $name]);
        }

        $this->xui = $this->panel($this->tenant, 'XUI', '3x-ui');
        $this->marzban = $this->panel($this->tenant, 'MZ', 'marzban');
        $this->lx = $this->location($this->xui, 'DE');
        $this->lm = $this->location($this->marzban, 'FI');

        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'Monthly',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'ip_limit' => 1,
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->lx->id => ['price_delta' => 0]]);
    }

    private function panel(Tenant $tenant, string $name, string $type): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => $name,
            'base_url' => 'http://'.strtolower($name).$tenant->id.'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function location(Panel $panel, string $name): Location
    {
        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => $name, 'external_ref' => (string) $panel->id,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function brand(array $changes, ?Tenant $tenant = null): void
    {
        $tenant ??= $this->tenant;
        $tenant->update(['branding' => array_merge($tenant->fresh()->branding ?? [], $changes)]);
        $tenant->refresh();
    }

    private function user(int $tid = self::CUSTOMER, ?Tenant $tenant = null): BotUser
    {
        return BotUser::where('tenant_id', ($tenant ?? $this->tenant)->id)->where('telegram_id', $tid)->firstOrFail();
    }

    private function tap(string $data, int $from = self::CUSTOMER, ?Tenant $tenant = null): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], $tenant);
    }

    private function type(string $text, int $from = self::CUSTOMER, ?Tenant $tenant = null): string
    {
        return $this->dispatch(['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]], $tenant);
    }

    private function dispatch(array $payload, ?Tenant $tenant = null): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, ($tenant ?? $this->tenant)->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** A pending plan order on the 3x-ui location, through the real invoice tap. */
    private function planOrder(): Order
    {
        $this->tap("buypp:{$this->lx->panel_id}:{$this->plan->id}");

        return Order::where('tenant_id', $this->tenant->id)->where('plan_id', $this->plan->id)->latest('id')->firstOrFail();
    }

    private function cardPayment(Order $order, array $extra = []): Payment
    {
        return Payment::create(array_merge([
            'tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => (int) $order->amount, 'expected_amount' => (int) $order->amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ], $extra));
    }

    // ── 1. a receipt already filed for the old total ────────────────────────────────────────

    public function test_the_count_cannot_change_while_a_receipt_for_the_old_total_awaits_review(): void
    {
        $order = $this->planOrder();
        $receipt = $this->cardPayment($order, ['receipt_path' => 'photo-file-id']);

        $out = $this->tap("ouset:{$order->id}:3");

        $this->assertStringContainsString('در حال بررسی', $out);
        $this->assertSame(100000, (int) $order->fresh()->amount, 'the total the customer transferred stands');
        $this->assertArrayNotHasKey('ip_limit', $order->fresh()->meta);
        $this->assertSame('pending', $receipt->fresh()->status, 'the receipt stays in the review queue');
        $this->assertSame(100000, (int) $receipt->fresh()->expected_amount);

        // Rejected (or approved) and gone from the queue, the chooser works again.
        $receipt->update(['status' => 'failed']);
        $this->tap("ouset:{$order->id}:3");
        $this->assertSame(120000, (int) $order->fresh()->amount);
    }

    public function test_an_invoice_nobody_paid_yet_is_retired_when_the_total_moves(): void
    {
        $order = $this->planOrder();
        $open = $this->cardPayment($order);

        $this->tap("ouset:{$order->id}:2");

        $this->assertSame(110000, (int) $order->fresh()->amount);
        $this->assertSame('failed', $open->fresh()->status, 'a card invoice for the old total must not be matchable');
        $this->assertNull($open->fresh()->expected_amount);
    }

    // ── 2. forged counts and foreign orders ─────────────────────────────────────────────────

    public function test_forged_counts_never_move_the_total(): void
    {
        $order = $this->planOrder();

        foreach (['0', '-1', 'abc', '99999999999999999999', '6', '3.5', ''] as $n) {
            $this->tap("ouset:{$order->id}:{$n}");
            $this->assertSame(100000, (int) $order->fresh()->amount, "ouset:{$order->id}:{$n} must be refused");
            $this->assertArrayNotHasKey('ip_limit', $order->fresh()->meta);
        }
    }

    public function test_a_paid_order_and_another_shops_order_are_out_of_reach(): void
    {
        $order = $this->planOrder();
        $order->update(['status' => 'paid']);
        $this->tap("ouset:{$order->id}:3");
        $this->assertSame(100000, (int) $order->fresh()->amount);
        $this->assertArrayNotHasKey('ip_limit', $order->fresh()->meta);

        // The same Telegram account in another shop, with an order id that exists only there.
        $other = Tenant::create([
            'slug' => 'oth', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:OTH', 'bot_username' => 'othbot', 'webhook_secret' => 'oth',
            'branding' => ['admin_ids' => [1], 'price_per_user' => 1, UserCount::KEY => ['buy' => true]],
        ]);
        $theirs = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $foreign = Order::create([
            'tenant_id' => $other->id, 'bot_user_id' => $theirs->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->lx->id],
        ]);
        $this->tap("ouset:{$foreign->id}:3");
        $this->tap("ousers:{$foreign->id}");
        $this->assertSame(100000, (int) $foreign->fresh()->amount);
        $this->assertArrayNotHasKey('ip_limit', $foreign->fresh()->meta);
    }

    // ── 3. a discount with a minimum, followed up and down ─────────────────────────────────

    public function test_a_min_amount_code_follows_the_count_up_and_down(): void
    {
        $order = $this->planOrder();
        DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'BIG', 'type' => 'percent', 'value' => 10,
            'min_amount' => 115000, 'is_active' => true,
        ]);

        $this->tap("ouset:{$order->id}:3");   // 120 000 — above the minimum
        $this->assertTrue(app(DiscountEntryScreen::class)->autoApply($this->tenant, $this->user(), $order->fresh(), 'BIG'));
        $this->assertSame(108000, (int) $order->fresh()->amount);

        $this->tap("ouset:{$order->id}:1");   // back to 100 000 — the code no longer covers it
        $this->assertSame(100000, (int) $order->fresh()->amount, 'never a discount the minimum no longer allows');
        $this->assertSame(100000, (int) $order->fresh()->meta['base_amount']);

        $this->tap("ouset:{$order->id}:4");   // 130 000 — covered again, off the NEW base
        $this->assertSame(117000, (int) $order->fresh()->amount);
    }

    // ── 4. provisioning against a plan that moved ──────────────────────────────────────────

    public function test_a_chosen_count_is_never_built_below_what_the_plan_now_gives(): void
    {
        $order = $this->planOrder();
        $this->tap("ouset:{$order->id}:3");
        $order->refresh()->update(['status' => 'paid']);

        // The seller raised the plan to 5 users after the customer paid for 3.
        $this->plan->update(['ip_limit' => 5]);
        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame(5, end(FakePanelAdapter::$createdSpecs)->ipLimit);
        $this->assertSame(5, (int) $account->fresh()->ip_limit);

        // …or made it unlimited: unlimited, not the 3 bought as an upgrade over 1.
        $second = $this->planOrder();
        $this->plan->update(['ip_limit' => 1]);
        $this->tap("ouset:{$second->id}:3");
        $second->refresh()->update(['status' => 'paid']);
        $this->plan->update(['ip_limit' => 0]);
        app(ProvisioningService::class)->provision($second->fresh());
        $this->assertSame(0, (int) end(FakePanelAdapter::$createdSpecs)->ipLimit);

        // The ordinary case is untouched: the plan's own 1, the 3 paid for.
        $third = $this->planOrder();
        $this->plan->update(['ip_limit' => 1]);
        $this->tap("ouset:{$third->id}:3");
        $third->refresh()->update(['status' => 'paid']);
        app(ProvisioningService::class)->provision($third->fresh());
        $this->assertSame(3, end(FakePanelAdapter::$createdSpecs)->ipLimit);
    }

    public function test_extra_users_bought_later_stack_on_the_chosen_count(): void
    {
        $order = $this->planOrder();
        $this->tap("ouset:{$order->id}:3");
        $order->refresh()->update(['status' => 'paid']);
        $account = app(ProvisioningService::class)->provision($order->fresh());

        $topup = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'paid', 'amount' => 20000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_users' => 2],
        ]);
        app(ProvisioningService::class)->addUsers($topup);

        $this->assertSame(5, (int) $account->fresh()->ip_limit);
        $this->assertSame(5, FakePanelAdapter::$ipLimits[(string) $account->external_id]);
    }

    // ── 5. what the reviewer sees ───────────────────────────────────────────────────────────

    public function test_the_receipt_caption_shows_the_count_and_no_phantom_price_change(): void
    {
        $order = $this->planOrder();
        $this->tap("ouset:{$order->id}:3");
        $payment = $this->cardPayment($order->fresh(), ['receipt_path' => 'photo']);

        $caption = ReceiptNotice::caption($payment->fresh());
        $this->assertStringContainsString('تعداد کاربر', $caption, 'the users the amount pays for');
        $this->assertStringContainsString('۳', $caption);
        $this->assertStringNotContainsString('قیمت این پلن از زمان ثبت سفارش تغییر کرده', $caption,
            'the extra users are not a price change of the plan');

        // A real price change is still reported.
        $this->plan->update(['price_retail' => 150000]);
        $this->assertStringContainsString('قیمت این پلن از زمان ثبت سفارش تغییر کرده', ReceiptNotice::caption($payment->fresh()));
    }

    // ── 6. the reseller's wholesale ────────────────────────────────────────────────────────

    public function test_a_sub_bot_sale_bills_the_reseller_for_the_extra_users_its_customer_bought(): void
    {
        Queue::fake();
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'S', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->tenant->id, 'bot_token' => '1:SUB', 'bot_username' => 'subbot', 'webhook_secret' => 'sub',
            'branding' => ['admin_ids' => [5]],
        ]);
        $owner = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'bot_user_id' => $owner->id, 'parent_tenant_id' => $this->tenant->id, 'tenant_id' => $sub->id,
            'tier' => 'bronze', 'credit' => 1000000, 'discount_percent' => 20, 'status' => 'active',
        ]);
        $buyer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::OTHER, 'first_name' => 'B']);

        // A sub-bot customer's plan order with two extra users chosen — the meta ouset writes.
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 120000, 'currency' => 'IRT',
            'meta' => [
                'location_id' => $this->lx->id, 'base_amount' => 120000,
                'ip_limit' => 3, 'users_extra' => 2, 'users_charge' => 20000, 'users_list' => 20000,
            ],
        ]);

        $wholesale = app(PricingService::class)->planPrice($this->plan, $this->lx, $reseller);
        $this->assertSame(80000, $wholesale);

        app(OrderService::class)->markPaid($order);

        // 80 000 for the plan, and the 20 000 of users at the same 20% off.
        $this->assertSame(1000000 - 80000 - 16000, (int) $reseller->fresh()->credit);
        $this->assertSame(96000, (int) $order->fresh()->meta['reseller_cost']);

        // Undone, all of it comes back.
        app(OrderService::class)->reverseResellerCharge($order->fresh());
        $this->assertSame(1000000, (int) $reseller->fresh()->credit);

        // A renewal of the same service carries no users and bills the plan alone.
        $renew = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->lx->id],
        ]);
        app(OrderService::class)->markPaid($renew);
        $this->assertSame(80000, (int) $renew->fresh()->meta['reseller_cost']);

        // The point-of-sale guard asks the same figure: a reseller who can cover the plan but not the
        // users is refused before the sale, not suspended after it.
        $reseller->update(['credit' => 90000]);
        $this->assertNull(app(OrderService::class)->resellerSaleBlockForOrder($sub, $renew->fresh()));
        $order->update(['status' => 'pending', 'meta' => array_diff_key($order->fresh()->meta, ['reseller_charged' => 1, 'reseller_charge_reversed' => 1, 'reseller_cost' => 1])]);
        $this->assertNotNull(app(OrderService::class)->resellerSaleBlockForOrder($sub, $order->fresh()));
    }

    // ── 7. the seller's numbers ────────────────────────────────────────────────────────────

    public function test_a_server_price_typo_is_refused_instead_of_overflowing_the_invoice(): void
    {
        $this->tap("peset:cgb:{$this->xui->id}", self::ADMIN);
        $out = $this->type('99999999999999999999', self::ADMIN);
        $this->assertStringContainsString('عدد معتبر نیست', $out);
        $this->assertNull($this->xui->fresh()->customPerGb(), 'nothing stored');
        $this->assertSame("pefield:cgb:{$this->xui->id}", $this->user(self::ADMIN)->meta['awaiting'], 'asked again');

        // A huge figure that got into the JSON some other way is clamped on the way out, and a
        // custom build on the server still prices as an int.
        $this->xui->update(['meta' => ['custom_per_gb' => PHP_INT_MAX]]);
        $this->assertSame(Panel::CUSTOM_PRICE_MAX, $this->xui->fresh()->customPerGb());
        $price = app(PricingService::class)->customPrice($this->tenant, 100000, 3650, null, '3x-ui', $this->xui->fresh());
        $this->assertSame(100000 * Panel::CUSTOM_PRICE_MAX + 3650 * 100, $price);
    }

    public function test_the_users_range_wizard_refuses_a_minimum_above_the_maximum(): void
    {
        $this->tap('cslimset:max_users', self::ADMIN);
        $this->type('3', self::ADMIN);
        $this->tap('cslimset:min_users', self::ADMIN);
        $this->type('4', self::ADMIN);

        $range = UserCount::range($this->tenant->fresh());
        $this->assertSame(3, $range['max']);
        $this->assertSame(1, $range['min'], 'a minimum above the maximum is refused');

        // The included count has no partner and may sit above the ceiling.
        $this->tap('cslimset:base_users', self::ADMIN);
        $this->type('5', self::ADMIN);
        $this->assertSame(5, UserCount::range($this->tenant->fresh())['base']);
    }

    // ── 8. the custom build, mid-flight ────────────────────────────────────────────────────

    public function test_a_server_switched_off_between_the_count_grid_and_the_tap_builds_nothing(): void
    {
        $user = $this->user();
        $user->update(['meta' => ['custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'a']]]);
        $this->assertStringContainsString('customusr:3', $this->tap("customloc:{$this->lx->id}"));

        $this->xui->update(['meta' => ['custom_off' => true]]);
        $this->tap('customusr:3');
        $this->assertSame(0, Order::where('tenant_id', $this->tenant->id)->count());

        // Marzban never asks, and never stamps a count.
        $this->xui->update(['meta' => []]);
        $user->fresh()->update(['meta' => ['custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'a']]]);
        $this->assertStringNotContainsString('customusr:', $this->tap("customloc:{$this->lm->id}"));
        $order = Order::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->assertArrayNotHasKey('ip_limit', $order->meta);
        $this->assertNull(UserCount::planChoice($this->tenant, $order), 'nor a chooser on its invoice');
    }

    public function test_a_location_closed_or_deleted_mid_wizard_builds_nothing(): void
    {
        // Entered from the location page, then the location stopped selling before the last answer.
        $this->tap("custom:loc:{$this->lx->id}");
        $this->type('10');
        $this->type('30');
        $this->lx->update(['sale_enabled' => false]);
        $this->type('ali');
        $this->assertSame(0, Order::where('tenant_id', $this->tenant->id)->count());
        $this->assertStringContainsString('در دسترس نیست', $this->tap("custom:loc:{$this->lx->id}"), 'and a fresh entry is refused');

        // …or was deleted outright, between the grid and the count.
        $this->lx->update(['sale_enabled' => true]);
        $this->user()->update(['meta' => ['custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'a']]]);
        $this->tap("customloc:{$this->lx->id}");
        $this->plan->locations()->detach();
        $this->lx->delete();
        $this->tap('customusr:2');
        $this->assertSame(0, Order::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_the_custom_build_count_is_priced_above_the_base_and_its_extra_bought_users_stack(): void
    {
        $user = $this->user();
        $user->update(['meta' => ['custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'a']]]);
        $this->tap("customloc:{$this->lx->id}");
        $this->tap('customusr:4');

        $order = Order::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->assertSame(10 * 1000 + 30 * 100 + 3 * 10000, (int) $order->amount);
        $this->assertNull(UserCount::planChoice($this->tenant, $order), 'a custom build has no invoice chooser on top');

        $order->update(['status' => 'paid']);
        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame(4, (int) $account->fresh()->ip_limit);
    }

    // ── 9. the name ─────────────────────────────────────────────────────────────────────────

    public function test_the_custom_name_survives_html_premium_emoji_empty_and_length(): void
    {
        $this->brand(['texts' => ['custom_service_name' => '<b>VIP</b> & co']]);
        $this->assertSame('<b>VIP</b> & co', CustomServiceName::of($this->tenant));
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'type' => 'new', 'status' => 'pending',
            'amount' => 1000, 'currency' => 'IRT', 'meta' => ['custom' => true, 'custom_gb' => 1, 'custom_days' => 1, 'location_id' => $this->lx->id],
        ]);
        $invoice = InvoiceView::text($order);
        $this->assertStringContainsString('&lt;b&gt;VIP&lt;/b&gt; &amp; co', $invoice, 'escaped in the HTML invoice');
        $this->assertStringNotContainsString('<b>VIP</b>', $invoice);

        $this->brand(['texts' => ['custom_service_name' => '<tg-emoji emoji-id="5368324170671202286">⭐</tg-emoji> ویژه']]);
        $this->assertSame('⭐ ویژه', CustomServiceName::of($this->tenant), 'premium markup reduced to its glyph in a sentence');

        $this->brand(['texts' => ['custom_service_name' => "   \n  "]]);
        $this->assertSame('سرویس دلخواه', CustomServiceName::of($this->tenant), 'blank falls back to the default');

        $this->brand(['texts' => ['custom_service_name' => str_repeat('ب', 100)]]);
        $this->assertSame(CustomServiceName::MAX, mb_strlen(CustomServiceName::of($this->tenant)));
        $this->assertStringContainsString('custom:start', $this->tap('menu:buy'), 'a long name still draws a working button');
    }

    public function test_the_renamed_button_on_the_bottom_keyboard_still_starts_the_wizard(): void
    {
        $this->brand(['reply_menu' => ['enabled' => true], 'texts' => ['custom_service_name' => 'پکیج ویژه', 'custom_service_button' => '✨ {name}']]);

        $this->type('🛒 خرید سرویس');
        $map = $this->user()->meta[ReplyNav::MAP] ?? [];
        $this->assertSame('custom:start', $map['✨ پکیج ویژه'] ?? null, 'the renamed label is on the bottom keyboard');

        $out = $this->type('✨ پکیج ویژه');
        $this->assertSame('customgb', $this->user()->meta['awaiting'] ?? null, 'the tap on the renamed button starts the wizard');
        $this->assertStringContainsString('✨ پکیج ویژه', $out);
    }

    // ── 10. an admin, on one service ────────────────────────────────────────────────────────

    public function test_a_panel_that_refuses_the_count_leaves_no_audit_line_and_tells_nobody_it_worked(): void
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $this->lx->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'panel_id' => $this->xui->id,
            'order_id' => $order->id, 'location_id' => $this->lx->id, 'external_id' => 'svcF', 'status' => 'active', 'ip_limit' => 2,
            'expires_at' => now()->addDays(10),
        ]);
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new class($panel) extends FakePanelAdapter
                {
                    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
                    {
                        throw new RuntimeException('panel down');
                    }
                };
            }
        });

        $this->tap("asvcusers:{$account->id}", self::ADMIN);
        $out = $this->type('5', self::ADMIN);

        $this->assertStringContainsString('نپذیرفت', $out);
        $this->assertStringNotContainsString('"chat_id":'.self::CUSTOMER, $out, 'the customer is not told of a change that did not happen');
        $this->assertSame(2, (int) $account->fresh()->ip_limit);
        $this->assertSame(0, AuditLog::where('tenant_id', $this->tenant->id)->where('action', 'service.ip_limit_set')->count());
        $this->assertSame("asvcusers:{$account->id}", $this->user(self::ADMIN)->meta['awaiting'], 'armed to try again');
    }

    public function test_a_count_set_by_an_admin_is_told_to_the_customer_and_survives_a_renewal(): void
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $this->lx->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'panel_id' => $this->xui->id,
            'order_id' => $order->id, 'location_id' => $this->lx->id, 'external_id' => 'svcR', 'status' => 'active', 'ip_limit' => 1,
            'expires_at' => now()->addDays(10),
        ]);

        $this->tap("asvcusers:{$account->id}", self::ADMIN);
        $out = $this->type('3', self::ADMIN);
        $this->assertStringContainsString((string) self::CUSTOMER, $out, 'a message to the customer');
        $this->assertSame(3, FakePanelAdapter::$ipLimits['svcR']);

        FakePanelAdapter::$ipLimits = [];
        app(ProvisioningService::class)->renew(Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $this->lx->id],
        ]));
        $this->assertSame(3, (int) $account->fresh()->ip_limit);
        $this->assertSame([], FakePanelAdapter::$ipLimits, 'a renewal does not reset the count to the plan\'s');
    }
}
