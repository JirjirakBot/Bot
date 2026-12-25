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
use App\Support\Num;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Crypto via Plisio — rail "plisio". Per-tenant secret key lives in tenant.payment_config['plisio'];
 * the Toman price is converted to USD at the shop's own rate, or the market one when it set none.
 *
 * ── One credential, and why that is the whole shape of this rail ─────────────────────────────
 *
 * Plisio signs its callback with the SAME key that authenticates the API — the «Secret key» from
 * the shop's API settings. There is therefore no NowPayments-style split where a seller can have a
 * working checkout and an unverifiable webhook: a shop that can issue an invoice at all can always
 * have its callbacks authenticated. That is the reason this rail asks for one field where the other
 * crypto rails ask for two or three.
 *
 * ── What is trusted, and what is not ─────────────────────────────────────────────────────────
 *
 * The callback arrives at a PUBLIC url with sequential payment ids on it, so the body is worth
 * nothing on its face. Two independent things have to hold before an order is marked paid:
 *
 *  1. `verify_hash` — HMAC-SHA1 over the key-sorted, PHP-serialized POST, keyed by the secret.
 *     Recomputed here from the body EXACTLY as it arrived (see rawCallbacks() for why that is
 *     fiddly), compared with hash_equals.
 *  2. `order_number` — the value we sent at invoice time, which is this payment's own id. Without
 *     it a genuine, correctly-signed callback for the attacker's own one-dollar order could be
 *     replayed at somebody else's payment and confirm it.
 *
 * When the signature cannot be reproduced — a body shape we did not anticipate, an intermediary
 * that re-encoded it — the rail does not fall back to trusting it. It falls back to ASKING Plisio
 * over our own authenticated call, where the attacker controls nothing, and binds the answer with
 * the same order_number rule. That path is also what makes this rail reconcilable from
 * `bot:recover-orders`, which runs with no inbound request at all.
 */
class PlisioProvider implements PaymentProvider
{
    public const BASE = 'https://api.plisio.net/api/v1';

    /**
     * Invoices that will never be paid: an error on Plisio's side or the chain's, and an invoice
     * nobody sent anything to within ten hours.
     *
     * `cancelled duplicate` is NOT here, and that omission is the point — see verdict().
     *
     * @var list<string>
     */
    private const DEAD = ['error', 'cancelled'];

    public function rail(): string
    {
        return 'plisio';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        $apiKey = $this->apiKey($payment->tenant);

        if ($apiKey === '') {
            throw new RuntimeException('Plisio is not configured for this shop.');
        }

        $query = [
            'api_key' => $apiKey,
            // Plisio requires this to be unique per shop, and enforces it — a repeat is an error
            // rather than a second invoice. The payment id is unique across the whole install, so
            // it satisfies that by construction, and it is the value the callback has to carry back
            // for us to know which sale it is talking about.
            'order_number' => (string) $payment->id,
            'order_name' => $this->orderName($payment),
            'source_currency' => 'USD',
            'source_amount' => $this->amountUsd($payment),
            'callback_url' => PublicUrl::paymentCallback('plisio', $payment->id),
        ];

        // The «To the site» button on Plisio's own invoice page. A customer who has just paid is
        // standing in a browser looking at a page that is not the bot, and without these two the
        // only way back is for them to remember which chat they came from.
        if ($botUsername = trim((string) $payment->tenant?->bot_username)) {
            $query['success_invoice_url'] = "https://t.me/{$botUsername}";
            $query['fail_invoice_url'] = "https://t.me/{$botUsername}";
        }

        // How long the quoted crypto amount stands. Left to Plisio's own default when the shop has
        // not said, because the sensible value depends on the coin's confirmation time and Plisio
        // knows that and we do not.
        if (($expire = (int) ($payment->tenant?->payment_config['plisio']['expire_min'] ?? 0)) > 0) {
            $query['expire_min'] = $expire;
        }

        // Deliberately NOT sending allowed_psys_cids. Which coins a shop accepts is already a
        // setting in its own Plisio dashboard, and Plisio picks from those when we say nothing. A
        // second list here could only ever disagree with the first, and the way it would fail is an
        // invoice that cannot be created at all for a coin the seller believes they accept.
        try {
            $response = Http::acceptJson()->timeout(20)->get(self::BASE.'/invoices/new', $query);
        } catch (Throwable $e) {
            // Never rethrow this one as it came. Plisio authenticates by QUERY PARAMETER, and
            // Guzzle's connection errors quote the whole request URI — «cURL error 28: … for
            // https://api.plisio.net/api/v1/invoices/new?api_key=THE_REAL_KEY&order_number=7». The
            // caller reports whatever it catches, so one Plisio outage would write every affected
            // tenant's secret key into the log file and the error tracker in cleartext.
            throw new RuntimeException('Plisio request failed: '.$this->redact($e->getMessage(), $apiKey));
        }

        $data = $response->json('data');
        $url = is_array($data) ? ($data['invoice_url'] ?? null) : null;

        if ($response->json('status') !== 'success' || ! $url) {
            $message = $this->errorMessage($response->json());
            if (str_contains(strtolower($message), 'amount') && InvoiceRefused::isBelowMinimum($message)) {
                throw InvoiceRefused::belowMinimum('Plisio', $message);
            }
            throw new RuntimeException('Plisio request failed: '.$message);
        }

        // Everything Plisio said, minus the one field that is a blob. A white-label shop's invoice
        // response carries `qr_code` as a base64 PNG — tens of kilobytes, on every payment row, of
        // something nothing ever reads back: the pay URL is what we hand the customer, and the QR on
        // Plisio's own page is the one they scan. Kept out of the column rather than out of the
        // response, so the rest of the reply is still there when somebody is debugging a sale.
        $stored = $response->json();
        unset($stored['data']['qr_code']);

        $payment->update([
            'external_ref' => (string) ($data['txn_id'] ?? ''),
            'payload' => $stored,
        ]);

        return new InvoiceData(amount: (int) $payment->amount, currency: 'USD', payUrl: $url);
    }

    /**
     * A pure query — persisting the confirmation belongs to PaymentReviewService::approve(), so an
     * online payment lands the same audit entry, the same buyer notification and the same
     * fulfilment an admin's manual approval does.
     */
    public function verify(Payment $payment): PaymentResult
    {
        // Plisio sends a callback at every status change and retries the ones it cannot deliver, so
        // a repeat is routine. Answer from our own record rather than paying for another round trip.
        if ($payment->status === 'confirmed') {
            return new PaymentResult('confirmed', $payment->external_ref, (int) $payment->amount);
        }

        $apiKey = $this->apiKey($payment->tenant);

        if ($apiKey === '') {
            return new PaymentResult('pending');
        }

        $bodies = $this->rawCallbacks();

        foreach ($bodies as $body) {
            if ($this->signed($body, $apiKey)) {
                return $this->verdict(
                    $payment,
                    self::text($body, 'status'),
                    self::text($body, 'order_number'),
                    self::text($body, 'txn_id'),
                    (float) self::text($body, 'amount'),
                    (float) self::text($body, 'invoice_total_sum'),
                    self::figure($body, 'pending_amount'),
                    $body,
                );
            }
        }

        // Either there was no usable signature, or it did not reproduce. Neither is a reason to
        // trust the body and neither is a reason to give up on the sale: go and ask.
        return $this->confirmByAsking($payment, $bodies[0] ?? []);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        // Unused — the controller loads the payment and calls verify(), which authenticates the
        // callback. Kept because the contract declares it.
        return new PaymentResult('pending', raw: $payload);
    }

    /**
     * Ask Plisio what really happened, over our own authenticated call.
     *
     * Used for two quite different situations that want the same answer: a callback whose signature
     * we could not reproduce, and no callback at all — which is how `bot:recover-orders` finds the
     * sales whose webhook never arrived. In both cases the only thing taken from the (untrusted)
     * body is WHICH transaction to ask about, and even that is bounded to a safe id shape so it
     * cannot become a different endpoint. Everything acted on comes from the reply, and the reply is
     * checked back against our own record via order_number.
     *
     * @param  array<string,mixed>  $hint  the unauthenticated callback body, if there was one
     */
    private function confirmByAsking(Payment $payment, array $hint): PaymentResult
    {
        // The body's txn_id first, because of currency switching: when a customer changes coin on
        // the Plisio page a NEW invoice is created for the same order, and it is that one which
        // gets paid. Our stored ref is the invoice they abandoned.
        $id = $this->safeTxnId(self::text($hint, 'txn_id')) ?? $this->safeTxnId((string) $payment->external_ref);

        if ($id === null) {
            return new PaymentResult('pending', raw: $hint);
        }

        $apiKey = $this->apiKey($payment->tenant);

        try {
            $res = Http::acceptJson()->timeout(15)->get(self::BASE.'/operations/'.$id, ['api_key' => $apiKey]);
        } catch (Throwable $e) {
            // Reported redacted, for the reason createInvoice() spells out: the key rides in the
            // query string and Guzzle puts the URI in the message.
            report(new RuntimeException('Plisio lookup failed: '.$this->redact($e->getMessage(), $apiKey)));

            return new PaymentResult('pending', raw: $hint);
        }

        $data = $res->successful() ? $res->json('data') : null;

        if (! is_array($data)) {
            return new PaymentResult('pending', raw: $hint);
        }

        // On this endpoint the order number is nested under the invoice's own parameters, and the
        // paid/outstanding pair is `amount` against `pending_sum` — Plisio's `sum` is invoice plus
        // commission, which is not what the customer was asked to send when the SHOP pays the fee,
        // so it is not usable as the figure to cover.
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];

        return $this->verdict(
            $payment,
            self::text($data, 'status'),
            self::text($params, 'order_number'),
            self::text($data, 'id') ?: $id,
            (float) self::text($data, 'amount'),
            0.0,
            self::figure($data, 'pending_sum'),
            $data,
        );
    }

    /**
     * The one reading of a Plisio invoice, whichever way it was authenticated.
     *
     * Shared so the signed route and the asked route cannot drift into disagreeing about what
     * «paid» means. A hole that opens only for shops whose callbacks happen to verify — or only for
     * the ones whose callbacks happen not to — is the worst kind, because nobody would look for it.
     *
     * @param  string  $orderNumber  what the reply says this is a payment FOR
     * @param  float  $received  coins actually credited
     * @param  float  $due  what the customer was asked to send, 0 when the reply does not say
     * @param  float|null  $outstanding  what Plisio still expects, null when the reply does not say
     * @param  array<string,mixed>  $raw
     */
    private function verdict(
        Payment $payment,
        string $status,
        string $orderNumber,
        string $txnId,
        float $received,
        float $due,
        ?float $outstanding,
        array $raw,
    ): PaymentResult {
        // The binding, and the reason a public callback endpoint is safe. A correctly-signed
        // callback is proof that PLISIO sent it — not proof of which sale it is about, and a shop's
        // own signing key signs its attacker's one-dollar order just as faithfully as this one.
        //
        // Bound on order_number ALONE, deliberately. txn_id looks like the tighter check and is the
        // wrong one: switching coin on the Plisio invoice page creates a new transaction under the
        // same order number, so requiring the id we stored at invoice time would reject the very
        // callback that says the customer paid.
        if ($orderNumber === '' || $orderNumber !== (string) $payment->id) {
            return new PaymentResult('pending', raw: $raw);
        }

        $status = strtolower(trim($status));

        // Two questions about the money, deliberately answered from different fields.
        //
        // `pending_amount` / `pending_sum` is the one Plisio states plainly — «the remaining amount
        // to be paid» — and it means nothing else. The `amount` against `invoice_total_sum`
        // comparison is arithmetic WE are doing on two figures whose exact accounting (gross or net
        // of Plisio's commission, and who pays it) is not spelled out anywhere.
        //
        // So the plain field guards the status Plisio has already adjudicated, and the arithmetic is
        // reserved for the statuses it has not. Applying the arithmetic to `completed` as well was
        // the tempting version and the dangerous one: if those two figures ever differ by the
        // commission, every single sale on this rail hangs at «pending» — silently, for every shop,
        // with the money in the seller's Plisio balance and the customer waiting. A guard whose
        // failure mode is «nothing works and nothing says why» has to be the one that cannot
        // misfire.
        $nothingOutstanding = $outstanding === null || $outstanding <= 1e-8;
        $shownCovered = $received > 0
            && (($outstanding !== null && $outstanding <= 1e-8) || ($due > 0 && $received + 1e-8 >= $due));
        // «We can SEE it is short» — which is not the same as «we could not see that it is covered».
        // The asked route never learns what the invoice cost (Plisio's `sum` is invoice plus
        // commission, so it is not the figure the customer was asked for), so on that route the only
        // shortfall evidence is `pending_sum`. Without this distinction an absent `pending_sum` made
        // every asked-about expired invoice read as a failure — telling a buyer who had paid in full,
        // late, that their payment was incomplete, while the very same body arriving over a
        // reproducible signature confirmed the sale. That is precisely the signed-versus-asked drift
        // this method exists to prevent.
        $shownShort = ($outstanding !== null && $outstanding > 1e-8)
            || ($due > 0 && $received + 1e-8 < $due);

        if ($status === 'completed') {
            // Paid in full, says Plisio — over a signature only this shop's key could produce, about
            // an order number only this sale carries. A reply that says that AND still reports
            // something outstanding is contradicting itself, and a contradiction is not something to
            // act on either way.
            return $nothingOutstanding
                ? new PaymentResult('confirmed', $txnId ?: $payment->external_ref, (int) $payment->amount, $raw)
                : new PaymentResult('pending', raw: $raw);
        }

        if ($status === 'mismatch' || $status === 'expired') {
            // Here Plisio has NOT said the invoice is settled, so coverage has to be shown rather
            // than assumed — an absent figure is not a pass.
            if ($shownCovered) {
                $excess = $due > 0 ? (int) floor(RailSurcharge::baseOf($payment) * ($received - $due) / $due) : 0;

                return new PaymentResult('confirmed', $txnId ?: $payment->external_ref, (int) $payment->amount, $raw,
                    excess: $excess >= NowPaymentsProvider::MIN_EXCESS_TOMAN ? $excess : null);
            }

            // Telling the buyer takes BOTH: they actually sent something, and what arrived is
            // demonstrably less than the invoice. Either one alone gets somebody the wrong message.
            //
            //  • Short without «they sent something» is an expired invoice nobody paid — an
            //    abandoned checkout, where «your payment did not complete» is about a payment that
            //    was never made.
            //  • «They sent something» without a shown shortfall is the late-but-full payment, or
            //    simply a reply that does not price the invoice. Silence is the honest answer;
            //    accusing a buyer who paid in full is both wrong and unanswerable.
            //
            // …and the coins themselves are in the shop's Plisio balance: they go to the customer's wallet, in
            // proportion to the invoice, instead of a «not completed» message about money that did leave them.
            $asked = $due > 0 ? $due : $received + max(0.0, (float) $outstanding);

            return $received > 0 && $shownShort && $asked > $received
                ? new PaymentResult('underpaid', $txnId ?: $payment->external_ref, (int) floor(RailSurcharge::baseOf($payment) * $received / $asked), $raw)
                : new PaymentResult('pending', raw: $raw);
        }

        // The first invoice, retired because the customer chose a different coin. A new transaction
        // under this same order number is where the money is going, and it will report for itself.
        // Reading this as a failure would tell a buyer their payment did not go through at the exact
        // moment they are in the middle of making it.
        if ($status === 'cancelled duplicate') {
            return new PaymentResult('pending', raw: $raw);
        }

        if (in_array($status, self::DEAD, true)) {
            return new PaymentResult('failed', raw: $raw);
        }

        // new · pending · pending internal — the normal majority of callbacks, and all of them mean
        // «not yet».
        return new PaymentResult('pending', raw: $raw);
    }

    /**
     * Plisio's signature over the callback, recomputed.
     *
     * The rule is Plisio's, published as PHP: drop verify_hash, key-sort what is left, stringify
     * expire_utc, HTML-decode tx_urls, serialize(), HMAC-SHA1 with the secret key. It is reproduced
     * rather than imported because the one dependency it has — PHP's own serialize() — is the thing
     * that makes it exact and the thing that makes it brittle.
     *
     * @param  array<string,mixed>  $body
     */
    private function signed(array $body, string $apiKey): bool
    {
        $hash = $body['verify_hash'] ?? null;

        if (! is_string($hash) || $hash === '') {
            return false;
        }

        unset($body['verify_hash']);
        ksort($body);

        if (isset($body['expire_utc']) && is_scalar($body['expire_utc'])) {
            $body['expire_utc'] = (string) $body['expire_utc'];
        }

        if (isset($body['tx_urls']) && is_string($body['tx_urls'])) {
            $body['tx_urls'] = html_entity_decode($body['tx_urls']);
        }

        return hash_equals(hash_hmac('sha1', serialize($body), $apiKey), $hash);
    }

    /**
     * The callback body, in every shape it might faithfully have.
     *
     * A serialize()-based signature is exact about types and about empty strings, so the array fed
     * to it has to be the one Plisio hashed — and this app has two ways of losing that:
     *
     *  • The framework's global middleware trims strings and turns the empty ones into null. An
     *    absent `comment` hashed as `s:0:""` on Plisio's side would be `N;` on ours, and the
     *    signature would never reproduce — for every shop, for ever, with no error anywhere.
     *  • Plisio posts form fields, and PHP does not expose a raw body for multipart at all, so
     *    re-parsing the raw input is the faithful route only when there IS one.
     *
     * So both readings are offered, most faithful first, and the caller accepts whichever one
     * verifies. Getting this wrong is not a visible bug, it is a rail that quietly never confirms —
     * which is exactly why it is worth two attempts instead of one assumption.
     *
     * @return list<array<string,mixed>>
     */
    private function rawCallbacks(): array
    {
        $request = request();
        $candidates = [];

        $raw = (string) $request->getContent();
        $contentType = strtolower((string) $request->header('content-type'));

        if ($raw !== '' && str_contains($contentType, 'json')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $candidates[] = $decoded;
            }
        } elseif ($raw !== '') {
            parse_str($raw, $parsed);
            if ($parsed !== []) {
                $candidates[] = $parsed;
            }
        }

        // Laravel's own reading, with the middleware's null-for-empty-string undone.
        $post = $request->request->all();
        if ($post !== []) {
            $candidates[] = array_map(fn ($v) => $v === null ? '' : $v, $post);
        }

        return $candidates;
    }

    /**
     * One field of an untrusted body, as a string — and never a crash.
     *
     * Every value here arrives from a form-encoded POST on a public url, where `verify_hash[]=a`
     * makes that key an ARRAY. `(string)` on an array is a PHP warning, this application turns
     * warnings into exceptions, and PaymentCallbackController calls verify() OUTSIDE its try/catch —
     * so one malformed field was a 500 that anybody holding a payment id could fire at will. No
     * money was reachable, but it broke the «a webhook always gets a 2xx» rule this rail is built on
     * and spent the payment's whole rate-limit budget on the way.
     *
     * A non-scalar reads as absent, which is the honest answer: there is no field there to use.
     *
     * @param  array<string,mixed>  $body
     */
    private static function text(array $body, string $key): string
    {
        $value = $body[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The same, for a figure that means something different when it is absent.
     *
     * Null is «Plisio did not tell us», which the verdict treats as «cannot tell» rather than as
     * zero — a missing «still owed» must never read as «nothing owed».
     *
     * @param  array<string,mixed>  $body
     */
    private static function figure(array $body, string $key): ?float
    {
        $value = $body[$key] ?? null;

        return is_scalar($value) ? (float) $value : null;
    }

    /**
     * A transaction id we are willing to put in a URL.
     *
     * The id in a callback body is attacker-controlled on the route that has not authenticated it
     * yet, and it is about to become a path segment on an authenticated endpoint. Plisio's ids are
     * 24 hex characters; the shape allowed here is a little wider so a change of format is not an
     * outage, and narrow enough that «../../balances» is not an id.
     */
    private function safeTxnId(string $id): ?string
    {
        $id = trim($id);

        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) ? $id : null;
    }

    /**
     * Answer «is this actually going to work» before a customer is the one who finds out.
     *
     * ── One question to Plisio, not two, and why the obvious split does not work ─────────────
     *
     * A seller needs to know WHICH half is broken: a server that cannot reach Plisio and a mistyped
     * key both present as «payment failed» at checkout and have nothing to do with each other. The
     * natural way to separate them is a keyless endpoint for reachability and an authenticated one
     * for the key.
     *
     * Plisio has no keyless endpoint. `/currencies/{fiat}` is documented as a guest call and Plisio's
     * own PHP SDK calls it one — and the live API answers it 401 without an api_key. Used as the
     * reachability probe it therefore failed ALWAYS, so this screen told every correctly-configured
     * shop that Plisio was not answering, and never got as far as testing the key. Measured against
     * the real API, not assumed: `GET /api/v1/currencies/USD` → «Unauthorized … code 101».
     *
     * The split survives anyway, because reachability was never a question about a particular URL.
     * An HTTP reply of ANY status — 401 included — proves this server got to Plisio and back. Only a
     * connection error or a timeout means it did not.
     *
     * @return array{ok:bool, reachable:bool, key:?bool, message:string}
     */
    public function health(Tenant $tenant): array
    {
        $apiKey = $this->apiKey($tenant);

        try {
            $res = Http::acceptJson()->timeout(10)
                ->get(self::BASE.'/shops', $apiKey === '' ? [] : ['api_key' => $apiKey]);
        } catch (Throwable $e) {
            return ['ok' => false, 'reachable' => false, 'key' => null,
                'message' => 'سرور به Plisio وصل نشد: '.Str::limit($this->redact($e->getMessage(), $apiKey), 120)];
        }

        if ($apiKey === '') {
            return ['ok' => false, 'reachable' => true, 'key' => null,
                'message' => 'سرویس در دسترس است، اما کلید مخفی (Secret key) ثبت نشده.'];
        }

        if (in_array($res->status(), [401, 403], true)) {
            return ['ok' => false, 'reachable' => true, 'key' => false,
                'message' => 'کلید پذیرفته نشد — مقدار «Secret key» را از صفحهٔ API » Api settings پنل Plisio کپی کنید.'];
        }

        if (! $res->successful() || $res->json('status') !== 'success') {
            return ['ok' => false, 'reachable' => true, 'key' => null,
                'message' => 'پاسخ نامشخص از Plisio (کد '.$res->status().'): '
                    .Str::limit($this->errorMessage($res->json()), 120)];
        }

        // The shop's own name, because a valid key is not the same as the RIGHT key: a seller with
        // two Plisio shops has no other way to see which one this bot is about to bank into.
        $shop = trim((string) $res->json('data.name'));
        $named = $shop === '' ? '' : ' — فروشگاه «'.$shop.'»';

        // A second question the key cannot answer. When an invoice does not name a coin, Plisio picks
        // one from the shop's OWN enabled list — so a shop with none enabled has a perfectly valid
        // key and a checkout that fails for every customer, which is exactly the kind of thing this
        // button exists to find before a customer does.
        $coins = $this->enabledCoins($apiKey);

        if ($coins === 0) {
            return ['ok' => false, 'reachable' => true, 'key' => true,
                'message' => 'کلید معتبر است'.$named.'، اما هیچ ارز دیجیتالی در پنل Plisio فعال نیست'
                    .' — تا حداقل یکی را روشن نکنید، فاکتور ساخته نمی‌شود.'];
        }

        return ['ok' => true, 'reachable' => true, 'key' => true,
            'message' => 'کلید معتبر است'.$named
                .($coins === null ? '.' : ' با '.Num::persian($coins).' ارز فعال.')];
    }

    /**
     * How many cryptocurrencies this shop actually accepts, or null when Plisio would not say.
     *
     * Null and zero are deliberately different: «we could not check» must not be reported as «you
     * have none enabled», which would send a seller to fix a setting that was never wrong.
     */
    private function enabledCoins(string $apiKey): ?int
    {
        try {
            $res = Http::acceptJson()->timeout(10)->get(self::BASE.'/currencies/USD', ['api_key' => $apiKey]);
        } catch (Throwable $e) {
            return null;
        }

        $rows = $res->successful() ? $res->json('data') : null;

        if (! is_array($rows)) {
            return null;
        }

        return count(array_filter($rows, fn ($c) => is_array($c) && ! ((int) ($c['hidden'] ?? 0))));
    }

    /**
     * Plisio's own words for why it refused, dug out of the two shapes it uses.
     *
     * `data.message` is sometimes a sentence and sometimes a JSON blob of per-field errors, and a
     * seller staring at «Plisio request failed: unknown error» has been told nothing at all — the
     * usual cause is an amount below the coin's minimum, which is fixable in ten seconds once said.
     */
    private function errorMessage(mixed $payload): string
    {
        $message = is_array($payload) ? ($payload['data']['message'] ?? $payload['message'] ?? null) : null;

        if (is_array($message)) {
            return implode(' · ', array_map('strval', $message));
        }

        if (! is_string($message) || trim($message) === '') {
            return 'unknown error';
        }

        // «Missing required attribute: {"name":"order_number"}» and friends.
        $decoded = json_decode($message, true);

        return is_array($decoded) ? implode(' · ', array_map('strval', $decoded)) : $message;
    }

    /**
     * The shop's key taken back out of a message that was never meant to carry it.
     *
     * Belt and braces: the exact value is removed wherever it appears, and any surviving `api_key=…`
     * in a URL is blanked too, so a key that reached the string some other way (a redirect target, a
     * differently-worded driver error) does not slip through on a technicality.
     */
    private function redact(string $message, string $apiKey): string
    {
        if ($apiKey !== '') {
            $message = str_replace($apiKey, '***', $message);
        }

        return (string) preg_replace('/api_key=[^&\s]*/i', 'api_key=***', $message);
    }

    /** What the seller sees beside the invoice in their Plisio dashboard. */
    private function orderName(Payment $payment): string
    {
        $shop = trim((string) ($payment->tenant?->name ?? '')) ?: 'Shop';

        return Str::limit($shop, 40, '').' #'.$payment->id;
    }

    /**
     * The shop's own key, and only ever the shop's own.
     *
     * There is deliberately no server-wide fallback (see config/services.php): when an install hosts reseller sub-bots, a rail that quietly works without the seller configuring it is a rail
     * that takes their customers' money into somebody else's account.
     */
    private function apiKey(?Tenant $tenant): string
    {
        return trim((string) ($tenant?->payment_config['plisio']['api_key'] ?? ''));
    }

    private function amountUsd(Payment $payment): string
    {
        // The shop's own figure if it typed one, else the free-market price bot:fetch-rate keeps
        // current — the same precedence the other two crypto rails use, for the same reason: nobody
        // retypes a number twice an hour, so a rate set on setup day prices every later sale against
        // a market that has moved.
        $rate = (float) app(ExchangeRate::class)->plisioUsdFor($payment->tenant);
        if ($rate <= 0) {
            throw new RuntimeException('Plisio: no dollar rate to price this invoice with');
        }
        $foreign = round($payment->amount / $rate, 2);

        // Kept on the payment, not only in the request we are about to send: the accounting layer
        // needs the foreign figure AND the rate it was struck at to tell «the coin moved» apart from
        // «we sold more», and after this line the rate is gone.
        $payment->recordForeignPrice($foreign, 'USD', (int) $rate);

        return number_format($foreign, 2, '.', '');
    }
}
