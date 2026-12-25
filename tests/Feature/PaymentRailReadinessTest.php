<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\BankCards;
use App\Support\CustomGateways;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\SetupChecklist;
use App\Support\Stars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Is this rail actually able to take money?» — the question Support\PaymentRails answers.
 *
 * It had no test of its own, which is odd for a class whose whole reason to exist is that the same
 * rule was written twice and the two copies disagreed. Three screens act on its answers: the ⚠️ on
 * «💳 پرداخت‌ها», the setup checklist's «this shop cannot be paid at all», and — through
 * PaymentKeyboard, which keeps its own copy for the point of sale — whether the button is drawn.
 *
 * The consequences run in both directions and neither is visible from the code:
 *
 *  • Too strict, and a working shop is marked broken. The seller is sent to fix a setting that was
 *    never wrong, and learns to ignore the mark — which costs them the one time it is right.
 *  • Too lax, and a rail switched on with no credentials is drawn green. The seller finds out from
 *    a customer who could not pay.
 *
 * So the truth table is pinned here rail by rail, and the two copies of the rule are asserted to
 * agree with each other.
 */
class PaymentRailReadinessTest extends TestCase
{
    use RefreshDatabase;

    /** Every rail that has a credential to get wrong — the wallet and reseller credit have none. */
    private const CREDENTIALED = ['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'stars'];

    // ── on AND configured ───────────────────────────────────────────────

    public function test_a_rail_is_live_only_when_it_is_both_switched_on_and_configured(): void
    {
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $tenant = $this->shop(['nowpay' => ['api_key' => 'k']]);

        $this->assertTrue(PaymentRails::configured($tenant, 'nowpay'));
        $this->assertTrue(PaymentRails::live($tenant, 'nowpay'));

        $tenant->update(['switches' => ['payment_nowpay' => false]]);

        $this->assertTrue(PaymentRails::configured($tenant->fresh(), 'nowpay'), 'the key is still there');
        $this->assertFalse(PaymentRails::live($tenant->fresh(), 'nowpay'));
    }

    /** A rail the seller deliberately switched off is not a warning — it is a decision. */
    public function test_a_rail_that_is_switched_off_is_never_in_the_warning_list(): void
    {
        $tenant = $this->shop([], ['payment_nowpay' => false]);

        $this->assertNotContains('nowpay', PaymentRails::onButUnconfigured($tenant));
    }

    /** Every credentialed rail, switched on with nothing behind it, has to be caught. */
    public function test_every_rail_with_a_credential_is_swept_for_the_warning(): void
    {
        $tenant = $this->shop();
        $broken = PaymentRails::onButUnconfigured($tenant);

        foreach (self::CREDENTIALED as $rail) {
            $this->assertContains($rail, $broken, "[{$rail}] is switched on with no credential and must carry a ⚠️");
        }
    }

    /**
     * The drift guard that matters: PaymentKeyboard keeps its OWN copy of this rule for the point of
     * sale, so the settings screen and the buy screen can come to disagree about whether a shop is
     * ready. Whichever way they disagree is a bug — a ⚠️ on a rail that sells, or a green light on
     * one that cannot.
     *
     * @param  array<string,mixed>  $config
     */
    #[DataProvider('railConfigurations')]
    public function test_the_settings_screen_and_the_point_of_sale_agree_about_every_rail(string $rail, array $config): void
    {
        $tenant = $this->shop($config);
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());

        $this->assertSame(
            PaymentKeyboard::railReady($tenant, $rail),
            PaymentRails::configured($tenant, $rail),
            "[{$rail}] is judged differently by the payments screen and the buy screen",
        );
    }

    /** @return iterable<string, array{string, array<string,mixed>}> */
    public static function railConfigurations(): iterable
    {
        yield 'gateway: nothing' => ['gateway', []];
        yield 'gateway: merchant id' => ['gateway', ['gateway' => ['merchant_id' => 'm-1']]];
        yield 'gateway: the legacy zarinpal key' => ['gateway', ['gateway' => ['zarinpal_merchant_id' => 'm-old']]];
        yield 'gateway: blank merchant id' => ['gateway', ['gateway' => ['merchant_id' => '  ']]];
        yield 'crypto: nothing' => ['crypto', []];
        yield 'crypto: merchant only' => ['crypto', ['crypto' => ['cryptomus_merchant_id' => 'm']]];
        yield 'crypto: key only' => ['crypto', ['crypto' => ['cryptomus_api_key' => 'k']]];
        yield 'crypto: both' => ['crypto', ['crypto' => ['cryptomus_merchant_id' => 'm', 'cryptomus_api_key' => 'k']]];
        yield 'nowpay: nothing' => ['nowpay', []];
        yield 'nowpay: key' => ['nowpay', ['nowpay' => ['api_key' => 'k']]];
        yield 'plisio: nothing' => ['plisio', []];
        yield 'plisio: key' => ['plisio', ['plisio' => ['api_key' => 'k']]];
    }

    // ── rail by rail ────────────────────────────────────────────────────

    public function test_the_card_rail_counts_a_list_and_the_legacy_single_card(): void
    {
        $this->assertFalse(PaymentRails::configured($this->shop(), 'card'));

        $legacy = $this->shop(['card' => ['number' => '6037-9911-1111-1111', 'holder' => 'A']]);
        $this->assertTrue(PaymentRails::configured($legacy, 'card'), 'a shop never migrated off the single card still sells');

        $listed = $this->shop();
        BankCards::save($listed, [['number' => '6037991111111111', 'holder' => 'A']]);
        $this->assertTrue(PaymentRails::configured($listed->fresh(), 'card'));
    }

    /**
     * A shop that set its merchant id before the driver picker existed has it under the old key, and
     * GatewayScreen only clears that key when the admin saves a new one — so «never touched it
     * since» is the normal state, not an edge case. Every other reader of this setting knows about
     * the legacy key; this one has to as well, or a shop selling perfectly well is marked broken.
     */
    public function test_a_gateway_on_the_legacy_zarinpal_key_is_configured(): void
    {
        $tenant = $this->shop(['gateway' => ['zarinpal_merchant_id' => 'old-merchant-id']]);

        $this->assertTrue(PaymentRails::configured($tenant, 'gateway'));
        $this->assertNotContains('gateway', PaymentRails::onButUnconfigured($tenant));
        $this->assertTrue(PaymentRails::anyLive($tenant), 'a gateway-only shop on the old key can still be paid');
    }

    /** Whitespace is not a merchant code, whichever key it is under. */
    public function test_a_blank_merchant_id_is_not_a_configured_gateway(): void
    {
        $this->assertFalse(PaymentRails::configured($this->shop(['gateway' => ['merchant_id' => '   ']]), 'gateway'));
        $this->assertFalse(PaymentRails::configured($this->shop(['gateway' => ['zarinpal_merchant_id' => ' ']]), 'gateway'));
    }

    /**
     * Cryptomus needs BOTH halves. A shop with only one of them has a checkout that raises, which is
     * the state the provider refuses outright rather than falling back to the server operator's account.
     */
    public function test_cryptomus_needs_both_halves_of_its_credential(): void
    {
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $this->assertFalse(PaymentRails::configured($this->shop(['crypto' => ['cryptomus_merchant_id' => 'm']]), 'crypto'));
        $this->assertFalse(PaymentRails::configured($this->shop(['crypto' => ['cryptomus_api_key' => 'k']]), 'crypto'));
        $this->assertTrue(PaymentRails::configured(
            $this->shop(['crypto' => ['cryptomus_merchant_id' => 'm', 'cryptomus_api_key' => 'k']]),
            'crypto',
        ));
    }

    /** A rate set on a rail nobody can pay into is not configuration. */
    public function test_a_tether_rate_alone_does_not_make_the_crypto_rail_ready(): void
    {
        $this->assertFalse(PaymentRails::configured($this->shop(['crypto' => ['usdt_irt_rate' => '60000']]), 'crypto'));
    }

    public function test_the_custom_gateway_rail_counts_only_while_one_is_enabled(): void
    {
        $tenant = $this->shop();
        $this->assertFalse(PaymentRails::configured($tenant, 'customgw'));

        $id = CustomGateways::add($tenant, ['name' => 'GW', 'pay_url' => 'https://pay.test/go']);
        $this->assertTrue(PaymentRails::configured($tenant->fresh(), 'customgw'));

        CustomGateways::forget($tenant->fresh(), $id);
        $this->assertFalse(PaymentRails::configured($tenant->fresh(), 'customgw'));
    }

    public function test_stars_are_configured_once_the_seller_prices_them(): void
    {
        $tenant = $this->shop();
        $this->assertFalse(PaymentRails::configured($tenant, 'stars'));

        Stars::setRate($tenant, 15000);
        $this->assertTrue(PaymentRails::configured($tenant->fresh(), 'stars'));
    }

    /** Two rails have no credential at all: what they need is a balance, not a setting. */
    public function test_the_wallet_and_reseller_credit_need_no_configuration(): void
    {
        $tenant = $this->shop();

        $this->assertTrue(PaymentRails::configured($tenant, 'wallet'));
        $this->assertTrue(PaymentRails::configured($tenant, 'rcredit'));
        $this->assertNotContains('wallet', PaymentRails::onButUnconfigured($tenant));
        $this->assertNotContains('rcredit', PaymentRails::onButUnconfigured($tenant));
    }

    /** A rail this class has never heard of is not something to put a warning on. */
    public function test_an_unknown_rail_is_reported_as_configured_rather_than_broken(): void
    {
        $this->assertTrue(PaymentRails::configured($this->shop(), 'someday-pay'));
    }

    // ── can this shop be paid at all ────────────────────────────────────

    /**
     * The wallet is deliberately excluded: a customer can only spend it once they have topped it up,
     * and topping up needs one of the others.
     */
    public function test_a_shop_whose_only_rail_is_the_wallet_cannot_be_paid(): void
    {
        $tenant = $this->shop();

        $this->assertFalse(PaymentRails::anyLive($tenant));
        $this->assertTrue(PaymentRails::live($tenant, 'wallet'), 'the wallet itself is live — it is just not a way in');
    }

    public function test_one_working_rail_is_enough_to_take_an_order(): void
    {
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $this->assertTrue(PaymentRails::anyLive($this->shop(['plisio' => ['api_key' => 'k']])));
    }

    /** Configured but switched off is still a shop that cannot be paid. */
    public function test_a_rail_that_is_configured_and_switched_off_does_not_open_the_shop(): void
    {
        $tenant = $this->shop(['plisio' => ['api_key' => 'k']], ['payment_plisio' => false]);

        $this->assertFalse(PaymentRails::anyLive($tenant));
    }

    /** The setup checklist asks this class rather than keeping a second copy of the rule. */
    public function test_the_setup_checklist_reads_the_same_answer(): void
    {
        $tenant = $this->shop();
        $this->assertFalse($this->checklistSaysPayable($tenant));

        $paid = $this->shop(['gateway' => ['merchant_id' => 'm-1']]);
        $this->assertTrue($this->checklistSaysPayable($paid));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function checklistSaysPayable(Tenant $tenant): bool
    {
        return (bool) $this->onScreenRaw(SetupChecklist::class, 'hasAnyPaymentRail', $tenant);
    }

    /**
     * @param  array<string,mixed>  $paymentConfig
     * @param  array<string,bool>  $switches  every payment switch ships ON, so only overrides go here
     */
    /** Keys alone cannot price a dollar invoice: with no fresh market rate and none typed, both screens say so. */
    public function test_a_dollar_rail_with_no_rate_is_ready_on_neither_screen(): void
    {
        foreach (['nowpay' => ['api_key' => 'k'], 'plisio' => ['api_key' => 'k'], 'crypto' => ['cryptomus_merchant_id' => 'm', 'cryptomus_api_key' => 'k']] as $rail => $keys) {
            $tenant = $this->shop([$rail => $keys]);
            $this->assertFalse(PaymentRails::configured($tenant, $rail), $rail);
            $this->assertFalse(PaymentKeyboard::railReady($tenant, $rail), $rail);
        }
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->subHours(7)->toIso8601String());
        $this->assertFalse(PaymentKeyboard::railReady($this->shop(['plisio' => ['api_key' => 'k']]), 'plisio'), 'a rate from seven hours ago is not a price');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $this->assertTrue(PaymentKeyboard::railReady($this->shop(['plisio' => ['api_key' => 'k']]), 'plisio'));
    }

    /** Play money must not buy a customer a real service. */
    public function test_a_sandbox_rail_is_offered_to_admins_only(): void
    {
        $tenant = $this->shop(['nowpay' => ['api_key' => 'k', 'usd_irt_rate' => '60000', 'sandbox' => true]]);
        $tenant->update(['branding' => ['admin_ids' => [900]]]);
        $buyer = fn (int $id) => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id]);

        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'nowpay', buyer: $buyer(5)));
        $this->assertTrue(PaymentKeyboard::railReady($tenant, 'nowpay', buyer: $buyer(900)));
    }

    private function shop(array $paymentConfig = [], array $switches = []): Tenant
    {
        return Tenant::create([
            'slug' => 'acme'.bin2hex(random_bytes(4)), 'name' => 'Acme', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'bot_token' => 'tok'.bin2hex(random_bytes(4)),
            'bot_username' => 'acmebot', 'payment_config' => $paymentConfig, 'switches' => $switches,
        ]);
    }
}
