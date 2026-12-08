<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\TenantContext;
use App\Support\UserCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The plan-less sales of a reseller's sub-bot — extra volume, days and users on a service the
 * customer already has, and a «سرویس دلخواه» build — bill the reseller's credit at wholesale.
 *
 * They used to be exempt «by having no plan_id»: the customer paid the sub-bot retail, the parent's
 * panel built the gigabytes, and the reseller's credit never moved. Every order here is made through
 * the sub-bot's own screens, inside its TenantContext, as the webhook makes it.
 */
class ResellerTopUpCustomBillingTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 700;

    private Tenant $parent;

    private Tenant $sub;

    private Reseller $reseller;

    private Panel $panel;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        Queue::fake();

        // The owner's list: 1 000 a GB, 100 a day, 10 000 a user over the first.
        $this->parent = Tenant::create([
            'slug' => 'parent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PARENT', 'bot_username' => 'parentbot',
            'branding' => [
                'admin_ids' => [900], 'price_per_gb' => 1000, 'price_per_day' => 100, 'price_per_user' => 10000,
                UserCount::KEY => ['custom' => true, 'buy' => true],
                'custom_limits' => ['max_users' => 5, 'base_users' => 1],
            ],
            'switches' => ['custom_service' => true, 'service_name' => false],
        ]);
        $agent = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => 7777, 'role' => 'reseller']);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->parent->id, 'bot_user_id' => $agent->id, 'status' => 'active',
            'tier' => 'normal', 'discount_percent' => 20, 'credit' => 1_000_000,
        ]);
        $this->sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->parent->id, 'reseller_id' => $this->reseller->id,
            'currency' => 'IRT', 'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'branding' => ['admin_ids' => [7777]],
            'switches' => ['custom_service' => true, 'service_name' => false],
        ]);
        $this->reseller->forceFill(['tenant_id' => $this->sub->id])->save();

        $this->panel = Panel::create([
            'tenant_id' => $this->parent->id, 'type' => '3x-ui', 'name' => 'Srv', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->parent->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);

        $buyer = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $this->inSub(fn () => app(WalletService::class)->credit($buyer, 5_000_000, 'adjustment', 'opening balance'));
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function inSub(callable $fn): mixed
    {
        return TenantContext::for($this->sub, $fn);
    }

    private function buyer(): BotUser
    {
        return BotUser::acrossTenants()->where('tenant_id', $this->sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    /** A live service of the sub-bot's customer, on the parent's panel. */
    private function service(): Account
    {
        $buyer = $this->buyer();
        $origin = Order::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $buyer->id, 'order_id' => $origin->id,
            'panel_id' => $this->panel->id, 'external_id' => 'e'.$origin->id, 'sub_token' => 't'.$origin->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ]);
    }

    private function onLevel(int $perGb): void
    {
        $level = ResellerLevel::create(['tenant_id' => $this->parent->id, 'name' => 'طلایی', 'price_per_gb' => $perGb]);
        $this->reseller->update(['price_level_id' => $level->id]);
    }

    private function tap(string $data): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function dispatch(array $payload): string
    {
        return $this->inSub(function () use ($payload) {
            $bot = Nutgram::fake();
            BotFactory::fakeUsing(fn () => $bot);
            BotHandlers::register($bot, $this->sub->fresh());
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
        });
    }

    /** The order the last tap wrote. */
    private function lastOrder(): Order
    {
        return Order::acrossTenants()->where('tenant_id', $this->sub->id)->where('status', 'pending')->latest('id')->firstOrFail();
    }

    /** Paid from the customer's wallet, the way a one-tap wallet payment settles it. */
    private function pay(Order $order): Order
    {
        return $this->inSub(function () use ($order) {
            $this->assertTrue(app(OrderService::class)->settleFromWallet($order->fresh()));
            app(OrderService::class)->markPaid($order->fresh());

            return $order->fresh();
        });
    }

    /** A «سرویس دلخواه» of 10 GB / 30 days with three users, built through the sub-bot's wizard. */
    private function customOrder(): Order
    {
        $buyer = $this->buyer();
        $buyer->update(['meta' => array_merge($buyer->meta ?? [], [
            'awaiting' => null, 'custom_wizard' => ['gb' => 10, 'days' => 30, 'name' => 'ali'],
        ])]);
        $this->tap("customloc:{$this->location->id}");
        $this->tap('customusr:3');

        return Order::acrossTenants()->where('tenant_id', $this->sub->id)->where('meta->custom', true)->latest('id')->firstOrFail();
    }

    private function credit(): int
    {
        return (int) $this->reseller->fresh()->credit;
    }

    // ── what each sale costs ────────────────────────────────────────────────────────────────

    public function test_extra_volume_bills_the_reseller_retail_less_their_percent(): void
    {
        $account = $this->service();

        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->lastOrder();
        $this->assertSame(10000, (int) $order->amount, 'the customer pays the owner\'s list');

        $order = $this->pay($order);

        // 10 GB × 1 000 less 20%.
        $this->assertSame(8000, (int) $order->meta['reseller_cost']);
        $this->assertTrue($order->meta['reseller_charged']);
        $this->assertSame(1_000_000 - 8000, $this->credit());
        $row = ResellerTransaction::where('reseller_id', $this->reseller->id)->where('type', 'purchase')->sole();
        $this->assertSame(-8000, (int) $row->amount);
    }

    public function test_extra_volume_on_a_price_level_bills_the_levels_price_per_gb(): void
    {
        $this->onLevel(600);
        $account = $this->service();

        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->pay($this->lastOrder());

        $this->assertSame(10000, (int) $order->amount, 'the sub-bot customer still pays retail');
        $this->assertSame(6000, (int) $order->meta['reseller_cost'], '10 GB at the level\'s 600, not 20% off retail');
        $this->assertSame(1_000_000 - 6000, $this->credit());
    }

    public function test_extra_days_and_extra_users_bill_at_the_resellers_percent_even_on_a_level(): void
    {
        $this->onLevel(600);
        $account = $this->service();

        $this->tap("svcaddtimeset:{$account->id}:10");
        $days = $this->pay($this->lastOrder());
        $this->assertSame(1000, (int) $days->amount);
        $this->assertSame(800, (int) $days->meta['reseller_cost'], '10 days × 100 less 20% — a level prices volume only');

        $this->tap("svcusersset:{$account->id}:2");
        $users = $this->pay($this->lastOrder());
        $this->assertSame(20000, (int) $users->amount);
        $this->assertSame(16000, (int) $users->meta['reseller_cost'], '2 users × 10 000 less 20%');

        $this->assertSame(1_000_000 - 800 - 16000, $this->credit());
    }

    public function test_a_custom_build_bills_its_volume_days_and_users_at_the_resellers_percent(): void
    {
        $order = $this->customOrder();
        // 10 GB × 1 000 + 30 days × 100 + 2 users over the first × 10 000.
        $this->assertSame(33000, (int) $order->amount);
        $this->assertNull($order->plan_id);

        $order = $this->pay($order);

        $this->assertSame(26400, (int) $order->meta['reseller_cost'], '33 000 less 20%');
        $this->assertSame(1_000_000 - 26400, $this->credit());
    }

    public function test_a_custom_build_on_a_price_level_bills_the_volume_at_the_level(): void
    {
        $this->onLevel(600);

        $order = $this->pay($this->customOrder());

        $this->assertSame(33000, (int) $order->amount);
        // 10 GB × 600, then the days (3 000) and the users (20 000) at 20% off.
        $this->assertSame(6000 + 2400 + 16000, (int) $order->meta['reseller_cost']);
        $this->assertSame(1_000_000 - 24400, $this->credit());
    }

    /**
     * A level dearer than the owner's own list never debits the reseller more than the customer was
     * quoted for the same volume: the level price is capped at retail.
     */
    public function test_a_level_dearer_than_retail_bills_extra_volume_at_retail(): void
    {
        $this->onLevel(1500);
        $account = $this->service();

        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->pay($this->lastOrder());

        $this->assertSame(10000, (int) $order->amount);
        $this->assertSame(10000, (int) $order->meta['reseller_cost'], 'not 10 × 1 500 = 15 000');
    }

    public function test_a_level_dearer_than_retail_bills_a_custom_build_at_most_retail(): void
    {
        $this->onLevel(1500);

        $order = $this->pay($this->customOrder());

        // The build at the level is 15 000 + 2 400 = 17 400, dearer than its retail 13 000; the users
        // (20 000) at 20% off as before.
        $this->assertSame(13000 + 16000, (int) $order->meta['reseller_cost']);
    }

    // ── once, and only for a sale ───────────────────────────────────────────────────────────

    public function test_a_replayed_confirmation_charges_once(): void
    {
        $account = $this->service();
        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->pay($this->lastOrder());

        // The stuck-order sweep and a replayed webhook both reach markPaid on a paid order.
        $this->inSub(fn () => app(OrderService::class)->markPaid($order->fresh()));
        $this->inSub(fn () => app(OrderService::class)->markPaid($order->fresh()));

        $this->assertSame(1_000_000 - 8000, $this->credit());
        $this->assertSame(1, ResellerTransaction::where('reseller_id', $this->reseller->id)->where('type', 'purchase')->count());
    }

    public function test_free_hand_outs_in_the_same_shapes_bill_nothing(): void
    {
        $account = $this->service();
        $buyer = $this->buyer();

        // A trial extension, a referral's free volume, a bulk gift and a referral-milestone build:
        // written `paid` at 0, and reached by markPaid all the same through the stuck-order sweep.
        $free = [
            ['type' => 'topup', 'meta' => ['account_id' => $account->id, 'add_gb' => 5, 'trial_ext' => true]],
            ['type' => 'topup', 'meta' => ['account_id' => $account->id, 'add_gb' => 5, 'referral_volume' => true]],
            ['type' => 'topup', 'meta' => ['account_id' => $account->id, 'add_days' => 7, 'bulk_gift' => true]],
            ['type' => 'new', 'meta' => ['custom' => true, 'custom_gb' => 10, 'custom_days' => 30, 'location_id' => $this->location->id, 'referral_milestone' => 5]],
        ];
        foreach ($free as $shape) {
            $order = Order::create([
                'tenant_id' => $this->sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => null,
                'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            ] + $shape);
            $this->inSub(fn () => app(OrderService::class)->markPaid($order->fresh()));
            $this->assertArrayNotHasKey('reseller_charged', $order->fresh()->meta);
        }

        $this->assertSame(1_000_000, $this->credit());
        $this->assertSame(0, ResellerTransaction::where('reseller_id', $this->reseller->id)->count());

        // Nor is a wallet top-up — it buys the customer balance, not capacity — so a shop with no
        // credit left may still take one.
        $wallet = Order::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $buyer->id, 'plan_id' => null, 'type' => 'topup',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);
        $this->reseller->update(['credit' => 0]);
        $this->assertNull(app(OrderService::class)->resellerSaleBlockForOrder($this->sub, $wallet->fresh()));
    }

    public function test_a_discount_code_that_zeroes_the_price_is_still_a_sale_the_reseller_pays_for(): void
    {
        $account = $this->service();
        $order = Order::create([
            'tenant_id' => $this->sub->id, 'bot_user_id' => $this->buyer()->id, 'plan_id' => null, 'type' => 'topup',
            'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 10, 'base_amount' => 10000, 'discount_id' => 1],
        ]);

        $this->inSub(fn () => app(OrderService::class)->markPaid($order->fresh()));

        $this->assertSame(8000, (int) $order->fresh()->meta['reseller_cost'], 'the code came out of the reseller\'s margin');
        $this->assertSame(1_000_000 - 8000, $this->credit());
    }

    // ── the point of sale ───────────────────────────────────────────────────────────────────

    public function test_the_floor_refuses_a_top_up_and_a_custom_build_the_credit_cannot_cover(): void
    {
        $account = $this->service();
        $this->tap("svcaddgb:{$account->id}:10");
        $topup = $this->lastOrder();
        $custom = $this->customOrder();

        // 8 000 owed on the top-up, 26 400 on the build; a normal-tier floor is 0.
        $this->reseller->update(['credit' => 7999]);
        $sale = app(OrderService::class);
        $this->assertNotNull($sale->resellerSaleBlockForOrder($this->sub, $topup->fresh()));
        $this->assertNotNull($sale->resellerSaleBlockForOrder($this->sub, $custom->fresh()));

        // Through the real payment button: refused before the customer's wallet moves.
        $wallet = (int) $this->buyer()->wallet_balance;
        $out = $this->tap("pay:{$topup->id}:wallet");
        $this->assertStringContainsString('ظرفیت فروش این فروشگاه', $out);
        $this->assertSame('pending', $topup->fresh()->status);
        $this->assertSame($wallet, (int) $this->buyer()->wallet_balance, 'customer not charged');
        $this->assertSame(7999, $this->credit());

        // Exactly enough is enough.
        $this->reseller->update(['credit' => 8000]);
        $this->assertNull($sale->resellerSaleBlockForOrder($this->sub, $topup->fresh()));
        $this->assertNotNull($sale->resellerSaleBlockForOrder($this->sub, $custom->fresh()));
        $this->reseller->update(['credit' => 26400]);
        $this->assertNull($sale->resellerSaleBlockForOrder($this->sub, $custom->fresh()));
    }

    public function test_a_lapsed_resellers_sub_bot_is_refused_a_top_up(): void
    {
        $account = $this->service();
        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->lastOrder();

        $this->reseller->update(['status' => 'suspended']);

        $block = app(OrderService::class)->resellerSaleBlockForOrder($this->sub, $order->fresh());
        $this->assertSame('فروشگاه موقتاً غیرفعال است. لطفاً بعداً تلاش کنید.', $block);
    }

    public function test_a_late_confirmation_after_a_suspend_still_bills_wholesale_not_retail(): void
    {
        $this->onLevel(600);
        $account = $this->service();
        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->lastOrder();

        // A card receipt sent while they traded, approved after the shop was suspended.
        $this->reseller->update(['status' => 'suspended']);
        $this->inSub(fn () => app(OrderService::class)->markPaid($order->fresh()));

        $this->assertSame(6000, (int) $order->fresh()->meta['reseller_cost'], 'the level\'s price, not retail');
        $this->assertSame(1_000_000 - 6000, $this->credit());
    }

    // ── undone ──────────────────────────────────────────────────────────────────────────────

    public function test_an_admin_refund_of_a_top_up_returns_the_wholesale_to_the_reseller(): void
    {
        $account = $this->service();
        $this->tap("svcaddgb:{$account->id}:10");
        $order = $this->pay($this->lastOrder());
        $this->assertSame(1_000_000 - 8000, $this->credit());

        // Charged to the reseller → a partial refund would hand back the whole cost for half the price.
        $this->assertTrue(RefundService::partialBlocked($order));

        $result = $this->inSub(fn () => app(RefundService::class)->refund($order->fresh(), false));

        $this->assertNotNull($result);
        $this->assertSame(10000, $result['amount']);
        $this->assertSame(1_000_000, $this->credit());
        $this->assertTrue($order->fresh()->meta['reseller_charge_reversed']);
        $back = ResellerTransaction::where('reseller_id', $this->reseller->id)->where('type', 'refund')->sole();
        $this->assertSame(8000, (int) $back->amount);
    }

    public function test_a_failed_custom_build_refunded_to_the_wallet_returns_the_wholesale(): void
    {
        $order = $this->pay($this->customOrder());
        $this->assertSame(1_000_000 - 26400, $this->credit());
        $wallet = (int) $this->buyer()->wallet_balance;

        $this->assertTrue($this->inSub(fn () => app(OrderService::class)->refundToWallet($order->fresh())));

        $this->assertSame(1_000_000, $this->credit());
        $this->assertSame($wallet + 33000, (int) $this->buyer()->wallet_balance);

        // Twice is still once.
        $this->inSub(fn () => app(OrderService::class)->reverseResellerCharge($order->fresh()));
        $this->assertSame(1_000_000, $this->credit());
    }
}
