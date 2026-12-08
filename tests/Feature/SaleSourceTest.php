<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\SaleSource;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📣 فروش از کدام کانال» — the report the shop's busiest sales tool never had.
 *
 * The broadcast — the thing sellers use several times a week — reported a
 * recipient count and then nothing. So the one question worth asking could be answered for every
 * channel except the busiest one.
 *
 * Two properties carry the whole feature. The precedence has to be the stated one, because an order
 * can honestly belong to three channels at once and a report that picks differently on different
 * days is worse than no report. And the answer has to be STAMPED rather than derived: every input
 * to it — the customer's referrer, their last broadcast — is mutable, so a
 * report rebuilt at read time silently rewrites last month's history.
 */
class SaleSourceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        $this->tenant = $this->shop();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $attrs = []): Tenant
    {
        $tenant = Tenant::create(array_merge([
            'slug' => 'src-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'srcbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private int $nextTelegramId = 100000;

    private function user(array $attrs = [], ?Tenant $tenant = null): BotUser
    {
        return BotUser::create(array_merge([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            // A counter, not random_int(): two random ids in one test collided on the unique key
            // (tenant_id, telegram_id) now and then, and the suite went red for nothing.
            'telegram_id' => $this->nextTelegramId++,
            'first_name' => 'C',
        ], $attrs));
    }

    private function order(BotUser $user, array $attrs = []): Order
    {
        return Order::create(array_merge([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000,
        ], $attrs));
    }

    private function code(string $code, array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $this->tenant->id, 'code' => $code,
            'type' => 'percent', 'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    /** A sellable plan on a working panel, for the one test that walks the real payment path. */
    private function plan(): Plan
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'عمومی', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 200000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $plan->locations()->attach($node->id);

        return $plan;
    }

    private function tap(string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── AC-12 · the precedence ──────────────────────────────────────────

    public function test_each_order_resolves_to_the_source_that_earned_it(): void
    {
        $this->code('WIN-AAA111');
        $wheel = $this->order($this->user(), ['discount_code' => 'WIN-AAA111']);

        $broadcastee = $this->user(['last_broadcast_at' => now()->subHours(2)]);
        $broadcast = $this->order($broadcastee);

        $referrer = $this->user();
        $fromReferral = $this->order($this->user(['referrer_id' => $referrer->id]));

        $organic = $this->order($this->user());

        $this->assertSame('lottery', SaleSource::of($wheel));
        $this->assertSame('broadcast', SaleSource::of($broadcast));
        $this->assertSame('referral', SaleSource::of($fromReferral));
        $this->assertSame('organic', SaleSource::of($organic));
    }

    /** Each automated ladder is its own channel: they have different economics, not one «تخفیف». */
    public function test_every_automated_ladder_is_told_apart_from_the_others(): void
    {
        foreach (['WIN-' => 'lottery'] as $prefix => $expected) {
            $code = $prefix.'X'.random_int(1000, 9999);
            $this->code($code);
            $order = $this->order($this->user(), ['discount_code' => $code]);

            $this->assertSame($expected, SaleSource::of($order), $prefix);
        }

        // A code the seller wrote by hand is none of them.
        $this->code('NOWRUZ');
        $this->assertSame('code', SaleSource::of($this->order($this->user(), ['discount_code' => 'NOWRUZ'])));
    }

    // ── AC-13 · the code wins ───────────────────────────────────────────

    public function test_a_code_on_the_order_outranks_the_customers_history(): void
    {
        $this->code('NOWRUZ');
        $buyer = $this->user(['referrer_id' => $this->user()->id, 'last_broadcast_at' => now()->subHour()]);

        $order = $this->order($buyer, ['discount_code' => 'NOWRUZ']);

        $this->assertSame('code', SaleSource::of($order));
    }

    /** A code the seller has since deleted was still a code the customer typed. */
    public function test_a_deleted_code_is_still_a_code(): void
    {
        $order = $this->order($this->user(['referrer_id' => $this->user()->id]), ['discount_code' => 'GONE99']);

        $this->assertSame('code', SaleSource::of($order));
    }

    /**
     * A reseller's customer types a code minted on the PARENT seller — OfferCode always creates on
     * the source tenant. Looking only at the sub-tenant's own codes reported every automated ladder
     * in every reseller's shop as a manual one.
     */
    public function test_a_reseller_reads_its_parents_offer_codes(): void
    {
        $sub = $this->shop(['type' => 'reseller', 'parent_tenant_id' => $this->tenant->id]);
        $this->code('WIN-PARENT1');   // owned by the parent
        $order = $this->order($this->user([], $sub), ['discount_code' => 'WIN-PARENT1']);

        $this->assertSame('lottery', SaleSource::of($order));
    }

    // ── AC-14 · the broadcast window ────────────────────────────────────

    public function test_a_stale_broadcast_stamp_does_not_claim_the_sale(): void
    {
        $buyer = $this->user([
            'referrer_id' => $this->user()->id,
            'last_broadcast_at' => now()->subHours(SaleSource::BROADCAST_WINDOW_HOURS + 1),
        ]);

        $this->assertSame('referral', SaleSource::of($this->order($buyer)));

        // Inside the window, the broadcast is the last thing that touched them and takes the sale.
        $buyer->forceFill(['last_broadcast_at' => now()->subHours(1)])->save();
        $this->assertSame('broadcast', SaleSource::of($this->order($buyer->fresh())));
    }

    /** A broadcast sent AFTER the order was placed cannot have caused it. */
    public function test_a_broadcast_that_arrived_after_the_order_never_claims_it(): void
    {
        $buyer = $this->user(['last_broadcast_at' => now()]);
        $order = $this->order($buyer, ['created_at' => now()->subDays(2)]);

        $this->assertSame('organic', SaleSource::of($order->fresh()));
    }

    // ── the stamp is taken once, at payment ─────────────────────────────

    /**
     * Everything the classification reads is mutable. If the source were derived at report time, a
     * customer whose referrer is changed would silently move last month's revenue from one
     * channel to another.
     */
    public function test_the_source_is_frozen_when_the_money_is_taken(): void
    {
        Queue::fake();
        $buyer = $this->user(['referrer_id' => $this->user()->id]);
        $order = $this->order($buyer, ['status' => 'pending', 'plan_id' => $this->plan()->id]);

        app(OrderService::class)->markPaid($order);
        $this->assertSame('referral', $order->fresh()->source);

        // The customer is re-attributed later; the sale that already happened does not move.
        $buyer->forceFill(['referrer_id' => null, 'last_broadcast_at' => now()])->save();
        $this->assertSame('referral', $order->fresh()->source);
    }

    // ── AC-24 · a broadcast stamps who it reached ───────────────────────

    public function test_a_broadcast_stamps_the_people_it_reached(): void
    {
        $reached = $this->user();
        $untouched = $this->user();

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(200, [], json_encode([
            'ok' => true, 'result' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
        ])));

        (new BroadcastMessageJob($this->tenant->id, [(int) $reached->telegram_id], 'سلام', null, 'batch-src'))->handle();

        $this->assertNotNull($reached->fresh()->last_broadcast_at);
        $this->assertNull($untouched->fresh()->last_broadcast_at, 'somebody outside the audience is untouched');
    }

    // ── AC-15 / AC-16 / AC-17 · the report ──────────────────────────────

    public function test_the_report_totals_each_source_in_a_fixed_number_of_queries(): void
    {
        $this->paidFrom('broadcast', 3, 100000);
        $this->paidFrom('referral', 1, 500000);
        // Outside the window, so it must not be counted.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 900000,
            'source' => 'referral', 'created_at' => now()->subDays(60),
        ]);

        DB::enableQueryLog();
        $report = SaleSource::report($this->tenant, 30);
        $small = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        $byKey = collect($report)->keyBy('source');
        $this->assertSame(3, $byKey['broadcast']['orders']);
        $this->assertSame(300000, $byKey['broadcast']['revenue']);
        $this->assertSame(100000, $byKey['broadcast']['aov']);
        $this->assertSame(1, $byKey['referral']['orders'], 'the 60-day-old order is outside the window');
        $this->assertSame(500000, $byKey['referral']['revenue']);

        // Strongest channel first, so the seller reads the answer before the detail.
        $this->assertSame('referral', $report[0]['source']);

        // Ten times the orders, the same number of queries.
        $this->paidFrom('broadcast', 30, 100000);
        DB::flushQueryLog();
        DB::enableQueryLog();
        SaleSource::report($this->tenant, 30);
        $this->assertSame($small, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    /** Orders placed before the column existed are said to be unknown, not folded into «مستقیم». */
    public function test_orders_from_before_this_feature_are_reported_as_unknown(): void
    {
        $this->order($this->user());   // no source stamped

        $report = SaleSource::report($this->tenant, 30);

        $this->assertSame(1, $report[0]['orders']);
        $this->assertNull($report[0]['source']);
        $this->assertStringContainsString('نامشخص', $report[0]['label']);
    }

    public function test_the_report_never_reaches_another_shop(): void
    {
        $other = $this->shop();
        $this->paidFrom('referral', 2, 100000);
        Order::create([
            'tenant_id' => $other->id, 'bot_user_id' => $this->user([], $other)->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 700000, 'source' => 'referral',
        ]);

        $report = SaleSource::report($this->tenant, 30);

        $this->assertSame(200000, collect($report)->firstWhere('source', 'referral')['revenue']);
    }

    /** Free deliveries — gifts, trials, family children — are activity, not revenue. */
    public function test_free_and_unpaid_orders_are_not_revenue(): void
    {
        $this->order($this->user(), ['source' => 'referral', 'status' => 'pending', 'amount' => 400000]);
        $this->paidFrom('referral', 1, 100000);

        $report = SaleSource::report($this->tenant, 30);

        $this->assertSame(1, collect($report)->firstWhere('source', 'referral')['orders']);
        $this->assertSame(100000, collect($report)->firstWhere('source', 'referral')['revenue']);
    }

    public function test_a_customer_cannot_read_the_channel_report(): void
    {
        $customer = $this->user();
        $this->paidFrom('referral', 1, 100000);

        $out = $this->tap('stats:sources', (int) $customer->telegram_id);

        $this->assertStringNotContainsString('فروش از کدام کانال', $out);
    }

    public function test_an_admin_reads_the_report_and_the_rule_behind_it(): void
    {
        $this->paidFrom('broadcast', 2, 150000);

        $out = $this->tap('stats:sources', self::ADMIN);

        $this->assertStringContainsString('فروش از کدام کانال', $out);
        $this->assertStringContainsString('پیام همگانی', $out);
        // The precedence is a judgement, so the screen has to say what it was.
        $this->assertStringContainsString('فقط به یک کانال', $out);
    }

    private function paidFrom(string $source, int $count, int $amount): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->order($this->user(), ['source' => $source, 'amount' => $amount]);
        }
    }
}
