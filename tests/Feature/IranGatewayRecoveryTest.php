<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * `bot:recover-orders` on the two Iranian card gateways, plus the keyboard's switch default.
 *
 * Pins the sweep's rail list (drop 'hooshpay' or 'tonpays' from it and the matching test goes red), its
 * age window, and the «dead» stamp that stops a row from being asked about for five days.
 */
class IranGatewayRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    /** @var list<string> every outbound gateway URL, in order */
    private array $asked = [];

    /** What HooshPay's GET /invoices/{uid} answers about each uid. @var array<string,array<string,mixed>> */
    private array $hooshpayStatus = [];

    /** What TonPays' check answers about each invoice id. @var array<string,array<string,mixed>> */
    private array $tonpaysCheck = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        $this->asked = [];
        $this->hooshpayStatus = [];
        $this->tonpaysCheck = [];

        Http::fake(function ($request) {
            $url = $request->url();
            $this->asked[] = $request->method().' '.$url;

            if (str_contains($url, 'hooshpay.xyz')) {
                $uid = rawurldecode(preg_replace('#/verify$#', '', basename($url)) ?? '');
                if (str_ends_with($url, '/verify')) {
                    $uid = rawurldecode(basename(dirname($url)));
                }
                $d = $this->hooshpayStatus[$uid] ?? null;

                return $d === null ? Http::response('', 404) : Http::response(['success' => true, 'data' => $d]);
            }

            if (str_contains($url, '/invoices/check/')) {
                $d = $this->tonpaysCheck[rawurldecode(basename($url))] ?? null;

                return $d === null ? Http::response('', 404) : Http::response($d);
            }

            return Http::response('', 404);
        });
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'ig'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => 'tok'.random_int(1, 999999), 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [900]],
            'payment_config' => [
                'hooshpay' => ['api_key' => 'hp_live_testkey1234567890', 'api_secret' => 's', 'fee_mode' => 'seller'],
                'tonpays' => ['api_key' => 'tp_standard_key_1234567890'],
            ],
        ]);
    }

    private function pendingPayment(Tenant $tenant, string $rail, string $ref, int $minutesOld, array $payload = []): Payment
    {
        $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 555], ['wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => $rail, 'amount' => 50000, 'currency' => 'IRT',
            'status' => 'pending', 'external_ref' => $ref, 'payload' => $payload ?: null,
        ]);
        Payment::whereKey($payment->id)->update(['created_at' => now()->subMinutes($minutesOld)]);

        return $payment->fresh();
    }

    /** @return array<string,mixed> */
    private function hpAnswer(Payment $p, string $status, bool $paid): array
    {
        return ['uid' => $p->external_ref, 'order_id' => (string) $p->id, 'amount' => 50000, 'status' => $status, 'paid' => $paid];
    }

    /** @return array<string,mixed> */
    private function tpAnswer(Payment $p, string $status, bool $paid): array
    {
        return ['invoice_id' => $p->external_ref, 'order_id' => (string) $p->id, 'request_amount' => 50000, 'status' => $status, 'paid' => $paid];
    }

    public function test_the_sweep_confirms_old_pending_payments_on_both_rails_and_leaves_the_young_and_the_dead(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $hpOld = $this->pendingPayment($tenant, 'hooshpay', 'inv_HP_OLD', 15);
        $tpOld = $this->pendingPayment($tenant, 'tonpays', 'TP-OLD', 15);
        $hpYoung = $this->pendingPayment($tenant, 'hooshpay', 'inv_HP_YOUNG', 5);
        $hpDead = $this->pendingPayment($tenant, 'hooshpay', 'inv_HP_DEAD', 15, ['dead_status' => 'expired']);
        foreach ([$hpOld, $hpYoung, $hpDead] as $p) {
            $this->hooshpayStatus[$p->external_ref] = $this->hpAnswer($p, 'paid', true);
        }
        $this->tonpaysCheck['TP-OLD'] = $this->tpAnswer($tpOld, 'completed', true);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('confirmed', $hpOld->fresh()->status, 'a 15-minute-old HooshPay payment is confirmed from a paid answer');
        $this->assertSame('confirmed', $tpOld->fresh()->status, 'a 15-minute-old TonPays payment is confirmed from a paid answer');
        $this->assertSame('pending', $hpYoung->fresh()->status, 'under ten minutes is not swept');
        $this->assertSame('pending', $hpDead->fresh()->status, 'a row stamped dead is not asked again');
        $this->assertEmpty(array_filter($this->asked, fn ($u) => str_contains($u, 'inv_HP_YOUNG') || str_contains($u, 'inv_HP_DEAD')));
        Queue::assertPushed(ProvisionAccountJob::class, 2);
    }

    public function test_a_dead_answer_stamps_the_row_so_the_next_sweep_does_not_ask_again(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $hp = $this->pendingPayment($tenant, 'hooshpay', 'inv_HP_X', 20);
        $tp = $this->pendingPayment($tenant, 'tonpays', 'TP-X', 20);
        $this->hooshpayStatus['inv_HP_X'] = $this->hpAnswer($hp, 'expired', false);
        $this->tonpaysCheck['TP-X'] = $this->tpAnswer($tp, 'expired', false);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertSame('pending', $hp->fresh()->status, 'never closed: a late payment must still be able to land');
        $this->assertSame('expired', $hp->fresh()->payload['dead_status']);
        $this->assertSame('expired', $tp->fresh()->payload['dead_status']);
        // HooshPay: the cheap GET only — no POST /verify was spent on a dead invoice.
        $this->assertEmpty(array_filter($this->asked, fn ($u) => str_starts_with($u, 'POST ')));
        $first = count($this->asked);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $this->assertCount($first, $this->asked, 'the second sweep asks nobody');
    }

    public function test_a_paid_hooshpay_row_is_read_with_get_before_any_post(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $hp = $this->pendingPayment($tenant, 'hooshpay', 'inv_HP_PAID', 20);
        $this->hooshpayStatus['inv_HP_PAID'] = $this->hpAnswer($hp, 'paid', true);

        $this->artisan('bot:recover-orders')->assertSuccessful();

        $methods = array_map(fn ($u) => strtok($u, ' '), $this->asked);
        $this->assertSame(['GET', 'POST'], $methods);
    }

    // ── PaymentKeyboard: the switch default ─────────────────────────────

    public function test_a_shop_with_no_switches_saved_still_offers_card_and_gateway(): void
    {
        $tenant = Tenant::create([
            'slug' => 'sw'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => 'tok'.random_int(1, 999999), 'switches' => [],
            'branding' => ['admin_ids' => [900]],
            'payment_config' => ['card' => ['number' => '6037000000000000'], 'gateway' => ['merchant_id' => 'abc-123']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 556, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $this->assertTrue(PaymentKeyboard::anyRailAvailable($tenant, $user));
        $json = json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:main'));
        $this->assertStringContainsString("pay:{$order->id}:card", $json);
        $this->assertStringContainsString("pay:{$order->id}:gateway", $json);
        // …while the two OFF-by-default Iranian rails stay off for a shop that never turned them on.
        $this->assertStringNotContainsString(':hooshpay', $json);
        $this->assertStringNotContainsString(':tonpays', $json);
    }
}
