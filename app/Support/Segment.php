<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\CustomerSegment;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\RaffleEntry;
use App\Models\RaffleWinner;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * «Who should get this» — one vocabulary for every feature that addresses a group.
 *
 * A broadcast picks an audience, a mass wallet credit picks an audience, an outage notice picks an
 * audience, the user list filters by one. They were all reaching into BotHandlers for a static that
 * happened to live in the broadcast trait, which is why a job in app/Jobs had a `use App\Bot\
 * BotHandlers` at the top of it.
 *
 * ── A query, never a collection ─────────────────────────────────────────────────────────────
 *
 * Every method returns a builder rather than the users themselves. The broadcast job pages through
 * tens of thousands of rows and must never hold them in memory at once; the admin screens want a
 * `count()` and a first page. Materialising here would serve the small callers and break the one that
 * matters. It also means the audience is resolved when the scheduled broadcast FIRES rather than when
 * it was composed, which is the behaviour a seller expects from «send this to active users tomorrow».
 *
 * Banned users are excluded at the root, for every segment and every caller. It is the one rule that
 * must not be forgettable at a call site.
 *
 * Customers who blocked the bot are NOT excluded from users(): a mass wallet credit is money, not a
 * message, and the admin's customer list must still show them. Anything that SENDS asks reachable()
 * instead, which leaves them out — a message to them is a refused API call out of the same rate
 * budget everyone else waits behind (BroadcastReach).
 */
final class Segment
{
    /**
     * @return Builder<BotUser>
     */
    public static function users(Tenant $tenant, string $seg): Builder
    {
        return self::build(self::root($tenant), $seg, $tenant);
    }

    /**
     * The members of a segment a MESSAGE can reach: users() minus everyone who blocked the bot. The
     * broadcast job pages this and the broadcast screens count it, so the headcount the seller
     * confirms is the number of chats the send then goes to.
     *
     * @return Builder<BotUser>
     */
    public static function reachable(Tenant $tenant, string $seg): Builder
    {
        return self::build(self::root($tenant)->whereNull('blocked_bot_at'), $seg, $tenant);
    }

    /**
     * The members of a segment who have blocked the bot — exactly the rows reachable() leaves out,
     * so the confirm screen can say «۴٫۰۰۰ نفر — ۳٫۹۸۸ نفر ربات را بلاک کرده‌اند» before the send.
     *
     * @return Builder<BotUser>
     */
    public static function blocked(Tenant $tenant, string $seg): Builder
    {
        return self::build(self::root($tenant)->whereNotNull('blocked_bot_at'), $seg, $tenant);
    }

    /** @return Builder<BotUser> */
    private static function root(Tenant $tenant): Builder
    {
        return BotUser::where('tenant_id', $tenant->id)->where('is_banned', false);
    }

    /**
     * @param  Builder<BotUser>  $q
     * @return Builder<BotUser>
     */
    private static function build(Builder $q, string $seg, ?Tenant $tenant = null): Builder
    {
        // «aud:{id}» — a saved rule-based audience (CustomerSegments), evaluated live from its rules so
        // a broadcast pages exactly who matches when each page is read. An archived or foreign one
        // resolves to nobody — never to everybody.
        if (str_starts_with($seg, 'aud:')) {
            $rules = $tenant ? CustomerSegments::rulesOf($tenant, (int) substr($seg, 4)) : null;

            return $rules === null ? $q->whereRaw('1 = 0') : CustomerSegments::apply($q, $tenant, $rules);
        }

        // «group:{id}» keeps a group-targeted sales campaign expressible as a segment, so it can
        // be paged by the broadcast job like every other audience instead of being materialised.
        if (str_starts_with($seg, 'group:')) {
            return $q->where('group_id', (int) substr($seg, 6));
        }

        // «panel:{id}» — everyone with a live service on one panel, for an outage notice. Expressed
        // as a segment so the broadcast job pages it; EXISTS also means a customer with several
        // services on the panel is told once, not once per service.
        if (str_starts_with($seg, 'panel:')) {
            $panelId = (int) substr($seg, 6);

            return $q->whereHas('accounts', fn ($a) => $a->where('panel_id', $panelId)->where('status', 'active'));
        }

        // «plan:{id}» — everyone who has actually BOUGHT one product. The audience a seller wants
        // when a plan changes, when its server moves, or when there is a better version of the same
        // thing to offer the people who already chose it.
        //
        // sales() rather than any order: a pending invoice is not a customer, and a wallet top-up
        // carries no plan at all.
        if (str_starts_with($seg, 'plan:')) {
            $planId = (int) substr($seg, 5);

            return $q->whereHas('orders', fn ($o) => $o->where('plan_id', $planId)->sales());
        }

        // «raffle:{id}» — who entered one raffle and did not win it: the audience of its results.
        // A segment so the broadcast job pages it — a big raffle's entrants used to be plucked into
        // one id array and carried whole through the job payload. Not choosable from a screen
        // (isKnown() does not list it); the raffle's own draw is the one caller.
        if (str_starts_with($seg, 'raffle:')) {
            $raffleId = (int) substr($seg, 7);

            return $q->whereIn('id', RaffleEntry::where('raffle_id', $raffleId)->select('bot_user_id'))
                ->whereNotIn('id', RaffleWinner::where('raffle_id', $raffleId)->whereNull('replaced_at')->select('bot_user_id'));
        }

        return match ($seg) {
            'all' => $q,
            'active' => $q->whereHas('accounts', fn ($a) => $a->where('status', 'active')),
            'noactive' => $q->whereDoesntHave('accounts', fn ($a) => $a->where('status', 'active')),
            'expired' => $q->whereHas('accounts', fn ($a) => $a->where('status', 'expired')),
            // «noactive» minus everyone who never paid: the customers a shop actually lost. sales(),
            // so a free trial or an unpaid invoice is not a purchase; orders rather than accounts,
            // because a shop moved in from another bot has buyers whose services never came along.
            // Nobody who paid this week: a sale still in the build queue or waiting on a person has
            // no live service yet, and «we miss you» to somebody waiting for their order is the worst
            // message the shop could send them.
            'lapsed' => $q->whereHas('orders', fn ($o) => $o->sales())
                ->whereDoesntHave('orders', fn ($o) => $o->sales()->where('created_at', '>', now()->subDays(7)))
                ->whereDoesntHave('accounts', fn ($a) => $a->where('status', 'active')),
            'reseller' => $q->whereHas('reseller', fn ($r) => $r->where('status', 'active')),
            default => $q->whereRaw('0 = 1'),
        };
    }

    /**
     * What to call this audience on the confirm screen, so «send» is pressed knowingly.
     *
     * The tenant is optional and only needed for the audiences that name a ROW — a group, a server,
     * a product, an advert. Without it those used to render as «نامشخص», which is the one word a
     * confirmation screen must never show: «این پیام به نامشخص فرستاده شود؟» is not a question
     * anybody can answer, and a campaign targeted at a customer group asked exactly that.
     */
    public static function label(string $seg, ?Tenant $tenant = null): string
    {
        foreach (self::NAMED as $prefix => [$model, $column]) {
            if (! str_starts_with($seg, $prefix)) {
                continue;
            }

            $id = (int) substr($seg, strlen($prefix));
            $name = $tenant
                ? $model::where('tenant_id', $tenant->id)->whereKey($id)->value($column)
                : null;

            return self::PREFIX_LABELS[$prefix].' «'.($name ?: '#'.Num::persian($id)).'»';
        }

        if (str_starts_with($seg, 'raffle:')) {
            return 'شرکت‌کننده‌های قرعه‌کشی (به‌جز برنده‌ها)';
        }

        return match ($seg) {
            'all' => 'همه کاربران',
            'active' => 'دارای سرویس فعال',
            'noactive' => 'بدون سرویس فعال',
            'expired' => 'منقضی‌شده',
            'lapsed' => 'خریداران قبلی بدون سرویس فعال',
            'reseller' => 'نمایندگان',
            default => 'نامشخص',
        };
    }

    /**
     * Is this a segment this class can actually resolve?
     *
     * `users()` answers an unknown segment with `0 = 1` — an empty audience rather than everybody,
     * which is the safe direction — but a screen that lets one be CHOSEN should refuse it up front
     * instead of drawing a confirmation for a broadcast to nobody.
     */
    public static function isKnown(string $seg): bool
    {
        foreach (array_keys(self::NAMED) as $prefix) {
            if (str_starts_with($seg, $prefix) && (int) substr($seg, strlen($prefix)) > 0) {
                return true;
            }
        }

        return in_array($seg, self::FIXED, true);
    }

    /**
     * May this bot address this audience? isKnown(), minus the one that means nothing here.
     *
     * «🤝 نمایندگان» is the shop's resellers. A reseller's own sub-bot has none — its customers are
     * customers, and the resellers live in the parent — so the segment resolves to nobody there, and
     * offering it drew a confirm screen for a broadcast to zero people.
     */
    public static function availableIn(Tenant $tenant, string $seg): bool
    {
        return self::isKnown($seg) && ! ($seg === 'reseller' && $tenant->type === 'reseller');
    }

    /** The audiences that are a fixed list rather than one row of something. */
    public const FIXED = ['all', 'active', 'noactive', 'expired', 'lapsed', 'reseller'];

    /**
     * Audiences addressed by a row id: the prefix, the model it names, and the column to read.
     *
     * @var array<string, array{0:class-string<Model>, 1:string}>
     */
    private const NAMED = [
        'group:' => [UserGroup::class, 'name'],
        'aud:' => [CustomerSegment::class, 'name'],
        'panel:' => [Panel::class, 'name'],
        'plan:' => [Plan::class, 'name'],
    ];

    /** @var array<string, string> */
    private const PREFIX_LABELS = [
        'group:' => 'گروه',
        'aud:' => 'مخاطب',
        'panel:' => 'سرور',
        'plan:' => 'خریداران پلن',
    ];
}
