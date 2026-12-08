<?php

namespace Tests\Feature;

use App\Accounting\Money;
use App\Accounting\Period;
use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\MigrationTargets;
use App\Support\MoveReport;
use App\Support\TransferRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔀 قوانین انتقال» — per-route permission and coefficients between a seller's servers.
 *
 * One-way is two rows; a route decides over the panel flags when it exists; with no route the old
 * behaviour («انتقال به این سرور», and now «خروج از این سرور») is exactly what it was. A coefficient
 * scales the REMAINING volume and time, up or down, and the customer sees «۱۰ گیگ ← ۸ گیگ» before
 * they confirm.
 */
class PanelTransferRulesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 1;

    private const CUSTOMER = 5511;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$delayedStart = true;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $branding = []): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
    }

    private function panel(Tenant $tenant, string $name, array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function node(Panel $panel, string $name): Location
    {
        static $ref = 0;

        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id,
            'name' => $name, 'external_ref' => (string) (++$ref),
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    /** @param  list<Location>  $at */
    private function plan(Tenant $tenant, array $at, int $price = 30000): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'p'.uniqid(),
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($at)->mapWithKeys(fn (Location $l) => [$l->id => ['price_delta' => 0]])->all());

        return $plan;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at): Account
    {
        $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER], ['first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => $plan->price_retail, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
    }

    /**
     * Two servers A and B, one plan on both, a customer on each (A's account returned first).
     *
     * @return array{0:Tenant,1:Panel,2:Panel,3:Location,4:Location,5:Plan}
     */
    private function twoServers(array $metaA = [], array $metaB = [], array $branding = []): array
    {
        $tenant = $this->shop($branding);
        $a = $this->panel($tenant, 'Alpha', $metaA);
        $b = $this->panel($tenant, 'Bravo', $metaB);
        $na = $this->node($a, 'A-node');
        $nb = $this->node($b, 'B-node');
        $plan = $this->plan($tenant, [$na, $nb]);

        return [$tenant, $a, $b, $na, $nb, $plan];
    }

    private function rule(Panel $from, Panel $to, bool $allowed, ?float $volume = null, ?float $time = null, ?int $tenantId = null): PanelTransferRule
    {
        return PanelTransferRule::create([
            'tenant_id' => $tenantId ?? $from->tenant_id, 'from_panel_id' => $from->id, 'to_panel_id' => $to->id,
            'allowed' => $allowed, 'volume_ratio' => $volume, 'time_ratio' => $time,
        ]);
    }

    /** @return list<int> location ids offered to this account */
    private function offered(Account $account, Tenant $tenant): array
    {
        $user = BotUser::find($account->bot_user_id);

        return MigrationTargets::forAccount($account->fresh(), $tenant, $user)
            ->map(fn (array $t) => (int) $t['location']->id)->values()->all();
    }

    private function migrateOrder(): ?Order
    {
        return Order::where('type', 'migrate')->latest('id')->first();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->send($tenant, [
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ]);
    }

    /** The customer taps the destination, sees the route's preview, and confirms it. */
    private function confirmMove(Tenant $tenant, Account $account, Location $to): string
    {
        $this->tap($tenant, "svcmigrateto:{$account->id}:{$to->id}");

        return $this->tap($tenant, "svcmigrateok:{$account->id}:{$to->id}");
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->send($tenant, [
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ]);
    }

    private function send(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $update, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body = TelegramRequests::raw($r['request']);
                $json = json_decode($body, true);
                $out .= ($json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : $body)."\n";
            }
        }

        return $out;
    }

    // ── fallback: no rules, old behaviour ───────────────────────────────

    public function test_with_no_rules_the_panel_flags_decide_as_before(): void
    {
        [$tenant, , , $na, $nb, $plan] = $this->twoServers(metaB: ['no_move_in' => true]);
        $onA = $this->buy($tenant, $plan, $na);

        $this->assertNotContains($nb->id, $this->offered($onA, $tenant), '«انتقال به این سرور» off still closes B to arrivals');
    }

    public function test_with_no_rules_an_open_server_is_offered(): void
    {
        [$tenant, , , $na, $nb, $plan] = $this->twoServers();
        $onA = $this->buy($tenant, $plan, $na);

        $this->assertContains($nb->id, $this->offered($onA, $tenant));
    }

    public function test_move_out_flag_keeps_services_on_the_server_but_not_between_its_own_nodes(): void
    {
        [$tenant, $a, , $na, $nb] = $this->twoServers(metaA: ['no_move_out' => true]);
        $na2 = $this->node($a, 'A-node-2');
        $plan = $this->plan($tenant, [$na, $na2, $nb]);
        $onA = $this->buy($tenant, $plan, $na);

        $offered = $this->offered($onA, $tenant);
        $this->assertNotContains($nb->id, $offered, '«خروج از این سرور» off: no other server');
        $this->assertContains($na2->id, $offered, 'a sideways move on the same box is not leaving it');
    }

    // ── one-way ─────────────────────────────────────────────────────────

    public function test_a_one_way_route_is_offered_forward_and_not_back(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, true);
        $this->rule($b, $a, false);

        $onA = $this->buy($tenant, $plan, $na);
        $this->assertContains($nb->id, $this->offered($onA, $tenant), 'A → B allowed');

        $onB = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $onA->bot_user_id, 'order_id' => $onA->order_id,
            'panel_id' => $b->id, 'location_id' => $nb->id, 'external_id' => 'on-b',
            'status' => 'active', 'data_limit_gb' => 10, 'expires_at' => now()->addDays(20),
        ]);
        $this->assertNotContains($na->id, $this->offered($onB, $tenant), 'B → A denied');

        $body = $this->tap($tenant, "svcmigrate:{$onB->id}");
        $this->assertStringNotContainsString("svcmigrateto:{$onB->id}:{$na->id}", $body);
    }

    public function test_the_denied_direction_is_refused_server_side_from_a_crafted_button(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($b, $a, false);
        $onB = $this->buy($tenant, $plan, $nb);

        $body = $this->tap($tenant, "svcmigrateto:{$onB->id}:{$na->id}");

        $this->assertStringContainsString('لوکیشن نامعتبر', $body);
        $this->assertNull($this->migrateOrder());
        $this->assertSame($b->id, (int) $onB->fresh()->panel_id);
    }

    public function test_the_allowed_direction_still_moves(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, true);
        $this->rule($b, $a, false);
        $onA = $this->buy($tenant, $plan, $na);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $this->assertSame($b->id, (int) $onA->fresh()->panel_id, 'no coefficient → a plain free move, straight away');
    }

    public function test_an_allowing_route_opens_a_server_closed_to_arrivals(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers(metaB: ['no_move_in' => true]);
        $this->rule($a, $b, true);
        $onA = $this->buy($tenant, $plan, $na);

        $this->assertContains($nb->id, $this->offered($onA, $tenant), 'the route for the exact pair outranks the panel flag');
    }

    public function test_an_allowing_route_outranks_the_origins_move_out_flag(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers(metaA: ['no_move_out' => true]);
        $this->rule($a, $b, true);
        $onA = $this->buy($tenant, $plan, $na);

        $this->assertContains($nb->id, $this->offered($onA, $tenant));
    }

    // ── coefficients ────────────────────────────────────────────────────

    public function test_a_route_coefficient_is_previewed_then_applied_to_volume_and_expiry(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, true, volume: 0.8, time: 0.75);
        $onA = $this->buy($tenant, $plan, $na);
        $onA->update(['expires_at' => now()->addDays(20)->addMinutes(5)]);

        $preview = $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $this->assertStringContainsString('حجم باقی‌مانده: ۱۰ گیگ ← ۸ گیگ', $preview);
        $this->assertStringContainsString('زمان باقی‌مانده: ۲۰ روز ← ۱۵ روز', $preview);
        $this->assertStringContainsString("svcmigrateok:{$onA->id}:{$nb->id}", $preview);
        $this->assertNull($this->migrateOrder(), 'nothing happens before the customer confirms');

        $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

        $order = $this->migrateOrder();
        $this->assertNotNull($order);
        $this->assertSame(0.8, (float) $order->meta['volume_ratio']);
        $this->assertSame(0.75, (float) $order->meta['time_ratio']);

        $moved = $onA->fresh();
        $this->assertSame($b->id, (int) $moved->panel_id);
        $this->assertSame(8.0, (float) $moved->data_limit_gb);
        $this->assertEqualsWithDelta(now()->addDays(15)->timestamp, $moved->expires_at->timestamp, 600, '20 days × 0.75 = 15');

        $spec = end(FakePanelAdapter::$createdSpecs);
        $this->assertSame(8.0, (float) $spec->dataLimitGb, 'the panel is asked for the scaled cap');
        $this->assertEqualsWithDelta(now()->addDays(15)->timestamp, $spec->expiresAt->timestamp, 600, 'and the scaled expiry');

        $report = MoveReport::summary($order->fresh(), $moved);
        $this->assertStringContainsString('ضریب انتقال این مسیر', $report);
        $this->assertStringNotContainsString('(بدون تغییر)', $report);
    }

    /**
     * An hour-long plan moved on a route with a time coefficient: the preview counts in hours, the
     * expiry scales to the minute, and the report says both times — a report of «۱۴۰۵/۰۷/۰۶ ←
     * ۱۴۰۵/۰۷/۰۶» told a customer who lost half their remaining hours that nothing had changed.
     */
    public function test_a_time_coefficient_on_an_hourly_plan_is_counted_and_reported_in_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-26 08:00:00', config('app.timezone')));
        try {
            [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
            $plan->update(['duration_days' => 0, 'duration_hours' => 12]);
            $this->rule($a, $b, true, time: 0.5);
            $onA = $this->buy($tenant, $plan, $na);
            $onA->update(['expires_at' => now()->addHours(10)->addMinutes(5)]);

            $preview = $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
            $this->assertStringContainsString('زمان باقی‌مانده: ۱۰ ساعت ← ۵ ساعت', $preview);

            $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

            $moved = $onA->fresh();
            $this->assertEqualsWithDelta(now()->addHours(5)->timestamp, $moved->expires_at->timestamp, 300);

            $report = MoveReport::summary($this->migrateOrder(), $moved);
            $this->assertStringContainsString('۱۸:۰۵', $report, 'the old expiry, to the minute');
            $this->assertStringContainsString('۱۳:۰', $report, 'the new one');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_coefficient_above_one_grows_the_remaining_volume(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, true, volume: 1.5);
        $onA = $this->buy($tenant, $plan, $na);
        $onA->update(['used_traffic_bytes' => 4 * 1073741824]);
        $expires = $onA->fresh()->expires_at;

        $this->confirmMove($tenant, $onA, $nb);

        $moved = $onA->fresh();
        $this->assertSame(9.0, (float) $moved->data_limit_gb, '6 GB left × 1.5');
        $this->assertEquals($expires->timestamp, $moved->expires_at->timestamp, 'no time coefficient → expiry untouched');
    }

    public function test_a_paid_move_shows_the_same_preview_on_the_invoice(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers(branding: ['location_change_price' => 5000]);
        $this->rule($a, $b, true, volume: 0.8);
        $onA = $this->buy($tenant, $plan, $na);

        $invoice = $this->confirmMove($tenant, $onA, $nb);

        $order = $this->migrateOrder();
        $this->assertSame(5000, (int) $order->amount, 'the flat change fee still applies on a priced route');
        $this->assertSame('pending', $order->status);
        $this->assertStringContainsString('۱۰ گیگ ← ۸ گیگ', $invoice);
        $this->assertSame($a->id, (int) $onA->fresh()->panel_id, 'nothing moves before payment');
    }

    /**
     * The whole ledger of a PAID move on a priced route: the flat fee is the only money, paid once
     * from the wallet however often the pay button is tapped, the coefficient is applied once, the
     * fee is revenue (a move is a sale of a service, not of a plan — no reseller-style plan charge),
     * and a refund gives back the fee without undoing the move.
     */
    public function test_a_paid_move_on_a_priced_route_is_charged_once_scaled_once_and_refunds_only_the_fee(): void
    {
        // CHARGE mode: without the rule the dearer twin's 30 000 gap would be billed on top.
        $tenant = $this->shop(['location_change_price' => 5000]);
        $a = $this->panel($tenant, 'Alpha');
        $b = $this->panel($tenant, 'Bravo');
        $na = $this->node($a, 'A-node');
        $nb = $this->node($b, 'B-node');
        $sold = $this->plan($tenant, [$na], 30000);
        $this->plan($tenant, [$nb], 60000);
        $this->rule($a, $b, true, volume: 0.8);
        $onA = $this->buy($tenant, $sold, $na);
        $customer = BotUser::find($onA->bot_user_id);
        app(WalletService::class)->credit($customer, 12000, 'adjustment', 'opening balance');

        $this->confirmMove($tenant, $onA, $nb);
        $order = $this->migrateOrder();
        $this->assertSame(5000, (int) $order->amount, 'the fee, and no price gap on a priced route');

        $this->tap($tenant, "pay:{$order->id}:wallet");
        $this->tap($tenant, "pay:{$order->id}:wallet");   // the double tap

        $order->refresh();
        $this->assertContains($order->status, [...Order::PAID_STATES]);
        $this->assertSame(1, $order->payments()->where('status', 'confirmed')->count());
        $this->assertSame(7000, (int) $customer->fresh()->wallet_balance, 'charged once');
        $this->assertSame($b->id, (int) $onA->fresh()->panel_id);
        $this->assertEqualsWithDelta(8.0, (float) $onA->fresh()->data_limit_gb, 0.001, 'scaled once, not ×0.8 twice');

        $this->assertSame(30000 + 5000, (int) Order::where('tenant_id', $tenant->id)->sales()->sum('amount'));
        $this->assertSame(2, Order::where('tenant_id', $tenant->id)->sales()->count());

        $result = app(RefundService::class)->refund($order->fresh(), deleteService: false, actorTelegramId: self::ADMIN);
        $this->assertSame(5000, $result['amount']);
        $this->assertSame(12000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame('active', $onA->fresh()->status, 'refunding the fee does not switch the moved service off');
        $this->assertSame($b->id, (int) $onA->fresh()->panel_id);
        $this->assertSame(5000, Money::refunds(Period::range(now()->subDay(), now()->addDay()), $tenant->id));
    }

    public function test_the_quota_meters_move_what_left_and_what_arrived(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $a->update(['sale_quota_gb' => 100]);
        $b->update(['sale_quota_gb' => 100]);
        $this->rule($a, $b, true, volume: 1.5);
        $onA = $this->buy($tenant, $plan, $na);
        $soldOnA = (float) $a->fresh()->sold_gb;

        $this->confirmMove($tenant, $onA, $nb);

        $this->assertEqualsWithDelta($soldOnA - 10, (float) $a->fresh()->sold_gb, 0.001, 'the source gets back the 10 GB that left');
        $this->assertEqualsWithDelta(15.0, (float) $b->fresh()->sold_gb, 0.001, 'the target carries the 15 GB that arrived');
    }

    public function test_a_priced_route_is_not_billed_the_price_gap(): void
    {
        // CHARGE mode would bill the dearer twin's 30 000 gap; the route's own coefficient prices it.
        $tenant = $this->shop(['location_change_price' => 0]);
        $a = $this->panel($tenant, 'Alpha');
        $b = $this->panel($tenant, 'Bravo');
        $na = $this->node($a, 'A-node');
        $nb = $this->node($b, 'B-node');
        $sold = $this->plan($tenant, [$na], 30000);
        $this->plan($tenant, [$nb], 60000);
        $this->rule($a, $b, true, volume: 0.5);
        $onA = $this->buy($tenant, $sold, $na);

        $this->confirmMove($tenant, $onA, $nb);

        $order = $this->migrateOrder();
        $this->assertSame(0, (int) $order->amount);
        $this->assertArrayNotHasKey('location_gap', $order->meta);
        $this->assertSame(5.0, (float) $onA->fresh()->data_limit_gb);
    }

    public function test_a_permission_only_route_is_still_billed_by_the_shop_mode(): void
    {
        $tenant = $this->shop(['location_change_price' => 0]);
        $a = $this->panel($tenant, 'Alpha');
        $b = $this->panel($tenant, 'Bravo');
        $na = $this->node($a, 'A-node');
        $nb = $this->node($b, 'B-node');
        $sold = $this->plan($tenant, [$na], 30000);
        $this->plan($tenant, [$nb], 60000);
        $this->rule($a, $b, true);
        $onA = $this->buy($tenant, $sold, $na);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $this->assertSame(30000, (int) $this->migrateOrder()->amount);
    }

    // ── tenant scoping ──────────────────────────────────────────────────

    public function test_a_rule_written_under_another_tenant_is_ignored(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $other = $this->shop();
        $this->rule($a, $b, false, tenantId: $other->id);
        $onA = $this->buy($tenant, $plan, $na);

        $this->assertContains($nb->id, $this->offered($onA, $tenant));
    }

    public function test_an_admin_of_another_shop_cannot_touch_the_rule(): void
    {
        [$tenant, $a, $b] = $this->twoServers();
        $rule = $this->rule($a, $b, true, volume: 0.8);
        $other = $this->shop();

        $this->tap($other, "ptrdel:{$rule->id}", self::ADMIN);
        $this->tap($other, "ptrtog:{$rule->id}", self::ADMIN);

        $this->assertTrue($rule->fresh()->allowed);
        $this->assertNotNull($rule->fresh());
    }

    public function test_a_customer_cannot_open_the_rules(): void
    {
        [$tenant, $a, $b] = $this->twoServers();
        $rule = $this->rule($a, $b, true);

        $this->tap($tenant, "ptrdel:{$rule->id}", self::CUSTOMER);

        $this->assertNotNull($rule->fresh());
    }

    // ── admin UI ────────────────────────────────────────────────────────

    public function test_the_panel_screen_offers_the_rules_and_the_move_out_switch(): void
    {
        [$tenant, $a] = $this->twoServers();

        // On the server's «💵 فروش و هزینه» page, one tap from its card.
        $this->assertStringContainsString("panelsale:{$a->id}", $this->tap($tenant, "apanel:{$a->id}", self::ADMIN));
        $body = $this->tap($tenant, "panelsale:{$a->id}", self::ADMIN);
        $this->assertStringContainsString("ptrlist:{$a->id}", $body);
        $this->assertStringContainsString("panelmoveout:{$a->id}", $body);

        $this->tap($tenant, "panelmoveout:{$a->id}", self::ADMIN);
        $this->assertFalse($a->fresh()->allowsMoveOut());
        $this->tap($tenant, "panelmoveout:{$a->id}", self::ADMIN);
        $this->assertTrue($a->fresh()->allowsMoveOut());
    }

    public function test_the_add_wizard_builds_an_allowed_route_with_coefficients(): void
    {
        [$tenant, $a, $b] = $this->twoServers();

        $list = $this->tap($tenant, "ptrlist:{$a->id}", self::ADMIN);
        $this->assertStringContainsString("ptrnew:{$a->id}", $list);

        $pick = $this->tap($tenant, "ptrnew:{$a->id}", self::ADMIN);
        $this->assertStringContainsString("ptrpick:{$a->id}:{$b->id}", $pick);
        $this->assertStringNotContainsString("ptrpick:{$a->id}:{$a->id}", $pick, 'a server is never its own target');

        $this->tap($tenant, "ptrpick:{$a->id}:{$b->id}", self::ADMIN);
        $this->tap($tenant, "ptrallow:{$a->id}:{$b->id}:1", self::ADMIN);

        $bad = $this->type($tenant, '25');
        $this->assertStringContainsString('بین ۰٫۱ تا ۱۰', $bad, 'out of range is refused and re-asked');

        $this->type($tenant, '۰٫۸');
        $this->type($tenant, '1.5');

        $rule = PanelTransferRule::where('from_panel_id', $a->id)->where('to_panel_id', $b->id)->first();
        $this->assertNotNull($rule);
        $this->assertSame($tenant->id, (int) $rule->tenant_id);
        $this->assertTrue($rule->allowed);
        $this->assertSame(0.8, $rule->volume_ratio);
        $this->assertSame(1.5, $rule->time_ratio);
        $this->assertArrayNotHasKey('transfer_wizard', BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    public function test_the_skip_buttons_leave_an_axis_without_a_coefficient(): void
    {
        [$tenant, $a, $b] = $this->twoServers();

        $this->tap($tenant, "ptrallow:{$a->id}:{$b->id}:1", self::ADMIN);
        $this->tap($tenant, 'ptrvskip', self::ADMIN);
        $this->type($tenant, '0.5');

        $rule = PanelTransferRule::where('from_panel_id', $a->id)->first();
        $this->assertNull($rule->volume_ratio);
        $this->assertSame(0.5, $rule->time_ratio);
    }

    public function test_a_denied_route_is_saved_at_once(): void
    {
        [$tenant, $a, $b] = $this->twoServers();

        $this->tap($tenant, "ptrallow:{$b->id}:{$a->id}:0", self::ADMIN);

        $rule = PanelTransferRule::where('from_panel_id', $b->id)->first();
        $this->assertFalse($rule->allowed);
        $this->assertNull($rule->volume_ratio);
    }

    public function test_a_route_can_be_edited_toggled_and_deleted(): void
    {
        [$tenant, $a, $b] = $this->twoServers();
        $rule = $this->rule($a, $b, true, volume: 0.8);

        $view = $this->tap($tenant, "ptrview:{$rule->id}", self::ADMIN);
        $this->assertStringContainsString("ptredv:{$rule->id}", $view);
        $this->assertStringContainsString("ptrdelask:{$rule->id}", $view);

        $this->tap($tenant, "ptredt:{$rule->id}", self::ADMIN);
        $this->type($tenant, '2');
        $this->assertSame(2.0, $rule->fresh()->time_ratio);

        $this->tap($tenant, "ptrclrv:{$rule->id}", self::ADMIN);
        $this->assertNull($rule->fresh()->volume_ratio);

        $this->tap($tenant, "ptrtog:{$rule->id}", self::ADMIN);
        $this->assertFalse($rule->fresh()->allowed);

        $this->tap($tenant, "ptrdelask:{$rule->id}", self::ADMIN);
        $this->assertNotNull($rule->fresh(), 'the first tap only asks');
        $this->tap($tenant, "ptrdel:{$rule->id}", self::ADMIN);
        $this->assertNull($rule->fresh());
    }

    public function test_cancel_returns_to_the_rules_list_or_the_rule(): void
    {
        $router = app(CancelRouter::class);

        $this->assertSame('ptrlist:7', $router->destination('ptrvol:7', true));
        $this->assertSame('ptrlist:7', $router->destination('ptrtime:7', true));
        $this->assertSame('ptrview:9', $router->destination('ptrvoled:9', true));
        $this->assertSame('ptrview:9', $router->destination('ptrtimeed:9', true));
    }

    public function test_cancel_mid_wizard_clears_the_bag_and_saves_nothing(): void
    {
        [$tenant, $a, $b] = $this->twoServers();

        $this->tap($tenant, "ptrallow:{$a->id}:{$b->id}:1", self::ADMIN);
        $this->tap($tenant, 'cancel', self::ADMIN);

        $meta = BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? [];
        $this->assertArrayNotHasKey('transfer_wizard', $meta);
        $this->assertArrayNotHasKey('awaiting', $meta);
        $this->assertSame(0, PanelTransferRule::count());
    }

    // ── review: expiry edge cases ───────────────────────────────────────

    public function test_a_service_with_no_expiry_stays_unlimited_on_the_new_server(): void
    {
        // A «بدون انقضا» plan: the fallback expiry built the moved service with `now()` as its end
        // — born expired on the target panel while the row still said «no expiry».
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $plan->update(['duration_days' => 0]);
        $onA = $this->buy($tenant, $plan, $na);
        $this->assertNull($onA->expires_at);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $spec = end(FakePanelAdapter::$createdSpecs);
        $this->assertSame($b->id, (int) $onA->fresh()->panel_id);
        $this->assertNull($spec->expiresAt, 'no expiry on the origin → none on the target');
        $this->assertNull($onA->fresh()->expires_at);
        $this->assertStringContainsString('بدون انقضا', MoveReport::summary($this->migrateOrder(), $onA->fresh()));
    }

    public function test_a_service_not_started_yet_keeps_its_hold_on_the_new_server(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $plan->update(['start_on_first_use' => true]);
        $onA = $this->buy($tenant, $plan, $na);
        $this->assertTrue($onA->starts_on_first_use);
        $this->assertSame(30, $onA->hold_days);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $spec = end(FakePanelAdapter::$createdSpecs);
        $this->assertSame(30, $spec->holdDays, 'the clock is still waiting for the first connection');
        $moved = $onA->fresh();
        $this->assertSame($b->id, (int) $moved->panel_id);
        $this->assertNull($moved->expires_at);
        $this->assertTrue($moved->starts_on_first_use);
        $this->assertSame(30, $moved->hold_days);
    }

    public function test_a_time_coefficient_scales_the_hold_of_a_service_not_started_yet(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $plan->update(['start_on_first_use' => true]);
        $this->rule($a, $b, true, time: 0.5);
        $onA = $this->buy($tenant, $plan, $na);

        $preview = $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
        $this->assertStringContainsString('۳۰ روز', $preview);
        $this->assertStringContainsString('۱۵ روز', $preview, 'the customer sees the hold shrink before confirming');
        $this->assertStringNotContainsString('نامحدود', $preview, 'a held service is not «unlimited»');
        $this->assertNull($this->migrateOrder());

        $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

        $spec = end(FakePanelAdapter::$createdSpecs);
        $this->assertSame(15, $spec->holdDays);
        $this->assertSame(15, $onA->fresh()->hold_days);
        $this->assertNull($onA->fresh()->expires_at);

        $report = MoveReport::summary($this->migrateOrder(), $onA->fresh());
        $this->assertStringContainsString('۳۰ روز ← ۱۵ روز', $report);
        $this->assertStringContainsString('اولین اتصال', $report);
    }

    public function test_a_held_service_moved_onto_a_panel_that_cannot_hold_gets_its_whole_length_from_now(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $plan->update(['start_on_first_use' => true, 'duration_days' => 10]);
        $onA = $this->buy($tenant, $plan, $na);
        $onA->update(['hold_days' => 12]); // e.g. two referral bonus days rode on the purchase
        FakePanelAdapter::$delayedStart = false;

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");

        $spec = end(FakePanelAdapter::$createdSpecs);
        $this->assertNull($spec->holdDays);
        $this->assertEqualsWithDelta(now()->addDays(12)->timestamp, $spec->expiresAt->timestamp, 120, 'the hold, not the plan');
        $moved = $onA->fresh();
        $this->assertFalse($moved->starts_on_first_use);
        $this->assertNull($moved->hold_days);
        $this->assertEqualsWithDelta(now()->addDays(12)->timestamp, $moved->expires_at->timestamp, 120, 'the row agrees with the panel');
        $this->assertStringContainsString('از همین حالا', MoveReport::summary($this->migrateOrder(), $moved));
    }

    public function test_an_expired_service_is_not_scaled_by_the_time_coefficient(): void
    {
        $past = now()->subDay();
        $this->assertEquals($past->timestamp, TransferRules::scaleExpiry($past, 2.0)->timestamp);
    }

    // ── review: the rule changes between the tap and the move ───────────

    public function test_a_stale_confirmation_after_the_coefficient_changed_shows_the_new_preview(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $rule = $this->rule($a, $b, true, volume: 0.9);
        $onA = $this->buy($tenant, $plan, $na);

        $first = $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
        $this->assertStringContainsString('۹ گیگ', $first);

        $rule->update(['volume_ratio' => 0.3]);
        $again = $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

        $this->assertNull($this->migrateOrder(), 'the customer agreed to ×0.9, not ×0.3');
        $this->assertSame($a->id, (int) $onA->fresh()->panel_id);
        $this->assertStringContainsString('۳ گیگ', $again, 'the new terms are shown to confirm again');

        $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");
        $this->assertSame(3.0, (float) $onA->fresh()->data_limit_gb, 'confirmed on the terms now shown');
    }

    public function test_a_stale_confirmation_after_the_rule_was_deleted_moves_nothing_unseen(): void
    {
        // SHRINK mode would scale the volume by price once the route's own coefficient is gone.
        $tenant = $this->shop(['location_change_price' => 0, 'location_change_mode' => 'shrink']);
        $a = $this->panel($tenant, 'Alpha');
        $b = $this->panel($tenant, 'Bravo');
        $na = $this->node($a, 'A-node');
        $nb = $this->node($b, 'B-node');
        $sold = $this->plan($tenant, [$na], 30000);
        $this->plan($tenant, [$nb], 60000);
        $rule = $this->rule($a, $b, true, volume: 0.9);
        $onA = $this->buy($tenant, $sold, $na);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
        $rule->delete();
        $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

        $this->assertNull($this->migrateOrder());
        $this->assertSame($a->id, (int) $onA->fresh()->panel_id);
    }

    public function test_a_confirmation_after_the_route_was_denied_is_refused(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $rule = $this->rule($a, $b, true, volume: 0.9);
        $onA = $this->buy($tenant, $plan, $na);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
        $rule->update(['allowed' => false]);
        $body = $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");

        $this->assertStringContainsString('لوکیشن نامعتبر', $body);
        $this->assertNull($this->migrateOrder());
    }

    public function test_a_paid_move_keeps_the_coefficient_stamped_at_the_invoice(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers(branding: ['location_change_price' => 5000]);
        $rule = $this->rule($a, $b, true, volume: 0.8, time: 0.5);
        $onA = $this->buy($tenant, $plan, $na);
        $onA->update(['expires_at' => now()->addDays(20)]);

        $this->tap($tenant, "svcmigrateto:{$onA->id}:{$nb->id}");
        $this->tap($tenant, "svcmigrateok:{$onA->id}:{$nb->id}");
        $order = $this->migrateOrder();
        $this->assertSame('pending', $order->status);

        // The seller changes their mind after the invoice was issued, then the customer pays.
        $rule->update(['volume_ratio' => 0.2, 'time_ratio' => 2.0]);
        app(OrderService::class)->markPaid($order->fresh());

        $moved = $onA->fresh();
        $this->assertSame($b->id, (int) $moved->panel_id);
        $this->assertSame(8.0, (float) $moved->data_limit_gb, 'the ×0.8 on the invoice');
        $this->assertEqualsWithDelta(now()->addDays(10)->timestamp, $moved->expires_at->timestamp, 600, 'and the ×0.5');
    }

    // ── review: eligibility beyond the route ────────────────────────────

    public function test_an_allowing_route_does_not_open_an_inactive_or_reseller_only_server(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, true, volume: 0.8);
        $onA = $this->buy($tenant, $plan, $na);

        $b->update(['status' => 'disabled']);
        $this->assertNotContains($nb->id, $this->offered($onA, $tenant), 'a route is a permission, not a health check');

        $b->update(['status' => 'active', 'audience' => 'reseller']);
        $this->assertNotContains($nb->id, $this->offered($onA, $tenant), 'nor an audience override');
    }

    public function test_a_reseller_sub_bot_moves_its_customers_under_the_parents_rules(): void
    {
        [$tenant, $a, $b, $na, $nb, $plan] = $this->twoServers();
        $this->rule($a, $b, false);
        $onA = $this->buy($tenant, $plan, $na);
        $sub = Tenant::create([
            'slug' => 'sub'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'parent_tenant_id' => $tenant->id, 'bot_token' => '2:T', 'bot_username' => 'subbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [99]],
        ]);

        $this->assertNotContains($nb->id, $this->offered($onA, $sub), 'the parent denied A → B');

        PanelTransferRule::query()->delete();
        $this->rule($a, $b, false, tenantId: $sub->id);
        $this->assertContains($nb->id, $this->offered($onA, $sub), 'a row under the sub-bot itself is not the catalogue owner\'s rule');
    }

    public function test_deleting_a_server_takes_its_routes_with_it(): void
    {
        [$tenant, $a, $b] = $this->twoServers();
        $this->rule($a, $b, true, volume: 0.8);
        $this->rule($b, $a, false);

        $b->delete();

        $this->assertSame(0, PanelTransferRule::count(), 'both directions cascade');
    }

    public function test_a_stale_wizard_button_does_not_overwrite_an_existing_route(): void
    {
        [$tenant, $a, $b] = $this->twoServers();
        $rule = $this->rule($a, $b, true, volume: 0.8, time: 0.5);

        // An old «۲ از ۴» message, tapped after the route was written.
        $body = $this->tap($tenant, "ptrallow:{$a->id}:{$b->id}:0", self::ADMIN);

        $rule->refresh();
        $this->assertTrue($rule->allowed, 'the written route is not silently flipped');
        $this->assertSame(0.8, $rule->volume_ratio);
        $this->assertSame(1, PanelTransferRule::count());
        $this->assertStringContainsString('قانون دارد', $body);
    }

    public function test_the_confirmation_callback_fits_telegrams_64_bytes(): void
    {
        $this->assertLessThanOrEqual(64, strlen('svcmigrateok:'.PHP_INT_MAX.':'.PHP_INT_MAX));
    }

    public function test_every_rule_change_is_audited(): void
    {
        [$tenant, $a, $b] = $this->twoServers();

        $this->tap($tenant, "ptrallow:{$a->id}:{$b->id}:0", self::ADMIN);
        $rule = PanelTransferRule::first();
        $this->tap($tenant, "ptrtog:{$rule->id}", self::ADMIN);
        $this->tap($tenant, "ptredv:{$rule->id}", self::ADMIN);
        $this->type($tenant, '0.7');
        $this->tap($tenant, "ptrdel:{$rule->id}", self::ADMIN);

        $actions = AuditLog::where('tenant_id', $tenant->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame([
            'panel.transfer_rule.saved', 'panel.transfer_rule.toggled', 'panel.transfer_rule.ratio', 'panel.transfer_rule.deleted',
        ], array_values(array_filter($actions, fn ($a) => str_starts_with($a, 'panel.transfer_rule.'))));
    }
}
