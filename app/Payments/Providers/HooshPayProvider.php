<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * HooshPay (هوش‌پی) — rail "hooshpay", an Iranian card gateway. Amounts are integer TOMAN.
 *
 * Per-shop credentials live in tenant.payment_config['hooshpay']: api_key, api_secret, fee_mode.
 * There is NO server-wide fallback — a shop without its own key cannot sell on this rail, so one
 * shop's customers can never pay into the server operator's account.
 *
 * ── Trust model ─────────────────────────────────────────────────────────────────────────────
 * The webhook is signed (hex HMAC-SHA256 over the top-level-key-sorted JSON, keyed by the shop's
 * API secret) but even a valid signature is not enough to confirm: the signature authenticates
 * HooshPay, not THIS invoice. So verify() (1) rejects a body whose signature does not reproduce,
 * (2) binds the signed body to OUR record (uid, order_id, amount, payable_amount, fee_mode), and
 * only then (3) asks HooshPay over our own authenticated call (POST /invoices/{uid}/verify) and
 * requires paid + a matching record in the answer. With no body at all — `bot:recover-orders`
 * polling, or the buyer's browser coming back — the status is first READ with the idempotent
 * GET /invoices/{uid}, and the POST verify is only spent on an invoice that GET says is paid.
 */
class HooshPayProvider implements PaymentProvider
{
    public const BASE = 'https://hooshpay.xyz/api/v1';

    /** HooshPay refuses anything under this, in Toman. */
    public const MIN_AMOUNT = 1000;

    public const FEE_MODES = [
        'seller' => 'کارمزد با فروشنده (مشتری مبلغ دقیق را می‌پردازد)',
        'buyer' => 'کارمزد با مشتری (روی مبلغ اضافه می‌شود)',
        'split' => 'نصف‌نصف بین فروشنده و مشتری',
    ];

    private const DEAD = ['expired', 'cancelled', 'failed'];

    public function rail(): string
    {
        return 'hooshpay';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        [$apiKey, $secret, $feeMode] = $this->credentials($payment->tenant);

        if ($apiKey === '' || $secret === '') {
            throw new RuntimeException('HooshPay is not configured for this shop.');
        }

        $amount = (int) $payment->amount;

        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('HooshPay minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $body = [
            'amount' => $amount,
            'fee_mode' => $feeMode,
            'description' => 'سفارش #'.$payment->order_id,
            'order_id' => (string) $payment->id,
        ];

        // Built from the configured public host, never from the request's Host header.
        $callback = PublicUrl::paymentCallback('hooshpay', $payment->id);
        if (str_starts_with($callback, 'https://')) {
            $body['callback_url'] = $callback;
        }

        if ($botUsername = trim((string) $payment->tenant?->bot_username)) {
            $body['return_url'] = "https://t.me/{$botUsername}";
        }

        try {
            $response = Http::withHeaders(['X-API-KEY' => $apiKey])->acceptJson()->timeout(20)
                ->post(self::BASE.'/invoices', $body);
        } catch (Throwable $e) {
            throw new RuntimeException('HooshPay request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json('data');
        $uid = is_array($data) ? trim((string) ($data['uid'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['payment_url'] ?? '')) : '';

        if (! $response->successful() || $response->json('success') !== true || $uid === '' || $url === '') {
            throw new RuntimeException('HooshPay request failed: '.$this->errorMessage($response->json(), $response->status()));
        }

        // The merchant's card (`card`) is not ours to keep on every payment row, and nothing reads it.
        unset($data['card']);

        $payment->update([
            'external_ref' => $uid,
            'payload' => array_merge($payment->payload ?? [], ['hooshpay' => $data]),
        ]);

        $payable = (int) ($data['payable_amount'] ?? 0);
        $notes = [];
        if ($payable > 0 && $payable !== $amount) {
            // The figure on HooshPay's page is unique per invoice and not the order total, so the
            // buyer is told what to expect rather than discovering it at the bank.
            $notes[] = Ui::field('💳', 'مبلغ قابل پرداخت در درگاه', Ui::toman($payable));
        }

        return new InvoiceData(
            amount: $amount,
            payUrl: $url,
            expiresAt: $this->expiry($data['expires_at'] ?? null),
            raw: $data,
            notes: $notes,
        );
    }

    /**
     * A pure query — persisting the confirmation belongs to PaymentReviewService::approve().
     */
    public function verify(Payment $payment): PaymentResult
    {
        // HooshPay retries a webhook until it gets a 2xx, so a repeat is routine.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $uid = trim((string) $payment->external_ref);
        [$apiKey, $secret] = $this->credentials($payment->tenant);

        if ($uid === '' || $apiKey === '') {
            return new PaymentResult('pending');
        }

        $raw = (string) request()->getContent();
        $hook = json_decode($raw, true);

        // A webhook body — which must then authenticate AND describe our invoice. Anything else
        // (unsigned, wrongly signed, somebody else's invoice) carries no verdict: 'pending', never
        // 'failed', because a failure verdict is acted on and this is a request we cannot trust.
        if (is_array($hook) && $hook !== []) {
            if ($secret === '' || ! $this->validSignature($hook, $raw, (string) request()->header('X-HooshPay-Signature'), $secret)) {
                return new PaymentResult('pending', raw: $hook);
            }

            if (! $this->hookMatches($payment, $uid, $hook)) {
                return new PaymentResult('pending', raw: $hook);
            }

            return $this->confirmByAsking($payment, $uid, $apiKey);
        }

        // Polling / browser return: read the status first, spend the POST only on a paid invoice.
        return $this->pollThenConfirm($payment, $uid, $apiKey);
    }

    /**
     * GET /invoices/{uid} — a free, idempotent status read. Only «paid» goes on to the POST verify;
     * a dead invoice (expired / cancelled / failed) is reported as 'failed' so the sweep can stop asking.
     */
    private function pollThenConfirm(Payment $payment, string $uid, string $apiKey): PaymentResult
    {
        try {
            $res = Http::withHeaders(['X-API-KEY' => $apiKey])->acceptJson()->timeout(15)
                ->get(self::BASE.'/invoices/'.rawurlencode($uid));
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $json = $res->successful() ? $res->json() : null;
        $d = is_array($json) ? (is_array($json['data'] ?? null) ? $json['data'] : $json) : null;

        if (! is_array($d)) {
            return new PaymentResult('pending', raw: $res->serverError() || $res->status() === 429 ? ['unreachable' => true] : []);
        }

        if (! $this->answerDescribesOurs($payment, $uid, $d)) {
            return new PaymentResult('pending', raw: $d);
        }

        $status = (string) ($d['status'] ?? '');

        if (in_array($status, self::DEAD, true)) {
            return new PaymentResult('failed', raw: $d);
        }

        if (($d['paid'] ?? false) === true || $status === 'paid') {
            return $this->confirmByAsking($payment, $uid, $apiKey);
        }

        return new PaymentResult('pending', raw: $d);
    }

    /** @param  array<string,mixed>  $d */
    private function answerDescribesOurs(Payment $payment, string $uid, array $d): bool
    {
        return $this->describesOurs($payment, $uid, [
            'uid' => $d['uid'] ?? $d['invoice'] ?? null,
            'order_id' => $d['order_id'] ?? null,
            'amount' => $d['amount'] ?? null,
            'payable_amount' => $d['payable_amount'] ?? null,
            'fee_mode' => $d['fee_mode'] ?? null,
        ], strict: false);
    }

    /**
     * Hex HMAC-SHA256 over json_encode(ksort(payload)) — top-level keys only, slashes and unicode
     * unescaped — exactly as HooshPay documents it. Public so the spec-signed unit test can pin it.
     *
     * @param  array<string,mixed>  $payload
     */
    public static function signature(array $payload, string $secret): string
    {
        ksort($payload);

        return hash_hmac('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
    }

    /**
     * Over the RAW body first — re-encoding a decoded body is brittle (20.0 becomes 20, {} becomes [],
     * nested objects reorder) — then the documented canonical form as a fallback.
     *
     * @param  array<string,mixed>  $payload
     */
    private function validSignature(array $payload, string $raw, string $header, string $secret): bool
    {
        $header = strtolower(trim($header));

        if ($header === '') {
            return false;
        }

        if ($raw !== '' && hash_equals(hash_hmac('sha256', $raw, $secret), $header)) {
            return true;
        }

        return hash_equals(self::signature($payload, $secret), $header);
    }

    /**
     * Does a (signed) webhook body describe OUR invoice? A valid signature proves HooshPay sent it,
     * not that it is about this payment — a genuine webhook for a 50,000 invoice posted at a
     * 500,000 payment must not confirm it.
     *
     * @param  array<string,mixed>  $hook
     */
    private function hookMatches(Payment $payment, string $uid, array $hook): bool
    {
        if (($hook['event'] ?? null) !== 'payment.success' || ($hook['status'] ?? null) !== 'paid') {
            return false;
        }

        return $this->describesOurs($payment, $uid, [
            'uid' => $hook['invoice'] ?? null,
            'order_id' => $hook['order_id'] ?? null,
            'amount' => $hook['amount'] ?? null,
            'payable_amount' => $hook['payable_amount'] ?? null,
            'fee_mode' => $hook['fee_mode'] ?? null,
        ], strict: true);
    }

    /**
     * Compare a record's identifying fields with ours. `strict` demands every one be present (the
     * webhook documents all of them); the asked answer is checked on whichever it carries.
     *
     * @param  array<string,mixed>  $d  uid, order_id, amount, payable_amount, fee_mode
     */
    private function describesOurs(Payment $payment, string $uid, array $d, bool $strict): bool
    {
        $stored = $payment->payload['hooshpay'] ?? [];
        $expected = [
            'uid' => $uid,
            'order_id' => (string) $payment->id,
            'amount' => (int) $payment->amount,
            'payable_amount' => isset($stored['payable_amount']) ? (int) $stored['payable_amount'] : null,
            'fee_mode' => isset($stored['fee_mode']) ? (string) $stored['fee_mode'] : null,
        ];

        foreach ($expected as $key => $want) {
            $got = $d[$key] ?? null;

            if ($got === null || $got === '') {
                // The three that identify the sale must be there on a webhook; the two that only
                // refine it are checked when we recorded them at invoice time.
                if ($strict && in_array($key, ['uid', 'order_id', 'amount'], true)) {
                    return false;
                }
                if ($strict && $want !== null) {
                    return false;
                }

                continue;
            }

            if ($want === null) {
                continue;
            }

            $same = in_array($key, ['amount', 'payable_amount'], true)
                ? (is_numeric($got) && (int) $got === (int) $want)
                : (string) $got === (string) $want;

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    private function confirmByAsking(Payment $payment, string $uid, string $apiKey): PaymentResult
    {
        try {
            $res = Http::withHeaders(['X-API-KEY' => $apiKey])->acceptJson()->timeout(15)
                ->post(self::BASE.'/invoices/'.rawurlencode($uid).'/verify');
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $json = $res->successful() ? $res->json() : null;
        $d = is_array($json) ? (is_array($json['data'] ?? null) ? $json['data'] : $json) : null;

        if (! is_array($d)) {
            // 5xx / 429 / garbage: HooshPay did not answer, as opposed to answering «no».
            return new PaymentResult('pending', raw: $res->serverError() || $res->status() === 429 ? ['unreachable' => true] : []);
        }

        $status = (string) ($d['status'] ?? $json['status'] ?? '');

        if (! $this->answerDescribesOurs($payment, $uid, $d)) {
            // Genuine HooshPay, but describing a different sale — says nothing about this one.
            return new PaymentResult('pending', raw: $d);
        }

        // `paid` is at the ROOT of the verify answer — {"success":true,"paid":true,"status":"paid",
        // "data":{…the invoice…}} — as the docs show and production answers; the invoice under `data`
        // carries no `paid` of its own. Reading it from `data` only left every paid invoice pending
        // for ever: webhook and poller both asked, HooshPay said yes, and the order never moved.
        // Still a strict boolean, wherever it is.
        $paid = (is_array($json) && ($json['paid'] ?? null) === true) || ($d['paid'] ?? null) === true;

        if ($paid && ($status === '' || $status === 'paid')) {
            return new PaymentResult('confirmed', $uid, (int) $payment->amount, $d);
        }

        if (in_array($status, self::DEAD, true)) {
            return new PaymentResult('failed', raw: $d);
        }

        return new PaymentResult('pending', raw: $d);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify(), which authenticates the webhook.
        return new PaymentResult('pending', raw: $payload);
    }

    /** @return array{0:string,1:string,2:string} api key, secret, fee mode — THIS SHOP'S, or nothing. */
    private function credentials(?Tenant $tenant): array
    {
        $config = $tenant?->payment_config['hooshpay'] ?? [];
        $mode = (string) ($config['fee_mode'] ?? '');

        return [
            trim((string) ($config['api_key'] ?? '')),
            trim((string) ($config['api_secret'] ?? '')),
            isset(self::FEE_MODES[$mode]) ? $mode : 'seller',
        ];
    }

    private function expiry(mixed $value): ?\DateTimeInterface
    {
        try {
            return is_string($value) && $value !== '' ? now()->parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function errorMessage(mixed $json, int $status): string
    {
        // HooshPay's error body is not documented; `detail` is where a validation refusal lands (a
        // FastAPI-style list of {loc, msg} or a plain string), and reading only message/error logged
        // a bare «HTTP 400» that said nothing about why a 5,000-Toman invoice was refused.
        $message = is_array($json) ? ($json['message'] ?? $json['error'] ?? $json['detail'] ?? null) : null;
        if (is_array($message) && array_is_list($message)) {
            $message = implode('; ', array_map(fn ($m) => is_array($m) ? (string) ($m['msg'] ?? json_encode($m, JSON_UNESCAPED_UNICODE)) : (string) $m, $message));
        }
        $message = is_array($message) ? ($message['message'] ?? json_encode($message, JSON_UNESCAPED_UNICODE)) : $message;

        return 'HTTP '.$status.(trim((string) $message) !== '' ? ': '.Str::limit((string) $message, 200) : '');
    }

    /**
     * «Does this key work?» asked of HooshPay (GET /account), so the seller finds out before a customer.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        [$apiKey] = $this->credentials($tenant);

        if ($apiKey === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'کلید API ثبت نشده.'];
        }

        try {
            $res = Http::withHeaders(['X-API-KEY' => $apiKey])->acceptJson()->timeout(10)->get(self::BASE.'/account');
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null,
                'message' => 'سرور به هوش‌پی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        if ($res->successful()) {
            return ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'کلید API معتبر است و سرویس پاسخ می‌دهد.'];
        }

        if (in_array($res->status(), [401, 403], true)) {
            return ['ok' => false, 'reachable' => true, 'key' => false,
                'message' => $res->status() === 403 ? 'دسترسی این کلید مسدود شده است.' : 'کلید API پذیرفته نشد.'];
        }

        return ['ok' => false, 'reachable' => true, 'key' => null,
            'message' => 'پاسخ نامشخص از هوش‌پی (کد '.$res->status().').'];
    }
}
