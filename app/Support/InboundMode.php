<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * WHICH locations a new service is attached to — decided per panel, because «همه لوکیشن‌ها» was
 * never the question a seller was actually asking.
 *
 * The panel had one boolean, and it offered a choice between two things a shop rarely wants:
 *
 *   off → ONE location, whichever LocationSelector picked (the plan's first by `sort_order`)
 *   on  → every location of this panel
 *
 * What a seller configures, and means, is neither. They tick the locations on the PLAN — «A», «B»,
 * «Data» — and expect a service sold on that plan to be built on those three. Reported twice in one
 * afternoon, from both ends of the boolean: «i mark create client on 3 inbound … but just inbound A
 * exists in config», and then «i turned off all location in panel and mark location in plan but
 * create for all location!!!».
 *
 * The plan's ticks could not mean that on their own. To the rest of the bot they are a CHOICE:
 * `LocationSelector` reads them as candidates, takes one, and falls over to the next only if
 * provisioning fails — which is what a shop selling «Germany or Netherlands» needs them to be.
 * Changing that meaning globally would start attaching one client to several inbounds in every shop
 * on the install, none of which asked for it.
 *
 * So it becomes a mode with three answers instead of two, defaulting to the behaviour every shop
 * already has. The middle one is the answer the boolean could not express, and it is per PLAN
 * rather than per panel: a shop can sell a three-location bundle and a single-location product from
 * the same panel, which the flag made impossible — turning it on for the bundle handed every other
 * plan on that panel the same three locations, plus any others that happened to be sellable.
 */
final class InboundMode
{
    /** One location — what every shop got before this was a choice. */
    public const ONE = 'one';

    /** The locations ticked on the plan being sold, on this panel. */
    public const PLAN = 'plan';

    /** Every location of this panel the shop sells on. */
    public const ALL = 'all';

    /**
     * The locations the SELLER picked for this panel, whatever plan is being sold.
     *
     * Asked for by a shop with five PasarGuard groups and twenty plans: «بدون اضافه کردن تک تک پلن
     * ها، انتخاب کنیم پلن ها طبق کدوم لوکیشن ساخته بشه» . Under PLAN that answer
     * lives on every plan and moving it means re-ticking twenty of them; here it lives once, on the
     * panel. A plan's ticks on this panel then mean only «sold from this panel».
     */
    public const FIXED = 'fixed';

    /**
     * The locations a user on the panel itself is on right now — the shop's «کاربر الگو».
     *
     * The same shop's other idea, and the better one for a seller who lives in the panel: «بشه کاربر
     * الگو ارسال کرد… هر زمان هم خواستیم کاربر الگورو عوض میکنیم». Read at every build from the
     * adapter's own `locationRefs`, so editing that user's groups in the panel is the whole change.
     */
    public const TEMPLATE = 'template';

    /** Panel meta: FIXED's picks, as location ids. */
    public const FIXED_KEY = 'inbound_fixed';

    /** Panel meta: TEMPLATE's username on the panel. */
    public const TEMPLATE_KEY = 'inbound_template';

    /**
     * Mode => the button label.
     *
     * ONE was «📍 فقط لوکیشن انتخاب‌شده» for one afternoon and that was a worse label than the
     * boolean it replaced: «انتخاب‌شده» reads as «the ones YOU selected», which is the exact
     * opposite of what the mode does — the BOT selects one, out of the ones you ticked. Reported
     * immediately, and correctly: «لوکیشن‌های انتخاب‌شده مگه همین نیست که من انتخاب کردم توی پنل؟
     * پس چرا زده A فقط… من ۳ تا انتخاب کردم چرا زده یکی؟»
     *
     * So no label says «انتخاب‌شده» any more. Each says how many configs the customer ends up with,
     * because that is the only thing being chosen here.
     */
    public const MODES = [
        self::ONE => '📍 یک لوکیشن (ربات انتخاب می‌کند)',
        self::PLAN => '📦 همهٔ تیک‌های پلن',
        self::ALL => '📡 همهٔ لوکیشن‌های پنل',
        // «خودتان انتخاب می‌کنید» against ONE's «ربات انتخاب می‌کند» — who chooses, said outright,
        // because «انتخاب‌شده» on its own is the word that was read backwards (see above).
        self::FIXED => '📌 لوکیشن ثابت (خودتان انتخاب می‌کنید)',
        self::TEMPLATE => '👤 مثل کاربر الگو روی پنل',
    ];

    /**
     * Mode => what it does, in one line.
     *
     * Each says what happens to the plan's own ticks, because that is the thing the old label got
     * wrong in both positions: «بی‌اثر می‌شود» was true of the ON state and silently true of the OFF
     * state as well — off, the ticks only decided which one to try FIRST.
     */
    public const HELP = [
        self::ONE => 'مشتری ۱ کانفیگ می‌گیرد. ربات از بین تیک‌های پلن اولی را برمی‌دارد؛ بقیهٔ تیک‌ها '
            .'فقط اگر آن یکی خراب باشد جایگزین می‌شوند. (پیش‌فرض)',
        // «۳ تیک، ۳ کانفیگ» read as a statement about the reader's own shop rather than as an
        // illustration, so the invented number is gone: the rule is one config per tick, and the
        // real count for this panel is in exampleFor().
        self::PLAN => 'مشتری به تعداد تیک‌های همان پلن کانفیگ می‌گیرد — هر تیک، یک کانفیگ. هر پلن، تیک‌های خودش.',
        self::ALL => 'مشتری به تعداد همهٔ لوکیشن‌های فعالِ این پنل کانفیگ می‌گیرد؛ تیک‌های پلن نادیده گرفته می‌شوند.',
        self::FIXED => 'لوکیشن‌ها را یک بار همین‌جا انتخاب می‌کنید؛ هر سرویس این پنل، از هر پلنی، روی همان‌ها '
            .'ساخته می‌شود — هر لوکیشن یک کانفیگ. تیک پلن فقط یعنی «از این پنل فروخته شود».',
        self::TEMPLATE => 'یک کاربر روی خود پنل را الگو می‌کنید؛ هر سرویس تازه روی همان لوکیشن‌هایی ساخته می‌شود '
            .'که آن کاربر همان لحظه دارد. لوکیشن‌های الگو را در پنل عوض کنید، سرویس‌های بعدی هم عوض می‌شوند.',
    ];

    /**
     * What the two words mean — the half of the explainer that is the same on every panel.
     *
     * The explainer is not optional decoration: «پلن» and «پنل» differ by one letter and are two
     * different things, and the whole confusion this setting caused was somebody reasonably assuming
     * that ticking locations somewhere meant «build on these».
     */
    public const GLOSSARY = "ℹ️ «پنل ← لوکیشن‌های سرور» = انبار: چه لوکیشن‌هایی روی این سرور هست و کدام‌ها اجازهٔ فروش دارند.\n"
        ."ℹ️ «پلن ← لوکیشن‌های فروش» = این محصول روی کدام‌های آن‌ها فروخته شود (تیک‌ها).\n"
        .'این گزینه تعیین می‌کند از آن تیک‌ها، مشتری چند کانفیگ بگیرد.';

    /**
     * The worked example, computed from THIS panel — «۵ لوکیشن فعال (A, B, Data…)».
     *
     * It used to be a constant, and the numbers in it were invented: «پنلی با ۵ لوکیشن فعال (A, B,
     * Data, Reality, 8080) و پلنی که A و B و Data تیک خورده». Reported, and fairly: an admin reading
     * «۳ تیک، ۳ کانفیگ» on the screen where they are choosing this panel's mode has no way to know
     * those are stand-in names rather than their own data, so the example was being read as a
     * statement about their shop. On a panel with two locations it stated the wrong number twice.
     *
     * So it is the panel's own locations, and the panel's own plans, with one real plan named to
     * make the PLAN row concrete. Falls back to the generic wording — clearly labelled as an example
     * — only for a panel that has no sellable location yet, where there is nothing real to show.
     */
    public static function exampleFor(Panel $panel): string
    {
        $rows = Location::where('panel_id', $panel->id)
            ->where('sale_enabled', true)
            ->where(fn ($q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', ServiceTargets::GONE))
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name']);

        if ($rows->isEmpty()) {
            return self::GLOSSARY."\n\n"
                ."⚠️ این پنل هیچ لوکیشنِ قابل فروشی ندارد، پس فعلاً هر حالتی انتخاب کنید سرویسی ساخته نمی‌شود.\n"
                .'ابتدا از «🧩 لوکیشن‌های سرور» همگام‌سازی کنید و فروش لوکیشن‌ها را روشن کنید.';
        }

        $total = $rows->count();
        $names = $rows->take(5)->pluck('name')->implode('، ').($total > 5 ? ' و '.Num::persian((string) ($total - 5)).' مورد دیگر' : '');

        // A real plan on this panel, and how many of these locations it ticks — the PLAN row is the
        // one an admin gets wrong, and a count from their own catalogue is what makes it land.
        $plan = Plan::where('tenant_id', $panel->tenant_id)
            ->whereHas('locations', fn ($q) => $q->where('panel_id', $panel->id))
            ->withCount(['locations' => fn ($q) => $q->where('panel_id', $panel->id)])
            ->orderByDesc('locations_count')
            ->orderBy('id')
            ->first();

        $planRow = $plan
            ? 'به تعداد تیک‌های همان پلن — مثلاً پلن «'.$plan->name.'» روی این پنل '
                .Num::persian((string) (int) $plan->locations_count).' تیک دارد → '
                .Num::persian((string) (int) $plan->locations_count).' کانفیگ'
            : 'به تعداد تیک‌های همان پلن (هنوز هیچ پلنی روی این پنل تیک ندارد)';

        return self::GLOSSARY."\n\n"
            .'📊 وضعیت همین پنل: '.Num::persian((string) $total).' لوکیشن با فروش فعال — '.$names."\n"
            ."• 📍 یک لوکیشن → ۱ کانفیگ (بقیه فقط جایگزینِ هنگام خطا)\n"
            .'• 📦 همهٔ تیک‌های پلن → '.$planRow."\n"
            .'• 📡 همهٔ لوکیشن‌های پنل → '.Num::persian((string) $total).' کانفیگ (همهٔ '.$names.'، حتی بی‌تیک)'."\n"
            .'• 📌 لوکیشن ثابت → به تعداد لوکیشن‌هایی که خودتان انتخاب کنید'
            .(($picked = self::fixedNames($panel)) !== [] ? ' — الان: '.implode('، ', $picked) : '')."\n"
            .'• 👤 مثل کاربر الگو → به تعداد لوکیشن‌های همان کاربر روی پنل'
            .(($template = self::template($panel)) !== null ? ' — الگو: «'.$template.'»' : '');
    }

    /**
     * FIXED's picks on this panel, as location ids — whatever is stored, deleted rows included.
     *
     * @return list<int>
     */
    public static function fixedIds(?Panel $panel): array
    {
        $ids = array_map('intval', array_filter((array) ($panel?->meta[self::FIXED_KEY] ?? []), 'is_numeric'));

        return array_values(array_unique(array_filter($ids, fn (int $id) => $id > 0)));
    }

    /**
     * The picks that are still this panel's and still on it, in the order a build asks for them.
     *
     * @return Collection<int, Location>
     */
    public static function fixedLocations(Panel $panel): Collection
    {
        $ids = self::fixedIds($panel);

        return $ids === [] ? collect() : Location::where('panel_id', $panel->id)
            ->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', ServiceTargets::GONE))
            ->orderBy('sort_order')->orderBy('id')
            ->get();
    }

    /** @return list<string> */
    public static function fixedNames(Panel $panel): array
    {
        return self::fixedLocations($panel)->map(fn (Location $l) => (string) $l->name)->values()->all();
    }

    /** Store FIXED's picks. Leaves the mode alone — picking is not choosing the mode. */
    public static function setFixed(Panel $panel, array $ids): void
    {
        $panel->update(['meta' => array_merge($panel->meta ?? [], [
            self::FIXED_KEY => array_values(array_unique(array_map('intval', $ids))),
        ])]);
        $panel->refresh();
    }

    /** TEMPLATE's username on the panel, or null. */
    public static function template(?Panel $panel): ?string
    {
        $name = trim((string) ($panel?->meta[self::TEMPLATE_KEY] ?? ''));

        return $name === '' ? null : $name;
    }

    /**
     * Store or clear TEMPLATE's username. Clearing it while it is the panel's mode puts the panel back
     * on ONE — a template mode with no template would build every service on the fallback for ever.
     */
    public static function setTemplate(Panel $panel, ?string $username): void
    {
        $meta = $panel->meta ?? [];
        $username = trim((string) $username);
        if ($username === '') {
            unset($meta[self::TEMPLATE_KEY]);
            if (self::of($panel) === self::TEMPLATE) {
                $meta['inbound_mode'] = self::ONE;
                $meta['all_inbounds'] = false;
            }
        } else {
            $meta[self::TEMPLATE_KEY] = mb_substr($username, 0, 64);
        }
        $panel->update(['meta' => $meta]);
        $panel->refresh();
    }

    /**
     * This panel's mode.
     *
     * Falls back to the legacy `all_inbounds` boolean, so a shop that set it keeps exactly what it
     * had until somebody chooses again — ON was «every location of this panel», which is ALL.
     */
    public static function of(?Panel $panel): string
    {
        $mode = is_string($panel?->meta['inbound_mode'] ?? null) ? $panel->meta['inbound_mode'] : null;
        if ($mode !== null && isset(self::MODES[$mode])) {
            return $mode;
        }

        return ($panel?->meta['all_inbounds'] ?? false) ? self::ALL : self::ONE;
    }

    /**
     * Store one panel's mode.
     *
     * `all_inbounds` is written alongside it and kept in agreement: it is what the adapters read to
     * decide whether to fan out at all, and a mode stored without it would be a setting the screen
     * shows and provisioning ignores.
     */
    public static function save(Panel $panel, string $mode): bool
    {
        if (! isset(self::MODES[$mode])) {
            return false;
        }
        // Neither of the seller's own modes means anything until the seller has given it something —
        // stored empty, every sale would build on the fallback and the screen would say otherwise.
        if (($mode === self::FIXED && self::fixedLocations($panel)->isEmpty())
            || ($mode === self::TEMPLATE && self::template($panel) === null)) {
            return false;
        }

        $panel->update(['meta' => array_merge($panel->meta ?? [], [
            'inbound_mode' => $mode,
            'all_inbounds' => $mode !== self::ONE,
        ])]);
        $panel->refresh();

        return true;
    }

    public static function label(string $mode): string
    {
        return self::MODES[$mode] ?? self::MODES[self::ONE];
    }

    /** The panel's mode as one line, with what the seller chose — «📌 لوکیشن ثابت…: Tunnel، Gaming». */
    public static function summary(Panel $panel): string
    {
        $mode = self::of($panel);

        return self::label($mode).match ($mode) {
            self::FIXED => ': '.(implode('، ', self::fixedNames($panel)) ?: '—'),
            self::TEMPLATE => ': «'.(self::template($panel) ?? '—').'»',
            default => '',
        };
    }

    public static function help(string $mode): string
    {
        return self::HELP[$mode] ?? self::HELP[self::ONE];
    }

    /** Does this mode attach the service to more than the one chosen location? */
    public static function fansOut(string $mode): bool
    {
        return $mode !== self::ONE;
    }

    /**
     * Does this mode reach the services already SOLD (PanelServiceSync), or only new ones?
     *
     * FIXED and TEMPLATE are «where the NEXT services go» — the shop's own words were «سرویس های بعدی
     * رو بسازه». Changing a pick or the template's groups must not move every customer on the panel.
     */
    public static function syncsExisting(string $mode): bool
    {
        return $mode === self::PLAN || $mode === self::ALL;
    }

    /**
     * What a build on this panel asks for — targetsFor(), plus the two modes that need the PANEL.
     *
     * `$templateRefs` is the template user's locations as the adapter just read them (null when it
     * could not). `$fallbackRef` is the location the order itself landed on: when the seller's own
     * choice resolves to nothing — every pick deleted from the panel, the template user gone — the
     * service is built there, as ONE would, rather than on «every group» (which is what an empty list
     * means to an adapter) or on nothing. `fellBack` says that happened, so it can be reported.
     *
     * @param  list<string>|null  $templateRefs
     * @return array{refs:list<string>, dropped:list<string>, widened:bool, fellBack:bool}
     */
    public static function resolve(Panel $panel, ?Plan $plan, ?array $templateRefs = null, ?string $fallbackRef = null): array
    {
        $mode = self::of($panel);
        if ($mode !== self::FIXED && $mode !== self::TEMPLATE) {
            return self::targetsFor($mode, $panel->id, $plan) + ['fellBack' => false];
        }

        if ($mode === self::FIXED) {
            $refs = self::clean(self::fixedLocations($panel)->pluck('external_ref')->all());
            // A pick the panel no longer has: named, like PLAN's dropped ticks.
            $kept = self::fixedLocations($panel)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $dropped = Location::where('panel_id', $panel->id)
                ->whereIn('id', array_diff(self::fixedIds($panel), $kept))
                ->pluck('name')->map(fn ($n) => (string) $n)->values()->all();
        } else {
            $refs = self::clean($templateRefs ?? []);
            $dropped = [];
        }

        if ($refs !== []) {
            return ['refs' => $refs, 'dropped' => $dropped, 'widened' => false, 'fellBack' => false];
        }

        $fallback = self::clean([$fallbackRef]);
        if ($fallback !== []) {
            return ['refs' => $fallback, 'dropped' => $dropped, 'widened' => false, 'fellBack' => true];
        }

        // No order location either (a node change with no ref): the panel's sellable set, as PLAN
        // degrades — widened, so the caller can say so.
        return ['refs' => self::targetsFor(self::ALL, $panel->id)['refs'], 'dropped' => $dropped, 'widened' => true, 'fellBack' => true];
    }

    /**
     * The panel refs a fan-out may cover, for `AccountSpec::$meta['inbound_refs']`.
     *
     * Always the SELLER's locations, never the panel's raw inbound list — a location with «فروش»
     * switched off is one the shop has closed, and handing it out with every sale is what turning it
     * off was supposed to prevent. PLAN narrows that further to the plan's own ticks; with no plan
     * in hand (a node change on an order whose plan is gone) it degrades to the panel's set, which
     * is the widest thing that is still all sellable.
     *
     * @return list<string>
     */
    public static function refsFor(string $mode, int $panelId, ?Plan $plan = null): array
    {
        return self::targetsFor($mode, $panelId, $plan)['refs'];
    }

    /**
     * The same answer, with the WORKING SHOWN — what was asked for, what was used, what was dropped.
     *
     * `refsFor()` returns a bare list, which is all an adapter needs and not enough for anything
     * that has to explain itself. Two facts were being computed and thrown away here, and both are
     * things a seller asks about:
     *
     *   · `dropped` — locations the plan ticks on this panel that are NOT usable right now (sale
     *     switched off, or the inbound gone from the panel). This is «۵ تیک زدم، ۳ کانفیگ گرفتم»,
     *     and until now the only way to see it was to compare two screens by hand.
     *   · `widened` — the plan's ticks resolved to nothing on this panel, so the fan-out fell back
     *     to the panel's whole sellable set. That is a deliberate safety net (an account attached
     *     to nothing is worse), but it is also a catalogue mismatch that nobody was ever told about
     *     — the shop quietly sells every location of a panel under a plan that ticks none of them.
     *
     * `sync_status` is excluded as well as `sale_enabled`. The sync forces sale off on a vanished
     * node, so the two agree in practice — but a row written before that guard, or re-enabled by
     * hand, would otherwise be handed to the panel as an inbound id the panel no longer has, and
     * the whole create call fails on it.
     *
     * @return array{refs:list<string>, dropped:list<string>, widened:bool}
     */
    public static function targetsFor(string $mode, int $panelId, ?Plan $plan = null): array
    {
        $dropped = [];

        if ($mode === self::PLAN && $plan !== null) {
            $ticked = $plan->locations()
                ->where('panel_id', $panelId)
                ->orderBy('locations.sort_order')->orderBy('locations.id')
                ->get(['locations.id', 'locations.name', 'locations.external_ref', 'locations.sale_enabled', 'locations.sync_status']);

            $usable = $ticked->filter(fn ($l) => (bool) $l->sale_enabled && $l->sync_status !== ServiceTargets::GONE);
            $dropped = $ticked->reject(fn ($l) => (bool) $l->sale_enabled && $l->sync_status !== ServiceTargets::GONE)
                ->map(fn ($l) => (string) $l->name)->values()->all();

            $refs = self::clean($usable->pluck('external_ref')->all());

            // A plan with no usable location on this panel cannot narrow anything — that is a
            // catalogue mismatch, and answering «none» would build an account attached to nothing.
            if ($refs !== []) {
                return ['refs' => $refs, 'dropped' => $dropped, 'widened' => false];
            }
        }

        $refs = self::clean(
            Location::where('panel_id', $panelId)
                ->where('sale_enabled', true)
                ->where(fn ($q) => $q->whereNull('sync_status')->orWhere('sync_status', '!=', ServiceTargets::GONE))
                ->orderBy('sort_order')->orderBy('id')
                ->pluck('external_ref')
                ->all(),
        );

        return [
            'refs' => $refs,
            'dropped' => $dropped,
            'widened' => $mode === self::PLAN && $plan !== null,
        ];
    }

    /**
     * @param  list<mixed>  $refs
     * @return list<string>
     */
    private static function clean(array $refs): array
    {
        $out = [];
        foreach ($refs as $ref) {
            $ref = trim((string) $ref);
            if ($ref !== '' && ! in_array($ref, $out, true)) {
                $out[] = $ref;
            }
        }

        return $out;
    }
}
