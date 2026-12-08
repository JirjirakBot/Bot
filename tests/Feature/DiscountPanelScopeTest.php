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
use App\Models\Tenant;
use App\Support\OrderPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A discount code limited to one or more SERVERS rather than to one product.
 *
 * «بشه یه پنل کامل با همه محصولاتش انتخابش کرد. یا دو پنل. همه پنل ها.» The point of the feature is
 * that the seller names a panel and never has to name its plans — so the tests are written against
 * plans the code was never told about, on panels it was, which is the case `plan_id` could not express.
 *
 * «All panels» is stored as an empty list, and that is asserted from two directions: an untouched
 * code is unrestricted, and ticking every panel collapses back to unrestricted rather than freezing
 * today's panel ids into the row.
 */
class DiscountPanelScopeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 3131;

    private const BUYER = 3232;

    private int $n = 0;

    /** @return array{tenant:Tenant,a:Panel,b:Panel,planA:Plan,planB:Plan,locA:Location,locB:Location,buyer:BotUser} */
    private function world(): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "dps{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:DPS{$i}", 'bot_username' => "dpsbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);

        $make = function (string $name) use ($tenant, $category, $i): array {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
                'base_url' => 'http://'.strtolower($name).$i.'.test', 'token' => 'tok',
                'status' => 'active', 'audience' => 'all',
            ]);
            $location = Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name.'-loc',
                'external_ref' => '1', 'sale_enabled' => true,
            ]);
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name.' 50GB',
                'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

            return [$panel, $location, $plan];
        };

        [$a, $locA, $planA] = $make('Alpha');
        [$b, $locB, $planB] = $make('Bravo');

        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'wallet_balance' => 0]);

        return compact('tenant', 'a', 'b', 'planA', 'planB', 'locA', 'locB', 'buyer');
    }

    private function code(Tenant $tenant, array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $tenant->id, 'code' => 'SRV'.(++$this->n), 'type' => 'percent',
            'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    private function order(array $world, Plan $plan, ?Location $location): Order
    {
        return Order::create([
            'tenant_id' => $world['tenant']->id, 'bot_user_id' => $world['buyer']->id,
            'plan_id' => $plan->id, 'type' => 'new', 'status' => 'pending',
            'amount' => (int) $plan->price_retail, 'currency' => 'IRT',
            'meta' => ['location_id' => $location?->id],
        ]);
    }

    /** Type the code into the invoice, exactly as the customer does. @return array{0:Order,1:string} */
    private function applyCode(array $world, Order $order, string $code): array
    {
        $buyer = $world['buyer'];
        $buyer->update(['meta' => array_merge($buyer->meta ?? [], ['awaiting' => "discount:{$order->id}"])]);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $world['tenant']);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 5, 'date' => 1000, 'text' => $code,
                'chat' => ['id' => self::BUYER, 'type' => 'private'],
                'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
            ],
        ], Update::class));

        $said = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $said .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return [$order->fresh(), $said];
    }

    private function tap(Tenant $tenant, string $data): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    // ── What the scope does at checkout ─────────────────────────────────────────────────────

    public function test_a_code_scoped_to_a_panel_works_on_every_plan_of_that_panel(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        // The plan is one the code was never told about — that is the whole point.
        [$order, $said] = $this->applyCode($w, $this->order($w, $w['planA'], $w['locA']), $code->code);

        $this->assertSame(80000, (int) $order->amount, '20% off 100000');
        $this->assertSame($code->code, $order->discount_code);
        $this->assertStringContainsString('اعمال شد', $said);
    }

    public function test_a_code_scoped_to_a_panel_is_refused_on_another_panel(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        [$order, $said] = $this->applyCode($w, $this->order($w, $w['planB'], $w['locB']), $code->code);

        $this->assertSame(100000, (int) $order->amount, 'nothing may come off');
        $this->assertNull($order->discount_code);
        $this->assertStringContainsString('برای سرور انتخاب‌شده معتبر نیست', $said);
    }

    public function test_two_panels_can_be_named_and_both_work(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id, $w['b']->id]]);

        foreach ([[$w['planA'], $w['locA']], [$w['planB'], $w['locB']]] as [$plan, $location]) {
            [$order] = $this->applyCode($w, $this->order($w, $plan, $location), $code->code);
            $this->assertSame(80000, (int) $order->amount, "{$plan->name} should have been discounted");
        }
    }

    public function test_a_code_with_no_panel_scope_works_everywhere(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        foreach ([[$w['planA'], $w['locA']], [$w['planB'], $w['locB']]] as [$plan, $location]) {
            [$order] = $this->applyCode($w, $this->order($w, $plan, $location), $code->code);
            $this->assertSame(80000, (int) $order->amount);
        }
    }

    /** Product AND server are independent gates, and both have to pass. */
    public function test_a_code_scoped_to_a_plan_and_a_panel_needs_both_to_match(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id, 'panel_ids' => [$w['a']->id]]);

        [$ok] = $this->applyCode($w, $this->order($w, $w['planA'], $w['locA']), $code->code);
        $this->assertSame(80000, (int) $ok->amount);

        // Right panel, wrong plan.
        [$wrongPlan, $said] = $this->applyCode($w, $this->order($w, $w['planB'], $w['locA']), $code->code);
        $this->assertSame(100000, (int) $wrongPlan->amount);
        $this->assertStringContainsString('محصول انتخاب‌شده', $said);
    }

    /** A renewal names its account, not a location — the account's panel is what it is on. */
    public function test_a_renewal_is_scoped_by_the_panel_its_service_lives_on(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['b']->id]]);

        $sold = $this->order($w, $w['planA'], $w['locA']);
        $account = Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'panel_id' => $w['a']->id,
            'order_id' => $sold->id, 'external_id' => 'ren1', 'data_limit_gb' => 50.0, 'status' => 'active',
            'expires_at' => now()->addDays(5),
        ]);
        $renewal = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['planA']->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        [$fresh, $said] = $this->applyCode($w, $renewal, $code->code);

        $this->assertSame(100000, (int) $fresh->amount, 'the service is on Alpha, the code is for Bravo');
        $this->assertStringContainsString('برای سرور انتخاب‌شده معتبر نیست', $said);
    }

    /**
     * An order with no server at all is not refused by a panel-scoped code FOR having no server.
     *
     * This used to be proved on a wallet top-up, which a scoped code then discounted. A wallet charge
     * is no longer discountable by any code (DiscountCode::closedFor), so the refusal it gets now must
     * be THAT one — not the server sentence, which would send the customer looking for a server
     * picker — and the panel rule itself stays permissive about a null panel.
     */
    public function test_an_order_with_no_panel_is_not_blocked_by_a_scoped_code(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        $topup = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);

        [$fresh, $said] = $this->applyCode($w, $topup, $code->code);

        $this->assertSame(100000, (int) $fresh->amount);
        $this->assertStringContainsString('شارژ کیف پول', $said);
        $this->assertStringNotContainsString('سرور انتخاب‌شده', $said);
        $this->assertTrue($code->allowsPanel(null));
    }

    /**
     * A ready product has no server — and that is not the same «no server» as a top-up.
     *
     * The null case exists so a wallet top-up, which is not a purchase of anything on a panel, is not
     * refused by a code scoped to one. A pool-sold product IS a purchase, of goods that live on no
     * panel at all, so «یه پنل کامل با همه محصولاتش» never covered it — and until this, it did.
     */
    public function test_a_panel_scoped_code_does_not_reach_a_ready_product(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);
        $product = $this->product($w);

        [$order, $said] = $this->applyCode($w, $this->order($w, $product, null), $code->code);

        $this->assertSame(100000, (int) $order->amount, 'a code fenced to a server may not spend itself here');
        $this->assertNull($order->discount_code);
        $this->assertStringContainsString('فقط روی سرویس‌های اینترنت', $said);
        $this->assertStringNotContainsString('سرور انتخاب‌شده', $said, 'no server was ever chosen to be wrong about');
    }

    /** …and an unscoped code still works on one: this narrows the scoped case, nothing else. */
    public function test_an_unscoped_code_still_works_on_a_ready_product(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        [$order] = $this->applyCode($w, $this->order($w, $this->product($w), null), $code->code);

        $this->assertSame(80000, (int) $order->amount);
    }

    /** The two «no panel» orders part ways: the top-up passes, the product does not. */
    public function test_the_model_tells_a_top_up_apart_from_a_product_sale(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        $topup = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['wallet_topup' => true],
        ]);

        $this->assertTrue($code->allowsOrder($topup), 'a top-up buys nothing on any server');
        $this->assertFalse($code->allowsOrder($this->order($w, $this->product($w), null)));
        $this->assertTrue($code->allowsOrder($this->order($w, $w['planA'], $w['locA'])));
        $this->assertFalse($code->allowsOrder($this->order($w, $w['planB'], $w['locB'])));
    }

    /** A plan sold from a pool: no panel, no location, no server anywhere in its order. */
    private function product(array $world): Plan
    {
        return Plan::create([
            'tenant_id' => $world['tenant']->id, 'category_id' => $world['planA']->category_id,
            'name' => 'Ready '.(++$this->n), 'duration_days' => 30, 'data_limit_gb' => 0,
            'protocols' => ['manual'], 'price_retail' => 100000, 'visibility' => 'public',
            'is_active' => true, 'is_manual' => true, 'kind' => 'product',
        ]);
    }

    // ── The model's own normalisation ───────────────────────────────────────────────────────

    public function test_a_corrupt_scope_column_does_not_become_a_restriction_nobody_can_see(): void
    {
        $w = $this->world();

        foreach ([null, [], [0], ['0'], 'nonsense', [null]] as $stored) {
            $code = $this->code($w['tenant'], ['panel_ids' => $stored]);
            $this->assertSame([], $code->panelScope(), 'garbage must read as «all panels»');
            $this->assertTrue($code->allowsPanel($w['a']->id));
        }

        // And a list that means something is kept, deduplicated, as ints.
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id, (string) $w['a']->id, $w['b']->id]]);
        $this->assertSame([$w['a']->id, $w['b']->id], $code->panelScope());
    }

    // ── The admin screen ───────────────────────────────────────────────────────────────────

    public function test_the_code_screen_shows_the_scope_and_offers_the_picker(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        $body = $this->tap($w['tenant'], "disc:{$code->id}");

        $this->assertStringContainsString('پنل: Alpha', $body);
        $this->assertStringContainsString("dpanels:{$code->id}", $body);
    }

    public function test_an_unrestricted_code_says_all_panels(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        $this->assertStringContainsString('پنل: همه پنل‌ها', $this->tap($w['tenant'], "disc:{$code->id}"));
    }

    public function test_the_picker_ticks_what_is_chosen_and_a_tap_toggles_it(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        // Nothing chosen yet → «همه پنل‌ها» is the ticked row.
        $body = $this->tap($w['tenant'], "dpanels:{$code->id}");
        $this->assertStringContainsString("dsetpanels:{$code->id}:{$w['a']->id}", $body);
        $this->assertStringContainsString('همه پنل‌ها', $body);

        $this->tap($w['tenant'], "dsetpanels:{$code->id}:{$w['a']->id}");
        $this->assertSame([$w['a']->id], $code->fresh()->panelScope());

        // Tapping it again takes it back off, which is «all» again.
        $this->tap($w['tenant'], "dsetpanels:{$code->id}:{$w['a']->id}");
        $this->assertSame([], $code->fresh()->panelScope());
    }

    /** Ticking every panel is not a restriction — it must collapse so a new panel is covered too. */
    public function test_ticking_every_panel_collapses_to_all_panels(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        $this->tap($w['tenant'], "dsetpanels:{$code->id}:{$w['a']->id}");
        $this->tap($w['tenant'], "dsetpanels:{$code->id}:{$w['b']->id}");

        $this->assertSame([], $code->fresh()->panelScope(), 'both ticked means unrestricted');

        // So a panel added later is covered rather than left out.
        $late = Panel::create([
            'tenant_id' => $w['tenant']->id, 'type' => '3x-ui', 'name' => 'Late',
            'base_url' => 'http://late.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->assertTrue($code->fresh()->allowsPanel($late->id));
    }

    public function test_the_all_panels_row_clears_the_list(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['panel_ids' => [$w['a']->id]]);

        $this->tap($w['tenant'], "dsetpanels:{$code->id}:0");

        $this->assertSame([], $code->fresh()->panelScope());
    }

    public function test_another_shops_panel_cannot_be_added_to_the_scope(): void
    {
        $mine = $this->world();
        $theirs = $this->world();
        $code = $this->code($mine['tenant']);

        $body = $this->tap($mine['tenant'], "dsetpanels:{$code->id}:{$theirs['a']->id}");

        $this->assertStringContainsString('این پنل پیدا نشد', $body);
        $this->assertSame([], $code->fresh()->panelScope());
    }

    public function test_another_shops_code_cannot_be_edited(): void
    {
        $mine = $this->world();
        $theirs = $this->world();
        $code = $this->code($theirs['tenant'], ['panel_ids' => [$theirs['a']->id]]);

        $body = $this->tap($mine['tenant'], "dsetpanels:{$code->id}:0");

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame([$theirs['a']->id], $code->fresh()->panelScope());
    }

    // ── «🏪 بخش»: VPN services or the digital store ─────────────────────────────────────────
    //
    // «قابلیت مشخص کردن اینکه کد تخفیف برای فروشگاه وی پی ان قابل استفاده باشه یا سرویس‌های آماده».
    // A server scope keeps a code OFF the store but could never keep it ON it; this fence does both.

    public function test_a_store_only_code_works_in_the_store_and_is_refused_on_a_vpn_plan(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['product_kind' => 'product']);

        [$vpn, $said] = $this->applyCode($w, $this->order($w, $w['planA'], $w['locA']), $code->code);
        $this->assertSame(100000, (int) $vpn->amount);
        $this->assertNull($vpn->discount_code);
        $this->assertStringContainsString('فقط روی محصولات سرویس‌های آماده', $said);

        [$product] = $this->applyCode($w, $this->order($w, $this->product($w), null), $code->code);
        $this->assertSame(80000, (int) $product->amount);
    }

    public function test_a_vpn_only_code_works_on_any_vpn_plan_and_is_refused_in_the_store(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['product_kind' => 'vpn']);

        [$product, $said] = $this->applyCode($w, $this->order($w, $this->product($w), null), $code->code);
        $this->assertSame(100000, (int) $product->amount);
        $this->assertStringContainsString('فقط روی سرویس‌های VPN', $said);

        // Both servers' plans — the code names neither.
        [$a] = $this->applyCode($w, $this->order($w, $w['planA'], $w['locA']), $code->code);
        $this->assertSame(80000, (int) $a->amount);
        [$b] = $this->applyCode($w, $this->order($w, $w['planB'], $w['locB']), $code->code);
        $this->assertSame(80000, (int) $b->amount);
    }

    public function test_every_kind_of_order_is_placed_on_the_right_side(): void
    {
        $w = $this->world();
        $make = fn (array $attrs) => Order::create(array_merge([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ], $attrs));

        $sale = $this->order($w, $w['planA'], $w['locA']);
        $sale->update(['status' => 'paid']);
        $account = Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'panel_id' => $w['a']->id,
            'order_id' => $sale->id, 'external_id' => 'svc-1', 'status' => 'active',
        ]);

        $this->assertSame('vpn', DiscountCode::kindOf($sale));
        $this->assertSame('product', DiscountCode::kindOf($this->order($w, $this->product($w), null)));
        $this->assertSame('vpn', DiscountCode::kindOf($make(['type' => 'renew', 'plan_id' => $w['planA']->id, 'meta' => ['account_id' => $account->id]])));
        $this->assertSame('vpn', DiscountCode::kindOf($make(['type' => 'topup', 'meta' => ['account_id' => $account->id, 'add_gb' => 10]])), 'an add-on is read as the plan of the service it tops up');
        $this->assertSame('vpn', DiscountCode::kindOf($make(['meta' => ['custom' => true, 'custom_gb' => 20]])));
        $this->assertSame('product', DiscountCode::kindOf($make(['meta' => ['manual' => true]])));
        $this->assertNull(DiscountCode::kindOf($make(['type' => 'topup', 'meta' => ['wallet_topup' => true]])));
        $this->assertNull(DiscountCode::kindOf($make(['meta' => ['panel_seat' => ['days' => 30]]])));

        // Neither side: a fenced code refuses it, an unfenced one does not care.
        $seat = $make(['meta' => ['panel_seat' => ['days' => 30]]]);
        $this->assertNotNull($this->code($w['tenant'], ['product_kind' => 'vpn'])->scopeRefusal($seat));
        $this->assertNull($this->code($w['tenant'])->scopeRefusal($seat));
    }

    public function test_the_code_screen_cycles_the_section_and_warns_when_the_fences_contradict(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        $this->assertStringContainsString('🏪 بخش: همه بخش‌ها', $this->tap($w['tenant'], "disc:{$code->id}"));

        $this->assertStringContainsString('🏪 بخش: فقط سرویس‌های VPN', $this->tap($w['tenant'], "dkind:{$code->id}"));
        $this->assertSame('vpn', $code->fresh()->product_kind);
        $this->assertStringContainsString('🏪 بخش: فقط سرویس‌های آماده', $this->tap($w['tenant'], "dkind:{$code->id}"));
        $this->assertSame('product', $code->fresh()->product_kind);
        $this->tap($w['tenant'], "dkind:{$code->id}");
        $this->assertNull($code->fresh()->product_kind, 'and back round to every section');

        // A store-only code bound to a VPN plan matches nothing — the card says so.
        $stuck = $this->code($w['tenant'], ['product_kind' => 'product', 'plan_id' => $w['planA']->id]);
        $this->assertStringContainsString('جور نیست', $this->tap($w['tenant'], "disc:{$stuck->id}"));
        $fine = $this->code($w['tenant'], ['product_kind' => 'vpn', 'plan_id' => $w['planA']->id]);
        $this->assertStringNotContainsString('جور نیست', $this->tap($w['tenant'], "disc:{$fine->id}"));
    }

    /**
     * The section is re-asked when the invoice is charged, like every other fence: a seller who moves
     * a code to the store after a customer applied it to a VPN plan takes it off that invoice.
     */
    public function test_a_code_moved_to_the_other_section_comes_off_an_invoice_at_payment(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['product_kind' => 'vpn']);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA'], $w['locA']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition');

        $code->update(['product_kind' => 'product']);

        $this->assertTrue(OrderPricing::dropOutOfScopeDiscount($order->fresh()));
        $this->assertSame(100000, (int) $order->fresh()->amount);
        $this->assertNull($order->fresh()->discount_code);
    }

    public function test_another_shops_code_cannot_have_its_section_changed(): void
    {
        $mine = $this->world();
        $theirs = $this->world();
        $code = $this->code($theirs['tenant']);

        $this->assertStringContainsString('پیدا نشد', $this->tap($mine['tenant'], "dkind:{$code->id}"));
        $this->assertNull($code->fresh()->product_kind);
    }
}
