<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\TonPaysProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** TonPays one-open-invoice-per-buyer: older invoices are cancelled, never lost if paid. */
class TonPaysSupersedeTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'tp_standard_key_1234567890';

    /** @var array<string,array{int,array}> cancel answers by invoice id */
    private array $cancel = [];

    /** @var array<string,array> check answers by invoice id */
    private array $check = [];

    /** @var list<array{int,array}> queued create answers */
    private array $createAnswers = [];

    /** @var list<string> */
    private array $cancelled = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($request) {
            $url = $request->url();
            if (preg_match('#/invoices/([^/]+)/cancel$#', $url, $m)) {
                $this->cancelled[] = $m[1];
                [$st, $body] = $this->cancel[$m[1]] ?? [200, ['invoice_id' => $m[1], 'status' => 'canceled', 'paid' => false]];

                return Http::response($body, $st);
            }
            if (preg_match('#/invoices/check/([^/]+)$#', $url, $m)) {
                return Http::response($this->check[$m[1]] ?? [], isset($this->check[$m[1]]) ? 200 : 404);
            }
            if (str_ends_with($url, '/invoices/create')) {
                if ($this->createAnswers) {
                    [$st, $body] = array_shift($this->createAnswers);

                    return Http::response($body, $st);
                }
                $id = 'TP-NEW'.(++$this->seq);

                return Http::response(['invoice_id' => $id, 'order_id' => (string) $request['order_id'], 'request_amount' => $request['amount'],
                    'final_amount' => $request['amount'], 'status' => 'pending', 'invoice_url' => 'https://t.me/TonPaysBot?start=x'], 201);
            }

            return Http::response('', 404);
        });
    }

    /** @return array{Tenant, BotUser} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme'.random_int(1, 99999), 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => 'tok'.random_int(1, 99999), 'bot_username' => 'acmebot', 'branding' => ['admin_ids' => [900]],
            'payment_config' => ['tonpays' => ['api_key' => self::KEY]],
        ]);

        return [$tenant, BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0])];
    }

    private function pay(Tenant $t, BotUser $u, ?string $ref = null, ?Order $order = null): Payment
    {
        $order ??= Order::create(['tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => []]);

        return $order->payments()->create(['tenant_id' => $t->id, 'rail' => 'tonpays', 'amount' => 50000, 'currency' => 'IRT', 'status' => 'pending', 'external_ref' => $ref]);
    }

    public function test_a_new_invoice_cancels_the_buyers_earlier_open_one(): void
    {
        [$t, $u] = $this->shop();
        $old = $this->pay($t, $u, 'TP-OLD1');
        $other = $this->pay($t, BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 777, 'wallet_balance' => 0]), 'TP-OTHERBUYER');
        $new = $this->pay($t, $u);

        app(TonPaysProvider::class)->createInvoice($new->fresh());

        $this->assertSame(['TP-OLD1'], $this->cancelled);
        $old = $old->fresh();
        $this->assertSame('pending', $old->status, 'stays open so a late payment still lands');
        $this->assertSame($new->id, $old->payload['superseded_by']);
        $this->assertSame('canceled', $old->payload['dead_status']);
        $this->assertArrayNotHasKey('superseded_by', $other->fresh()->payload ?? []);
        $this->assertSame('TP-NEW1', $new->fresh()->external_ref);
    }

    public function test_a_non_cancelable_older_invoice_is_left_untouched(): void
    {
        [$t, $u] = $this->shop();
        $old = $this->pay($t, $u, 'TP-BUSY');
        $this->cancel['TP-BUSY'] = [409, ['error' => ['code' => 'INVOICE_NOT_CANCELABLE'], 'status' => 'processing']];

        app(TonPaysProvider::class)->createInvoice($this->pay($t, $u)->fresh());

        $this->assertArrayNotHasKey('superseded_by', $old->fresh()->payload ?? []);
    }

    public function test_a_create_409_for_a_cancelable_invoice_cancels_it_and_retries(): void
    {
        [$t, $u] = $this->shop();
        $this->createAnswers = [[409, ['error' => ['code' => 'BUYER_HAS_PENDING_INVOICE'], 'invoice_id' => 'TP-UNKNOWN', 'cancelable' => true]]];

        $inv = app(TonPaysProvider::class)->createInvoice($this->pay($t, $u)->fresh());

        $this->assertSame(['TP-UNKNOWN'], $this->cancelled);
        $this->assertSame('https://t.me/TonPaysBot?start=x', $inv->payUrl);
    }

    public function test_a_create_409_for_a_processing_invoice_is_refused_without_cancelling(): void
    {
        [$t, $u] = $this->shop();
        $this->createAnswers = [[409, ['error' => ['code' => 'BUYER_HAS_PROCESSING_INVOICE'], 'invoice_id' => 'TP-PROC', 'cancelable' => false]]];

        try {
            app(TonPaysProvider::class)->createInvoice($this->pay($t, $u)->fresh());
            $this->fail('should refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('BUYER_HAS_PROCESSING_INVOICE', $e->getMessage());
        }
        $this->assertSame([], $this->cancelled);
    }

    public function test_a_superseded_invoices_cancel_callback_is_not_a_failure(): void
    {
        [$t, $u] = $this->shop();
        $old = $this->pay($t, $u, 'TP-OLD1');
        $new = $this->pay($t, $u);
        app(TonPaysProvider::class)->createInvoice($new->fresh());
        $this->check['TP-OLD1'] = ['invoice_id' => 'TP-OLD1', 'order_id' => (string) $old->id, 'request_amount' => 50000, 'final_amount' => 50000, 'status' => 'canceled', 'paid' => false];

        $r = app(TonPaysProvider::class)->verify($old->fresh());

        $this->assertSame('pending', $r->status);
    }

    public function test_a_superseded_invoice_that_was_paid_still_credits_the_order(): void
    {
        Queue::fake();
        [$t, $u] = $this->shop();
        $old = $this->pay($t, $u, 'TP-OLD1');
        $order = $old->order;
        $new = $this->pay($t, $u, null, $order);
        app(TonPaysProvider::class)->createInvoice($new->fresh());
        $this->check['TP-OLD1'] = ['invoice_id' => 'TP-OLD1', 'order_id' => (string) $old->id, 'request_amount' => 50000, 'final_amount' => 50037, 'status' => 'completed', 'paid' => true];

        $this->call('POST', "/payments/callback/tonpays/{$old->id}")->assertOk();

        $this->assertSame('confirmed', $old->fresh()->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_a_superseded_invoice_paid_after_the_order_was_settled_goes_to_the_wallet_once(): void
    {
        Queue::fake();
        [$t, $u] = $this->shop();
        $old = $this->pay($t, $u, 'TP-OLD1');
        $order = $old->order;
        $new = $this->pay($t, $u, null, $order);
        app(TonPaysProvider::class)->createInvoice($new->fresh());
        $new->fresh()->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $order->update(['status' => 'paid']);
        $this->check['TP-OLD1'] = ['invoice_id' => 'TP-OLD1', 'order_id' => (string) $old->id, 'request_amount' => 50000, 'final_amount' => 50000, 'status' => 'completed', 'paid' => true];

        $this->call('POST', "/payments/callback/tonpays/{$old->id}")->assertOk();
        $this->call('POST', "/payments/callback/tonpays/{$old->id}")->assertOk();

        $this->assertSame(50000, (int) $u->fresh()->wallet_balance);
    }
}
