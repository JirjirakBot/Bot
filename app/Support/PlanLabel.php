<?php

namespace App\Support;

use App\Models\Plan;

/**
 * A plan as one line of button text — name, size, price — without saying the same thing twice.
 *
 * Every buy screen composed this by hand as `"{$name} · {$volume} · {$price} ت"`, which is correct
 * only while the seller's plan NAME is a name. It usually is not. Sellers call a plan «۱۰ گیگ»,
 * because that is what it is, and the button then read
 *
 *     10 گیگ · 10GB · 20,000 ت
 *
 * — the volume twice, in two scripts and two units, on the narrowest screen in the product. The
 * admin plan list already refused to do this; the customer-facing lists, which are the ones that
 * matter, did it on every row.
 *
 * So the volume is a fact the row states ONCE: from the plan's data when the name does not already
 * carry it, and from the name when it does. Names that add something — «ویژه», «پرسرعت», «۱۰ گیگ
 * ترکیه» — keep both halves, because there the two are not the same fact.
 */
final class PlanLabel
{
    /**
     * U+200F RIGHT-TO-LEFT MARK — an invisible strong RTL character.
     *
     * «1 کاربر · 200GB | 250,000 تومان» rendered on a phone as «1 کاربر · 250,000 | 200GB تومان»:
     * price and volume swapped, «تومان» stranded beside the volume. Inside an RTL line «200GB»
     * (a strong LTR run), the neutral «|» and the digits «250,000» resolve into ONE left-to-right
     * run, which is drawn as a block — so a reader going right to left meets the price first. It only
     * showed on shelves whose plan names do not already carry the volume, because only there does
     * «200GB» get printed next to the price.
     *
     * A mark on BOTH sides of every separator walls each part off, so the parts keep their order
     * whatever script each is in; one at the very start makes the line RTL even when the seller's
     * plan name begins with a Latin word. ReplyNav ignores these marks when it maps a tapped label
     * back to its callback, so keyboards drawn before this change still answer.
     */
    public const RLM = "\u{200F}";

    /** The colour the seller chose for this plan's button, or null («بدون رنگ»). See ButtonColor. */
    public static function style(Plan $plan): ?string
    {
        return ButtonColor::ofPlan($plan);
    }

    /**
     * The row a customer taps.
     *
     * @param  int|null  $price  the price to show; defaults to the plan's retail price, so a reseller
     *                           screen can pass the cost it computed instead
     * @param  bool  $hold  mark a plan whose clock starts on first connection (the ⏳ legend)
     * @param  int|null  $perGb  the per-gigabyte rate for a metered plan; defaults to the plan's own,
     *                           so a caller that has resolved the shop's fallback can pass it in
     */
    public static function button(Plan $plan, ?int $price = null, bool $hold = false, ?int $perGb = null, bool $wholesale = false): string
    {
        // «|» before the price, «·» everywhere else — so the row reads as WHAT on one side and HOW
        // MUCH on the other, which is the shape a seller pointed at in another shop's bot and asked
        // for. One `·` for everything made the price just another item in the list, and on a phone
        // the bidi reordering of a Latin run could leave «ت» visually attached to the volume.
        return self::what($plan, $wholesale).($hold && $plan->start_on_first_use ? ' ⏳' : '')
            .self::RLM.' | '.self::RLM.self::amount($plan, $price, $perGb, $wholesale);
    }

    /** The right-hand side of the row: the price, the rate of a metered plan, or «از …». */
    public static function amount(Plan $plan, ?int $price = null, ?int $perGb = null, bool $wholesale = false): string
    {
        $metered = $plan->isMetered();
        // A metered plan has no price to show — it has a RATE, and «نامحدود · ۰ ت» is what the
        // ordinary path would print for it: a free unlimited service, which is neither.
        // A per-unit product has no single price either: it is sold from a smallest order upward,
        // and «از» is the honest word for the figure beside it.
        // «تومان» written out, not «ت». A seller asked for exactly «۵۰ گیگ بدون محدودیت کاربر | 100000
        // تومان»: the abbreviation, alone at the end of a mixed-direction line, is the character the
        // phone's bidi reordering most often strands next to the wrong neighbour.
        $amount = match (true) {
            $metered => 'هر گیگ '.number_format($perGb ?? (int) $plan->price_per_gb).' تومان',
            $price === null && $plan->isUnitPriced() => 'از '.number_format($plan->fromPrice()).' تومان',
            default => number_format($price ?? (int) $plan->price_retail).' تومان',
        };

        // «🔥٪۲۰» beside a price that is the shop-wide sale's (GlobalDiscount).
        if (! $wholesale && ! $metered && $price !== null && ! $plan->isUnitPriced()) {
            $badge = GlobalDiscount::badge($plan->tenant, (int) $plan->price_retail, $price);
            $amount .= $badge !== '' ? ' '.$badge : '';
        }

        return $amount;
    }

    /**
     * The left-hand side of the row: the emoji, the name, and the size when the name does not say it.
     */
    public static function what(Plan $plan, bool $wholesale = false): string
    {
        $prefix = trim((string) ($plan->badges['prefix'] ?? ''));
        $name = trim((string) $plan->name);

        $parts = [];
        if ($prefix !== '') {
            $parts[] = $prefix;
        }
        if ($name !== '') {
            $parts[] = $name;
        }
        // Its cap is the wallet, not a number on the panel, so the volume slot says how it is sold.
        if ($plan->isMetered()) {
            $parts[] = '📊 مصرفی';
        } elseif (! self::volumeless($plan) && self::volumeIsNews($name, self::shownGb($plan, $wholesale))) {
            $parts[] = self::volume(self::shownGb($plan, $wholesale));
        }
        // A reseller buying wholesale must know what they are reselling: the real cap above, and
        // the fact that their customers are told «نامحدود» beside it.
        if ($wholesale && $plan->isFairUse()) {
            $parts[] = '♾ نامحدود منصفانه';
        }

        $label = implode(self::RLM.' · '.self::RLM, $parts !== [] ? $parts : [self::volume(self::shownGb($plan, $wholesale))]);

        // A keyword in the name may supply the emoji the seller did not type (no-op without keywords).
        $emoji = PremiumEmoji::decorate($plan->tenant_id ? (int) $plan->tenant_id : null, $label, trim($prefix.' '.$name));
        $lead = $emoji === $label ? '' : substr($emoji, 0, strlen($emoji) - strlen($label));

        return $lead.self::RLM.$label;
    }

    /**
     * The ADMIN's row for a plan — the one that has to tell two plans apart, not sell one.
     *
     * ── A name is not an identity ───────────────────────────────────────────────────────────
     *
     * «in select plan for coupon i cant know which plan is for which server? category?» A picker
     * printing `$plan->name` shows a shop that sells «۱۰۰ گیگ» in one-, three- and six-month
     * flavours three buttons reading «۱۰۰ گیگ», and the seller picks one at random. That is the
     * live catalogue of this shop: three names × three durations, prices 190,000 / 570,000 /
     * 1,140,000 — a sixfold difference behind three identical labels.
     *
     * So the row carries what actually separates one plan from another: volume, duration, price and
     * the SERVERS it sells on, with the seller's own name appended only when it says something the
     * volume does not.
     *
     * Written for the discount screen's product picker and now shared, because every
     * plan picker had the identical problem and the identical consequence — pointing a code
     * at a plan six times the price of the one intended. Callers should eager-load
     * `locations.panel`; a plan whose relation is missing simply reports «بدون سرور» rather than
     * issuing a query per row.
     */
    /**
     * A ready product with no volume set — a Gemini account, a gift card — has no volume to state.
     * «نامحدود» beside it on the buy button read as «unlimited», which it is not: it is not a thing
     * that has gigabytes at all. A pool of configs WITH a cap still shows it.
     */
    private static function volumeless(Plan $plan): bool
    {
        return (bool) $plan->is_manual && ! ((float) $plan->data_limit_gb > 0);
    }

    /**
     * The volume a CUSTOMER is told: null («نامحدود») for a fair-use plan, else the real cap.
     * The name check follows it, so a seller's «۱۰۰ گیگ» name beside a fair-use plan is NOT treated
     * as already saying the volume — the button then reads «نامحدود» beside it, not «100GB».
     */
    private static function shownGb(Plan $plan, bool $wholesale = false): int|float|null
    {
        return $plan->isFairUse() && ! $wholesale ? null : $plan->data_limit_gb;
    }

    public static function adminRow(Plan $plan): string
    {
        $volume = $plan->isMetered() ? '📊 مصرفی' : self::volume($plan->data_limit_gb).($plan->isFairUse() ? ' ♾' : '');
        $days = $plan->hasExpiry() ? $plan->durationLabel() : null;
        $price = $plan->isMetered()
            ? 'هر گیگ '.number_format((int) $plan->price_per_gb).' ت'
            : number_format((int) $plan->price_retail).' ت';

        $panels = $plan->relationLoaded('locations')
            ? $plan->locations->pluck('panel.name')->filter()->unique()->values()
            : $plan->locations()->with('panel')->get()->pluck('panel.name')->filter()->unique()->values();

        $servers = $panels->isEmpty()
            ? '⚠️ بدون سرور'
            : '🖥 '.$panels->take(2)->implode('، ').($panels->count() > 2 ? ' +'.Num::persian((string) ($panels->count() - 2)) : '');

        $parts = array_filter([
            ($plan->is_active ? '' : '🔴 ').$volume,
            $days,
            $price,
            $servers,
            // The seller's own name only when it says something the volume does not — «۳۰ گیگ · 30
            // گیگ» is noise, «ویژه · 30 گیگ» is the thing that tells two rows apart.
            self::nameIsNews((string) $plan->name, $plan->data_limit_gb) ? $plan->name : null,
        ]);

        return Ui::label(implode(' · ', $parts), 62);
    }

    /** «10GB» / «0.5GB» / «نامحدود» — the size on its own, fractions without trailing zeros. */
    public static function volume(int|float|null $gb): string
    {
        return ($gb !== null && (float) $gb > 0) ? Ui::gb((float) $gb).'GB' : 'نامحدود';
    }

    /**
     * Would printing the size next to this name tell the reader anything new?
     *
     * A name of «۱۰ گیگ», «10 GB» or «10» beside a 10 GB plan is the same fact twice; «نامحدود»
     * beside an unlimited plan likewise. Anything else is the seller's own wording and is kept.
     */
    public static function volumeIsNews(string $name, int|float|null $gb): bool
    {
        $normalised = (string) preg_replace('/\s+/u', '', Num::normalize($name));
        if ($normalised === '') {
            return true;
        }

        if ($gb === null || (float) $gb <= 0) {
            return ! in_array(mb_strtolower($normalised), ['نامحدود', 'unlimited', '∞'], true);
        }

        // «0.5», never «0.500» or «0.5000000001»: the figure as a seller writes it, and quoted so the
        // point is a literal point in the pattern below rather than «any character».
        $figure = Ui::gb((float) $gb);

        // A name that MENTIONS this volume already says it, even when it says more besides.
        //
        // The check below only recognises a name that is nothing BUT the volume, so «۵۰ گیگ ۳۰ روزه»
        // — the way most sellers actually name a plan — went out as «50 گیگ 30 روزه · 50GB · …»:
        // the exact duplication this method exists to stop, reported by a seller. A seller
        // who put the duration in the name was the one being shown their volume twice.
        //
        // The digits must be FOLLOWED by a volume unit, and must not be the tail of a longer number:
        // on a 30 GB plan «۳۰ روزه» is thirty DAYS and says nothing about volume, and on a 50 GB
        // plan «۵۰۰ گیگ» is a different plan's size, not this one's.
        if (preg_match('/(?<![\d.])'.preg_quote($figure, '/').'\s*(?:گیگابایت|گیگ|gb|g)(?![a-z])/iu', str_replace('٫', '.', Num::normalize($name)))) {
            return false;
        }

        // The number on its own, with or without a unit word after it.
        $bare = str_replace('٫', '.', (string) preg_replace('/(گیگابایت|گیگ|gb|g)/iu', '', $normalised));

        return $bare !== $figure;
    }

    /**
     * The volumes a plan's NAME states — «۲۵ گیگ | بدون محدودیت کاربر» → [25.0].
     *
     * A seller's name is what the customer reads, so a plan named «۲۵ گیگ» IS the 25 GB plan on that
     * shelf even when its stored volume says otherwise (a seller had one saved as unlimited). The
     * batch creator reads this so it never adds a second «۲۵ گیگ» beside it.
     *
     * @return list<float>
     */
    public static function volumesInName(string $name): array
    {
        $text = str_replace('٫', '.', Num::normalize($name));
        preg_match_all('/(?<![\d.])(\d+(?:\.\d+)?)\s*(?:گیگابایت|گیگ|gb|g)(?![a-z])/iu', $text, $m);

        return array_values(array_unique(array_filter(array_map(fn ($v) => round((float) $v, 3), $m[1]), fn ($v) => $v > 0), SORT_REGULAR));
    }

    /**
     * Does the seller's NAME say anything the size does not? The mirror of volumeIsNews, for the
     * admin list, which leads with the size and appends the name only when it earns the space.
     */
    public static function nameIsNews(string $name, int|float|null $gb): bool
    {
        $normalised = (string) preg_replace('/\s+/u', '', Num::normalize($name));

        return $normalised !== '' && self::volumeIsNews($name, $gb);
    }

    /**
     * The seller's own sentence about a plan, trimmed to something a Telegram screen can hold.
     *
     * Kept here rather than read straight off the model so the two places that show it — the
     * invoice and the plan card — cannot disagree about whether an empty description is '' or null.
     */
    public static function description(Plan $plan, int $limit = 400): string
    {
        $description = trim((string) ($plan->description ?? ''));

        return $description === '' ? '' : mb_substr($description, 0, $limit);
    }

    /**
     * The seller's own sentence about a plan, ready to put on a pre-invoice. Empty when there is none.
     *
     * One definition because three invoices render it and they disagreed: `InvoiceView` had this
     * normalisation to itself, while the two product shelves — «فروش دستی» and the supplier-fulfilled
     * «خدمات مجازی» — compose their own invoice text and simply left the description out. The admin
     * screen labels that field «روی پیش‌فاکتور», so on those two shelves the label was a promise the
     * bot did not keep: a seller wrote what their gift card includes and no buyer ever saw it.
     *
     * CRLF is folded because a description pasted from anywhere but a phone keyboard carries it, and
     * three or more consecutive newlines become two — a seller who ended their text with a row of
     * blank lines and a «--------» separator should not push the amount off the customer's screen.
     */
    public static function paragraph(Plan $plan, int $limit = 400): string
    {
        $about = self::description($plan, $limit);

        if ($about === '') {
            return '';
        }

        $about = (string) preg_replace("/\r\n?/", "\n", $about);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $about));
    }
}
