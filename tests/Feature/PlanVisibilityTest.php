<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «👁 نمایش» on the plan card — public / hidden / reseller-only, set from the bot.
 *
 * Hidden takes a plan off every buy list (bot, mini app) while every service already sold on it keeps
 * renewing on it; a plan-less service choosing what to renew on is a fresh choice and is offered the
 * public plans only. Reseller-only is shown to active resellers alone.
 */
class PlanVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:VIS_TOKEN';

    private const ADMIN = 8181;

    private Tenant $tenant;

    private Location $node;

    private Plan $public;

    private Plan $hidden;

    private Plan $trade;

    private BotUser $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'vis', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'visbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5101, 'first_name' => 'C']);
        $this->customer->forceFill(['wallet_balance' => 1_000_000])->save();

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->public = $this->plan('PUBLICPLAN', 'public');
        $this->hidden = $this->plan('HIDDENPLAN', 'hidden');
        $this->trade = $this->plan('TRADEPLAN', 'reseller_only');
    }

    private function plan(string $name, string $visibility): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'c'], ['is_visible' => true, 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => $visibility, 'is_active' => true,
        ]);
        $plan->locations()->sync([$this->node->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function reseller(): BotUser
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5102, 'first_name' => 'R']);
        Reseller::create([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 20,
        ]);

        return $user;
    }

    // ── the admin control ────────────────────────────────────────────────────────────────────

    public function test_the_card_cycles_public_hidden_reseller_only_and_back(): void
    {
        $card = $this->tap('planadv:'.$this->public->id);
        $this->assertStringContainsString('planvis:'.$this->public->id, $card);
        $this->assertStringContainsString('🌐 نمایش: عمومی', $card);

        $this->assertStringContainsString('🙈 نمایش: مخفی', $this->tap('planvis:'.$this->public->id));
        $this->assertSame('hidden', $this->public->fresh()->visibility);

        $this->tap('planvis:'.$this->public->id);
        $this->assertSame('reseller_only', $this->public->fresh()->visibility);

        $this->tap('planvis:'.$this->public->id);
        $this->assertSame('public', $this->public->fresh()->visibility);
    }

    public function test_the_admin_list_marks_hidden_and_reseller_only_rows(): void
    {
        $list = $this->tap('admin:plans');

        $this->assertMatchesRegularExpression('/🟢🙈[^"]*HIDDENPLAN/u', $list);
        $this->assertMatchesRegularExpression('/🟢🤝[^"]*TRADEPLAN/u', $list);
        $this->assertDoesNotMatchRegularExpression('/🟢(🙈|🤝)[^"]*PUBLICPLAN/u', $list);
    }

    public function test_only_a_catalogue_admin_can_change_it(): void
    {
        $this->tap('planvis:'.$this->public->id, (int) $this->customer->telegram_id);
        $this->assertSame('public', $this->public->fresh()->visibility);

        $other = Tenant::create([
            'slug' => 'vis2', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:VIS2', 'bot_username' => 'vis2bot', 'branding' => ['admin_ids' => [9191]],
        ]);
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 9191, 'first_name' => 'B']);
        $this->tap('planvis:'.$this->public->id, 9191, $other);
        $this->assertSame('public', $this->public->fresh()->visibility);
    }

    public function test_the_bulk_switch_leaves_visibility_alone(): void
    {
        $this->tap('planbulkok:off');
        $this->tap('planbulkok:on');

        $this->assertSame('hidden', $this->hidden->fresh()->visibility);
        $this->assertSame('reseller_only', $this->trade->fresh()->visibility);
        $this->assertTrue($this->hidden->fresh()->is_active);
    }

    // ── what buyers see ──────────────────────────────────────────────────────────────────────

    public function test_a_hidden_plan_is_absent_from_the_bot_buy_list_for_everybody(): void
    {
        $retail = $this->tap("buypc:{$this->node->panel_id}:{$this->public->category_id}", (int) $this->customer->telegram_id);
        $this->assertStringContainsString('PUBLICPLAN', $retail);
        $this->assertStringNotContainsString('HIDDENPLAN', $retail);
        $this->assertStringNotContainsString('TRADEPLAN', $retail, 'reseller-only is not for a retail customer');

        $trade = $this->tap("buypc:{$this->node->panel_id}:{$this->public->category_id}", (int) $this->reseller()->telegram_id);
        $this->assertStringContainsString('TRADEPLAN', $trade, 'an active reseller sees the trade plan');
        $this->assertStringNotContainsString('HIDDENPLAN', $trade);
    }

    public function test_a_hidden_plan_cannot_be_bought_from_a_stale_button(): void
    {
        $this->tap("buypp:{$this->node->panel_id}:{$this->hidden->id}", (int) $this->customer->telegram_id);

        $this->assertSame(0, Order::where('plan_id', $this->hidden->id)->count());
    }

    /**
     * `plan:{id}` is a string in a chat, and for a ready (manual) product it goes straight to the
     * invoice — the location step that guards a VPN plan is skipped. So the visibility a buy list
     * applies has to be asked on the tap too, or a forged/stale button sells a hidden product, a
     * reseller-only one to a retail customer, or one the seller switched off.
     */
    public function test_a_forged_plan_tap_never_invoices_a_product_this_buyer_may_not_see(): void
    {
        $product = fn (string $name, array $attrs) => tap(Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->public->category_id, 'name' => $name,
            'duration_days' => 0, 'data_limit_gb' => null, 'protocols' => ['manual'], 'is_manual' => true,
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs)), fn (Plan $p) => ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $p->id, 'config' => 'code-'.$p->id]));

        $hidden = $product('HIDDENPRODUCT', ['visibility' => 'hidden']);
        $trade = $product('TRADEPRODUCT', ['visibility' => 'reseller_only']);
        $off = $product('OFFPRODUCT', ['is_active' => false]);
        $open = $product('OPENPRODUCT', []);
        $customer = (int) $this->customer->telegram_id;

        foreach ([$hidden, $trade, $off] as $p) {
            $out = $this->tap("buyprod:{$p->id}", $customer);
            $this->assertSame(0, Order::where('plan_id', $p->id)->count(), "{$p->name} was invoiced from a forged tap");
            $this->assertStringContainsString('show_alert', $out);
        }

        // The control: the same tap on a public product does invoice — so the refusals above are the
        // visibility rule, not a fixture that cannot sell anything.
        $this->tap("buyprod:{$open->id}", $customer);
        $this->assertSame(1, Order::where('plan_id', $open->id)->count());

        // …and an active reseller still reaches the reseller-only one, the hidden one never.
        $reseller = (int) $this->reseller()->telegram_id;
        $this->tap("buyprod:{$trade->id}", $reseller);
        $this->assertSame(1, Order::where('plan_id', $trade->id)->count());
        $this->tap("buyprod:{$hidden->id}", $reseller);
        $this->assertSame(0, Order::where('plan_id', $hidden->id)->count());
    }

    /** A forged tap names a hidden plan on a real server: nothing is invoiced, a visible one is (the control). */
    public function test_a_forged_plan_tap_does_not_invoice_a_hidden_plan(): void
    {
        $customer = (int) $this->customer->telegram_id;
        $this->tap("buypp:{$this->node->panel_id}:{$this->hidden->id}", $customer);
        $this->assertSame(0, Order::where('plan_id', $this->hidden->id)->count());

        $this->tap("buypp:{$this->node->panel_id}:{$this->public->id}", $customer);
        $this->assertSame(1, Order::where('plan_id', $this->public->id)->count(), 'the control: the same tap on a public plan invoices');

        // …nor does a forged tap sell the reseller-only plan to a retail customer.
        $this->tap("buypp:{$this->node->panel_id}:{$this->trade->id}", $customer);
        $this->assertSame(0, Order::where('plan_id', $this->trade->id)->count());
    }

    public function test_a_hidden_plan_is_absent_from_the_mini_app_catalogue(): void
    {
        $retail = json_encode($this->miniApp($this->customer, 'catalog')->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('PUBLICPLAN', $retail);
        $this->assertStringNotContainsString('HIDDENPLAN', $retail);
        $this->assertStringNotContainsString('TRADEPLAN', $retail);

        $trade = json_encode($this->miniApp($this->reseller(), 'catalog')->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('TRADEPLAN', $trade);
        $this->assertStringNotContainsString('HIDDENPLAN', $trade);
    }

    public function test_the_mini_app_buy_endpoint_refuses_a_plan_this_buyer_may_not_see_by_id(): void
    {
        foreach ([$this->hidden, $this->trade] as $plan) {
            $response = $this->miniApp($this->customer, 'buy', ['plan' => $plan->id, 'panel' => $this->node->panel_id]);
            $this->assertSame(422, $response->status(), $plan->name.': '.json_encode($response->json(), JSON_UNESCAPED_UNICODE));
            $this->assertSame(0, Order::where('plan_id', $plan->id)->count());
        }

        // The control: the public plan by the same route does go through to an order.
        $this->miniApp($this->customer, 'buy', ['plan' => $this->public->id, 'panel' => $this->node->panel_id]);
        $this->assertSame(1, Order::where('plan_id', $this->public->id)->count());

        // An active reseller may buy the trade plan; nobody buys the hidden one.
        $reseller = $this->reseller();
        $reseller->forceFill(['wallet_balance' => 1_000_000])->save();
        $bought = $this->miniApp($reseller, 'buy', ['plan' => $this->trade->id, 'panel' => $this->node->panel_id]);
        $this->assertSame(1, Order::where('plan_id', $this->trade->id)->count(), json_encode($bought->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(422, $this->miniApp($reseller, 'buy', ['plan' => $this->hidden->id])->status());
    }

    public function test_a_planvis_tap_on_an_unknown_or_manual_id_changes_nothing_and_says_so(): void
    {
        $this->assertStringContainsString('پیدا نشد', $this->tap('planvis:999999'));

        // A stored value from before the three states (or written by hand) restarts the cycle at public.
        $this->public->update(['visibility' => 'legacy']);
        $this->tap('planvis:'.$this->public->id);
        $this->assertSame('public', $this->public->fresh()->visibility);
    }

    // ── …but renewals keep working ───────────────────────────────────────────────────────────

    public function test_a_service_sold_on_a_hidden_plan_still_renews_in_the_bot(): void
    {
        $account = $this->account($this->hidden);

        $this->tap('svcrenew:'.$account->id, (int) $this->customer->telegram_id);

        $renewal = Order::where('type', 'renew')->first();
        $this->assertNotNull($renewal, 'the renewal invoice was made');
        $this->assertSame($this->hidden->id, (int) $renewal->plan_id);
    }

    public function test_a_service_sold_on_a_hidden_plan_still_renews_in_the_mini_app(): void
    {
        $account = $this->account($this->hidden);

        $response = $this->miniApp($this->customer, 'renew', ['id' => $account->id]);

        $this->assertSame(200, $response->status(), json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->hidden->id, (int) Order::where('type', 'renew')->value('plan_id'));
    }

    public function test_a_planless_service_is_offered_public_plans_only(): void
    {
        $account = $this->account(null);

        $picker = $this->tap('svcrenew:'.$account->id, (int) $this->customer->telegram_id);
        $this->assertStringContainsString("svcrenewp:{$account->id}:{$this->public->id}", $picker);
        $this->assertStringNotContainsString("svcrenewp:{$account->id}:{$this->hidden->id}", $picker);
        $this->assertStringNotContainsString("svcrenewp:{$account->id}:{$this->trade->id}", $picker);

        // And the hidden one cannot be reached by sending its callback anyway.
        $this->tap("svcrenewp:{$account->id}:{$this->hidden->id}", (int) $this->customer->telegram_id);
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function account(?Plan $plan): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->node->id],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer->id, 'panel_id' => $this->node->panel_id,
            'location_id' => $this->node->id, 'order_id' => $order->id, 'external_id' => 'c_5101',
            'data_limit_gb' => 50, 'expires_at' => now()->addDays(2), 'status' => 'active',
        ]);
    }

    private function tap(string $data, int $who = self::ADMIN, ?Tenant $tenant = null): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, ($tenant ?? $this->tenant)->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $who, 'type' => 'private'],
                    'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if ($req = $r['request'] ?? null) {
                $out .= json_encode(TelegramRequests::decode($req), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }

    private function miniApp(BotUser $user, string $path, array $body = [])
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAvis',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", array_merge(['initData' => http_build_query($params)], $body));
    }
}
