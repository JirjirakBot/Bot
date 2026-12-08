<?php

namespace App\Support;

use App\Accounting\Money;
use App\Accounting\Period;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\JourneyEvent;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * «از انتخاب سرویس تا اتصال» — one shop's purchase journey over a window of Tehran days.
 *
 * Every figure is read from the row that owns the fact (see the journey_events migration): the
 * report adds no store of its own except the two steps nothing else records. Each section carries
 * its own definition in DEFINITIONS, and a figure whose denominator is not available is returned as
 * null with the reason, never as a rate made from two unrelated counts.
 *
 * ── Windows ─────────────────────────────────────────────────────────────────────────────────
 *
 * `days` whole Tehran days ending today: from 00:00 of the first day, to now. Timestamps are stored
 * in the app's timezone (Asia/Tehran), so the boundaries are plain comparisons. A SALE belongs to
 * the window its payment was CONFIRMED in — not the day its invoice was drawn, which is what the
 * older dashboards use — because «paid this week» is the question this report answers.
 *
 * Tenant-scoped throughout: every query names the tenant, and nothing reads another shop's rows.
 */
final class PurchaseJourneyReport
{
    /** Orders whose fulfilment is older than this and not done are «waiting», not «in progress». */
    public const WAITING_MINUTES = 30;

    public const DEFINITIONS = [
        'window' => 'Whole Asia/Tehran days ending today: 00:00 of the first day up to the moment of the report.',
        'sale' => 'An order with amount > 0 that is not a wallet top-up and not a reseller\'s stock purchase. Its date is the confirmation time of the payment that settled it (payments.confirmed_at).',
        'first_paid_purchase' => 'A customer\'s earliest sale ever (refunded ones included — the customer still bought). Counted in the window when that earliest confirmation falls inside it. Trials, free services and wallet top-ups never count.',
        'repeat_purchase' => 'A sale in the window by a customer whose first paid purchase was earlier.',
        'funnel' => 'A cohort: customers who opened the purchase flow in the window (bot or mini app). Each later step counts cohort members who reached it on or after the window start, up to now. Customers who reached an invoice without opening the flow (e.g. a plan link) are outside the cohort. Before journey tracking was deployed the cohort is empty, and `complete` says so.',
        'payment_submitted' => 'The customer took a payment step on a purchase invoice: a receipt or TXID filed, or a payment confirmed (wallet and gateway payments have no separate filing step).',
        'review_latency' => 'Receipt/TXID filed (payload.receipt_at / txid_at) to payments.confirmed_at, for card and crypto receipts confirmed in the window. Receipts filed before filing times were recorded are excluded and counted in `untimed`.',
        'fulfilment_latency' => 'Payment confirmation to delivery: the account row for a panel service, or service_orders.delivered_at for a hand-delivered product. Sales confirmed in the window and delivered.',
        'awaiting_fulfilment' => 'Right now: paid orders older than 30 minutes with no service yet. Seller-delivered products waiting in the delivery queue are counted separately — that wait is the queue\'s, not a failure.',
        'panel_saw_connection' => 'New panel services delivered in the window whose panel has reported at least one connection (accounts.last_connect_at). A panel signal, not the customer\'s word; only panels that report online users are in the denominator.',
        'acquisition' => 'For first-time payers: whether a customer referred them. `sale_source` is the single last-touch label stamped on the order when paid — a different question, shown beside it, not instead of it.',
        'referral' => 'Qualifying referral purchases: first paid purchases in the window by customers who have a referrer. Wallet rewards: wallet credits of type commission described «Referral …» in the window. Day/volume/service rewards are not money and are not summed here.',
        'revenue' => 'Gross: amounts of sales confirmed in the window, including any later refunded. Refunds: money handed back in the window, by refund date (Money::refunds). Net = gross − refunds. Wallet funding is money loaded as balance and is never revenue; a sale paid from the wallet is counted once, as the sale.',
        'pending_invoices' => 'Purchase invoices drawn in the window and still unpaid. Not «lost sales»: some are minutes old, some are waiting on a receipt review.',
    ];

    private readonly Period $period;

    private readonly int $tenantId;

    public function __construct(private readonly Tenant $tenant, int $days)
    {
        $days = max(1, min(90, $days));
        $this->tenantId = (int) $tenant->id;
        // Half-open like every Period; one second past now so a row written this very second is in.
        $this->period = Period::between(now()->startOfDay()->subDays($days - 1), now()->addSecond());
    }

    /** @return array<string,mixed> */
    public function build(): array
    {
        $firstPayers = $this->firstPayers();

        return [
            'window' => [
                'from' => $this->period->startsAt->toIso8601String(),
                'until' => $this->period->endsAt->toIso8601String(),
                'timezone' => (string) config('app.timezone'),
            ],
            'customers' => $this->customers($firstPayers),
            'funnel' => $this->funnel(),
            'latency' => ['review' => $this->reviewLatency(), 'fulfilment' => $this->fulfilmentLatency()],
            'awaiting_fulfilment' => $this->awaitingFulfilment(),
            'use_after_delivery' => $this->useAfterDelivery(),
            'new_payers_by_acquisition' => $this->acquisition($firstPayers),
            'referral' => $this->referral($firstPayers),
            'money' => $this->money(),
            'pending_invoices' => $this->pendingInvoices(),
            'definitions' => self::DEFINITIONS,
        ];
    }

    // ── customers ───────────────────────────────────────────────────────────────────────────

    /**
     * Customers whose first paid purchase was confirmed inside the window, with that order's id.
     *
     * @return Collection<int,int> bot_user_id => order_id
     */
    private function firstPayers(): Collection
    {
        // The window's sales, each with its settling confirmation…
        $inWindow = $this->confirmedSales()->get(['orders.id', 'orders.bot_user_id', 'payments.confirmed_at']);
        if ($inWindow->isEmpty()) {
            return collect();
        }

        $earliest = $inWindow->sortBy('confirmed_at')->unique('bot_user_id')->keyBy('bot_user_id');

        // …minus anyone with an earlier booked sale. An earlier sale with no confirmed payment row at
        // all (an imported history order) is earlier by its creation date.
        $before = Order::where('orders.tenant_id', $this->tenantId)
            ->booked()
            ->whereIn('orders.bot_user_id', $earliest->keys()->all())
            ->where(fn (Builder $q) => $q->whereExists(fn ($p) => $p->selectRaw('1')->from('payments')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where('payments.status', 'confirmed')
                ->where('payments.confirmed_at', '<', $this->period->startsAt))
                ->orWhere(fn (Builder $q) => $q->where('orders.created_at', '<', $this->period->startsAt)
                    ->whereNotExists(fn ($p) => $p->selectRaw('1')->from('payments')
                        ->whereColumn('payments.order_id', 'orders.id')
                        ->where('payments.status', 'confirmed'))))
            ->distinct()
            ->pluck('orders.bot_user_id')
            ->flip();

        return $earliest->reject(fn ($row, $userId) => $before->has($userId))
            ->map(fn ($row) => (int) $row->id);
    }

    /** @param Collection<int,int> $firstPayers */
    private function customers(Collection $firstPayers): array
    {
        $sales = $this->confirmedSales()->get(['orders.id', 'orders.bot_user_id', 'orders.type', 'orders.meta']);
        $firstOrders = $firstPayers->flip();

        $byType = ['new' => 0, 'renew' => 0, 'addon' => 0, 'other' => 0];
        foreach ($sales as $o) {
            $byType[match ($o->type) {
                'new' => 'new', 'renew' => 'renew', 'topup' => 'addon', default => 'other'
            }]++;
        }

        return [
            'first_time_payers' => $firstPayers->count(),
            'paying_customers' => $sales->pluck('bot_user_id')->unique()->count(),
            'sales' => $sales->count(),
            'first_purchases' => $sales->filter(fn ($o) => $firstOrders->has((int) $o->id))->count(),
            'repeat_purchases' => $sales->reject(fn ($o) => $firstOrders->has((int) $o->id))->count(),
            'sales_by_type' => $byType,
            'new_members' => BotUser::where('tenant_id', $this->tenantId)
                ->where('created_at', '>=', $this->period->startsAt)->where('created_at', '<', $this->period->endsAt)->count(),
            'trials' => $this->deliveredFree()->where(fn ($q) => JsonFlag::isTrue($q, 'orders.meta->trial'))->count(),
            'free_services_not_trials' => $this->deliveredFree()->where(fn ($q) => JsonFlag::isNotTrue($q, 'orders.meta->trial'))->count(),
        ];
    }

    // ── funnel ──────────────────────────────────────────────────────────────────────────────

    private function funnel(): array
    {
        $since = JourneyEvent::where('tenant_id', $this->tenantId)->where('stage', Journey::BUY_ENTRY)->min('day');
        $complete = $since !== null && Carbon::parse($since)->startOfDay()->lte($this->period->startsAt);

        $cohort = JourneyEvent::where('tenant_id', $this->tenantId)->where('stage', Journey::BUY_ENTRY)
            ->where('day', '>=', $this->period->startsAt->toDateString())
            ->where('day', '<=', $this->period->endsAt->toDateString())
            ->distinct()->pluck('bot_user_id');

        $start = $this->period->startsAt;
        $ids = $cohort->all() ?: [0];
        $purchaseOrders = fn () => Order::where('orders.tenant_id', $this->tenantId)
            ->whereIn('orders.bot_user_id', $ids)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.amount', '>', 0)
            ->notWalletTopUp()->notResellerStock();

        $steps = [
            'entered_purchase_flow' => $cohort->count(),
            'viewed_plans' => JourneyEvent::where('tenant_id', $this->tenantId)->where('stage', Journey::PLANS)
                ->whereIn('bot_user_id', $ids)->where('day', '>=', $start->toDateString())->distinct()->count('bot_user_id'),
            'created_invoice' => $purchaseOrders()->distinct()->count('orders.bot_user_id'),
            'submitted_payment' => $purchaseOrders()->whereExists(fn ($p) => $p->selectRaw('1')->from('payments')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where(fn ($q) => $q->whereNotNull('payments.receipt_path')->orWhereNotNull('payments.txid')->orWhere('payments.status', 'confirmed')))
                ->distinct()->count('orders.bot_user_id'),
            'payment_confirmed' => $purchaseOrders()->whereIn('orders.status', [...Order::PAID_STATES, 'refunded'])
                ->distinct()->count('orders.bot_user_id'),
            'fulfilled' => $purchaseOrders()->where('orders.status', 'active')->distinct()->count('orders.bot_user_id'),
        ];

        // Each step as a share of the one before it — all of them subsets of the same cohort, so the
        // ratio means something.
        $rates = [];
        $prev = null;
        foreach ($steps as $key => $n) {
            $rates[$key] = $prev === null ? null : ($prev > 0 ? round($n / $prev * 100, 1) : null);
            $prev = $n;
        }

        return [
            'tracking_since' => $since,
            'complete' => $complete,
            'note' => $complete ? null : 'Journey tracking began after the window start; the cohort covers only the days since.',
            'steps' => $steps,
            'step_rate_percent' => $rates,
        ];
    }

    // ── latency ─────────────────────────────────────────────────────────────────────────────

    private function reviewLatency(): array
    {
        $out = ['auto' => [], 'manual' => []];
        $untimed = 0;
        $payments = $this->period->scope(Payment::where('tenant_id', $this->tenantId)
            ->whereIn('rail', Payment::REVIEWED_RAILS)
            ->where('status', 'confirmed')
            ->where(fn ($q) => $q->whereNotNull('receipt_path')->orWhereNotNull('txid')), 'confirmed_at')
            ->select(['id', 'confirmed_at', 'payload']);

        foreach ($payments->lazyById(500) as $p) {
            $at = $p->submittedAt();
            if ($at === null || $at->gt($p->confirmed_at)) {
                $untimed++;

                continue;
            }
            $out[in_array($p->payload['approved_via'] ?? 'manual', ['auto', 'auto_delay'], true) ? 'auto' : 'manual'][] = $at->diffInSeconds($p->confirmed_at);
        }

        return [
            'auto' => self::stats($out['auto']),
            'manual' => self::stats($out['manual']),
            'untimed' => $untimed,
        ];
    }

    private function fulfilmentLatency(): array
    {
        $panel = [];
        $rows = $this->confirmedSales()->whereIn('orders.type', ['new'])
            ->get(['orders.id', 'payments.confirmed_at']);
        if ($rows->isEmpty()) {
            return ['panel_service' => self::stats([])];
        }

        $accounts = Account::where('tenant_id', $this->tenantId)->whereIn('order_id', $rows->pluck('id'))
            ->get(['order_id', 'created_at', 'delivered_at'])->keyBy('order_id');

        foreach ($rows as $r) {
            $confirmed = Carbon::parse($r->confirmed_at);
            if ($a = $accounts->get($r->id)) {
                $panel[] = max(0, $confirmed->diffInSeconds($a->delivered_at ?? $a->created_at, false));
            }
        }

        return ['panel_service' => self::stats($panel)];
    }

    /** @param list<int|float> $seconds */
    private static function stats(array $seconds): array
    {
        if ($seconds === []) {
            return ['n' => 0, 'median_seconds' => null, 'p90_seconds' => null];
        }
        sort($seconds);
        $at = fn (float $q) => (int) round($seconds[(int) min(count($seconds) - 1, floor($q * (count($seconds) - 1)))]);

        return ['n' => count($seconds), 'median_seconds' => $at(0.5), 'p90_seconds' => $at(0.9)];
    }

    // ── fulfilment state, right now ─────────────────────────────────────────────────────────

    private function awaitingFulfilment(): array
    {
        $stuck = Order::where('tenant_id', $this->tenantId)
            ->whereIn('status', ['paid', 'provisioning'])
            ->where('created_at', '<=', now()->subMinutes(self::WAITING_MINUTES))
            ->notWalletTopUp()
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'orders.meta->gift'))
            ->where(fn ($q) => JsonFlag::isNotTrue($q, 'orders.meta->imported'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('accounts')->whereColumn('accounts.order_id', 'orders.id'));

        return [
            'automatic_not_built' => (clone $stuck)->count(),
            'automatic_oldest_since' => ($t = (clone $stuck)->min('created_at')) ? Carbon::parse($t)->toIso8601String() : null,
        ];
    }

    // ── after delivery ──────────────────────────────────────────────────────────────────────

    private function useAfterDelivery(): array
    {
        $delivered = $this->period->scope(Account::where('accounts.tenant_id', $this->tenantId)
            ->join('orders', 'orders.id', '=', 'accounts.order_id')
            ->join('panels', 'panels.id', '=', 'accounts.panel_id')
            ->where('orders.type', 'new')
            ->where('orders.amount', '>', 0)
            ->whereIn('panels.type', Panel::REPORTS_ONLINE), 'accounts.created_at');

        $deliveredCount = (clone $delivered)->count();

        return [
            'paid_panel_services_delivered' => $deliveredCount,
            'panel_saw_connection' => $deliveredCount > 0 ? (clone $delivered)->whereNotNull('accounts.last_connect_at')->count() : null,
            'import_taps_customers' => JourneyEvent::where('tenant_id', $this->tenantId)->where('stage', Journey::IMPORT)
                ->where('day', '>=', $this->period->startsAt->toDateString())->distinct()->count('bot_user_id'),
            'guide_opened_customers' => JourneyEvent::where('tenant_id', $this->tenantId)->where('stage', Journey::GUIDE)
                ->where('day', '>=', $this->period->startsAt->toDateString())->distinct()->count('bot_user_id'),
        ];
    }

    // ── acquisition and referral ────────────────────────────────────────────────────────────

    /** @param Collection<int,int> $firstPayers */
    private function acquisition(Collection $firstPayers): array
    {
        if ($firstPayers->isEmpty()) {
            return ['referred' => 0, 'not_referred' => 0, 'by_sale_source' => []];
        }

        $users = BotUser::where('tenant_id', $this->tenantId)->whereIn('id', $firstPayers->keys())
            ->get(['id', 'referrer_id']);

        $sources = Order::where('tenant_id', $this->tenantId)->whereIn('id', $firstPayers->values())
            ->pluck('source')->map(fn ($s) => $s ?? 'unrecorded')->countBy()->sortDesc()->all();

        return [
            'referred' => $users->whereNotNull('referrer_id')->count(),
            'not_referred' => $users->whereNull('referrer_id')->count(),
            'by_sale_source' => $sources,
        ];
    }

    /** @param Collection<int,int> $firstPayers */
    private function referral(Collection $firstPayers): array
    {
        $rewards = $this->period->scope(WalletTransaction::where('tenant_id', $this->tenantId)
            ->where('type', 'commission')->where('description', 'like', 'Referral %'), 'created_at');

        return [
            'qualifying_first_purchases' => $firstPayers->isEmpty() ? 0 : BotUser::where('tenant_id', $this->tenantId)
                ->whereIn('id', $firstPayers->keys())->whereNotNull('referrer_id')->count(),
            'wallet_rewards_count' => (clone $rewards)->count(),
            'wallet_rewards_amount' => (int) (clone $rewards)->sum('amount'),
            'reward_mode' => (string) ($this->tenant->branding['referral_reward_mode'] ?? 'wallet'),
        ];
    }

    // ── money ───────────────────────────────────────────────────────────────────────────────

    private function money(): array
    {
        $gross = (int) $this->confirmedSales(booked: true)->sum('orders.amount');
        $refunds = Money::refunds($this->period, $this->tenantId);
        $funding = $this->period->scope(Payment::where('payments.tenant_id', $this->tenantId)
            ->where('payments.status', 'confirmed')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('orders.type', 'topup')
            ->where(fn ($w) => JsonFlag::isTrue($w, 'orders.meta->wallet_topup')), 'payments.confirmed_at');

        return [
            'currency' => (string) ($this->tenant->currency ?? 'IRT'),
            'gross_sales' => $gross,
            'refunds' => $refunds,
            'net_sales' => $gross - $refunds,
            'wallet_funding' => (int) (clone $funding)->sum('payments.amount'),
            'wallet_funding_for_split_payments' => (int) (clone $funding)->where(fn ($q) => $q->whereNotNull('orders.meta->then_pay_order'))->sum('payments.amount'),
        ];
    }

    private function pendingInvoices(): array
    {
        $pending = $this->period->scope(Order::where('tenant_id', $this->tenantId)
            ->where('status', 'pending')->where('amount', '>', 0)
            ->notWalletTopUp()->notResellerStock(), 'created_at');

        return [
            'count' => (clone $pending)->count(),
            'value' => (int) (clone $pending)->sum('amount'),
            'receipt_under_review' => (clone $pending)->whereHas('payments', fn ($p) => $p->awaitingReview())->count(),
            'younger_than_an_hour' => (clone $pending)->where('created_at', '>', now()->subHour())->count(),
        ];
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────

    /**
     * Sales whose settling payment was confirmed in the window, joined to that payment.
     *
     * The settling payment is the order's oldest confirmed one (Order::settlingPayment), so an order
     * with two confirmed payments is still counted once.
     */
    private function confirmedSales(bool $booked = false): Builder
    {
        $query = Order::where('orders.tenant_id', $this->tenantId);
        $booked ? $query->booked() : $query->where(fn ($q) => $q->whereIn('orders.status', [...Order::PAID_STATES, 'refunded'])
            ->where('orders.amount', '>', 0))->notWalletTopUp()->notResellerStock();

        return $query->join('payments', function ($j) {
            $j->on('payments.order_id', '=', 'orders.id')
                ->where('payments.status', 'confirmed')
                ->whereRaw('payments.id = (select min(p2.id) from payments p2 where p2.order_id = orders.id and p2.status = ?)', ['confirmed']);
        })
            ->where('payments.confirmed_at', '>=', $this->period->startsAt)
            ->where('payments.confirmed_at', '<', $this->period->endsAt);
    }

    /** Free services HANDED OVER in the window (Order::freeFulfilments), by delivery-order date. */
    private function deliveredFree(): Builder
    {
        return $this->period->scope(Order::where('orders.tenant_id', $this->tenantId)->freeFulfilments(), 'orders.created_at');
    }
}
