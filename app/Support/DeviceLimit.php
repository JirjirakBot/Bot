<?php

namespace App\Support;

use App\Models\Panel;
use App\Models\Plan;
use App\Panels\PanelType;

/**
 * «حداکثر اتصال هم‌زمان» — and the honest sentence about where it actually bites.
 *
 * The plan wizard used to say «روی پنل‌های خانوادهٔ x-ui و Rebecca اعمال می‌شود؛ بقیه آن را نادیده
 * می‌گیرند», typed out by hand in two places. Two problems with that, and only one of them is about
 * accuracy:
 *
 *   · It was PROSE stating a fact the code also states (`Panel::supportsIpLimit()`). Three copies of
 *     one truth, two of them unrunnable — so the day an adapter grows a real `setIpLimit()` the
 *     screens keep telling sellers it has not. Every stale comment in this codebase started here.
 *   · «بقیه» names nobody. A seller running PasarGuard reads «the rest ignore it», does not know
 *     whether PasarGuard is «the rest», sets the plan to «۱ دستگاه», sells it as single-device, and
 *     finds out from a customer sharing their config. Naming the panels is the whole value of the
 *     line.
 *
 * So the list comes from `Panel::ipLimitTypes()` and the names from `PanelType::LABELS`, and when a
 * plan (or the panel being set up) is in hand the sentence is about THAT seller's own servers
 * instead of the bot in general — which is the difference between a disclaimer and an answer.
 *
 * ── Which panels really enforce it, and why the rest do not ─────────────────────────────────
 *
 * REAL: 3x-ui and x-ui (both forks store `limitIp` on the client and enforce it with their own
 * ip-limit job) and Rebecca (`ip_limit` on the user object).
 *
 * NOT REAL: Marzban, PasarGuard, Marzneshin, S-UI and Hiddify. Their adapters inherit
 * `AbstractPanelAdapter::setIpLimit()`, which re-reads the account and sends nothing — and that is
 * not an adapter we have yet to finish. It is the panels: the Marzban lineage has no per-user
 * concurrent-connection cap at all, and PasarGuard's own maintainers answer the question by pointing
 * at an external daemon (V2IpLimit) rather than a field
 * (github.com/PasarGuard/panel/discussions/81). PasarGuard's newer device-limit work
 * (issues/260, pull/429) is HWID binding — a different mechanism, opt-in, and off by default — so it
 * is not the thing this setting sells either.
 *
 * That is worth writing down because the obvious guess is the wrong one: «the adapter doesn't send
 * it yet» invites somebody to add a field name that does not exist, and «PasarGuard supports device
 * limits» is true of HWID and false of «۱ دستگاه هم‌زمان».
 *
 * ── PasarGuard counts, as HWID ─────────────────────────────────────────────────
 *
 * A shop sold «تک‌کاربره» plans on PasarGuard and every one was unlimited, because the bot sent
 * nothing. PasarGuard 5's per-user `hwid_limit` IS a device cap a seller recognises — «how many
 * devices may use this subscription» — and its HWID feature was on in that shop's panels. So the
 * adapter now writes it, and PasarGuard is listed as enforcing, with the honest condition said
 * beside it (PASARGUARD_NOTE): HWID must be on in the panel, and a device is counted when its app
 * fetches the subscription — a single config copied out of it is not.
 */
final class DeviceLimit
{
    /** @return list<string> the seller-facing names of the panels that enforce the cap */
    public static function enforcingNames(): array
    {
        return array_map(fn (string $type) => PanelType::label($type), Panel::ipLimitTypes());
    }

    /** @return list<string> the seller-facing names of the panels that ignore it */
    public static function ignoringNames(): array
    {
        return array_values(array_map(
            fn (string $type) => PanelType::label($type),
            array_diff(PanelType::all(), Panel::ipLimitTypes()),
        ));
    }

    /**
     * The line under the prompt.
     *
     * With panels in hand it is a statement about them — «✅ روی MAIN اعمال می‌شود» /
     * «⚠️ روی BACKUP اعمال نمی‌شود» — because that is the question the seller is actually asking and
     * it is answerable. With none (the field edited before a panel is known) it degrades to the
     * general rule, still naming both sides rather than saying «بقیه».
     *
     * @param  iterable<Panel>  $panels  the panels this plan is sold on
     */
    public static function hint(iterable $panels = []): string
    {
        $yes = [];
        $no = [];
        $hwidNotes = [];
        $pasarguard = false;
        foreach ($panels as $panel) {
            // A 3x-ui panel set to «دستگاه (HWID)» counts devices, not IPs — say so beside its line.
            if (($note = DeviceMode::note($panel)) !== null) {
                $hwidNotes[$note] = true;
            }
            $pasarguard = $pasarguard || $panel->type === 'pasarguard';
            // The raw type, not PanelType::label(): the labels carry a Persian gloss in brackets
            // («3x-ui (سنایی)») and nesting that inside the server's own brackets reads as a typo.
            // The raw type is also what the panel screen shows, so the two agree.
            $name = '«'.trim((string) $panel->name).'» ('.$panel->type.')';
            $panel->supportsIpLimit() ? $yes[$name] = true : $no[$name] = true;
        }

        if ($yes === [] && $no === []) {
            return 'ℹ️ این محدودیت را فقط این نوع سرورها واقعاً اعمال می‌کنند: '
                .implode('، ', self::enforcingNames())."\n"
                .'روی بقیه ('.implode('، ', self::ignoringNames()).') این عدد فقط در ربات ذخیره '
                .'می‌شود و سرور محدودیتی اعمال نمی‌کند.'."\n"
                .self::PASARGUARD_NOTE;
        }

        $lines = [];
        if ($yes !== []) {
            $lines[] = '✅ '.self::servers($yes).' این محدودیت را اعمال '.self::verb($yes, true).'.';
            if ($pasarguard) {
                $lines[] = self::PASARGUARD_NOTE;
            }
            foreach (array_keys($hwidNotes) as $note) {
                $lines[] = $note;
            }
        }
        if ($no !== []) {
            $lines[] = '⚠️ '.self::servers($no).' این محدودیت را اعمال '.self::verb($no, false).'؛ '
                .'عدد فقط در ربات ذخیره می‌شود، پس این پلن را «تک‌کاربره» نفروشید.'."\n"
                .'   (این نوع پنل‌ها خودشان محدودیت تعداد اتصال ندارند و به ابزار جانبی نیاز دارند.)';
        }

        return implode("\n", $lines);
    }

    /** What «حداکثر دستگاه» means on PasarGuard, said wherever PasarGuard is said to enforce it. */
    public const PASARGUARD_NOTE = 'ℹ️ روی پاسارگارد این عدد «حداکثر دستگاه» (HWID) است: باید HWID در تنظیمات پنل روشن باشد، '
        .'و دستگاهی شمرده می‌شود که لینک اشتراک را در اپ باز کند؛ کانفیگ تکی که جدا کپی شود شمرده نمی‌شود.';

    /** «سرور «MAIN» (3x-ui)» / «سرورهای «A» (marzban) و «B» (hiddify)» */
    private static function servers(array $named): string
    {
        $names = array_keys($named);

        if (count($names) === 1) {
            return 'سرور '.$names[0];
        }

        $last = array_pop($names);

        return 'سرورهای '.implode('، ', $names).' و '.$last;
    }

    /** Persian agreement: one server «می‌کند», several «می‌کنند», negated «نمی‌کند/نمی‌کنند». */
    private static function verb(array $named, bool $positive): string
    {
        $stem = $positive ? 'می‌کن' : 'نمی‌کن';

        return $stem.(count($named) === 1 ? 'د' : 'ند');
    }

    /** The same line for one plan, from the panels it is actually sold on. */
    public static function hintForPlan(Plan $plan): string
    {
        return self::hint(
            $plan->locations()->with('panel')->get()
                ->map(fn ($l) => $l->panel)
                ->filter()
                ->unique('id')
                ->values(),
        );
    }
}
