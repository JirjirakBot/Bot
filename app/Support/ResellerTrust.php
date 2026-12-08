<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use Illuminate\Support\Collection;

/**
 * «🎖 امتیاز اعتماد» — a 0–100 score per reseller from real data, the automatic levels it drives, and
 * the panels a level unlocks.
 *
 * ── The formula ─────────────────────────────────────────────────────────────────────────────
 *
 * Seven components, each a fraction 0..1 of its own target, multiplied by its WEIGHT. The weights are
 * relative: they are divided by their total, so the shop may type any numbers (the defaults add up
 * to 100, which makes a weight read as «points»). Every number below is owner-editable on
 * «🎖 امتیاز و سطح خودکار» and stored in `branding.reseller_program.trust` (a key missing from an
 * older save takes its default).
 *
 *   age        (10)  the person's account age in the shop            ÷ age_days   (180)
 *   sales      (15)  VALID sales in the last 30 days                  ÷ sales_30   (20)
 *   volume     (20)  value of VALID sales in the last 90 days         ÷ volume_90  (10 000 000 toman)
 *   customers  (15)  DISTINCT end customers of those sales (90 days)  ÷ customers_90 (5)
 *   refunds    (15)  1 − refunded/sold value (90 days) ÷ max_refund_pct (20٪); no purchases = 0.5
 *   topups     (10)  VALUE of credit top-ups in the last 90 days      ÷ topup_value_90 (5 000 000 toman)
 *   debt       (15)  1.0 with no debt; in debt the AVERAGE of the headroom left under the ceiling and
 *                    how little of overdue_days (14) the debt has been open
 *
 * A sale is VALID — counts toward sales, volume and customers — only when ALL of these hold, so that
 * inflating the score costs real money and real customers rather than ledger rows:
 *   1. its value is at least `min_sale` (0 = automatic: half the shop's cheapest active plan price,
 *      20 000 toman when the shop has no priced plan) — a hundred 1 000-toman purchases score nothing;
 *   2. it was not refunded: an order whose status is refunded, or that any `refund` ledger row points
 *      at, drops out of count AND volume AND customers (refund-then-rebuy gains nothing);
 *   3. the reseller's own purchases (an order whose buyer has the reseller's telegram id — bought from
 *      credit and handed out by hand) all share ONE customer bucket: capped by rule 5 and never a distinct
 *      customer, so a seller with no sub-bot earns some credit and buying for oneself cannot max it;
 *   4. the service was actually used: its account has traffic > 0, or the sale is younger than
 *      USED_GRACE_DAYS (7) — a service created and abandoned does not count;
 *   5. one customer's contribution is capped: at most `customer_cap_pct` (25٪) of the sales target in
 *      count and of the volume target in value — a single buyer can never fill either by themself.
 * A ledger `purchase` row that points at no order cannot be attributed to a customer, so it counts for
 * sales/volume (value rule only) but never for «customers».
 *
 * Top-ups are scored by VALUE, not by count: two tiny top-ups are worth their sum, not a full part.
 * Refund ratio is refunded value ÷ ALL purchases charged in the window (valid or not).
 *
 * «Sales» are read from the reseller's credit LEDGER (`reseller_transactions`): a `purchase` row is
 * a sale charged to their credit — in their own bot or in the shop's — a `refund` row is money handed
 * back. That is the one place both bots write, so the score does not depend on which bot sold; the
 * row's reference (the Order) supplies the customer, the refund and the usage facts.
 *
 * A banned reseller scores 0 whatever the rest says. Complaints are not tracked per reseller anywhere
 * in the bot, so there is no complaints term; the debt and refund terms are what stand in for it.
 *
 * ── Levels ──────────────────────────────────────────────────────────────────────────────────
 *
 * A level with a «حداقل امتیاز» is on the automatic ladder. Daily, a reseller (not locked, trading)
 * moves UP at once to the highest ladder level whose threshold they meet, and moves DOWN only after
 * `grace_days` (7) continuously under their current level's threshold, so a bad day never flips
 * prices. A level without a threshold is owner-assigned: it is never taken away automatically.
 * The ladder's order is the threshold (no threshold = 0), then the cheaper per-GB price ranks higher.
 */
final class ResellerTrust
{
    /** The bucket a reseller's own purchases share in validSales(): one capped customer, never a distinct one. */
    private const SELF_KEY = 'self';

    /** The score components, in the order they are shown: key => [label, default weight]. */
    public const PARTS = [
        'age' => ['🗓 قدمت عضویت', 10],
        'sales' => ['🛒 فروش معتبر ۳۰ روز اخیر', 15],
        'volume' => ['💰 حجم ریالی فروش معتبر ۹۰ روز', 20],
        'customers' => ['👥 تعداد مشتری متفاوت', 15],
        'refunds' => ['↩️ نسبت بازپرداخت', 15],
        'topups' => ['💳 مبلغ شارژ اعتبار', 10],
        'debt' => ['🧾 بدهی و تأخیر', 15],
    ];

    /** The targets that make a component full: key => [label, default, max, unit]. */
    public const TARGETS = [
        'age_days' => ['قدمت کامل (روز)', 180, 3650, 'روز'],
        'sales_30' => ['فروش معتبر ۳۰ روزهٔ کامل (تعداد)', 20, 100000, 'فروش'],
        'volume_90' => ['حجم فروش معتبر ۹۰ روزهٔ کامل (تومان)', 10_000_000, 100_000_000_000, 'تومان'],
        'customers_90' => ['مشتری متفاوت ۹۰ روزهٔ کامل (نفر)', 5, 100000, 'نفر'],
        'min_sale' => ['حداقل مبلغ یک فروش معتبر (تومان؛ ۰ = خودکار: نصف ارزان‌ترین پلن)', 0, 100_000_000, 'تومان'],
        'customer_cap_pct' => ['سقف سهم هر مشتری از هدف فروش و حجم (٪)', 25, 100, '٪'],
        'max_refund_pct' => ['بازپرداخت مجاز (٪ از فروش؛ بیشترش = امتیاز صفر)', 20, 100, '٪'],
        'topup_value_90' => ['مبلغ شارژ ۹۰ روزهٔ کامل (تومان)', 5_000_000, 100_000_000_000, 'تومان'],
        'overdue_days' => ['روزهای بدهی که امتیاز بدهی را صفر می‌کند', 14, 365, 'روز'],
    ];

    /** Targets that may be 0 (the rest are at least 1). */
    public const ZERO_OK = ['max_refund_pct', 'min_sale'];

    /** A sale younger than this many days counts even before its service shows traffic. */
    public const USED_GRACE_DAYS = 7;

    /** The automatic minimum sale when the shop has no priced plan (toman). */
    public const FALLBACK_MIN_SALE = 20_000;

    public const DEFAULT_GRACE_DAYS = 7;

    public const MAX_GRACE_DAYS = 90;

    public const MAX_WEIGHT = 100;

    /**
     * @return array{auto_level:bool, grace_days:int, weights:array<string,int>, targets:array<string,int>}
     */
    public static function settings(Tenant $tenant): array
    {
        $raw = ResellerProgram::forTenant($tenant)['trust'];

        $weights = [];
        foreach (self::PARTS as $key => [, $default]) {
            $weights[$key] = max(0, min(self::MAX_WEIGHT, (int) ($raw['weights'][$key] ?? $default)));
        }
        $targets = [];
        foreach (self::TARGETS as $key => [, $default, $max]) {
            $targets[$key] = max(in_array($key, self::ZERO_OK, true) ? 0 : 1, min($max, (int) ($raw['targets'][$key] ?? $default)));
        }

        return [
            'auto_level' => (bool) ($raw['auto_level'] ?? false),
            'grace_days' => max(0, min(self::MAX_GRACE_DAYS, (int) ($raw['grace_days'] ?? self::DEFAULT_GRACE_DAYS))),
            'weights' => $weights,
            'targets' => $targets,
        ];
    }

    /** Change one part of the settings; the rest is kept. */
    public static function save(Tenant $tenant, string $group, mixed $value, ?string $key = null): void
    {
        $settings = self::settings($tenant);
        if ($key === null) {
            $settings[$group] = $value;
        } else {
            $settings[$group][$key] = $value;
        }
        ResellerProgram::save($tenant, ['trust' => $settings]);
    }

    // ── the score ──────────────────────────────────────────────────────────────────────────────

    /**
     * Compute (without storing) a reseller's score and its breakdown.
     *
     * @return array{score:int, banned:bool, parts:array<string, array{label:string, points:float, max:float, detail:string}>}
     */
    public static function compute(Reseller $reseller, ?Tenant $shop = null): array
    {
        $shop ??= $reseller->parentTenant;
        $s = $shop !== null ? self::settings($shop) : self::settings(new Tenant);
        $w = $s['weights'];
        $t = $s['targets'];
        $totalWeight = array_sum($w);

        $ledger = fn () => ResellerTransaction::where('reseller_id', $reseller->id);
        $since90 = now()->subDays(90);

        $created = $reseller->botUser?->created_at ?? $reseller->created_at;
        $ageDays = $created ? (int) floor($created->diffInDays(now(), true)) : 0;

        $minSale = $t['min_sale'] > 0 ? $t['min_sale'] : self::automaticMinSale($shop);
        $stats = self::validSales($reseller, $t, $minSale);
        $sales30 = $stats['sales30'];
        $sold90 = $stats['volume90'];
        $customers90 = $stats['customers'];

        $gross90 = max(0, (int) -$ledger()->where('type', 'purchase')->where('created_at', '>=', $since90)->sum('amount'));
        $purchases90 = (int) $ledger()->where('type', 'purchase')->where('created_at', '>=', $since90)->count();
        $refunded90 = max(0, (int) $ledger()->where('type', 'refund')->where('created_at', '>=', $since90)->sum('amount'));
        $topupValue90 = max(0, (int) $ledger()->where('type', 'topup')->where('amount', '>', 0)->where('created_at', '>=', $since90)->sum('amount'));

        $fractions = [];
        $details = [];

        $fractions['age'] = min(1, $ageDays / $t['age_days']);
        $details['age'] = Num::persian((string) $ageDays).' روز';

        $fractions['sales'] = min(1, $sales30 / $t['sales_30']);
        $details['sales'] = Num::persian((string) $sales30).' فروش معتبر (حداقل '.number_format($minSale).' تومان)';

        $fractions['volume'] = min(1, $sold90 / $t['volume_90']);
        $details['volume'] = number_format($sold90).' تومان';

        $fractions['customers'] = min(1, $customers90 / $t['customers_90']);
        $details['customers'] = Num::persian((string) $customers90).' مشتری';

        if ($purchases90 === 0) {
            $fractions['refunds'] = 0.5;
            $details['refunds'] = 'فروشی نبوده (نیم‌امتیاز)';
        } elseif ($stats['valid90'] === 0) {
            $fractions['refunds'] = 0.0;
            $details['refunds'] = 'فروش معتبری نبوده';
        } else {
            $ratio = $gross90 > 0 ? $refunded90 / $gross90 : 0.0;
            $fractions['refunds'] = $t['max_refund_pct'] <= 0
                ? ($refunded90 > 0 ? 0.0 : 1.0)
                : max(0.0, 1 - min(1, $ratio / ($t['max_refund_pct'] / 100)));
            $details['refunds'] = Num::persian((string) round($ratio * 100, 1)).'٪ بازپرداخت';
        }

        $fractions['topups'] = min(1, $topupValue90 / $t['topup_value_90']);
        $details['topups'] = number_format($topupValue90).' تومان';

        $credit = (int) $reseller->credit;
        if ($credit >= 0) {
            $fractions['debt'] = 1.0;
            $details['debt'] = 'بدون بدهی';
        } else {
            $ceiling = max(0, (int) $reseller->credit_ceiling);
            $usage = $ceiling > 0 ? min(1, -$credit / $ceiling) : 1.0;
            $overdue = self::overdueDays($reseller);
            $fractions['debt'] = ((1 - $usage) + (1 - min(1, $overdue / $t['overdue_days']))) / 2;
            $details['debt'] = number_format(-$credit).' تومان بدهی، '.Num::persian((string) $overdue).' روز';
        }

        $banned = (bool) $reseller->botUser?->is_banned;
        $parts = [];
        $score = 0.0;
        foreach (self::PARTS as $key => [$label]) {
            $max = $totalWeight > 0 ? $w[$key] / $totalWeight * 100 : 0.0;
            $points = $max * $fractions[$key];
            $score += $points;
            $parts[$key] = ['label' => $label, 'points' => $points, 'max' => $max, 'detail' => $details[$key]];
        }

        return [
            'score' => $banned ? 0 : (int) max(0, min(100, round($score))),
            'banned' => $banned,
            'parts' => $parts,
        ];
    }

    /** Half the shop's cheapest active priced plan — what a real sale to a reseller cannot undercut. */
    public static function automaticMinSale(?Tenant $shop): int
    {
        $cheapest = $shop?->id
            ? (int) Plan::where('tenant_id', $shop->id)->where('is_active', true)->where('price_retail', '>', 0)->min('price_retail')
            : 0;

        return $cheapest > 0 ? max(1, intdiv($cheapest, 2)) : self::FALLBACK_MIN_SALE;
    }

    /**
     * The reseller's VALID sales (see the class docblock): value floor, not refunded (their own purchases share one capped bucket),
     * service used, and one customer's share capped.
     *
     * @param  array<string,int>  $t  the shop's targets
     * @return array{sales30:int, volume90:int, customers:int, valid90:int}
     */
    private static function validSales(Reseller $reseller, array $t, int $minSale): array
    {
        $since30 = now()->subDays(30);
        $rows = ResellerTransaction::where('reseller_id', $reseller->id)->where('type', 'purchase')
            ->where('created_at', '>=', now()->subDays(90))->get(['id', 'amount', 'created_at', 'reference_type', 'reference_id']);

        $orderType = (new Order)->getMorphClass();
        $orderIds = $rows->where('reference_type', $orderType)->pluck('reference_id')->map(fn ($v) => (int) $v)->unique()->values();
        $orders = $orderIds->isEmpty() ? collect() : Order::whereIn('id', $orderIds)->with('botUser:id,telegram_id')->get()->keyBy('id');

        $refunded = $orderIds->isEmpty() ? collect() : ResellerTransaction::where('reseller_id', $reseller->id)->where('type', 'refund')
            ->where('reference_type', $orderType)->whereIn('reference_id', $orderIds)->pluck('reference_id')->map(fn ($v) => (int) $v)->flip();

        // Which orders' services carry traffic: the account named by a renewal's meta, else the order's own.
        $accountIdOf = $orders->mapWithKeys(fn (Order $o) => [$o->id => (int) ($o->meta['account_id'] ?? 0)]);
        $accounts = $orders->isEmpty() ? collect() : Account::whereIn('order_id', $orders->keys())
            ->orWhereIn('id', $accountIdOf->filter()->values())->get(['id', 'order_id', 'used_traffic_bytes']);
        $used = [];
        foreach ($orders as $id => $order) {
            $own = $accountIdOf[$id] > 0 ? $accounts->where('id', $accountIdOf[$id]) : $accounts->where('order_id', $id);
            $used[$id] = $own->isEmpty() ? null : $own->contains(fn ($a) => (int) $a->used_traffic_bytes > 0);
        }

        $self = $reseller->botUser?->telegram_id;
        $countCap = max(1, (int) ceil($t['sales_30'] * $t['customer_cap_pct'] / 100));
        $valueCap = max(1, (int) floor($t['volume_90'] * $t['customer_cap_pct'] / 100));
        $grace = now()->subDays(self::USED_GRACE_DAYS);

        $perCustomer = [];
        $unattributed = ['count30' => 0, 'value' => 0];
        $valid = 0;
        foreach ($rows as $row) {
            $value = abs((int) $row->amount);
            if ($value < $minSale) {
                continue;
            }
            $order = $row->reference_type === $orderType ? $orders->get((int) $row->reference_id) : null;
            $key = null;
            if ($order !== null) {
                if ($order->status === 'refunded' || $order->refunded_at !== null || $refunded->has((int) $order->id)) {
                    continue;
                }
                $tg = $order->botUser?->telegram_id;
                if ($used[$order->id] === false && $row->created_at->lt($grace)) {
                    continue;
                }
                // The reseller's own purchases (from credit, handed out by hand) are real sales of a seller who
                // has no sub-bot, but anyone can make them: they count as ONE customer, capped like any other,
                // and never as a distinct customer.
                $key = ($self !== null && $tg !== null && (string) $tg === (string) $self)
                    ? self::SELF_KEY
                    : ($tg !== null ? 't'.$tg : 'u'.$order->bot_user_id);
            }
            $valid++;
            $recent = $row->created_at->gte($since30);
            if ($key === null) {
                $unattributed['count30'] += $recent ? 1 : 0;
                $unattributed['value'] += $value;

                continue;
            }
            $perCustomer[$key] ??= ['count30' => 0, 'value' => 0];
            $perCustomer[$key]['count30'] += $recent ? 1 : 0;
            $perCustomer[$key]['value'] += $value;
        }

        $sales30 = $unattributed['count30'];
        $volume = $unattributed['value'];
        foreach ($perCustomer as $c) {
            $sales30 += min($c['count30'], $countCap);
            $volume += min($c['value'], $valueCap);
        }

        return ['sales30' => $sales30, 'volume90' => $volume, 'customers' => count(array_diff_key($perCustomer, [self::SELF_KEY => true])), 'valid90' => $valid];
    }

    /** Whole days the reseller's balance has been below zero, read off the ledger; 0 when unknown. */
    public static function overdueDays(Reseller $reseller): int
    {
        if ((int) $reseller->credit >= 0) {
            return 0;
        }
        $lastOk = ResellerTransaction::where('reseller_id', $reseller->id)->where('balance_after', '>=', 0)->max('id');
        $first = ResellerTransaction::where('reseller_id', $reseller->id)
            ->when($lastOk !== null, fn ($q) => $q->where('id', '>', $lastOk))
            ->orderBy('id')->first();

        return $first?->created_at ? (int) floor($first->created_at->diffInDays(now(), true)) : 0;
    }

    /** Compute and STORE the score (with its time); returns the breakdown. */
    public static function refresh(Reseller $reseller, ?Tenant $shop = null): array
    {
        $result = self::compute($reseller, $shop);
        $reseller->forceFill(['trust_score' => $result['score'], 'trust_computed_at' => now()])->save();

        return $result;
    }

    // ── the ladder ─────────────────────────────────────────────────────────────────────────────

    /**
     * The shop's levels from lowest to highest rank. Index = rank.
     *
     * @return Collection<int, ResellerLevel>
     */
    public static function ladder(Tenant|int $shop): Collection
    {
        $id = $shop instanceof Tenant ? (int) $shop->id : $shop;

        return ResellerLevel::where('tenant_id', $id)->get()
            ->sort(fn (ResellerLevel $a, ResellerLevel $b) => [(int) $a->min_score, $b->price_per_gb, $a->id] <=> [(int) $b->min_score, $a->price_per_gb, $b->id])
            ->values();
    }

    /** A level's rank on the ladder, or -1 for «no level». */
    public static function rankOf(?int $levelId, Collection $ladder): int
    {
        if ($levelId === null || $levelId <= 0) {
            return -1;
        }
        $i = $ladder->search(fn (ResellerLevel $l) => (int) $l->id === $levelId);

        return $i === false ? -1 : (int) $i;
    }

    /** The highest AUTOMATIC level a score reaches, or null. */
    public static function targetLevel(int $score, Collection $ladder): ?ResellerLevel
    {
        return $ladder->filter(fn (ResellerLevel $l) => $l->min_score !== null && (int) $l->min_score <= $score)->last();
    }

    /** The lowest automatic level ABOVE the reseller's current rank, if any. */
    public static function nextLevel(Reseller $reseller, Collection $ladder): ?ResellerLevel
    {
        $rank = self::rankOf($reseller->price_level_id, $ladder);

        return $ladder->filter(fn (ResellerLevel $l, int $i) => $i > $rank && $l->min_score !== null)->first();
    }

    /**
     * Move this reseller along the ladder according to their STORED score. Writes the level, the
     * grace clock and the audit line; the caller tells the reseller.
     *
     * @return array{direction:string, from:?ResellerLevel, to:?ResellerLevel, score:int}|null null = nothing changed
     */
    public static function applyLevel(Reseller $reseller, Tenant $shop): ?array
    {
        if ($reseller->level_locked || ! $reseller->isTrading() || $reseller->trust_score === null) {
            return null;
        }

        $ladder = self::ladder($shop);
        if ($ladder->whereNotNull('min_score')->isEmpty()) {
            return null;
        }

        $score = (int) $reseller->trust_score;
        $current = $reseller->price_level_id ? $ladder->firstWhere('id', (int) $reseller->price_level_id) : null;
        // A level the owner assigned by hand (no threshold) is off the ladder: it is neither taken away
        // nor swapped for a ladder level — that one may well be the dearer price.
        if ($current !== null && $current->min_score === null) {
            return null;
        }
        $target = self::targetLevel($score, $ladder);
        $currentRank = self::rankOf($current?->id, $ladder);
        $targetRank = self::rankOf($target?->id, $ladder);

        if ($targetRank > $currentRank) {
            return self::move($reseller, $shop, $current, $target, 'up', $score);
        }

        // Only a level on the automatic ladder can be lost: an owner-assigned one stays.
        $below = $current !== null && $current->min_score !== null && $score < (int) $current->min_score;
        if (! $below) {
            if ($reseller->level_below_since !== null) {
                $reseller->forceFill(['level_below_since' => null])->save();
            }

            return null;
        }

        $grace = self::settings($shop)['grace_days'];
        if ($reseller->level_below_since === null) {
            $reseller->forceFill(['level_below_since' => now()])->save();
        }
        if ($grace > 0 && $reseller->level_below_since->gt(now()->subDays($grace))) {
            return null;
        }

        return self::move($reseller, $shop, $current, $target, 'down', $score);
    }

    private static function move(Reseller $reseller, Tenant $shop, ?ResellerLevel $from, ?ResellerLevel $to, string $direction, int $score): array
    {
        $reseller->forceFill(['price_level_id' => $to?->id, 'level_below_since' => null])->save();
        AuditLog::record($shop->id, 'reseller.level_auto', null, $reseller, [
            'direction' => $direction,
            'from' => $from?->name,
            'to' => $to?->name,
            'score' => $score,
        ]);

        return ['direction' => $direction, 'from' => $from, 'to' => $to, 'score' => $score];
    }

    /** What the reseller is told in the shop's bot after an automatic move. */
    public static function moveNotice(array $move): string
    {
        $to = $move['to']?->name;

        return $move['direction'] === 'up'
            ? "🎉 تبریک! امتیاز اعتماد شما به {$move['score']} رسید و به سطح «{$to}» ارتقا یافتید.\nقیمت‌های سطح جدید از خرید بعدی اعمال می‌شود."
            : "⚠️ امتیاز اعتماد شما {$move['score']} است و چند روز زیر حد سطح قبلی ماند؛ سطح شما "
                .($to !== null ? "به «{$to}» تغییر کرد." : 'برداشته شد.')
                ."\nبا فروش بیشتر و تسویهٔ به‌موقع اعتبار، دوباره ارتقا می‌یابید. جزئیات: «سطح من».";
    }

    // ── panels gated by level ──────────────────────────────────────────────────────────────────

    /** The panel `meta` key holding the level id a panel requires of resellers. */
    public const PANEL_KEY = 'min_level_id';

    /**
     * Panels of this reseller's shop that require a level the reseller has not reached. Their
     * existing services keep working: this feeds only what they can be SOLD (ServiceTargets,
     * the reseller buy screen, the API catalogue).
     *
     * @return list<int>
     */
    public static function gatedPanels(Reseller $reseller): array
    {
        $shopId = (int) $reseller->parent_tenant_id;
        if ($shopId <= 0) {
            return [];
        }
        $gated = Panel::where('tenant_id', $shopId)->get(['id', 'meta'])
            ->filter(fn (Panel $p) => (int) ($p->meta[self::PANEL_KEY] ?? 0) > 0);
        if ($gated->isEmpty()) {
            return [];
        }

        $ladder = self::ladder($shopId);
        $mine = self::rankOf($reseller->price_level_id, $ladder);
        $out = [];
        foreach ($gated as $panel) {
            $need = self::rankOf((int) $panel->meta[self::PANEL_KEY], $ladder);
            if ($need >= 0 && $mine < $need) {
                $out[] = (int) $panel->id;
            }
        }

        return $out;
    }

    // ── the screens' text ──────────────────────────────────────────────────────────────────────

    /** «🎖 سطح من» — shared by the reseller's screen and the owner's card. */
    public static function levelText(Reseller $reseller, bool $forOwner = false): string
    {
        $shop = $reseller->parentTenant;
        $result = self::compute($reseller, $shop);
        $stored = $reseller->trust_score;
        $ladder = $shop ? self::ladder($shop) : collect();
        $level = $reseller->priceLevel;

        $lines = [
            '🎖 امتیاز اعتماد: '.Num::persian((string) $result['score']).' از '.Num::persian('100')
                .($stored !== null && (int) $stored !== $result['score'] ? ' (ثبت‌شده: '.Num::persian((string) $stored).')' : ''),
            self::bar($result['score']),
            '🏅 سطح فعلی: '.($level ? $level->name.($level->min_score !== null ? ' (از امتیاز '.Num::persian((string) $level->min_score).')' : '') : 'بدون سطح'),
        ];
        if ($result['banned']) {
            $lines[] = '⛔️ حساب مسدود است؛ امتیاز صفر محاسبه می‌شود.';
        }
        if ($reseller->level_locked) {
            $lines[] = '🔒 سطح شما توسط مدیر قفل شده و خودکار تغییر نمی‌کند.';
        }

        $next = self::nextLevel($reseller, $ladder);
        if ($next !== null) {
            $need = max(0, (int) $next->min_score - $result['score']);
            $lines[] = '⬆️ سطح بعدی: '.$next->name.' (حداقل '.Num::persian((string) $next->min_score).')'
                .($need > 0 ? ' — '.Num::persian((string) $need).' امتیاز دیگر لازم است' : ' — شرایطش را دارید؛ در بررسی روزانه ارتقا می‌یابید');
            if ($need > 0) {
                $gaps = collect($result['parts'])->sortByDesc(fn ($p) => $p['max'] - $p['points'])->take(2);
                $tips = $gaps->filter(fn ($p) => $p['max'] - $p['points'] >= 1)->map(fn ($p) => $p['label'])->values();
                if ($tips->isNotEmpty()) {
                    $lines[] = '💡 بیشترین جای رشد: '.$tips->implode('، ');
                }
            }
        } elseif ($ladder->whereNotNull('min_score')->isNotEmpty()) {
            $lines[] = '🏆 بالاترین سطح خودکار را دارید.';
        }
        if ($shop !== null && $forOwner) {
            $auto = self::settings($shop)['auto_level'];
            $lines[] = '🤖 سطح خودکار: '.($auto ? 'روشن' : 'خاموش');
            if ($reseller->level_below_since !== null) {
                $lines[] = '⏳ زیر حد سطح از '.Jalali::date($reseller->level_below_since);
            }
        }

        $lines[] = '';
        $lines[] = '📊 جزئیات امتیاز';
        foreach ($result['parts'] as $part) {
            $lines[] = $part['label'].': '.Num::persian((string) round($part['points'], 1)).' از '.Num::persian((string) round($part['max'], 1))
                .' — '.$part['detail'];
        }

        $lines = [...$lines, '', ...self::panelLines($reseller, $ladder)];
        $at = $reseller->trust_computed_at;
        $lines[] = '';
        $lines[] = '🕒 آخرین محاسبهٔ ثبت‌شده: '.($at ? Jalali::dateTime($at) : '—');

        return "🎖 سطح من\n━━━━━━━━━━━━━━\n".implode("\n", $lines);
    }

    /** @return list<string> */
    private static function panelLines(Reseller $reseller, Collection $ladder): array
    {
        $shopId = (int) $reseller->parent_tenant_id;
        $panels = $shopId > 0
            ? Panel::where('tenant_id', $shopId)->get(['id', 'name', 'meta'])->filter(fn (Panel $p) => (int) ($p->meta[self::PANEL_KEY] ?? 0) > 0)
            : collect();
        if ($panels->isEmpty()) {
            return [];
        }
        $gated = self::gatedPanels($reseller);
        $lines = ['🖥 سرورهای وابسته به سطح'];
        foreach ($panels as $panel) {
            $need = $ladder->firstWhere('id', (int) $panel->meta[self::PANEL_KEY]);
            $lines[] = (in_array((int) $panel->id, $gated, true) ? '🔒 ' : '🔓 ').$panel->name
                .($need ? ' — از سطح «'.$need->name.'»' : '');
        }

        return $lines;
    }

    private static function bar(int $score): string
    {
        $filled = (int) round($score / 10);

        return str_repeat('▰', $filled).str_repeat('▱', 10 - $filled);
    }
}
