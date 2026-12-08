<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Support\PublicUrl;
use App\Support\Ui;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * TonPays (تون‌پی) — rail "tonpays", an Iranian card gateway paid through a Telegram bot link. Amounts
 * are integer TOMAN. Per-shop credential: payment_config['tonpays']['api_key'] (the «standard» key).
 *
 * ── Trust model ─────────────────────────────────────────────────────────────────────────────
 * TonPays' callback is UNSIGNED JSON, so it is only ever a trigger. The body may name which invoice
 * it is about (and a body about a different invoice is ignored), but nothing in it is believed:
 * the answer comes from our own authenticated GET /invoices/check/{our stored invoice id}, which
 * must say paid AND status "completed", echo OUR order_id (the payment id) and OUR amount. The
 * order is credited for what we asked for (request_amount); `final_amount` — the unique figure the
 * buyer actually transferred, slightly above it — is shown to the buyer and never credited.
 *
 * ── API facts (OpenAPI https://tonpays.online/openapi.json read 2026-11-08) ─────────────────
 * Endpoints: POST /invoices/create, GET|POST /invoices/check (the GET by path id is what we use; both
 * return CheckInvoiceResponse), POST /invoices/{id}/cancel, POST /invoices/{id}/refund (overpay card),
 * POST /invoices/{id}/receipt, withdrawals/*, GET /health. There is NO lookup by our order_id.
 * Statuses: pending, processing, action_required_less, action_required_more, completed, canceled,
 * rejected, expired; `paid` is true only for completed. The check answer also carries status_label,
 * need_action_kind, remaining_*, refund_amount, refund_pending, reject_reasons (additive, unused).
 * ONE OPEN INVOICE PER BUYER: create with buyer_chat_id answers 409 (BUYER_HAS_PENDING_INVOICE /
 * _PROCESSING_ / _NEED_ACTION_LESS / _NEED_ACTION_MORE, body names the open invoice_id, `cancelable`)
 * when that Telegram user already has one. Cancel works ONLY on `pending`; every other status is a
 * 409 and the invoice is unchanged. The 409 body's exact nesting is undocumented, so it is read
 * defensively (top level, `error`, `detail`).
 *
 * ── Superseding older invoices ──────────────────────────────────────────────────────────────
 * Opening a new invoice first cancels this customer's earlier still-open TonPays invoices (same
 * buyer, or the same order when there is no Telegram id) — remotely, and a 409 at create for a
 * cancelable one cancels it and retries once. A cancelled row is NOT closed locally: it keeps status
 * `pending` so a payment that somehow landed first still confirms (approve() only moves pending
 * rows, and credits the order if it is unpaid, else the buyer's wallet via paidOnSettledOrder). It is
 * stamped `superseded_by` + `dead_status` (the sweep stops asking), and verify() reports its
 * canceled/expired answer as pending, never as «failed», so the cancel callback does not tell the
 * buyer their payment failed. A non-cancelable one (processing / action required — money may be
 * moving) is left untouched; a new invoice is then refused with a clear reason.
 */
class TonPaysProvider implements PaymentProvider
{
    public const BASE = 'https://tonpays.online/api/v1';

    private const DEAD = ['rejected', 'expired', 'cancelled', 'canceled', 'failed'];

    public function rail(): string
    {
        return 'tonpays';
    }

    /**
     * TonPays' own floor — «Minimum invoice amount is 20,000 Toman», as it answered production for a
     * 5,000 order (the OpenAPI document says only «> 0»). Checked before the payment row exists.
     */
    public const MIN_AMOUNT = 20000;

    /** @param  array<string, mixed>  $body */
    private function create(string $apiKey, array $body): Response
    {
        return Http::withHeaders(['X-API-Key' => $apiKey])->acceptJson()->timeout(20)
            ->post(self::BASE.'/invoices/create', $body);
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $apiKey = $this->apiKey($payment->tenant);

        if ($apiKey === '') {
            throw new RuntimeException('TonPays is not configured for this shop.');
        }

        $amount = (int) $payment->amount;

        if ($amount < self::MIN_AMOUNT) {
            throw new RuntimeException('TonPays minimum is '.self::MIN_AMOUNT.' Toman.');
        }

        $body = [
            'amount' => $amount,
            // ≤ 20 chars and unique per merchant: our payment id is both, and it is the value the
            // callback and the check endpoint have to echo back for us to know which sale it is.
            'order_id' => (string) $payment->id,
        ];

        $callback = PublicUrl::paymentCallback('tonpays', $payment->id);
        if (str_starts_with($callback, 'https://')) {
            $body['callback_url'] = $callback;
        }

        // With the buyer's Telegram id TonPays also issues a browser checkout (web_invoice_url).
        $chatId = $payment->order?->botUser?->telegram_id;
        if ($chatId) {
            $body['buyer_chat_id'] = (int) $chatId;
        }

        $this->supersedeOlder($payment, $apiKey);

        try {
            $response = $this->create($apiKey, $body);

            // The buyer still has an open invoice we did not know about (or whose cancel failed):
            // cancel it when TonPays says it can be, then ask once more.
            if ($response->status() === 409 && $this->retireOpenInvoice($response->json(), $payment, $apiKey)) {
                $response = $this->create($apiKey, $body);
            }

            // TonPays refuses a buyer_chat_id that is the merchant's OWN Telegram id — which is what a
            // shop owner testing their own checkout, or an admin buying for themselves, sends:
            // «buyer_chat_id cannot be the merchant Telegram id». The field is optional (it only adds
            // the browser checkout), so the invoice is asked for once more without it rather than
            // refused. Matched on the words, because TonPays gives no error code for it.
            if (isset($body['buyer_chat_id']) && ! $response->successful() && $response->status() !== 409
                && str_contains(strtolower($this->errorMessage($response->json(), $response->status())), 'buyer_chat_id')) {
                unset($body['buyer_chat_id']);
                $response = $this->create($apiKey, $body);
            }
        } catch (Throwable $e) {
            throw new RuntimeException('TonPays request failed: '.Str::limit($e->getMessage(), 160));
        }

        $data = $response->json();
        $id = is_array($data) ? trim((string) ($data['invoice_id'] ?? '')) : '';
        $url = is_array($data) ? trim((string) ($data['invoice_url'] ?? '')) : '';

        if (! $response->successful() || $id === '' || $url === '') {
            if ($response->status() === 409 && ($code = $this->errorCode($response->json())) !== '') {
                throw new RuntimeException('TonPays request failed: '.$code.' (the buyer has an earlier TonPays invoice that cannot be cancelled yet)');
            }

            throw new RuntimeException('TonPays request failed: '.$this->errorMessage($response->json(), $response->status()));
        }

        // The merchant's bank card, when TonPays returns it, is not ours to keep on a payment row.
        unset($data['card_number'], $data['card_name']);

        $payment->update([
            'external_ref' => $id,
            'payload' => array_merge($payment->payload ?? [], ['tonpays' => $data]),
        ]);

        $links = [];
        $web = trim((string) ($data['web_invoice_url'] ?? ''));
        if ($web !== '' && str_starts_with($web, 'https://')) {
            $links['🌐 پرداخت در مرورگر'] = $web;
        }

        $notes = [];
        $final = (int) ($data['final_amount'] ?? 0);
        if ($final > 0 && $final !== $amount) {
            $notes[] = Ui::field('💳', 'مبلغ دقیق قابل واریز', Ui::toman($final));
        }

        return new InvoiceData(amount: $amount, payUrl: $url, raw: $data, links: $links, notes: $notes);
    }

    public function verify(Payment $payment): PaymentResult
    {
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $id = trim((string) $payment->external_ref);
        $apiKey = $this->apiKey($payment->tenant);

        if ($id === '' || $apiKey === '') {
            return new PaymentResult('pending');
        }

        // The callback body is a hint at best. One that names another invoice or order is a request
        // about something else, and is ignored without spending a round trip.
        $hook = json_decode(request()->getContent(), true);
        if (is_array($hook) && $hook !== []) {
            if (self::str($hook['invoice_id'] ?? null) !== $id || self::str($hook['order_id'] ?? null) !== (string) $payment->id) {
                return new PaymentResult('pending', raw: $hook);
            }
        }

        try {
            // Our STORED id, never the one from the body.
            $res = Http::withHeaders(['X-API-Key' => $apiKey])->acceptJson()->timeout(15)
                ->get(self::BASE.'/invoices/check/'.rawurlencode($id));
        } catch (Throwable $e) {
            report($e);

            return new PaymentResult('pending');
        }

        $d = $res->successful() ? $res->json() : null;

        if (! is_array($d)) {
            return new PaymentResult('pending');
        }

        // Both are documented fields of the check response, so BOTH must be there and equal ours:
        // an answer about another order, or for another amount, is not a payment of this one.
        $bound = self::str($d['invoice_id'] ?? null) === $id
            && self::str($d['order_id'] ?? null) === (string) $payment->id
            && is_numeric($d['request_amount'] ?? null)
            && (int) $d['request_amount'] === (int) $payment->amount;

        if (! $bound) {
            return new PaymentResult('pending', raw: $d);
        }

        $status = (string) ($d['status'] ?? '');

        if (($d['paid'] ?? false) === true && $status === 'completed') {
            return new PaymentResult('confirmed', $id, (int) $payment->amount, $d);
        }

        if (in_array($status, self::DEAD, true)) {
            // Cancelled by us because a newer invoice replaced it: not a failed payment, say nothing.
            if (isset($payment->payload['superseded_by'])) {
                return new PaymentResult('pending', raw: $d);
            }

            return new PaymentResult('failed', raw: $d);
        }

        return new PaymentResult('pending', raw: $d);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify().
        return new PaymentResult('pending', raw: $payload);
    }

    /**
     * Cancel this customer's earlier open TonPays invoices. Best effort: it never throws, and a
     * failure only means the old invoice stays checkable. See the class docblock for why the rows
     * stay `pending`.
     */
    private function supersedeOlder(Payment $payment, string $apiKey): void
    {
        try {
            $buyerId = $payment->order?->bot_user_id;

            $older = Payment::where('tenant_id', $payment->tenant_id)
                ->where('rail', 'tonpays')
                ->where('status', 'pending')
                ->whereNotNull('external_ref')
                ->whereKeyNot($payment->id)
                ->whereNull('payload->superseded_by')
                ->whereNull('payload->dead_status')
                ->where(function ($q) use ($payment, $buyerId) {
                    $q->where('order_id', $payment->order_id);
                    if ($buyerId && $payment->order?->botUser?->telegram_id) {
                        $q->orWhereHas('order', fn ($o) => $o->where('bot_user_id', $buyerId));
                    }
                })
                ->orderByDesc('id')->limit(10)->get();

            foreach ($older as $stale) {
                $this->retire($stale, $payment, $apiKey);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return bool true when the invoice is cancelled (or was already dead) at TonPays. */
    private function retire(Payment $stale, Payment $by, string $apiKey): bool
    {
        $state = $this->cancelRemote($apiKey, (string) $stale->external_ref);

        // Busy (processing / paid / action required): leave it entirely alone.
        if ($state === 'busy') {
            return false;
        }

        $stale->update(['payload' => array_merge($stale->fresh()?->payload ?? [], ['superseded_by' => $by->id])]);

        if ($state === 'canceled') {
            $stale->fresh()->stampDead('canceled');

            return true;
        }

        return false;   // unreachable: stays checkable, verify() still honours a payment
    }

    /** @return 'canceled'|'busy'|'unknown' */
    private function cancelRemote(string $apiKey, string $invoiceId): string
    {
        try {
            $res = Http::withHeaders(['X-API-Key' => $apiKey])->acceptJson()->timeout(15)
                ->post(self::BASE.'/invoices/'.rawurlencode($invoiceId).'/cancel');
        } catch (Throwable $e) {
            report($e);

            return 'unknown';
        }

        $json = $res->json();
        $status = is_array($json) ? self::str($json['status'] ?? $json['error']['status'] ?? $json['detail']['status'] ?? null) : '';

        if ($res->successful()) {
            return in_array($status, ['canceled', 'cancelled'], true) ? 'canceled' : 'busy';
        }

        if ($res->status() === 409 || $res->status() === 404) {
            return in_array($status, self::DEAD, true) ? 'canceled' : 'busy';
        }

        return 'unknown';
    }

    /** The create-time 409: cancel the open invoice it names when TonPays says that is allowed. */
    private function retireOpenInvoice(mixed $json, Payment $by, string $apiKey): bool
    {
        if (! is_array($json) || $this->errorCode($json) !== 'BUYER_HAS_PENDING_INVOICE') {
            return false;
        }

        $id = '';
        foreach ([$json, $json['error'] ?? null, $json['detail'] ?? null] as $node) {
            if (is_array($node) && self::str($node['invoice_id'] ?? null) !== '') {
                $id = self::str($node['invoice_id']);
                break;
            }
        }

        if ($id === '') {
            return false;
        }

        $local = Payment::where('tenant_id', $by->tenant_id)->where('rail', 'tonpays')->where('external_ref', $id)->whereKeyNot($by->id)->first();

        if ($local) {
            return $this->retire($local, $by, $apiKey);
        }

        return $this->cancelRemote($apiKey, $id) === 'canceled';
    }

    private function errorCode(mixed $json): string
    {
        if (! is_array($json)) {
            return '';
        }

        foreach ([$json['error']['code'] ?? null, $json['code'] ?? null, $json['detail']['code'] ?? null, $json['detail']['error']['code'] ?? null] as $c) {
            if (is_string($c) && $c !== '') {
                return $c;
            }
        }

        return '';
    }

    /** Numeric ids arrive as ints from some JSON encoders; anything non-scalar can never match. */
    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private function apiKey(?Tenant $tenant): string
    {
        return trim((string) ($tenant?->payment_config['tonpays']['api_key'] ?? ''));
    }

    private function errorMessage(mixed $json, int $status): string
    {
        $detail = is_array($json) ? ($json['error']['message'] ?? $json['error']['code'] ?? $json['detail'] ?? null) : null;
        $detail = is_array($detail) ? json_encode($detail, JSON_UNESCAPED_UNICODE) : $detail;

        return Str::limit(trim((string) $detail) !== '' ? (string) $detail : 'HTTP '.$status, 160);
    }

    /**
     * Reachability (/health, no key) and key validity. There is no account endpoint, so the key is
     * probed with a check of an invoice that cannot exist: an invalid key is answered 401, anything
     * else means the key was accepted.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $apiKey = $this->apiKey($tenant);

        try {
            $up = Http::timeout(10)->get('https://tonpays.online/health');
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null,
                'message' => 'سرور به تون‌پی وصل نشد: '.Str::limit($e->getMessage(), 120)];
        }

        if (! $up->successful()) {
            return ['ok' => false, 'reachable' => false, 'key' => null, 'message' => 'تون‌پی پاسخ نداد (کد '.$up->status().').'];
        }

        if ($apiKey === '') {
            return ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'سرویس در دسترس است، اما کلید API ثبت نشده.'];
        }

        try {
            $probe = Http::withHeaders(['X-API-Key' => $apiKey])->acceptJson()->timeout(10)
                ->get(self::BASE.'/invoices/check/TP-0000000000');
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => true, 'key' => null,
                'message' => 'بررسی کلید ناتمام ماند: '.Str::limit($e->getMessage(), 120)];
        }

        if (in_array($probe->status(), [401, 403], true)) {
            return ['ok' => false, 'reachable' => true, 'key' => false, 'message' => 'کلید API پذیرفته نشد (کلید استاندارد لازم است).'];
        }

        if ($probe->status() >= 500) {
            return ['ok' => false, 'reachable' => true, 'key' => null, 'message' => 'پاسخ نامشخص از تون‌پی (کد '.$probe->status().').'];
        }

        return ['ok' => true, 'reachable' => true, 'key' => true, 'message' => 'کلید API پذیرفته شد و سرویس پاسخ می‌دهد.'];
    }
}
