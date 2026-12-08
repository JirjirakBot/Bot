<?php

namespace App\Services;

use App\Jobs\NotifyServicesRemovedJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Support\MoneyInFlight;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What goes when a panel goes — and what a seller has to be told before it does.
 *
 * Deleting a panel already removed the bot's record of every service on it, because
 * `accounts.panel_id` cascades. What it left behind was the paperwork: the ORDERS those services
 * came from, still listed in «سوابق خرید» and still counted in the shop's revenue, now pointing at
 * services that no longer exist; and the PRODUCTS that could only ever be sold on that panel, still
 * on the storefront, still buyable, and now failing at provision because the only server they name
 * is gone.
 *
 * ── Why this is three choices and not one ───────────────────────────────────────────────────
 *
 * The three are genuinely different decisions, and the destructive one is destructive in a way the
 * others are not. Removing the panel is operational. Removing the dead products is tidying — nobody
 * wants to sell a plan that cannot be provisioned. Removing the ORDERS deletes the shop's own sales
 * history for that server: the revenue is gone from the digest, from the stats screen and from every
 * report, and the payments cascade with them. A seller migrating between panels almost never wants
 * that; a seller who set up a test panel, sold three services to themselves and wants it gone always
 * does. So it is offered, named plainly, and never the default.
 *
 * ── What is deliberately NOT swept ──────────────────────────────────────────────────────────
 *
 * Pending orders that never reached provisioning have no account, so nothing ties them to a panel
 * except a location id in their `meta` — a JSON lookup whose portability across SQLite and MySQL is
 * not worth buying here, given `bot:purge` already deletes unpaid orders after three days. And a
 * product sellable on this panel AND another survives: it is not dead, it just got smaller.
 */
final class PanelTeardown
{
    /**
     * Account statuses that are still somebody's working service — and so block a panel delete.
     *
     * `disabled` is on the list because an admin-disabled service is one tap from being re-enabled;
     * cascading it away is exactly as final as cascading an active one. `expired` is not: a lapsed
     * service on a server being retired is the case sellers delete panels for.
     */
    public const LIVE = ['active', 'limited', 'disabled'];

    /** How many accounts one step of forceRun() takes — each step its own short transaction. */
    public const STEP = 500;

    /** How many of one person's service names a notice lists before it counts the rest. */
    public const NOTICE_NAMES = 8;

    /** Telegram refuses a message longer than this (UTF-16 code units, after entities). */
    private const TELEGRAM_LIMIT = 4096;

    /**
     * Every account on this panel, whichever bot sold it.
     *
     * Across tenants on purpose: a reseller sub-bot sells on its parent's panels, but its customers'
     * accounts carry the SUB-bot's tenant_id — so the parent admin's delete, running in the parent's
     * tenant context, would see none of them through the BelongsToTenant scope, and
     * `accounts.panel_id` being cascadeOnDelete would take them all. The panel itself is already
     * confined to the shop that owns it by the caller (`$tenant->panels()->find()`).
     */
    public static function accounts(Panel $panel): Builder
    {
        return Account::acrossTenants()->where('panel_id', $panel->id);
    }

    /**
     * Services on this panel that a delete would destroy while someone still uses them.
     */
    public static function liveServices(Panel $panel): int
    {
        return self::accounts($panel)->whereIn('status', self::LIVE)->count();
    }

    /**
     * What each option would remove, without removing anything.
     *
     * Counted before the delete rather than reported after it, because these numbers are the whole
     * content of the confirmation: «۴۱۲ سرویس» and «۲ سرویس» are the same screen and very different
     * decisions.
     *
     * `active` counts every LIVE service (see {@see LIVE}), and `reseller` how many of the accounts
     * belong to reseller sub-bots' customers — both across tenants, for the reason on accounts().
     *
     * @return array{accounts:int, active:int, reseller:int, orders:int, revenue:int, plans:int, planNames:list<string>}
     */
    public static function preview(Panel $panel): array
    {
        $orders = self::orders($panel);
        $plans = self::deadPlans($panel);

        return [
            'accounts' => self::accounts($panel)->count(),
            'active' => self::liveServices($panel),
            'reseller' => self::accounts($panel)->where('tenant_id', '!=', $panel->tenant_id)->count(),
            'orders' => $orders->count(),
            // The figure that makes the consequence concrete. An order count means nothing to a
            // seller; «۱۲٬۴۰۰٬۰۰۰ تومان از سوابق فروش پاک می‌شود» means exactly one thing.
            'revenue' => (int) Order::whereIn('id', $orders)->sales()->sum('amount'),
            'plans' => $plans->count(),
            'planNames' => Plan::whereIn('id', $plans)->pluck('name')->all(),
        ];
    }

    /**
     * Remove the panel, and whatever else the seller asked for.
     *
     * Order matters and is not obvious: the orders are collected FIRST, because they are identified
     * through their accounts and the panel's delete cascades those accounts away. Collect after and
     * the set is always empty — the sweep would silently do nothing and report success.
     *
     * Claimed: the panel row is locked first and the work happens only if it is still there, so a
     * second tap that lands while the first is running finds nothing and reports null — instead of
     * deleting nothing a second time and auditing it as if it had.
     *
     * @return array{accounts:int, orders:int, plans:int}|null null when the panel was already gone
     */
    public static function run(Panel $panel, bool $withOrders = false, bool $withPlans = false): ?array
    {
        return DB::transaction(function () use ($panel, $withOrders, $withPlans): ?array {
            if (! Panel::whereKey($panel->id)->lockForUpdate()->exists()) {
                return null;
            }
            $orderIds = $withOrders ? self::orders($panel)->all() : [];
            $planIds = $withPlans ? self::deadPlans($panel)->all() : [];
            $accounts = self::accounts($panel)->count();

            $panel->delete();

            // Payments and accounts cascade from the order; `orders.plan_id` is nullOnDelete, so a
            // surviving order simply loses the name of what it was for rather than vanishing with it.
            if ($orderIds !== []) {
                Order::whereIn('id', $orderIds)->delete();
            }
            if ($planIds !== []) {
                // A mass delete fires no model events, so Plan's `deleting` hook does not run here.
                DiscountCode::retireForDeletedPlans($planIds);
                // …nor does the stock release: unsold items go, sold ones stay with their buyers.
                $stock = Plan::releaseStock($planIds);
                Plan::whereIn('id', $planIds)->delete();
                AuditLog::record($panel->tenant_id, 'plan.deleted', null, $panel, ['plans' => count($planIds), 'with_panel' => true] + array_filter($stock));
            }

            return ['accounts' => $accounts, 'orders' => count($orderIds), 'plans' => count($planIds)];
        });
    }

    /**
     * What a delete WITHOUT moving the services takes beyond the ordinary one — counted, not done.
     *
     * `reseller` is how many of the LIVE services belong to reseller sub-bots' customers — beside
     * `live`, like with like (preview()'s own `reseller` counts the expired ones too). The in-flight
     * counts are inFlight()'s.
     *
     * @return array{live:int, customers:int, reseller:int, inFlight:int}
     */
    public static function forcePreview(Panel $panel): array
    {
        $live = fn (): Builder => self::accounts($panel)->whereIn('status', self::LIVE);
        $money = self::inFlight($panel);

        return [
            'live' => $live()->count(),
            'customers' => $live()->distinct()->count('bot_user_id'),
            'reseller' => $live()->where('tenant_id', '!=', $panel->tenant_id)->count(),
            'inFlight' => $money['services'],
        ];
    }

    /**
     * How much money is still on its way to something this panel's delete takes with it.
     *
     * `services`: accounts on the panel — EVERY one, expired included, since they cascade just the
     * same — with an order holding money for them (MoneyInFlight): a renewal receipt waiting, a paid
     * top-up being built. Those orders can only fail once the panel is gone, and the
     * seller has to settle them by hand, so both deletes name them before the tap.
     *
     * @return array{services:int}
     */
    public static function inFlight(Panel $panel): array
    {
        $tenants = self::accounts($panel)->distinct()->pluck('tenant_id')->map(fn ($id) => (int) $id)->all();
        $held = $tenants === [] ? [] : MoneyInFlight::accountIds($tenants);

        return [
            'services' => $held === [] ? 0 : self::accounts($panel)->whereIn('id', $held)->count(),
        ];
    }

    /**
     * Remove the panel together with the live services still on it, without moving them.
     *
     * For the server that is gone, or whose customers the seller has already rebuilt elsewhere by
     * hand: moving is then impossible or pointless, and the ordinary delete refusing over them left
     * the panel undeletable for ever. The seller asks for this on a screen that has named every
     * consequence (PanelScreen::forceConfirm); this is the doing of it — in a queued job
     * (DeletePanelJob), never inside the admin's webhook.
     *
     * ── Nothing is sent to the panel ────────────────────────────────────────────────────────
     *
     * The users stay on the server exactly as they are. The usual reason for this delete is that the
     * server cannot be reached, and one unreachable call per service would hold the job for minutes
     * and then half-finish; and a seller who still has the server can delete them there.
     *
     * ── In steps, and resumable ─────────────────────────────────────────────────────────────
     *
     * One transaction for a whole panel was hundreds of audit rows and a cascade of every account
     * under a 30-second webhook: a big panel timed out, rolled everything back and said nothing. So
     * the panel is switched off first (nobody buys onto it while it is taken apart), and then STEP
     * accounts at a time go in their own short transaction: their audit rows (one INSERT —
     * MoneyInFlight::recordDeletions), their orders if asked, and the accounts themselves. The last
     * transaction removes the panel. Every step re-locks the panel row and
     * stops if it is gone, so two runs never both write a trail; and what the finished steps
     * gathered for the notices is kept (Cache, per panel) after each commit, so a run killed half-way
     * resumes where it stopped without forgetting the people it had already reached.
     *
     * ── What is kept ────────────────────────────────────────────────────────────────────────
     *
     * Every live service gets the same audit row any other account delete writes — before its row
     * goes, so the snapshot still has the link a customer pastes when «it stopped working», and
     * «who deleted my service?» has an answer. `$operator` is the admin console's user: its rows
     * say `platform:panel` and name them, rather than an anonymous `admin:panel`.
     *
     * ── Who is told ─────────────────────────────────────────────────────────────────────────
     *
     * With `$notify`, every customer who lost a service gets one message — through the bot they
     * actually use (the BotUser's own: a reseller's customer through the reseller's bot). Queued
     * after the last commit; with `$notify` off, nobody is written to at all.
     *
     * @return array{accounts:int, orders:int, plans:int, live:int, notified:int}|null null when the panel was already gone
     */
    public static function forceRun(Panel $panel, ?int $actor, bool $withOrders = false, bool $withPlans = false, bool $notify = true, ?int $operator = null): ?array
    {
        $panelId = (int) $panel->id;
        $key = self::progressKey($panelId);
        $state = Cache::get($key) ?? ['accounts' => 0, 'live' => 0, 'orders' => 0, 'services' => []];
        $who = [
            'by' => $operator !== null ? 'platform:panel' : 'admin:panel',
            'actor' => $actor,
            'reason' => 'its panel «'.$panel->name.'» was deleted without moving its services',
            'extra' => ['panel' => (string) $panel->name, 'panel_deleted' => false] + ($operator !== null ? ['user_id' => $operator] : []),
        ];

        // Off sale before anything else, so nothing is sold onto it while it is taken apart.
        Panel::whereKey($panelId)->update(['status' => 'disabled']);

        while (true) {
            $step = DB::transaction(function () use ($panelId, $withOrders, $who, $state): ?array {
                $locked = Panel::whereKey($panelId)->lockForUpdate()->first();

                return $locked ? self::takeAccounts($locked, $withOrders, $who, $state) : null;
            });
            if ($step === null || $step[0] === 0) {
                break;
            }
            $state = $step[1];
            Cache::put($key, $state, now()->addDay());
        }

        $last = DB::transaction(function () use ($panelId, $actor, $withOrders, $withPlans, $who, $state): ?array {
            $locked = Panel::whereKey($panelId)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }
            // Anything that reached the panel after the steps above (it was switched off first;
            // this is the backstop, so nothing is ever cascaded without its row).
            do {
                [$taken, $state] = self::takeAccounts($locked, $withOrders, $who, $state);
            } while ($taken > 0);
            // The orders went with their accounts, step by step.
            $removed = self::run($locked, false, $withPlans);

            return [$removed, $state];
        });
        Cache::forget($key);
        if ($last !== null && $last[0] !== null) {
            [$removed, $state] = $last;
        } elseif ($state['accounts'] > 0) {
            // Somebody else removed the panel between our steps: the services this run did take
            // are gone all the same, and their people are still owed the word.
            $removed = ['plans' => 0];
        } else {
            return null;
        }

        $notified = $notify ? NotifyServicesRemovedJob::fanOut(self::notices($state)) : 0;

        return [
            'accounts' => $state['accounts'],
            'orders' => $state['orders'],
            'plans' => $removed['plans'],
            'live' => $state['live'],
            'notified' => $notified,
        ];
    }

    /** Where forceRun() keeps what its finished steps gathered, until the panel is gone. */
    private static function progressKey(int $panelId): string
    {
        return 'panel-teardown:'.$panelId;
    }

    /**
     * One step: the next STEP accounts on the panel, live or expired — audited (the live ones),
     * noted for their owners' notices, their orders deleted if asked, and gone.
     *
     * @param  array{by:string, actor:int|null, reason:string, extra:array<string, mixed>}  $who
     * @param  array<string, mixed>  $state
     * @return array{0:int, 1:array<string, mixed>} how many accounts went, and the state after
     */
    private static function takeAccounts(Panel $panel, bool $withOrders, array $who, array $state): array
    {
        $accounts = self::accounts($panel)->orderBy('id')->limit(self::STEP)->lockForUpdate()->get();
        if ($accounts->isEmpty()) {
            return [0, $state];
        }

        $live = $accounts->filter(fn (Account $a) => in_array($a->status, self::LIVE, true))->values();
        MoneyInFlight::recordDeletions($live, $who['by'], $who['actor'], $who['reason'], $who['extra']);

        // Across tenants: a reseller's customer belongs to the reseller's bot, and the shop admin's
        // context would hide them. Keyed by the PERSON's own bot — an older API order can sit under
        // the shop while its customer is the reseller's, and the shop's bot is a chat they never had.
        $owners = BotUser::acrossTenants()->whereIn('id', $live->pluck('bot_user_id')->filter()->unique())
            ->get(['id', 'tenant_id', 'telegram_id', 'is_banned'])->keyBy('id');
        foreach ($live as $account) {
            $owner = $owners->get($account->bot_user_id);
            if (! $owner || (int) $owner->telegram_id <= 0 || $owner->is_banned) {
                continue;
            }
            $entry = $state['services'][(int) $owner->tenant_id][(int) $owner->telegram_id] ?? ['names' => [], 'count' => 0];
            $entry['count']++;
            $name = Ui::label($account->displayName(), 40);
            if (count($entry['names']) < self::NOTICE_NAMES && ! in_array($name, $entry['names'], true)) {
                $entry['names'][] = $name;
            }
            $state['services'][(int) $owner->tenant_id][(int) $owner->telegram_id] = $entry;
        }

        // Payments and accounts cascade from the order. Only the shop's own orders, as ever.
        if ($withOrders) {
            $orderIds = $accounts->pluck('order_id')->filter()->unique()->values()->all();
            if ($orderIds !== []) {
                $state['orders'] += Order::acrossTenants()->where('tenant_id', $panel->tenant_id)->whereIn('id', $orderIds)->delete();
            }
        }
        Account::acrossTenants()->whereIn('id', $accounts->modelKeys())->delete();

        $state['accounts'] += $accounts->count();
        $state['live'] += $live->count();

        return [$accounts->count(), $state];
    }

    /**
     * One message per person per bot, whatever they lost — two services on the same
     * server are one notice, not two.
     *
     * Bounded, because Telegram refuses anything over 4096 characters and does not say so twice: an
     * API reseller with three hundred services got one implode of every name, which was refused,
     * not retried, and counted as told. The first NOTICE_NAMES names are listed and the rest counted.
     *
     * Plain text on purpose: service names are whatever the customer or the seller
     * typed, and an HTML parse mode would turn a stray «<» into a refused send.
     *
     * @param  array<string, mixed>  $state
     * @return array<int, array<int, string>> tenant id => chat id => text
     */
    private static function notices(array $state): array
    {
        $out = [];
        foreach ($state['services'] as $tenantId => $chats) {
            foreach ($chats as $chatId => $services) {
                $out[$tenantId][$chatId] = self::fit(implode("\n", self::noticeLines($services)));
            }
        }

        return $out;
    }

    /**
     * @param  array{names:list<string>, count:int}|null  $services
     * @return list<string>
     */
    private static function noticeLines(?array $services): array
    {
        $lines = [];
        $count = (int) ($services['count'] ?? 0);
        if ($count === 1) {
            $lines[] = '🗑 سرویس «'.$services['names'][0].'» حذف شد.';
        } elseif ($count > 1) {
            $more = $count - count($services['names']);
            $lines[] = '🗑 این سرویس‌های شما حذف شد: «'.implode('»، «', $services['names']).'»'
                .($more > 0 ? ' و '.Num::persian((string) $more).' سرویس دیگر' : '').'.';
        }
        $lines[] = '';
        if ($count === 1) {
            $lines[] = 'سرور این سرویس از فروشگاه حذف شده؛ دیگر در «سرویس‌های من» نیست و از ربات تمدید نمی‌شود.';
        } elseif ($count > 1) {
            $lines[] = 'سرور این سرویس‌ها از فروشگاه حذف شده؛ دیگر در «سرویس‌های من» نیستند و از ربات تمدید نمی‌شوند.';
        }
        $lines[] = 'برای پیگیری از «پشتیبانی» به ما پیام دهید.';

        return $lines;
    }

    /** The backstop under the caps above: never more than Telegram takes. */
    private static function fit(string $text): string
    {
        $units = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);

        // 2 000 code points are at most 4 000 UTF-16 units, whatever they are.
        return $units <= self::TELEGRAM_LIMIT ? $text : mb_substr($text, 0, 2000).'…';
    }

    /**
     * Orders whose service lived on this panel.
     *
     * Through the ACCOUNT rather than through the order's own `meta.location_id`, because a service
     * that has been migrated between panels rewrites the account and not the order — so the account
     * is the only record of where the service actually ended up.
     *
     * @return Collection<int,int>
     */
    private static function orders(Panel $panel): Collection
    {
        return Order::where('tenant_id', $panel->tenant_id)
            ->whereHas('account', fn ($a) => $a->where('panel_id', $panel->id))
            ->pluck('id');
    }

    /**
     * Products that this panel is the ONLY way to sell.
     *
     * A plan offered on this panel and another is not dead — losing one of its servers leaves it
     * smaller, not unsellable — so it survives, and the storefront simply stops offering that
     * location. A plan with no locations at all (a manual/pooled product) was never tied to a panel
     * and is untouched by the `whereHas` below.
     *
     * @return Collection<int,int>
     */
    private static function deadPlans(Panel $panel): Collection
    {
        return Plan::where('tenant_id', $panel->tenant_id)
            ->whereHas('locations', fn ($q) => $q->where('panel_id', $panel->id))
            ->whereDoesntHave('locations', fn ($q) => $q->where('panel_id', '!=', $panel->id))
            ->pluck('id');
    }
}
