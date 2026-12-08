<?php

namespace Tests\Feature;

use App\Accounting\RailSurcharge;
use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCashbackRule;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Payment\Facade\Payment as Gateway;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «کارمزد درگاه» paid by the customer — money-critical, so every place the amount travels is pinned:
 * the payable total, the invoice line, what the bank is asked for and verified against, what a wallet
 * top-up credits, what cashback is priced on, and how the accounts read it.
 */
class GatewaySurchargeTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 555;

    private SurchargeFakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
        $this->gateway = new SurchargeFakeGateway;
        Gateway::swap($this->gateway);
    }

    private int $n = 0;

    /** @return array{0: Tenant, 1: BotUser} */
    private function shop(): array
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "sur{$n}", 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => "1:S{$n}", 'bot_username' => 'acmebot',
            'branding' => ['admin_ids' => [900]],
            'payment_config' => ['gateway' => ['driver' => 'zarinpal', 'merchant_id' => 'm-1']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 0]);

        return [$tenant, $user];
    }

    private function order(Tenant $tenant, BotUser $user, int $amount, array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => $meta ? 'topup' : 'new',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => $meta,
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => self::BUYER, 'type' => 'private']],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    // ── The arithmetic ──────────────────────────────────────────────────

    public function test_a_setting_stored_in_a_mode_that_no_longer_exists_reads_as_off(): void
    {
        [$tenant] = $this->shop();
        $branding = $tenant->branding ?? [];
        $branding['rail_surcharge'] = ['gateway' => ['mode' => 'share', 'value' => 50]];
        $tenant->update(['branding' => $branding]);

        $this->assertSame(['mode' => 'off', 'value' => 0.0], RailSurcharge::for($tenant->fresh(), 'gateway'));
        $this->assertSame(0, RailSurcharge::on($tenant->fresh(), 'gateway', 200000));
    }

    public function test_a_flat_percent_of_the_amount_and_the_rails_it_never_touches(): void
    {
        [$tenant] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 1.5);

        $this->assertSame(7500, RailSurcharge::on($tenant->fresh(), 'gateway', 500000));
        $this->assertSame(0, RailSurcharge::on($tenant->fresh(), 'card', 500000), 'card-to-card carries no surcharge');
        $this->assertSame(0, RailSurcharge::on($tenant->fresh(), 'wallet', 500000));
        $this->assertSame(0, RailSurcharge::on($tenant->fresh(), 'gateway', 0), 'a zero invoice stays zero');
    }

    public function test_a_percent_cannot_be_stored_above_its_ceiling(): void
    {
        [$tenant] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 80);

        $this->assertSame(RailSurcharge::MAX_PERCENT, RailSurcharge::for($tenant->fresh(), 'gateway')['value']);
    }

    public function test_the_payable_total_for_a_zero_order_is_zero_with_no_surcharge(): void
    {
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);

        $this->assertSame(['amount' => 0, 'surcharge_amount' => null], RailSurcharge::payableFor($this->order($tenant->fresh(), $user, 0), 'gateway'));
    }

    // ── Through the real checkout ───────────────────────────────────────

    public function test_the_invoice_charges_base_plus_fee_on_the_discounted_price_and_says_so(): void
    {
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);
        $order = $this->order($tenant->fresh(), $user, 500000);
        // A discount lands on the order BEFORE the rail is picked — the surcharge must follow it.
        $order->update(['amount' => 400000]);
        $this->gateway->payWith = new RedirectionForm('https://bank.test/pay', [], 'GET');

        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:gateway");

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(408000, (int) $payment->amount);
        $this->assertSame(8000, (int) $payment->surcharge_amount);
        $this->assertSame(408000, $this->gateway->amount, 'the bank is asked for the total');
        $this->assertStringContainsString('کارمزد درگاه', $out);
        $this->assertStringContainsString('408,000', $out);
        $this->assertStringContainsString('400,000', $out);
        $this->assertSame(400000, (int) $order->fresh()->amount, 'the order — the sale — is untouched');
    }

    public function test_with_the_setting_off_nothing_changes(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, 300000);
        $this->gateway->payWith = new RedirectionForm('https://bank.test/pay', [], 'GET');

        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:gateway");

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(300000, (int) $payment->amount);
        $this->assertNull($payment->surcharge_amount);
        $this->assertStringNotContainsString('کارمزد درگاه', $out);
    }

    public function test_the_callback_verifies_the_charged_total_and_settles_the_order(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);
        $order = $this->order($tenant->fresh(), $user, 400000);
        $payment = $order->payments()->create(RailSurcharge::payableFor($order, 'gateway') + [
            'tenant_id' => $tenant->id, 'rail' => 'gateway', 'currency' => 'IRT', 'status' => 'pending', 'external_ref' => 'A-1',
        ]);
        $this->gateway->verifyWith = new Receipt('zarinpal', '777');

        $this->get("/payments/callback/gateway/{$payment->id}");

        $this->assertSame(408000, $this->gateway->amount, 'verified against what was charged, not the price');
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_top_up_credits_the_base_and_not_the_fee(): void
    {
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);
        $order = $this->order($tenant->fresh(), $user, 1000000, ['wallet_topup' => true]);
        $payment = $order->payments()->create(RailSurcharge::payableFor($order, 'gateway') + [
            'tenant_id' => $tenant->id, 'rail' => 'gateway', 'currency' => 'IRT', 'status' => 'pending',
        ]);
        $this->assertSame(1020000, (int) $payment->amount);

        app(PaymentReviewService::class)->approve($payment, null, 'gateway');
        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame(1000000, (int) $user->fresh()->wallet_balance);
    }

    public function test_cashback_is_priced_on_the_base(): void
    {
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 10);
        PaymentCashbackRule::create([
            'tenant_id' => $tenant->id, 'name' => 'ten', 'rail' => 'all', 'min_amount' => 0,
            'reward_type' => 'percent', 'reward_value' => 10, 'is_active' => true,
        ]);
        $order = $this->order($tenant->fresh(), $user, 1000000, ['wallet_topup' => true]);
        $payment = $order->payments()->create(RailSurcharge::payableFor($order, 'gateway') + [
            'tenant_id' => $tenant->id, 'rail' => 'gateway', 'currency' => 'IRT', 'status' => 'pending',
        ]);

        app(PaymentReviewService::class)->approve($payment, null, 'gateway');
        app(OrderService::class)->markPaid($order->fresh());

        // 1,000,000 loaded + 10% cashback on 1,000,000 — not on the 1,100,000 charged.
        $this->assertSame(1100000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_hybrid_checkout_charges_the_shortfall_plus_fee_and_settles_the_order_on_the_base(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        $user->forceFill(['wallet_balance' => 60000])->save();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);
        $order = $this->order($tenant->fresh(), $user, 100000);

        $this->tap($tenant->fresh(), "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $tenant->id)->where('type', 'topup')->firstOrFail();
        $this->assertSame(40000, (int) $topup->amount, 'the shortfall, not the price');

        $this->gateway->payWith = new RedirectionForm('https://bank.test/pay', [], 'GET');
        $this->tap($tenant->fresh(), "pay:{$topup->id}:gateway");
        $payment = Payment::where('order_id', $topup->id)->firstOrFail();
        $this->assertSame(40800, (int) $payment->amount, 'shortfall + 2% of the shortfall');
        $this->assertSame(800, (int) $payment->surcharge_amount);

        $this->gateway->verifyWith = new Receipt('zarinpal', '778');
        $this->get("/payments/callback/gateway/{$payment->id}");

        // 60,000 + 40,000 credited (never the 800 fee) − 100,000 for the order = exactly nothing left.
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame('paid', $order->fresh()->status, 'the order settled from the wallet the fee never touched');
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_the_mini_app_top_up_charges_the_fee_credits_the_base_and_tells_the_customer(): void
    {
        [$tenant, $user] = $this->shop();
        RailSurcharge::set($tenant, 'gateway', RailSurcharge::PERCENT, 2);
        $this->gateway->payWith = new RedirectionForm('https://bank.test/pay', [], 'GET');

        $params = ['auth_date' => (string) time(), 'query_id' => 'Q', 'user' => json_encode(['id' => self::BUYER, 'first_name' => 'B'])];
        ksort($params);
        $check = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($params), $params));
        $params['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', (string) $tenant->bot_token, 'WebAppData', true));

        $response = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => http_build_query($params), 'amount' => 500000]);

        $response->assertOk()->assertJson(['amount' => 500000, 'fee' => 10000, 'total' => 510000]);
        $payment = Payment::where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
        $this->assertSame(510000, (int) $payment->amount);
        $this->assertSame(510000, $this->gateway->amount, 'the bank is asked for the total');
        // The webview used to drop `fee`/`total` and redirect with no word about the extra 10,000.
        // …and the v2 wallet flow says it, with the server's `fee` and `total`, before the bank page opens.
        $this->assertStringContainsString("'مبلغ قابل پرداخت ' + fmt.toman(r.total) + ' (شامل ' + fmt.toman(r.fee) + ' کارمزد درگاه)'", file_get_contents(resource_path('js/miniapp-v2/flow-wallet.js')));

        $this->gateway->verifyWith = new Receipt('zarinpal', '779');
        $this->get("/payments/callback/gateway/{$payment->id}");

        $this->assertSame(500000, (int) $user->fresh()->wallet_balance, 'the wallet gets what was loaded, not the fee');
    }

    public function test_a_reseller_sub_bot_charges_by_its_own_setting_never_its_parents(): void
    {
        [$parent] = $this->shop();
        RailSurcharge::set($parent, 'gateway', RailSurcharge::PERCENT, 5);
        $child = Tenant::create([
            'slug' => 'sur-child', 'name' => 'Sub', 'type' => 'reseller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => '1:CHILD', 'parent_tenant_id' => $parent->id, 'branding' => ['admin_ids' => [901]],
        ]);

        // The sub-bot takes money on ITS OWN gateway; the parent's pass-on is not the reseller's choice.
        $this->assertSame(0, RailSurcharge::on($child->fresh(), 'gateway', 100000));

        RailSurcharge::set($child, 'gateway', RailSurcharge::PERCENT, 1);
        $this->assertSame(1000, RailSurcharge::on($child->fresh(), 'gateway', 100000));
        $this->assertSame(5000, RailSurcharge::on($parent->fresh(), 'gateway', 100000));
    }

    // ── The settings screen ─────────────────────────────────────────────

    private function admin(Tenant $tenant, string $data): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => 900, 'type' => 'private']],
        ]]);
    }

    private function adminSays(Tenant $tenant, string $text): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => 2, 'date' => time(), 'text' => $text,
            'chat' => ['id' => 900, 'type' => 'private'], 'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    public function test_the_admin_picks_a_mode_then_types_the_percent_and_other_shops_are_untouched(): void
    {
        [$tenant] = $this->shop();
        [$other] = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);

        $this->assertStringContainsString('rsur:gateway', $this->admin($tenant, 'admin:railsurcharge'));
        $this->admin($tenant->fresh(), 'rsurmode:gateway:percent');
        $this->assertStringContainsString('❌', $this->adminSays($tenant->fresh(), '۱۵۰'));
        $this->adminSays($tenant->fresh(), '۵');

        $this->assertSame(['mode' => 'percent', 'value' => 5.0], RailSurcharge::for($tenant->fresh(), 'gateway'));
        $this->assertSame('off', RailSurcharge::for($other->fresh(), 'gateway')['mode']);

        $this->admin($tenant->fresh(), 'rsurmode:gateway:off');
        $this->assertSame('off', RailSurcharge::for($tenant->fresh(), 'gateway')['mode']);
    }

    public function test_cancelling_the_percent_prompt_leaves_the_rail_as_it_was_never_green_at_zero(): void
    {
        [$tenant] = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);

        // Off → pick «درصد ثابت» → ❌ لغو: still off, and the list says so.
        $this->admin($tenant->fresh(), 'rsurmode:gateway:percent');
        $this->assertSame('off', RailSurcharge::for($tenant->fresh(), 'gateway')['mode'], 'nothing is switched on before the number');
        $this->admin($tenant->fresh(), 'cancel');
        $this->assertSame(['mode' => 'off', 'value' => 0.0], RailSurcharge::for($tenant->fresh(), 'gateway'));
        $this->assertStringContainsString('🔴 '.Payment::railLabel('gateway', 'gateway'), $this->admin($tenant->fresh(), 'admin:railsurcharge'));
        $this->assertArrayNotHasKey('rsur_wizard', BotUser::where('telegram_id', 900)->first()->meta ?? []);

        // A running «۵٪» → «✏️ تغییر درصد» → ❌ لغو: the 5% keeps running.
        RailSurcharge::set($tenant->fresh(), 'gateway', RailSurcharge::PERCENT, 5);
        $this->admin($tenant->fresh(), 'rsurval:gateway');
        $this->admin($tenant->fresh(), 'cancel');
        $this->assertSame(['mode' => 'percent', 'value' => 5.0], RailSurcharge::for($tenant->fresh(), 'gateway'));

        // …and a typed 0 is refused rather than saved as «on at ۰٪».
        $this->admin($tenant->fresh(), 'rsurval:gateway');
        $this->assertStringContainsString('❌', $this->adminSays($tenant->fresh(), '۰'));
        $this->assertSame('percent', RailSurcharge::for($tenant->fresh(), 'gateway')['mode']);
        $this->assertSame(5.0, RailSurcharge::for($tenant->fresh(), 'gateway')['value']);
        $this->adminSays($tenant->fresh(), '۱٫۵');
        $this->assertSame(['mode' => 'percent', 'value' => 1.5], RailSurcharge::for($tenant->fresh(), 'gateway'));
    }

    public function test_parse_percent_reads_persian_decimals_and_refuses_the_rest(): void
    {
        $this->assertSame(1.5, RailSurcharge::parsePercent('۱٫۵'));
        $this->assertSame(2.0, RailSurcharge::parsePercent('2'));
        $this->assertNull(RailSurcharge::parsePercent('-1'));
        $this->assertNull(RailSurcharge::parsePercent('abc'));
    }
}

/** shetabit's payment manager, as much of it as the gateway rail touches (see GatewayRailFlowTest). */
final class SurchargeFakeGateway
{
    public ?int $amount = null;

    public ?RedirectionForm $payWith = null;

    public mixed $verifyWith = null;

    public function via($driver): static
    {
        return $this;
    }

    public function config($key, $value = null): static
    {
        return $this;
    }

    public function callbackUrl($url = null): static
    {
        return $this;
    }

    public function amount($amount): static
    {
        $this->amount = (int) $amount;

        return $this;
    }

    public function transactionId($id): static
    {
        return $this;
    }

    public function purchase(?Invoice $invoice = null, $finalizeCallback = null): static
    {
        if ($invoice) {
            $this->amount = (int) $invoice->getAmount();
        }
        if ($finalizeCallback) {
            $finalizeCallback($this, 'A-1');
        }

        return $this;
    }

    public function pay($initializeCallback = null): ?RedirectionForm
    {
        return $this->payWith;
    }

    public function verify($finalizeCallback = null): Receipt
    {
        return $this->verifyWith;
    }
}
