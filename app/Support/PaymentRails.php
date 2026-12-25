<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\AbanGatewayProvider;
use App\Services\ExchangeRate;

/**
 * Whether a payment rail has everything it needs to actually take money.
 *
 * «💳 پرداخت‌ها» has always said the rule out loud — «یک روش وقتی کار می‌کند که هم روشن باشد و هم
 * تنظیم شده» — and then shown a row that could not tell the seller which half was missing. A rail
 * switched on with no merchant code is drawn exactly like a rail that works: green, ready, selling
 * nothing. The seller finds out from a customer who could not pay.
 *
 * So the check that decides it lives here, once, instead of being spelled out wherever somebody needs
 * it. SetupChecklist had its own copy — the one that asks whether the shop can take an order at all —
 * and a copy is how the two come to disagree about, say, whether a gateway merchant id counts.
 *
 * ── What «configured» means, rail by rail ───────────────────────────────────────────────────
 *
 * Only the fields WITHOUT which a payment cannot be created. A NowPayments IPN secret is optional
 * (the bot re-asks the provider instead), and an unset conversion rate falls back to the market rate
 * bot:fetch-rate keeps current — neither stops an invoice, so neither is required here. Demanding
 * them would put a ⚠️ on a rail that works, which teaches a seller to ignore the mark.
 *
 * The two rails with no credential of their own — the wallet, and a reseller's credit line — are
 * always configured: what they need is a balance, not a setting.
 */
final class PaymentRails
{
    /**
     * Is this rail set up enough to charge somebody?
     *
     * An unknown rail is reported as configured rather than as broken: this is drawn beside a switch,
     * and marking something the class simply does not know about is a warning nobody can act on.
     */
    public static function configured(Tenant $tenant, string $rail): bool
    {
        $config = $tenant->payment_config ?? [];
        // A dollar invoice with no trustworthy rate behind it cannot be drawn, whatever keys are saved.
        if (! app(ExchangeRate::class)->sells($tenant, $rail)) {
            return false;
        }

        return match ($rail) {
            // At least one card a customer may be shown. A shop whose every card is paused («⏸») has
            // card-to-card switched on and nothing to pay into — exactly the state «روشن ولی تنظیم
            // نشده» exists to flag.
            'card' => BankCards::active($tenant) !== [],
            // BOTH keys, because the shop's merchant id may still be under the one that predates the
            // driver picker — GatewayScreen only clears `zarinpal_merchant_id` when the admin saves a
            // new credential, so «set it once, years ago, never touched it since» is the ordinary
            // state of a working shop and not an edge case. Every other reader of this setting
            // (GatewayProvider, PaymentKeyboard, MiniAppController, GatewayScreen) already reads the
            // pair; this one did not, so a shop selling perfectly well through zarinpal was marked
            // ⚠️ on «💳 پرداخت‌ها» — and, if the gateway was its only rail, told by the setup
            // checklist that it could not take an order at all.
            'gateway' => self::filled($config['gateway']['merchant_id'] ?? null)
                || self::filled($config['gateway']['zarinpal_merchant_id'] ?? null),
            'customgw' => CustomGateways::enabled($tenant) !== [],
            'crypto' => self::filled($config['crypto']['cryptomus_merchant_id'] ?? null)
                && self::filled($config['crypto']['cryptomus_api_key'] ?? null),
            'nowpay' => self::filled($config['nowpay']['api_key'] ?? null),
            'plisio' => self::filled($config['plisio']['api_key'] ?? null),
            // The secret too: without it the webhook cannot be authenticated, and HooshPay is
            // configured with the pair or not at all.
            'hooshpay' => self::filled($config['hooshpay']['api_key'] ?? null) && self::filled($config['hooshpay']['api_secret'] ?? null),
            'tonpays' => self::filled($config['tonpays']['api_key'] ?? null),
            // Variza needs the webhook secret too: its webhook is the only proof of payment.
            'variza' => self::filled($config['variza']['api_key'] ?? null) && self::filled($config['variza']['webhook_secret'] ?? null),
            'cubepay' => self::filled($config['cubepay']['api_token'] ?? null),
            'iranpay' => self::filled($config['iranpay']['api_key'] ?? null),
            // The signing key too: it is the only way a webhook is believed.
            'abangateway' => self::filled($config['abangateway']['api_token'] ?? null) && ! AbanGatewayProvider::isTestToken((string) $config['abangateway']['api_token']) && self::filled($config['abangateway']['webhook_secret'] ?? null),
            'cubecrypto' => self::filled($config['cubecrypto']['api_token'] ?? null),
            'offlinecrypto' => OfflineCrypto::readyWallets($tenant) !== [],
            'stars' => Stars::configured($tenant),
            default => true,
        };
    }

    /**
     * A credential that is actually there.
     *
     * Trimmed, because every provider trims before using it: a merchant id of three spaces satisfied
     * `! empty()` here and was refused at the checkout, which is the exact shape of failure this
     * class exists to stop — a rail drawn green that cannot take money.
     */
    private static function filled(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    /**
     * Is this rail switched on AND set up — i.e. can a customer actually pay with it right now?
     *
     * `payment_wallet` is the wallet's switch; every other rail's is `payment_{rail}`.
     */
    public static function live(Tenant $tenant, string $rail): bool
    {
        return Switches::enabled($tenant, 'payment_'.$rail) && self::configured($tenant, $rail);
    }

    /** A rail this shop has something to do with: customers can pay by it now, or have paid by it before. */
    public static function used(Tenant $tenant, string $rail): bool
    {
        return self::live($tenant, $rail)
            || Payment::where('tenant_id', $tenant->id)->where('rail', $rail)->where('status', 'confirmed')->exists();
    }

    /**
     * Rails that are switched ON but cannot take a payment — what «💳 پرداخت‌ها» marks with a ⚠️.
     *
     * The wallet is excluded on purpose: it has nothing to configure, and it cannot be topped up
     * without one of the others anyway, which is a different warning.
     *
     * @return list<string>
     */
    public static function onButUnconfigured(Tenant $tenant): array
    {
        $broken = [];

        foreach (['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'] as $rail) {
            if (Switches::enabled($tenant, 'payment_'.$rail) && ! self::configured($tenant, $rail)) {
                $broken[] = $rail;
            }
        }

        return $broken;
    }

    /**
     * Can the shop take an order at all?
     *
     * The wallet alone does not count: a customer can only pay from it once they have topped it up,
     * and topping up needs one of the others.
     */
    public static function anyLive(Tenant $tenant): bool
    {
        foreach (['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'] as $rail) {
            if (self::live($tenant, $rail)) {
                return true;
            }
        }

        return false;
    }
}
