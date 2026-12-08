<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Services\PricingService;
use Illuminate\Support\Carbon;

/**
 * The rules around «تغییر لوکیشن» — and, above all, what happens when the node a customer is moving
 * TO is worth more than the one they paid for.
 *
 * A move carries the account's remaining volume and its expiry across and charges
 * `location_change_price`, a flat fee that knows nothing about what either end costs. On a shop whose
 * nodes are priced apart — a `price_delta` on the pivot, or a dearer plan on the premium box — that
 * turned the cheap plan into a coupon for the expensive one:
 *
 *   «چون یه نفر ۱۰ گیگ ویژه میتونه بخره به قیمت ۳۰ تومن، بعد تغییر لوکیشن بده به ۱۰ گیگ vip
 *    به قیمت ۶۰ تومن.»
 *
 * Nothing in the move was wrong about volume or time; what it never asked was PRICE. So it asks here,
 * once, and the shop says what to do about the answer:
 *
 *   · CHARGE — the default. The move is still offered, and the invoice is the fee plus the
 *     difference. The customer gets the upgrade they asked for and pays for it, which is the only
 *     one of the three that neither takes a feature away nor surprises anybody.
 *   · HIDE — a dearer node is not offered at all, so «change location» stays what its name says:
 *     a sideways move between nodes of equal worth.
 *   · SHRINK — the move stays free and the VOLUME pays for it: ۱۰ گیگ on a 30 000 node becomes
 *     ۵ گیگ on a 60 000 one. Unlimited services have no volume to shrink, so on those this mode is
 *     the same as leaving the gap unpaid — a shop that sells unlimited should be on CHARGE or HIDE.
 *
 * And the whole feature has a master switch, because a seller asked for one: «یا اینکه بشه کار
 * گزینه تغییر لوکیشن رو برداشت، مواقع خاص روشن کرد.» It defaults ON — it has always been on, and the
 * gap it used to leak is closed by the mode above rather than by taking the button away from every
 * shop that never had the problem.
 *
 * ── Whose price list ────────────────────────────────────────────────────────────────────────
 *
 * Both ends are priced through PricingService for the BUYER — their reseller track, their customer
 * group — so a reseller's own rates decide their own customers' gap, and a discount that applies to
 * both nodes cancels out of the difference instead of inventing one. The policy itself is the
 * SOURCE tenant's, exactly like the emergency config: a reseller sells its seller's catalogue, so it
 * inherits the rule that catalogue is priced by.
 */
final class LocationChange
{
    /** The master switch (`admin:toggle:location_change`). Defaults ON — see the class note. */
    public const SWITCH = 'location_change';

    /** Bill the difference on top of the change fee. */
    public const CHARGE = 'charge';

    /** Never offer a node worth more than the service. */
    public const HIDE = 'hide';

    /** Move for free, and shrink the volume by what the difference is worth. */
    public const SHRINK = 'shrink';

    /** Hard cap on the dated move log; above ResellerPricing's largest settable limit (1000). */
    public const LOG_LIMIT = 1100;

    /** @var list<string> */
    public const MODES = [self::CHARGE, self::HIDE, self::SHRINK];

    /** @var array<string,string> */
    public const MODE_LABELS = [
        self::CHARGE => 'دریافت اختلاف قیمت',
        self::HIDE => 'عدم نمایش لوکیشن گران‌تر',
        self::SHRINK => 'کاهش حجم به‌نسبت قیمت',
    ];

    /** @var array<string,string> */
    public const MODE_NOTES = [
        self::CHARGE => 'انتقال به لوکیشن گران‌تر مجاز است و اختلاف قیمت به هزینهٔ تغییر اضافه می‌شود.',
        self::HIDE => 'لوکیشن‌هایی که از سرویس فعلی گران‌ترند اصلاً در فهرست تغییر لوکیشن نمایش داده نمی‌شوند.',
        self::SHRINK => 'انتقال رایگان می‌ماند ولی حجم باقی‌مانده به‌نسبت اختلاف قیمت کم می‌شود (۱۰ گیگِ ۳۰ تومنی روی لوکیشن ۶۰ تومنی می‌شود ۵ گیگ).',
    ];

    /**
     * The rules that govern a customer of `$tenant` — the source shop's, except the fee and the limit,
     * which a reseller's own bot may set for itself (ResellerPricing). The switch and the mode stay the
     * shop's: a reseller cannot open a feature the shop closed, nor change what a dearer node means.
     *
     * `window` is the period the limit counts over, in days; 0 counts every move the service ever made,
     * which is how the shop's own limit has always read.
     *
     * @return array{enabled:bool, mode:string, fee:int, max:int, window:int}
     */
    public static function policyFor(Tenant $tenant): array
    {
        $source = OfferCode::source($tenant);
        $branding = $source->branding ?? [];
        $mode = (string) ($branding['location_change_mode'] ?? self::CHARGE);
        $policy = [
            'enabled' => Switches::enabled($source, self::SWITCH),
            'mode' => in_array($mode, self::MODES, true) ? $mode : self::CHARGE,
            'fee' => max(0, (int) ($branding['location_change_price'] ?? 0)),
            'max' => max(0, (int) ($branding['max_location_changes'] ?? 0)),
            'window' => 0,
        ];

        if (ResellerPricing::appliesTo($tenant)) {
            $own = ResellerPricing::locationTerms($tenant);
            if ($own['fee'] !== null) {
                // Never under what the shop's fee costs this reseller, even if their percent has
                // grown since they typed it.
                $policy['fee'] = max($own['fee'], self::resellerFloor($tenant, $policy['fee']));
            }
            if ($own['max'] !== null) {
                // The shop's cap binds its resellers: every move rebuilds the account on the shop's
                // panels, so a reseller may only be STRICTER. «Unlimited» (0) is looser than any cap.
                $policy['max'] = self::effectiveMax($policy['max'], $own['max']);
                $policy['window'] = $own['window'];
            }
        }

        return $policy;
    }

    /**
     * The limit that applies: the shop's cap when it has one (> 0), else the reseller's own. A
     * reseller's value only ever lowers a shop cap; it never lifts or removes it.
     */
    public static function effectiveMax(int $shopMax, int $ownMax): int
    {
        return $shopMax > 0 ? ($ownMax > 0 ? min($shopMax, $ownMax) : $shopMax) : $ownMax;
    }

    /**
     * What the shop's `$fee` comes to for this bot's reseller — the fee less their percent, the same
     * rate any other add-on is wholesaled at. Moves are not billed to a reseller, so this is the
     * reference figure their own fee is held to, not a charge.
     */
    public static function resellerFloor(Tenant $tenant, int $fee): int
    {
        $reseller = Reseller::owning($tenant);

        return $reseller === null ? $fee : max(0, (int) round($fee * (1 - ((float) $reseller->discount_percent / 100))));
    }

    /**
     * How many moves count against the limit now: all of them, or only those inside the policy's window.
     *
     * With a window and NO log (a service whose moves predate the log) the running `migrations`
     * counter seeds the count when the service itself is younger than the window — then every one of
     * its moves is certainly inside it, so the counter is exact. On an older service those moves are of
     * unknown age; they are not counted, because counting them would hold a service at its cap with no
     * way to ever write the log that frees it. The first move after that makes the log authoritative.
     */
    public static function movesUsed(Account $account, array $policy): int
    {
        $window = (int) ($policy['window'] ?? 0);
        if ($window <= 0) {
            return (int) ($account->meta['migrations'] ?? 0);
        }

        $since = now()->subDays($window);

        if (! isset($account->meta['migration_log'])) {
            return $account->created_at !== null && $account->created_at->greaterThanOrEqualTo($since)
                ? (int) ($account->meta['migrations'] ?? 0)
                : 0;
        }

        return count(array_filter(
            (array) ($account->meta['migration_log'] ?? []),
            fn ($at) => is_string($at) && Carbon::parse($at)->greaterThanOrEqualTo($since),
        ));
    }

    /**
     * `$meta` after one more move: the running count the limit has always read, and a dated entry so a
     * limit per period can tell recent moves from old ones. The log is pruned by AGE, not by count: an
     * entry older than the longest window anyone may set can never matter again, while a count cut
     * (it used to keep 30) made a windowed limit above 30 impossible to reach. LOG_LIMIT is only a
     * runaway guard, above the largest limit a reseller can type.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function recordMove(array $meta): array
    {
        $oldest = now()->subDays(ResellerPricing::MAX_WINDOW_DAYS);
        $log = array_values(array_filter(
            (array) ($meta['migration_log'] ?? []),
            fn ($at) => is_string($at) && Carbon::parse($at)->greaterThanOrEqualTo($oldest),
        ));
        $log[] = now()->toIso8601String();

        return array_merge($meta, [
            'migrations' => (int) ($meta['migrations'] ?? 0) + 1,
            'migration_log' => array_slice($log, -self::LOG_LIMIT),
        ]);
    }

    /**
     * The change fee for a move onto `$destination`: the shop's flat fee times that server's own
     * multiplier. A server with none set (1) charges the flat fee unchanged.
     *
     * @param  array{fee:int}  $policy  policyFor()
     */
    public static function feeTo(array $policy, ?Location $destination): int
    {
        $multiplier = $destination?->panel?->locationChangeMultiplier() ?? 1.0;

        return max(0, (int) round($policy['fee'] * $multiplier));
    }

    /** The mode after this one, for the cycling button on «قیمت‌های پایه». */
    public static function nextMode(string $mode): string
    {
        $at = array_search($mode, self::MODES, true);

        return self::MODES[(((int) $at) + 1) % count(self::MODES)];
    }

    public static function modeLabel(string $mode): string
    {
        return self::MODE_LABELS[$mode] ?? self::MODE_LABELS[self::CHARGE];
    }

    /**
     * What this shop would charge TODAY for `$plan` on `$location`, for this buyer.
     *
     * The catalogue price rather than what the customer actually paid: a discount code used months
     * ago is not evidence that the premium node is cheap, and pricing both ends the same way is what
     * makes the difference between them mean something.
     */
    public static function price(Plan $plan, ?Location $location, ?BotUser $buyer): int
    {
        return (int) app(PricingService::class)
            ->quote($plan, $location, $buyer?->activeReseller(), $buyer)['amount'];
    }

    /**
     * What to CALL a destination in front of a customer.
     *
     * The server's name, which the seller wrote, rather than the location's, which is synced from the
     * panel's own inbound remark and reads like plumbing — «vless-tcp-443», «inbound-2». Falls back to
     * the location's name for a node whose panel is gone or unnamed, because a button with no label at
     * all is worse than a technical one.
     */
    public static function destination(?Location $location): string
    {
        $panel = trim((string) ($location?->panel?->name ?? ''));

        return $panel !== '' ? $panel : trim((string) ($location?->name ?? ''));
    }

    /**
     * How much of the service survives a free move onto a dearer node — 1.0 when it is not dearer.
     *
     * Clamped to (0, 1]: a target priced at zero (a free plan) cannot divide, and a node worth less
     * than the service never GROWS the volume — moving down is a choice the customer made, not a
     * top-up the shop is selling.
     */
    public static function ratio(int $current, int $target): float
    {
        if ($target <= 0 || $current <= 0 || $current >= $target) {
            return 1.0;
        }

        return round($current / $target, 4);
    }

    /**
     * `$gb` after that ratio is applied. Unlimited (null) stays unlimited; a floor keeps the panel
     * from reading a shrunk-to-nothing cap as «no limit», which is the opposite of what it means.
     */
    public static function shrink(?float $gb, float $ratio): ?float
    {
        if ($gb === null || $gb <= 0 || $ratio <= 0 || $ratio >= 1) {
            return $gb;
        }

        return max(0.001, round($gb * $ratio, 3));
    }
}
