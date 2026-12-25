<?php

namespace App\Payments\Providers;

use App\Accounting\RailSurcharge;
use App\Bot\Kernel\Guards;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Services\ExchangeRate;
use App\Services\PaymentReviewService;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Crypto via NowPayments — rail "nowpay". Per-tenant api-key + IPN secret live in
 * tenant.payment_config['nowpay']; the Toman price is converted to USD at the configured rate.
 *
 * SECURITY: the inbound IPN body is NOT trusted on its face — NowPayments signs every IPN with
 * HMAC-SHA512 (x-nowpayments-sig) over the key-sorted JSON, keyed by the IPN secret. verify()
 * recomputes that signature with hash_equals and only confirms a fully-paid, matching order. Money
 * that arrived short goes to the buyer's wallet instead, and money sent on top of a paid invoice too.
 */
class NowPaymentsProvider implements PaymentProvider
{
    /**
     * NowPayments runs a full sandbox at its own host, with its own keys.
     *
     * It matters more here than for a card gateway: a seller cannot test a crypto rail by paying
     * themselves a few Toman — the smallest real invoice is real money on a real chain, and getting
     * it wrong is not a failed payment but a payment that lands somewhere nobody is watching. The
     * sandbox is the only way to walk the whole flow (invoice → IPN → confirmed order) before a
     * customer does.
     *
     * The sandbox has separate credentials, so this is a property of the tenant's config and not a
     * deployment-wide flag: one shop testing must not switch another shop's live rail.
     */
    public const LIVE_BASE = 'https://api.nowpayments.io/v1';

    public const SANDBOX_BASE = 'https://api-sandbox.nowpayments.io/v1';

    /**
     * Payload key: NowPayments payment_id → Toman already credited to the buyer's wallet for an
     * underpayment. Once set, the order can no longer be fulfilled from this payment.
     */
    public const WALLET_CREDITS = PaymentReviewService::UNDERPAID_CREDITS;

    /** Payload key: the NowPayments payment this invoice became, once an authenticated record named it. */
    private const PAYMENT_ID = 'np_payment_id';

    /** An overpayment worth less than this is exchange-rate rounding, not money the buyer sent on purpose. */
    public const MIN_EXCESS_TOMAN = 1000;

    public function rail(): string
    {
        return 'nowpay';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$apiKey] = $this->credentials($payment);

        // Play money buys nothing for a customer, whichever surface the tap came from — see PaymentKeyboard::sandboxShows().
        if (self::baseFor($payment->tenant) === self::SANDBOX_BASE
            && ! app(Guards::class)->isAdmin($payment->tenant, (int) $payment->order?->botUser?->telegram_id)) {
            throw new RuntimeException('NowPayments is in Sandbox mode: only an admin may pay with it.');
        }

        // No key, no invoice. Refusing here rather than sending an empty `x-api-key` is what keeps
        // the shop's own account the only account this rail can ever pay into — see credentials().
        if ($apiKey === '') {
            throw new RuntimeException('NowPayments is not configured for this shop.');
        }

        $body = [
            'price_amount' => (float) $this->amountUsd($payment),
            'price_currency' => 'usd',
            'order_id' => (string) $payment->id,
            'ipn_callback_url' => PublicUrl::paymentCallback('nowpay', $payment->id),
        ];

        $response = Http::withHeaders(['x-api-key' => $apiKey])->acceptJson()
            ->post(self::baseFor($payment->tenant).'/invoice', $body);
        $url = $response->json('invoice_url');

        if (! $url) {
            $message = (string) ($response->json('message') ?? 'unknown error');
            if ($response->clientError() && InvoiceRefused::isBelowMinimum($message)) {
                throw InvoiceRefused::belowMinimum('NowPayments', $message);
            }
            throw new RuntimeException('NowPayments request failed: '.$message);
        }

        $payment->update(['external_ref' => (string) $response->json('id'), 'payload' => $response->json()]);

        return new InvoiceData(amount: (int) $payment->amount, currency: 'USD', payUrl: $url);
    }

    /**
     * A pure query — persisting the confirmation belongs to PaymentReviewService::approve(), so an
     * online payment lands the same audit entry, the same buyer notification and the same
     * fulfilment an admin's manual approval does.
     */
    public function verify(Payment $payment): PaymentResult
    {
        // NowPayments retries an IPN until it gets a 2xx, so replays are routine.
        if ($payment->status === 'confirmed') {
            return $this->laterDeposit($payment) ?? new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        [, $ipnSecret] = $this->credentials($payment);

        $raw = request()->getContent();
        $sig = (string) request()->header('x-nowpayments-sig');
        $data = json_decode($raw, true);

        // No body at all — a bare GET, or the sweep that looks for lost callbacks. An earlier notice said which of
        // NowPayments' payments this invoice became, so that one is asked about; with none, there is nothing to ask.
        if (! is_array($data)) {
            $known = trim((string) ($payment->payload[self::PAYMENT_ID] ?? ''));

            return $known !== '' ? $this->confirmByAsking($payment, ['payment_id' => $known]) : new PaymentResult('pending');
        }

        // A shop that set no IPN secret is confirmed the other way round: by ASKING NowPayments.
        //
        // NowPayments does not require an IPN secret to issue invoices, and competitors' bots ask
        // only for an API key — so a seller reasonably reads a second mandatory field as this bot
        // being awkward. The secret is not awkwardness: the callback is a public URL with sequential
        // payment ids on it, and with nothing to verify, «{"payment_status":"finished"}» posted by
        // anybody is a free service.
        //
        // The way out is not to trust the body, it is to stop needing to. The webhook becomes a
        // nudge that something changed, and the answer is fetched over our own authenticated
        // outbound call, where the attacker controls nothing. It costs one HTTP round-trip per IPN,
        // which is why a configured secret is still preferred and still the default.
        if ($ipnSecret === '') {
            return $this->confirmByAsking($payment, $data);
        }

        if ($sig === '') {
            return new PaymentResult('pending');
        }

        // NowPayments signs the JSON with keys sorted recursively.
        $sorted = $data;
        $this->ksortRecursive($sorted);
        $expected = hash_hmac('sha512', json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ipnSecret);

        // An unsigned or wrongly-signed body is not NowPayments telling us anything — it is a request
        // we cannot authenticate, on a public endpoint with sequential ids. It must therefore say
        // nothing about the payment ('pending'), not report a failure: a 'failed' verdict is acted on.
        if (! hash_equals($expected, $sig)) {
            // …but it may be NowPayments all the same: a secret mistyped, or rotated on their side. Every payment then
            // stayed «pending» with the money taken and nothing said. The body still proves nothing, so the shop's own
            // key asks, exactly as for a shop with no secret.
            return $this->confirmByAsking($payment, $data);
        }

        // A valid HMAC authenticates NowPayments, not THIS invoice. Without the same order_id /
        // invoice_id bind the ask-path already applies, a genuine IPN for a $1 payment can be
        // posted at a $200 invoice on the same shop — signature still matches, amounts match
        // each other, expensive order confirms.
        if (! $this->bindsToOurInvoice($payment, $data)) {
            return new PaymentResult('pending', raw: $data);
        }

        $this->rememberPaymentId($payment, $data);

        return $this->verdictFrom($payment, $data);
    }

    /** The record is ours and authenticated: keep its id, or a lost final notice can never be asked about again. */
    private function rememberPaymentId(Payment $payment, array $data): void
    {
        $id = trim((string) ($data['payment_id'] ?? ''));
        if ($id !== '' && preg_match('/^[0-9]{1,32}$/', $id) === 1 && ($payment->payload[self::PAYMENT_ID] ?? null) !== $id) {
            $payment->update(['payload' => array_merge($payment->fresh()?->payload ?? $payment->payload ?? [], [self::PAYMENT_ID => $id])]);
        }
    }

    /**
     * Coins sent AGAIN to an invoice that is already paid. NowPayments opens a new payment for them under the first
     * one's `parent_payment_id`; the notice was answered «already confirmed» and the customer's money was nobody's. It
     * goes to their wallet, as an overpayment. Asked about, never believed; null when this is an ordinary replay.
     */
    private function laterDeposit(Payment $payment): ?PaymentResult
    {
        $hint = json_decode((string) request()->getContent(), true);
        if (! is_array($hint) || trim((string) ($hint['parent_payment_id'] ?? '')) === '' || ($payment->payload['overpaid_credited'] ?? false)) {
            return null;
        }
        $data = $this->confirmByAsking($payment, $hint)->raw;
        $paid = (float) ($data['actually_paid'] ?? 0);
        $price = (float) ($data['price_amount'] ?? 0);
        $due = (float) ($data['pay_amount'] ?? 0);
        if (trim((string) ($data['parent_payment_id'] ?? '')) === '' || ! $this->bindsToOurInvoice($payment, $data)
            || ! in_array($data['payment_status'] ?? '', ['finished', 'confirmed', 'partially_paid'], true) || $paid <= 0 || $price <= 0 || $due <= 0) {
            return null;
        }
        // Its own price against the invoice's: a second deposit is quoted on its own amount.
        $toman = (int) floor(RailSurcharge::baseOf($payment) * ($price * $paid / $due) / max(0.01, (float) $payment->foreign_amount ?: $price));

        return $toman >= self::MIN_EXCESS_TOMAN
            ? new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount, $data, excess: $toman)
            : null;
    }

    /**
     * Confirm a payment by asking NowPayments about it, for shops that set no IPN secret.
     *
     * The body names WHICH payment to ask about and nothing else. Everything acted on comes from
     * the authenticated GET — and is then checked back against our own record, because «ask about
     * the id in the body» would otherwise let somebody point a genuine, fully-paid payment of their
     * own at another order and have it confirmed. The binding is `order_id`: NowPayments echoes the
     * one we sent at invoice time, so a reply describing a different order is a reply about a
     * different sale, whoever paid it.
     *
     * @param  array<string,mixed>  $hint  the unauthenticated IPN body
     */
    private function confirmByAsking(Payment $payment, array $hint): PaymentResult
    {
        $id = trim((string) ($hint['payment_id'] ?? ''));

        if ($id === '' || ! preg_match('/^[0-9]{1,32}$/', $id)) {
            return new PaymentResult('pending', raw: $hint);
        }

        [$apiKey] = $this->credentials($payment);

        if ($apiKey === '') {
            return new PaymentResult('pending', raw: $hint);
        }

        try {
            $res = Http::withHeaders(['x-api-key' => $apiKey])->acceptJson()->timeout(15)
                ->get(self::baseFor($payment->tenant).'/payment/'.$id);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true] + $hint);
        }

        // NowPayments is down or throttling us: that says nothing about the payment, so ask for the
        // notice again instead of swallowing the only one a finished payment sends.
        if ($res->serverError() || $res->status() === 429) {
            return new PaymentResult('pending', raw: ['unreachable' => true] + $hint);
        }

        $data = $res->successful() ? $res->json() : null;

        if (! is_array($data)) {
            return new PaymentResult('pending', raw: $hint);
        }

        if (! $this->bindsToOurInvoice($payment, $data)) {
            return new PaymentResult('pending', raw: $data);
        }

        $this->rememberPaymentId($payment, $data);

        return $this->verdictFrom($payment, $data);
    }

    /**
     * Does this NowPayments record describe OUR payment, not some other invoice on the same shop?
     *
     * `order_id` is the one we sent at invoice time (our payments.id). `invoice_id` is checked too
     * where we have an external_ref — a reused order_id across a re-issued invoice is caught by
     * the second. Shared by the signed path and the ask path so they cannot drift.
     *
     * @param  array<string,mixed>  $data
     */
    private function bindsToOurInvoice(Payment $payment, array $data): bool
    {
        if ((string) ($data['order_id'] ?? '') !== (string) $payment->id) {
            return false;
        }

        $invoiceId = trim((string) ($data['invoice_id'] ?? ''));
        $ours = trim((string) $payment->external_ref);

        return $ours === '' || $invoiceId === '' || $invoiceId === $ours;
    }

    /**
     * The same reading of a payment record whichever way it was authenticated.
     *
     * Shared so the signed path and the asked path cannot drift into disagreeing about what
     * «paid» means — an underpayment accepted on one route and refused on the other would be a
     * hole that only opens for shops which configured the rail a particular way.
     *
     * @param  array<string,mixed>  $data
     */
    private function verdictFrom(Payment $payment, array $data): PaymentResult
    {
        $status = (string) ($data['payment_status'] ?? '');
        $paid = (float) ($data['actually_paid'] ?? 0);
        $expectedPay = (float) ($data['pay_amount'] ?? 0);
        $ref = (string) ($data['payment_id'] ?? $payment->external_ref);
        $landed = in_array($status, ['finished', 'confirmed'], true);
        // An invoice priced below ours is not the one we issued, whatever id it carries.
        $priced = (float) ($data['price_amount'] ?? 0);
        if ($priced > 0 && strtolower((string) ($data['price_currency'] ?? 'usd')) === 'usd' && $priced + 0.01 < (float) ($payment->foreign_amount ?? 0)) {
            return new PaymentResult('pending', raw: $data);
        }
        $alreadyToWallet = ! empty(($payment->payload ?? [])[self::WALLET_CREDITS] ?? null);

        // Paid in full (or more): the order is fulfilled, and anything sent on top goes to the wallet.
        if ($landed && ! $alreadyToWallet && ($expectedPay <= 0 || $paid + 1e-8 >= $expectedPay)) {
            return new PaymentResult('confirmed', $ref, (int) $payment->amount, $data, excess: $this->excessToman($payment, $paid, $expectedPay));
        }

        // Paid short: the money did arrive, so it is not lost — it goes to the wallet and the order
        // stays unpaid. Once a payment went this way it keeps going this way, so a later top-up on
        // the same invoice is credited too instead of fulfilling the order half from the wallet.
        if (($landed || $status === 'partially_paid') && $paid > 0 && $expectedPay > 0) {
            return new PaymentResult('underpaid', $ref, $this->paidToman($payment, $paid, $expectedPay), $data);
        }

        if (in_array($status, ['failed', 'refunded', 'expired'], true)) {
            return new PaymentResult('failed', raw: $data);
        }

        return new PaymentResult('pending', raw: $data);
    }

    /**
     * Toman worth of what actually arrived, in proportion to the invoice's own price (before the
     * rail surcharge) — the rate the buyer was quoted, not today's rate.
     */
    private function paidToman(Payment $payment, float $paid, float $expectedPay): int
    {
        return (int) floor(RailSurcharge::baseOf($payment) * $paid / $expectedPay);
    }

    /** Toman worth of what arrived on top of the invoice, or null when it is only rounding. */
    private function excessToman(Payment $payment, float $paid, float $expectedPay): ?int
    {
        if ($expectedPay <= 0 || $paid <= $expectedPay) {
            return null;
        }

        $excess = (int) floor(RailSurcharge::baseOf($payment) * ($paid - $expectedPay) / $expectedPay);

        return $excess >= self::MIN_EXCESS_TOMAN ? $excess : null;
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify(), which authenticates the IPN.
        return new PaymentResult('pending', raw: $payload);
    }

    private function ksortRecursive(array &$arr): void
    {
        ksort($arr);
        foreach ($arr as &$v) {
            if (is_array($v)) {
                $this->ksortRecursive($v);
            }
        }
    }

    /**
     * @return array{0:string,1:string} api key + IPN secret — THIS SHOP'S, or nothing.
     *
     * There used to be a fallback to a server-wide key from the environment. On a single-tenant
     * install that is a convenience; when an install hosts other people's reseller bots it is a way to take
     * a seller's customers' money into the SERVER OPERATOR'S account — silently, with a successful
     * checkout, a happy customer and a seller who finds out at settlement time. The rail's settings
     * screen carried a warning about it, which is the wrong tool: a warning is something to read and
     * this was something to make impossible.
     *
     * A shop with no key of its own therefore cannot sell on this rail at all — the button is not
     * drawn (PaymentKeyboard) and createInvoice refuses.
     */
    private function credentials(Payment $payment): array
    {
        $config = $payment->tenant->payment_config['nowpay'] ?? [];

        return [
            trim((string) ($config['api_key'] ?? '')),
            trim((string) ($config['ipn_secret'] ?? '')),
        ];
    }

    /** Which NowPayments this shop is talking to. */
    public static function baseFor(?Tenant $tenant): string
    {
        return ! empty($tenant?->payment_config['nowpay']['sandbox']) ? self::SANDBOX_BASE : self::LIVE_BASE;
    }

    /**
     * Answer «is this actually going to work» before a customer is the one who finds out.
     *
     * Two questions, because they fail differently and a seller needs to know which: is NowPayments
     * reachable from this server at all (`/status`, which needs no key), and does the key this shop
     * pasted authenticate (`/balance`, which does). A firewalled server and a mistyped key both
     * present as «payment failed» at checkout and have nothing to do with each other.
     *
     * Anything that is neither a clear success nor a clear rejection is reported AS unclear, with
     * the status line NowPayments actually returned. A health check that rounds an unknown answer
     * up to «✅» is worse than none: it is the reason the seller stops checking.
     *
     * @return array{ok:bool, sandbox:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $base = self::baseFor($tenant);
        $sandbox = $base === self::SANDBOX_BASE;
        $apiKey = trim((string) ($tenant->payment_config['nowpay']['api_key'] ?? ''));

        try {
            $status = Http::acceptJson()->timeout(10)->get($base.'/status');
        } catch (Throwable $e) {
            return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => false, 'key' => null,
                'message' => 'سرور به NowPayments وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        if (! $status->successful()) {
            return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => false, 'key' => null,
                'message' => 'NowPayments پاسخ نداد (کد '.$status->status().').'];
        }

        if ($apiKey === '') {
            return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => true, 'key' => null,
                'message' => 'سرویس در دسترس است، اما کلید API ثبت نشده.'];
        }

        try {
            $auth = Http::withHeaders(['x-api-key' => $apiKey])->acceptJson()->timeout(10)->get($base.'/balance');
        } catch (Throwable $e) {
            return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => true, 'key' => null,
                'message' => 'بررسی کلید ناتمام ماند: '.Str::limit($e->getMessage(), 120)];
        }

        if ($auth->successful()) {
            return ['ok' => true, 'sandbox' => $sandbox, 'reachable' => true, 'key' => true,
                'message' => 'کلید API معتبر است و سرویس پاسخ می‌دهد.'];
        }

        if (in_array($auth->status(), [401, 403], true)) {
            return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => true, 'key' => false,
                'message' => 'کلید API پذیرفته نشد'.($sandbox ? ' — در حالت تست، کلید باید کلید Sandbox باشد.' : '.')];
        }

        return ['ok' => false, 'sandbox' => $sandbox, 'reachable' => true, 'key' => null,
            'message' => 'پاسخ نامشخص از NowPayments (کد '.$auth->status().'): '
                .Str::limit((string) ($auth->json('message') ?? $auth->body()), 120)];
    }

    private function amountUsd(Payment $payment): string
    {
        // The shop's own figure if it typed one, else the free-market price bot:fetch-rate keeps
        // current. It used to be «whatever the seller typed on setup day, else a constant from
        // .env», and nobody retypes a number twice an hour — so every crypto sale after setup was
        // priced against a market that had since moved.
        $rate = (float) app(ExchangeRate::class)->usdFor($payment->tenant);
        if ($rate <= 0) {
            throw new RuntimeException('NowPayments: no dollar rate to price this invoice with');
        }
        $foreign = round($payment->amount / $rate, 2);

        // Kept on the payment, not only in the request we are about to send: the accounting layer
        // needs the foreign figure AND the rate it was struck at to tell «the coin moved» apart from
        // «we sold more», and after this line the rate is gone.
        $payment->recordForeignPrice($foreign, 'USD', (int) $rate);

        return number_format($foreign, 2, '.', '');
    }
}
