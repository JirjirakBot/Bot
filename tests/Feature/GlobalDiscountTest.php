<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Support\GlobalDiscount;
use App\Support\InvoiceView;
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🌐 تخفیف همگانی»: a shop-wide percent off, with an optional end.
 *
 * The rule under test (see GlobalDiscount): the LARGER of the buyer's group discount and the sale
 * applies, never both; a discount code goes on top of that price; a reseller never gets it; and with
 * no sale set (the default) every price is what it was.
 */
class GlobalDiscountTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    private Plan $plan;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'gd', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:GD', 'bot_username' => 'gdbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '30G',
            'duration_days' => 30, 'data_limit_gb' => 30, 'price_retail' => 1_000_000, 'price_reseller' => 850_000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $this->plan->locations()->attach($this->location->id, ['price_delta' => 0]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    private function sale(int $percent, int $hours = 0): void
    {
        GlobalDiscount::save($this->tenant, $percent, $hours);
        $this->tenant->refresh();
        $this->plan->refresh();
    }

    private function customer(?UserGroup $group = null, int $id = 5551): BotUser
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => 'C']);
        if ($group) {
            $user->forceFill(['group_id' => $group->id])->save();
        }

        return $user->fresh();
    }

    private function group(int $percent): UserGroup
    {
        return UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'discount_percent' => $percent, 'is_default' => false]);
    }

    private function quote(?BotUser $buyer): array
    {
        return app(PricingService::class)->quote($this->plan->fresh(), $this->location, $buyer?->activeReseller(), $buyer);
    }

    public function test_with_no_sale_every_price_is_unchanged(): void
    {
        $quote = $this->quote($this->customer());

        $this->assertSame(1_000_000, $quote['amount']);
        $this->assertNull($quote['source']);
    }

    public function test_the_sale_takes_its_percent_off_and_is_named_on_the_invoice(): void
    {
        $this->sale(20);
        $user = $this->customer();

        $order = app(OrderService::class)->createNew($user->fresh(), $this->plan->fresh(), $this->location);

        $this->assertSame(800_000, (int) $order->amount);
        $invoice = InvoiceView::text($order->fresh());
        $this->assertStringContainsString('تخفیف همگانی', $invoice);
        $this->assertStringContainsString('۲۰٪', $invoice);
        $this->assertStringContainsString('1,000,000', $invoice, 'the price it came down from');
        $this->assertStringContainsString('200,000', $invoice, 'and what came off');
    }

    public function test_the_larger_of_group_and_sale_applies_and_they_never_stack(): void
    {
        $this->sale(20);

        $bigGroup = $this->quote($this->customer($this->group(30)));
        $this->assertSame(700_000, $bigGroup['amount'], '30% group beats the 20% sale; not 44% off');
        $this->assertSame('group', $bigGroup['source']);

        $smallGroup = $this->quote($this->customer($this->group(10), 5552));
        $this->assertSame(800_000, $smallGroup['amount']);
        $this->assertSame('global', $smallGroup['source']);

        $equal = $this->quote($this->customer($this->group(20), 5553));
        $this->assertSame(800_000, $equal['amount']);
        $this->assertSame('group', $equal['source'], 'a tie keeps the group, whose name the customer knows');
    }

    public function test_a_price_typed_for_the_group_competes_as_a_price(): void
    {
        $group = $this->group(0);
        $user = $this->customer($group);
        PlanGroupPrice::create(['tenant_id' => $this->tenant->id, 'user_group_id' => $group->id, 'plan_id' => $this->plan->id, 'price' => 750_000]);

        $this->sale(20);
        $this->assertSame(750_000, $this->quote($user)['amount'], 'the typed 750 000 is lower than the sale price 800 000');
        $this->assertSame('group_price', $this->quote($user)['source']);

        $this->sale(30);
        $this->assertSame(700_000, $this->quote($user)['amount'], 'the sale price is now the lower one');
        $this->assertSame('global', $this->quote($user)['source']);
    }

    public function test_a_discount_code_goes_on_top_of_the_sale_price(): void
    {
        $this->sale(20);
        $user = $this->customer();
        $order = app(OrderService::class)->createNew($user->fresh(), $this->plan->fresh(), $this->location);
        DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true,
        ]);

        $refusal = app(DiscountEntryScreen::class)->applyTyped($this->tenant, $user->fresh(), $order->fresh(), 'TEN');

        $this->assertNull($refusal);
        $this->assertSame(720_000, (int) $order->fresh()->amount, 'ten percent of the sale price 800 000, not of the list');
        $invoice = InvoiceView::text($order->fresh());
        $this->assertStringContainsString('تخفیف همگانی', $invoice);
        $this->assertStringContainsString('TEN', $invoice);
    }

    public function test_a_reseller_never_gets_the_sale(): void
    {
        $this->sale(50);
        $user = $this->customer();
        Reseller::create([
            'bot_user_id' => $user->id, 'parent_tenant_id' => $this->tenant->id,
            'tier' => 'normal', 'status' => 'active', 'credit' => 0, 'discount_percent' => 15,
        ]);

        $quote = $this->quote($user->fresh());

        $this->assertSame(850_000, $quote['amount'], 'their own price track, untouched');
        $this->assertSame('reseller', $quote['source']);
    }

    public function test_an_ended_sale_stops_applying(): void
    {
        $this->sale(20, 1);
        $this->assertSame(800_000, $this->quote($this->customer())['amount']);

        $this->travel(2)->hours();
        $this->tenant->refresh();

        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant));
        $this->assertSame(1_000_000, $this->quote(BotUser::where('telegram_id', 5551)->first())['amount']);
    }

    public function test_the_button_carries_the_sale_price_and_a_badge(): void
    {
        $this->sale(20);
        $user = $this->customer();
        $plans = collect([$this->plan->fresh()]);

        $map = app(PricingService::class)->shelfPrices($user->fresh(), $plans);
        $price = PricingService::shelfPrice($map, $plans->first());
        $label = PlanLabel::button($plans->first(), $price);

        $this->assertSame(800_000, $price);
        $this->assertStringContainsString('800,000', $label);
        $this->assertStringContainsString('🔥٪۲۰', $label);
        $this->assertStringNotContainsString('🔥', PlanLabel::button($plans->first()), 'the plain list price carries no badge');
    }

    public function test_the_shelf_of_a_shop_with_no_sale_is_empty_of_special_prices(): void
    {
        $map = app(PricingService::class)->shelfPrices($this->customer()->fresh(), collect([$this->plan]));

        $this->assertSame([], $map);
    }

    // ── the admin screen ────────────────────────────────────────────────

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    private ?Tenant $dispatchTenant = null;

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, ($this->dispatchTenant ?? $this->tenant)->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_admin_turns_the_sale_on_with_an_end_and_off_again(): void
    {
        $this->assertStringContainsString('discglobal', $this->tap('admin:discounts'));

        $this->tap('discglobal');
        $this->type('25');
        $this->type('48');
        $this->tenant->refresh();
        $this->assertSame(25, GlobalDiscount::percentFor($this->tenant));
        $this->assertNotNull(GlobalDiscount::endsAt($this->tenant));

        $this->tap('discglobal');
        $this->type('0');
        $this->tenant->refresh();
        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant));
        $this->assertNull(GlobalDiscount::endsAt($this->tenant));
    }

    public function test_an_out_of_range_percent_is_refused_and_a_customer_cannot_set_it(): void
    {
        $this->tap('discglobal');
        $this->type('150');
        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant->fresh()));

        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'X']);
        $this->tap('discglobal', 777);
        $this->type('40', 777);
        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant->fresh()));
    }

    public function test_one_hundred_percent_is_refused(): void
    {
        $this->tap('discglobal');
        $this->type('100');

        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant->fresh()));
    }

    /** @return array{0:Tenant,1:BotUser} a reseller's sub-bot and one of its customers */
    private function subBot(): array
    {
        $resUser = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 6001, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $resUser->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 0, 'max_bots' => 1,
        ]);
        $sub = Tenant::create([
            'slug' => 'gdsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:GDSUB', 'bot_username' => 'gdsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        $reseller->update(['tenant_id' => $sub->id]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 6002, 'first_name' => 'S']);

        return [$sub, $customer->fresh()];
    }

    public function test_a_sub_bot_customer_pays_the_list_price_while_the_shops_own_customer_gets_the_sale(): void
    {
        $this->sale(20);
        [, $subCustomer] = $this->subBot();

        $subQuote = $this->quote($subCustomer);
        $this->assertSame(1_000_000, $subQuote['amount'], 'the reseller pays wholesale unchanged, so the sale is not theirs');
        $this->assertNull($subQuote['source']);
        $this->assertSame([], app(PricingService::class)->shelfPrices($subCustomer, collect([$this->plan->fresh()])));

        $this->assertSame(800_000, $this->quote($this->customer())['amount']);
    }

    public function test_the_sale_skips_unit_priced_and_metered_plans_like_the_shelf_does(): void
    {
        $this->sale(20);
        $buyer = $this->customer();
        $service = app(PricingService::class);

        $unit = $this->plan->fresh();
        $unit->pricing_mode = Plan::PRICING_UNIT;
        $this->assertSame(1_000_000, $service->quoteAmount($unit, 1_000_000, null, $buyer)['amount']);

        $metered = $this->plan->fresh();
        $metered->billing = 'metered';
        $this->assertSame(1_000_000, $service->quoteAmount($metered, 1_000_000, null, $buyer)['amount']);
    }

    public function test_a_sub_bot_admin_neither_sees_nor_sets_the_sale_and_the_code_switch(): void
    {
        [$sub] = $this->subBot();
        $this->dispatchTenant = $sub;

        $screen = $this->tap('admin:discounts');
        $this->assertStringNotContainsString('discglobal', $screen);
        $this->assertStringNotContainsString('discount_codes', $screen);

        $this->tap('discglobal');
        $this->type('25');
        $this->assertSame(0, GlobalDiscount::percentFor($sub->fresh()));
        $this->assertSame(0, GlobalDiscount::percentFor($this->tenant->fresh()));

        $this->tap('admin:toggle:'.DiscountCode::ENTRY_SWITCH);
        $this->assertArrayNotHasKey(DiscountCode::ENTRY_SWITCH, $sub->fresh()->switches ?? [], 'a stale toggle tap writes nothing');
    }
}
