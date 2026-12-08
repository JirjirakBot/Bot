<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasTrackingNumber;
use App\Support\CustomGateways;
use App\Support\Journey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class Payment extends Model
{
    use BelongsToTenant, HasTrackingNumber;

    protected $guarded = [];

    protected $casts = [
        'auto_signals' => 'array',
        'auto_decided_at' => 'datetime',
        'receipt_delivered_at' => 'datetime',
        'payload' => 'array',
        'confirmed_at' => 'datetime',
        'fee_amount' => 'int',
        'surcharge_amount' => 'int',
        'net_amount' => 'int',
        'fx_rate' => 'int',
    ];

    /** Stamp WHICH provider handled a payment the moment it is created, wherever that happens. */
    protected static function booted(): void
    {
        // WHO the rail was, stamped in one place so no payment-creating path can forget it.
        static::creating(fn (self $payment) => self::stampProvider($payment));

        // One structured line per status change, on the transition itself for the reason above: a
        // rail added next year logs its confirmations without anyone remembering to. Ids, rail and
        // amounts only — see Support\Journey for what a line may carry. A query-builder update
        // (`Payment::whereKey()->update()`) fires no model event and is not logged here.
        static::created(fn (self $payment) => $payment->status === 'confirmed' ? self::logStatus($payment, null) : null);
        static::updated(fn (self $payment) => $payment->wasChanged('status')
            ? self::logStatus($payment, (string) $payment->getOriginal('status'))
            : null);
    }

    private static function logStatus(self $payment, ?string $from): void
    {
        $submitted = $payment->submittedAt();
        Journey::event('payment.'.$payment->status, [
            'tenant_id' => (int) $payment->tenant_id,
            'payment_id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id,
            'rail' => (string) $payment->rail,
            'amount' => (int) $payment->amount,
            'expected_amount' => $payment->expected_amount !== null ? (int) $payment->expected_amount : null,
            'from_status' => $from,
            'via' => $payment->payload['approved_via'] ?? null,
            // Filing to confirmation, only when the filing time was actually recorded.
            'seconds' => $payment->status === 'confirmed' && $submitted && $payment->confirmed_at
                ? max(0, $submitted->diffInSeconds($payment->confirmed_at, false))
                : null,
        ]);
    }

    /**
     * When the customer told the shop they had paid: the receipt photo or the TXID was filed.
     *
     * Null when it was never recorded — a wallet or gateway payment has no filing step, and a receipt
     * filed before `payload.receipt_at` existed (2026-12) carries only `created_at`, which is when the
     * INVOICE was drawn. Callers measuring review time must treat null as «unknown», never fall back
     * to `created_at`: an invoice drawn at noon and paid at nine at night is not a nine-hour review.
     */
    public function submittedAt(): ?Carbon
    {
        foreach (['receipt_at', 'txid_at'] as $key) {
            $at = $this->payload[$key] ?? null;
            if (is_string($at) && $at !== '') {
                try {
                    return Carbon::parse($at)->setTimezone(config('app.timezone'));
                } catch (\Throwable) {
                    // A hand-edited payload: no recorded time rather than a crash in a report.
                }
            }
        }

        return null;
    }

    /**
     * WHICH provider handled this payment — the question `rail` cannot answer.
     *
     * ── A column two admin screens read and nothing ever wrote ──────────────────────────────
     *
     * `payments.provider` is a TextColumn on the admin payments table and on the store's own, and
     * it was NULL on all 17,390 rows in this database, because not one of the nine places that
     * create a payment ever set it. Two screens showing an always-empty column is the mild half; the
     * real cost is that «کدام درگاه؟» had no answer at all. A shop that moves from Zarinpal to Zibal
     * cannot tell which of last month's failures belonged to which, and reconciling a provider's
     * settlement report against these rows means reading `payment_config` as it is TODAY and
     * assuming it never changed.
     *
     * Stamped at creation, for the same stated reason: hanging it on the
     * event is the only version a tenth rail cannot miss. At creation rather than at confirmation,
     * because a FAILED gateway payment is exactly the one you want the driver name on.
     *
     * ── What it holds, per rail ─────────────────────────────────────────────────────────────
     *
     * Only where it says something new. `rail` already separates nowpay from the others, so it stamps nothing; `wallet` and `rcredit` are internal and have no
     * provider at all. What is left is the rail whose driver is a per-shop setting (`gateway`) and
     * the one where the shop runs several of its own (`customgw`).
     *
     * Never overwritten: a caller that passed a provider explicitly knows something this does not.
     * Historic rows stay NULL — a value invented now would be a guess about a setting that has
     * since changed, which is the thing this column exists to stop.
     */
    private static function stampProvider(self $payment): void
    {
        if (trim((string) ($payment->provider ?? '')) !== '') {
            return;
        }

        $provider = match ((string) $payment->rail) {
            // Mirrors GatewayProvider::settings(), default included: the driver that will actually
            // be charged is the one that column has to name.
            'gateway' => (string) ($payment->tenant?->payment_config['gateway']['driver'] ?? 'zarinpal'),
            'customgw' => self::customGatewayName($payment),
            default => '',
        };

        $payment->provider = $provider !== '' ? mb_substr($provider, 0, 255) : null;
    }

    /**
     * The name of the seller-run gateway this payment was sent to, if it can be resolved.
     *
     * `payload['gw']` is the gateway's immutable id, NOT its position — CustomGateways explains why
     * — so it is resolved through CustomGateways::find(). A gateway deleted between the invoice and
     * this call resolves to nothing, and nothing is exactly what should be recorded: the id stays on
     * the payload, which is what the verify path reads.
     */
    private static function customGatewayName(self $payment): string
    {
        $id = $payment->payload['gw'] ?? null;
        $tenant = $payment->tenant;

        if ($id === null || $tenant === null) {
            return '';
        }

        $gateway = CustomGateways::find($tenant, (int) $id);

        return $gateway ? (string) ($gateway['name'] ?? '') : '';
    }

    /**
     * Human label for every payment rail — the single source of truth, so a newly added rail
     * can't silently show up as a raw English key (or an em dash) in one surface and a proper
     * name in another. Keep in sync with PaymentManager::forRail().
     *
     * @var array<string, string>
     */
    public const RAIL_LABELS = [
        'wallet' => 'کیف پول',
        'card' => 'کارت‌به‌کارت',
        'gateway' => 'درگاه آنلاین',
        'crypto' => 'ارز دیجیتال',
        'crypto' => 'ارز دیجیتال',
        'nowpay' => 'ارز دیجیتال (NowPayments)',
        'plisio' => 'ارز دیجیتال (Plisio)',
        'hooshpay' => 'درگاه هوش‌پی',
        'tonpays' => 'درگاه تون‌پی',
        'variza' => 'درگاه واریزا',
        'cubepay' => 'درگاه کیوب‌پی',
        'iranpay' => 'درگاه ایران‌پی (تتراپی)',
        'abangateway' => 'درگاه آبان‌گیت‌وی',
        'cubecrypto' => 'ارز دیجیتال (کیوب‌پی)',
        'offlinecrypto' => 'ارز دیجیتال (واریز دستی)',
        'rcredit' => 'اعتبار نمایندگی',
        'customgw' => 'درگاه سفارشی',
        'stars' => 'استارز تلگرام',
    ];

    /**
     * The rails a HUMAN reviews: card-to-card (a receipt photo). Every «what is waiting on a reviewer» count and every «do not purge money under
     * review» guard reads this together with awaitingReview(), so a rail added here is counted and
     * protected everywhere at once.
     *
     * @var list<string>
     */
    public const REVIEWED_RAILS = ['card', 'offlinecrypto'];

    /**
     * The rails where a PROVIDER holds an open invoice the customer can still pay after walking
     * away: the online gateways, the custom gateway, the three crypto providers and Telegram Stars.
     * A pending payment on one of these is money that may yet arrive — with a callback that will
     * look its Payment and Order up by id — so bot:purge leaves such an order alone while the
     * invoice is inside config('purge.provider_window_days'). Wallet, reseller credit and the two
     * human-reviewed rails are not here: nothing external is waiting on them.
     *
     * @var list<string>
     */
    public const OPEN_INVOICE_RAILS = ['gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'stars'];

    /**
     * Pending, with proof filed — a receipt photo or a transaction id. That is a customer who says
     * the money was SENT, so it must be decided, never purged, retired or treated as abandoned.
     */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('status', 'pending')
            ->where(fn (Builder $q) => $q->whereNotNull('receipt_path')->orWhereNotNull('txid'));
    }

    public static function railLabel(?string $rail, string $fallback = '—'): string
    {
        return self::RAIL_LABELS[$rail] ?? $fallback;
    }

    /**
     * Record what this payment was PRICED at, when the price was not in Toman.
     *
     * Called by the rails that quote a foreign figure — NowPayments in dollars, Stars
     * in XTR — at the moment they do the conversion, because that is the only moment both halves are
     * in hand: the foreign amount and the exact rate it was converted at. Recovering either later
     * means re-converting at whatever the rate has since become, which is precisely the drift the
     * columns exist to measure.
     *
     * Idempotent by omission: a re-issued invoice for the same payment simply overwrites the same
     * three fields with the figures that are now true of it.
     */
    public function recordForeignPrice(float $amount, string $currency, int $rate): void
    {
        if ($amount <= 0 || $rate <= 0) {
            return;   // a rail with no usable rate records nothing rather than a misleading zero
        }

        $this->update([
            'foreign_amount' => $amount,
            'foreign_currency' => mb_strtoupper(mb_substr($currency, 0, 8)),
            'fx_rate' => $rate,
        ]);
    }

    /**
     * The provider answered that this invoice is dead (expired / cancelled / failed). The payment stays
     * PENDING — a late payment must still be able to land — but `bot:recover-orders` stops asking.
     */
    public function stampDead(string $status): void
    {
        // Only the rails whose «dead» answer is final; other rails keep being asked as before.
        if (! in_array($this->rail, ['hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'], true)) {
            return;
        }

        $fresh = static::whereKey($this->id)->first();
        if (! $fresh || isset($fresh->payload['dead_status'])) {
            return;
        }

        static::whereKey($this->id)->toBase()->update(['payload' => json_encode(array_merge($fresh->payload ?? [], [
            'dead_status' => $status !== '' ? $status : 'failed',
            'dead_at' => now()->toIso8601String(),
        ]), JSON_UNESCAPED_UNICODE)]);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
