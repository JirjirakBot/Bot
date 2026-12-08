<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A 100% discount leaves nothing to pay, and no rail can take a zero — a bank gateway or crypto
 * processor refuses it, Stars has no zero invoice, card-to-card would want a receipt of nothing.
 * Whichever rail the customer taps, the order is completed as free: paid, delivered, no Payment row.
 */
class FullDiscountFreeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 5252;

    private const GW = 7;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        TelegramSender::flushBots();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,plan:Plan,loc:Location,buyer:BotUser} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'free'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:FREE', 'bot_username' => 'freebot',
            'branding' => ['admin_ids' => [900]],
            'payment_config' => [
                'stars' => ['rate' => 1000],
                'customgw' => ['gateways' => [['id' => self::GW, 'name' => 'GW', 'pay_url' => 'https://pay.test/{amount}', 'enabled' => true]], 'next_id' => self::GW + 1],
                'gateway' => ['driver' => 'zarinpal', 'merchant_id' => 'm-1'],
                'card' => ['number' => '6037991111111111', 'holder' => 'X'],
                'crypto' => ['cryptomus_merchant_id' => 'cm', 'cryptomus_api_key' => 'ck'],
                'nowpay' => ['api_key' => 'np'],
                'plisio' => ['api_key' => 'pl'],
            ],
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Pro',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);

        return compact('tenant', 'plan', 'loc', 'buyer');
    }

    /** A pending order with a 100% code applied the way the customer applies one. */
    private function freeOrder(array $w): Order
    {
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $w['loc']->id],
        ]);
        $code = DiscountCode::create([
            'tenant_id' => $w['tenant']->id, 'code' => 'ALL'.random_int(100, 99999), 'type' => 'percent',
            'value' => 100, 'is_active' => true,
        ]);
        $applyTo = new \ReflectionMethod(DiscountEntryScreen::class, 'applyTo');
        $this->assertNull($applyTo->invoke(app(DiscountEntryScreen::class), $w['tenant'], $w['buyer'], $order, $code->code));
        $this->assertSame(0, (int) $order->fresh()->amount, 'the code leaves nothing to pay');

        return $order->fresh();
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
            'message' => ['message_id' => 1, 'date' => time(), 'text' => 'invoice', 'chat' => ['id' => self::BUYER, 'type' => 'private']],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function rails(): array
    {
        return [
            'card' => ['pay:%d:card'],
            'gateway' => ['pay:%d:gateway'],
            'custom gateway' => ['paycg:%d:'.self::GW],
            'cryptomus' => ['pay:%d:crypto'],
            'nowpayments' => ['pay:%d:nowpay'],
            'plisio' => ['pay:%d:plisio'],
            'stars' => ['pay:%d:stars'],
            'wallet' => ['pay:%d:wallet'],
            'reseller credit' => ['pay:%d:rcredit'],
        ];
    }

    #[DataProvider('rails')]
    public function test_any_rail_completes_a_fully_discounted_order_as_free(string $callback): void
    {
        $w = $this->world();
        $order = $this->freeOrder($w);

        $out = $this->tap($w['tenant'], sprintf($callback, $order->id));

        $order->refresh();
        $this->assertSame('paid', $order->status, 'completed');
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count(), 'no zero-amount payment was opened on any rail');
        $this->assertStringContainsString('سفارش رایگان ثبت شد', $out);
        $this->assertStringNotContainsString('خطا در ایجاد پرداخت', $out);
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_double_tap_delivers_once_and_an_open_invoice_is_retired(): void
    {
        $w = $this->world();
        $order = $this->freeOrder($w);
        // An invoice opened on another rail before the code went on, still open.
        $stale = Payment::create(['order_id' => $order->id, 'tenant_id' => $w['tenant']->id, 'rail' => 'card',
            'amount' => 100000, 'expected_amount' => 100000, 'currency' => 'IRT', 'status' => 'pending']);

        $this->tap($w['tenant'], "pay:{$order->id}:gateway");
        $second = $this->tap($w['tenant'], "pay:{$order->id}:card");

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertStringContainsString('سفارش نامعتبر', $second);
        $this->assertSame('failed', $stale->fresh()->status, 'a transfer matched later cannot pay for it again');
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_receipt_under_review_is_decided_first(): void
    {
        $w = $this->world();
        $order = $this->freeOrder($w);
        Payment::create(['order_id' => $order->id, 'tenant_id' => $w['tenant']->id, 'rail' => 'card',
            'amount' => 100000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r/1.jpg']);

        $out = $this->tap($w['tenant'], "pay:{$order->id}:gateway");

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertStringContainsString('در حال بررسی', $out);
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }
}
