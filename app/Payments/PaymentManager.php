<?php

namespace App\Payments;

use App\Models\Payment;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\PaymentResult;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CardToCardProvider;
use App\Payments\Providers\CryptomusProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\CustomGatewayProvider;
use App\Payments\Providers\GatewayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\NowPaymentsProvider;
use App\Payments\Providers\OfflineCryptoProvider;
use App\Payments\Providers\PlisioProvider;
use App\Payments\Providers\ResellerCreditProvider;
use App\Payments\Providers\TelegramStarsProvider;
use App\Payments\Providers\TonPaysProvider;
use App\Payments\Providers\VarizaProvider;
use App\Payments\Providers\WalletProvider;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Resolves a payment provider by rail. */
class PaymentManager
{
    public function __construct(
        private readonly CardToCardProvider $card,
        private readonly WalletProvider $wallet,
        private readonly GatewayProvider $gateway,
        private readonly CryptomusProvider $crypto,
        private readonly ResellerCreditProvider $rcredit,
        private readonly CustomGatewayProvider $customgw,
        private readonly NowPaymentsProvider $nowpay,
        private readonly PlisioProvider $plisio,
        private readonly TelegramStarsProvider $stars,
        private readonly HooshPayProvider $hooshpay,
        private readonly TonPaysProvider $tonpays,
        // Variza / CubePay — documented public APIs only (see each provider's docblock).
        private readonly VarizaProvider $variza,
        private readonly CubePayProvider $cubepay,
        // IranPay (Tetra98), AbanGateway and CubePay's crypto side — official docs; the manual crypto rail has no provider API at all.
        private readonly IranPayProvider $iranpay,
        private readonly AbanGatewayProvider $abangateway,
        private readonly CubeCryptoProvider $cubecrypto,
        private readonly OfflineCryptoProvider $offlinecrypto,
    ) {}

    /**
     * Ask the payment's own gateway about it, outside any callback.
     *
     * The providers read a webhook's body from `request()`. A customer's tap in the bot arrives in an HTTP request as
     * well, whose body is Telegram's update: half of them took it for an unsigned or foreign callback, answered
     * «pending» without asking anybody, and Variza told finance its key was wrong. So they are asked with an empty
     * request, the way the recovery sweep asks.
     */
    public function ask(Payment $payment): PaymentResult
    {
        $app = app();
        $live = $app->bound('request') ? $app->make('request') : null;
        $app->instance('request', Request::create((string) config('app.url') ?: 'http://localhost'));
        try {
            return $this->forRail((string) $payment->rail)->verify($payment);
        } finally {
            if ($live !== null) {
                $app->instance('request', $live);
            }
        }
    }

    public function forRail(string $rail): PaymentProvider
    {
        return match ($rail) {
            'card' => $this->card,
            'wallet' => $this->wallet,
            'gateway' => $this->gateway,   // shetabit/multipay: zarinpal/zibal/nextpay/idpay/…
            'crypto' => $this->crypto,    // Cryptomus
            'nowpay' => $this->nowpay,    // NowPayments (crypto; IPN-signature verified)
            'plisio' => $this->plisio,    // Plisio (crypto; one secret key signs the API AND the callback)
            'rcredit' => $this->rcredit,   // reseller pays from prepaid credit (may go negative to ceiling)
            'customgw' => $this->customgw,  // owner-defined gateway (درگاه سفارشی)
            'stars' => $this->stars,     // Telegram Stars (XTR) — Telegram is the checkout, see the provider
            'hooshpay' => $this->hooshpay, // HooshPay (Iranian card gateway; HMAC webhook + server-side verify)
            'tonpays' => $this->tonpays,   // TonPays (Iranian card gateway; unsigned callback = trigger, check endpoint decides)
            'variza' => $this->variza,     // Variza (Iranian card gateway; signed webhook is the only proof, mismatches held for support)
            'cubepay' => $this->cubepay,   // CubePay (Iranian card gateway; unsigned callback = trigger, verify-payment decides)
            'iranpay' => $this->iranpay,   // IranPay / Tetra98 (payment link; verify call decides, signed webhook is a checked trigger)
            'abangateway' => $this->abangateway, // AbanGateway (automated card-to-card; GET+verify decide, signed webhook is a checked trigger)
            'cubecrypto' => $this->cubecrypto, // CubePay crypto (status read decides, HMAC-signed callback is a checked trigger)
            'offlinecrypto' => $this->offlinecrypto, // the customer pays the shop's own wallet by hand; an admin approves the proof
            default => throw new InvalidArgumentException("No payment provider for rail [{$rail}]"),
        };
    }
}
