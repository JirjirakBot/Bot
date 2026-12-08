<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Who may take a free test, of what, and how often — the rules, with no screen attached.
 *
 * A trial used to be one boolean: `meta.trial_used`, set once, cleared only by an admin wiping every
 * customer's history at once. That answered the only question the feature asked («has this person had
 * their free one?») and no other, so three things sellers actually want were impossible: testing a
 * SPECIFIC plan, more than one test per person, and a test that becomes available again on its own.
 *
 * ── Why a log rather than a counter ─────────────────────────────────────────────────────────
 *
 * `meta.trials` holds one entry per test taken — which plan, and when. A counter could answer «how
 * many» and nothing else; the entries answer all three questions at once: the count for the cap, the
 * plan ids for «one test per plan», and the timestamps for the periodic reset. It is also the only
 * shape that lets the reset be a WINDOW instead of a scheduled wipe: nothing has to run at midnight
 * and no two customers' allowances are tied to the same moment.
 *
 * ── The legacy boolean still counts ─────────────────────────────────────────────────────────
 *
 * Installed shops have customers carrying `trial_used` and no log. That is read as one undated trial,
 * and an undated trial counts while the reset window is OFF (today's behaviour, preserved) and is
 * treated as expired once a seller sets one — which is what «tests reset every 30 days» means to the
 * person who turned it on, and the only reading available when the date was never recorded.
 *
 * ── Family-wide, because farming is per person, not per bot ─────────────────────────────────
 *
 * A shop and its resellers' white-label bots are one shop to a customer with several chat windows.
 * Every count here spans the family on the Telegram id, or one person collects the whole allowance
 * again from each sub-bot — the hole the original family-wide check was written to close.
 */
final class TrialPolicy
{
    /** Tests per person when the seller has not said otherwise. */
    public const DEFAULT_MAX = 1;

    /** A cap of this many means «no cap» — with the per-plan rule below it, that is one per plan. */
    public const UNLIMITED = 0;

    /** Nobody needs more than this, and it keeps the log from growing without bound. */
    public const MAX_CAP = 50;

    /**
     * The shop's stored trial block, and NEVER anything but an array.
     *
     * `branding['trial']` is a settings array everywhere in the bot — except that an older
     * tenant provisioner used to write an «is this a trial shop» flag into the same key, as a bare
     * `true`. Reading a bool with `['gb']` yields null and looks harmless; WRITING to it is
     * `Cannot use a scalar value as an array`, a fatal that killed the handler before it could
     * answer the callback. Every button on «تنظیمات تست» therefore spun until Telegram gave up —
     * «تو بخش تست رایگان میرم، نمیتونم حجم و روز تغییر بدم، ربات هنگ میکنه» — on every shop
     * provisioned that way, which was most of them.
     *
     * Tenants write `saas_trial` now and a migration has moved the values that were
     * already stored, so this guard is the belt to that braces: one reader, and a scalar left by
     * anything else reads as «nothing configured» instead of taking the screen down.
     *
     * @return array<string, mixed>
     */
    public static function raw(Tenant $source): array
    {
        $trial = $source->branding['trial'] ?? null;

        return is_array($trial) ? $trial : [];
    }

    /**
     * The shop's trial settings, defaults filled in.
     *
     * @return array{gb:float,days:int,hours:int,panels:list<int>,max:int,window:int,locations:string}
     */
    public static function settings(Tenant $source): array
    {
        $trial = self::raw($source);
        $days = max(0, (int) ($trial['days'] ?? 1));
        $hours = max(0, (int) ($trial['hours'] ?? 0));

        // A trial of zero days AND zero hours expires the instant it is issued: the customer gets a
        // dead config and the seller a support ticket. One day is the floor, exactly as the claim
        // path has always assumed.
        if ($days === 0 && $hours === 0) {
            $days = 1;
        }

        return [
            'gb' => max(0.01, (float) ($trial['gb'] ?? 1)),
            'days' => $days,
            'hours' => $hours,
            'panels' => self::panelIds($trial['panels'] ?? null),
            'max' => max(self::UNLIMITED, min(self::MAX_CAP, (int) ($trial['max'] ?? self::DEFAULT_MAX))),
            'window' => max(0, (int) ($trial['window'] ?? 0)),
            'locations' => self::locationMode($trial['locations'] ?? null),
        ];
    }

    /** «📍 لوکیشن تست»: one test account on every sellable location of the chosen server. (default) */
    public const LOC_ALL = 'all';

    /** …on the server's first sellable location, in the seller's order — the behaviour before this was a choice. */
    public const LOC_FIRST = 'first';

    /** …on one location the CUSTOMER picks after the server. */
    public const LOC_CHOOSE = 'choose';

    /** Mode => the button label, in the order the buttons are drawn. */
    public const LOCATION_MODES = [
        self::LOC_ALL => '📡 همهٔ لوکیشن‌های فعال',
        self::LOC_CHOOSE => '👆 انتخاب مشتری',
        self::LOC_FIRST => '1️⃣ اولین لوکیشن',
    ];

    /**
     * Panel types whose adapter attaches ONE account to an explicit LIST of locations.
     *
     * Each of these honours `all_inbounds` narrowed by `inbound_refs` (3x-ui a set of inbound ids,
     * Marzban a set of inbound tags, PasarGuard group ids, Marzneshin service ids, VPN-UI inbounds),
     * which is how a multi-location PLAN is already sold. The rest cannot: the alireza0 fork refuses
     * a duplicate email panel-wide, S-UI and Rebecca take exactly one inbound/service per account,
     * and Hiddify has no per-inbound attachment at all. Building N separate accounts there instead
     * would hand out N free quotas for one test, so those types keep the first location.
     *
     * @var list<string>
     */
    public const SPANNING_TYPES = ['3x-ui', 'marzban', 'pasarguard', 'marzneshin', 'vpn-ui'];

    /** A stored location mode, or the default for anything else. */
    public static function locationMode(mixed $raw): string
    {
        return is_string($raw) && isset(self::LOCATION_MODES[$raw]) ? $raw : self::LOC_ALL;
    }

    /** Can one test account on this panel span several explicit locations? */
    public static function spansLocations(Panel $panel): bool
    {
        return in_array((string) $panel->type, self::SPANNING_TYPES, true);
    }

    /**
     * Every location of this panel a test MAY be built on: sellable, pinnable, and still on the panel.
     *
     * «Pinnable» is the half that matters. A location with no `external_ref` cannot be attached to on
     * its own, and the Marzban and 3x-ui adapters read an empty ref as «every inbound» — a test built
     * there is the shop's whole catalogue given away, which is what a seller hit when their VIP group
     * arrived with the trial. A node the sync found gone from the panel is dropped too: handing its
     * id to the panel fails the whole create.
     *
     * @return Collection<int, Location>
     */
    public static function trialLocations(Panel $panel): Collection
    {
        return self::eligible($panel->relationLoaded('locations') ? $panel->locations : $panel->locations()->get());
    }

    /**
     * The trial-eligible subset of any set of locations, in the seller's order. See trialLocations().
     *
     * @param  Collection<int, Location>  $locations
     * @return Collection<int, Location>
     */
    public static function eligible(Collection $locations): Collection
    {
        return $locations
            ->filter(fn (Location $l) => (bool) $l->sale_enabled
                && trim((string) $l->external_ref) !== ''
                && $l->sync_status !== ServiceTargets::GONE)
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * The mode this panel really runs under — «همه» on a panel that cannot span becomes «اولین».
     */
    public static function effectiveLocationMode(Tenant $source, Panel $panel): string
    {
        $mode = self::settings($source)['locations'];

        return $mode === self::LOC_ALL && ! self::spansLocations($panel) ? self::LOC_FIRST : $mode;
    }

    /**
     * The locations a test on this panel is built on, before any customer choice.
     *
     * ALL → every trial location (on a panel that can span them); FIRST → the first one; CHOOSE →
     * every trial location, as the list the customer picks ONE from.
     *
     * @return Collection<int, Location>
     */
    public static function locationsFor(Tenant $source, Panel $panel): Collection
    {
        $all = self::trialLocations($panel);

        return self::effectiveLocationMode($source, $panel) === self::LOC_FIRST ? $all->take(1)->values() : $all;
    }

    /**
     * Where a panel keeps its own trial allowance. Inside `panels.meta`, beside the panel's other
     * per-server switches, because that is the thing being described — «تست این سرور» is a property
     * of the server, not a list the shop keeps somewhere else and has to keep in step.
     */
    public const PANEL_KEY = 'trial';

    /**
     * A panel's own allowance, with null meaning «follow the shop».
     *
     * ── Why the duration is one override and not two ────────────────────────────────────────
     *
     * A seller thinks in whole trials: «این سرور ۲۰۰ مگ، شش ساعت». If days and hours were overridden
     * separately, a panel that set six HOURS while the shop said one DAY would hand out a day and six
     * hours — the seller having asked for less and got more. So the two travel together: overriding
     * either replaces both, and the one that was not typed is zero.
     *
     * @return array{gb:?float,days:?int,hours:?int,has_duration:bool}
     */
    public static function panelOverride(Panel $panel): array
    {
        $raw = $panel->meta[self::PANEL_KEY] ?? null;
        $raw = is_array($raw) ? $raw : [];

        $hasDuration = array_key_exists('days', $raw) || array_key_exists('hours', $raw);

        return [
            'gb' => array_key_exists('gb', $raw) ? max(0.01, (float) $raw['gb']) : null,
            'days' => $hasDuration ? max(0, (int) ($raw['days'] ?? 0)) : null,
            'hours' => $hasDuration ? max(0, (int) ($raw['hours'] ?? 0)) : null,
            'has_duration' => $hasDuration,
        ];
    }

    /**
     * The settings a test built on THIS panel actually gets — «امکان سقف تست برای هر پنل مشخص بشه».
     *
     * The cap and the reset window are deliberately NOT per-panel: they describe the PERSON's
     * allowance across the shop, and a per-server cap would mean a customer's remaining tests
     * depended on which server they were looking at.
     *
     * @return array{gb:float,days:int,hours:int,panels:list<int>,max:int,window:int,locations:string}
     */
    public static function forPanel(Tenant $source, ?Panel $panel): array
    {
        $settings = self::settings($source);

        if ($panel === null) {
            return $settings;
        }

        $own = self::panelOverride($panel);

        if ($own['gb'] !== null) {
            $settings['gb'] = $own['gb'];
        }
        if ($own['has_duration']) {
            $days = (int) $own['days'];
            $hours = (int) $own['hours'];
            // The same floor the shop's own duration gets: a trial of no length at all is a dead
            // config and a support ticket, whichever screen set it.
            if ($days === 0 && $hours === 0) {
                $days = 1;
            }
            $settings['days'] = $days;
            $settings['hours'] = $hours;
        }

        // …and then said in the units the SERVER can actually keep. Hiddify counts whole days from a
        // date, so it rounds an hourly test up to a day — «۵ ساعت» on the button, a day and a bit in
        // the customer's client, and a seller who set six hours giving away four times what they
        // meant to. Rounding here rather than in the adapter means the screen, the order and the
        // panel all say the same thing, and the seller can see what this server will really hand out.
        if ($panel && PanelType::wholeDaysOnly((string) $panel->type) && $settings['hours'] > 0) {
            $settings['days'] += (int) ceil($settings['hours'] / 24);
            $settings['hours'] = 0;
        }

        return $settings;
    }

    /**
     * Does this panel hand out something different from the shop default — for ANY reason?
     *
     * Distinct from panelDiffers(), which asks whether the SELLER overrode this server. A panel can
     * differ without anybody having said so: a whole-day panel rounds an hourly trial up, and the
     * customer-facing screen has to name the figure it will actually give rather than the shop's.
     */
    public static function panelEffectivelyDiffers(Tenant $source, Panel $panel): bool
    {
        $shop = self::settings($source);
        $own = self::forPanel($source, $panel);

        foreach (['gb', 'days', 'hours'] as $key) {
            if ($own[$key] !== $shop[$key]) {
                return true;
            }
        }

        return false;
    }

    /** Did the SELLER give this panel its own allowance? */
    public static function panelDiffers(Panel $panel): bool
    {
        $own = self::panelOverride($panel);

        return $own['gb'] !== null || $own['has_duration'];
    }

    /**
     * Write (or clear) one of a panel's own trial values.
     *
     * `null` REMOVES the key rather than storing a null, because «follow the shop» has to be the
     * absence of an override — a stored null would read as a real zero to anything that only checks
     * whether the key is there.
     */
    public static function savePanel(Panel $panel, string $key, float|int|null $value): void
    {
        $meta = $panel->meta ?? [];
        $trial = is_array($meta[self::PANEL_KEY] ?? null) ? $meta[self::PANEL_KEY] : [];

        if ($value === null) {
            unset($trial[$key]);
        } else {
            $trial[$key] = $value;
        }

        if ($trial === []) {
            unset($meta[self::PANEL_KEY]);
        } else {
            $meta[self::PANEL_KEY] = $trial;
        }

        $panel->update(['meta' => $meta]);
        $panel->refresh();
    }

    /** Drop a panel's whole duration override in one write, so days and hours cannot part company. */
    public static function clearPanelDuration(Panel $panel): void
    {
        self::savePanel($panel, 'days', null);
        self::savePanel($panel, 'hours', null);
    }

    /**
     * Which panels a test may be built on; an empty list means «any of them».
     *
     * Panels, not locations. A seller thinks «trials run on this server», not «trials run on inbound
     * 7 of this server» — and a plan sold across four inbounds of one panel would have matched a
     * single pinned location for exactly one of them.
     *
     * @return list<int>
     */
    public static function panelIds(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Add or remove one panel from the trial set, from wherever the seller is standing.
     *
     * Shared by the trial screen's tick list and the panel's own advanced settings, because they are
     * two views of one decision. «All» is stored as an EMPTY list, so the first tap has to start from
     * the full set — otherwise un-ticking one panel out of three would silently pin the shop to that
     * one — and everything ticked collapses back to empty, so a panel added next month joins the test
     * menu on its own instead of being left out.
     *
     * @param  list<int>  $activePanelIds  every panel that could carry a test today
     * @return list<int> the new set, empty meaning «all of them»
     */
    public static function togglePanel(Tenant $tenant, int $panelId, array $activePanelIds): array
    {
        $pinned = self::settings($tenant)['panels'] ?: $activePanelIds;
        $pinned = in_array($panelId, $pinned, true)
            ? array_values(array_diff($pinned, [$panelId]))
            : array_values(array_unique([...$pinned, $panelId]));

        $next = count($pinned) === count($activePanelIds) ? [] : $pinned;
        self::save($tenant, 'panels', $next);

        return $next;
    }

    /** Is a test allowed to be built on this panel? */
    public static function allowsPanel(Tenant $source, int $panelId): bool
    {
        $pinned = self::settings($source)['panels'];

        return $pinned === [] || in_array($panelId, $pinned, true);
    }

    /** Persist one trial setting on the shop (the admin screen's single writer). */
    public static function save(Tenant $tenant, string $key, float|int|string|array $value): void
    {
        $trial = self::raw($tenant);
        $trial[$key] = $value;
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['trial' => $trial])]);
        $tenant->refresh();
    }

    /**
     * The lock one person's trial claim is serialised under, across the whole shop family.
     *
     * Keyed on the Telegram id and the family's ROOT tenant, because that is the thing being
     * rationed: «one test per person» is a statement about a human, and the same human has a
     * separate BotUser row in the seller's bot and in every reseller's white-label bot. A lock on
     * their row in the bot they happen to be talking to serialises them against themselves and
     * nobody else — two tabs, two bots, two workers, two trials.
     */
    public static function claimLock(Tenant $source, BotUser $user): string
    {
        return 'trial:claim:'.$source->id.':'.(int) $user->telegram_id;
    }

    /** Every tenant id a trial is shared across: the shop and its resellers' own bots. @return list<int> */
    public static function familyIds(Tenant $source): array
    {
        return array_merge([$source->id], $source->resellerBots()->pluck('id')->all());
    }

    /**
     * Everything this person has ever tested, across the shop family.
     *
     * acrossTenants(): spanning the family is the whole point, and the automatic tenant scope would
     * narrow it back to the sub-bot the customer happens to be talking to.
     *
     * @return list<array{panel_id:?int,at:?string}>
     */
    public static function history(Tenant $source, BotUser $user): array
    {
        $rows = BotUser::acrossTenants()
            ->whereIn('tenant_id', self::familyIds($source))
            ->where('telegram_id', $user->telegram_id)
            ->get(['id', 'meta']);

        $out = [];
        foreach ($rows as $row) {
            foreach (self::own($row) as $entry) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * One user row's own trial marks — the log, or the legacy boolean read as an undated trial.
     *
     * @return list<array{panel_id:?int,at:?string}>
     */
    public static function own(BotUser $user): array
    {
        $log = $user->meta['trials'] ?? null;

        if (is_array($log) && $log !== []) {
            $out = [];
            foreach ($log as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $out[] = [
                    'panel_id' => ($entry['panel_id'] ?? null) !== null ? (int) $entry['panel_id'] : null,
                    'at' => is_string($entry['at'] ?? null) ? $entry['at'] : null,
                ];
            }

            return $out;
        }

        return ($user->meta['trial_used'] ?? false) ? [['panel_id' => null, 'at' => null]] : [];
    }

    /**
     * The trials that still count — the window is what makes a reset happen by itself.
     *
     * @param  list<array{panel_id:?int,at:?string}>  $history
     * @return list<array{panel_id:?int,at:?string}>
     */
    public static function counted(array $history, int $window): array
    {
        if ($window <= 0) {
            return $history;   // no periodic reset: everything counts, forever
        }

        $since = now()->subDays($window);

        return array_values(array_filter($history, function (array $entry) use ($since): bool {
            // Undated is a pre-log trial. With a window set, the seller has said tests come back;
            // there is no date to compare, so it has come back.
            if (! is_string($entry['at'] ?? null)) {
                return false;
            }
            try {
                return Carbon::parse($entry['at'])->greaterThan($since);
            } catch (Throwable) {
                return false;
            }
        }));
    }

    /**
     * Why this person cannot take a test of this plan right now, in Persian — or null if they can.
     *
     * One string rather than an enum because every caller does the same thing with it: shows it.
     *
     * ── Two rules, and only ever one of them in force ────────────────────────────────────────
     *
     * The seller chooses between «N tests» and «one test per server» (TENANT-FEATURES: «۱، ۲، ۳، ۵ …
     * یا از هر سرور یک تست»), and the two are alternatives, not layers. The per-server rule is what
     * «no cap» MEANS — try every server once, no server twice — and it has no setting of its own
     * because it is the unlimited option's whole content. Under a numeric cap the cap is the rule:
     * a shop with one server that says «۱۰ تست» has said ten tests on that server, and a rule that
     * quietly turned that into one — which is what happened until a seller reported «سهمیه رو
     * گذاشتم ۱۰ اما یک بار تست میده» — made the number on the screen a lie for every single-server
     * shop.
     */
    public static function refusal(Tenant $source, BotUser $user, ?int $panelId = null): ?string
    {
        $settings = self::settings($source);
        $counted = self::counted(self::history($source, $user), $settings['window']);
        $max = $settings['max'];
        if ($max !== self::UNLIMITED) {
            $max += self::bonus($source, $user);
        }

        if ($max === self::UNLIMITED && $panelId !== null) {
            foreach ($counted as $entry) {
                if ($entry['panel_id'] !== null && (int) $entry['panel_id'] === $panelId) {
                    // A server already tested is open again only on a «🎁 تست اضافه» grant.
                    return self::repeatsLeft($source, $user) > 0
                        ? null
                        : 'از این سرور قبلاً تست گرفته‌اید؛ یک سرور دیگر را انتخاب کنید.';
                }
            }
        }

        if ($max !== self::UNLIMITED && count($counted) >= $max) {
            $used = Num::persian((string) count($counted));
            $again = self::nextAt($counted, $settings['window'], $max);

            return $max === 1
                ? 'شما قبلاً از تست رایگان استفاده کرده‌اید.'.($again ? "\n".self::againLine($again) : '')
                : "شما از هر {$used} تست خود استفاده کرده‌اید.".($again ? "\n".self::againLine($again) : '');
        }

        return null;
    }

    /** The most extra tests one person can be granted — the same ceiling the log is trimmed to. */
    public const MAX_BONUS = self::MAX_CAP;

    /**
     * «🎁 تست اضافه» — extra tests an admin granted ONE person, on top of the shop's cap.
     *
     * Stored as `meta.trial_bonus` on the BotUser and summed across the shop family exactly as the
     * history is, so the person has one allowance however many sub-bots they talk to. Under a NUMERIC
     * cap it adds to the cap. Under «no cap» (UNLIMITED) the rule is «one test per server», and the
     * bonus is that many tests on a server the person ALREADY tested — see repeatsLeft(). It used to
     * do nothing there, so a seller on the per-server rule granted «+۵» and the customer still got
     * «از این سرور قبلاً تست گرفته‌اید».
     */
    public static function bonus(Tenant $source, BotUser $user): int
    {
        $rows = BotUser::acrossTenants()
            ->whereIn('tenant_id', self::familyIds($source))
            ->where('telegram_id', $user->telegram_id)
            ->get(['id', 'meta']);

        $sum = 0;
        foreach ($rows as $row) {
            $sum += max(0, (int) ($row->meta['trial_bonus'] ?? 0));
        }

        return min(self::MAX_BONUS, $sum);
    }

    /**
     * Under «هر سرور یک تست»: how many more tests this person may take on servers they already tested.
     *
     * The bonus minus the repeats already taken — a repeat being any counted trial on a server that an
     * earlier counted trial also used. Undated legacy marks carry no server and are never repeats.
     * Null under a numeric cap, where the bonus is part of remaining() instead.
     */
    public static function repeatsLeft(Tenant $source, BotUser $user): ?int
    {
        $settings = self::settings($source);

        if ($settings['max'] !== self::UNLIMITED) {
            return null;
        }

        $seen = [];
        $repeats = 0;
        foreach (self::counted(self::history($source, $user), $settings['window']) as $entry) {
            if ($entry['panel_id'] === null) {
                continue;
            }
            $id = (int) $entry['panel_id'];
            if (isset($seen[$id])) {
                $repeats++;
            }
            $seen[$id] = true;
        }

        return max(0, self::bonus($source, $user) - $repeats);
    }

    /**
     * How much of a NEW grant would vanish into tests already taken past the allowance — so the
     * admin's «➕ N» can mean «N more from now», which is the only thing it can mean to them.
     *
     * The bonus is an allowance, not a balance: every counted test past the shop's rule spends it.
     * Tests can run past the rule without any grant — taken under an earlier, looser cap, or on a
     * server tested twice before the shop switched to «هر سرور یک تست». Without this, «➕ ۱» on such
     * a customer filled that hole and changed nothing they could use: the admin's screen read
     * «+ ۰ تست اضافه» and the customer still got «قبلاً تست گرفته‌اید» — the original complaint,
     * «تست رو برای یه کاربر زیاد کردم ولی نمیتونه زیاد تست بگیره», in a new shape.
     */
    public static function bonusShortfall(Tenant $source, BotUser $user): int
    {
        $settings = self::settings($source);
        $counted = self::counted(self::history($source, $user), $settings['window']);

        if ($settings['max'] === self::UNLIMITED) {
            $seen = [];
            $repeats = 0;
            foreach ($counted as $entry) {
                if ($entry['panel_id'] === null) {
                    continue;
                }
                $id = (int) $entry['panel_id'];
                $repeats += isset($seen[$id]) ? 1 : 0;
                $seen[$id] = true;
            }

            return max(0, $repeats - self::bonus($source, $user));
        }

        return max(0, count($counted) - $settings['max'] - self::bonus($source, $user));
    }

    /** How many tests this person has left, or null when the shop sets no cap. */
    public static function remaining(Tenant $source, BotUser $user): ?int
    {
        $settings = self::settings($source);

        if ($settings['max'] === self::UNLIMITED) {
            return null;
        }

        return max(0, $settings['max'] + self::bonus($source, $user) - count(self::counted(self::history($source, $user), $settings['window'])));
    }

    /**
     * When enough counted trials have fallen out of the window for one more test, or null if never.
     *
     * Not simply «when the oldest expires»: a customer can be several tests past the cap — the seller
     * lowered it from 3 to 1 — and then the oldest dropping out still leaves them at the cap. The
     * date that frees a test is the one on which (count − max + 1) of them have gone.
     *
     * @param  list<array{panel_id:?int,at:?string}>  $counted
     */
    public static function nextAt(array $counted, int $window, int $max = 1): ?Carbon
    {
        if ($window <= 0 || $counted === []) {
            return null;
        }

        $dates = [];
        foreach ($counted as $entry) {
            if (! is_string($entry['at'] ?? null)) {
                continue;
            }
            try {
                $dates[] = Carbon::parse($entry['at']);
            } catch (Throwable) {
                continue;
            }
        }
        if ($dates === []) {
            return null;
        }

        usort($dates, fn (Carbon $a, Carbon $b) => $a <=> $b);
        $index = max(0, min(count($dates) - 1, count($counted) - max(1, $max)));

        return $dates[$index]->copy()->addDays($window);
    }

    /** «۱۲ روز دیگر می‌توانید تست بگیرید.» — said only when a reset is actually coming. */
    private static function againLine(Carbon $at): string
    {
        $hours = max(0, now()->diffInHours($at, false));
        $days = (int) ceil($hours / 24);

        // «فردا» for something three hours away sends the customer back tomorrow for a test that
        // was open tonight.
        return match (true) {
            $hours < 24 => 'کمتر از یک روز دیگر می‌توانید دوباره تست بگیرید.',
            $days <= 1 => 'فردا می‌توانید دوباره تست بگیرید.',
            default => Num::persian((string) $days).' روز دیگر می‌توانید دوباره تست بگیرید.',
        };
    }

    /**
     * Stamp a taken trial on the customer. Called inside the claim's row lock.
     *
     * `trial_used` is written alongside the log and never dropped: an older release, the admin reset
     * counter and ProvisionAccountJob's failed-trial rollback all still read it, and a half-migrated
     * shop must not hand out a second free service because one of them looked at the wrong key.
     *
     * @return array<string,mixed> the meta to save
     */
    public static function stamp(BotUser $user, ?int $panelId): array
    {
        $log = self::own($user);
        $log[] = ['panel_id' => $panelId, 'at' => now()->toIso8601String()];

        // Trimmed, because the log is read on every claim and a shop running unlimited tests for a
        // year should not carry an unbounded array in a customer's meta — but never below the
        // highest cap a person can have: the shop's MAX_CAP PLUS a «🎁 تست اضافه» of up to MAX_BONUS.
        // Trimmed at MAX_CAP alone, a cap of 50 + 1 could never be reached — the count stopped at 50
        // — and the customer got unlimited free trials while the screen kept saying «۱ باقی‌مانده».
        $log = array_slice($log, -(self::MAX_CAP + self::MAX_BONUS));

        return array_merge($user->meta ?? [], ['trials' => array_values($log), 'trial_used' => true]);
    }

    /** Forget one taken trial (a failed provision must not burn it). @return array<string,mixed> */
    public static function rollback(BotUser $user, ?int $panelId): array
    {
        $log = self::own($user);
        $dropped = false;

        for ($i = count($log) - 1; $i >= 0; $i--) {
            if (! $dropped && ($log[$i]['panel_id'] ?? null) === $panelId) {
                unset($log[$i]);
                $dropped = true;
            }
        }
        // Nothing matched that panel (a legacy mark, or a panel since deleted): drop the newest,
        // which is the one this claim just added.
        if (! $dropped && $log !== []) {
            array_pop($log);
        }

        $log = array_values($log);
        $meta = $user->meta ?? [];
        $meta['trials'] = $log;
        if ($log === []) {
            unset($meta['trial_used']);
        }

        return $meta;
    }

    /** Clear every trial mark for a customer (the admin's «ریست تست»). @return array<string,mixed> */
    public static function forget(BotUser $user): array
    {
        $meta = $user->meta ?? [];
        unset($meta['trial_used'], $meta['trials']);

        return $meta;
    }

    /** Has this customer taken any test at all? Used by the admin reset's count. */
    public static function hasAny(BotUser $user): bool
    {
        return self::own($user) !== [];
    }
}
