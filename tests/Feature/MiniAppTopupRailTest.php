<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Which rail the mini app's wallet top-up opens — and why it is not a fixed list.
 *
 * The webview can only open ONE pay URL, so something has to choose. It used to be a hardcoded
 * `match()` that always reached for the Iranian gateway first, which quietly overrode «ترتیب
 * روش‌های پرداخت» — a setting that exists precisely because the first rail on an invoice is a
 * commercial decision, not a layout detail. A shop that had deliberately put crypto at the top of
 * its invoice still handed every webview customer the bank.
 *
 * The gates around it were already written to keep this surface in step with the bot (both the
 * purchase-count and the membership-age one, plus the per-user hide list). The choice of rail is
 * part of being in step.
 */
class MiniAppTopupRailTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_TOKEN';

    private function shop(array $payment = [], array $branding = []): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => array_merge(['admin_ids' => [999]], $branding),
            'payment_config' => $payment,
        ]);
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);

        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function topup(Tenant $tenant, BotUser $user, int $amount = 500000)
    {
        return $this->postJson("/app/{$tenant->slug}/api/topup", [
            'initData' => $this->initData($user),
            'amount' => $amount,
        ]);
    }

    /** @return array{Tenant, BotUser} */
    private function world(array $payment, array $branding = []): array
    {
        $tenant = $this->shop($payment, $branding);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 777, 'first_name' => 'T']);

        return [$tenant, $user];
    }

    private function bothRailsConfigured(): array
    {
        return [
            'gateway' => ['merchant_id' => 'zarin-merchant-id'],
            'plisio' => ['api_key' => 'plisio-secret-key-1234567890'],
        ];
    }

    /**
     * The card sheet headlines what the BANK must receive. With «مبلغ دقیق» on, the invoice carries a
     * unique offset, and a sheet that said «250,000» sent the customer to pay the one figure nobody
     * could match — and in Toman, where the bank app asks for Rial.
     */
    public function test_the_card_sheet_carries_the_exact_payable_amount_in_toman_and_rial(): void
    {
        [$tenant, $user] = $this->world(['card' => ['number' => '6037991234567893', 'holder' => 'علی']]);
        $tenant->update(['switches' => ['card_exact_amount' => true]]);

        $json = $this->topup($tenant, $user, 250000)->assertOk()->json();

        $this->assertTrue($json['card']);
        $this->assertTrue($json['exact']);
        $this->assertNotSame(250000, $json['amount'], 'the unique payable figure, not the round one');
        $this->assertSame($json['amount'] * 10, $json['amountRial']);
        $this->assertStringContainsString(number_format($json['amountRial']).' ریال', $json['instructions']);

        // Without the switch the figure is the round one and nothing is called exact.
        $tenant->update(['switches' => []]);
        $plain = $this->topup($tenant, $user, 250000)->assertOk()->json();
        $this->assertSame([250000, false, 2500000], [$plain['amount'], $plain['exact'], $plain['amountRial']]);
    }

    public function test_the_default_order_still_leads_with_the_iranian_gateway(): void
    {
        // Nothing about the fix may change what a shop that never touched the setting gets.
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://plisio/pay']])]);
        [$tenant, $user] = $this->world($this->bothRailsConfigured());

        $this->topup($tenant, $user)->assertOk();

        $this->assertSame('gateway', Payment::where('tenant_id', $tenant->id)->latest('id')->first()?->rail);
    }

    public function test_a_shop_that_leads_with_crypto_gets_crypto_in_the_webview_too(): void
    {
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://plisio/pay']])]);
        [$tenant, $user] = $this->world(
            $this->bothRailsConfigured(),
            ['rail_order' => ['plisio', 'gateway']],
        );

        $response = $this->topup($tenant, $user);

        $response->assertOk();
        $this->assertSame('plisio', Payment::where('tenant_id', $tenant->id)->latest('id')->first()?->rail);
        $this->assertSame('https://plisio/pay', $response->json('payUrl'));
    }

    public function test_a_rail_the_shop_prefers_but_has_not_configured_is_skipped(): void
    {
        // The order is a preference, not an instruction to use something that cannot take money.
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://plisio/pay']])]);
        [$tenant, $user] = $this->world(
            ['gateway' => ['merchant_id' => 'zarin-merchant-id']],
            ['rail_order' => ['plisio', 'gateway']],
        );

        $this->topup($tenant, $user)->assertOk();

        $this->assertSame('gateway', Payment::where('tenant_id', $tenant->id)->latest('id')->first()?->rail);
    }

    public function test_a_rail_hidden_from_this_customer_is_skipped_even_at_the_top(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'x', 'invoice_url' => 'https://plisio/pay']])]);
        [$tenant, $user] = $this->world(
            $this->bothRailsConfigured(),
            ['rail_order' => ['plisio', 'gateway']],
        );
        $user->update(['meta' => ['hidden_rails' => ['plisio']]]);

        $this->topup($tenant, $user)->assertOk();

        $this->assertSame('gateway', Payment::where('tenant_id', $tenant->id)->latest('id')->first()?->rail);
    }

    public function test_a_shop_with_no_online_rail_falls_through_to_card_rather_than_inventing_one(): void
    {
        // The loop must not pick a rail out of railOrder() that this shop cannot take money on —
        // `usable` is the gate, and the order only decides between the ones that pass it.
        [$tenant, $user] = $this->world(['card' => ['cards' => [['number' => '5859471111222232', 'holder' => 'ف']]]]);

        $this->topup($tenant, $user)->assertOk();

        $this->assertSame('card', Payment::where('tenant_id', $tenant->id)->latest('id')->first()?->rail);
    }

    public function test_a_hooshpay_topup_returns_the_payable_amount_its_page_will_ask_for(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => [
            'uid' => 'inv_X1', 'amount' => 250000, 'fee_mode' => 'buyer', 'payable_amount' => 300017,
            'status' => 'pending', 'payment_url' => 'https://hooshpay.xyz/pay/inv_X1',
        ]], 201)]);
        [$tenant, $user] = $this->world(['hooshpay' => ['api_key' => 'hp_live_testkey1234567890', 'api_secret' => 's', 'fee_mode' => 'buyer']]);
        $tenant->update(['switches' => ['payment_hooshpay' => true]]);

        $json = $this->topup($tenant, $user, 250000)->assertOk()->json();

        $this->assertSame('https://hooshpay.xyz/pay/inv_X1', $json['payUrl']);
        $this->assertSame(300017, $json['payable'], 'the gateway page asks for more than the wallet credit when the buyer carries the fee');
        $this->assertSame(250000, $json['amount']);
    }
}
