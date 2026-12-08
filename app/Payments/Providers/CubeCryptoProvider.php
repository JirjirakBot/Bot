<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\Providers\Concerns\HoldsForSupport;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «کیوب‌پی (ارز دیجیتال)» — rail "cubecrypto": CubePay's UNIFIED router, the entry point Mirza's own CubePay uses. One call
 * returns CubePay's page; what the customer finds there depends on the seller's CubePay settings: card only, crypto only
 * (USDT-BEP20 / TRX / TON), or a «card or crypto?» choice. Our amounts are integer TOMAN — and so are this router's
 * (the card-only API under `smspay/` takes rial).
 *
 * The card-only rail is the separate `cubepay` (CubePayProvider); the two take their own tokens, but a CubePay account issues
 * one token, so the same value is pasted into both.
 *
 * ── API facts (public docs https://github.com/cubepy/cubepay-doc — docs/CRYPTO-API-REFERENCE.md, ENDPOINT-MIGRATION.md and
 * openapi.yaml, read 2026-12-08; nothing here ran against a live account) ──
 * `Authorization: Bearer <token>`.
 *  • POST https://cubevps.ir/pay/create-order.php {order_id, price_amount (toman), callback_url?, redirect_after_payment,
 *    customer_user_id?} → {success, method card|crypto|choice, pay_page_url, authority (card only), duplicate?, and for
 *    card pay_amount_toman}. 422 = no method active, 400 = fields missing.
 *  • GET https://cubevps.ir/pay/check-order-status.php?order_id=… → {success, method, status}: card verified/pending/expired/
 *    failed, crypto choosing_currency/waiting/confirming/sending/finished/failed/expired, choosing_method. `verified`
 *    (card) and `finished` (crypto) are the only final «paid». The card-only direct path answers success:false (no
 *    order_id lookup) — it is read by `authority` instead.
 *  • POST https://cubevps.ir/smspay/api/verify-payment.php {authority} (card): 200 verified, 402 pending, 410 expired,
 *    409 already verified (consumed by its FIRST success).
 *  • callback_url (up to 3 tries): crypto {success, status paid|failed|expired, order_id, payment_id, pay_currency,
 *    amount (coins), sig}, sig = HMAC-SHA256(token, "{order_id}|{status}|{amount}"); card {success, status, authority,
 *    order_id, amount} with no signature.
 *
 * ── Trust model ─────────────────────────────────────────────────────────────────────────────
 * The callback is a nudge. A body with a `sig` must reproduce it with the shop's token and name our order; a card body
 * naming another authority/order is ignored; neither costs a call. The decision is our own authenticated read: for a
 * card-method invoice (authority stored) the smspay verify, which must echo OUR order id and our amount (×10 rial, or the
 * figure CubePay quoted us); otherwise check-order-status for OUR order id, falling back to the smspay verify when
 * CubePay says it does not know the order but we hold an authority. The order status carries no amount — crypto and a
 * «choice» are priced by CubePay from the toman figure we sent at creation — so for those the amount is bound there: a
 * crypto answer that quotes another price is not offered. An already-verified card answer we never recorded is HELD FOR
 * SUPPORT. The order is credited its own amount.
 */
class CubeCryptoProvider implements PaymentProvider
{
    use HoldsForSupport;

    public const CREATE = 'https://cubevps.ir/pay/create-order.php';

    public const STATUS = 'https://cubevps.ir/pay/check-order-status.php';

    public const CARD_VERIFY = 'https://cubevps.ir/smspay/api/verify-payment.php';

    /** Each coin has its own floor (a few ten-thousand toman); CubePay answers a clear message below it. */
    public const MIN_AMOUNT = 10000;

    /** Seconds a «verified elsewhere, unrecorded here» answer waits before it is treated as lost (see verifyCard). */
    public const RACE_GRACE = 60;

    public function rail(): string
    {
        return 'cubecrypto';
    }

    private function http(string $token)
    {
        return Http::withToken($token)->acceptJson()->asJson()->timeout(20);
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $token = $this->token($payment->tenant);
        if ($token === '') {
            throw new RuntimeException('CubePay crypto is not configured for this shop.');
        }

        $amount = (int) $payment->amount;

        $body = [
            'order_id' => (string) $payment->id,
            'price_amount' => $amount,
            // The result reaches the customer as a Telegram message, never as a browser redirect to our domain.
            'redirect_after_payment' => false,
        ];
        if ($chatId = $payment->order?->botUser?->telegram_id) {
            $body['customer_user_id'] = (string) $chatId;
        }
        $callback = PublicUrl::paymentCallback('cubecrypto', $payment->id);
        if (str_starts_with($callback, 'https://')) {
            $body['callback_url'] = $callback;
        }

        try {
            $response = $this->http($token)->post(self::CREATE, $body);
        } catch (Throwable $e) {
            throw new RuntimeException('CubePay request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $url = trim((string) ($data['pay_page_url'] ?? $data['payment_link'] ?? ''));

        $reason = (string) ($data['message'] ?? $data['error'] ?? '');
        if (! $response->successful() && $reason !== '' && InvoiceRefused::isBelowMinimum($reason)) {
            // Each coin has its own floor: the customer is told to pick another rail rather than «try later».
            throw InvoiceRefused::belowMinimum('CubePay', $reason);
        }
        if (! $response->successful() || ($data['success'] ?? false) !== true || $url === '') {
            throw new RuntimeException('CubePay request failed: HTTP '.$response->status().' '.Str::limit($reason, 200));
        }

        $method = (string) ($data['method'] ?? '');
        // A crypto invoice is priced by CubePay from the toman figure we sent; the card path adds a few random
        // tomans of its own. An answer that quotes another crypto price is not an invoice for this order.
        $echoed = $data['price_amount_toman'] ?? null;
        if ($method === 'crypto' && $echoed !== null && (! is_numeric($echoed) || (int) round((float) $echoed) !== $amount)) {
            throw new RuntimeException('CubePay quoted another price: '.json_encode($echoed));
        }

        // The merchant's bank card is not ours to keep on every payment row, and nothing reads it.
        unset($data['card']);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $authority = trim((string) ($data['authority'] ?? ''));
        $publicToken = trim((string) ($query['token'] ?? ''));

        $payment->update([
            'external_ref' => $authority !== '' ? $authority : ($publicToken !== '' ? $publicToken : (string) $payment->id),
            'payload' => array_merge($payment->payload ?? [], ['cubecrypto' => $data]),
        ]);

        $notes = [];
        $exact = (int) ($data['pay_amount_toman'] ?? 0);
        if ($method === 'card' && $exact > 0 && $exact !== $amount) {
            $notes[] = Ui::field('💳', 'مبلغ دقیق قابل واریز', Ui::toman($exact));
        }
        $fee = (int) ($data['customer_fee_share_toman'] ?? 0);
        if ($fee > 0) {
            $notes[] = Ui::field('💳', 'سهم کارمزد شما', Ui::toman($fee));
        }
        $notes[] = match ($method) {
            'card' => '💳 در صفحهٔ پرداخت، شمارهٔ کارت و مبلغ دقیق را می‌بینید.',
            'crypto' => '🪙 در صفحهٔ پرداخت ارز (USDT / TRX / TON) را انتخاب می‌کنید و مبلغ دقیق ارز را همان‌جا می‌بینید.',
            default => '🔀 در صفحهٔ پرداخت، کارت یا ارز دیجیتال را انتخاب می‌کنید.',
        };

        $minutes = (int) ($data['expires_in_minutes'] ?? 0);

        return new InvoiceData(amount: $amount, payUrl: $url, expiresAt: $minutes > 0 ? now()->addMinutes($minutes) : $this->expiry($data['expires_at'] ?? null), raw: $data, notes: $notes);
    }

    private function expiry(mixed $value): ?\DateTimeInterface
    {
        try {
            return is_string($value) && $value !== '' ? now()->parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function verify(Payment $payment): PaymentResult
    {
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $token = $this->token($payment->tenant);
        if ($token === '') {
            return new PaymentResult('pending');
        }

        $authority = trim((string) ($payment->payload['cubecrypto']['authority'] ?? ''));

        // A callback body (JSON or query). A crypto one carries `sig` and must authenticate and be about THIS order; a
        // card one carries `authority` and must name ours. Anything else says nothing we believe and costs no call. The
        // verdict is always our own read below.
        $hook = request()->all();
        if (isset($hook['sig'])) {
            if (! is_scalar($hook['sig']) || ! self::validSignature($hook, $token) || (string) ($hook['order_id'] ?? '') !== (string) $payment->id) {
                return new PaymentResult('pending', raw: array_intersect_key($hook, array_flip(['status', 'order_id'])));
            }
        } else {
            if (isset($hook['order_id']) && (string) $hook['order_id'] !== (string) $payment->id) {
                return new PaymentResult('pending');
            }
            if (isset($hook['authority']) && $authority !== '' && (string) $hook['authority'] !== $authority) {
                return new PaymentResult('pending');
            }
        }

        // The card-only invoice is read by its authority (the order lookup does not serve it) — and with an amount.
        if (($payment->payload['cubecrypto']['method'] ?? '') === 'card' && $authority !== '') {
            return $this->verifyCard($payment, $authority, $token);
        }

        return $this->readStatus($payment, $token, $authority);
    }

    /** HMAC-SHA256(token, "{order_id}|{status}|{amount}") — public so the spec-signed unit test can pin it. */
    public static function signature(string $orderId, string $status, string $amount, string $token): string
    {
        return hash_hmac('sha256', $orderId.'|'.$status.'|'.$amount, $token);
    }

    /** @param  array<string,mixed>  $hook */
    private static function validSignature(array $hook, string $token): bool
    {
        foreach (['order_id', 'status', 'amount'] as $field) {
            if (! isset($hook[$field]) || ! is_scalar($hook[$field])) {
                return false;
            }
        }

        return hash_equals(self::signature((string) $hook['order_id'], (string) $hook['status'], (string) $hook['amount'], $token), strtolower((string) $hook['sig']));
    }

    private function readStatus(Payment $payment, string $token, string $authority): PaymentResult
    {
        try {
            $res = $this->http($token)->timeout(15)->get(self::STATUS, ['order_id' => (string) $payment->id]);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        if ($res->serverError() || in_array($res->status(), [401, 403, 429], true)) {
            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $json = $res->json();
        $d = is_array($json) ? $json : [];
        if ($res->successful() && ! is_array($json)) {
            // A 200 that is not JSON (a maintenance page, a proxy's) is no answer: the callback must be retried.
            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        // CubePay does not know the order by id — the direct card path — but we hold its authority.
        if (! $res->successful() || ($d['success'] ?? false) !== true || ! isset($d['status'])) {
            return $authority !== '' ? $this->verifyCard($payment, $authority, $token) : new PaymentResult('pending', raw: $d);
        }

        $status = (string) $d['status'];

        return match (true) {
            // `finished` is crypto's final word and `verified` card's — the only two there are.
            in_array($status, ['finished', 'verified'], true) => new PaymentResult('confirmed', (string) ($payment->external_ref ?: $payment->id), (int) $payment->amount, $d),
            in_array($status, ['failed', 'expired'], true) => new PaymentResult('failed', raw: $d),
            default => new PaymentResult('pending', raw: $d),
        };
    }

    /**
     * The card path, asked the way CubePay's card API wants it: the stored authority, and an answer that must be
     * about our order and our amount. verify-payment succeeds ONCE; a 409 for a payment we never recorded is a lost
     * answer and is held for support, never credited blind.
     */
    private function verifyCard(Payment $payment, string $authority, string $token): PaymentResult
    {
        try {
            $res = $this->http($token)->timeout(15)->post(self::CARD_VERIFY, ['authority' => $authority]);
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending', raw: ['unreachable' => true]);
        }

        $d = $res->json();
        $d = is_array($d) ? $d : [];

        switch (true) {
            case $res->status() === 402 || $res->status() === 404:
                return new PaymentResult('pending', raw: $d);
            case $res->status() === 410:
                return new PaymentResult('failed', raw: $d);
            case $res->status() === 409:
                if (Payment::query()->whereKey($payment->id)->value('status') === 'confirmed') {
                    return new PaymentResult('confirmed', $authority, (int) $payment->amount, $d);
                }
                // verify-payment succeeds ONCE, so when the callback, the browser return and the recovery sweep race, the
                // loser sees 409 while the winner is still recording its confirmation. Held at the first sight of it,
                // that is a false alarm for a payment about to be credited; held only when the same answer is still
                // unrecorded a minute later is a verification we really lost.
                if (! $this->lostForAMinute($payment)) {
                    return new PaymentResult('pending', raw: ['unreachable' => true, 'retry_after_409' => true]);
                }
                $this->holdForSupport($payment, 'cubecrypto', 'پرداخت در کیوب‌پی تأیید شده بود اما در ربات ثبت نشد', ['authority_state' => 'already_verified']);

                return new PaymentResult('pending', raw: ['held_for_support' => true]);
            case ! $res->successful() || ($d['success'] ?? false) !== true:
                return new PaymentResult('pending', raw: $res->serverError() || in_array($res->status(), [401, 403, 429], true) || ($res->successful() && ! is_array($res->json())) ? ['unreachable' => true] : $d);
        }

        // The figure CubePay quoted is the order plus a few random tomans (and the customer's fee share) — never LESS
        // than the order, so a quote below it is not a figure that may stand in for the order's amount.
        $quoted = (int) round((float) ($payment->payload['cubecrypto']['pay_amount_toman'] ?? 0)) * 10;
        if ($quoted < (int) $payment->amount * 10) {
            $quoted = 0;
        }
        $rial = isset($d['amount']) && is_numeric($d['amount']) ? (int) $d['amount'] : null;
        $sameOrder = (string) ($d['order_id'] ?? '') === (string) $payment->id;
        $sameAmount = $rial !== null && ($rial === (int) $payment->amount * 10 || ($quoted > 0 && $rial === $quoted));

        if (($d['status'] ?? '') === 'verified' && $sameOrder && $sameAmount) {
            return new PaymentResult('confirmed', $authority, (int) $payment->amount, $d);
        }

        $this->holdForSupport($payment, 'cubecrypto', 'پاسخ کیوب‌پی با سفارش یا مبلغ جور نیست', [
            'expected_rial' => (int) $payment->amount * 10,
            'answered_rial' => $rial,
            'order_matches' => $sameOrder,
        ]);

        return new PaymentResult('pending', raw: ['held_for_support' => true]);
    }

    /**
     * Stamps the first «already verified, yet not confirmed here» sighting (under the row lock, so the winner's own
     * payload write is never overwritten) and says whether an earlier one is at least a minute old.
     */
    private function lostForAMinute(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment): bool {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return false;
            }
            $first = $locked->payload['cubecrypto_409_at'] ?? null;
            if ($first === null) {
                $locked->update(['payload' => array_merge($locked->payload ?? [], ['cubecrypto_409_at' => now()->toIso8601String()])]);

                return false;
            }

            return now()->diffInSeconds(now()->parse($first), true) >= self::RACE_GRACE;
        });
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify().
        return new PaymentResult('pending', raw: $payload);
    }

    private function token(?Tenant $tenant): string
    {
        return trim((string) ($tenant?->payment_config['cubecrypto']['api_token'] ?? ''));
    }

    /**
     * «Does this token work, and is crypto on for it?» — asked WITHOUT creating anything: create-crypto-payment.php with
     * an empty body is refused 400 (fields missing) by a valid token, and 422/403 when the seller has no payment method switched on.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $token = $this->token($tenant);
        if ($token === '') {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'توکن ثبت نشده.'];
        }

        try {
            $res = $this->http($token)->timeout(10)->post(self::CREATE, []);
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'سرور به کیوب‌پی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        return match (true) {
            $res->status() === 401 => ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'توکن پذیرفته نشد.'],
            $res->status() === 403 || $res->status() === 422 => ['ok' => false, 'reachable' => true, 'key' => true, 'message' => 'توکن معتبر است ولی هیچ روش پرداختی برای حساب شما روشن نیست (در ربات کیوب‌پی: فروشگاه من ← روش‌های پرداخت).'],
            $res->status() === 400 => ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'توکن معتبر است و سرویس پاسخ می‌دهد.'],
            default => ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از کیوب‌پی (کد '.$res->status().').'],
        };
    }
}
