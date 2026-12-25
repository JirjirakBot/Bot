<?php

namespace App\Payments\Providers;

use App\Accounting\RailSurcharge;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Services\ExchangeRate;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Crypto via Cryptomus (managed provider) — rail "crypto".
 * Per-tenant merchant/key from tenant.payment_config['crypto']; amount is converted
 * from Toman to USDT at the configured FX rate. A self-custody TRC20 watcher is the
 * alternative provider a seller can select.
 */
class CryptomusProvider implements PaymentProvider
{
    private const CREATE_URL = 'https://api.cryptomus.com/v1/payment';

    private const INFO_URL = 'https://api.cryptomus.com/v1/payment/info';

    public function rail(): string
    {
        return 'crypto';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$merchant, $apiKey] = $this->credentials($payment);

        // No credentials, no invoice — see credentials() for why this is a refusal and not a
        // fallback to the server's own merchant account.
        if ($merchant === '' || $apiKey === '') {
            throw new RuntimeException('Cryptomus is not configured for this shop.');
        }

        $body = [
            'amount' => $this->amountUsdt($payment),
            'currency' => 'USDT',
            'order_id' => (string) $payment->id,
            'url_callback' => PublicUrl::paymentCallback('crypto', $payment->id),
        ];

        $response = Http::withHeaders([
            'merchant' => $merchant,
            'sign' => $this->sign($body, $apiKey),
        ])->acceptJson()->post(self::CREATE_URL, $body);

        $url = $response->json('result.url');

        if (! $url) {
            // Cryptomus puts a refused field under `errors` (e.g. `amount`), its summary in `message`.
            $message = (string) ($response->json('message') ?? 'unknown error');
            $amountErrors = implode(' · ', array_map('strval', (array) ($response->json('errors.amount') ?? [])));
            if ($response->clientError() && InvoiceRefused::isBelowMinimum($amountErrors !== '' ? $amountErrors : $message)) {
                throw InvoiceRefused::belowMinimum('Cryptomus', $amountErrors !== '' ? $amountErrors : $message);
            }
            throw new RuntimeException('Cryptomus request failed: '.$message);
        }

        $payment->update(['external_ref' => $response->json('result.uuid'), 'payload' => $response->json()]);

        return new InvoiceData(
            amount: (int) $payment->amount,
            currency: 'USDT',
            payUrl: $url,
        );
    }

    /**
     * A pure query — persisting the confirmation belongs to PaymentReviewService::approve(), so an
     * online payment lands the same audit entry, the same buyer notification and the same
     * fulfilment an admin's manual approval does.
     */
    public function verify(Payment $payment): PaymentResult
    {
        // Cryptomus re-sends its webhook until it gets a 200, so replays are routine: answer from
        // our own record instead of paying for another round trip.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        [$merchant, $apiKey] = $this->credentials($payment);

        $body = ['uuid' => $payment->external_ref];

        // Guarded, because this is the ONE outbound call on the webhook path and it was the one
        // rail that did not guard it. PaymentCallbackController calls verify() OUTSIDE its
        // try/catch, so a ConnectionException here — Cryptomus briefly unreachable, DNS blinking,
        // an egress rule — came back to Cryptomus as a 500. Cryptomus retries until it gets a 2xx,
        // and every retry spends the payment's own rate-limit budget (20/min), so a short outage
        // ended with the genuine delivery being answered 429 and the sale sitting pending with
        // nobody aware. Every other rail already reports and answers «we do not know»; so does this.
        try {
            $response = Http::withHeaders([
                'merchant' => $merchant,
                'sign' => $this->sign($body, $apiKey),
            ])->acceptJson()->timeout(15)->post(self::INFO_URL, $body);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', $payment->external_ref);
        }

        return $this->resolveStatus($payment, (string) $response->json('result.payment_status'), $response->json() ?? []);
    }

    /**
     * «🩺 تست اتصال»: asks about an invoice that does not exist. A bad merchant id or key is refused before the question
     * is read; anything else means the pair was accepted.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        [$merchant, $apiKey] = $this->credentials(new Payment()->setRelation('tenant', $tenant));
        if ($merchant === '' || $apiKey === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'شناسهٔ مرچنت یا کلید API ثبت نشده است.'];
        }
        $body = ['order_id' => 'connection-test'];
        try {
            $response = Http::withHeaders(['merchant' => $merchant, 'sign' => $this->sign($body, $apiKey)])
                ->acceptJson()->timeout(10)->post(self::INFO_URL, $body);
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به Cryptomus وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        return match (true) {
            in_array($response->status(), [401, 403], true) => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'Cryptomus شناسهٔ مرچنت یا کلید را نپذیرفت. «Payment API key» را کپی کنید، نه کلید برداشت (Payout).'],
            $response->serverError() || $response->status() === 429 => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'Cryptomus الان جواب درستی نداد (کد '.$response->status().'). کمی بعد دوباره امتحان کنید.'],
            default => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'شناسهٔ مرچنت و کلید پذیرفته شد.'],
        };
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused on the live path, and the note that used to sit here was wrong: nothing verifies a
        // signature on a Cryptomus callback, in the controller or anywhere else. Cryptomus' body is
        // never trusted at all — PaymentCallbackController calls verify(), which asks Cryptomus about
        // the uuid WE stored, over our own authenticated request. Kept because the contract declares
        // it; reading it as «the body was checked» is how a caller would start trusting one.
        return new PaymentResult($this->mapStatus($payload['status'] ?? ''), $payload['uuid'] ?? null, raw: $payload);
    }

    private function resolveStatus(Payment $payment, string $status, array $raw): PaymentResult
    {
        $mapped = $this->mapStatus($status);
        // What the customer sent over what they were asked for, both in the coin they chose. Null when not told.
        $sent = (float) ($raw['result']['payment_amount'] ?? 0);
        $asked = (float) ($raw['result']['payer_amount'] ?? 0);
        $share = $sent > 0 && $asked > 0 ? $sent / $asked : null;

        // Paid short, and final: the coins are in the shop's Cryptomus balance. It was reported to the customer as «not
        // completed» and to nobody as money. Same rule as NowPayments — to the wallet, the order stays unpaid.
        if ($status === 'wrong_amount' && $share !== null && $share < 1) {
            return new PaymentResult('underpaid', $payment->external_ref, (int) floor(RailSurcharge::baseOf($payment) * $share), $raw);
        }

        if ($mapped === 'confirmed') {
            // Defence in depth: don't confirm on the status label alone. Compare to the USDT
            // figure stamped at invoice time — never re-price at today's FX, which is how a rate
            // move after createInvoice made a paid invoice look short (or an underpay look covered).
            //
            // `$received <= 0` used to fall through to confirmed: a `paid` status with missing
            // amount fields was treated as fully paid.
            //
            // The figure is the invoice's own `amount` in its `currency`. `merchant_amount` and
            // `payment_amount` are in the coin the customer chose (BTC as easily as USDT), and
            // `merchant_amount` is after Cryptomus' commission — compared to a USDT price, a fully
            // paid invoice never confirmed. Whether it was paid IN FULL is Cryptomus' call: short is
            // `wrong_amount`, never `paid`.
            $result = $raw['result'] ?? [];
            $received = strtoupper((string) ($result['currency'] ?? 'USDT')) === 'USDT' ? (float) ($result['amount'] ?? 0) : 0.0;
            $expected = (float) ($payment->foreign_amount ?? 0);
            if ($expected <= 0 || $received <= 0 || $received + 0.01 < $expected) {
                return new PaymentResult('pending', $payment->external_ref, raw: $raw);
            }

            $excess = $status === 'paid_over' && $share !== null ? (int) floor(RailSurcharge::baseOf($payment) * ($share - 1)) : 0;

            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount, $raw, excess: $excess >= NowPaymentsProvider::MIN_EXCESS_TOMAN ? $excess : null);
        }

        return new PaymentResult($mapped, $payment->external_ref, raw: $raw);
    }

    private function mapStatus(string $status): string
    {
        return match ($status) {
            'paid', 'paid_over' => 'confirmed',
            'cancel', 'fail', 'wrong_amount' => 'failed',
            default => 'pending',
        };
    }

    /**
     * @return array{0:string,1:string} merchant id + API key — THIS SHOP'S, or nothing.
     *
     * The fallback to a server-wide key from the environment is gone. It meant a seller who switched
     * Cryptomus on without configuring it took their customers' money into the SERVER OPERATOR'S
     * merchant account, with a successful checkout and nothing to show them otherwise. The settings
     * screen warned about it; a warning is the wrong tool for a state that should not be reachable.
     */
    private function credentials(Payment $payment): array
    {
        $config = $payment->tenant->payment_config['crypto'] ?? [];

        return [
            trim((string) ($config['cryptomus_merchant_id'] ?? '')),
            trim((string) ($config['cryptomus_api_key'] ?? '')),
        ];
    }

    private function sign(array $body, string $apiKey): string
    {
        return md5(base64_encode(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).$apiKey);
    }

    private function amountUsdt(Payment $payment): string
    {
        // Per-tenant FX rate when set, otherwise the server default — a single global rate
        // silently mis-charges tenants whose pricing assumes a different rate.
        // Same precedence as the NowPayments rail: the shop's own figure wins, and the live market
        // price fills the gap it used to leave. The tether and the dollar are one figure there
        // (ExchangeRate) — which is what a stablecoin is for.
        $rate = (float) app(ExchangeRate::class)->usdtFor($payment->tenant);
        if ($rate <= 0) {
            throw new RuntimeException('Cryptomus: no dollar rate to price this invoice with');
        }
        $foreign = round($payment->amount / $rate, 2);

        // Kept on the payment, not only in the request we are about to send: the accounting layer
        // needs the foreign figure AND the rate it was struck at to tell «the coin moved» apart from
        // «we sold more», and after this line the rate is gone.
        $payment->recordForeignPrice($foreign, 'USDT', (int) $rate);

        return number_format($foreign, 2, '.', '');
    }
}
