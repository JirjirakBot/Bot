<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The shop's reseller programme as a policy: what a NEW reseller starts with, and what an applicant
 * is told before applying (stored in branding['reseller_program']).
 *
 * ── Why approval reads this instead of hard-coding it ───────────────────────────────────────
 *
 * Approving an application used to write `tier = normal, discount = 15` inline, and the only way to
 * give a new reseller anything else was to approve them and then edit every field by hand. A shop
 * whose programme is «20٪ and two bots, N2 with a 5M ceiling» did that for every single reseller —
 * and the one they forgot sold at 15٪ until somebody noticed. The defaults live here, and both ways
 * a reseller comes into being (an approved application and «➕ افزودن نماینده») go through
 * activate(), so the two can never disagree about what «a new reseller» is.
 *
 * Accepting applications is NOT stored here: it is the «🤝 درخواست نمایندگی» button in the customer
 * menu, and the hub flips that same state (see ResellerSelfScreen::applicationsOpen) rather than a
 * second flag that could say something else.
 */
final class ResellerProgram
{
    /** What approval wrote before this setting existed — so an untouched shop behaves exactly as before. */
    public const DEFAULT_DISCOUNT = 15;

    /** The discount a reseller may be given at most; matches the detail screen's clamp. */
    public const MAX_DISCOUNT = 90;

    public const DEFAULT_INTRO = "🤝 برنامه نمایندگی\n━━━━━━━━━━━━━━\nبا عضویت در نمایندگی، با قیمت ویژه خرید کرده و به مشتریان خود بفروشید.";

    /** Clamp for the two texts an admin types. */
    public const TEXT_MAX = 1500;

    /** «🚪 شرط درخواست» — the most purchases or days of membership a shop may ask for. */
    public const MAX_GATE = 3650;

    /** «🧪 تأیید آزمایشی» — how long a trial reseller trades before the owner decides. */
    public const DEFAULT_TRIAL_DAYS = 7;

    public const MAX_TRIAL_DAYS = 90;

    /** «⏰ یادآوری» — an application left this long without a decision is raised again; 0 = never. */
    public const DEFAULT_REMIND_HOURS = 24;

    public const MAX_REMIND_HOURS = 168;

    /** «📋 دلیل‌های رد آماده». */
    public const MAX_REASONS = 10;

    public const REASON_MAX = 200;

    /**
     * @return array{tier:string, discount_percent:int, credit_ceiling:int, max_bots:int, hidden_panels:list<int>, intro:?string, requirements:?string, codes_own:bool, codes_sub:bool, gate_orders:int, gate_days:int, trial_days:int, remind_hours:int, reject_reasons:list<string>, form_seeded:bool, trust:array, auto_approve:array}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['reseller_program'] ?? [];
        $raw = is_array($raw) ? $raw : [];

        $text = function (mixed $value): ?string {
            $value = is_string($value) ? trim($value) : '';

            return $value === '' ? null : mb_substr($value, 0, self::TEXT_MAX);
        };

        return [
            'tier' => ($raw['tier'] ?? 'normal') === 'advanced' ? 'advanced' : 'normal',
            'discount_percent' => max(0, min(self::MAX_DISCOUNT, (int) ($raw['discount_percent'] ?? self::DEFAULT_DISCOUNT))),
            'credit_ceiling' => max(0, (int) ($raw['credit_ceiling'] ?? 0)),
            'max_bots' => max(0, min(Reseller::MAX_BOTS_CAP, (int) ($raw['max_bots'] ?? Reseller::DEFAULT_MAX_BOTS))),
            'hidden_panels' => array_values(array_unique(array_map('intval', array_filter(
                (array) ($raw['hidden_panels'] ?? []),
                fn ($id): bool => is_numeric($id),
            )))),
            'intro' => $text($raw['intro'] ?? null),
            'requirements' => $text($raw['requirements'] ?? null),
            // Whether discount codes work for resellers — see ResellerDiscountCodes. ON when absent,
            // which is what every shop did before the switch existed. Read live, not stamped.
            // Through ResellerDiscountCodes::flag, not `(bool)`: a hand-edited «off» or «false» is OFF.
            'codes_own' => ResellerDiscountCodes::flag($raw['codes_own'] ?? null) ?? true,
            'codes_sub' => ResellerDiscountCodes::flag($raw['codes_sub'] ?? null) ?? true,
            // The application side (Support\ResellerApplications): who may apply, the trial a
            // «🧪 تأیید آزمایشی» starts, when a waiting application is brought back up, and the
            // reasons the owner turns people down with. Listed here because save() keeps only what
            // this method returns — a key missing from this array is lost on the next save.
            'gate_orders' => max(0, min(self::MAX_GATE, (int) ($raw['gate_orders'] ?? 0))),
            'gate_days' => max(0, min(self::MAX_GATE, (int) ($raw['gate_days'] ?? 0))),
            'trial_days' => max(1, min(self::MAX_TRIAL_DAYS, (int) ($raw['trial_days'] ?? self::DEFAULT_TRIAL_DAYS))),
            'remind_hours' => max(0, min(self::MAX_REMIND_HOURS, (int) ($raw['remind_hours'] ?? self::DEFAULT_REMIND_HOURS))),
            'reject_reasons' => array_values(array_slice(array_filter(array_map(
                fn ($r): string => is_string($r) ? mb_substr(trim($r), 0, self::REASON_MAX) : '',
                (array) ($raw['reject_reasons'] ?? []),
            ), fn (string $r): bool => $r !== ''), 0, self::MAX_REASONS)),
            'form_seeded' => (bool) ($raw['form_seeded'] ?? false),
            // Raw maps, normalised by their owners — ResellerTrust::settings() and
            // ResellerAutoApproval::settings() — and kept here only so save() does not drop them.
            'trust' => is_array($raw['trust'] ?? null) ? $raw['trust'] : [],
            'auto_approve' => is_array($raw['auto_approve'] ?? null) ? $raw['auto_approve'] : [],
        ];
    }

    /**
     * A reseller's `limits` JSON as a map, whatever is stored there. It is free-form — a hand edit or
     * a restore can leave a scalar — and a scalar crashed every array_merge() written back over it.
     *
     * @return array<string, mixed>
     */
    public static function limitsOf(Reseller $reseller): array
    {
        return is_array($reseller->limits) ? $reseller->limits : [];
    }

    /**
     * The panels the owner hid from this reseller («🔐 پنل‌های مجاز»), as ints — the one reading of
     * that list. The sub-bot's catalogue normalised it (ServiceTargets) while the stock buy and the
     * owner's toggle compared it strictly as stored, so an id saved as "7" was hidden in one place
     * and offered in the other.
     *
     * @return list<int>
     */
    public static function hiddenPanelsOf(Reseller $reseller): array
    {
        return array_values(array_unique(array_map('intval', array_filter(
            (array) (self::limitsOf($reseller)['hidden_panels'] ?? []),
            fn ($id): bool => is_numeric($id),
        ))));
    }

    /**
     * Every panel this reseller may NOT be sold from: the owner's hidden list, the panels gated
     * behind a level the reseller has not reached (ResellerTrust::gatedPanels), and the panels the
     * owner keeps for new customers only (PanelNewCustomers) — wholesale stock is bought for nobody
     * in particular, so it gets the narrow answer, like any other buyer-less view.
     *
     * Kept apart from hiddenPanelsOf(), which is the OWNER'S stored list: activate() and the card's
     * toggles write that list back, and a level-gated panel must never be persisted into it — it
     * would stay hidden after the reseller was promoted. Everything that decides what a reseller can
     * BUY reads this; only what edits the owner's list reads the other.
     *
     * @return list<int>
     */
    public static function effectiveHiddenPanels(Reseller $reseller): array
    {
        $newCustomersOnly = $reseller->parentTenant ? PanelNewCustomers::hiddenFor($reseller->parentTenant, null) : [];

        return array_values(array_unique([...self::hiddenPanelsOf($reseller), ...ResellerTrust::gatedPanels($reseller), ...$newCustomersOnly]));
    }

    public static function save(Tenant $tenant, array $changes): void
    {
        $merged = array_merge(self::forTenant($tenant), $changes);
        $branding = $tenant->branding ?? [];
        $branding['reseller_program'] = $merged;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** What an applicant reads above «📝 ثبت درخواست نمایندگی»: the intro, then any requirements. */
    public static function introText(Tenant $tenant): string
    {
        $program = self::forTenant($tenant);
        $text = $program['intro'] ?? self::DEFAULT_INTRO;
        if ($program['requirements'] !== null) {
            $text .= "\n\n📋 شرایط نمایندگی:\n".$program['requirements'];
        }

        return $text;
    }

    /**
     * The `limits` key listing the terms the owner set by hand on the card of a PENDING application
     * — see markOwnerSet(). Spent (removed) by activate().
     */
    public const OWNER_SET = 'owner_set';

    /** The terms activate() writes from the programme — the columns, by name. */
    private const TERMS = ['tier', 'discount_percent', 'credit_ceiling', 'max_bots'];

    /**
     * The owner set these terms on the card of an application that is still waiting: approval keeps
     * them instead of the programme's defaults.
     *
     * The card is open while an application waits, and an owner who settles «this one gets 0٪» or
     * «this one is N2» before tapping ✅ used to have it overwritten by activate() a second later —
     * the discount docblock's «0 here is final» was not true of a pending row. Only a pending row is
     * marked: on a reseller already trading the card's value IS the value, and nothing re-applies the
     * programme to them.
     */
    public static function markOwnerSet(Reseller $reseller, string ...$terms): void
    {
        $terms = array_values(array_intersect($terms, self::TERMS));
        if ($reseller->status !== 'pending' || $terms === []) {
            return;
        }

        $set = array_values(array_unique(array_merge(self::ownerSetOf($reseller), $terms)));
        $reseller->update(['limits' => array_merge(self::limitsOf($reseller), [self::OWNER_SET => $set])]);
    }

    /** @return list<string> the terms marked by markOwnerSet() */
    public static function ownerSetOf(Reseller $reseller): array
    {
        $set = self::limitsOf($reseller)[self::OWNER_SET] ?? [];

        return is_array($set) ? array_values(array_intersect(self::TERMS, array_map('strval', $set))) : [];
    }

    /**
     * What activate() will start this reseller on: the programme's default for every term, except a
     * term the owner set on the pending application's card, which keeps the owner's value. `null` is
     * somebody with no application yet — the defaults whole.
     *
     * @return array{tier:string, discount_percent:int|float, credit_ceiling:int, max_bots:int}
     */
    public static function startingTerms(?Reseller $reseller, Tenant $parent): array
    {
        $program = self::forTenant($parent);
        $terms = [
            'tier' => $program['tier'],
            'discount_percent' => $program['discount_percent'],
            'credit_ceiling' => $program['credit_ceiling'],
            'max_bots' => $program['max_bots'],
        ];

        foreach ($reseller !== null ? self::ownerSetOf($reseller) : [] as $term) {
            $terms[$term] = match ($term) {
                'tier' => $reseller->tier === 'advanced' ? 'advanced' : 'normal',
                'discount_percent' => (float) $reseller->discount_percent,
                default => max(0, (int) $reseller->{$term}),
            };
        }

        return $terms;
    }

    /**
     * Make this reseller an active one on the shop's current defaults.
     *
     * The one place a reseller is switched on, for both an approved application and one the admin
     * added directly. Panel visibility is MERGED rather than replaced: a pending row may already
     * carry limits an admin set while it waited, and approval must not quietly undo them — nor the
     * tier, discount, debt ceiling or bot cap the owner set on its card (startingTerms()).
     */
    public static function activate(Reseller $reseller, Tenant $parent): Reseller
    {
        $program = self::forTenant($parent);
        $hidden = array_values(array_unique(array_merge(self::hiddenPanelsOf($reseller), $program['hidden_panels'])));
        $limits = self::limitsOf($reseller);
        unset($limits[self::OWNER_SET]);

        $reseller->update(self::startingTerms($reseller, $parent) + [
            'status' => 'active',
            'limits' => array_merge($limits, ['hidden_panels' => $hidden]),
        ]);
        $reseller->botUser?->forceFill(['role' => 'reseller'])->save();

        return $reseller;
    }

    /**
     * «➕ افزودن نماینده»: a customer of this shop becomes an active reseller without applying.
     *
     * A pending application is simply approved; a row that already trades is returned untouched so
     * the caller can say so. Creating the row mirrors ResellerSelfScreen::apply(), then activate().
     *
     * @return array{0: Reseller, 1: bool} the reseller, and whether this call activated them
     */
    public static function enroll(BotUser $user, Tenant $parent): array
    {
        // Under the customer's row lock: `resellers.bot_user_id` has no unique index, so a double-
        // tapped «✅ نماینده شود» (two update_ids, two workers) used to see «no reseller» twice and
        // create two rows for one person — two credit balances, and `$user->reseller` reading one.
        $result = DB::transaction(function () use ($user, $parent): array {
            BotUser::whereKey($user->id)->lockForUpdate()->first();

            $existing = Reseller::where('bot_user_id', $user->id)->oldest('id')->first();
            if ($existing !== null && $existing->status !== 'pending') {
                return [$existing, false];
            }

            $reseller = $existing ?? Reseller::create([
                'bot_user_id' => $user->id,
                'parent_tenant_id' => $parent->id,
                'tier' => 'normal',
                'status' => 'pending',
                'credit' => 0,
                'discount_percent' => 0,
            ]);

            return [self::activate($reseller, $parent), true];
        });

        // A pending application approved this way closes its file and its conversation like ✅ would.
        if ($result[1]) {
            ResellerApplications::settleFor($result[0], ResellerApplication::APPROVED, null);
        }

        return $result;
    }
}
