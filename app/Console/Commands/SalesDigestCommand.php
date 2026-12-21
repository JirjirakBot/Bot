<?php

namespace App\Console\Commands;

use App\Accounting\Money;
use App\Accounting\Period;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\AdminNotifier;
use App\Support\Jalali;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\ServiceWayForward;
use App\Support\Ui;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/** Posts each seller a daily sales/operations digest to their admins. */
class SalesDigestCommand extends Command
{
    protected $signature = 'bot:sales-digest';

    protected $description = 'Send each seller tenant a daily sales & operations summary';

    /**
     * The whole of YESTERDAY, sent just after midnight.
     *
     * It ran at 21:00 over «today so far», so every report left out the evening — the last three
     * hours, which for a VPN shop are among the busiest — and «درآمد امروز» was never the day's
     * figure. Now it runs at 00:05 and covers the day that has just ended, start to end.
     */
    public function handle(): int
    {
        $end = now()->startOfDay();
        $start = $end->copy()->subDay();
        $sent = 0;

        // Paged: the whole seller list was hydrated at once, which only grows.
        Tenant::where('type', 'seller')->where('status', 'active')->whereNotNull('bot_token')
            ->orderBy('id')
            ->chunkById(50, function ($tenants) use ($start, $end, &$sent) {
                foreach ($tenants as $tenant) {
                    // One shop's digest throwing — a query, a malformed setting — must not cost every
                    // shop after it theirs; it used to end the run.
                    try {
                        $sent += $this->digestFor($tenant, $start, $end) ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        $this->info("Sent {$sent} sales digests.");

        return self::SUCCESS;
    }

    /**
     * Build and send one tenant's daily digest. Returns true when it went out.
     *
     * ── Where it goes, and why it was going somewhere else ──────────────────────────────────
     *
     * Through AdminNotifier on the `reports` stream, which is «📊 گزارش‌ها» — the channel whose own
     * description in the settings screen reads «گزارش روزانه فروش». This command did not ask: it
     * looped `branding['admin_ids']` and DM'd each one directly, so a seller who had pointed reports
     * at a group watched the digest keep arriving in their own chat with the bot and reasonably
     * concluded the setting did nothing. «من سوپرگروپ برای ریپورت گذاشتم، چرا گزارش روزانه میاد به
     * ربات اصلی؟»
     *
     * AdminNotifier still falls back to DMing every admin when no channel is set or the channel
     * refuses the post, so a shop that never configured one is unaffected — the fallback is the same
     * one every other alert in the bot already relies on.
     */
    private function digestFor(Tenant $tenant, Carbon $start, Carbon $end): bool
    {
        $admins = $tenant->branding['admin_ids'] ?? [];
        if (empty($admins)) {
            return false;
        }

        // SALES only. Counting every paid order reported «فروش امروز: ۳۷ سفارش · درآمد: ۰ تومان»,
        // because the system mints paid zero-amount orders to deliver bulk gifts,
        // referral free-days and trials. The digest already excluded them
        // from `$firstBuyers` and from revenue — `$orderCount` was the one place that did not, so
        // the report contradicted itself.
        //
        // What the day's sales KEPT by midnight (Money::keptSales), not `sales()`. `sales()` asks «is
        // it live now»: it dropped a sale refunded pro-rata whole and a paid order whose build failed,
        // both of which the report must still count.
        $today = Period::between($start, $end);
        $kept = Money::keptSales($today, $tenant->id);
        $soldToday = Money::keptSalesQuery($today, $tenant->id);

        $revenue = $kept['amount'];
        $orderCount = $kept['count'];

        // Of those, the ones the customer paid for and has not received: the build failed and the
        // money is held, waiting on «🔄 تلاش مجدد» or a refund. Counted in «فروش» because they are
        // sales; named here because a sale nobody has delivered is the one an owner must act on.
        $undelivered = (clone $soldToday)->where('orders.status', 'failed');
        $undeliveredCount = (clone $undelivered)->count();
        $undeliveredLine = $undeliveredCount > 0
            ? "⚠️ پرداخت‌شده ولی تحویل‌نشده: {$undeliveredCount} سفارش (".number_format((int) (clone $undelivered)->sum('amount'))." تومان)\n"
            : '';

        // Those zero-cost deliveries are still worth seeing — a bulk gift running today is real
        // activity — so they are reported as what they are rather than silently dropped.
        $freeToday = Order::where('tenant_id', $tenant->id)->freeFulfilments()
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();

        // A bulk gift of DAYS over existing services is that same real activity, on its own line:
        // it used to be added to the deliveries above, which reported one 31-service day-gift as 31
        // free hand-outs on a day the shop had delivered two trials.
        $extToday = Order::where('tenant_id', $tenant->id)->freeExtensions()
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();

        // Wallet loads, for the same reason: they are no longer inside «درآمد» (they were, and then
        // counted again as the purchase they funded), and money that simply stopped being reported
        // would read as a shop having a worse day than it had.
        //
        // Not a reseller raising their CREDIT line: that goes through the same checkout — an order
        // flagged `wallet_topup`, plus `reseller_credit` — but the money lands on the credit line,
        // and the reseller block below already reports it as «💳 شارژ اعتبار». Counted here too, one
        // payment showed up twice, once under a name that was not true of it. An order whose credit
        // line had gone fell back to the payer's wallet (`reseller_credit_fallback`), and that one
        // IS a wallet load.
        $topUpToday = (int) Order::where('tenant_id', $tenant->id)->walletTopUps()
            ->where(fn ($q) => $q->whereNull('meta->reseller_credit')->orWhereNotNull('meta->reseller_credit_fallback'))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum('amount');

        $newUsers = BotUser::where('tenant_id', $tenant->id)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();
        // First-time buyers today: customers with a sale today and no purchase before it. The history
        // is read through `booked()`, not `sales()`: a customer whose earlier purchase was refunded
        // had still bought before, and `sales()` drops refunded orders, so they were announced as a
        // new buyer. The same is true of one whose earlier purchase is still waiting to be built
        // (`failed`), which `booked()` now holds too. A trial or a wallet load is not a purchase on
        // either side of the line.
        $firstBuyers = (clone $soldToday)->whereNotNull('bot_user_id')
            ->whereNotIn('bot_user_id', Order::where('tenant_id', $tenant->id)->booked()
                ->where('created_at', '<', $start)->whereNotNull('bot_user_id')->select('bot_user_id'))
            ->distinct()->count('bot_user_id');
        $totalUsers = BotUser::where('tenant_id', $tenant->id)->count();
        $activeServices = Account::where('tenant_id', $tenant->id)->where('status', 'active')->count();
        // Inactive = customers with no currently-active service.
        $inactiveUsers = BotUser::where('tenant_id', $tenant->id)
            ->whereDoesntHave('accounts', fn ($a) => $a->where('status', 'active'))->count();
        $expiring = Account::where('tenant_id', $tenant->id)->where('status', 'active')
            ->whereNotNull('expires_at')->whereBetween('expires_at', [now(), now()->addDays(3)])->count();
        $pendingReceipts = Payment::where('tenant_id', $tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)
            ->awaitingReview()->count();

        // How long receipts waited for a person today, and whether any customer has been waiting a
        // day or more — see receiptReview().
        $review = $this->receiptReview($tenant, $start, $end);

        // Tickets waiting on the shop, and the way to the queue — see ticketBacklog().
        $keyboard = $review['keyboard'] ?? InlineKeyboardMarkup::make();
        $backlog = $this->ticketBacklog($tenant, $keyboard);
        $keyboard = ($review['keyboard'] !== null || $backlog['button']) ? $keyboard : null;

        // Day-over-day revenue change, over the same half-open day as today's figure: a BETWEEN
        // included `$start` itself, so an order stamped exactly 00:00:00 was in both days. Read the
        // same way as today's — what yesterday kept by ITS midnight — so the comparison is against
        // the figure yesterday's report printed, not one a refund made this morning has since shrunk.
        $yesterdayRevenue = $this->keptOn($tenant, $start->copy()->subDay());
        $deltaLine = $this->deltaLine($revenue, $yesterdayRevenue);

        // Peak sales hour (computed in PHP for SQLite/MySQL portability).
        $hours = (clone $soldToday)->pluck('created_at')
            ->map(fn ($t) => (int) $t->format('G'))->countBy();
        $peakLine = $hours->isEmpty()
            ? '⏰ ساعت اوج فروش: —'
            : '⏰ ساعت اوج فروش: '.str_pad((string) $hours->sortDesc()->keys()->first(), 2, '0', STR_PAD_LEFT).':00';

        $text = '📊 گزارش روزانه — '.Jalali::date($start).' (کامل)'."\n"
            ."━━━━━━━━━━━━━━\n"
            ."🛒 فروش: {$orderCount} سفارش\n"
            .'💰 درآمد: '.number_format($revenue)." تومان\n"
            .$undeliveredLine
            // Shown only when it happened, so an ordinary day stays uncluttered.
            .($freeToday > 0 ? "🎁 تحویل رایگان (هدیه/تست): {$freeToday} مورد\n" : '')
            .($extToday > 0 ? "➕ تمدید رایگان (روز هدیه): {$extToday} مورد\n" : '')
            .($topUpToday > 0 ? '👛 شارژ کیف پول: '.number_format($topUpToday)." تومان\n" : '')
            ."{$deltaLine}\n"
            ."{$peakLine}\n"
            ."👤 کاربران جدید: {$newUsers} (کل: ".number_format($totalUsers).")\n"
            ."🌟 اولین خرید: {$firstBuyers}\n"
            ."📦 سرویس‌های فعال: {$activeServices}\n"
            .'😴 کاربران بدون سرویس فعال: '.number_format($inactiveUsers)."\n"
            ."⏳ رو به انقضا (۳ روز): {$expiring}\n"
            ."📥 رسیدهای در انتظار: {$pendingReceipts}".$review['oldest']."\n"
            .$review['lines']
            .$backlog['lines'];

        // ── The reseller network, when there is one ────────────────────────────────────────
        foreach ($this->resellerLines($tenant, $start, $end) as $line) {
            $text .= "\n".$line;
        }

        // ── Operational alert lines (each opt-out via its own switch, shown only if relevant) ──
        foreach ($this->alertLines($tenant, $start, $end, $revenue) as $line) {
            $text .= "\n".$line;
        }

        // ── Customers out of volume on a server that offers them no way to continue ─────────────
        //
        // Neither renewal nor extra volume is sold there (ServiceWayForward), so each of them can only
        // buy a new service — or leave. On one shop's server that was hundreds. The seller decides
        // whether that server should sell more; the report makes sure the number is in front of them.
        // $keyboard already carries the receipt and ticket buttons (above); this only adds to it.
        $stuck = ServiceWayForward::stuckByPanel($tenant->id);
        foreach ($stuck as ['panel' => $panel, 'count' => $count, 'blocked' => $blocked]) {
            $text .= "\n🚧 {$count} مشتری روی سرور «{$panel->name}» حجمشان تمام شده و راهی برای ادامه ندارند؛ "
                // A panel whose admin quota is spent refuses writes for now — not the shop's settings.
                .($blocked ? 'سهمیهٔ ادمین این پنل تمام شده و فعلاً تمدید و حجم اضافه نمی‌پذیرد.' : 'این سرور نه تمدید دارد نه حجم اضافه.');
            $keyboard ??= InlineKeyboardMarkup::make();
            $keyboard->addRow(NoticeAction::button('🖥 '.Ui::clip($panel->name, 24), "apanel:{$panel->id}"));
        }

        try {
            // `panels: []`: the whole shop's figures, so not for an admin limited to some panels
            // (AdminPanelScope) — while the shop has one, the digest goes by DM to the others.
            return AdminNotifier::send($tenant, $text, $keyboard, stream: 'reports', panels: []) > 0;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** A day with fewer receipts than this reviewed by hand is too small to quote a typical wait for. */
    public const REVIEW_MIN_RECEIPTS = 3;

    /** A receipt waiting this long has a customer who paid and heard nothing for a day. */
    public const STALE_RECEIPT_HOURS = 24;

    /**
     * Receipts, from the customer's side of the counter.
     *
     * The digest counted the receipts waiting and nothing else. On a busy shop the
     * seller approved over a hundred card receipts a day by hand, half after a long wait and
     * hundreds after more than an hour; and customers across the install had sent a receipt that nobody
     * approved or refused for over a day — some for weeks — with nothing anywhere reminding anyone.
     *
     * So: the typical wait for today's manually approved receipts and how many waited over an hour;
     * the age of the oldest receipt still waiting, and a warning line when any has waited a day. The wait runs from when the receipt reached the reviewers
     * (`receipt_delivered_at`), as ShopAnalytics measures it.
     *
     * @return array{lines: string, oldest: string, keyboard: ?InlineKeyboardMarkup}
     */
    private function receiptReview(Tenant $tenant, CarbonInterface $start, CarbonInterface $end): array
    {
        $manual = Payment::where('tenant_id', $tenant->id)
            ->whereIn('rail', Payment::REVIEWED_RAILS)
            ->where('status', 'confirmed')
            ->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', $start)->where('confirmed_at', '<', $end)
            ->where(fn ($q) => $q->whereNotNull('receipt_path')->orWhereNotNull('txid'))
            ->get(['created_at', 'confirmed_at', 'receipt_delivered_at']);

        $waits = $manual->map(function (Payment $p): int {
            $from = $p->receipt_delivered_at && $p->receipt_delivered_at->lte($p->confirmed_at) ? $p->receipt_delivered_at : $p->created_at;

            return (int) $from->diffInMinutes($p->confirmed_at);
        })->sort()->values();

        $lines = '';
        $median = $waits->isEmpty() ? 0 : $waits[intdiv($waits->count(), 2)];
        if ($waits->count() >= self::REVIEW_MIN_RECEIPTS) {
            $slow = $waits->filter(fn (int $m) => $m > 60)->count();
            $lines .= '⏱ تأیید دستی رسید: '.$waits->count().' رسید · میانهٔ انتظار '.self::minutes($median)
                .($slow > 0 ? ' · بیش از یک ساعت: '.$slow : '')."\n";
        }

        $waiting = Payment::where('tenant_id', $tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)->awaitingReview()
            ->whereHas('order', fn ($o) => $o->where('status', 'pending'));
        // From when the receipt reached the reviewers, as the waits above are measured: a customer who
        // left an invoice open for a day and then sent the receipt has not been waiting a day.
        $since = 'COALESCE(receipt_delivered_at, created_at)';
        $oldestAt = (clone $waiting)->selectRaw("MIN({$since}) as m")->value('m');
        $oldest = '';
        if ($oldestAt !== null) {
            $age = (int) Carbon::parse($oldestAt)->diffInMinutes(now());
            $oldest = $age >= 60 ? ' (قدیمی‌ترین: '.self::minutes($age).')' : '';
        }
        $stale = (clone $waiting)->whereRaw("{$since} < ?", [now()->subHours(self::STALE_RECEIPT_HOURS)->toDateTimeString()])->count();
        if ($stale > 0) {
            $lines .= '⚠️ '.$stale.' رسید بیش از یک روز است بی‌جواب مانده؛ تأیید یا ردشان کنید تا مشتری بلاتکلیف نماند.'."\n";
        }

        $keyboard = InlineKeyboardMarkup::make();
        $hasButton = false;
        if ($stale > 0) {
            $keyboard->addRow(NoticeAction::button('📥 درخواست‌های خرید', 'admin:requests'));
            $hasButton = true;
        }

        return ['lines' => $lines, 'oldest' => $oldest, 'keyboard' => $hasButton ? $keyboard : null];
    }

    /** A customer who wrote to support and has heard nothing for this long has been ignored for a day. */
    public const STALE_TICKET_HOURS = 24;

    /**
     * Support tickets waiting on the shop, from the customer's side.
     *
     * One shop had dozens of tickets and never answered most; another held over a hundred
     * open tickets, every one older than a month. The SLA alert fires once per ticket and is easy to
     * mute by ignoring, so the nightly report says it again, in numbers: how many customers are
     * waiting right now (`status = open` — a customer's message makes it open, an admin's makes it
     * pending; see Ticket::post), how long the longest has waited, a warning when any passed a day,
     * and a button to the queue. Nothing at all when nobody is waiting.
     *
     * @return array{lines: string, button: bool}
     */
    private function ticketBacklog(Tenant $tenant, InlineKeyboardMarkup $keyboard): array
    {
        $waiting = Ticket::where('tenant_id', $tenant->id)->where('status', 'open')->notArchived();
        $count = (clone $waiting)->count();
        if ($count === 0) {
            return ['lines' => '', 'button' => false];
        }

        $oldestAt = (clone $waiting)->min('last_message_at');
        $age = $oldestAt !== null ? (int) Carbon::parse($oldestAt)->diffInMinutes(now()) : 0;
        $lines = '🎫 تیکت‌های منتظر پاسخ: '.$count.($age >= 60 ? ' (قدیمی‌ترین: '.self::minutes($age).')' : '')."\n";

        $stale = (clone $waiting)->where('last_message_at', '<', now()->subHours(self::STALE_TICKET_HOURS))->count();
        if ($stale > 0) {
            $lines .= '⚠️ '.$stale.' تیکت بیش از یک روز است بی‌پاسخ مانده؛ جواب بدهید یا ببندیدشان تا مشتری بلاتکلیف نماند.'."\n";
        }
        $keyboard->addRow(NoticeAction::button('🎫 صف تیکت‌ها', 'admin:tickets'));

        return ['lines' => $lines, 'button' => true];
    }

    /** «۱۸ دقیقه», «۳ ساعت», «۲ روز» — the unit a person would say. */
    private static function minutes(int $m): string
    {
        return match (true) {
            $m >= 2880 => intdiv($m, 1440).' روز',
            $m >= 120 => intdiv($m, 60).' ساعت',
            default => $m.' دقیقه',
        };
    }

    /**
     * How the reseller network did today — a block of its own, and only for shops that have one.
     *
     * The headline figures above are the shop's OWN bot: a reseller sells through their own
     * sub-tenant, so none of their orders appear in `$revenue` or `$orderCount`. A seller running
     * ten resellers was therefore reading a daily report that described a fraction of their
     * business and said nothing about the rest — the network could stop selling entirely for a week
     * without the digest changing.
     *
     * What the seller actually earns from a reseller is the credit they buy, not the retail the
     * reseller charges, so both are here: the network's own turnover (what the resellers are doing)
     * and the credit movement (what it is worth to the shop). Outstanding credit is the third,
     * because it is money already collected and owed in services.
     *
     * @return list<string>
     */
    private function resellerLines(Tenant $tenant, CarbonInterface $start, CarbonInterface $end): array
    {
        if (! $tenant->switch('notify_reseller_stats', true)) {
            return [];
        }

        $resellers = Reseller::where('parent_tenant_id', $tenant->id)->get();
        if ($resellers->isEmpty()) {
            return [];
        }

        // «Active» is `isTrading()`, not `status`: an advanced reseller whose subscription lapsed keeps
        // `status = active` for ever while every gate refuses them, and was counted here as active.
        // An application still waiting for approval is not a reseller yet, so it is not in «از N»
        // either — it gets a line of its own, because it is something the owner has to act on.
        $pending = $resellers->where('status', 'pending')->count();
        // Nor is one that was turned down. Rejecting writes `suspended` — the same status as
        // suspending somebody who traded — so every rejected application stayed in «از N» for good.
        $rejected = $this->rejectedApplications($tenant, $resellers);
        $active = $resellers->filter(fn (Reseller $r) => $r->isTrading())->count();
        $ids = $resellers->pluck('id');
        // Their shops, for the sales half. A reseller who has not been given a bot yet has no
        // sub-tenant, so this is deliberately not the same list as `$ids`.
        // Every bot each of them runs — a reseller may have several.
        $subTenantIds = Tenant::whereIn('reseller_id', $ids)->pluck('id')
            ->merge($resellers->pluck('tenant_id')->filter())->unique()->values();

        $networkOrders = 0;
        $networkRevenue = 0;
        if ($subTenantIds->isNotEmpty()) {
            $sold = Order::whereIn('tenant_id', $subTenantIds)->sales()->where('created_at', '>=', $start)->where('created_at', '<', $end);
            $networkOrders = (clone $sold)->count();
            $networkRevenue = (int) (clone $sold)->sum('amount');
        }

        // By the ledger's own types, not by sign. Summing every positive row as «شارژ» read a sale
        // reversed back onto the credit line (`refund`) as the reseller buying credit, and summing
        // every negative row as «مصرف» read the owner's «➖ کسر از اعتبار» (`adjustment`) as the
        // reseller spending. Consumption is purchases net of their reversals, and the owner's hand
        // is named as such.
        //
        // A `topup` is a charge only when a PAYMENT stands behind it — the reseller's own «💳 شارژ
        // اعتبار» checkout writes the row against the payment that paid it. The owner's «➕ افزودن
        // اعتبار» writes the same `topup` with nothing behind it, and reporting that as the reseller
        // buying credit was simply untrue: it is the owner's hand, beside «➖ کسر از اعتبار».
        $movements = ResellerTransaction::whereIn('reseller_id', $ids)->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $creditIn = (int) (clone $movements)->where('type', 'topup')->whereNotNull('reference_type')->sum('amount');
        $creditSpent = -(int) (clone $movements)->whereIn('type', ['purchase', 'refund'])->sum('amount');
        $granted = (int) (clone $movements)->where('type', 'topup')->whereNull('reference_type')->sum('amount')
            + (int) (clone $movements)->where('type', 'adjustment')->where('amount', '>', 0)->sum('amount');
        $taken = (int) (clone $movements)->where('type', 'adjustment')->where('amount', '<', 0)->sum('amount');

        $outstanding = (int) $resellers->where('credit', '>', 0)->sum('credit');
        $inDebt = $resellers->filter(fn (Reseller $r) => (int) $r->credit < 0)->count();

        $lines = [
            '━━━━━━━━━━━━━━',
            '🤝 شبکهٔ نمایندگی',
            "👥 نمایندگان فعال: {$active} از ".($resellers->count() - $pending - $rejected),
        ];
        if ($pending > 0) {
            $lines[] = "⏳ درخواست نمایندگی در انتظار تأیید: {$pending}";
        }
        array_push(
            $lines,
            "🛒 فروش نمایندگان: {$networkOrders} سفارش · ".number_format($networkRevenue).' تومان',
            '💳 شارژ اعتبار: '.number_format($creditIn).' تومان · '.$this->spentPart($creditSpent).$this->manualPart($granted, $taken),
            '💰 اعتبار در دست نمایندگان: '.number_format($outstanding).' تومان',
        );

        // Only when it is true — a network with nobody in debt should not carry a line saying zero.
        if ($inDebt > 0) {
            $lines[] = "⚠️ نمایندگان با اعتبار منفی: {$inDebt} نفر";
        }

        return $lines;
    }

    /**
     * How many of these resellers are applications the owner turned DOWN.
     *
     * Rejecting writes `status = suspended`, which is also what suspending a trading reseller writes,
     * so the row alone cannot tell them apart. The audit trail can: every move a row's status makes
     * by hand is logged (`reseller.approved`, `.suspended`, `.reactivated`, and now `.rejected`), and
     * a suspended row whose LAST such move was a rejection never became a reseller.
     *
     * A rejection made before it was logged leaves nothing to read, and stays counted.
     *
     * @param  Collection<int, Reseller>  $resellers
     */
    private function rejectedApplications(Tenant $tenant, Collection $resellers): int
    {
        $suspended = $resellers->where('status', 'suspended')->pluck('id');
        if ($suspended->isEmpty()) {
            return 0;
        }

        return AuditLog::where('tenant_id', $tenant->id)
            ->where('subject_type', Reseller::class)
            ->whereIn('subject_id', $suspended)
            ->whereIn('action', ['reseller.rejected', 'reseller.approved', 'reseller.suspended', 'reseller.reactivated'])
            ->orderBy('id')
            ->get(['subject_id', 'action'])
            ->groupBy('subject_id')
            ->filter(fn (Collection $moves) => $moves->last()->action === 'reseller.rejected')
            ->count();
    }

    /**
     * «مصرف: …» — purchases net of their reversals, never printed below zero.
     *
     * A day on which more came back onto the credit lines than was spent from them (a refunded sale
     * from last week, nothing sold today) netted negative, and «مصرف: -30,000» reads as nonsense.
     * The surplus is real, so it is said as what it is.
     */
    private function spentPart(int $spent): string
    {
        return $spent >= 0
            ? 'مصرف: '.number_format($spent).' تومان'
            : 'مصرف: 0 تومان (بازگشت به اعتبار: '.number_format(-$spent).' تومان)';
    }

    /** « · اصلاح دستی: +200,000 و −30,000 تومان» — the owner's own hand, each way it moved; empty when it did not. */
    private function manualPart(int $granted, int $taken): string
    {
        $parts = array_filter([
            $granted > 0 ? '+'.number_format($granted) : null,
            $taken < 0 ? '−'.number_format(-$taken) : null,
        ]);

        return $parts === [] ? '' : ' · اصلاح دستی: '.implode(' و ', $parts).' تومان';
    }

    /**
     * Operational alert lines appended to the digest, each gated by its own switch and only
     * emitted when it actually fires: refund spike, sales drop vs the trailing week, resellers
     * near their credit ceiling, and servers near capacity.
     *
     * @return list<string>
     */
    private function alertLines(Tenant $tenant, CarbonInterface $start, CarbonInterface $end, int $revenue): array
    {
        $lines = [];
        $settings = NotificationSettings::forTenant($tenant);

        if ($tenant->switch('notify_sales_alert', true)) {
            // Refund spike (today vs yesterday), dated by the refund's own stamp. `updated_at` is the
            // row's last TOUCH, so a month-old refund whose meta was rewritten tonight was counted as
            // tonight's. Rows refunded before `refunded_at` existed fall back to it, as in Money —
            // and they are Money's own rows: a reversed wallet load or a zero-toman order closed out
            // as `refunded` is not a refund the net line subtracts, so it is not one here either.
            $from = Carbon::instance($start);
            $refToday = Money::refundCount(Period::between($from, Carbon::instance($end)), $tenant->id);
            $refYesterday = Money::refundCount(Period::between($from->copy()->subDay(), $from), $tenant->id);
            if ($refToday > 0) {
                $spike = $refToday >= 3 || $refToday > max(2, $refYesterday);
                $lines[] = ($spike ? '⚠️ ' : '↩️ ')."بازگشت وجه: {$refToday} مورد".($spike ? ' (بیشتر از حد معمول)' : '');
            }

            // Sales drop vs the trailing 7-day average — each day read as «💰 درآمد» reads today:
            // half-open, and what it kept by its own midnight.
            $daily = [];
            for ($i = 1; $i <= 7; $i++) {
                $daily[] = $this->keptOn($tenant, $start->copy()->subDays($i));
            }
            $avg = array_sum($daily) / count($daily);
            if ($avg > 0 && $revenue < $avg * (1 - $settings['sales_drop_percent'] / 100)) {
                $downPct = (int) round((1 - $revenue / $avg) * 100);
                $lines[] = "⚠️ افت فروش: درآمد این روز {$downPct}٪ کمتر از میانگین هفته است.";
            }

            if (($line = $this->newBuyerTrend($tenant, Carbon::instance($end))) !== null) {
                $lines[] = $line;
            }
        }

        if ($tenant->switch('notify_reseller_credit', true)) {
            // `isTrading()`, as everywhere else: an advanced reseller whose subscription lapsed keeps
            // `status = active` while every gate refuses them, and «about to hit the ceiling» means
            // nothing for somebody who cannot sell at all.
            $near = Reseller::where('parent_tenant_id', $tenant->id)->where('status', 'active')->get()
                ->filter(fn (Reseller $r) => $r->isTrading())
                ->filter(function (Reseller $r) {
                    $floor = $r->creditFloor();
                    $buffer = max(50000, (int) round(((int) $r->credit_ceiling) * 0.2));

                    return (int) $r->credit > $floor && ((int) $r->credit - $floor) <= $buffer;
                })->count();
            if ($near > 0) {
                $lines[] = "⚠️ نمایندگان نزدیک سقف اعتبار: {$near} نفر — پیش از تعلیق بررسی کنید.";
            }
        }

        if ($tenant->switch('notify_capacity', true)) {
            // Location by location, the way LocationSelector enforces it: a capacity is a limit on ONE
            // location's live accounts. Summed per panel — capped locations' capacities against every
            // account on the panel, uncapped locations' included — a full location beside a large
            // empty one was never reported, and a quiet capped one beside a busy uncapped one always
            // was. A panel is near capacity when any of its capped locations is.
            $capped = Location::whereIn('panel_id', Panel::where('tenant_id', $tenant->id)->where('status', 'active')->select('id'))
                ->where('capacity', '>', 0)
                ->get(['id', 'panel_id', 'capacity']);
            $live = $capped->isEmpty() ? collect() : Account::whereIn('location_id', $capped->pluck('id'))
                ->where('status', 'active')
                ->groupBy('location_id')
                ->selectRaw('location_id, COUNT(*) as aggregate')
                ->pluck('aggregate', 'location_id');
            $full = $capped
                ->filter(fn (Location $l) => (int) ($live[$l->id] ?? 0) >= (int) $l->capacity * $settings['capacity_threshold'] / 100)
                ->pluck('panel_id')->unique()->count();
            if ($full > 0) {
                $lines[] = "⚠️ پنل‌های نزدیک ظرفیت: {$full} — برای جلوگیری از افت کیفیت، ظرفیت را افزایش دهید.";
            }
        }

        return $lines;
    }

    /**
     * «📈 سود مهر ۱۴۰۵ تا این روز: …» — and, when a cost was never recorded, said to be a ceiling.
     *
     * With no server cost entered, «سود» is revenue less fees: the accounting screen prints it as
     * «حداکثر» and says why, and the digest printed the same figure as a fact. A loss needs no
     * prefix — the unrecorded cost could only make it larger — but the reason still applies.
     *
     * @param  array<string, mixed>  $statement
     */
    /** Least drop in first-time buyers, week on the prior four, worth a line in the report. */
    public const NEW_BUYER_DROP_PERCENT = 30;

    /** Below this many first-time buyers a week on average, a «drop» is noise. */
    public const NEW_BUYER_MIN_AVERAGE = 5;

    /**
     * Once a week, on Friday's report (the last day of the Iranian week): first-time buyers this week
     * against the average of the four before it.
     *
     * The revenue alert above cannot see this, and that is the point of it. On a busy shop,
     * first-time buyers fell by more than 80% a week over seven weeks while
     * returning customers held revenue within the revenue alert's band, so nothing ever fired —
     * and the day those customers churn, there is nobody behind them. The daily «🌟 اولین خرید»
     * figure was in every report, but a trend is not visible one day at a time.
     */
    private function newBuyerTrend(Tenant $tenant, Carbon $end): ?string
    {
        if (! $end->copy()->subDay()->isFriday()) {
            return null;
        }

        $first = fn (Carbon $from, Carbon $to): int => Order::where('tenant_id', $tenant->id)->sales()
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereNotNull('bot_user_id')
            ->whereNotIn('bot_user_id', Order::where('tenant_id', $tenant->id)->booked()
                ->where('created_at', '<', $from)->whereNotNull('bot_user_id')->select('bot_user_id'))
            ->distinct()->count('bot_user_id');

        $weekStart = $end->copy()->subDays(7);
        $thisWeek = $first($weekStart, $end);
        $before = [];
        for ($w = 1; $w <= 4; $w++) {
            $before[] = $first($weekStart->copy()->subDays(7 * $w), $weekStart->copy()->subDays(7 * ($w - 1)));
        }
        $average = array_sum($before) / count($before);

        if ($average < self::NEW_BUYER_MIN_AVERAGE || $thisWeek >= $average * (1 - self::NEW_BUYER_DROP_PERCENT / 100)) {
            return null;
        }
        $down = (int) round((1 - $thisWeek / $average) * 100);

        return "⚠️ مشتری تازه: این هفته {$thisWeek} خریدار بار اول — {$down}٪ کمتر از میانگین ۴ هفتهٔ قبل (".((int) round($average)).').'
            ."\n   فروش را مشتری‌های قدیمی نگه داشته‌اند؛ منبع ورود کاربر تازه (تبلیغ، لینک‌های ردیابی، دعوت) را بررسی کنید.";
    }

    /** What the day starting at `$dayStart` kept of its own sales by its midnight. See Money::keptSales(). */
    private function keptOn(Tenant $tenant, CarbonInterface $dayStart): int
    {
        $from = Carbon::instance($dayStart);

        return Money::keptSales(Period::between($from, $from->copy()->addDay()), $tenant->id)['amount'];
    }

    /** "📈 نسبت به دیروز: +25%" — day-over-day revenue change. */
    private function deltaLine(int $today, int $yesterday): string
    {
        if ($yesterday <= 0) {
            return $today > 0 ? '📈 نسبت به روز قبل: فروش جدید' : '📉 نسبت به روز قبل: بدون فروش';
        }
        $pct = (int) round(($today - $yesterday) / $yesterday * 100);
        $arrow = $pct > 0 ? '📈' : ($pct < 0 ? '📉' : '➖');
        $sign = $pct > 0 ? '+' : '';

        return "{$arrow} نسبت به روز قبل: {$sign}{$pct}%";
    }
}
