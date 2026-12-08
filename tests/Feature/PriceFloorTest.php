<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\PricingService;
use App\Support\OrderPricing;
use App\Support\PriceFloor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🛡 سقف تخفیف» — the floor under a price that nothing used to enforce.
 *
 * Both places that applied a code ended in `max(0, $base - $off)` and neither asked whether `$off`
 * was a sane thing to give away. Two ways that bites:
 *
 *  · «۵۰۰٬۰۰۰ تومان تخفیف», written for annual plans and typed by somebody buying the 200 000
 *    monthly one, produced a zero-toman invoice — a provisioned service, a panel seat consumed, and
 *    no money taken.
 *  · A 50٪ loyalty tier under a 70٪ campaign code leaves the customer paying 15٪ of the list price.
 *    Neither number looks wrong on the screen where it was typed, and the group discount is applied
 *    in PricingService before a code exists, so no per-code cap can see it.
 *
 * The ceiling is therefore read against the LIST price rather than the base the code happens to be
 * computed on. The default of 100 is «no ceiling», which has to be byte-for-byte what every existing
 * shop already does.
 */
class PriceFloorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5001;

    private Tenant $tenant;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'floor', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'floorbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'عمومی', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 200000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $this->plan->locations()->attach($node->id);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function customer(): BotUser
    {
        return BotUser::where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function code(array $attrs): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $this->tenant->id, 'code' => 'OFF'.random_int(100, 999),
            'type' => 'percent', 'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    /** A pending invoice priced the way OrderService::createNew prices one. */
    private function invoice(?BotUser $buyer = null): Order
    {
        $buyer ??= $this->customer();
        $quote = app(PricingService::class)->quote($this->plan, null, null, $buyer);

        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => $quote['amount'],
            'meta' => ['base_amount' => $quote['amount']] + ($quote['source'] ? ['quote' => $quote] : []),
        ]);
    }

    /** Type the code into the checkout, the way a customer does. */
    private function apply(Order $order, DiscountCode $code): Order
    {
        $this->tap("discount:{$order->id}", self::CUSTOMER);
        $this->type($code->code, self::CUSTOMER);

        return $order->fresh();
    }

    private function fire(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from): string
    {
        return $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from): string
    {
        return $this->fire(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── AC-18 · the free invoice ────────────────────────────────────────

    public function test_a_fixed_code_bigger_than_the_price_no_longer_makes_it_free(): void
    {
        PriceFloor::save($this->tenant, 70);
        $code = $this->code(['type' => 'fixed', 'value' => 500000]);
        $order = $this->apply($this->invoice(), $code);

        $this->assertSame(60000, (int) $order->amount, '30٪ of the 200 000 list price still has to be paid');
    }

    /** Without a ceiling, the same code is exactly the zero-toman invoice it always was. */
    public function test_the_default_ceiling_changes_nothing(): void
    {
        $code = $this->code(['type' => 'fixed', 'value' => 500000]);
        $order = $this->apply($this->invoice(), $code);

        $this->assertSame(100, PriceFloor::maxDiscountPercent($this->tenant->fresh()));
        $this->assertSame(0, (int) $order->amount);
    }

    // ── AC-19 · measured against the list price ─────────────────────────

    public function test_the_ceiling_is_measured_against_the_list_price_not_the_group_price(): void
    {
        PriceFloor::save($this->tenant, 70);
        $group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'طلایی', 'discount_percent' => 50]);
        $buyer = $this->customer();
        $buyer->update(['group_id' => $group->id]);

        $order = $this->invoice($buyer->fresh());
        $this->assertSame(100000, (int) $order->amount, 'the loyalty tier halves it before any code');

        $order = $this->apply($order, $this->code(['type' => 'percent', 'value' => 90]));

        // 70٪ off the 200 000 LIST, not 70٪ off the already-halved 100 000.
        $this->assertSame(60000, (int) $order->amount);
        $this->assertGreaterThanOrEqual(60000, (int) $order->amount, 'never below 30٪ of list');
    }

    /** A code that stays inside the ceiling is untouched by it. */
    public function test_a_modest_code_is_not_clamped(): void
    {
        PriceFloor::save($this->tenant, 70);
        $order = $this->apply($this->invoice(), $this->code(['type' => 'percent', 'value' => 20]));

        $this->assertSame(160000, (int) $order->amount);
    }

    // ── AC-21 · both paths agree ────────────────────────────────────────

    /**
     * The arithmetic used to live twice. A buyer who applied a code and THEN changed their bundle
     * size went through the other copy — so a ceiling enforced on one and not the other would be a
     * ceiling with a way around it.
     */
    public function test_applying_and_repricing_agree_under_the_ceiling(): void
    {
        PriceFloor::save($this->tenant, 70);
        $code = $this->code(['type' => 'fixed', 'value' => 500000]);
        $order = $this->apply($this->invoice(), $code);
        $applied = (int) $order->amount;

        [$amount] = OrderPricing::reprice($order->fresh(), 200000, $order->fresh()->meta ?? []);

        $this->assertSame($applied, $amount);
        $this->assertSame(60000, $amount);
    }

    /** And the ceiling follows the base up when the bundle grows, rather than staying a flat sum. */
    public function test_the_ceiling_scales_with_the_bundle(): void
    {
        PriceFloor::save($this->tenant, 70);
        $code = $this->code(['type' => 'percent', 'value' => 100]);
        $order = $this->apply($this->invoice(), $code);

        [$amount] = OrderPricing::reprice($order->fresh(), 600000, $order->fresh()->meta ?? []);

        $this->assertSame(180000, $amount, '30٪ of a three-config bundle');
    }

    // ── the clamp itself ────────────────────────────────────────────────

    /**
     * Every reading that cannot be established falls back to the base, never below it. A list read
     * too LOW would clamp harder than the seller asked and overcharge; too high only clamps less.
     */
    public function test_an_unestablished_list_price_falls_back_to_the_base(): void
    {
        $this->assertSame(200000, PriceFloor::listPrice(200000, []), 'no quote recorded');
        $this->assertSame(200000, PriceFloor::listPrice(200000, ['quote' => 'nonsense']));
        $this->assertSame(200000, PriceFloor::listPrice(200000, ['quote' => ['amount' => 0, 'list' => 500000]]));
        $this->assertSame(
            200000,
            PriceFloor::listPrice(200000, ['quote' => ['amount' => 500000, 'list' => 400000]]),
            'a list at or below the quoted price means nothing was taken off before the code',
        );

        // A genuine group discount scales by the multiple the order's own base implies: the quote
        // says half was taken off one config, so a base of three configs implies double the list.
        $this->assertSame(200000, PriceFloor::listPrice(100000, ['quote' => ['amount' => 100000, 'list' => 200000]]));
        $this->assertSame(600000, PriceFloor::listPrice(300000, ['quote' => ['amount' => 100000, 'list' => 200000]]));
    }

    public function test_the_ceiling_is_inherited_from_the_parent_seller(): void
    {
        PriceFloor::save($this->tenant, 60);
        $sub = Tenant::create([
            'slug' => 'floor-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'parent_tenant_id' => $this->tenant->id,
        ]);

        $this->assertSame(60, PriceFloor::maxDiscountPercent($sub->fresh()));
    }

    // ── AC-22 · the admin screen ────────────────────────────────────────

    public function test_an_out_of_range_ceiling_is_refused(): void
    {
        $this->tap('discceiling', self::ADMIN);
        $this->assertSame('discceiling', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);

        foreach (['0', '101', 'صد'] as $bad) {
            $out = $this->type($bad, self::ADMIN);
            $this->assertStringContainsString('نامعتبر', $out, $bad);
            $this->assertSame(100, PriceFloor::maxDiscountPercent($this->tenant->fresh()), $bad);
        }

        $this->type('75', self::ADMIN);
        $this->assertSame(75, PriceFloor::maxDiscountPercent($this->tenant->fresh()));
        $this->assertArrayNotHasKey('awaiting', BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    /** The list screen has to state the ceiling, or it is a rule nobody knows is on. */
    public function test_the_discount_list_states_the_ceiling(): void
    {
        $out = $this->tap('admin:discounts', self::ADMIN);
        $this->assertStringContainsString('سقف تخفیف تنظیم نشده', $out);

        PriceFloor::save($this->tenant, 70);
        $out = $this->tap('admin:discounts', self::ADMIN);
        $this->assertStringContainsString('۷۰', $out);
    }

    public function test_a_customer_cannot_set_the_ceiling(): void
    {
        $this->tap('discceiling', self::CUSTOMER);
        $this->type('10', self::CUSTOMER);

        $this->assertSame(100, PriceFloor::maxDiscountPercent($this->tenant->fresh()));
    }
}
