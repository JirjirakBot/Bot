<?php

namespace App\Services;

use App\Jobs\SyncPanelServicesJob;
use App\Models\Account;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Panels\Contracts\AttachesLocations;
use App\Panels\Contracts\GroupsClients;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Support\ClientGroup;
use App\Support\InboundMode;
use Throwable;

/**
 * Bring the services ALREADY SOLD on a panel in line with how the server is set up today — the
 * locations their plan sells, and the server's «گروه کاربری».
 *
 * ── Locations ─────────────────────────────────────────────────────────────────────────────────
 *
 * Provisioning reads a plan's ticks once, at creation: «📦 همهٔ تیک‌های پلن» builds a 3x-ui client
 * on every ticked inbound and never looks at it again. So a seller who added an inbound on the panel
 * and ticked it on the plan sold it to every new customer and to none of the old ones — and on the
 * shop that reported it, volume and unlimited services live on one 3x-ui panel under one admin
 * account, so the panel's own UI could not even say which clients should get it. On PasarGuard the
 * same tick is a group membership and reaches everybody at once; this is the bot doing that job for
 * a panel that has no such thing.
 *
 * Each service is compared with the plan it is on NOW — its latest renewal's plan, else the one it
 * was bought on — so a volume plan's new location goes to volume services only. Left alone, on
 * purpose:
 *
 *   · a plan with no usable tick on this panel. Provisioning widens that to the panel's whole set for
 *     a NEW sale; doing it to a service somebody already has is how an unlimited customer ends up on
 *     the volume server's locations;
 *   · free tests and emergency configs — a trial is pinned to what it was given;
 *   · a service the panel does not list, or that has vanished from it.
 *
 * Adding is the default and the only thing the automatic pass does. Taking a service OFF a location
 * its plan no longer ticks removes access a customer is using, so it is a separate, confirmed step,
 * never leaves a service on nothing, and is not offered at all under «📡 همهٔ لوکیشن‌های پنل»,
 * where there are no ticks to compare against.
 *
 * ── Groups ────────────────────────────────────────────────────────────────────────────────────
 *
 * New clients are created in the server's group (ThreeXuiAdapter::createAccount); this labels the
 * ones sold before. Only a client with no group, or one of this server's earlier names, is relabelled
 * — a group the seller set by hand in the panel is theirs. See ClientGroup.
 */
final class PanelServiceSync
{
    /** Panel meta switch: a new tick reaches the services already sold. Defaults ON. */
    public const AUTO = 'location_autosync';

    /**
     * Panel meta switch: an UNTICK reaches the services already sold as well. Defaults OFF.
     *
     * Off by default because it is the half that takes something away: a tick removed by a slip of
     * the thumb would cut customers off a location they are using. A seller who wants the plan to be
     * the single place a location is granted and withdrawn — «ای‌کاش وقتی تیک برداشته می‌شود روی همهٔ
     * کلاینت‌ها اعمال شود» — switches it on, and the same two-minute delay is then the window to put
     * the tick back.
     */
    public const AUTO_DETACH = 'location_autodetach';

    /** How long a tick waits, so a burst of taps on the plan screen becomes one pass. */
    public const AUTO_DELAY_SECONDS = 120;

    public function __construct(private readonly PanelAdapterFactory $adapters) {}

    /**
     * Can existing services be moved onto new locations here — a fan-out mode on a panel that can
     * attach? Not under «📌 لوکیشن ثابت» or «👤 کاربر الگو»: those place the NEXT services, and a
     * changed pick must not re-home every customer on the panel (InboundMode::syncsExisting()).
     */
    public static function locationsSupported(?Panel $panel): bool
    {
        return $panel !== null
            && $panel->supportsAllNodes()
            && InboundMode::syncsExisting(InboundMode::of($panel))
            && self::adapterFor($panel) instanceof AttachesLocations;
    }

    public static function groupsSupported(?Panel $panel): bool
    {
        return ClientGroup::enabled($panel ?? new Panel) && self::adapterFor($panel) instanceof GroupsClients;
    }

    /** Is there anything a sync of this panel could do? */
    public static function available(?Panel $panel): bool
    {
        return self::locationsSupported($panel) || self::groupsSupported($panel);
    }

    public static function autoEnabled(Panel $panel): bool
    {
        return (bool) ($panel->meta[self::AUTO] ?? true);
    }

    public static function autoDetachEnabled(Panel $panel): bool
    {
        return (bool) ($panel->meta[self::AUTO_DETACH] ?? false);
    }

    /**
     * A tick was just taken off a plan on this panel. Where the seller switched it on, queue one pass
     * a little later that brings the services already sold in line with the ticks — adding AND
     * removing, under the rules of a full pass (never off a paused tick, never onto nothing).
     */
    public static function scheduleRemoval(?Panel $panel, ?int $requestedBy = null): bool
    {
        if (! self::locationsSupported($panel) || ! self::autoDetachEnabled($panel)) {
            return false;
        }

        SyncPanelServicesJob::dispatch($panel->id, SyncPanelServicesJob::AUTO_FULL, $requestedBy)
            ->delay(now()->addSeconds(self::AUTO_DELAY_SECONDS));

        return true;
    }

    /**
     * Something that can widen a plan's set on this panel just happened — a tick, a location's sale
     * switched on. Queue one quiet, add-only pass a little later; repeated taps collapse into it.
     */
    public static function schedule(?Panel $panel, ?int $requestedBy = null): bool
    {
        if (! self::locationsSupported($panel) || ! self::autoEnabled($panel)) {
            return false;
        }

        SyncPanelServicesJob::dispatch($panel->id, SyncPanelServicesJob::AUTO, $requestedBy)
            ->delay(now()->addSeconds(self::AUTO_DELAY_SECONDS));

        return true;
    }

    /**
     * What a pass WOULD do — nothing is written, on the panel or here.
     *
     * @return array{
     *     locations: bool,
     *     mode: string,
     *     checked: int,
     *     add: array<string, list<string>>,
     *     remove: array<string, list<string>>,
     *     accounts: array<int, array{external_id:string, add:list<string>, remove:list<string>}>,
     *     skipped: array<string, int>,
     *     names: array<string, string>,
     *     plans: array<string, list<string>>,
     *     group: array{name:string, assign:list<string>, foreign:int, done:int}|null,
     * }
     */
    public function preview(Panel $panel): array
    {
        $adapter = $this->adapters->make($panel);
        $mode = InboundMode::of($panel);
        $doLocations = self::locationsSupported($panel) && $adapter instanceof AttachesLocations;
        $groupName = self::groupsSupported($panel) && $adapter instanceof GroupsClients ? ClientGroup::nameFor($panel) : null;

        $out = [
            'locations' => $doLocations, 'mode' => $mode, 'checked' => 0, 'add' => [], 'remove' => [], 'accounts' => [],
            'skipped' => ['trial' => 0, 'no_plan' => 0, 'no_ticks' => 0, 'not_on_panel' => 0, 'last_location' => 0],
            'names' => [], 'plans' => [], 'group' => null,
        ];

        $accounts = Account::acrossTenants()
            ->where('panel_id', $panel->id)
            ->where('missing_strikes', '<', Account::VANISHED_STRIKES)
            ->orderBy('id')
            ->get(['id', 'order_id', 'plan_id', 'external_id', 'meta', 'location_refs']);

        if ($groupName !== null) {
            $out['group'] = $this->groupPreview($panel, $adapter, $accounts->all(), $groupName);
        }
        if (! $doLocations) {
            return $out;
        }

        $onPanel = $adapter->attachments();
        $out['names'] = Location::where('panel_id', $panel->id)->pluck('name', 'external_ref')
            ->mapWithKeys(fn ($name, $ref) => [trim((string) $ref) => (string) $name])->all();
        $known = array_keys($out['names']);

        $planOf = self::currentPlans($accounts->all());
        $plans = Plan::whereIn('id', array_values(array_unique(array_filter($planOf))))->get()->keyBy('id');
        $targets = [];

        foreach ($accounts as $account) {
            if (($account->meta['trial'] ?? false) || ($account->meta['emergency'] ?? false)) {
                $out['skipped']['trial']++;

                continue;
            }
            $id = (string) $account->external_id;
            if (! array_key_exists($id, $onPanel)) {
                $out['skipped']['not_on_panel']++;

                continue;
            }

            $plan = $plans->get($planOf[$account->id] ?? 0);
            if ($mode === InboundMode::PLAN && $plan === null) {
                $out['skipped']['no_plan']++;

                continue;
            }

            $key = $mode === InboundMode::PLAN ? (int) $plan->id : 0;
            if (! array_key_exists($key, $targets)) {
                $targets[$key] = $this->targets($mode, $panel, $plan);
            }
            if ($targets[$key] === null) {
                $out['skipped']['no_ticks']++;

                continue;
            }
            $out['checked']++;

            $have = $onPanel[$id];
            $add = array_values(array_diff($targets[$key]['want'], $have));
            $remove = $mode === InboundMode::PLAN
                ? array_values(array_intersect(array_diff($have, $targets[$key]['keep']), $known))
                : [];
            // Never strand a service on nothing: what is left after the removal must be a location.
            if ($remove !== [] && array_diff(array_merge($have, $add), $remove) === []) {
                $out['skipped']['last_location']++;
                $remove = [];
            }
            if ($add === [] && $remove === []) {
                continue;
            }

            $out['accounts'][$account->id] = ['external_id' => $id, 'add' => $add, 'remove' => $remove];
            foreach ($add as $ref) {
                $out['add'][$ref][] = $id;
                if ($plan !== null) {
                    $out['plans'][$ref][$plan->id] = (string) $plan->name;
                }
            }
            foreach ($remove as $ref) {
                $out['remove'][$ref][] = $id;
            }
        }

        $out['plans'] = array_map(fn (array $byId) => array_values($byId), $out['plans']);

        return $out;
    }

    /**
     * Run a pass: add what is missing, label what is unlabelled and, when `$detach`, take services
     * off what their plan no longer ticks. Recomputed here rather than taken from a preview, which
     * may be minutes old.
     *
     * @return array{preview: array<string,mixed>, added: int, removed: int, grouped: int, errors: list<string>, refreshed: int}
     */
    public function apply(Panel $panel, bool $detach = false): array
    {
        $adapter = $this->adapters->make($panel);
        $preview = $this->preview($panel);
        $result = ['preview' => $preview, 'added' => 0, 'removed' => 0, 'grouped' => 0, 'errors' => [], 'refreshed' => 0];

        if ($preview['locations'] && $adapter instanceof AttachesLocations) {
            foreach ($preview['add'] as $ref => $ids) {
                $done = $adapter->attachLocation($ids, (string) $ref);
                $result['added'] += count($done['done']);
                $result['errors'] = [...$result['errors'], ...$done['errors']];
            }
            if ($detach) {
                foreach ($preview['remove'] as $ref => $ids) {
                    $done = $adapter->detachLocation($ids, (string) $ref);
                    $result['removed'] += count($done['done']);
                    $result['errors'] = [...$result['errors'], ...$done['errors']];
                }
            }
        }

        if ($preview['group'] !== null && $preview['group']['assign'] !== [] && $adapter instanceof GroupsClients) {
            $done = $adapter->assignGroup($preview['group']['assign'], $preview['group']['name']);
            $result['grouped'] = count($done['done']);
            $result['errors'] = [...$result['errors'], ...$done['errors']];
        }

        $touched = array_keys(array_filter(
            $preview['accounts'],
            fn (array $a) => $a['add'] !== [] || ($detach && $a['remove'] !== []),
        ));
        if ($touched !== [] && $adapter instanceof AttachesLocations) {
            $result['refreshed'] = $this->record($adapter, $touched);
        }

        return $result;
    }

    /**
     * @param  list<Account>  $accounts
     * @return array{name:string, assign:list<string>, foreign:int, done:int}
     */
    private function groupPreview(Panel $panel, GroupsClients $adapter, array $accounts, string $name): array
    {
        $groups = $adapter->clientGroups();
        $ours = [$name, ...ClientGroup::previous($panel)];
        $out = ['name' => $name, 'assign' => [], 'foreign' => 0, 'done' => 0];

        foreach ($accounts as $account) {
            $id = (string) $account->external_id;
            if (! array_key_exists($id, $groups)) {
                continue;
            }
            $current = $groups[$id];
            match (true) {
                $current === $name => $out['done']++,
                $current === '' || in_array($current, $ours, true) => $out['assign'][] = $id,
                default => $out['foreign']++,
            };
        }

        return $out;
    }

    /**
     * Write back where each touched service now is, as the PANEL says — and its configs, because a
     * shop that delivers individual configs stored the old set and would keep handing it out.
     *
     * @param  list<int>  $accountIds
     */
    private function record(AttachesLocations&PanelAdapter $adapter, array $accountIds): int
    {
        try {
            $now = $adapter->attachments();
        } catch (Throwable $e) {
            report($e);
            $now = null;
        }

        $refreshed = 0;
        foreach (Account::acrossTenants()->whereIn('id', $accountIds)->get() as $account) {
            $changes = [];
            if ($now !== null && array_key_exists((string) $account->external_id, $now)) {
                $changes['location_refs'] = $now[(string) $account->external_id];
            }
            try {
                $fresh = $adapter->getAccount((string) $account->external_id);
                if ($fresh->configs !== []) {
                    $changes['configs'] = $fresh->configs;
                    $refreshed++;
                }
            } catch (Throwable $e) {
                report($e);
            }
            if ($changes !== []) {
                $account->update($changes);
            }
        }

        return $refreshed;
    }

    /**
     * The refs a service on this plan should be on, and the ones it may keep. Null when the plan has
     * nothing usable on this panel — see the class note on why that is left alone.
     *
     * @return array{want: list<string>, keep: list<string>}|null
     */
    private function targets(string $mode, Panel $panel, ?Plan $plan): ?array
    {
        $resolved = InboundMode::targetsFor($mode, $panel->id, $plan);
        if ($resolved['refs'] === [] || $resolved['widened']) {
            return null;
        }

        // KEEP is every tick, usable or not: a location whose sale was paused stops new sales, it
        // does not throw out the customers already on it.
        $keep = $plan === null ? [] : $plan->locations()
            ->where('panel_id', $panel->id)
            ->pluck('locations.external_ref')
            ->map(fn ($ref) => trim((string) $ref))
            ->filter()->values()->all();

        return ['want' => $resolved['refs'], 'keep' => array_values(array_unique([...$keep, ...$resolved['refs']]))];
    }

    /**
     * The plan each service is on now: the latest completed renewal's or move's, else the one it was
     * bought on. A move («تغییر لوکیشن», a relocation off a dead server) carries the plan the target
     * was offered under, and migrate() built the service on THAT plan's ticks.
     * Read across tenants, because a reseller's customers sit on its seller's panel.
     *
     * @param  list<Account>  $accounts
     * @return array<int, int|null> account id => plan id
     */
    public static function currentPlans(array $accounts): array
    {
        if ($accounts === []) {
            return [];
        }

        // Recorded when applied (Account::currentPlan): a plan deleted since reads as none.
        $recorded = array_filter($accounts, fn (Account $a) => $a->plan_id !== null);
        $existing = $recorded === [] ? [] : Plan::whereIn('id', array_map(fn (Account $a) => (int) $a->plan_id, $recorded))->pluck('id')->flip()->all();
        $out = [];
        foreach ($recorded as $account) {
            $out[(int) $account->id] = isset($existing[(int) $account->plan_id]) ? (int) $account->plan_id : null;
        }

        // Built before the column existed: inferred from the orders, as before.
        $accounts = array_values(array_filter($accounts, fn (Account $a) => $a->plan_id === null));
        if ($accounts === []) {
            return $out;
        }

        $bought = Order::acrossTenants()
            ->whereIn('id', array_map(fn (Account $a) => (int) $a->order_id, $accounts))
            ->pluck('plan_id', 'id');

        $renewed = [];
        foreach (array_chunk(array_map(fn (Account $a) => (int) $a->id, $accounts), 500) as $chunk) {
            Order::acrossTenants()
                ->whereIn('type', ['renew', 'migrate'])
                ->where('status', 'active')
                ->whereNotNull('plan_id')
                ->whereIn('meta->account_id', $chunk)
                ->orderBy('id')
                ->get(['id', 'plan_id', 'meta'])
                ->each(function (Order $order) use (&$renewed): void {
                    $renewed[(int) ($order->meta['account_id'] ?? 0)] = (int) $order->plan_id;
                });
        }

        foreach ($accounts as $account) {
            $plan = $renewed[(int) $account->id] ?? $bought[(int) $account->order_id] ?? null;
            $out[(int) $account->id] = $plan ? (int) $plan : null;
        }

        return $out;
    }

    private static function adapterFor(?Panel $panel): ?PanelAdapter
    {
        if ($panel === null) {
            return null;
        }

        try {
            return app(PanelAdapterFactory::class)->make($panel);
        } catch (Throwable) {
            return null;
        }
    }
}
