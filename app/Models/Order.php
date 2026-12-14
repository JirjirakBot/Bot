<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasTrackingNumber;
use App\Models\Concerns\StampsMeta;
use App\Support\JsonFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use BelongsToTenant, HasTrackingNumber;
    use StampsMeta;

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
        'refunded_at' => 'datetime',
        'vat_amount' => 'int',
    ];

    protected static function booted(): void
    {
        // The plan a renewed or moved service is on is recorded when the order is applied, and
        // withdrawn when an applied one stops counting (a refund) — see Account::currentPlan().
        static::saved(function (self $order): void {
            if (! in_array($order->type, ['renew', 'migrate'], true) || ! ($order->wasRecentlyCreated || $order->wasChanged('status'))) {
                return;
            }
            if ($order->status === 'active') {
                Account::recordAppliedPlan($order);
            } elseif ($order->getOriginal('status') === 'active') {   // `saved` runs before syncOriginal()
                Account::recordWithdrawnPlan($order);
            }
        });
    }

    /** Order states in which the customer's money has actually been taken. */
    public const PAID_STATES = ['paid', 'provisioning', 'active'];

    /**
     * A SALE — an order a customer actually bought, as opposed to one the system created to
     * fulfil something.
     *
     * The system mints paid, zero-amount orders for its own bookkeeping: bulk service gifts, referral
     * free-days, auto-relocations and free trials all ride
     * the normal provisioning path so they inherit its tested behaviour. They are not sales, and
     * counting them as such produced digests like «فروش امروز: ۳۷ سفارش · درآمد: ۰ تومان» — a
     * number that made the whole report untrustworthy.
     *
     * `amount > 0` is the discriminator: every one of those internal orders is zero-cost by
     * construction, and it stays an indexable comparison rather than a JSON meta probe.
     *
     * Note this also excludes a genuine 100%-discount sale. That is deliberate: it brought in no
     * revenue, so counting it would recreate the same orders-without-money contradiction. Use
     * `paidStates()` instead when you want every order whose money moved, sale or not.
     *
     * ── And it excludes a wallet TOP-UP, for the same reason twice over ─────────────────────
     *
     * A top-up is a paid order with a real amount, so it satisfied every test above — and the money
     * it names is counted a SECOND time when the customer spends that balance, because paying from
     * the wallet writes its own paid order. A customer who charged 200,000 and bought a 200,000 plan
     * was reported as 400,000 of sales, on this screen, in the nightly digest, in every revenue
     * widget and in each campaign link's profit. It is the same 200,000; the shop only ever received
     * it once.
     *
     * The discriminator is `meta['wallet_topup']`, NOT `type='topup'`: buying extra gigabytes or
     * extra days is also written as `type='topup'` (ServiceTopUpScreen) and those are real sales. The
     * `type` test is here only to keep the JSON probe off the rows that cannot be top-ups anyway.
     */
    public function scopeSales(Builder $query): Builder
    {
        return $query->whereIn('status', self::PAID_STATES)
            ->where('amount', '>', 0)
            ->notWalletTopUp()
            ->notResellerStock();
    }

    /**
     * A wallet load, asked WITHOUT a status filter — the mirror of `notWalletTopUp()`.
     *
     * `walletTopUps()` cannot be used to classify a payment's order, because it also filters on
     * PAID_STATES: against a refunded order the whole condition collapses to false and both a
     * `whereHas` and a `whereDoesntHave` on it answer wrongly. That is exactly how a reversed
     * top-up's gateway fee came to be reclassified as a cost of sales.
     */
    public function scopeOnlyWalletTopUp(Builder $query): Builder
    {
        return JsonFlag::isTrue(
            $query->where($query->qualifyColumn('type'), 'topup'),
            $query->qualifyColumn('meta').'->wallet_topup',
        );
    }

    /**
     * Stock a reseller bought from the shop above them, to resell — their COST, not their sale.
     *
     * `ResellerPurchaseService` writes this order into the reseller's OWN tenant at the price they
     * paid, status `paid`, so it read as revenue: a reseller buying ten configs to sell offline had
     * their purchase invoice reported back to them as a sale.
     */
    public function scopeResellerStock(Builder $query): Builder
    {
        return JsonFlag::isTrue($query, $query->qualifyColumn('meta').'->reseller_buy');
    }

    /**
     * The «this is not somebody loading their balance» half of `sales()`, on its own.
     *
     * Needed separately because the refund figure has to apply the same exclusion to orders in a
     * status `sales()` does not accept. Negating `walletTopUps()` there does NOT work and the way it
     * fails is silent: that scope also filters on PAID_STATES, so against a refunded row the inner
     * condition is already false and `NOT(false)` excludes nothing at all.
     */
    public function scopeNotWalletTopUp(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where($q->qualifyColumn('type'), '!=', 'topup')
            ->orWhere(fn (Builder $inner) => JsonFlag::isNotTrue($inner, $inner->qualifyColumn('meta').'->wallet_topup')));
    }

    /** Everything except a reseller's own stock purchase. */
    public function scopeNotResellerStock(Builder $query): Builder
    {
        return JsonFlag::isNotTrue($query, $query->qualifyColumn('meta').'->reseller_buy');
    }

    /**
     * Money the customer handed over to hold as BALANCE, not to buy anything.
     *
     * Columns are qualified because `sales()` is called on joined queries — a join on `bot_users`,
     * which has a `meta` column of its own, would make an unqualified `meta->wallet_topup` resolve
     * to whichever the engine picks first.
     */
    public function scopeWalletTopUps(Builder $query): Builder
    {
        return JsonFlag::isTrue(
            $query->whereIn('status', self::PAID_STATES)->where($query->qualifyColumn('type'), 'topup'),
            $query->qualifyColumn('meta').'->wallet_topup',
        );
    }

    /**
     * Every sale the shop BOOKED in a period, including ones refunded afterwards.
     *
     * ── Why revenue cannot simply drop a refunded order ─────────────────────────────────────
     *
     * `sales()` excludes `refunded`, which is right for «what is live» and wrong for «what did this
     * month earn». A refund is a contra-revenue event with a date of its own, and the statement
     * subtracts it — so a refunded order that had also vanished from the revenue it was subtracted
     * from was being taken off the books TWICE. One refunded 1,000,000 sale reported a net revenue of
     * −1,000,000, and across a month boundary the shop lost the money from شهریور's revenue and again
     * from مهر's refunds.
     *
     * Booking the sale in the month it was made and reversing it in the month it was handed back is
     * both the standard treatment and the only one under which a CLOSED month stays closed: شهریور
     * keeps the sale it made, and the refund lands in مهر where it happened.
     *
     * Deliberately separate from `sales()` rather than a change to it: everything else that asks
     * «did this customer buy» — customer-group moves, first-purchase discounts — means the live
     * question, and a refunded order is not a customer who bought.
     *
     * ── And a sale whose BUILD failed is still a sale ───────────────────────────────────────
     *
     * `failed` is what ProvisionAccountJob leaves when the panel refused: the customer paid, the
     * money is held, and «🔄 تلاش مجدد» finishes the same order once the server is back. It is
     * `provisioning` with an error attached, and leaving it out while `paid` and `provisioning` were
     * in made the books disagree with themselves three ways: its gateway fee was still taken off the
     * margin (the fee is read off the confirmed payment), a later refund flipped it to `refunded` and
     * so pulled it BACK into a month that may already be closed, and a retry that succeeded did the
     * same. Booked from the day it was bought, like every other sale, it is reversed by a refund the
     * day that happens — the one treatment under which none of those moves a closed month.
     *
     * A `failed` row some older refund path marked refunded without moving its status is excluded:
     * that money went back, and there is no refund row for it to be subtracted by.
     */
    public function scopeBooked(Builder $query): Builder
    {
        $meta = $query->qualifyColumn('meta');

        return $query->where(fn (Builder $q) => $q
            ->whereIn($q->qualifyColumn('status'), [...self::PAID_STATES, 'refunded'])
            ->orWhere(fn (Builder $failed) => $failed->where($failed->qualifyColumn('status'), 'failed')
                ->where(fn (Builder $f) => JsonFlag::isNotTrue($f, $meta.'->refunded'))
                ->where(fn (Builder $f) => JsonFlag::isNotTrue($f, $meta.'->ff_refunded'))))
            ->where($query->qualifyColumn('amount'), '>', 0)
            ->notWalletTopUp()
            ->notResellerStock();
    }

    /** Every order whose money moved, including zero-cost fulfilments. */
    public function scopePaidStates(Builder $query): Builder
    {
        return $query->whereIn('status', self::PAID_STATES);
    }

    /**
     * A free service actually HANDED OVER to a customer — a trial, a referral reward.
     *
     * «Zero amount and paid» is not the same question, and reporting it as though it were is what
     * made «🎁 تحویل رایگان (هدیه/تست)» read 36 on a day the shop had given away exactly 2 trials.
     * Three other things also write a zero-amount paid order and none of them is a free delivery:
     *
     *  - `type='topup'` day-extensions. A bulk gift of extra days over 31 existing services is 31
     *    zero-amount top-ups — a real gift, but nothing was DELIVERED and the customer count did
     *    not move. Counted by `freeExtensions()` on its own line instead.
     *  - `type='migrate'`. Moving a service to another server is an operation, not a giveaway.
     *  - `meta['imported']`. An account imported from a panel is a row the shop already had; the
     *    import mints an order to hang it on, and that is bookkeeping, not generosity.
     *
     * So the delivery question is `type='new'` and not imported. It is deliberately about what the
     * seller can recognise: on the day this was reported that is 2, which is the number they had
     * counted by hand.
     */
    public function scopeFreeFulfilments(Builder $query): Builder
    {
        $meta = $query->qualifyColumn('meta');

        $query->whereIn($query->qualifyColumn('status'), self::PAID_STATES)
            ->where($query->qualifyColumn('amount'), '=', 0)
            ->where($query->qualifyColumn('type'), 'new');

        JsonFlag::isNotTrue($query, $meta.'->imported');

        return $query;
    }

    /**
     * Free time or traffic added to a service the customer ALREADY had — gifted days, referral
     * free-days, a grace extension.
     *
     * Split out from `freeFulfilments()` rather than dropped: a bulk gift of days is real activity a
     * seller wants to see, it just is not a delivery and must not be added to one.
     */
    public function scopeFreeExtensions(Builder $query): Builder
    {
        return $query->whereIn('status', self::PAID_STATES)
            ->where('amount', '=', 0)
            ->whereIn($query->qualifyColumn('type'), ['topup', 'renew']);
    }

    /**
     * What a refunded order actually handed back: the whole amount, or — for a pro-rata refund of a
     * half-used service — the part stamped by RefundService. Zero for an order that was not refunded.
     */
    public function refundedAmount(): int
    {
        if ($this->status !== 'refunded') {
            return 0;
        }

        return ($this->meta['refund_partial'] ?? false)
            ? max(0, min((int) $this->amount, (int) ($this->meta['refund_amount'] ?? 0)))
            : max(0, (int) $this->amount);
    }

    /**
     * Money loaded as BALANCE — a wallet top-up, or a reseller's credit top-up — rather than spent.
     *
     * The same discriminator `scopeOnlyWalletTopUp()` reads (`meta.wallet_topup`), plus the credit
     * top-up's own key for a row written before the two shared it. Refunding one of these «to the
     * wallet» is not a refund: the balance it loaded is already there, and a second credit is the
     * customer paying once and holding the money twice.
     */
    public function isBalanceTopUp(): bool
    {
        return (bool) ($this->meta['wallet_topup'] ?? false) || isset($this->meta['reseller_credit']);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * THE payment that settled this order — one definition, because six places decide money on it.
     *
     * ── Why not «the latest confirmed one» ──────────────────────────────────────────────────
     *
     * Every caller used `payments()->where('status','confirmed')->latest('id')->first()`, on the
     * reasoning that a part-paid-then-retried order has several and the last one is the one that
     * worked. That reasoning is about FAILED retries, and a failed retry is `status='failed'` — it
     * was never in this set to begin with.
     *
     * What is actually in this set is imported history: some orders carry more
     * than one CONFIRMED payment, spanning many months, because the bot
     * they were migrated from hung each renewal off the original order. `latest('id')` on those
     * picks a payment up to 441 days younger than the order, and the refund path reads its `rail` to
     * decide where the customer's money goes back to.
     *
     * The first confirmed payment is the one that made the order `paid`; everything after it is
     * something else that happened to be filed here. Measured against `orders.amount` on those 202
     * rows, the first matches 97 times and the last 54 — so this is not merely the tidier definition,
     * it is the more accurate one.
     *
     * For everything the current code creates the two are the SAME row: `approve()` refuses a
     * payment whose order has left `pending`, and the instant rails refuse a second confirmed
     * payment under a row lock, so a native order has exactly one. This is a correction to legacy reads, not a behaviour change to
     * the checkout.
     *
     * @param  bool  $lock  take a row lock, for callers inside the transaction that moves the money
     */
    public function settlingPayment(bool $lock = false): ?Payment
    {
        $query = $this->payments()
            ->where('tenant_id', $this->tenant_id)
            ->where('status', 'confirmed')
            ->oldest('id');

        return $lock ? $query->lockForUpdate()->first() : $query->first();
    }

    /**
     * How many confirmed payments this order carries, when that is more than one.
     *
     * Zero means «the ordinary case, nothing to say». Anything else is an order whose settlement is
     * genuinely ambiguous, and the refund and reversal paths record it rather than deciding quietly:
     * a refund choosing between two of ONE customer's rails is recorded rather than decided quietly.
     */
    public function settlementCandidates(): int
    {
        $count = (int) $this->payments()
            ->where('tenant_id', $this->tenant_id)
            ->where('status', 'confirmed')
            ->count();

        return $count > 1 ? $count : 0;
    }

    public function abandonedCheckout(): HasOne
    {
        return $this->hasOne(AbandonedCheckout::class);
    }

    public function account(): HasOne
    {
        return $this->hasOne(Account::class);
    }

    /** The satisfaction question asked about this order — the trial survey. */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Which SERVER this order is for, or null when it is not for one.
     *
     * The chosen location is the answer whenever there is one — the buy flow picks a panel first and
     * then a sellable location on it, so the location names the server the customer chose. A renewal
     * that was written before the location was recorded still has its account, and an account is
     * always on a panel; asking the account second rather than first keeps a service that has been
     * MOVED between panels honest, because a migration rewrites the account and not the old order.
     *
     * Null means «no server involved»: a wallet top-up, or a config handed out from the ready-made
     * pool, which belongs to no panel at all.
     */
    public function panelId(): ?int
    {
        $locationId = (int) ($this->meta['location_id'] ?? 0);
        if ($locationId > 0) {
            $panelId = (int) Location::whereKey($locationId)->value('panel_id');
            if ($panelId > 0) {
                return $panelId;
            }
        }

        $accountId = (int) ($this->meta['account_id'] ?? 0);
        $account = $accountId > 0 ? Account::find($accountId) : $this->account;

        return $account?->panel_id ? (int) $account->panel_id : null;
    }

    /**
     * The same question as `panelId()`, asked about a whole page of orders at once.
     *
     * Attributing a month's revenue to the servers that earned it means asking this of every sale in
     * the period, and `panelId()` costs up to two queries per order — three thousand sales became six
     * thousand round trips, which is the shape of report that works in testing and times out on the
     * shop that actually needed it.
     *
     * The PRECEDENCE is deliberately not restated here: it is the same rule, expressed once as a
     * chosen location beating a provisioned account, and a copy that drifted would attribute revenue
     * to the wrong server on exactly the orders that are hardest to check — the migrated ones.
     *
     * An order with two accounts (nothing writes that today; each order gets one
     * order) resolves to whichever the database returns last. Named here rather than guarded against,
     * because inventing a rule for a case that does not occur is how a wrong rule gets shipped.
     *
     * @param  iterable<self>  $orders
     * @return array<int, int|null> order id => panel id, or null for «no server involved»
     */
    public static function panelIds(iterable $orders): array
    {
        $orders = collect($orders);

        if ($orders->isEmpty()) {
            return [];
        }

        $locationIds = $orders->map(fn (self $o) => (int) ($o->meta['location_id'] ?? 0))->filter()->unique();
        $accountIds = $orders->map(fn (self $o) => (int) ($o->meta['account_id'] ?? 0))->filter()->unique();

        $panelByLocation = $locationIds->isEmpty()
            ? collect()
            : Location::whereIn('id', $locationIds)->pluck('panel_id', 'id');

        $panelByAccount = $accountIds->isEmpty()
            ? collect()
            : Account::whereIn('id', $accountIds)->pluck('panel_id', 'id');

        // The fallback leg — an order whose meta names no account, resolved through the account that
        // points BACK at it. One query for the page rather than one lazy relation load per order.
        $panelByOrder = Account::whereIn('order_id', $orders->map(fn (self $o) => $o->getKey()))
            ->pluck('panel_id', 'order_id');

        return $orders->mapWithKeys(function (self $order) use ($panelByLocation, $panelByAccount, $panelByOrder) {
            $locationId = (int) ($order->meta['location_id'] ?? 0);
            $fromLocation = (int) ($panelByLocation[$locationId] ?? 0);
            if ($fromLocation > 0) {
                return [$order->id => $fromLocation];
            }

            $accountId = (int) ($order->meta['account_id'] ?? 0);
            $fromAccount = $accountId > 0
                ? (int) ($panelByAccount[$accountId] ?? 0)
                : (int) ($panelByOrder[$order->id] ?? 0);

            return [$order->id => $fromAccount > 0 ? $fromAccount : null];
        })->all();
    }
}
