<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\CustomerSegment;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Rule-based customer audiences — one set of condition semantics for the preview, the count, the
 * «why does this customer match» explanation and every send that uses the audience.
 *
 * ── Rules ───────────────────────────────────────────────────────────────────────────────────
 *
 *   {match: all|any, conditions: [ {field, op, value}, …, {match, conditions: [ … ]} ]}
 *
 * One level of nested group under the top (MAX_DEPTH), at most MAX_CONDITIONS conditions in all.
 * Every field is a fixed, typed entry in FIELDS and is turned into a parameterised Eloquent clause —
 * no raw SQL from the rules, ever. Every query starts from this tenant's customers, so a rule cannot
 * reach another shop's rows whatever ids it names.
 *
 * ── Definitions the conditions rely on ──────────────────────────────────────────────────────
 *
 * A «purchase» is a sale (Order::sales(): paid/provisioning/active, amount > 0, not a wallet top-up,
 * not reseller stock). Refunded orders are NOT purchases here: a refunded sale leaves a customer's
 * count and spend. Purchase dates are the order's creation date, as the other customer reports.
 *
 * ── Live, not materialised ──────────────────────────────────────────────────────────────────
 *
 * An audience is evaluated when it is used, so a customer who buys a plan leaves «never
 * bought» on the next evaluation with nothing to sync. Editing an audience changes every
 * future use of it; archiving it makes it resolve to nobody, so a send scheduled against it delivers
 * to nobody rather than to a list the seller withdrew.
 */
final class CustomerSegments
{
    public const MAX_DEPTH = 2;

    public const MAX_CONDITIONS = 12;

    /**
     * field => [label, value type, operators]. Stored in rules: keys never renamed.
     *
     * Value types: int (a count or Toman), days, bool, category, plan.
     *
     * @var array<string, array{0:string, 1:string, 2:list<string>}>
     */
    public const FIELDS = [
        'purchases' => ['تعداد خرید', 'int', ['gte', 'lte', 'eq']],
        'total_spent' => ['جمع خرید (تومان)', 'int', ['gte', 'lte']],
        'first_purchase_days' => ['اولین خرید (روز پیش)', 'days', ['gte', 'lte']],
        'last_purchase_days' => ['آخرین خرید (روز پیش)', 'days', ['gte', 'lte']],
        'bought_category' => ['خرید از دسته', 'category', ['has', 'has_not']],
        'bought_plan' => ['خرید این پلن', 'plan', ['has', 'has_not']],
        'active_service' => ['سرویس فعال دارد', 'bool', ['is']],
        'expired_service' => ['سرویس منقضی دارد', 'bool', ['is']],
        'trial_taken' => ['تست رایگان گرفته', 'bool', ['is']],
        'joined_days' => ['عضویت (روز پیش)', 'days', ['gte', 'lte']],
        'referred' => ['با دعوت آمده', 'bool', ['is']],
        'open_ticket' => ['تیکت باز دارد', 'bool', ['is']],
        'wallet_balance' => ['موجودی کیف پول (تومان)', 'int', ['gte', 'lte']],
    ];

    public const OPS = [
        'gte' => 'دست‌کم', 'lte' => 'حداکثر', 'eq' => 'دقیقاً', 'is' => 'است', 'is_not' => 'نیست',
        'has' => 'دارد', 'has_not' => 'ندارد',
    ];

    /**
     * Check a rule set and return it normalised, or the list of what is wrong (Persian, actionable).
     *
     * @return array{0: ?array, 1: list<string>}
     */
    public static function validate(Tenant $tenant, mixed $rules): array
    {
        $errors = [];
        $count = 0;
        $clean = self::validateGroup($tenant, $rules, 1, $errors, $count);
        if ($count === 0) {
            $errors[] = 'دست‌کم یک شرط لازم است.';
        }
        if ($count > self::MAX_CONDITIONS) {
            $errors[] = 'حداکثر '.self::MAX_CONDITIONS.' شرط مجاز است.';
        }

        return [$errors === [] ? $clean : null, $errors];
    }

    /** @param list<string> $errors */
    private static function validateGroup(Tenant $tenant, mixed $group, int $depth, array &$errors, int &$count): ?array
    {
        if (! is_array($group) || ! isset($group['conditions']) || ! is_array($group['conditions'])) {
            $errors[] = 'قالب قانون‌ها درست نیست: یک گروه با «match» و «conditions» لازم است.';

            return null;
        }
        $match = ($group['match'] ?? 'all') === 'any' ? 'any' : 'all';
        $out = [];
        foreach ($group['conditions'] as $i => $c) {
            if (is_array($c) && isset($c['conditions'])) {
                if ($depth >= self::MAX_DEPTH) {
                    $errors[] = 'گروه تودرتو فقط تا یک سطح مجاز است.';

                    continue;
                }
                if ($sub = self::validateGroup($tenant, $c, $depth + 1, $errors, $count)) {
                    $out[] = $sub;
                }

                continue;
            }
            $count++;
            if ($cond = self::validateCondition($tenant, $c, $errors)) {
                $out[] = $cond;
            }
        }

        return ['match' => $match, 'conditions' => $out];
    }

    /** @param list<string> $errors */
    private static function validateCondition(Tenant $tenant, mixed $c, array &$errors): ?array
    {
        $field = is_array($c) ? (string) ($c['field'] ?? '') : '';
        if (! isset(self::FIELDS[$field])) {
            $errors[] = "شرط «{$field}» شناخته نیست. شرط‌های مجاز: ".implode('، ', array_keys(self::FIELDS));

            return null;
        }
        [$label, $type, $ops] = self::FIELDS[$field];
        $op = (string) ($c['op'] ?? '');
        if (! in_array($op, $ops, true)) {
            $errors[] = "«{$label}»: عملگر باید یکی از ".implode('، ', $ops).' باشد.';

            return null;
        }
        $value = $c['value'] ?? null;
        $source = OfferCode::source($tenant)->id;
        $ok = match ($type) {
            'int', 'days' => is_numeric($value) && (int) $value >= 0 && (int) $value <= 1_000_000_000,
            'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
            'category' => is_numeric($value) && Category::where('tenant_id', $source)->whereKey((int) $value)->exists(),
            'plan' => is_numeric($value) && Plan::where('tenant_id', $source)->whereKey((int) $value)->exists(),
            default => false,
        };
        if (! $ok) {
            $errors[] = "«{$label}»: مقدار «".(is_scalar($value) ? (string) $value : '?').'» معتبر نیست'
                .(in_array($type, ['category', 'plan'], true) ? ' (باید از همین فروشگاه باشد).' : '.');

            return null;
        }
        if ($type === 'bool') {
            $value = in_array($value, [true, 1, '1', 'true'], true);
        } elseif (in_array($type, ['int', 'days', 'category', 'plan'], true)) {
            $value = (int) $value;
        }

        return ['field' => $field, 'op' => $op, 'value' => $value];
    }

    /**
     * Narrow a customer query to the audience. The caller's query must already be this tenant's.
     *
     * @param  Builder<BotUser>  $query
     * @return Builder<BotUser>
     */
    public static function apply(Builder $query, Tenant $tenant, array $rules): Builder
    {
        return $query->where(fn (Builder $w) => self::applyGroup($w, $tenant, $rules));
    }

    private static function applyGroup(Builder $w, Tenant $tenant, array $group): void
    {
        $or = ($group['match'] ?? 'all') === 'any';
        foreach ($group['conditions'] ?? [] as $c) {
            $clause = isset($c['conditions'])
                ? fn (Builder $q) => self::applyGroup($q, $tenant, $c)
                : fn (Builder $q) => self::condition($q, $tenant, $c);
            $or ? $w->orWhere($clause) : $w->where($clause);
        }
    }

    private static function condition(Builder $q, Tenant $tenant, array $c): void
    {
        $v = $c['value'];
        $op = $c['op'];
        $cmp = ['gte' => '>=', 'lte' => '<=', 'eq' => '='][$op] ?? '=';
        $sales = fn () => Order::query()->whereColumn('orders.bot_user_id', 'bot_users.id')->where('orders.tenant_id', $tenant->id)->sales();
        $has = fn (Builder $q, string $rel, \Closure $f) => $op === 'has_not' ? $q->whereDoesntHave($rel, $f) : $q->whereHas($rel, $f);

        match ($c['field']) {
            'purchases' => $q->where($sales()->selectRaw('count(*)'), $cmp, (int) $v),
            'total_spent' => $q->where($sales()->selectRaw('coalesce(sum(orders.amount), 0)'), $cmp, (int) $v),
            // «first purchase at least N days ago» = its date is on or before now − N.
            'first_purchase_days' => $q->where($sales()->selectRaw('min(orders.created_at)'), $op === 'gte' ? '<=' : '>=', now()->subDays((int) $v)),
            'last_purchase_days' => $q->where($sales()->selectRaw('max(orders.created_at)'), $op === 'gte' ? '<=' : '>=', now()->subDays((int) $v)),
            'bought_category' => $has($q, 'orders', fn ($o) => $o->sales()->whereHas('plan', fn ($p) => $p->where('category_id', (int) $v))),
            'bought_plan' => $has($q, 'orders', fn ($o) => $o->sales()->where('plan_id', (int) $v)),
            'active_service' => $v
                ? $q->whereHas('accounts', fn ($a) => $a->where('status', 'active')->where(fn ($e) => $e->whereNull('expires_at')->orWhere('expires_at', '>', now())))
                : $q->whereDoesntHave('accounts', fn ($a) => $a->where('status', 'active')->where(fn ($e) => $e->whereNull('expires_at')->orWhere('expires_at', '>', now()))),
            'expired_service' => $v
                ? $q->whereHas('accounts', fn ($a) => $a->where(fn ($e) => $e->where('status', 'expired')->orWhere('expires_at', '<=', now())))
                : $q->whereDoesntHave('accounts', fn ($a) => $a->where(fn ($e) => $e->where('status', 'expired')->orWhere('expires_at', '<=', now()))),
            'trial_taken' => $v
                ? $q->whereHas('orders', fn ($o) => JsonFlag::isTrue($o, 'orders.meta->trial'))
                : $q->whereDoesntHave('orders', fn ($o) => JsonFlag::isTrue($o, 'orders.meta->trial')),
            'joined_days' => $q->where('bot_users.created_at', $op === 'gte' ? '<=' : '>=', now()->subDays((int) $v)),
            'referred' => $v ? $q->whereNotNull('bot_users.referrer_id') : $q->whereNull('bot_users.referrer_id'),
            'open_ticket' => $v
                ? $q->whereHas('tickets', fn ($t) => $t->whereIn('status', ['open', 'pending'])->notArchived())
                : $q->whereDoesntHave('tickets', fn ($t) => $t->whereIn('status', ['open', 'pending'])->notArchived()),
            'wallet_balance' => $q->where('bot_users.wallet_balance', $cmp, (int) $v),
        };
    }

    /**
     * This tenant's customers in the audience (banned excluded, as every audience in the bot).
     *
     * @return Builder<BotUser>
     */
    public static function members(Tenant $tenant, array $rules): Builder
    {
        return self::apply(BotUser::where('bot_users.tenant_id', $tenant->id)->where('bot_users.is_banned', false), $tenant, $rules);
    }

    /**
     * Who the audience is and who a message would reach: the people who have not blocked the bot.
     *
     * @return array{matching:int, reachable:int, blocked_the_bot:int, counted_at:string}
     */
    public static function preview(Tenant $tenant, array $rules): array
    {
        $matching = self::members($tenant, $rules)->count();
        $blocked = self::members($tenant, $rules)->whereNotNull('bot_users.blocked_bot_at')->count();

        return [
            'matching' => $matching,
            'reachable' => max(0, $matching - $blocked),
            'blocked_the_bot' => $blocked,
            'counted_at' => now()->toIso8601String(),
        ];
    }

    /** @return list<array{id:int, name:string}> a small sample for an admin, newest first */
    public static function sample(Tenant $tenant, array $rules, int $limit = 5): array
    {
        return self::members($tenant, $rules)->latest('bot_users.id')->limit(max(1, min(10, $limit)))
            ->get(['bot_users.id', 'bot_users.first_name', 'bot_users.username', 'bot_users.telegram_id'])
            ->map(fn (BotUser $u) => ['id' => (int) $u->id, 'name' => ShopAnalytics::personLabel($u)])->all();
    }

    /**
     * Why one customer is (or is not) in the audience: each top-level condition, matched or not.
     *
     * @return list<array{condition:string, matches:bool}>
     */
    public static function explain(Tenant $tenant, array $rules, BotUser $user): array
    {
        $out = [];
        foreach ($rules['conditions'] ?? [] as $c) {
            $single = ['match' => 'all', 'conditions' => [$c]];
            $out[] = [
                'condition' => isset($c['conditions']) ? self::describeGroup($tenant, $c) : self::describe($tenant, $c),
                'matches' => self::members($tenant, $single)->whereKey($user->id)->exists(),
            ];
        }

        return $out;
    }

    /** One condition in plain Persian, the way the admin screens and previews show it. */
    public static function describe(Tenant $tenant, array $c): string
    {
        [$label, $type] = self::FIELDS[$c['field']] ?? ['?', 'int'];
        $v = $c['value'];
        $value = match ($type) {
            'bool' => $v ? 'بله' : 'خیر',
            'category' => '«'.(Category::whereKey((int) $v)->value('name') ?? '#'.$v).'»',
            'plan' => '«'.(Plan::whereKey((int) $v)->value('name') ?? '#'.$v).'»',
            'days' => Num::persian((string) $v).' روز',
            default => Num::persian(number_format((int) $v)),
        };

        return $type === 'bool' ? $label.': '.$value : $label.' '.(self::OPS[$c['op']] ?? $c['op']).' '.$value;
    }

    private static function describeGroup(Tenant $tenant, array $g): string
    {
        $parts = array_map(fn ($c) => isset($c['conditions']) ? '(…)' : self::describe($tenant, $c), $g['conditions'] ?? []);

        return '('.implode(($g['match'] ?? 'all') === 'any' ? ' یا ' : ' و ', $parts).')';
    }

    /** The audience's rules, or null when it is archived or not this shop's. */
    public static function rulesOf(Tenant $tenant, int $segmentId): ?array
    {
        $s = CustomerSegment::where('tenant_id', $tenant->id)->whereKey($segmentId)->where('status', CustomerSegment::ACTIVE)->first();

        // An audience with no condition left is nobody, never everybody: an empty AND group would
        // otherwise match every customer of the shop.
        return $s && ($s->rules['conditions'] ?? []) !== [] ? (array) $s->rules : null;
    }
}
